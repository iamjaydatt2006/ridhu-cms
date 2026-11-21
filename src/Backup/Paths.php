<?php

declare(strict_types=1);

namespace App\Backup;

/**
 * Where the backup system keeps its files: storage/backups/ (outside the public part of the site: the PHP router,
 * .htaccess and the folder's own deny file all refuse web access). Archive names are random; the readable name only
 * appears in the download header.
 *
 *   archives/   finished, verified backups      <random>.zip
 *   incoming/   chunked uploads in progress     <token>.part
 *   work/       temporary build / restore space (cleaned up; stale entries removed after 24 h)
 *   journal/    restore journals (what was changed, so an interrupted restore can be rolled back)
 */
final class Paths
{
    public static function root(): string
    {
        return APP_ROOT . '/storage/backups';
    }

    public static function dir(string $sub): string
    {
        $d = self::root() . '/' . $sub;
        if (!is_dir($d) && !@mkdir($d, 0700, true) && !is_dir($d)) {
            throw new BackupException('The backup folder storage/backups/' . $sub . ' cannot be created. Make storage/ writable.');
        }
        self::protect();
        return $d;
    }

    /** Deny files for web servers that would otherwise serve storage/ (Apache; nginx is covered by docs/BACKUPS.md). */
    public static function protect(): void
    {
        $r = self::root();
        if (!is_dir($r)) {
            @mkdir($r, 0700, true);
        }
        if (!is_file($r . '/.htaccess')) {
            @file_put_contents($r . '/.htaccess', "Require all denied\nDeny from all\n");
        }
        if (!is_file($r . '/index.html')) {
            @file_put_contents($r . '/index.html', '');
        }
    }

    public static function archive(string $file): string
    {
        if (!preg_match('/^[a-f0-9]{32}\.zip$/', $file)) {
            throw new BackupException('Invalid backup file name.');
        }
        return self::dir('archives') . '/' . $file;
    }

    public static function randomName(string $ext = 'zip'): string
    {
        return bin2hex(random_bytes(16)) . '.' . $ext;
    }

    /**
     * This installation's secret signing key (storage/backups/installation.key, never in a backup, never shown).
     * Backups made here carry an HMAC over their checksum list; only a backup with a valid signature may write
     * application code on restore. A new server has a new key, so archives from elsewhere never install code
     * through the web interface.
     */
    private static function signingKey(): string
    {
        $f = self::root() . '/installation.key';
        $k = is_file($f) ? trim((string) @file_get_contents($f)) : '';
        if (!preg_match('/^[a-f0-9]{64}$/', $k)) {
            self::protect();
            $k = bin2hex(random_bytes(32));
            $tmp = $f . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (@file_put_contents($tmp, $k . "\n", LOCK_EX) === false || !@chmod($tmp, 0600) || !@rename($tmp, $f)) {
                @unlink($tmp);
                throw new BackupException('The installation key (storage/backups/installation.key) could not be written. Make storage/ writable.');
            }
            $k = trim((string) file_get_contents($f));          // another process may have won the race: use its key
        }
        return $k;
    }

    /** Public id of this installation (does not reveal the key). */
    public static function installationId(): string
    {
        return substr(hash('sha256', 'ridhu-installation|' . self::signingKey()), 0, 16);
    }

    /** HMAC-SHA256 binding a backup's id, parts and checksum list to this installation. */
    public static function signature(string $backupId, array $parts, string $checksumsSha256): string
    {
        return hash_hmac('sha256', 'ridhu-backup-v3|' . $backupId . '|' . implode(',', $parts) . '|' . $checksumsSha256, self::signingKey());
    }

    /** The manifest was signed by this installation and its checksum list is the one that was signed. */
    public static function signedHere(array $m): bool
    {
        $sig = (string) ($m['integrity']['signature'] ?? '');
        if ($sig === '' || (string) ($m['integrity']['installation'] ?? '') !== self::installationId()) {
            return false;
        }
        return hash_equals(self::signature((string) ($m['backup_id'] ?? ''), Catalog::manifestParts($m), (string) ($m['integrity']['checksums_sha256'] ?? '')), $sig);
    }

    /** Test hook (CLI tests only): pretend the disk has this many free bytes. */
    public static ?int $freeOverride = null;

    /** Free bytes on the disk that holds $path (null when unknown). */
    public static function free(string $path): ?int
    {
        if (self::$freeOverride !== null && PHP_SAPI === 'cli') {
            return self::$freeOverride;
        }
        $f = @disk_free_space(is_dir($path) ? $path : dirname($path));
        return $f === false ? null : (int) $f;
    }

    /** Recursively delete a directory that lies inside storage/backups/ or is a restore staging folder. */
    public static function rmTree(string $dir): void
    {
        $real = realpath($dir);
        if ($real === false || !is_dir($real)) {
            return;
        }
        $allowed = [realpath(self::root()), realpath(APP_ROOT . '/assets'), realpath(APP_ROOT . '/storage')];
        $ok = false;
        foreach ($allowed as $a) {
            if ($a !== false && str_starts_with($real, $a . '/')) { $ok = true; }
        }
        if (!$ok) {
            throw new BackupException('Refusing to delete a folder outside the backup areas.');
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($real, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($real);
    }

    /** Remove abandoned temporary files (older than $hours) from work/ and incoming/. */
    public static function cleanupStale(int $hours = 24): int
    {
        $n = 0;
        foreach (['work', 'incoming'] as $sub) {
            $d = self::root() . '/' . $sub;
            foreach (is_dir($d) ? (scandir($d) ?: []) : [] as $e) {
                if ($e === '.' || $e === '..') { continue; }
                $p = $d . '/' . $e;
                if (@filemtime($p) < time() - $hours * 3600 && !Lock::active()) {
                    is_dir($p) ? self::rmTree($p) : @unlink($p);
                    $n++;
                }
            }
        }
        return $n;
    }
}
