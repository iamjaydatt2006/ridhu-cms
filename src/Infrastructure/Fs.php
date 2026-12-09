<?php

declare(strict_types=1);

namespace App\Infrastructure;

/**
 * The one filesystem write layer for updates, backups, restores and the standalone database tools.
 *
 * Every writer that must not produce a torn file goes through here:
 *  - writeAll() loops until every byte is out. fwrite() may legally write fewer bytes than asked and
 *    may return 0 for a transient stall (network/FUSE mount); a single call was the 1.9.0 update
 *    failure ("The disk is full: unpacking stopped." on a server with terabytes free). Retries are
 *    bounded so a genuinely full disk, an exceeded account quota or a broken handle still fails.
 *  - putFile() writes a whole string and proves the byte count (optionally locking); a short write
 *    returns false instead of silently leaving a partial file.
 *  - putJson() writes JSON to a temporary name and renames it over the target, so readers (crash
 *    recovery!) never see a torn record. Returns false — leaving the previous file untouched — when
 *    the write or the rename fails; callers decide whether that is fatal or a warning.
 *  - copyVerified() copies a file and proves the copy with the expected SHA-256 (when given) after
 *    a plain copy() (which never reports a short write honestly); copyAtomic() additionally renames
 *    the copy into place in the destination folder.
 *  - ensureDir() creates a folder recursively and proves it exists and is writable.
 *  - inside() is the path-traversal guard every recursive delete needs: it refuses anything that
 *    does not resolve (or would resolve) below one of the allowed roots.
 *
 * Failures are never hidden: lastError() carries the errno + message of the most recent failed call,
 * so an administrator sees the actual cause (ENOSPC, EDQUOT, EACCES, ...) instead of a guess.
 *
 * This class belongs to App\Infrastructure on purpose: the standalone loaders (tools/db-migrate.php,
 * install.php) require it directly — it depends on nothing else in the CMS.
 */
final class Fs
{
    /** @var array{message:string,errno:int}|null */
    private static ?array $lastError = null;

    /** The most recent failure of any method here (errno + message), or null after a clean run. */
    public static function lastError(): ?array
    {
        return self::$lastError;
    }

    private static function note(string $message): bool
    {
        self::$lastError = ['message' => $message, 'errno' => (int) (error_get_last()['type'] ?? 0)];
        return false;
    }

    /**
     * Write every byte of $data to $o, retrying after short and empty writes.
     * @param resource $o
     */
    public static function writeAll($o, string $data): bool
    {
        self::$lastError = null;
        $left = $data;
        $idle = 0;
        while ($left !== '') {
            if (!is_resource($o)) {
                return self::note('write target is not an open stream');
            }
            $w = @fwrite($o, $left);
            if ($w === false) {
                $e = error_get_last();
                return self::note('fwrite failed' . ($e !== null ? ': ' . preg_replace('/^fwrite\([^)]*\):\s*/', '', (string) $e['message']) : ''));
            }
            if ($w === 0) {
                if (++$idle > 5) {
                    return self::note('the filesystem accepted no bytes for a while (transient stall, quota or broken mount)');
                }
                usleep(20_000 * $idle);           // give a transient stall a moment to clear
                continue;
            }
            $left = substr($left, $w);
        }
        return true;
    }

    /** Write a whole string to $file and prove the byte count. False = nothing can be trusted at $file. */
    public static function putFile(string $file, string $data, bool $lock = false): bool
    {
        self::$lastError = null;
        $n = @file_put_contents($file, $data, $lock ? LOCK_EX : 0);
        if ($n !== strlen($data)) {
            $e = error_get_last();
            return self::note('could not write ' . basename($file) . ($e !== null ? ': ' . preg_replace('/^file_put_contents\([^)]*\):\s*/', '', (string) $e['message']) : ''));
        }
        return true;
    }

    /**
     * Atomically replace $file with $data (temporary name in the same folder + rename). A failed write
     * or rename returns false and leaves the previous file untouched — readers such as crash recovery
     * never see a torn record.
     */
    public static function putAtomic(string $file, string $data, bool $lock = false): bool
    {
        self::$lastError = null;
        $tmp = $file . '.tmp-' . bin2hex(random_bytes(4));
        if (!self::putFile($tmp, $data, $lock)) {
            @unlink($tmp);
            return false;
        }
        if (!@rename($tmp, $file)) {
            $e = error_get_last();
            @unlink($tmp);
            return self::note('could not move ' . basename($file) . ' into place' . ($e !== null ? ': ' . preg_replace('/^rename\([^)]*\):\s*/', '', (string) $e['message']) : ''));
        }
        return true;
    }

