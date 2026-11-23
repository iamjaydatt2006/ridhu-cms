<?php

declare(strict_types=1);

/**
 * Scheduled jobs. Run every minute from cron:
 *   * * * * * php /path/to/site/tools/cron.php >/dev/null 2>&1
 *
 *  1. publishes scheduled stories that are due;
 *  2. rebuilds sitemap and feed files whose content changed (or that are older than 6 hours);
 *  3. validates every sitemap and feed once a day (result in Admin → SEO → Validation);
 *  4. runs media library jobs and deletes expired Media Trash items (retention in Media Settings);
 *     sends queued and due scheduled push notifications (Admin → Push), with retries and log retention;
 *  5. with --check-links[=N], requests N random sitemap URLs on the live site and reports any
 *     that do not answer 200 (default 25).
 * Without cron, page requests still publish due stories and the files rebuild on demand.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/includes/bootstrap.php';

use App\Feed;
use App\SeoValidator;
use App\Sitemap;

$opts = getopt('', ['check-links::', 'validate', 'quiet']);

// One run at a time: a slow run is never overlapped by the next minute's run.
$lockFile = APP_ROOT . '/storage/cache/cron.lock';
$lock = @fopen($lockFile, 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0);
}
$started = microtime(true);
$summary = [];
$log  = static function (string $m) use ($opts): void {
    if (!isset($opts['quiet'])) {
        echo date('c') . ' ' . $m . PHP_EOL;
    }
};

$ids = App\Workflow::publishDue();
$log('published ' . count($ids) . ($ids ? ': ' . implode(', ', $ids) : ''));
$summary['published'] = count($ids);
$lu = App\LiveBlogs::publishDue();
$ws = App\WebStories::publishDue();
$log('live updates published: ' . $lu . ', web stories published: ' . $ws);

// Newsroom: one reminder per assignment whose deadline is near (Admin → Newsroom Collaboration sets how near)
try {
    $dl = App\Collab\Assignments::remindDeadlines();
    App\Collab\Notify::flush();
    if ($dl > 0) {
        $log('deadline reminders: ' . $dl);
    }
} catch (Throwable $e) {
    $log('deadline reminders failed: ' . $e->getMessage());
}

// Push notifications: scheduled ones become due, the queue is sent (rate-limited, retries), old logs pruned daily.
try {
    App\Settings::set('push_cron_last', date('c'));
    $pr = App\Push\Sender::run(40.0);
    if ($pr['notifications'] > 0) {
        $log("push: {$pr['notifications']} notification(s), {$pr['sent']} delivered, {$pr['retry']} to retry, {$pr['failed']} failed, {$pr['expired']} expired");
    }
    if ((int) (App\Settings::raw('push_cleanup_at') ?? 0) < time() - 86400) {
        App\Settings::set('push_cleanup_at', (string) time());
        $pc = App\Push\Notifications::cleanup();
        $log('push cleanup: ' . json_encode($pc));
    }
} catch (Throwable $e) {
    $log('push FAILED: ' . $e->getMessage());
}

// Error log retention (Admin → Error Pages → Options), at most once an hour.
// Backup & Restore: roll back a crashed restore, discard interrupted backups, clean temporary files,
// run a due scheduled backup and apply retention (App\Backup\Scheduler)
$bk = App\Backup\Scheduler::tick();
if (($bk['backup'] ?? null) !== null) { $log('backup #' . $bk['backup']['id'] . ': ' . ($bk['backup']['ok'] ? 'created' : 'failed: ' . $bk['backup']['error'])); }
if ($bk['pruned'] > 0) { $log('backups removed by retention: ' . $bk['pruned']); }
// CMS updates (Admin → Updates): roll back an interrupted update, check GitHub when due, install automatically when
// the administrator allowed this kind of release (never a major version)
try {
    App\Update\Updater::recoverStale();
    $up = App\Update\Checker::tick();
    if ($up['checked']) { $log('update check: ' . ($up['error'] !== '' ? 'failed: ' . $up['error'] : 'ok')); }
    if ($up['installed'] !== null) { $log('automatic update installed: ' . $up['installed']); }
    elseif (!$up['checked'] && $up['error'] !== '') { $log('automatic update failed: ' . $up['error']); }
} catch (Throwable $e) {
    $log('updates FAILED: ' . $e->getMessage());
}
// Bulk actions: finished job reports older than 30 days are removed
if (($bj = App\Bulk\Jobs::prune(30)) > 0) { $log('bulk job reports removed: ' . $bj); }

if ((int) (App\Settings::raw('error_log_pruned') ?? 0) < time() - 3600) {
    $n = App\ErrorPages::prune();
    App\Settings::set('error_log_pruned', (string) time());
    $log('error log: removed ' . $n . ' old entries');
}

// Media library: background jobs (optimise, sizes, conversions, usage scans), then the Trash retention cleanup.
try {
    $ran = App\MediaJobs::run(40, 40.0);
    if ($ran !== []) {
        $failed = count(array_filter($ran, static fn ($j) => $j['status'] !== 'completed'));
        $log('media jobs: ' . count($ran) . ' run, ' . $failed . ' failed or retrying');
    }
    if (App\MediaTrash::due()) {
        $c = App\MediaTrash::cleanup();
        $log('media trash: ' . $c['purged'] . ' deleted, ' . $c['kept'] . ' kept (still used or protected)');
    }
    App\MediaJobs::prune(14);
} catch (Throwable $e) {
    App\Media::log(null, 'cron', 'Media jobs failed: ' . $e->getMessage(), [], 'error');
    $log('media jobs FAILED: ' . $e->getMessage());
}

try {
    $n = 0;
    $rebuilt = [];
    foreach (array_merge([['name' => 'sitemap.xml']], Sitemap::plan()) as $f) {
        $before = App\SitemapStore::manifest()[$f['name']]['generated'] ?? 0;
        Sitemap::file($f['name']);        // regenerates only stale (dirty or expired) files; failed ones are retried here
        if ((App\SitemapStore::manifest()[$f['name']]['generated'] ?? 0) !== $before) {
            $rebuilt[] = $f['name'];
        }
        $n++;
    }
    $summary['rebuilt'] = $rebuilt;
    foreach (['rss', 'atom', 'json'] as $fmt) {
        Feed::file($fmt, Feed::source());
    }
    $log("sitemaps checked: $n files, rebuilt " . count($rebuilt) . ($rebuilt ? ' (' . implode(', ', $rebuilt) . ')' : '') . ', feeds refreshed');
    if (App\SitemapStatic::enabled()) {                  // hosts whose front server answers .xml / .txt itself
        $st = App\SitemapStatic::sync();
        $log('static copies: ' . count($st['written']) . ' written, ' . $st['unchanged'] . ' unchanged, ' . count($st['removed']) . ' removed' . ($st['errors'] ? '; ' . implode(' ', $st['errors']) : ''));
    }
} catch (Throwable $e) {
    App\SeoLog::add('error', 'cron', 'Sitemap refresh failed: ' . $e->getMessage());
    $log('sitemap refresh FAILED: ' . $e->getMessage());
}

$last = SeoValidator::last();
if (isset($opts['validate']) || $last === null || strtotime((string) $last['at']) < time() - 86400) {
    $r = SeoValidator::run(true, true);   // CLI: also compares page canonical tags over HTTP
    $log('validation: ' . ($r['ok'] ? 'passed' : $r['errors'] . ' error(s)') . ", {$r['warnings']} warning(s), {$r['checked']} files");
}

// Daily site crawl (Admin → SEO → SEO Audit): broken links, redirect chains, canonical and structured-data errors.
$crawlLast = json_decode((string) (App\Settings::raw('seo_crawl_last') ?? ''), true);
if (!is_array($crawlLast) || strtotime((string) ($crawlLast['at'] ?? '')) < time() - 86400) {
    try {
        $cr = App\SiteCrawler::run(App\Seo::origin(), ['max' => 5000, 'audit' => true]);
        App\Settings::set('seo_crawl_last', (string) json_encode(['at' => date('c'), 'pages' => count($cr['pages']), 'codes' => array_count_values($cr['pages']), 'complete' => $cr['complete'],
            'seconds' => $cr['seconds'], 'audited' => $cr['audited'], 'assets' => $cr['assets'], 'problems' => array_slice($cr['problems'], 0, 300), 'problem_count' => count($cr['problems'])], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $log('site crawl: ' . count($cr['pages']) . ' pages, ' . count($cr['problems']) . ' problem(s)');
    } catch (Throwable $e) {
        $log('site crawl FAILED: ' . $e->getMessage());
    }
}

if (isset($opts['check-links'])) {
    $want = max(1, min(500, (int) ($opts['check-links'] ?: 25)));
    $urls = [];
    foreach (Sitemap::plan() as $f) {
        if (in_array($f['section'], ['image', 'video', 'news'], true)) {
            continue;
        }
        $xml = @simplexml_load_file((string) Sitemap::file($f['name']));
        foreach ($xml->url ?? [] as $u) {
            $urls[] = (string) $u->loc;
        }
    }
    shuffle($urls);
    $bad = 0;
    foreach (array_slice($urls, 0, $want) as $u) {
        $ctx  = stream_context_create(['http' => ['method' => 'HEAD', 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 15,
            'header' => "User-Agent: RidhuLinkCheck/1.0\r\n"]]);
        @file_get_contents($u, false, $ctx);
        $code = preg_match('#HTTP/\S+\s+(\d{3})#', $http_response_header[0] ?? '', $m) ? (int) $m[1] : 0;
        if ($code !== 200) {
            $bad++;
            $log("BROKEN $code $u");
            App\SeoLog::add('error', 'linkcheck', "Sitemap URL answered $code: $u", ['url' => $u, 'status' => $code]);
        }
    }
    $log('link check: ' . min($want, count($urls)) . " URLs, $bad not OK");
    App\SeoLog::add($bad === 0 ? 'success' : 'warning', 'linkcheck', min($want, count($urls)) . " sitemap URLs requested, $bad did not answer 200");
}

App\SeoLog::prune(90);
App\Settings::set('seo_cron_last', date('c'));
if (($summary['published'] ?? 0) > 0 || ($summary['rebuilt'] ?? []) !== []) {
    App\SeoLog::add('info', 'cron', 'Cron run: ' . ($summary['published'] ?? 0) . ' published, ' . count($summary['rebuilt'] ?? []) . ' files rebuilt',
        $summary + ['ms' => (int) round((microtime(true) - $started) * 1000)]);
}
flock($lock, LOCK_UN);
