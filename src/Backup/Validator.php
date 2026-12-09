<?php

declare(strict_types=1);

namespace App\Backup;

use App\Cms;
use ZipArchive;

/**
 * Everything checked before a backup is trusted (an uploaded archive is untrusted input):
 * ZIP structure and consistency, entry names (absolute paths, "..", backslashes, control characters, symlinks),
 * sizes and compression ratios (ZIP bombs), executable or server-control files, the manifest (format, product,
 * version, components), the checksum list (every entry listed, nothing extra), the password, every SHA-256,
 * PHP extensions, database server, free disk space and folder permissions.
 */
final class Validator
{
    public const MAX_ENTRIES = 500000;
    public const MAX_RATIO = 200;               // uncompressed / compressed, for entries over 10 MB
    public const MAX_MANIFEST = 5242880;
    public const REQUIRED_EXT = ['pdo_mysql', 'zip', 'json', 'mbstring', 'fileinfo'];

    /**
     * @param bool $deep also verify every checksum (reads the whole archive)
     * @return array{ok:bool,errors:list<string>,warnings:list<string>,manifest:?array,encrypted:bool,password_ok:?bool,
     *               entries:int,bytes:int,uncompressed:int,checksums:array<string,string>,compat:array,space:array,
     *               parts:array,migration:mixed,limits:array,stage:string,signed_here:bool,inventory:array<string,array{size:int,mode:int|float,mtime:int}>}
     */
    public static function inspect(string $file, ?string $password = null, bool $deep = true, ?callable $tick = null, bool $environment = true): array
    {
        $r = ['ok' => false, 'errors' => [], 'warnings' => [], 'manifest' => null, 'encrypted' => false, 'password_ok' => null,
              'entries' => 0, 'bytes' => (int) @filesize($file), 'uncompressed' => 0, 'checksums' => [], 'compat' => [], 'space' => [],
              'parts' => [], 'migration' => null, 'limits' => [], 'stage' => 'archive', 'signed_here' => false, 'inventory' => []];
        $err = static function (string $m) use (&$r): array { $r['errors'][] = $m; return $r; };
        $head = (string) @file_get_contents($file, false, null, 0, 4);
        if ($head !== "PK\x03\x04" && $head !== "PK\x05\x06") {
            return $err('This is not a ZIP file.');
        }
        $z = new ZipArchive();
        $o = $z->open($file, ZipArchive::CHECKCONS | ZipArchive::RDONLY);
        if ($o !== true) {
            return $err('The ZIP file is damaged or incomplete (code ' . (int) $o . ').');
        }
        $n = $z->numFiles;
        $r['entries'] = $n;
        if ($n < 3 || $n > self::MAX_ENTRIES) {
            $z->close();
            return $err('The archive has ' . $n . ' entries, which is not a Ridhu CMS backup.');
        }
        // ---- entries
        $names = [];
        for ($i = 0; $i < $n; $i++) {
            $st = $z->statIndex($i, ZipArchive::FL_UNCHANGED | ZipArchive::FL_ENC_RAW);   // the bytes as stored, not re-encoded
            if ($st === false) { $z->close(); return $err('An archive entry cannot be read.'); }
            $name = (string) $st['name'];
            $problem = self::badName($name);
            if ($problem !== null) { $z->close(); return $err('Rejected: ' . $problem . ' (' . mb_substr(self::printable($name), 0, 120) . ').'); }
            if (isset($names[$name])) { $z->close(); return $err('Rejected: the archive contains the same entry twice (' . self::printable($name) . ').'); }
            $names[$name] = $st;
            $opsys = $attr = 0;
            if ($z->getExternalAttributesIndex($i, $opsys, $attr) && $opsys === ZipArchive::OPSYS_UNIX) {
                $type = ($attr >> 16) & 0170000;
                if ($type === 0120000) { $z->close(); return $err('Rejected: the archive contains a symbolic link (' . self::printable($name) . ').'); }
                if ($type !== 0 && $type !== 0100000 && $type !== 0040000) { $z->close(); return $err('Rejected: the archive contains a special file (' . self::printable($name) . ').'); }
            }
            if ((int) ($st['encryption_method'] ?? 0) !== 0) { $r['encrypted'] = true; }
            $size = (int) $st['size'];
            $csize = max(1, (int) $st['comp_size']);
            $r['uncompressed'] += $size;
            if ($size > 10485760 && $size / $csize > self::MAX_RATIO) {
                $z->close();
                return $err('Rejected: an entry expands ' . round($size / $csize) . '× (ZIP bomb protection): ' . self::printable($name) . '.');
            }
        }
        $maxTotal = (int) (\App\Settings::get('backup_max_unpacked_gb', '50') ?: 50) * 1073741824;
        if ($r['uncompressed'] > $maxTotal) {
            $z->close();
            return $err('Rejected: the archive would unpack to ' . self::human($r['uncompressed']) . ', above the limit of ' . self::human($maxTotal) . '.');
        }
        // ---- manifest
        if (!isset($names['manifest.json'])) { $z->close(); return $err('The archive has no manifest.json: it is not a Ridhu CMS backup.'); }
        if ((int) $names['manifest.json']['size'] > self::MAX_MANIFEST) { $z->close(); return $err('manifest.json is too large.'); }
        $m = json_decode((string) $z->getFromName('manifest.json'), true);
        if (!is_array($m)) { $z->close(); return $err('manifest.json is not valid JSON.'); }
        $r['manifest'] = $m;
        foreach (self::manifestProblems($m) as $p) { $r['errors'][] = $p; }
        if ($r['errors'] !== []) { $z->close(); return $r; }
        $r['encrypted'] = $r['encrypted'] || !empty($m['encryption']['enabled']);
        // ---- compatibility
        $r['compat'] = self::compatibility($m);
        foreach ($r['compat']['errors'] as $e) { $r['errors'][] = $e; }
        foreach ($r['compat']['warnings'] as $w) { $r['warnings'][] = $w; }
        // ---- password
        if ($r['encrypted']) {
            if ($password === null || $password === '') {
                $r['warnings'][] = 'The backup is encrypted: enter its password to verify the checksums and restore it.';
                $r['password_ok'] = null;
                $deep = false;
            } else {
                $z->setPassword($password);
                $check = @$z->getFromName((string) ($m['encryption']['check'] ?? 'integrity/password-check'));
                $r['password_ok'] = $check === Archive::PASSWORD_CHECK;
                if (!$r['password_ok']) { $z->close(); $r['errors'][] = 'The password is not correct for this backup (there is no way to restore it without the right password).'; return $r; }
            }
        }
        // ---- checksum list: every entry listed exactly once, nothing extra, nothing missing
        $listName = (string) ($m['integrity']['checksums'] ?? 'integrity/checksums.sha256');
        if (!isset($names[$listName])) { $z->close(); $r['errors'][] = 'The checksum list is missing.'; return $r; }
        if ($r['encrypted'] && $r['password_ok'] !== true) {
            $z->close();
            $r['ok'] = $r['errors'] === [];
            return $environment ? self::finish($r, $m) : $r;
        }
        $r['stage'] = 'checksums';
        $listText = (string) @$z->getFromName($listName);
        if (!hash_equals((string) ($m['integrity']['checksums_sha256'] ?? ''), hash('sha256', $listText))) {
            $z->close(); $r['errors'][] = 'The checksum list does not match the manifest (the backup was modified or is damaged).'; return $r;
        }
        $sums = Archive::parseChecksums($listText);
        $r['checksums'] = $sums;
        $own = ['manifest.json', $listName, (string) ($m['encryption']['check'] ?? 'integrity/password-check')];
        foreach (array_keys($names) as $e) {
            if (str_ends_with($e, '/')) { continue; }       // folder entries
            if (!in_array($e, $own, true) && !isset($sums[$e])) { $r['errors'][] = 'An entry is not listed in the checksums: ' . self::printable($e) . '.'; }
        }
        foreach (array_keys($sums) as $e) {
            if (!isset($names[$e])) { $r['errors'][] = 'Missing from the archive: ' . self::printable($e) . '.'; }
            if (count($r['errors']) > 30) { break; }
        }
        // scope: exactly the parts the manifest declares, nothing outside them
        $parts = Catalog::manifestParts($m);
        $r['parts'] = $parts;
        $withDb = in_array('database', $parts, true);
        $db = (string) ($m['database']['file'] ?? 'database/database.sql');
        if ($withDb && !isset($sums[$db])) { $r['errors'][] = 'The database dump is missing.'; }
        if (!$withDb && isset($names['database/database.sql'])) { $r['errors'][] = 'The archive contains a database dump although its manifest says it has no database.'; }
        if (!in_array('configuration', $parts, true) && isset($names['configuration/brand.json'])) { $r['errors'][] = 'The archive contains website defaults although its manifest does not include them.'; }
        foreach (array_keys($sums) as $e) {
            if (str_starts_with($e, 'files/')) {
                $part = Catalog::prefixPart((string) preg_replace('#^(files/[^/]+/).*#', '$1', $e));
                if ($part === null || !in_array($part, $parts, true)) { $r['errors'][] = 'The archive contains files outside its declared contents: ' . self::printable($e) . '.'; break; }
            }
        }
        $expectedFiles = (int) ($m['files']['count'] ?? -1);
        $listedFiles = count(array_filter(array_keys($sums), static fn ($e) => str_starts_with($e, 'files/')));
        if ($expectedFiles !== $listedFiles) { $r['errors'][] = "The manifest lists $expectedFiles files but the archive has $listedFiles."; }
        $withApp = in_array('application', $parts, true);
        $appListed = count(array_filter(array_keys($sums), static fn ($e) => str_starts_with($e, Catalog::APP_PREFIX)));
        if (!$withApp && $appListed > 0) { $r['errors'][] = 'The archive contains application files although its manifest does not include them.'; }
        if ($withApp && (int) ($m['application']['count'] ?? -1) !== $appListed) { $r['errors'][] = 'The manifest lists ' . (int) ($m['application']['count'] ?? 0) . " application files but the archive has $appListed."; }
        // file inventory (format 3): every file with its size, compared with the archive's own entry sizes
        $invName = (string) ($m['integrity']['inventory'] ?? '');
        if ($invName !== '') {
            if (!isset($sums[$invName]) || !str_starts_with($invName, 'integrity/')) {
                $r['errors'][] = 'The file inventory is missing.';
            } else {
                $inv = self::parseInventory((string) @$z->getFromName($invName));
                $fileEntries = array_filter(array_keys($sums), static fn ($e) => str_starts_with($e, 'files/') || str_starts_with($e, Catalog::APP_PREFIX));
                if (count($inv) !== count($fileEntries)) { $r['errors'][] = 'The file inventory lists ' . count($inv) . ' files, the archive has ' . count($fileEntries) . '.'; }
                foreach ($fileEntries as $e) {
                    if (!isset($inv[$e]) || $inv[$e]['size'] !== (int) ($names[$e]['size'] ?? -1)) { $r['errors'][] = 'Size or inventory mismatch: ' . self::printable($e) . '.'; break; }
                }
                $r['inventory'] = $inv;
            }
        }
        // signed by this installation (only such a backup may write application code)
        $r['signed_here'] = Paths::signedHere($m);
        if ($r['errors'] === [] && $deep) {
            $r['stage'] = 'checksums';
            foreach (Archive::verify($file, $sums, $password, $tick) as $p) { $r['errors'][] = $p; }
        } elseif (!$deep) {
            $r['warnings'][] = 'Checksums were not verified yet.';
        }
        $z->close();
        $r['ok'] = $r['errors'] === [];
        return $environment ? self::finish($r, $m) : $r;   // environment: extensions, disk space, folders (for restoring)
    }

