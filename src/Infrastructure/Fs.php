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
            error_clear_last();                   // so the cause below is this write's, never an earlier warning's
            $w = @fwrite($o, $left);
            if ($w === false) {
                $e = error_get_last();
                if ($e !== null) {
                    return self::note('fwrite failed: ' . preg_replace('/^fwrite\([^)]*\):\s*/', '', (string) $e['message']));
                }
                // PHP reports every failed write() with a notice except EINTR (main/streams/plain_wrapper.c): a
                // signal stopped the call before it wrote a byte. That is transient, not a full disk; the 1.10.1
                // update failed here on Hostinger. Retried like a stall, with the same bound.
                if (++$idle > 5) {
                    return self::note('the write was interrupted repeatedly without an error (EINTR: stopped by a signal before any byte was written)');
                }
                usleep(20_000 * $idle);
                continue;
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

    /**
     * The cause PHP reported for the call that just failed (its function prefix removed), '' when it reported none.
     * Every method clears PHP's last error before its own calls, so this is never an earlier, unrelated warning.
     */
    private static function cause(): string
    {
        $e = error_get_last();
        return $e !== null ? ': ' . (string) preg_replace('/^[a-z_]+\([^)]*\):\s*/i', '', (string) $e['message']) : '';
    }

    /**
     * Run one filesystem call that returns false on failure, again when a signal interrupted it (EINTR: "Interrupted
     * system call"). Web server PHP processes install signal handlers without SA_RESTART (LiteSpeed's lsapi does for
     * SIGPIPE and SIGUSR1), so on a network filesystem a call can be stopped half-way. Any other failure is final.
     * After a false return, cause() names the failure.
     * @param callable():bool $op
     */
    private static function retried(callable $op): bool
    {
        for ($i = 1; ; $i++) {
            error_clear_last();
            if ($op()) {
                return true;
            }
            $e = error_get_last();
            if ($i > 5 || $e === null || stripos((string) $e['message'], 'Interrupted system call') === false) {
                return false;
            }
            usleep(20_000 * $i);
        }
    }

    /** Rename $from to $to (atomic on one filesystem), retried when interrupted. */
    public static function move(string $from, string $to): bool
    {
        self::$lastError = null;
        if (!self::retried(static fn (): bool => @rename($from, $to))) {
            return self::note('could not move ' . basename($from) . ' to ' . basename($to) . self::cause());
        }
        return true;
    }

    /** Delete the file $file; a file that is already gone counts as deleted. */
    public static function remove(string $file): bool
    {
        self::$lastError = null;
        if (!is_file($file) && !is_link($file)) {
            return true;
        }
        if (!self::retried(static fn (): bool => @unlink($file)) && (is_file($file) || is_link($file))) {
            return self::note('could not delete ' . basename($file) . self::cause());
        }
        return true;
    }

    /**
     * Write a whole string to $file and prove the byte count. False = nothing can be trusted at $file. Written through
     * writeAll(), so short, stalled and interrupted writes are handled the same way everywhere ($lock: LOCK_EX while
     * writing, as file_put_contents() does).
     */
    public static function putFile(string $file, string $data, bool $lock = false): bool
    {
        self::$lastError = null;
        error_clear_last();
        $h = @fopen($file, $lock ? 'cb' : 'wb');
        if ($h === false) {
            return self::note('could not write ' . basename($file) . self::cause());
        }
        $ok = true;
        if ($lock && (!flock($h, LOCK_EX) || !ftruncate($h, 0))) {
            $ok = self::note('could not lock ' . basename($file) . ' for writing' . self::cause());
        }
        if ($ok && !self::writeAll($h, $data)) {
            $ok = self::note('could not write ' . basename($file) . ': ' . (self::$lastError['message'] ?? 'unknown cause'));
        }
        if ($lock) {
            flock($h, LOCK_UN);
        }
        error_clear_last();
        if (!fclose($h) && $ok) {
            $ok = self::note('could not finish writing ' . basename($file) . self::cause());
        }
        clearstatcache(true, $file);
        if ($ok && !$lock && @filesize($file) !== strlen($data)) {
            $ok = self::note('could not write ' . basename($file) . ': ' . (int) @filesize($file) . ' of ' . strlen($data) . ' bytes are on disk');
        }
        return $ok;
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
        if (!self::move($tmp, $file)) {
            $why = self::$lastError;
            @unlink($tmp);
            self::$lastError = $why;
            return false;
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
     * Copy $src to $dest and prove the copy. Streamed in 1 MB chunks through writeAll() (PHP's copy() reports an
     * interrupted or short write without a cause, and hides which side failed). With $expectedSha the file on disk
     * must hash to it; without, its size must equal the bytes read and the source's size.
     */
    public static function copyVerified(string $src, string $dest, ?string $expectedSha = null): bool
    {
        self::$lastError = null;
        error_clear_last();
        $in = @fopen($src, 'rb');
        if ($in === false) {
            return self::note('could not open ' . basename($src) . ' for copying' . self::cause());
        }
        error_clear_last();
        $out = @fopen($dest, 'wb');
        if ($out === false) {
            fclose($in);
            return self::note('could not create ' . basename($dest) . self::cause());
        }
        $n = 0;
        $ok = true;
        $empty = 0;
        while ($ok && !feof($in)) {
            error_clear_last();
            $c = @fread($in, 1048576);
            if ($c === false || ($c === '' && ++$empty > 5)) {
                $ok = self::note('could not read ' . basename($src) . self::cause());
                break;
            }
            if ($c === '') {
                continue;
            }
            $n += strlen($c);
            if (!self::writeAll($out, $c)) {
                $ok = self::note('could not write ' . basename($dest) . ': ' . (self::$lastError['message'] ?? 'unknown cause'));
            }
        }
        fclose($in);
        error_clear_last();
        if (!fclose($out) && $ok) {
            $ok = self::note('could not finish writing ' . basename($dest) . self::cause());
        }
        clearstatcache(true, $dest);
        if ($ok && $expectedSha !== null) {
            $got = @hash_file('sha256', $dest);
            if ($got === false || !hash_equals($expectedSha, $got)) {
                $ok = self::note('the copy of ' . basename($src) . ' does not match its expected checksum');
            }
        } elseif ($ok && (@filesize($dest) !== $n || @filesize($src) !== $n)) {
            $ok = self::note('the copy of ' . basename($src) . ' does not have the size of the original');
        }
        if (!$ok) {
            @unlink($dest);
        }
        return $ok;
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
        if (!self::retried(static fn (): bool => @rename($tmp, $dest))) {
            $why = 'could not move ' . basename($dest) . ' into place' . self::cause();
            @unlink($tmp);
            return self::note($why);
        }
        return true;
    }

    /** Create $dir recursively and prove it exists and is writable. */
    public static function ensureDir(string $dir, int $mode = 0755): bool
    {
        self::$lastError = null;
        if (!is_dir($dir) && !self::retried(static fn (): bool => @mkdir($dir, $mode, true) || is_dir($dir))) {
            return self::note('the folder ' . basename($dir) . ' could not be created' . self::cause());
        }
        if (!is_dir($dir)) {
            return self::note('the path ' . basename($dir) . ' exists but is not a folder');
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
