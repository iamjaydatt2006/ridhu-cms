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
 * Files: user content (uploads, Media Trash) and, in full backups, the application itself (application/: code,
 * templates, scripts, styles, fonts, vendored libraries) without what is server-specific or runtime data (see
 * applicationSkip()). Server control files are never taken from or written into the upload folders. Application
 * files are restored only from a backup signed by this installation (Paths::signature()), so an uploaded or modified
 * archive can never install code.
 */
final class Catalog
{
    public const OWN_TABLES = ['backups', 'backup_restores', 'cms_updates'];

    /** archive prefix => [absolute path, description]. config/brand.php is stored as data (configuration/brand.json), never as PHP. */
    public static function components(): array
    {
        return [
            'files/uploads/'    => [APP_ROOT . '/assets/uploads', 'Uploaded files: media library, images and their sizes, videos, documents, ads, brand images'],
            'files/media-trash/' => [APP_ROOT . '/storage/media-trash', 'Media Trash: originals and deleted files still inside their retention period'],
        ];
    }

    /**
     * The parts a backup can contain (its scope). part => [label, archive prefix or entry]. A full backup has all of
     * them; "Database only", "Files only" and custom backups have a subset (manifest format 2: "scope").
     */
    public const PARTS = [
        'database'      => ['Database', 'database/'],
        'uploads'       => ['Uploaded media', 'files/uploads/'],
        'media-trash'   => ['Media Trash', 'files/media-trash/'],
        'configuration' => ['Website defaults (config/brand.php)', 'configuration/brand.json'],
        'application'   => ['Application files (code, templates, scripts, styles, fonts)', 'application/'],
    ];

    /** A full backup before format 3 (no application files). Format 1 archives and older full backups have these. */
    public const LEGACY_FULL = ['database', 'uploads', 'media-trash', 'configuration'];

    public const APP_PREFIX = 'application/';

    /** Presets shown when creating a backup. preset => [label, parts] */
    public const PRESETS = [
        'full'     => ['Full website', ['database', 'uploads', 'media-trash', 'configuration', 'application']],
        'database' => ['Database only', ['database']],
        'files'    => ['Files only', ['uploads', 'media-trash', 'application']],
    ];

    /** @param list<string>|string $parts @return list<string> known parts in canonical order (unknown names dropped) */
    public static function normaliseParts(array|string $parts): array
    {
        $list = is_string($parts) ? explode(',', $parts) : $parts;
        $list = array_map(static fn ($p): string => trim((string) $p), $list);
        return array_values(array_filter(array_keys(self::PARTS), static fn (string $p): bool => in_array($p, $list, true)));
    }

    /** full | database | files | custom */
    public static function scopeName(array $parts): string
    {
        $parts = self::normaliseParts($parts);
        foreach (self::PRESETS as $k => [, $p]) {
            if ($parts === $p) { return $k; }
        }
        if ($parts === self::LEGACY_FULL) { return 'full'; }              // a full backup made before format 3
        if ($parts === ['uploads', 'media-trash']) { return 'files'; }
        return 'custom';
    }

    public static function scopeLabel(array|string $parts): string
    {
        $parts = self::normaliseParts($parts);
        $k = self::scopeName($parts);
        if ($parts === self::LEGACY_FULL) { return 'Full website (without application files)'; }
        if ($parts === ['uploads', 'media-trash']) { return 'Files only (media)'; }
        return $k === 'custom' ? 'Custom: ' . implode(', ', array_map(static fn (string $p): string => self::PARTS[$p][0], $parts)) : self::PRESETS[$k][0];
    }

    /** Parts in a backup, from its manifest (format 1 backups are always full). @return list<string> */
    public static function manifestParts(array $m): array
    {
        if ((int) ($m['format_version'] ?? 1) < 2 || !isset($m['scope']['parts'])) {
            return self::LEGACY_FULL;
        }
        return self::normaliseParts((array) $m['scope']['parts']);
    }

    /** archive prefix => part, for the file areas */
    public static function prefixPart(string $prefix): ?string
    {
        foreach (self::PARTS as $p => [, $pre]) {
            if ($pre === $prefix) { return $p; }
        }
        return null;
    }