    private static function finish(array $r, array $m): array
    {
        $r['stage'] = 'environment';
        // ---- a backup from another address (moving the site): the restore keeps this server's address and credentials
        $hostPort = static function (string $u): string {
            $h = strtolower((string) parse_url($u, PHP_URL_HOST));
            $p = parse_url($u, PHP_URL_PORT);
            return $h === '' ? '' : $h . ($p !== null && !in_array((int) $p, [80, 443], true) ? ':' . $p : '');
        };
        $from = $hostPort((string) ($m['site']['url'] ?? ''));
        $to = $hostPort(base_url());
        if ($from !== '' && $to !== '' && $from !== $to) {
            $r['migration'] = ['from' => (string) ($m['site']['url'] ?? ''), 'to' => base_url()];
            $r['warnings'][] = 'This backup comes from another address (' . $from . '). This server\'s address settings and credentials are kept unless you choose otherwise.';
        }
        // ---- PHP limits that matter for a long job (web requests; the command line has none)
        $toBytes = static function (string $v): int { $n = (int) $v; return match (strtolower(substr(trim($v), -1))) { 'g' => $n << 30, 'm' => $n << 20, 'k' => $n << 10, default => $n }; };
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        $r['limits'] = [
            'max_execution_time' => (int) ini_get('max_execution_time'), 'memory_limit' => (string) ini_get('memory_limit'),
            'upload_max_filesize' => (string) ini_get('upload_max_filesize'), 'post_max_size' => (string) ini_get('post_max_size'),
            'set_time_limit' => function_exists('set_time_limit') && !in_array('set_time_limit', $disabled, true),
            'ignore_user_abort' => function_exists('ignore_user_abort') && !in_array('ignore_user_abort', $disabled, true),
        ];
        if (!$r['limits']['set_time_limit'] && $r['limits']['max_execution_time'] > 0 && $r['limits']['max_execution_time'] < 600 && PHP_SAPI !== 'cli') {
            $r['warnings'][] = 'PHP limits a request to ' . $r['limits']['max_execution_time'] . ' seconds and the limit cannot be raised here. For a large restore use the command line: php tools/backup.php restore ID --yes.';
        }
        $mem = $toBytes((string) $r['limits']['memory_limit']);
        if ($mem > 0 && $mem < 64 * 1048576) {
            $r['warnings'][] = 'PHP memory_limit is ' . $r['limits']['memory_limit'] . '; at least 64M is recommended.';
        }
        // the home page check after a restore uses cURL or PHP streams; without either it is skipped (never a failure)
        $r['http'] = \App\Http::transport(base_url()) ?: 'none';
        if ($r['http'] === 'none') {
            $r['warnings'][] = \App\Http::unavailableReason(base_url()) . ' The restore still checks files and the database; the request to the home page is skipped.';
        }
        // ---- environment: extensions, disk space, writable folders
        foreach (array_unique(array_merge(self::REQUIRED_EXT, (array) ($m['php']['required_extensions'] ?? []))) as $ext) {
            if (!extension_loaded((string) $ext)) { $r['errors'][] = 'The PHP extension ' . $ext . ' is required for restoring.'; }
        }
        $need = (int) ($r['uncompressed'] * 1.1) + (int) ($m['database']['bytes'] ?? 0) * 2 + (int) ($m['estimated_current_bytes'] ?? 0);
        $fits = \App\Infrastructure\Storage::fits(APP_ROOT . '/storage', $need);
        $r['space'] = ['need' => $need, 'free' => $fits['free']];
        if (!$fits['ok']) {
            $r['errors'][] = 'Not enough free disk space: restoring needs about ' . self::human($need) . ', ' . self::human((int) $fits['free']) . ' is free.';
        }
        foreach ([APP_ROOT . '/assets', APP_ROOT . '/assets/uploads', APP_ROOT . '/storage', APP_ROOT . '/config'] as $d) {
            if (is_dir($d) && !is_writable($d)) { $r['errors'][] = 'The folder ' . substr($d, strlen(APP_ROOT) + 1) . ' is not writable.'; }
        }
        $r['ok'] = $r['errors'] === [];
        return $r;
    }

