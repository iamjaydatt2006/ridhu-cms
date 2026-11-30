<?php

declare(strict_types=1);

namespace App;

/**
 * The scheduled jobs, run by tools/cron.php (command-line cron: hPanel / cPanel "Cron Jobs") or by cron.php (the
 * same jobs over HTTPS with a secret token, for hosts without command-line cron and for external cron services).
 * Every minute is the intended schedule; each job also checks itself whether it is due.
 *
 *  1. publishes scheduled stories, live updates and web stories that are due; newsroom deadline reminders;
 *  2. sends queued and due push notifications (retries, log retention);
 *  3. Backup & Restore: rolls back a crashed restore, discards interrupted backups, cleans temporary files, runs a
 *     due scheduled backup, applies retention;
 *  4. CMS updates: rolls back an interrupted update, checks GitHub when due, installs when allowed;
 *  5. prunes old bulk-job reports and error-log entries; media library jobs and the Media Trash retention;
 *  6. rebuilds sitemap and feed files whose content changed; daily validation and site crawl.
 *
 * One run at a time (an exclusive lock on storage/cache/cron.lock): a slow run is never overlapped by the next one,
 * whether it came from the command line or the web. A web run has PHP's time limit: jobs that can take minutes (a
 * scheduled backup, an automatic update, the full site crawl) run only when the limit can be lifted, and otherwise
 * wait for a command-line run (Admin → Hosting & Server says so).
 */
final class Cron
{
    /** Seconds a job needs at least before it is started in a time-limited web run. */
    private const LONG_JOB = 240;

