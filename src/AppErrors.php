<?php

declare(strict_types=1);

namespace App;

/**
 * Application errors (uncaught exceptions and fatal PHP errors), kept privately so an administrator can see what
 * went wrong without server access: Admin → System → Error Pages → Application errors.
 *
 * Every error gets a short reference code. The 500 page shows the code (visitors) and, to a signed-in administrator,
 * the error class, message and the file and line where it happened. The full record (stack of file:line frames, no
 * argument values, the request path without its query string, the user id) is a JSON line in
 * storage/logs/app-errors.log. storage/ is denied to the web; the file is rotated at 1 MB (one old file is kept).
 *
 * Nothing secret is stored: the database password from the configuration is replaced in messages, and messages are
 * cut at 1000 characters. No database is needed to record an error (the database may be the error).
 */
final class AppErrors
{
    private const MAX_BYTES = 1048576;

    public static function file(): string
    {
        return dirname(__DIR__) . '/storage/logs/app-errors.log';
    }

    /** @param \Throwable|array{message?:string,file?:string,line?:int,type?:int} $e @return array<string,mixed> the stored record */
    public static function record(\Throwable|array $e): array
    {
        $root = dirname(__DIR__);
        $rel = static fn (string $f): string => str_starts_with($f, $root . '/') ? substr($f, strlen($root) + 1) : basename($f);
        if ($e instanceof \Throwable) {
            $class = get_class($e);
            $msg = $e->getMessage();
            $file = $e->getFile();
            $line = $e->getLine();
            $frames = [];
            foreach (array_slice($e->getTrace(), 0, 15) as $f) {
                $frames[] = (isset($f['file']) ? $rel((string) $f['file']) . ':' . (int) ($f['line'] ?? 0) : '[internal]')
                    . ' ' . (isset($f['class']) ? $f['class'] . ($f['type'] ?? '::') : '') . ($f['function'] ?? '') . '()';
            }
            if ($e->getPrevious() !== null) {
                $p = $e->getPrevious();
                $frames[] = 'caused by ' . get_class($p) . ': ' . mb_substr($p->getMessage(), 0, 300) . ' @ ' . $rel($p->getFile()) . ':' . $p->getLine();
            }
        } else {
            $class = 'PHP fatal error';
            $msg = (string) ($e['message'] ?? '');
            $file = (string) ($e['file'] ?? '');
            $line = (int) ($e['line'] ?? 0);
            $frames = [];
        }
        $rec = [
            'ref' => strtoupper(bin2hex(random_bytes(4))),
            'at' => date('c'),
            'class' => $class,
            'message' => self::redact(mb_substr($msg, 0, 1000)),
            'where' => $rel($file) . ':' . $line,
            'trace' => array_map([self::class, 'redact'], $frames),
            'method' => substr(strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? (PHP_SAPI === 'cli' ? 'CLI' : 'GET'))), 0, 8),
            'path' => mb_substr((string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?? ''), 0, 300),
            'query_keys' => array_slice(array_keys((array) $_GET), 0, 10),       // the names only: values can be secrets
            'user' => self::userId(),
            'request_id' => self::requestId(),
            'cf_ray' => self::cfRay(),
            'severity' => 'critical',
            'category' => self::categoryOf($e, $msg, $file),
            'status' => 500,
            'php' => PHP_VERSION,
            'cms' => class_exists(Cms::class) ? Cms::VERSION : '',
        ];
        self::write($rec);
        return $rec;
    }


    /**
     * An operational event that is not an exception: a failed database connection, a slow request, a job that ran
     * out of retries, a failed login caused by the infrastructure. Same file, same rotation, same redaction as the
     * errors, so Admin → System → Reliability reads one source. Never throws: logging cannot cause a failure.
     *
     * @param string $category database|php|auth|cron|job|api|smtp|upload|media|update|permission|cache|slow|http
     * @param string $severity info|warning|error|critical
     * @param array<string,scalar|array<mixed>|null> $context short facts (never secrets: values are redacted)
     * @return array<string,mixed> the stored record (with its 'ref')
     */
    public static function event(string $category, string $severity, string $message, array $context = [], int $status = 0): array
    {
        $rec = ['ref' => '', 'at' => date('c')];
        try {
            $root = dirname(__DIR__);
            $ctx = [];
            foreach (array_slice($context, 0, 12, true) as $k => $v) {
                if (preg_match('/token|secret|passw|pwd|authorization|api[_-]?key|cookie|credential/i', (string) $k)) {
                    $ctx[(string) $k] = '[redacted]';              // a value stored under a secret-looking name never reaches the log
                    continue;
                }
                $ctx[(string) $k] = is_scalar($v) || $v === null ? self::redact(mb_substr((string) $v, 0, 300)) : self::redact(mb_substr((string) json_encode($v, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), 0, 300));
            }
            $rec = [
                'ref' => strtoupper(bin2hex(random_bytes(4))),
                'at' => date('c'),
                'class' => 'event:' . $category,
                'message' => self::redact(mb_substr($message, 0, 1000)),
                'where' => '',
                'trace' => [],
                'method' => substr(strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? (PHP_SAPI === 'cli' ? 'CLI' : 'GET'))), 0, 8),
                'path' => mb_substr((string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?? ''), 0, 300),
                'request_id' => self::requestId(),
                'cf_ray' => self::cfRay(),
                'severity' => in_array($severity, ['info', 'warning', 'error', 'critical'], true) ? $severity : 'error',
                'category' => $category,
                'status' => $status,
                'context' => $ctx,
                'php' => PHP_VERSION,
                'cms' => class_exists(Cms::class) ? Cms::VERSION : '',
            ];
            unset($root);
            self::write($rec);
        } catch (\Throwable) {
        }
        return $rec;
    }

    /** Cloudflare's per-request id from the CF-Ray header (1.9.1): recorded on error events so an administrator can find the matching Cloudflare Security Event. '' when the request did not pass Cloudflare. */
    public static function cfRay(): string
    {
        $v = (string) ($_SERVER['HTTP_CF_RAY'] ?? '');
        return preg_match('/^[A-Za-z0-9-]{8,40}$/', $v) === 1 ? $v : '';
    }

    /** One id per request (the X-Request-Id header, set in includes/bootstrap.php) so a log line, a page and a reported error refer to the same request. */
    public static function requestId(): string
    {
        static $id = null;
        if ($id === null) {
            $in = (string) ($_SERVER['HTTP_X_REQUEST_ID'] ?? '');
            $id = preg_match('/^[A-Za-z0-9._-]{8,64}$/', $in) === 1 ? $in : bin2hex(random_bytes(8));
        }
        return $id;
    }

    /** Append one JSON line; rotate at 1 MB keeping three old files. Failures are swallowed. @param array<string,mixed> $rec */
    private static function write(array $rec): void
    {
        try {
            $f = self::file();
            $dir = dirname($f);
            if (!is_dir($dir)) {
                @mkdir($dir, 0750, true);
            }
            if (is_file($f) && (int) @filesize($f) > self::MAX_BYTES) {
                @unlink($f . '.3');
                foreach ([2, 1] as $n) {
                    if (is_file($f . '.' . $n)) {
                        @rename($f . '.' . $n, $f . '.' . ($n + 1));
                    }
                }
                @rename($f, $f . '.1');
            }
            @file_put_contents($f, json_encode($rec, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n", FILE_APPEND | LOCK_EX);
            @chmod($f, 0640);
        } catch (\Throwable) {
        }
    }

    /**
     * Event counts since $since (unix time) by category and, for HTTP-related ones, status. Reads only the newest
     * ~400 KB of the log, so it is cheap enough for the admin page (never run per public request).
     *
     * @return array{total:int,by_category:array<string,int>,by_status:array<int,int>,by_severity:array<string,int>,last:array<string,array<string,mixed>>}
     */
    public static function summary(int $since): array
    {
        $out = ['total' => 0, 'by_category' => [], 'by_status' => [], 'by_severity' => [], 'last' => []];
        foreach ([self::file(), self::file() . '.1'] as $f) {
            if (!is_file($f)) {
                continue;
            }
            $size = (int) @filesize($f);
            $fh = @fopen($f, 'rb');
            if ($fh === false) {
                continue;
            }
            $cut = max(0, $size - 400000);
            fseek($fh, $cut);
            if ($cut > 0) {
                fgets($fh);                                  // drop the partial first line
            }
            while (($l = fgets($fh)) !== false) {
                $r = json_decode($l, true);
                if (!is_array($r) || !isset($r['at']) || strtotime((string) $r['at']) < $since) {
                    continue;
                }
                $cat = (string) ($r['category'] ?? 'php');
                $out['total']++;
                $out['by_category'][$cat] = ($out['by_category'][$cat] ?? 0) + 1;
                $sev = (string) ($r['severity'] ?? 'error');
                $out['by_severity'][$sev] = ($out['by_severity'][$sev] ?? 0) + 1;
                if (!empty($r['status'])) {
                    $out['by_status'][(int) $r['status']] = ($out['by_status'][(int) $r['status']] ?? 0) + 1;
                }
                $out['last'][$cat] = $r;
            }
            fclose($fh);
        }
        return $out;
    }

    /** database for anything raised by or about the database layer (PDO, the connection manager, SQLSTATE text), else php. */
    private static function categoryOf(\Throwable|array $e, string $msg, string $file): string
    {
        if ($e instanceof \PDOException || str_contains($msg, 'SQLSTATE[') || preg_match('#/src/(Database|DbConnection|DbStatement)\.php$#', $file) === 1
            || str_contains($msg, 'Database not initialised') || str_contains($msg, 'server has gone away')) {
            return 'database';
        }
        return 'php';
    }

    /**
     * The recorded errors of the last $hours hours grouped by what they are (category, class, file and line, the first
     * words of the message without numbers), most frequent first: 247 records are usually a handful of causes.
     * @return list<array{count:int,category:string,class:string,where:string,message:string,first:string,last:string,ref:string}>
     */
    public static function groups(int $hours = 24, int $limit = 15): array
    {
        $since = time() - $hours * 3600;
        $g = [];
        foreach (self::recent(3000) as $r) {
            if (strtotime((string) ($r['at'] ?? '')) < $since) {
                continue;
            }
            $sig = (string) ($r['category'] ?? 'php') . '|' . (string) $r['class'] . '|' . (string) $r['where'] . '|'
                . mb_substr((string) preg_replace('/\d+/', 'N', (string) $r['message']), 0, 80);
            if (!isset($g[$sig])) {
                $g[$sig] = ['count' => 0, 'category' => (string) ($r['category'] ?? 'php'), 'class' => (string) $r['class'], 'where' => (string) $r['where'],
                    'message' => mb_substr((string) $r['message'], 0, 200), 'first' => (string) $r['at'], 'last' => (string) $r['at'], 'ref' => (string) $r['ref']];
            }
            $g[$sig]['count']++;
            $g[$sig]['first'] = (string) $r['at'];       // recent() is newest first
        }
        usort($g, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);
        return array_slice($g, 0, $limit);
    }

    /** Newest first. @return list<array<string,mixed>> */
    public static function recent(int $limit = 100): array
    {
        $out = [];
        foreach ([self::file(), self::file() . '.1', self::file() . '.2', self::file() . '.3'] as $f) {
            if (!is_file($f)) {
                continue;
            }
            $lines = @file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            foreach (array_reverse($lines) as $l) {
                $r = json_decode($l, true);
                if (is_array($r) && isset($r['ref'])) {
                    $out[] = $r;
                    if (count($out) >= $limit) {
                        return $out;
                    }
                }
            }
        }
        return $out;
    }

    public static function find(string $ref): ?array
    {
        foreach (self::recent(2000) as $r) {
            if (hash_equals((string) $r['ref'], strtoupper($ref))) {
                return $r;
            }
        }
        return null;
    }

    public static function clear(): void
    {
        @unlink(self::file());
        foreach ([1, 2, 3] as $n) {
            @unlink(self::file() . '.' . $n);
        }
    }

    /** The database password (and passwords in DSN-like text) never reach the log. */
    public static function redact(string $s): string
    {
        $pass = (string) (($GLOBALS['app_config']['db']['pass'] ?? ''));
        if (strlen($pass) >= 4) {
            $s = str_replace($pass, '[redacted]', $s);
        }
        $s = (string) preg_replace('/(bearer|basic)(\s+)[A-Za-z0-9._~+\/=-]{8,}/i', '$1$2[redacted]', $s);
        $s = (string) preg_replace('/(access_token|refresh_token|api[_-]?key|authorization|password|passwd|pwd|secret|token)("?\s*[=:]\s*"?)([^\s"&,]+)/i', '$1$2[redacted]', $s);
        return $s;
    }

    private static function userId(): ?int
    {
        try {
            return session_status() === PHP_SESSION_ACTIVE && class_exists(Auth::class, false) ? Auth::id() : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** Signed-in administrator of this request (only when the session is already open; never starts one). */
    public static function viewerIsAdmin(): bool
    {
        try {
            return session_status() === PHP_SESSION_ACTIVE && class_exists(Auth::class, false) && Auth::id() !== null && Auth::isAdmin();
        } catch (\Throwable) {
            return false;
        }
    }
}