    /** @return list<string> */
    public static function manifestProblems(array $m): array
    {
        $p = [];
        if (($m['format'] ?? '') !== Archive::FORMAT) { $p[] = 'The manifest is not a Ridhu CMS backup manifest.'; return $p; }
        if (($m['product'] ?? '') !== Cms::PRODUCT) { $p[] = 'The backup was made by a different application.'; }
        $fv = (int) ($m['format_version'] ?? 0);
        if ($fv < 1) { $p[] = 'The backup format version is missing.'; }
        if ($fv > Archive::FORMAT_VERSION) { $p[] = 'The backup uses format version ' . $fv . '; this CMS reads version ' . Archive::FORMAT_VERSION . ' or older. Update the CMS first.'; }
        foreach (['backup_id', 'created_at', 'cms', 'database', 'files', 'integrity'] as $k) {
            if (!array_key_exists($k, $m)) { $p[] = 'The manifest lacks “' . $k . '”.'; }
        }
        $withDb = in_array('database', Catalog::manifestParts($m), true);
        if ($fv >= 2 && (Catalog::manifestParts($m) === [] || !is_array($m['scope']['parts'] ?? null))) { $p[] = 'The manifest does not say what the backup contains.'; }
        if ($fv >= 2 && is_array($m['scope']['parts'] ?? null) && count(Catalog::normaliseParts((array) $m['scope']['parts'])) !== count((array) $m['scope']['parts'])) { $p[] = 'The manifest names a part this CMS does not know.'; }
        if ($withDb && (!isset($m['database']['tables']) || !is_array($m['database']['tables']) || $m['database']['tables'] === [])) { $p[] = 'The manifest lists no database tables.'; }
        if (!$withDb && !empty($m['database']['tables'])) { $p[] = 'The manifest lists database tables although the backup has no database.'; }
        foreach (array_keys((array) ($m['database']['tables'] ?? [])) as $t) {
            if (!preg_match('/^[a-z0-9_]{1,59}$/', (string) $t) || in_array($t, Catalog::OWN_TABLES, true)) { $p[] = 'The manifest names an invalid table: ' . self::printable((string) $t) . '.'; break; }
        }
        return $p;
    }

