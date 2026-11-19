<?php

declare(strict_types=1);

namespace App\Backup;

use App\Database;

/**
 * What a backup contains.
 *
 * Tables: the tables the CMS itself creates (found in database/install.sql and the CREATE TABLE statements of src/),
 * so a database shared with other applications is never touched. The backup system's own tables (backups,
 * backup_restores) are not part of a backup: restoring must not rewrite the list of backups it is restoring from.
 *
 * Files: user content only. Code, caches, sessions, logs and generated files are excluded; they come with the CMS or
 * are rebuilt. Server control files (.htaccess, .user.ini, web.config) are never taken from or written by a backup.
 */
final class Catalog
{
    public const OWN_TABLES = ['backups', 'backup_restores'];

    /** archive prefix => [absolute path, description]. config/brand.php is stored as data (configuration/brand.json), never as PHP. */
    public static function components(): array
    {
        return [
            'files/uploads/'    => [APP_ROOT . '/assets/uploads', 'Uploaded files: media library, images and their sizes, videos, documents, ads, brand images'],
            'files/media-trash/' => [APP_ROOT . '/storage/media-trash', 'Media Trash: originals and deleted files still inside their retention period'],
        ];
    }

    /** Never copied into or out of a backup. */
    public const CONTROL_FILES = ['.htaccess', '.user.ini', 'web.config', '.gitkeep', 'index.html'];

    /** Extensions that are never restored into the upload folders (executable on a web server). */
    public const EXECUTABLE = ['php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'pht', 'phps', 'cgi', 'pl', 'py', 'sh', 'bash',
                               'exe', 'com', 'bat', 'cmd', 'jsp', 'asp', 'aspx', 'shtml', 'htaccess'];

    /** @return list<string> CMS tables that exist in the current database, sorted */
    public static function tables(): array
    {
        $known = self::knownTables();
        $live = array_map(static fn ($r) => (string) array_values($r)[0], Database::select('SHOW FULL TABLES WHERE Table_type = \'BASE TABLE\''));
        $out = array_values(array_filter($live, static fn (string $t): bool => isset($known[$t]) && !in_array($t, self::OWN_TABLES, true)));
        sort($out);
        return $out;
    }

    /** @return array<string,true> names of every table the CMS code creates */
    public static function knownTables(): array
    {
        static $known = null;
        if ($known !== null) {
            return $known;
        }
        $known = [];
        $files = array_merge([APP_ROOT . '/database/install.sql'], glob(APP_ROOT . '/src/*.php') ?: [], glob(APP_ROOT . '/src/*/*.php') ?: []);
        foreach ($files as $f) {
            if (preg_match_all('/CREATE TABLE (?:IF NOT EXISTS )?`?([a-z0-9_]+)`?/i', (string) @file_get_contents($f), $m)) {
                foreach ($m[1] as $t) { $known[strtolower($t)] = true; }
            }
        }
        foreach (self::OWN_TABLES as $t) { unset($known[$t]); }
        return $known;
    }

    /**
     * Every file of every component, with size, mode and SHA-256.
     * @param callable(int,int):void|null $tick (files done, bytes done)
     * @return array{files:list<array{entry:string,path:string,size:int,mode:int,mtime:int,sha256:string}>,skipped:list<string>,bytes:int}
     */
    public static function files(?callable $tick = null): array
    {
        $files = [];
        $skipped = [];
        $bytes = 0;
        foreach (self::components() as $prefix => $def) {
            [$base] = $def;
            $only = $def[2] ?? null;
            if (!is_dir($base)) {
                continue;
            }
            $realBase = realpath($base);
            $list = $only !== null
                ? array_map(static fn (string $n) => new \SplFileInfo($base . '/' . $n), $only)
                : new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS));
            foreach ($list as $f) {
                /** @var \SplFileInfo $f */
                $path = $f->getPathname();
                if (!file_exists($path) && !is_link($path)) {
                    continue;
                }
                $rel = ltrim(str_replace('\\', '/', substr($path, strlen($base))), '/');
                if ($f->isLink() || is_link($path)) {
                    $skipped[] = $prefix . $rel . ' (symbolic link)';
                    continue;
                }
                if (!$f->isFile() || in_array(basename($rel), self::CONTROL_FILES, true)) {
                    continue;
                }
                $real = realpath($path);
                if ($real === false || !str_starts_with($real, $realBase . '/')) {
                    $skipped[] = $prefix . $rel . ' (outside its folder)';
                    continue;
                }
                $hash = @hash_file('sha256', $real);
                if ($hash === false) {
                    throw new BackupException('A file could not be read: ' . $prefix . $rel);
                }
                $size = (int) filesize($real);
                $files[] = ['entry' => $prefix . $rel, 'path' => $real, 'size' => $size, 'mode' => fileperms($real) & 0777, 'mtime' => (int) filemtime($real), 'sha256' => $hash];
                $bytes += $size;
                if ($tick !== null) { $tick(count($files), $bytes); }
            }
        }
        usort($files, static fn ($a, $b) => strcmp($a['entry'], $b['entry']));
        return ['files' => $files, 'skipped' => $skipped, 'bytes' => $bytes];
    }

    /** Media type of an entry, for the manifest summary. */
    public static function kind(string $entry): string
    {
        $ext = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
        return match (true) {
            in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg', 'ico', 'bmp'], true) => 'images',
            in_array($ext, ['mp4', 'webm', 'mov', 'm4v', 'ogv'], true) => 'videos',
            in_array($ext, ['mp3', 'm4a', 'ogg', 'oga', 'wav', 'aac', 'flac'], true) => 'audio',
            in_array($ext, ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'csv', 'vtt', 'srt', 'zip'], true) => 'documents',
            default => 'other',
        };
    }

    /** Already compressed formats are stored, everything else deflated. */
    public static function stored(string $entry): bool
    {
        return in_array(strtolower(pathinfo($entry, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'mp4', 'webm', 'mov', 'm4v', 'mp3', 'm4a', 'ogg', 'aac', 'zip', 'gz', 'pdf', 'woff2'], true);
    }
}
