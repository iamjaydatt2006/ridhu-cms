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
            'php' => PHP_VERSION,
            'cms' => class_exists(Cms::class) ? Cms::VERSION : '',
        ];
        try {
            $f = self::file();
            $dir = dirname($f);
            if (!is_dir($dir)) {
                @mkdir($dir, 0750, true);
            }
            if (is_file($f) && (int) @filesize($f) > self::MAX_BYTES) {
                @rename($f, $f . '.1');
            }
            @file_put_contents($f, json_encode($rec, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n", FILE_APPEND | LOCK_EX);
            @chmod($f, 0640);
        } catch (\Throwable) {
        }
        return $rec;
    }

    /** Newest first. @return list<array<string,mixed>> */
    public static function recent(int $limit = 100): array
    {
        $out = [];
        foreach ([self::file(), self::file() . '.1'] as $f) {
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
        @unlink(self::file() . '.1');
    }

    /** The database password (and passwords in DSN-like text) never reach the log. */
    public static function redact(string $s): string
    {
        $pass = (string) (($GLOBALS['app_config']['db']['pass'] ?? ''));
        if (strlen($pass) >= 4) {
            $s = str_replace($pass, '[redacted]', $s);
        }
        return (string) preg_replace('/(password|passwd|pwd|secret|token)(\s*[=:]\s*)(\S+)/i', '$1$2[redacted]', $s);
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
