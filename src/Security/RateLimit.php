<?php

declare(strict_types=1);

namespace App\Security;

/**
 * Per-address request limits kept in small files (storage/cache/rl), so a limit check costs no database connection.
 *
 * A fixed window per bucket and address: `limit` requests in `window` seconds. Over the limit a request is answered
 * 429 with Retry-After (the visitor, not the site, waits). Nobody is limited when the address cannot be trusted
 * (behind a proxy or CDN that is not in app.trusted_proxies every visitor would share one counter), and a search engine
 * is never limited: when an address goes over the limit, and only then, its reverse DNS name is looked up and
 * confirmed by a forward lookup (Crawlers::verified), which cannot be faked by a User-Agent header.
 *
 * Settings (config `security`): page_rate (180 requests per minute and address for pages that were not cached; 0 = off),
 * search_rate (20 per minute; 0 = off).
 */
final class RateLimit
{
    /** Count one request; true when it is allowed. @return array{allowed:bool,retry:int,count:int} */
    public static function hit(string $bucket, string $ip, int $limit, int $window): array
    {
        $dir = dirname(__DIR__, 2) . '/storage/cache/rl';
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            return ['allowed' => true, 'retry' => 0, 'count' => 0];      // cannot write: never block because of our own problem
        }
        $f = $dir . '/' . preg_replace('/[^a-z0-9]/', '', strtolower($bucket)) . '-' . substr(sha1('rl|' . $ip), 0, 16);
        $fh = @fopen($f, 'c+');
        if ($fh === false) {
            return ['allowed' => true, 'retry' => 0, 'count' => 0];
        }
        try {
            flock($fh, LOCK_EX);
            $raw = (string) stream_get_contents($fh);
            [$start, $count] = array_pad(array_map('intval', explode('|', $raw)), 2, 0);
            $now = time();
            if ($start <= 0 || $now - $start >= $window) {
                $start = $now;
                $count = 0;
            }
            $count++;
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, $start . '|' . $count);
            return ['allowed' => $count <= $limit, 'retry' => max(1, $start + $window - $now), 'count' => $count];
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    /** Apply the limit to the current request; ends it with 429 when over. */
    public static function guard(string $bucket, int $limit, int $window = 60): void
    {
        if ($limit <= 0) {
            return;                                   // (includes/bootstrap.php calls this for web requests only)
        }
        try {
            $ip = Probes::clientIp();
            if ($ip === '' || !Probes::canBlock($ip)['trusted']) {
                return;
            }
            $r = self::hit($bucket, $ip, $limit, $window);
            if ($r['allowed'] || Crawlers::verified($ip)) {
                return;
            }
            \App\DbStats::$outcome = 'limited';
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            http_response_code(429);
            header('Retry-After: ' . $r['retry']);
            header('Content-Type: text/plain; charset=utf-8');
            header('Cache-Control: no-store');
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
                echo "Too many requests. Please slow down and try again in " . $r['retry'] . " seconds.\n";
            }
            exit;
        } catch (\Throwable) {
            // a limiter that fails lets the request through
        }
    }

    /** The settings, with defaults. @return array{page_rate:int,search_rate:int} */
    public static function cfg(): array
    {
        $s = (array) ($GLOBALS['app_config']['security'] ?? ($GLOBALS['app_config']['app']['security'] ?? []));
        return ['page_rate' => (int) ($s['page_rate'] ?? 180), 'search_rate' => (int) ($s['search_rate'] ?? 20)];
    }

    /** Remove counters of finished windows. @return int files removed */
    public static function prune(): int
    {
        $n = 0;
        foreach (glob(dirname(__DIR__, 2) . '/storage/cache/rl/*') ?: [] as $f) {
            $isCrawler = str_starts_with(basename($f), 'crawler-');
            if (is_file($f) && (int) @filemtime($f) < time() - ($isCrawler ? 8 * 86400 : 3600) && @unlink($f)) {
                $n++;
            }
        }
        return $n;
    }
}
