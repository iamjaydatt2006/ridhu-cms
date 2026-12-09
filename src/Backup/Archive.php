<?php

declare(strict_types=1);

namespace App\Backup;

use ZipArchive;

/**
 * Writing and reading backup archives (ZIP; optional AES-256 per entry via libzip, the WinZip AE-2 format that
 * 7-Zip and most archivers open with the password).
 *
 * Layout:
 *   manifest.json                     what the backup contains (never encrypted, holds no secrets)
 *   database/database.sql             the dump (DatabaseDump format)
 *   configuration/settings.json       environment and identity summary (no credentials)
 *   files/uploads/…                   assets/uploads
 *   files/media-trash/…               storage/media-trash
 *   configuration/brand.json          config/brand.php as data (scalar values only; written back as PHP by the CMS)
 *   integrity/checksums.sha256        "<sha256>  <entry>" for every entry except the manifest and this file
 *   integrity/password-check          (encrypted backups) known text, to tell a wrong password from damage
 */
final class Archive
{
    public const FORMAT = 'ridhu-cms-backup';
    public const FORMAT_VERSION = 3;   // 3: application files, file inventory, installation signature, website identity, contents; 2: scope, secrets policy; 1: read as full (legacy) backups
    public const PASSWORD_CHECK = 'ridhu-cms backup password check';
    public const MIN_PASSWORD = 10;