    /** @return array{errors:list<string>,warnings:list<string>,backup_version:string,current_version:string,migrations:bool} */
    public static function compatibility(array $m): array
    {
        $bv = (string) ($m['cms']['version'] ?? '0');
        $cv = Cms::VERSION;
        $c = ['errors' => [], 'warnings' => [], 'backup_version' => $bv, 'current_version' => $cv, 'migrations' => false];
        if (!preg_match('/^\d+\.\d+\.\d+/', $bv)) {
            $c['errors'][] = 'The backup does not say which CMS version created it.';
            return $c;
        }
        if (version_compare($bv, $cv, '>')) {
            $c['errors'][] = "The backup was made by CMS $bv, newer than this installation ($cv). Update the CMS to $bv or later first; a newer database cannot be restored into older code.";
        } elseif ((int) $bv !== (int) $cv) {
            $c['errors'][] = "The backup was made by CMS $bv (major version " . (int) $bv . "); this installation is $cv. Restoring across major versions is not supported.";
        } elseif (version_compare($bv, $cv, '<')) {
            $c['migrations'] = true;
            $c['warnings'][] = "The backup was made by CMS $bv. After restoring, the database is upgraded to $cv by the same migrations a normal update runs.";
        }
        $srv = DatabaseDump::server();
        $be = (string) ($m['database']['engine'] ?? '');
        if ($be !== '' && $be !== $srv['engine']) {
            $c['warnings'][] = "The backup comes from $be; this server runs {$srv['engine']}. The dump uses portable SQL, but check the result.";
        }
        return $c;
    }