    /** Atomically replace $file with the JSON encoding of $value (see putAtomic()). */
    public static function putJson(string $file, mixed $value): bool
    {
        $json = json_encode($value, JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return self::note('the record could not be encoded as JSON');
        }
        return self::putAtomic($file, $json, true);
    }

    /**
     * Copy $src to $dest and prove the copy: with $expectedSha the copy must hash to it (a short copy
     * from copy() is caught here, never silently accepted). Without a hash the copy must at least
     * succeed and match the source size.
     */
    public static function copyVerified(string $src, string $dest, ?string $expectedSha = null): bool
    {
        self::$lastError = null;
        if (!@copy($src, $dest)) {
            return self::note('copy failed for ' . basename($src));
        }
        if ($expectedSha !== null) {
            $got = @hash_file('sha256', $dest);
            if ($got === false || !hash_equals($expectedSha, $got)) {
                @unlink($dest);
                return self::note('the copy of ' . basename($src) . ' does not match its expected checksum');
            }
        } elseif (@filesize($src) !== @filesize($dest)) {
            @unlink($dest);
            return self::note('the copy of ' . basename($src) . ' is shorter than the original');
        }
        return true;
    }

    /**
     * Copy $src to a temporary name inside $dest's folder, prove it (see copyVerified()), then rename
     * it over $dest. $dest keeps its previous content until the rename succeeds.
     */
    public static function copyAtomic(string $src, string $dest, ?string $expectedSha = null, ?int $mode = null): bool
    {
        self::$lastError = null;
        $dir = dirname($dest);
        if (!self::ensureDir($dir, 0755)) {
            return false;
        }
        $tmp = $dir . '/.' . basename($dest) . '.rsapp-' . bin2hex(random_bytes(4)) . '.tmp';
        if (!self::copyVerified($src, $tmp, $expectedSha)) {
            @unlink($tmp);
            return false;
        }
        if ($mode !== null) {
            @chmod($tmp, $mode);
        }
        if (!@rename($tmp, $dest)) {
            $e = error_get_last();
            @unlink($tmp);
            return self::note('could not move ' . basename($dest) . ' into place' . ($e !== null ? ': ' . preg_replace('/^rename\([^)]*\):\s*/', '', (string) $e['message']) : ''));
        }
        return true;
    }

    /** Create $dir recursively and prove it exists and is writable. */
    public static function ensureDir(string $dir, int $mode = 0755): bool
    {
        self::$lastError = null;
        if (!is_dir($dir) && !@mkdir($dir, $mode, true) && !is_dir($dir)) {
            $e = error_get_last();
            return self::note('the folder ' . basename($dir) . ' could not be created' . ($e !== null ? ': ' . preg_replace('/^mkdir\([^)]*\):\s*/', '', (string) $e['message']) : ''));
        }
        if (!is_writable($dir)) {
            return self::note('the folder ' . basename($dir) . ' is not writable');
        }
        return true;
    }

    /**
     * Is $path inside one of $roots (after resolving ".." and symlinks where the path exists)?
     * Used before any recursive delete: a staging path that escapes the backup/update area is never
     * removed. $path itself must be strictly below a root (never the root).
     */
    public static function inside(string $path, array $roots): bool
    {
        $real = realpath($path);
        if ($real === false) {
            // The path (or its tail) does not exist yet: resolve the deepest existing ancestor and
            // append the rest textually, still refusing ".." traversal above the root.
            $tail = [];
            $p = $path;
            while ($p !== '' && $p !== '.' && ($r = realpath($p)) === false) {
                $base = basename($p);
                if ($base === '..' || $base === '.') {
                    return false;
                }
                $tail[] = $base;
                $up = dirname($p);
                if ($up === $p) {
                    break;
                }
                $p = $up;
            }
            $real = $r === false ? $path : $r . '/' . implode('/', array_reverse($tail));
        }
        foreach ($roots as $root) {
            $rr = realpath($root);
            if ($rr !== false && ($real === $rr || str_starts_with($real, $rr . '/'))) {
                return $rr !== $real;
            }
        }
        return false;
    }

    /** Free bytes on the file system holding $path (null when the server cannot tell). */
    public static function free(string $path): ?int
    {
        $f = @disk_free_space(is_dir($path) ? $path : dirname($path));
        return $f === false ? null : (int) $f;
    }

    /** Human-readable size (the one formatter every admin message shares). */
    public static function human(int $b): string
    {
        $u = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        $n = (float) $b;
        while ($n >= 1024 && $i < 4) {
            $n /= 1024;
            $i++;
        }
        return ($i === 0 ? (string) $b : number_format($n, 1)) . ' ' . $u[$i];
    }
}
