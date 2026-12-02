<?php

declare(strict_types=1);

namespace App;

/**
 * Lightweight request statistics for Admin → System → Reliability & Jobs → Database and cache. It never touches the
 * database (a diagnostic that opens a connection would add to the problem it measures).
 *
 * Each request appends ONE short line to storage/logs/dbstats-YYYYMMDDHH.log when it ends:
 *
 *   unix_time | outcome | connections_opened | connect_attempts | connect_failures | connect_ms | queries | query_ms | slow_queries | cache | retries | endpoint | status | remote
 *
 * status is the HTTP status that was really sent. remote is a 6-character salted hash of the CONNECTING address
 * (REMOTE_ADDR, never a forwarded header, never the address itself): it only serves to tell whether requests arrive from
 * many addresses or from a few (a proxy or CDN in front of the site). The salt is random per installation and kept in
 * storage/cache, so the hash cannot be compared with anything outside this site.
 *
 * These are counts of THIS site's PHP requests: attempts made, connections that succeeded, attempts refused. They are
 * not the number of sessions open on the database server at a moment (that is read live by the Health check).
 *
 * outcome: ok (rendered), hit (answered from the page cache, no database), stale (page cache while the database was
 * refusing connections), dbdown (503 because the database could not be reached), cooldown (503 without trying: the
 * connection cooldown was active). Slow statements are written to storage/logs/slow-queries.log as the SQL text with
 * placeholders (never bound values), cut to 200 characters, and that file is cut at 256 KB.
 *
 * Files are one per hour and the newest 48 are kept, so the logs stay bounded whatever the traffic. Appending a line
 * of under 100 bytes with LOCK_EX is atomic enough for this purpose and costs microseconds.
 *
 * Standalone: loaded by includes/bootstrap.php before the autoloader and the database.
 */
final class DbStats
{
    public static int $opened = 0;
    public static int $attempts = 0;
    public static int $failures = 0;
    public static float $connectMs = 0.0;
    public static int $queries = 0;
    public static float $queryMs = 0.0;
    public static int $slow = 0;
    public static int $retries = 0;
    /** The HTTP status that was really sent (ErrorPages::recordFinal); 0 when not known. */
    public static int $status = 0;
    /** @var string request outcome, see the class comment */
    public static string $outcome = 'ok';
    public static string $cache = '-';
    private static bool $registered = false;

    /** Register the end-of-request write (once). */
    public static function register(): void
    {
        if (self::$registered || PHP_SAPI === 'cli') {
            return;
        }
        self::$registered = true;
        register_shutdown_function([self::class, 'flush']);
    }

    public static function dir(): string
    {
        return dirname(__DIR__) . '/storage/logs';
    }