    /**
     * @param array<string,string> $diskEntries entry => absolute file (read from disk when the archive is closed)
     * @param array<string,string> $stringEntries entry => content
     * @param callable(float):void|null $tick 0..1 while compressing
     */
    public static function write(string $dest, array $diskEntries, array $stringEntries, ?string $password, ?callable $tick = null): void
    {
        $z = new ZipArchive();
        if ($z->open($dest, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            throw new BackupException('The archive could not be created.');
        }
        $enc = static function (string $entry) use ($z, $password): void {
            if ($password !== null && $entry !== 'manifest.json') {
                if (!$z->setEncryptionName($entry, ZipArchive::EM_AES_256, $password)) {
                    throw new BackupException('AES-256 encryption is not available on this server.');
                }
            }
        };
        foreach ($stringEntries as $entry => $content) {
            $z->addFromString($entry, $content);
            $z->setCompressionName($entry, ZipArchive::CM_DEFLATE);
            $enc($entry);
        }
        foreach ($diskEntries as $entry => $file) {
            if (!$z->addFile($file, $entry)) {
                $z->close();
                throw new BackupException('A file could not be added to the archive: ' . $entry);
            }
            if (!Catalog::stored($entry)) {
                $z->setCompressionName($entry, ZipArchive::CM_DEFLATE);
            } elseif ($password !== null) {
                // libzip 1.11 writes stored + AES entries that fail its own consistency check: use the fastest deflate
                $z->setCompressionName($entry, ZipArchive::CM_DEFLATE, 1);
            } else {
                $z->setCompressionName($entry, ZipArchive::CM_STORE);
            }
            $z->setExternalAttributesName($entry, ZipArchive::OPSYS_UNIX, ((fileperms($file) & 0777) | 0100000) << 16);   // regular file + mode
            $enc($entry);
        }
        if ($tick !== null && method_exists($z, 'registerProgressCallback')) {
            $z->registerProgressCallback(0.02, static function (float $r) use ($tick): void { $tick($r); });
        }
        if (!@$z->close()) {
            @unlink($dest);
            throw new BackupException('Writing the archive failed (a file changed or vanished while it was being copied, or the disk is full).');
        }
    }

    /**
     * Read every entry back and compare it with its SHA-256 (streamed, constant memory).
     * @param array<string,string> $expected entry => sha256
     * @return list<string> problems (empty = intact)
     */
    public static function verify(string $file, array $expected, ?string $password, ?callable $tick = null): array
    {
        $z = new ZipArchive();
        if ($z->open($file, ZipArchive::CHECKCONS | ZipArchive::RDONLY) !== true) {
            return ['The archive is not a valid ZIP file or is damaged.'];
        }
        if ($password !== null) { $z->setPassword($password); }
        $problems = [];
        $i = 0;
        $n = count($expected);
        foreach ($expected as $entry => $sha) {
            $got = self::hashEntry($z, $entry);
            if ($got === null) {
                $problems[] = 'Missing or unreadable entry: ' . $entry;
            } elseif (!hash_equals($sha, $got)) {
                $problems[] = 'Checksum mismatch: ' . $entry;
            }
            if (count($problems) > 50) { $problems[] = '…more problems not listed.'; break; }
            if ($tick !== null && (++$i % 25 === 0 || $i === $n)) { $tick($i / max(1, $n)); }
        }
        $z->close();
        return $problems;
    }

    public static function hashEntry(ZipArchive $z, string $entry): ?string
    {
        $s = @$z->getStream($entry);
        if ($s === false) {
            return null;
        }
        $h = hash_init('sha256');
        $ok = true;
        while (!feof($s)) {
            $chunk = @fread($s, 1048576);
            if ($chunk === false) { $ok = false; break; }
            hash_update($h, $chunk);
        }
        fclose($s);
        // libzip reports CRC / decryption errors on the archive after reading
        return $ok && $z->status === ZipArchive::ER_OK ? hash_final($h) : null;
    }

    /** "<sha>  <entry>" lines → map */
    public static function parseChecksums(string $text): array
    {
        $out = [];
        foreach (preg_split('/\R/', trim($text)) ?: [] as $l) {
            if (preg_match('/^([a-f0-9]{64})  (.+)$/', $l, $m)) { $out[$m[2]] = $m[1]; }
        }
        return $out;
    }

    /**
     * Write every byte of $data to $o, retrying after short and empty writes. PHP's fwrite() is
     * allowed to write fewer bytes than requested, and a single call that makes no progress at all
     * is not proof the disk is full (it can be an interrupted write on a network or FUSE mount), so
     * one call is never enough: 1.9.1 compared the byte counts once and reported "The disk is full"
     * on a server with terabytes free, aborting the 1.9.1 update at the extract stage. Retries are
     * bounded so a genuinely full disk, an exceeded account quota or a broken handle still fails.
     * @param resource $o
     */
    public static function writeAll($o, string $data): bool
    {
        $left = $data;
        $idle = 0;
        while ($left !== '') {
            if (!is_resource($o)) {
                return false;                    // a closed handle would only warn; fail cleanly instead
            }
            $w = @fwrite($o, $left);
            if ($w === false) {
                return false;
            }
            if ($w === 0) {
                if (++$idle > 5) {
                    return false;
                }
                usleep(20000 * $idle);           // give a transient stall a moment to clear
                continue;
            }
            $left = substr($left, $w);
        }
        return true;
    }

    /** Copy one entry to a file, checking its SHA-256 on the way. */
    public static function extract(ZipArchive $z, string $entry, string $dest, string $sha, int $maxBytes): void
    {
        $s = @$z->getStream($entry);
        if ($s === false) {
            throw new BackupException('An entry of the backup cannot be read: ' . $entry);
        }
        if (!is_dir(dirname($dest)) && !@mkdir(dirname($dest), 0755, true) && !is_dir(dirname($dest))) {
            fclose($s);
            throw new BackupException('A folder could not be created while unpacking.');
        }
        $o = fopen($dest, 'xb');
        if ($o === false) {
            fclose($s);
            throw new BackupException('A file could not be written while unpacking: ' . $entry);
        }
        $h = hash_init('sha256');
        $n = 0;
        while (!feof($s)) {
            $c = fread($s, 1048576);
            if ($c === false) { break; }
            $n += strlen($c);
            if ($n > $maxBytes) {                         // larger than the archive said: refuse (zip bomb)
                fclose($s); fclose($o); @unlink($dest);
                throw new BackupException('An entry is larger than its declared size: ' . $entry);
            }
            hash_update($h, $c);
            if (!self::writeAll($o, $c)) {
                fclose($s); fclose($o); @unlink($dest);
                // Name the entry: a bare "disk full" on a server with terabytes free sent an
                // administrator chasing disk space for a write that never reached the disk.
                throw new BackupException('Could not write ' . $entry . ' while unpacking (the disk is full, the account quota is reached, or the filesystem refused the write).');
            }
        }
        fclose($s);
        fclose($o);
        if ($z->status !== ZipArchive::ER_OK || !hash_equals($sha, hash_final($h))) {
            @unlink($dest);
            throw new BackupException('Checksum mismatch while unpacking: ' . $entry);
        }
    }
}
