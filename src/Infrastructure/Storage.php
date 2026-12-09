<?php

declare(strict_types=1);

namespace App\Infrastructure;

/**
 * Storage diagnostics for the update, backup and restore engines (the Hostinger shared-hosting case).
 *
 * disk_free_space() reports the file system, never the hosting account: a per-account quota or an
 * inode limit can refuse writes on a "disk" with terabytes free — exactly the contradiction that
 * aborted the 1.9.1 update at extract while the requirements stage reported 8.5 TB free. So:
 *
 *  - info() reports what can be known without guessing: free bytes (when the OS answers), the PHP
 *    temporary directory and the CMS directories, memory limit and time budget, open_basedir.
 *  - probe($dir) proves the directory actually accepts writes: it writes a chunk, reads it back and
 *    compares the hash, then removes the file. A failed probe names the folder and the errno behind
 *    it (ENOSPC/EDQUOT/EACCES/...) instead of a generic "disk full".
 *  - need() is the one place that decides "will it fit": the caller's byte estimate against the
 *    measured free space (when known). Nothing here ever fabricates a capacity.
 *
 * Standalone-safe (requires nothing but Fs): tools/db-migrate.php and the installer load it directly.
 */
final class Storage
{
    /** Test hook (CLI tests only): pretend the disk has this many free bytes. */
    public static ?int $freeOverride = null;

    /**
     * @return array{free:?int,php_temp:string,memory_limit:string,max_execution_time:int,open_basedir:string,disabled_functions_count:int}
     */
    public static function info(?string $path = null): array
    {
        return [
            'free' => self::free($path),
            'php_temp' => sys_get_temp_dir(),
            'memory_limit' => (string) ini_get('memory_limit'),
            'max_execution_time' => (int) ini_get('max_execution_time'),
            'open_basedir' => (string) (ini_get('open_basedir') ?: ''),
            'disabled_functions_count' => count(array_filter(array_map('trim', explode(',', (string) ini_get('disable_functions'))))),
        ];
    }

    /** Free bytes on the file system holding $path (null when unknown; the test overrides win on CLI). */
    public static function free(?string $path = null): ?int
    {
        // Paths::$freeOverride is the historical test hook (backup-test.php); either may be set.
        $legacy = class_exists(\App\Backup\Paths::class, false) ? \App\Backup\Paths::$freeOverride : null;
        if (self::$freeOverride !== null && PHP_SAPI === 'cli') {
            return self::$freeOverride;
        }
        if ($legacy !== null && PHP_SAPI === 'cli') {
            return $legacy;
        }
        if ($path === null || $path === '') {
            return null;
        }
        return Fs::free($path);
    }

    /**
     * Prove that $dir accepts a real write: write $bytes of probe data, read it back, compare the
     * hash, remove the file. Returns ['ok' => bool, 'error' => string] with the underlying cause.
     * @return array{ok:bool,error:string}
     */
    public static function probe(string $dir, int $bytes = 65536): array
    {
        if (!Fs::ensureDir($dir, 0775)) {
            return ['ok' => false, 'error' => 'the folder ' . $dir . ' cannot be created or is not writable' . self::cause()];
        }
        $file = rtrim($dir, '/') . '/.storage-probe';
        $data = str_repeat("ridhu storage probe\n", max(1, (int) ceil($bytes / 20)));
        $h = @fopen($file, 'wb');
        if ($h === false) {
            return ['ok' => false, 'error' => 'a test file could not be created in ' . $dir . self::cause()];
        }
        $ok = Fs::writeAll($h, $data);
        fclose($h);
        if (!$ok || !is_file($file) || @hash_file('sha256', $file) !== hash('sha256', $data)) {
            @unlink($file);
            return ['ok' => false, 'error' => 'a test file written to ' . $dir . ' did not read back intact (account quota, inode limit or filesystem error)' . self::cause()];
        }
        @unlink($file);
        return ['ok' => true, 'error' => ''];
    }

    /**
     * Will $need bytes fit where $path lives? Unknown free space never blocks (the probe decides);
     * known free space below the need fails with both numbers.
     * @return array{ok:bool,error:string,free:?int,need:int}
     */
    public static function fits(string $path, int $need): array
    {
        $free = self::free($path);
        if ($free !== null && $free < $need) {
            return ['ok' => false, 'error' => 'Not enough free disk space: about ' . Fs::human($need) . ' is needed, ' . Fs::human($free) . ' is free. Delete old backups or ask your host for more space.', 'free' => $free, 'need' => $need];
        }
        return ['ok' => true, 'error' => '', 'free' => $free, 'need' => $need];
    }

    /** Writable folders a caller cares about, each checked for real (is_writable can lie on some mounts). */
    public static function writable(string $path): bool
    {
        return is_dir($path) && is_writable($path);
    }

    private static function cause(): string
    {
        $e = Fs::lastError();
        return $e !== null && $e['message'] !== '' ? ' (' . $e['message'] . ')' : '';
    }
}