    /**
     * @param array{web?:bool,validate?:bool,check_links?:int,log?:callable(string):void} $o
     * @return array{ran:bool,locked:bool,seconds:float,summary:array<string,mixed>,skipped:list<string>,log:list<string>}
     */
    public static function run(array $o = []): array
    {
        $web = !empty($o['web']);
        $lines = [];
        $log = static function (string $m) use (&$lines, $o): void {
            $lines[] = $m;
            if (isset($o['log']) && is_callable($o['log'])) {
                ($o['log'])($m);
            }
        };
        $dir = APP_ROOT . '/storage/cache';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $lock = @fopen($dir . '/cron.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            return ['ran' => false, 'locked' => true, 'seconds' => 0.0, 'summary' => [], 'skipped' => [], 'log' => ['another cron run is still working']];
        }
        $started = microtime(true);
        if ($web) {
            @ignore_user_abort(true);                         // a cron service that hangs up early does not stop the jobs
            if (Hosting::canCall('set_time_limit')) {
                @set_time_limit(600);
            }
        }
        $budget = $web ? Hosting::timeBudget() : 0;           // 0 = no limit
        $left = static fn (): float => $budget === 0 ? INF : $budget - (microtime(true) - $started) - 5;
        $long = static fn (): bool => $left() >= self::LONG_JOB;
        $summary = [];
        $skipped = [];

        try {
            $ids = Workflow::publishDue();
            $log('published ' . count($ids) . ($ids ? ': ' . implode(', ', $ids) : ''));
            $summary['published'] = count($ids);
            $lu = LiveBlogs::publishDue();
            $ws = WebStories::publishDue();
            $log('live updates published: ' . $lu . ', web stories published: ' . $ws);

            // Newsroom: one reminder per assignment whose deadline is near (Admin → Newsroom Collaboration sets how near)
            try {
                $dl = Collab\Assignments::remindDeadlines();
                Collab\Notify::flush();
                if ($dl > 0) {
                    $log('deadline reminders: ' . $dl);
                }
            } catch (\Throwable $e) {
                $log('deadline reminders failed: ' . $e->getMessage());
            }

            // Push notifications: scheduled ones become due, the queue is sent (rate-limited, retries), old logs pruned daily.
            try {
                Settings::set('push_cron_last', date('c'));
                $pr = Push\Sender::run(min(40.0, max(5.0, $left() / 3)));
                if ($pr['notifications'] > 0) {
                    $log("push: {$pr['notifications']} notification(s), {$pr['sent']} delivered, {$pr['retry']} to retry, {$pr['failed']} failed, {$pr['expired']} expired");
                }
                if ((int) (Settings::raw('push_cleanup_at') ?? 0) < time() - 86400) {
                    Settings::set('push_cleanup_at', (string) time());
                    $log('push cleanup: ' . json_encode(Push\Notifications::cleanup()));
                }
            } catch (\Throwable $e) {
                $log('push FAILED: ' . $e->getMessage());
            }

            // Backup & Restore: roll back a crashed restore, discard interrupted backups, clean temporary files,
            // run a due scheduled backup (only with time for it) and apply retention
            $canBackup = $long();
            if (!$canBackup && Backup\Scheduler::due()) {
                $skipped[] = 'scheduled backup';
                $log('scheduled backup: due, but this web request may run only ' . $budget . ' s; it runs from a command-line cron job');
                Settings::set('cron_backup_waiting', date('c'));
            }
            $bk = Backup\Scheduler::tick($canBackup);
            if (($bk['backup'] ?? null) !== null) {
                $log('backup #' . $bk['backup']['id'] . ': ' . ($bk['backup']['ok'] ? 'created' : 'failed: ' . $bk['backup']['error']));
            }
            if ($bk['pruned'] > 0) {
                $log('backups removed by retention: ' . $bk['pruned']);
            }

            // CMS updates (Admin → Updates): roll back an interrupted update, check GitHub when due, install when the
            // administrator allowed this kind of release (never a major version) and there is time for it
            try {
                Update\Updater::recoverStale();
                $up = Update\Checker::tick($long());
                if ($up['checked']) {
                    $log('update check: ' . ($up['error'] !== '' ? 'failed: ' . $up['error'] : 'ok'));
                }
                if ($up['installed'] !== null) {
                    $log('automatic update installed: ' . $up['installed']);
                } elseif (!$up['checked'] && $up['error'] !== '') {
                    $log('automatic update failed: ' . $up['error']);
                }
            } catch (\Throwable $e) {
                $log('updates FAILED: ' . $e->getMessage());
            }

            // Bulk actions: finished job reports older than 30 days are removed
            if (($bj = Bulk\Jobs::prune(30)) > 0) {
                $log('bulk job reports removed: ' . $bj);
            }
            // Error log retention (Admin → Error Pages → Options), at most once an hour
            if ((int) (Settings::raw('error_log_pruned') ?? 0) < time() - 3600) {
                $n = ErrorPages::prune();
                Settings::set('error_log_pruned', (string) time());
                $log('error log: removed ' . $n . ' old entries');
            }

            // Media library: background jobs (optimise, sizes, conversions, usage scans), then the Trash retention cleanup
            try {
                $ran = MediaJobs::run(40, min(40.0, max(5.0, $left() / 3)));
                if ($ran !== []) {
                    $failed = count(array_filter($ran, static fn ($j) => $j['status'] !== 'completed'));
                    $log('media jobs: ' . count($ran) . ' run, ' . $failed . ' failed or retrying');
                }
                if (MediaTrash::due()) {
                    $c = MediaTrash::cleanup();
                    $log('media trash: ' . $c['purged'] . ' deleted, ' . $c['kept'] . ' kept (still used or protected)');
                }
                MediaJobs::prune(14);
            } catch (\Throwable $e) {
                Media::log(null, 'cron', 'Media jobs failed: ' . $e->getMessage(), [], 'error');
                $log('media jobs FAILED: ' . $e->getMessage());
            }

            // Sitemaps and feeds: only stale files (changed content or older than their lifetime) are rebuilt
            try {
                $n = 0;
                $rebuilt = [];
                foreach (array_merge([['name' => 'sitemap.xml']], Sitemap::plan()) as $f) {
                    $before = SitemapStore::manifest()[$f['name']]['generated'] ?? 0;
                    Sitemap::file($f['name']);
                    if ((SitemapStore::manifest()[$f['name']]['generated'] ?? 0) !== $before) {
                        $rebuilt[] = $f['name'];
                    }
                    $n++;
                }
                $summary['rebuilt'] = $rebuilt;
                foreach (['rss', 'atom', 'json'] as $fmt) {
                    Feed::file($fmt, Feed::source());
                }
                $log("sitemaps checked: $n files, rebuilt " . count($rebuilt) . ($rebuilt ? ' (' . implode(', ', $rebuilt) . ')' : '') . ', feeds refreshed');
                if (SitemapStatic::enabled()) {                  // hosts whose front server answers .xml / .txt itself
                    $st = SitemapStatic::sync();
                    $log('static copies: ' . count($st['written']) . ' written, ' . $st['unchanged'] . ' unchanged, ' . count($st['removed']) . ' removed' . ($st['errors'] ? '; ' . implode(' ', $st['errors']) : ''));
                }
            } catch (\Throwable $e) {
                SeoLog::add('error', 'cron', 'Sitemap refresh failed: ' . $e->getMessage());
                $log('sitemap refresh FAILED: ' . $e->getMessage());
            }

            $last = SeoValidator::last();
            if (!empty($o['validate']) || $last === null || strtotime((string) $last['at']) < time() - 86400) {
                if ($left() > 60) {
                    $r = SeoValidator::run(true, !$web);         // the command line also compares canonical tags over HTTP
                    $log('validation: ' . ($r['ok'] ? 'passed' : $r['errors'] . ' error(s)') . ", {$r['warnings']} warning(s), {$r['checked']} files");
                } else {
                    $skipped[] = 'SEO validation';
                }
            }

            // Daily site crawl (Admin → SEO → SEO Audit): broken links, redirect chains, canonical and structured-data errors
            $crawlLast = json_decode((string) (Settings::raw('seo_crawl_last') ?? ''), true);
            if (!is_array($crawlLast) || strtotime((string) ($crawlLast['at'] ?? '')) < time() - 86400) {
                if (!$long()) {
                    $skipped[] = 'site crawl';
                } elseif (!Http::curlUsable()) {
                    $skipped[] = 'site crawl (needs PHP cURL)';
                } else {
                    try {
                        $cr = SiteCrawler::run(Seo::origin(), ['max' => 5000, 'audit' => true, 'seconds' => $budget === 0 ? 0 : (int) max(60, $left() - 30)]);
                        Settings::set('seo_crawl_last', (string) json_encode(['at' => date('c'), 'pages' => count($cr['pages']), 'codes' => array_count_values($cr['pages']), 'complete' => $cr['complete'],
                            'seconds' => $cr['seconds'], 'audited' => $cr['audited'], 'assets' => $cr['assets'], 'problems' => array_slice($cr['problems'], 0, 300), 'problem_count' => count($cr['problems'])], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
                        $log('site crawl: ' . count($cr['pages']) . ' pages, ' . count($cr['problems']) . ' problem(s)');
                    } catch (\Throwable $e) {
                        $log('site crawl FAILED: ' . $e->getMessage());
                    }
                }
            }

            if (($want = (int) ($o['check_links'] ?? 0)) > 0) {
                self::checkLinks(max(1, min(500, $want)), $log);
            }

            SeoLog::prune(90);
        } finally {
            $secs = round(microtime(true) - $started, 1);
            Settings::set('seo_cron_last', date('c'));
            Settings::set('cron_last', (string) json_encode(['at' => date('c'), 'source' => $web ? 'web' : 'cli', 'seconds' => (int) ceil($secs),
                'skipped' => $skipped, 'budget' => $budget], JSON_UNESCAPED_SLASHES));
            if ($skipped === [] && $web === false) {
                Settings::set('cron_backup_waiting', '');
            }
            if (($summary['published'] ?? 0) > 0 || ($summary['rebuilt'] ?? []) !== []) {
                SeoLog::add('info', 'cron', 'Cron run (' . ($web ? 'web' : 'command line') . '): ' . ($summary['published'] ?? 0) . ' published, ' . count($summary['rebuilt'] ?? []) . ' files rebuilt',
                    $summary + ['ms' => (int) round((microtime(true) - $started) * 1000)]);
            }
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        return ['ran' => true, 'locked' => false, 'seconds' => $secs, 'summary' => $summary, 'skipped' => $skipped, 'log' => $lines];
    }

    /** Request $want random sitemap URLs on the live site and record the ones that do not answer 200. */
    private static function checkLinks(int $want, callable $log): void
    {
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
            $r = Http::get($u, 'HEAD', 15);
            $code = $r['code'] ?? 0;
            if ($code !== 200) {
                $bad++;
                $log("BROKEN $code $u");
                SeoLog::add('error', 'linkcheck', "Sitemap URL answered $code: $u", ['url' => $u, 'status' => $code]);
            }
        }
        $log('link check: ' . min($want, count($urls)) . " URLs, $bad not OK");
        SeoLog::add($bad === 0 ? 'success' : 'warning', 'linkcheck', min($want, count($urls)) . " sitemap URLs requested, $bad did not answer 200");
    }
}