    public static function flush(): void
    {
        try {
            $dir = self::dir();
            if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
                return;
            }
            $f = $dir . '/dbstats-' . date('YmdH') . '.log';
            $new = !is_file($f);
            $line = time() . '|' . self::$outcome . '|' . self::$opened . '|' . self::$attempts . '|' . self::$failures . '|' . (int) round(self::$connectMs)
                . '|' . self::$queries . '|' . (int) round(self::$queryMs) . '|' . self::$slow . '|' . self::$cache . '|' . self::$retries . '|' . self::endpoint()
                . '|' . (self::$status ?: (int) http_response_code()) . '|' . self::remoteTag() . "\n";
            @file_put_contents($f, $line, FILE_APPEND | LOCK_EX);
            if ($new) {
                self::prune();
            }
        } catch (\Throwable) {
            // statistics must never fail a request
        }
    }

    private static function remoteTag(): string
    {
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if ($ip === '') {
            return '-';
        }
        static $salt = null;
        if ($salt === null) {
            $f = dirname(__DIR__) . '/storage/cache/dbstats.salt';
            $salt = is_file($f) ? (string) @file_get_contents($f) : '';
            if (strlen($salt) < 16) {
                $salt = bin2hex(random_bytes(16));
                @file_put_contents($f, $salt, LOCK_EX);
            }
        }
        $private = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
        return ($private ? 'p' : 'x') . substr(hash_hmac('sha256', $ip, $salt), 0, 6);
    }

    /** A short, bounded name for the kind of request (never the full address): home, article, tag, sitemap, admin … */
    public static function endpoint(): string
    {
        if (PHP_SAPI === 'cli') {
            return 'cli';
        }
        $p = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        if ($p === '/' || $p === '') {
            return 'home';
        }
        if (preg_match('#sitemap[^/]*\.xml$|^/sitemap#', $p)) {
            return 'sitemap';
        }
        if (preg_match('#^/(article|category|tag|author|live|web-stories|web-story|search|page|gallery|feed|rss|admin|api|cron|comment-action|live-feed|like|share|newsletter|contact-us|robots|ads|favicon)\b#', $p, $m)) {
            return $m[1];
        }
        return 'other';
    }

    /** Remember that a statement was slow (SQL text only, never values). */
    public static function slow(string $sql, float $ms): void
    {
        self::$slow++;
        try {
            $f = self::dir() . '/slow-queries.log';
            if (is_file($f) && (int) @filesize($f) > 262144) {
                @rename($f, $f . '.1');
            }
            $sql = mb_substr((string) preg_replace('/\s+/', ' ', $sql), 0, 200);
            @file_put_contents($f, date('c') . '|' . (int) round($ms) . '|' . $sql . "\n", FILE_APPEND | LOCK_EX);
        } catch (\Throwable) {
        }
    }

    /** Keep the newest 48 hourly files. */
    private static function prune(): void
    {
        $files = glob(self::dir() . '/dbstats-*.log') ?: [];
        if (count($files) > 48) {
            sort($files);
            foreach (array_slice($files, 0, count($files) - 48) as $old) {
                @unlink($old);
            }
        }
    }

    /**
     * Totals over the last $hours hours.
     * @return array{requests:int,outcomes:array<string,int>,connections:int,attempts:int,failures:int,retries:int,max_attempts_per_second:int,by_endpoint:array<string,array<string,int>>,max_queries_per_request:int,avg_connect_ms:int,queries:int,avg_query_ms:float,slow:int,cache_hits:int,cache_misses:int,hit_ratio:?float,per_hour:array<string,array{requests:int,connections:int}>,max_per_second:int}
     */
    public static function summary(int $hours = 24): array
    {
        $out = ['requests' => 0, 'outcomes' => [], 'connections' => 0, 'attempts' => 0, 'failures' => 0, 'retries' => 0, 'avg_connect_ms' => 0, 'queries' => 0, 'avg_query_ms' => 0.0,
            'slow' => 0, 'cache_hits' => 0, 'cache_misses' => 0, 'hit_ratio' => null, 'per_hour' => [], 'max_per_second' => 0, 'max_attempts_per_second' => 0,
            'by_endpoint' => [], 'max_queries_per_request' => 0, 'by_status' => [], 'remotes' => 0, 'private_remote_share' => null, 'last_failure_at' => 0];
        $remotes = [];
        $privateN = 0;
        $since = time() - max(1, $hours) * 3600;
        $connMs = 0;
        $queryMs = 0;
        $perSecond = [];
        $attPerSecond = [];
        $files = glob(self::dir() . '/dbstats-*.log') ?: [];
        sort($files);
        foreach (array_slice($files, -max(1, $hours) - 1) as $f) {
            $fh = @fopen($f, 'rb');
            if ($fh === false) {
                continue;
            }
            while (($l = fgets($fh)) !== false) {
                $p = explode('|', rtrim($l));
                if (count($p) < 10 || (int) $p[0] < $since) {
                    continue;
                }
                $out['requests']++;
                $out['outcomes'][$p[1]] = ($out['outcomes'][$p[1]] ?? 0) + 1;
                $out['connections'] += (int) $p[2];
                $out['attempts'] += (int) $p[3];
                $out['failures'] += (int) $p[4];
                if ((int) $p[4] > 0) {
                    $out['last_failure_at'] = max($out['last_failure_at'], (int) $p[0]);
                }
                $connMs += (int) $p[5];
                $out['queries'] += (int) $p[6];
                $queryMs += (int) $p[7];
                $out['slow'] += (int) $p[8];
                if ($p[9] === 'hit') {
                    $out['cache_hits']++;
                } elseif ($p[9] === 'miss') {
                    $out['cache_misses']++;
                }
                $h = date('Y-m-d H:00', (int) $p[0]);
                $out['per_hour'][$h]['requests'] = ($out['per_hour'][$h]['requests'] ?? 0) + 1;
                $out['per_hour'][$h]['connections'] = ($out['per_hour'][$h]['connections'] ?? 0) + (int) $p[2];
                if ((int) $p[2] > 0) {
                    $perSecond[(int) $p[0]] = ($perSecond[(int) $p[0]] ?? 0) + (int) $p[2];
                }
                if ((int) $p[3] > 0) {
                    $attPerSecond[(int) $p[0]] = ($attPerSecond[(int) $p[0]] ?? 0) + (int) $p[3];
                }
                $out['retries'] += (int) ($p[10] ?? 0);
                $ep = preg_match('/^[a-z-]{1,20}$/', (string) ($p[11] ?? '')) ? (string) $p[11] : 'unknown';
                $e = $out['by_endpoint'][$ep] ?? ['requests' => 0, 'connections' => 0, 'failures' => 0, 'hits' => 0, 'queries' => 0];
                $e['requests']++;
                $e['connections'] += (int) $p[2];
                $e['failures'] += (int) $p[4];
                $e['queries'] += (int) $p[6];
                $e['hits'] += in_array($p[1], ['hit', 'stale'], true) ? 1 : 0;
                $out['by_endpoint'][$ep] = $e;
                $out['max_queries_per_request'] = max($out['max_queries_per_request'], (int) $p[6]);
                if (isset($p[12]) && (int) $p[12] > 0) {
                    $out['by_status'][(int) $p[12]] = ($out['by_status'][(int) $p[12]] ?? 0) + 1;
                }
                if (isset($p[13]) && $p[13] !== '-' && $p[13] !== '') {
                    $remotes[$p[13]] = true;
                    $privateN += str_starts_with($p[13], 'p') ? 1 : 0;
                }
            }
            fclose($fh);
        }
        $out['avg_connect_ms'] = $out['connections'] > 0 ? (int) round($connMs / $out['connections']) : 0;
        $out['avg_query_ms'] = $out['queries'] > 0 ? round($queryMs / $out['queries'], 2) : 0.0;
        $tot = $out['cache_hits'] + $out['cache_misses'];
        $out['hit_ratio'] = $tot > 0 ? round($out['cache_hits'] / $tot, 3) : null;
        $out['max_per_second'] = $perSecond === [] ? 0 : max($perSecond);
        $out['max_attempts_per_second'] = $attPerSecond === [] ? 0 : max($attPerSecond);
        ksort($out['by_status']);
        $out['remotes'] = count($remotes);
        $out['private_remote_share'] = $out['requests'] > 0 ? round($privateN / $out['requests'], 3) : null;
        uasort($out['by_endpoint'], static fn (array $a, array $b): int => $b['requests'] <=> $a['requests']);
        ksort($out['per_hour']);
        return $out;
    }

    /** @return list<array{at:string,ms:int,sql:string}> newest last */
    public static function slowQueries(int $limit = 20): array
    {
        $f = self::dir() . '/slow-queries.log';
        $rows = [];
        foreach (is_file($f) ? (array) @file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [] as $l) {
            $p = explode('|', $l, 3);
            if (count($p) === 3) {
                $rows[] = ['at' => $p[0], 'ms' => (int) $p[1], 'sql' => $p[2]];
            }
        }
        return array_slice($rows, -$limit);
    }

    /** Unix time of the last successful connection (the marker is touched at most every 30 s), or 0. */
    public static function lastConnected(): int
    {
        return (int) @filemtime(dirname(__DIR__) . '/storage/cache/db-last-ok');
    }

    public static function markConnected(): void
    {
        $f = dirname(__DIR__) . '/storage/cache/db-last-ok';
        if (!is_file($f) || time() - (int) @filemtime($f) >= 30) {
            @touch($f);
        }
    }
}