    /** Why an entry name is unsafe, or null. */
    public static function badName(string $n): ?string
    {
        if ($n === '' || strlen($n) > 1024) { return 'an empty or overlong name'; }
        if (preg_match('/[\x00-\x1F\x7F]/', $n)) { return 'control characters in a name'; }
        if (!mb_check_encoding($n, 'UTF-8')) { return 'a name that is not valid UTF-8'; }
        if (str_contains($n, '\\')) { return 'a backslash in a name'; }
        if ($n[0] === '/' || preg_match('#^[A-Za-z]:#', $n)) { return 'an absolute path'; }
        foreach (explode('/', rtrim($n, '/')) as $seg) {
            if ($seg === '..' || $seg === '.') { return 'a path that leaves the backup (ZIP Slip)'; }
            if ($seg === '') { return 'an empty path segment'; }
        }
        $ok = $n === 'manifest.json' || $n === 'database/database.sql' || $n === 'configuration/settings.json'
            || str_starts_with($n, 'integrity/') || str_starts_with($n, 'files/uploads/') || str_starts_with($n, 'files/media-trash/')
            || $n === 'configuration/brand.json' || in_array($n, ['database/', 'configuration/', 'integrity/', 'files/', 'files/uploads/', 'files/media-trash/', Catalog::APP_PREFIX], true)
            || str_starts_with($n, Catalog::APP_PREFIX);
        if (!$ok) { return 'an entry outside the backup layout'; }
        if (str_starts_with($n, Catalog::APP_PREFIX) && $n !== Catalog::APP_PREFIX) {
            // application files: never server configuration, runtime data, uploads or version control (the same rule as the backup)
            $rel = substr($n, strlen(Catalog::APP_PREFIX));
            $segs = explode('/', rtrim($rel, '/'));
            for ($i = 1; $i < count($segs); $i++) {
                if (Catalog::applicationSkip(implode('/', array_slice($segs, 0, $i)), true) !== null) { return 'an application entry in an excluded folder'; }
            }
            if (Catalog::applicationSkip(rtrim($rel, '/'), str_ends_with($rel, '/')) !== null) { return 'an application entry that is never part of a backup'; }
        }
        if (str_starts_with($n, 'files/uploads/') || str_starts_with($n, 'files/media-trash/')) {
            $base = strtolower(basename($n));
            if (in_array($base, array_map('strtolower', Catalog::CONTROL_FILES), true) && $base !== 'index.html') { return 'a server control file'; }
            foreach (explode('.', $base) as $i => $part) {    // any executable extension anywhere in the name (shell.php.jpg)
                if ($i > 0 && in_array($part, Catalog::EXECUTABLE, true)) { return 'an executable file'; }
            }
        }
        return null;
    }

    /** "size<TAB>mode<TAB>mtime<TAB>entry" lines. @return array<string,array{size:int,mode:int,mtime:int}> */
    public static function parseInventory(string $text): array
    {
        $out = [];
        foreach (explode("\n", $text) as $l) {
            if (preg_match('/^(\d+)\t([0-7]{3,4})\t(\d+)\t(.+)$/', $l, $mm)) {
                $out[$mm[4]] = ['size' => (int) $mm[1], 'mode' => octdec($mm[2]), 'mtime' => (int) $mm[3]];
            }
        }
        return $out;
    }

    public static function printable(string $s): string
    {
        return (string) preg_replace('/[^\x20-\x7E\x{80}-\x{10FFFF}]/u', '?', mb_convert_encoding($s, 'UTF-8', 'UTF-8'));
    }

    public static function human(int $b): string
    {
        foreach (['B', 'KB', 'MB', 'GB', 'TB'] as $i => $u) {
            if ($b < 1024 ** ($i + 1) || $u === 'TB') { return $i === 0 ? $b . ' B' : round($b / 1024 ** $i, 1) . ' ' . $u; }
        }
        return $b . ' B';
    }
}