    /**
     * Settings that hold credentials (API keys, tokens, private keys, passwords). Unencrypted backups leave their values
     * out by default (the rows stay, with an empty value); encrypted backups carry them. On restore a withheld value
     * keeps the value of the server being restored, so credentials are never blanked or taken from another server.
     */
    public const SECRET_PATTERN = '/(secret|private|token|passw|api_?key|apikey|credential|_key$|smtp_pass|license)/i';

    /** @return list<string> setting keys that are secrets, present in the current database */
    public static function secretKeys(): array
    {
        $out = [];
        foreach (Database::select('SELECT setting_key FROM settings') as $r) {
            $k = (string) $r['setting_key'];
            if (preg_match(self::SECRET_PATTERN, $k) && !preg_match('/^(backup|seo_cron|push_cron)_/', $k)) { $out[] = $k; }
        }
        sort($out);
        return $out;
    }

    /**
     * Settings that describe this server rather than the site's content: its address and canonical host. When a backup
     * comes from another address, the restore keeps these (and every secret) from the current server unless the
     * administrator chooses to take them from the backup.
     */
    public const ENVIRONMENT_KEYS = ['site_url', 'seo_host_pref', 'seo_redirect_host', 'seo_force_https'];

    /** Never copied into or out of a backup. */
    public const CONTROL_FILES = ['.htaccess', '.user.ini', 'web.config', '.gitkeep', 'index.html'];

    /** Extensions that are never restored into the upload folders (executable on a web server). */
    public const EXECUTABLE = ['php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'pht', 'phps', 'cgi', 'pl', 'py', 'sh', 'bash',
                               'exe', 'com', 'bat', 'cmd', 'jsp', 'asp', 'aspx', 'shtml', 'htaccess'];

    /** Top-level folders of the application that are never part of it (runtime data, other parts, secrets, tooling). */
    private const APP_SKIP_TOP = ['.git', 'storage', 'config', 'dist', 'reference', '.idea', '.vscode', '.kiro', '.claude', 'mobile_app', 'vendor-bin'];

    /**
     * Why an application path (relative to the website folder) is not part of the application, or null when it is.
     * Excluded: runtime data (storage/: cache, sessions, logs, backups, ffmpeg), the uploads (their own part),
     * config/ (database credentials; the website defaults are their own part), version control, dependency folders
     * of the development tools, build bundles, generated error pages, database dumps, archives, logs, keys and
     * editor files. The same rule decides what a backup contains and which entries a restore accepts.
     */
    public static function applicationSkip(string $rel, bool $dir = false): ?string
    {
        $rel = trim(str_replace('\\', '/', $rel), '/');
        if ($rel === '') { return null; }
        $segs = explode('/', $rel);
        if (in_array($segs[0], self::APP_SKIP_TOP, true)) { return $segs[0] . '/ (' . ($segs[0] === 'config' ? 'server configuration and credentials' : 'not application code') . ')'; }
        if ($segs[0] === 'assets' && ($segs[1] ?? '') === 'uploads') { return 'assets/uploads/ (its own part)'; }
        foreach ($segs as $sg) {
            if ($sg === 'node_modules') { return 'node_modules (development tools)'; }
            if (str_starts_with($sg, '.restore-')) { return 'a restore staging folder'; }
        }
        if ($dir) { return null; }
        $base = strtolower((string) end($segs));
        if ($segs[0] === 'errors' && str_ends_with($base, '.html')) { return 'a generated error page'; }
        if (preg_match('/\.sql$/', $base) && !in_array($rel, ['database/install.sql'], true) && !preg_match('#^database/demo/[^/]+\.sql$#', $rel)) { return 'a database dump'; }
        if (preg_match('/\.(sql\.gz|zip|log|pem|key|swp|swo|bak)$|~$/', $base)) { return 'an archive, log, key or editor file'; }
        if (str_starts_with($base, '.env') || str_starts_with($base, 'id_rsa') || in_array($base, ['.ds_store', 'thumbs.db', 'desktop.ini'], true)) { return 'a secret or system file'; }
        if (preg_match('/\.rsapp-[0-9a-f]{8}\.tmp$/', $base)) { return 'a temporary restore file'; }
        return null;
    }

