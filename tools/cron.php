<?php

declare(strict_types=1);

/**
 * Scheduled jobs. Run every minute from cron:
 *   * * * * * php /path/to/site/tools/cron.php >/dev/null 2>&1
 *
 *  1. publishes scheduled stories that are due;
 *  2. rebuilds sitemap and feed files whose content changed (or that are older than 6 hours);
 *  3. validates every sitemap and feed once a day (result in Admin → SEO → Validation);
 *  4. with --check-links[=N], requests N random sitemap URLs on the live site and reports any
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
$log  = static function (string $m) use ($opts): void {
    if (!isset($opts['quiet'])) {
        echo date('c') . ' ' . $m . PHP_EOL;
    }
};

$ids = App\Workflow::publishDue();
$log('published ' . count($ids) . ($ids ? ': ' . implode(', ', $ids) : ''));

try {
    $n = 0;
    foreach (array_merge([['name' => 'sitemap.xml']], Sitemap::plan()) as $f) {
        Sitemap::file($f['name']);        // regenerates only stale files
        $n++;
    }
    foreach (['rss', 'atom', 'json'] as $fmt) {
        Feed::file($fmt, Feed::source());
    }
    $log("sitemaps checked: $n files, feeds refreshed");
} catch (Throwable $e) {
    error_log('[cron] sitemap refresh failed: ' . $e->getMessage());
    $log('sitemap refresh FAILED: ' . $e->getMessage());
}

$last = SeoValidator::last();
if (isset($opts['validate']) || $last === null || strtotime((string) $last['at']) < time() - 86400) {
    $r = SeoValidator::run();
    $log('validation: ' . ($r['ok'] ? 'passed' : $r['errors'] . ' error(s)') . ", {$r['warnings']} warning(s), {$r['checked']} files");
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
            error_log("[cron] sitemap URL answered $code: $u");
        }
    }
    $log('link check: ' . min($want, count($urls)) . " URLs, $bad not OK");
}