    /**
     * Every application file with size, mode and SHA-256 (entries application/<path>).
     * @param callable(int,int):void|null $tick
     * @return array{files:list<array{entry:string,path:string,size:int,mode:int,mtime:int,sha256:string}>,skipped:list<string>,bytes:int}
     */
    public static function applicationFiles(?callable $tick = null, bool $hash = true): array
    {
        $root = realpath(APP_ROOT);
        $files = [];
        $skipped = [];
        $bytes = 0;
        $it = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            static function (\SplFileInfo $f) use ($root, &$skipped): bool {
                $rel = ltrim(str_replace('\\', '/', substr($f->getPathname(), strlen($root))), '/');
                if ($f->isLink()) { $skipped[] = self::APP_PREFIX . $rel . ' (symbolic link)'; return false; }
                return self::applicationSkip($rel, $f->isDir()) === null;
            }
        ));
        foreach ($it as $f) {
            /** @var \SplFileInfo $f */
            if (!$f->isFile()) { continue; }
            $path = $f->getPathname();
            $rel = ltrim(str_replace('\\', '/', substr($path, strlen($root))), '/');
            if (Validator::badName(self::APP_PREFIX . $rel) !== null) { $skipped[] = self::APP_PREFIX . $rel . ' (name not allowed in a backup)'; continue; }
            $sha = $hash ? @hash_file('sha256', $path) : '';
            if ($sha === false) { throw new BackupException('An application file could not be read: ' . $rel); }
            $size = (int) $f->getSize();
            $files[] = ['entry' => self::APP_PREFIX . $rel, 'path' => $path, 'size' => $size, 'mode' => $f->getPerms() & 0777, 'mtime' => (int) $f->getMTime(), 'sha256' => $sha];
            $bytes += $size;
            if ($tick !== null) { $tick(count($files), $bytes); }
        }
        usort($files, static fn ($a, $b) => strcmp($a['entry'], $b['entry']));
        return ['files' => $files, 'skipped' => $skipped, 'bytes' => $bytes];
    }

    /**
     * Local files the database points to (assets/uploads/…): media library, featured images, avatars, branding.
     * @return array{total:int,missing:int,examples:list<string>}
     */
    public static function mediaReferences(?\PDO $pdo = null): array
    {
        $pdo ??= Database::pdo();
        $refs = [];
        $q = static function (string $sql) use ($pdo, &$refs): void {
            try { $rows = $pdo->query($sql)->fetchAll(\PDO::FETCH_NUM); } catch (\Throwable) { return; }
            foreach ($rows as $r) {
                $v = trim((string) ($r[0] ?? ''));
                $v = (string) preg_replace('#^https?://[^/]+#i', '', $v);       // this site's own absolute URLs
                $v = ltrim((string) strtok($v, '?#'), '/');
                if (str_starts_with($v, 'assets/uploads/') && !str_contains($v, '..')) { $refs[$v] = true; }
            }
        };
        $q("SELECT url FROM media WHERE status <> 'deleted' AND trashed_at IS NULL");
        $q('SELECT featured_image FROM articles');
        $q('SELECT avatar FROM users');
        $q("SELECT setting_value FROM settings WHERE setting_value LIKE '%assets/uploads/%' AND LENGTH(setting_value) < 500");
        $missing = [];
        foreach (array_keys($refs) as $r) {
            if (!is_file(APP_ROOT . '/' . $r)) { $missing[] = $r; }
        }
        return ['total' => count($refs), 'missing' => count($missing), 'examples' => array_slice($missing, 0, 5)];
    }

    /** Relationships whose other end does not exist. query => label */
    public const ORPHAN_CHECKS = [
        'article_category_article' => ['article_category', 'SELECT COUNT(*) FROM article_category x LEFT JOIN articles a ON a.id = x.article_id WHERE a.id IS NULL'],
        'article_category_category' => ['article_category', 'SELECT COUNT(*) FROM article_category x LEFT JOIN categories c ON c.id = x.category_id WHERE c.id IS NULL'],
        'article_tag_article' => ['article_tag', 'SELECT COUNT(*) FROM article_tag x LEFT JOIN articles a ON a.id = x.article_id WHERE a.id IS NULL'],
        'article_tag_tag' => ['article_tag', 'SELECT COUNT(*) FROM article_tag x LEFT JOIN tags t ON t.id = x.tag_id WHERE t.id IS NULL'],
        'article_author' => ['articles', 'SELECT COUNT(*) FROM articles a LEFT JOIN users u ON u.id = a.author_id WHERE a.author_id IS NOT NULL AND u.id IS NULL'],
        'article_main_category' => ['articles', 'SELECT COUNT(*) FROM articles a LEFT JOIN categories c ON c.id = a.category_id WHERE a.category_id IS NOT NULL AND c.id IS NULL'],
    ];

    /**
     * Facts about the content, read inside the backup's database snapshot (and again after a restore, to compare):
     * accounts per role, stories per status, broken relationships, media references.
     */
    public static function facts(?\PDO $pdo = null): array
    {
        $pdo ??= Database::pdo();
        $group = static function (string $sql) use ($pdo): array {
            try { $out = []; foreach ($pdo->query($sql)->fetchAll(\PDO::FETCH_NUM) as $r) { $out[(string) $r[0]] = (int) $r[1]; } ksort($out); return $out; } catch (\Throwable) { return []; }
        };
        $orphans = [];
        foreach (self::ORPHAN_CHECKS as $k => [, $sql]) {
            try { $orphans[$k] = (int) $pdo->query($sql)->fetchColumn(); } catch (\Throwable) { $orphans[$k] = null; }
        }
        return ['users_by_role' => $group('SELECT role, COUNT(*) FROM users GROUP BY role'), 'active_admins' => (int) ($group("SELECT 'n', COUNT(*) FROM users WHERE role = 'admin' AND status = 'active'")['n'] ?? 0),
            'articles_by_status' => $group('SELECT status, COUNT(*) FROM articles GROUP BY status'), 'orphans' => $orphans, 'media' => self::mediaReferences($pdo)];
    }

    /** Content counts for the manifest and the restore report, from table row counts. table => label */
    public const CONTENT_TABLES = ['articles' => 'Articles', 'pages' => 'Pages', 'categories' => 'Categories', 'tags' => 'Tags',
        'article_category' => 'Article-category links', 'article_tag' => 'Article-tag links', 'users' => 'Users', 'comments' => 'Comments',
        'media' => 'Media library items', 'nav_menus' => 'Menus', 'nav_items' => 'Menu items', 'nav_locations' => 'Menu locations', 'redirects' => 'Redirects', 'web_stories' => 'Web stories',
        'live_blogs' => 'Live blogs', 'article_revisions' => 'Revisions', 'advertisements' => 'Advertisements', 'settings' => 'Settings'];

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
        $files = [APP_ROOT . '/database/install.sql'];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(APP_ROOT . '/src', \FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f->isFile() && str_ends_with($f->getFilename(), '.php')) { $files[] = $f->getPathname(); }   // every module, at any depth
        }
        foreach (array_merge(glob(APP_ROOT . '/database/migrations/*.sql') ?: [], glob(APP_ROOT . '/database/migrations/*.php') ?: []) as $f) { $files[] = $f; }
        foreach ($files as $f) {
            if (preg_match_all('/CREATE TABLE (?:IF NOT EXISTS )?`?([a-z][a-z0-9_]*_?[a-z0-9]+)`?\s*\(/i', (string) @file_get_contents($f), $m)) {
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
    public static function files(?callable $tick = null, ?array $parts = null): array
    {
        $files = [];
        $skipped = [];
        $bytes = 0;
        foreach (self::components() as $prefix => $def) {
            if ($parts !== null && !in_array(self::prefixPart($prefix), $parts, true)) {
                continue;                                 // not in this backup's scope
            }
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
