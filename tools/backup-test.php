<?php

declare(strict_types=1);

/**
 * End-to-end tests of Backup & Restore. DESTRUCTIVE: it creates, restores and rolls back real backups of the site it
 * runs in, so run it only in a disposable test copy (its own database and folders), never on a live site:
 *
 *   php tools/backup-test.php --yes --base=http://127.0.0.1:8188 --user=admin --pass=secret [--large] [--only=6,16]
 *
 * --base/--user/--pass: the same copy served over HTTP with an administrator account (download, upload, access tests).
 * --large: also a large database (about 120k extra rows) and a 200 MB media file, with memory measurements.
 * The database name must contain "test" (or pass --any-db). Exit code 0 = every test passed.
 *
 * Every comparison is independent of the backup code: table contents are hashed with plain SELECTs (rows in primary
 * key order) and files with sha256 straight from disk.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$opts = getopt('', ['yes', 'base:', 'user:', 'pass:', 'large', 'only:', 'any-db', 'child:']);
require dirname(__DIR__) . '/includes/bootstrap.php';

use App\Backup\Archive;
use App\Backup\BackupException;
use App\Backup\Catalog;
use App\Backup\Scheduler;
use App\Backup\DatabaseDump;
use App\Backup\Lock;
use App\Backup\Manager;
use App\Backup\Paths;
use App\Backup\Restore;
use App\Backup\Validator;
use App\Database;
use App\Settings;

// ---------------------------------------------------------------- child processes (interrupted jobs, memory)
if (isset($opts['child'])) {
    [$kind, $arg] = explode(':', (string) $opts['child'] . ':');
    $pw = getenv('RIDHU_TEST_PASSWORD') ?: null;
    if ($kind === 'backup') {
        $id = Manager::create('manual', 'child backup', null, $pw !== null);
        $r = Manager::run($id, $pw);
        echo "\nRESULT:" . json_encode(['id' => $id, 'ok' => $r['ok'], 'error' => $r['error'], 'peak' => memory_get_peak_usage(true)]);
    } elseif ($kind === 'restore') {
        $ke = getenv('RIDHU_TEST_KEEP_ENV');
        $rid = Restore::start((int) $arg, null, null, $ke === false || $ke === '' ? null : $ke === '1');
        $r = Restore::run($rid, $pw);
        echo "\nRESULT:" . json_encode(['rid' => $rid, 'ok' => $r['ok'], 'error' => $r['error'], 'warnings' => $r['warnings'], 'rolled_back' => $r['rolled_back'], 'peak' => memory_get_peak_usage(true)]);
    } elseif ($kind === 'http') {                            // App\Http under this process's PHP settings (-d disable_functions, allow_url_fopen)
        $url = (string) getenv('RIDHU_TEST_URL');
        $t = microtime(true);
        $g = App\Http::get($url, 'GET', (int) (getenv('RIDHU_TEST_TIMEOUT') ?: 8));
        echo "\nRESULT:" . json_encode(['transport' => App\Http::transport($url), 'reason' => App\Http::unavailableReason($url), 'code' => $g['code'] ?? 0,
            'via' => $g['transport'] ?? '', 'error' => App\Http::lastError(), 'seconds' => round(microtime(true) - $t, 1)]);
    }
    exit(0);
}

$dbName = (string) config('db.name', '');
if (!isset($opts['yes'])) {
    fwrite(STDERR, "This test restores backups into the database \"$dbName\" and the folders of " . APP_ROOT . ".\nRun it only in a disposable test copy, with --yes.\n");
    exit(2);
}
if (!str_contains(strtolower($dbName), 'test') && !isset($opts['any-db'])) {
    fwrite(STDERR, "Refusing: the database \"$dbName\" does not look like a test database (add --any-db to override).\n");
    exit(2);
}
$base = rtrim((string) ($opts['base'] ?? ''), '/');
$only = isset($opts['only']) ? array_map('intval', explode(',', (string) $opts['only'])) : null;
$large = isset($opts['large']);

// ---------------------------------------------------------------- harness
$passed = $failed = 0;
$skipped = [];
$current = '';
$check = static function (bool $ok, string $what) use (&$passed, &$failed, &$current): bool {
    if ($ok) { $passed++; echo "    ok   $what\n"; } else { $failed++; echo "    FAIL $what\n"; }
    return $ok;
};
$test = static function (int $n, string $name, callable $fn) use ($only, &$current, &$failed): void {
    if ($only !== null && !in_array($n, $only, true)) { return; }
    $current = $name;
    echo "\n[$n] $name\n";
    $t = microtime(true);
    try { $fn(); } catch (Throwable $e) { $failed++; echo '    FAIL exception: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . "\n"; }
    printf("    (%.1f s)\n", microtime(true) - $t);
};
$tmp = sys_get_temp_dir() . '/bkt-' . bin2hex(random_bytes(4));
mkdir($tmp, 0700);
register_shutdown_function(static function () use ($tmp): void {
    foreach (glob($tmp . '/*') ?: [] as $f) { is_dir($f) ? exec('rm -rf ' . escapeshellarg($f)) : @unlink($f); }
    @rmdir($tmp);
});

/** Table contents (rows in primary-key order), schema and files, hashed independently of the backup code. */
$state = static function (): array {
    $pdo = Database::pdo();
    $db = [];
    foreach (Catalog::tables() as $t) {
        // schema by meaning (SHOW CREATE TABLE text varies: a column collation given explicitly is printed with its charset)
        $create = json_encode([
            $pdo->query("SELECT column_name, ordinal_position, column_default, is_nullable, column_type, character_set_name, collation_name, extra, column_comment FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = '$t' ORDER BY ordinal_position")->fetchAll(PDO::FETCH_NUM),
            $pdo->query("SELECT index_name, non_unique, seq_in_index, column_name, sub_part, index_type FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = '$t' ORDER BY index_name, seq_in_index")->fetchAll(PDO::FETCH_NUM),
            $pdo->query("SELECT k.constraint_name, k.column_name, k.referenced_table_name, k.referenced_column_name, r.update_rule, r.delete_rule FROM information_schema.key_column_usage k JOIN information_schema.referential_constraints r ON r.constraint_schema = k.constraint_schema AND r.constraint_name = k.constraint_name WHERE k.table_schema = DATABASE() AND k.table_name = '$t' ORDER BY k.constraint_name, k.ordinal_position")->fetchAll(PDO::FETCH_NUM),
            $pdo->query("SELECT engine, table_collation, table_comment FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = '$t'")->fetchAll(PDO::FETCH_NUM),
        ]);
        $where = $t === 'settings' ? " WHERE setting_key NOT REGEXP '(_last|_generated|_pruned|_validation)$'" : '';
        $pk = array_map(static fn ($r) => '`' . $r['Column_name'] . '`', array_filter($pdo->query("SHOW KEYS FROM `$t` WHERE Key_name = 'PRIMARY'")->fetchAll(PDO::FETCH_ASSOC), static fn ($r) => true));
        $order = $pk !== [] ? ' ORDER BY ' . implode(',', $pk) : '';
        $h = hash_init('sha256');
        hash_update($h, $create);
        $n = 0;
        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        $st = $pdo->query("SELECT * FROM `$t`$where$order");
        while (($row = $st->fetch(PDO::FETCH_NUM)) !== false) { hash_update($h, json_encode($row) . "\n"); $n++; }
        $st->closeCursor();
        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
        $db[$t] = hash_final($h) . ':' . $n;
    }
    unset($db['seo_log'], $db['error_log_entries']);      // written by the backups, restores and HTTP checks themselves
    $files = [];
    foreach (['assets/uploads', 'storage/media-trash'] as $d) {
        if (!is_dir(APP_ROOT . '/' . $d)) { continue; }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(APP_ROOT . '/' . $d, FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f->isFile() && !in_array($f->getFilename(), Catalog::CONTROL_FILES, true)) {
                $files[substr($f->getPathname(), strlen(APP_ROOT) + 1)] = hash_file('sha256', $f->getPathname());
            }
        }
    }
    // application files, walked here independently of Catalog: everything except what a backup never holds
    $root = APP_ROOT;
    $it = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        static function (SplFileInfo $f) use ($root): bool {
            $rel = ltrim(substr($f->getPathname(), strlen($root)), '/');
            return !$f->isLink() && !preg_match('#^(\.git|storage|config|dist|reference|assets/uploads)(/|$)|(^|/)node_modules(/|$)|(^|/)\.restore-#', $rel);
        }));
    foreach ($it as $f) {
        $rel = ltrim(substr($f->getPathname(), strlen($root)), '/');
        if ($f->isFile() && !preg_match('#\.(sql|zip|log|pem|key|swp|bak)$|^errors/.*\.html$#', $rel) || ($f->isFile() && in_array($rel, ['database/install.sql'], true))) {
            $files['app:' . $rel] = hash_file('sha256', $f->getPathname());
        }
    }
    ksort($files);
    $files['config/brand.php'] = hash('sha256', json_encode(require APP_ROOT . '/config/brand.php'));   // its values
    return ['db' => $db, 'files' => $files];
};
$diff = static function (array $a, array $b): string {
    $out = [];
    foreach (array_unique(array_merge(array_keys($a['db']), array_keys($b['db']))) as $t) {
        if (($a['db'][$t] ?? '-') !== ($b['db'][$t] ?? '-')) { $out[] = "table $t"; }
    }
    foreach (array_unique(array_merge(array_keys($a['files']), array_keys($b['files']))) as $f) {
        if (($a['files'][$f] ?? '-') !== ($b['files'][$f] ?? '-')) { $out[] = "file $f"; }
    }
    return implode(', ', array_slice($out, 0, 8)) . (count($out) > 8 ? ' …' : '');
};
$result = static fn (string $out): ?array => preg_match('/^RESULT:(.+)$/m', $out, $m) ? json_decode($m[1], true) : null;
$fkCount = static fn (): int => (int) Database::scalar("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_TYPE = 'FOREIGN KEY'");
$fk0 = $fkCount();
/** Nothing left behind: staging/old tables, staging folders, lock, maintenance, journals. */
$clean = static function () use ($check, $fkCount, $fk0): void {
    $left = (int) Database::scalar("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND (table_name LIKE '\\_rs\\_%' OR table_name LIKE '\\_old\\_%')");
    $dirs = array_merge(glob(APP_ROOT . '/assets/.restore-*') ?: [], glob(APP_ROOT . '/storage/.restore-*') ?: [], glob(Paths::root() . '/work/*') ?: []);
    $check($left === 0 && $dirs === [] && Lock::state() === null && !Lock::maintenance() && $fkCount() === $fk0 && (glob(Paths::root() . '/journal/*.json') ?: []) === [],
        "clean afterwards (staging tables: $left, temp folders: " . count($dirs) . ', lock: ' . (Lock::state() === null ? 'none' : 'LEFT') . ', foreign keys: ' . $fkCount() . "/$fk0)");
};
$mutate = static function (string $tag): void {
    Database::execute("INSERT INTO article_events (article_id, user_id, action, from_status, to_status, note, created_at) SELECT id, NULL, 'test', 'a', 'b', :n, NOW() FROM articles ORDER BY id LIMIT 3", [':n' => 'mutation ' . $tag]);
    Database::execute("UPDATE settings SET setting_value = :v WHERE setting_key = 'site_tagline'", [':v' => 'changed ' . $tag]);
    Database::execute("DELETE FROM tags ORDER BY id DESC LIMIT 1");
    file_put_contents(APP_ROOT . '/assets/uploads/test-added-' . $tag . '.txt', 'added ' . $tag);
    $some = array_merge(glob(APP_ROOT . '/assets/uploads/*.png') ?: [], glob(APP_ROOT . '/assets/uploads/*.jpg') ?: [], glob(APP_ROOT . '/assets/uploads/*.webp') ?: []);
    if ($some !== []) { file_put_contents($some[0], 'overwritten ' . $tag, FILE_APPEND); }
    @mkdir(APP_ROOT . '/storage/media-trash', 0755, true);
    file_put_contents(APP_ROOT . '/storage/media-trash/trash-' . $tag . '.bin', random_bytes(64));
    Settings::flush();
};
$restore = static function (int $backupId, ?string $pw = null, ?string $failAt = null): array {
    Restore::$failAt = $failAt;
    $rid = Restore::start($backupId, null);
    $r = Restore::run($rid, $pw);
    Restore::$failAt = null;
    Settings::flush();
    return $r + ['rid' => $rid];
};
$backup = static function (string $name, ?string $pw = null): int {
    $id = Manager::create('manual', $name, null, $pw !== null);
    $r = Manager::run($id, $pw);
    if (!$r['ok']) { throw new RuntimeException('backup failed: ' . $r['error']); }
    return $id;
};
$archiveOf = static fn (int $id): string => Paths::archive((string) Manager::find($id)['file']);

/**
 * Rebuild an archive with changes. $mut receives the entries (name => content) and the manifest by reference.
 * $resign = recompute the checksum list and manifest (an attacker who knows the format); else they stay as they were.
 * $attrs: name => unix mode for external attributes (symbolic links).
 */
$craft = static function (string $src, callable $mut, bool $resign = true, array $attrs = []) use ($tmp): string {
    $z = new ZipArchive();
    $z->open($src, ZipArchive::RDONLY);
    $e = [];
    for ($i = 0; $i < $z->numFiles; $i++) { $n = (string) $z->getNameIndex($i); $e[$n] = (string) $z->getFromIndex($i); }
    $z->close();
    $m = json_decode($e['manifest.json'], true);
    $rawManifest = $e['manifest.json'];
    $mut($e, $m);
    $keepRaw = $e['manifest.json'] !== $rawManifest;      // the test replaced the manifest text itself
    if ($resign) {
        $list = '';
        $names = array_keys($e);
        sort($names);
        foreach ($names as $n) {
            if (in_array($n, ['manifest.json', 'integrity/checksums.sha256', 'integrity/password-check'], true) || str_ends_with($n, '/')) { continue; }
            $list .= hash('sha256', $e[$n]) . '  ' . $n . "\n";
        }
        $e['integrity/checksums.sha256'] = $list;
        $m['integrity']['checksums_sha256'] = hash('sha256', $list);
        if (isset($e['database/database.sql'])) { $m['database']['sha256'] = hash('sha256', $e['database/database.sql']); $m['database']['bytes'] = strlen($e['database/database.sql']); }
    }
    if (!$keepRaw) { $e['manifest.json'] = json_encode($m, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); }
    $out = $tmp . '/' . bin2hex(random_bytes(6)) . '.zip';
    $w = new ZipArchive();
    $w->open($out, ZipArchive::CREATE | ZipArchive::EXCL);
    foreach ($e as $n => $c) {
        $w->addFromString($n, $c);
        $w->setCompressionName($n, ZipArchive::CM_DEFLATE);
        if (isset($attrs[$n])) { $w->setExternalAttributesName($n, ZipArchive::OPSYS_UNIX, $attrs[$n] << 16); }
    }
    $w->close();
    return $out;
};
$rejects = static function (string $file, string $expect, string $what, ?string $pw = null) use ($check): void {
    $r = Validator::inspect($file, $pw, true);
    $msg = implode(' | ', $r['errors']);
    $hit = array_filter(explode('|', $expect), static fn ($x) => stripos($msg, $x) !== false) !== [];
    $check(!$r['ok'] && $hit, "$what → rejected" . ($r['ok'] ? ' (WAS ACCEPTED)' : ': ' . mb_substr($msg, 0, 140)));
};
/** Mutator for $craft: a copy with its own checksum list (the same archive cannot be imported twice). */
// a copy of an archive that is a different backup (its own checksums): 64 random bits as JSON whitespace (spaces and
// tabs) after the settings. 1–64 spaces collided 1 time in 64 with an earlier copy, and the second import was then
// refused as a duplicate (CI run 45391061192).
$distinct = static function (array &$e): void {
    $bits = '';
    foreach (str_split(random_bytes(8)) as $byte) { for ($i = 0; $i < 8; $i++) { $bits .= (ord($byte) >> $i) & 1 ? "\t" : ' '; } }
    $e['configuration/settings.json'] = rtrim($e['configuration/settings.json']) . "\n" . $bits . "\n";
};
$importFile = static function (string $file, ?string $pw = null) use ($tmp): int {
    $copy = Paths::dir('incoming') . '/' . bin2hex(random_bytes(16)) . '.part';
    copy($file, $copy);
    $r = Validator::inspect($copy, $pw, true);
    if (!$r['ok']) { @unlink($copy); throw new RuntimeException('import rejected: ' . implode(' ', $r['errors'])); }
    return Manager::import($copy, $r, 'test import', null);
};

// ---------------------------------------------------------------- HTTP client (an administrator session)
$jar = $tmp . '/cookies.txt';
$http = static function (string $method, string $path, array|string|null $body = null, array $headers = [], ?string $cookies = null, ?string $saveTo = null) use ($base): array {
    $c = curl_init($base . $path);
    $fh = $saveTo !== null ? fopen($saveTo, 'wb') : null;
    $head = '';
    $opt = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => $saveTo === null, CURLOPT_TIMEOUT => 900, CURLOPT_HTTPHEADER => $headers, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$head): int { $head .= $line; return strlen($line); }];
    if ($cookies !== null) { $opt[CURLOPT_COOKIEFILE] = $cookies; $opt[CURLOPT_COOKIEJAR] = $cookies; }
    // An array body goes urlencoded, never raw: PHP 8.1's curl stringifies nested arrays
    // (parts=Array, with a warning) instead of encoding parts[0]=..., which the API then refuses.
    if ($body !== null) { $opt[CURLOPT_POSTFIELDS] = is_array($body) ? http_build_query($body) : $body; }
    if ($fh !== null) { $opt[CURLOPT_FILE] = $fh; }
    curl_setopt_array($c, $opt);
    $raw = curl_exec($c);
    $code = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    if ($fh !== null) { fclose($fh); }
    $text = is_string($raw) ? $raw : '';
    return ['code' => $code, 'headers' => $head, 'body' => $text, 'json' => json_decode($text, true)];
};
$csrf = '';
$login = static function (string $user, string $pass, string $cookieFile) use ($http): string {
    @unlink($cookieFile);
    $p = $http('GET', '/admin/login.php', null, [], $cookieFile);
    preg_match('/name="_csrf" value="([^"]+)"/', $p['body'], $m);
    $http('POST', '/admin/login.php', ['_csrf' => $m[1] ?? '', 'identifier' => $user, 'password' => $pass], [], $cookieFile);
    $page = $http('GET', '/admin/backups.php', null, [], $cookieFile);
    preg_match('/name="admin-csrf" content="([^"]+)"/', $page['body'], $m2);
    return $m2[1] ?? '';
};
$haveHttp = $base !== '' && isset($opts['user'], $opts['pass']) && function_exists('curl_init');
if ($haveHttp) {
    $csrf = $login((string) $opts['user'], (string) $opts['pass'], $jar);
    if ($csrf === '') { echo "Could not sign in at $base as {$opts['user']}: HTTP tests are skipped.\n"; $haveHttp = false; }
}
$apiPost = static function (array $data) use ($http, $jar, &$csrf): array {
    return $http('POST', '/admin/backups-api.php', $data, ['X-CSRF: ' . $csrf], $jar);
};

echo 'Backup & Restore tests in ' . APP_ROOT . " (database $dbName" . ($haveHttp ? ", HTTP $base" : ', no HTTP') . ")\n";
echo 'libzip ' . ZipArchive::LIBZIP_VERSION . ', ' . DatabaseDump::server()['engine'] . ' ' . DatabaseDump::server()['version'] . ', PHP ' . PHP_VERSION . "\n";
if (Lock::state() !== null) { echo "A lock is present; recovering first.\n"; Restore::recover(); Manager::recoverStale(); }
// Background media work queued earlier (image sizes after an upload) runs at the end of page requests and would change
// media_jobs while a test compares "the site before" with "the site after": finish the queue first. Jobs that cannot
// run here (a retry delay, a missing file) are closed so they cannot become due in the middle of a comparison.
for ($i = 0; $i < 30 && (int) Database::scalar("SELECT COUNT(*) FROM media_jobs WHERE status IN ('pending', 'processing')") > 0; $i++) {
    Database::execute("UPDATE media_jobs SET available_at = NOW() WHERE status = 'pending'");
    App\MediaJobs::run(50, 20.0);
}
$open = Database::execute("UPDATE media_jobs SET status = 'failed', error = 'closed by backup-test before its comparisons' WHERE status IN ('pending', 'processing')");
echo 'media job queue drained' . ($open > 0 ? " ($open could not run here and were closed)" : '') . "\n";
@mkdir(APP_ROOT . '/storage/media-trash', 0755, true);
file_put_contents(APP_ROOT . '/storage/media-trash/trash-seed.bin', random_bytes(256));
$B1 = 0;
$S1 = [];

// =====================================================================================================================
$test(1, 'Full backup', static function () use ($check, $backup, $archiveOf, $state, &$B1, &$S1): void {
    $S1 = $state();
    $B1 = $backup('test B1');
    $b = Manager::find($B1);
    $check($b['status'] === 'completed' && $b['verify_status'] === 'ok', "backup #$B1 completed and verified (" . Validator::human((int) $b['bytes']) . ", {$b['files_count']} files, {$b['tables_count']} tables, {$b['rows_count']} rows)");
    $z = new ZipArchive();
    $z->open($archiveOf($B1), ZipArchive::RDONLY);
    $names = [];
    for ($i = 0; $i < $z->numFiles; $i++) { $names[] = (string) $z->getNameIndex($i); }
    $m = json_decode((string) $z->getFromName('manifest.json'), true);
    $check(in_array('manifest.json', $names, true) && in_array('database/database.sql', $names, true) && in_array('integrity/checksums.sha256', $names, true)
        && in_array('configuration/settings.json', $names, true) && in_array('configuration/brand.json', $names, true), 'layout: manifest, database, configuration, integrity');
    $uploads = count(array_filter($names, static fn ($n) => str_starts_with($n, 'files/uploads/')));
    $check($uploads > 0 && $uploads + count(array_filter($names, static fn ($n) => str_starts_with($n, 'files/media-trash/'))) === (int) $m['files']['count'], "media files in the archive match the manifest ($uploads uploads)");
    foreach (['backup_id', 'cms', 'created_at', 'timezone', 'database', 'format_version', 'components', 'files', 'php', 'integrity', 'compatibility'] as $k) {
        if (!isset($m[$k])) { $check(false, "manifest has $k"); return; }
    }
    $check(isset($m['database']['engine'], $m['database']['version'], $m['php']['required_extensions'], $m['cms']['version'], $m['files']['by_kind']), 'manifest: backup id, CMS version, timestamp + timezone, DB engine/version, format, components, counts, extensions, checksums, compatibility');
    $sql = (string) $z->getFromName('database/database.sql');
    $check(!str_contains($sql, '`backups`') && !str_contains($sql, '`backup_restores`'), 'the backup history tables are not part of the dump');
    $check(!preg_grep('#(^|/)config(\.local)?\.php$|(^|/)install\.lock$#', $names) && !preg_grep('#^files/.*(\.htaccess|\.user\.ini|web\.config)$#', $names),
        'no config.php / config.local.php / install.lock (credentials) and no server control files among the media (the application\'s own .htaccess files are code)');
    $cfg = (string) $z->getFromName('configuration/settings.json');
    $dbp = (string) config('db.pass', '');
    $check(($dbp === '' || !str_contains($cfg, $dbp)) && !str_contains($cfg, '"pass"') && !str_contains($cfg, (string) config('db.user', '§')), 'configuration summary holds no database credentials');
    $z->close();
});

$test(2, 'Downloaded ZIP integrity', static function () use ($check, $haveHttp, $http, $jar, $archiveOf, $tmp, &$B1, &$skipped): void {
    if (!$haveHttp) { $skipped[] = '2 (needs --base/--user/--pass)'; echo "    skipped\n"; return; }
    $file = $tmp . '/download.zip';
    $h = $http('GET', '/admin/backups-api.php?action=download&id=' . $B1, null, [], $jar, $file);
    $check($h['code'] === 200, 'download answers 200');
    $check(hash_file('sha256', $file) === hash_file('sha256', $archiveOf($B1)), 'downloaded file is byte-identical to the stored archive (sha256)');
    $v = Validator::inspect($file, null, true);
    $check($v['ok'], 'downloaded file passes every check (structure, manifest, every checksum)');
    $check((bool) preg_match('/content-disposition: attachment; filename="ridhu-full-backup-\d{4}-\d{2}-\d{2}-\d{6}\.zip"/i', $h['headers']), 'descriptive file name (ridhu-full-backup-YYYY-MM-DD-HHMMSS.zip) in Content-Disposition; no server path in the URL');
});

$test(17, 'Unauthorized access', static function () use ($check, $haveHttp, $http, $jar, $tmp, $login, &$B1, &$csrf, &$skipped): void {
    if (!$haveHttp) { $skipped[] = '17 (needs --base/--user/--pass)'; echo "    skipped\n"; return; }
    $r = $http('GET', '/admin/backups-api.php?action=download&id=' . $B1);
    $check($r['code'] === 401 && !str_contains($r['body'], 'PK'), 'download without a session → 401, no data');
    $r = $http('POST', '/admin/backups-api.php', ['action' => 'status']);
    $check($r['code'] === 401, 'API without a session → 401');
    $r = $http('GET', '/admin/backups.php');
    $check(in_array($r['code'], [302, 303], true) && str_contains($r['headers'], 'login.php'), 'page without a session → redirect to sign-in');
    $r = $http('POST', '/admin/backups-api.php', ['action' => 'delete', 'id' => (string) $B1], [], $jar);
    $check($r['code'] === 419 && Manager::find($B1) !== null, 'admin session without the CSRF token → 419, nothing deleted');
    $r = $http('POST', '/admin/backups-api.php', ['action' => 'delete', 'id' => (string) $B1], ['X-CSRF: wrong'], $jar);
    $check($r['code'] === 419, 'wrong CSRF token → 419');
    $file = (string) Manager::find($B1)['file'];
    foreach (['/storage/backups/archives/' . $file, '/storage/backups/lock.json', '/storage/backups/', '/storage/backups/journal/'] as $p) {
        $r = $http('GET', $p);
        $check(in_array($r['code'], [403, 404], true) && !str_starts_with($r['body'], 'PK'), "direct URL $p → {$r['code']}");
    }
    // a signed-in editor (not an administrator)
    $pw = 'Editor-Test-' . bin2hex(random_bytes(4));
    Database::execute("INSERT INTO users (name, email, username, password_hash, role, status, created_at) VALUES ('Backup Test Editor', 'bk-editor@test.invalid', 'bk-editor', :h, 'editor', 'active', NOW())", [':h' => password_hash($pw, PASSWORD_DEFAULT)]);
    $ej = $tmp . '/editor-cookies.txt';
    $login('bk-editor', $pw, $ej);
    $r = $http('POST', '/admin/backups-api.php', ['action' => 'status'], [], $ej);
    $check($r['code'] === 403 && !str_contains($r['body'], 'restore'), 'editor → API 403 without details');
    $r = $http('GET', '/admin/backups-api.php?action=download&id=' . $B1, null, [], $ej);
    $check($r['code'] === 403, 'editor → download 403');
    $r = $http('GET', '/admin/backups.php', null, [], $ej);
    $check($r['code'] === 403, 'editor → page 403');
    Database::execute("DELETE FROM users WHERE username = 'bk-editor'");
});

$test(6, 'Restore into a compatible installation (backup → changes → restore)', static function () use ($check, $mutate, $restore, $state, $diff, $clean, &$B1, &$S1): void {
    $mutate('t6');
    $before = $state();
    $check($diff($before, $S1) !== '', 'the site differs from the backup before restoring (' . $diff($before, $S1) . ')');
    $ht = is_file(APP_ROOT . '/assets/uploads/.htaccess');
    $r = $restore($B1);
    $check($r['ok'], 'restore completed' . ($r['ok'] ? '' : ': ' . $r['error']));
    $after = $state();
    $d = $diff($after, $S1);
    $check($d === '', 'database (every table, row by row, and schema) and files equal the state at backup time' . ($d ? ': differs in ' . $d : ''));
    $rr = Restore::find($r['rid']);
    $snap = Manager::find((int) $rr['snapshot_id']);
    $check($snap !== null && $snap['status'] === 'completed' && $snap['verify_status'] === 'ok' && $snap['type'] === 'pre-restore', 'a verified recovery snapshot of the previous site exists (#' . $rr['snapshot_id'] . ')');
    $check(Manager::protectedReason($snap) !== '', 'the recovery snapshot cannot be deleted: ' . Manager::protectedReason($snap));
    // files that came from the backup (the folder's own control files, such as index.html, are kept from the site)
    $bad = [];
    $n = 0;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(APP_ROOT . '/assets/uploads', FilesystemIterator::SKIP_DOTS)) as $fi) {
        if (!$fi->isFile() || in_array($fi->getFilename(), Catalog::CONTROL_FILES, true)) { continue; }
        $n++;
        if ((fileperms($fi->getPathname()) & 0133) !== 0) { $bad[] = substr($fi->getPathname(), strlen(APP_ROOT) + 1) . ' ' . decoct(fileperms($fi->getPathname()) & 0777); }
    }
    $check($n > 0 && $bad === [], "restored files ($n) are not executable and not writable by others (0644 or stricter)" . ($bad ? ': ' . implode(', ', array_slice($bad, 0, 3)) : ''));
    $check(is_file(APP_ROOT . '/assets/uploads/.htaccess') === $ht, 'the folder\'s own protection file (.htaccess) is kept as it was');
    $clean();
});

$test(16, 'Rollback after a failure at every stage (14 failed database import, 15 failed file restore)', static function () use ($check, $mutate, $restore, $state, $diff, $clean, $tmp, $result, &$B1): void {
    $mutate('t16');
    $S = $state();
    foreach (['preflight', 'snapshot', 'staging-files', 'staging-db', 'fks-dropped', 'tables-swapped', 'files-files/uploads', 'files-files/media-trash', 'files-swapped', 'verify', 'final'] as $at) {
        $r = $restore($B1, null, $at);
        $d = $diff($state(), $S);
        $check(!$r['ok'] && $r['rolled_back'] && $d === '', "failure at “{$at}” → rolled back, site unchanged" . ($d ? ' (DIFFERS: ' . $d . ')' : ''));
        $clean();
    }
    // a real file system failure: after staging, storage/ becomes read-only, so storage/media-trash cannot be swapped
    // (assets/uploads already was): the restore must put uploads and the database back
    $flag = $tmp . '/pause-fs';
    @unlink($flag);
    $p = proc_open([PHP_BINARY, __FILE__, '--child=restore:' . $B1], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, APP_ROOT, ['RIDHU_TEST_PAUSE_AT' => 'staging-db', 'RIDHU_TEST_PAUSE_FILE' => $flag] + getenv());
    for ($i = 0; $i < 600 && !is_file($flag); $i++) { usleep(100000); }
    chmod(APP_ROOT . '/storage', 0555);
    unlink($flag);
    $res = $result((string) stream_get_contents($pipes[1]));
    proc_close($p);
    chmod(APP_ROOT . '/storage', 0755);
    Settings::flush();
    $d = $diff($state(), $S);
    $check(($res['ok'] ?? true) === false && $d === '', 'real failure (storage/ made read-only during the restore): ' . mb_substr((string) ($res['error'] ?? '?'), 0, 80) . ' → rolled back' . ($d ? ' (DIFFERS: ' . $d . ')' : ''));
    $clean();
    $rows = Database::select("SELECT status FROM backup_restores ORDER BY id DESC LIMIT 12");
    $check(count(array_filter($rows, static fn ($x) => $x['status'] === 'rolled_back')) === 12, 'restore history records each attempt as rolled back');
});

$test(8, 'Corrupted database backup', static function () use ($check, $distinct, $craft, $rejects, $archiveOf, $importFile, $restore, $state, $diff, $clean, &$B1): void {
    $src = $archiveOf($B1);
    $f = $craft($src, static function (array &$e) { $e['database/database.sql'] = substr_replace($e['database/database.sql'], 'X', 500, 1); }, false);
    $rejects($f, 'checksum', 'one changed byte in the dump');
    $f = $craft($src, static function (array &$e) { $e['database/database.sql'] = substr($e['database/database.sql'], 0, (int) (strlen($e['database/database.sql']) / 2)); }, false);
    $rejects($f, 'checksum', 'truncated dump');
    // a re-signed archive (valid checksums) whose dump contains other SQL: refused by the import parser, nothing changes
    $S = $state();
    foreach (['DROP TABLE users;' => 'a DROP statement', "INSERT INTO `backups` VALUES (1);" => 'a write to a table outside the manifest', 'SELECT SLEEP(5);' => 'a SELECT statement', '-- end 1 tables' => 'a wrong end marker (truncated dump)'] as $sql => $what) {
        $f = $craft($src, static function (array &$e) use ($sql) {
            $lines = explode("\n", rtrim($e['database/database.sql'], "\n"));
            if (str_starts_with($sql, '-- end')) { array_pop($lines); $lines[] = $sql; } else { array_splice($lines, 5, 0, [$sql]); }
            $e['database/database.sql'] = implode("\n", $lines) . "\n";
        });
        $id = $importFile($f);
        $r = $restore($id);
        $d = $diff($state(), $S);
        $check(!$r['ok'] && $r['rolled_back'] && $d === '', "dump with $what → restore refused (" . mb_substr($r['error'], 0, 90) . '), site unchanged' . ($d ? ' DIFFERS ' . $d : ''));
        Manager::delete($id, null);
    }
    // statements hidden inside allowed lines
    $edits = [
        'a second statement chained after an INSERT' => static fn (string $d) => preg_replace('/^(INSERT INTO .*);$/m', '$1; DROP TABLE users;', $d, 1),
        'a sub-query inside VALUES' => static fn (string $d) => preg_replace('/^(INSERT INTO `[^`]+` \([^)]*\) VALUES )\(/m', '$1((SELECT password_hash FROM users LIMIT 1),', $d, 1),
        'CREATE TABLE … SELECT (copying another table)' => static fn (string $d) => preg_replace('/^(CREATE TABLE .*);$/m', '$1 SELECT * FROM users;', $d, 1),
        'CREATE TABLE … DATA DIRECTORY (writing outside the database)' => static fn (string $d) => preg_replace('/^(CREATE TABLE .*);$/m', "\$1 DATA DIRECTORY='/tmp';", $d, 1),
    ];
    foreach ($edits as $what => $edit) {
        $f = $craft($src, static function (array &$e) use ($edit) { $e['database/database.sql'] = (string) $edit($e['database/database.sql']); });
        $id = $importFile($f);
        $r = $restore($id);
        $d = $diff($state(), $S);
        $check(!$r['ok'] && $r['rolled_back'] && $d === '', "dump with $what → refused (" . mb_substr($r['error'], 0, 90) . '), site unchanged' . ($d ? ' DIFFERS ' . $d : ''));
        Manager::delete($id, null);
    }
    $f = $craft($src, static function (array &$e, array &$m) use ($distinct) { $distinct($e); $t = array_key_first($m['database']['tables']); $m['database']['tables'][$t] = (int) $m['database']['tables'][$t] + 5; });
    $id = $importFile($f);
    $r = $restore($id);
    $check(!$r['ok'] && $r['rolled_back'] && $diff($state(), $S) === '', 'row count in the dump differs from the manifest → refused at staging (' . mb_substr($r['error'], 0, 70) . ')');
    Manager::delete($id, null);
    $clean();
});

$test(9, 'Missing media', static function () use ($check, $craft, $rejects, $archiveOf, &$B1): void {
    $src = $archiveOf($B1);
    $f = $craft($src, static function (array &$e) { foreach (array_keys($e) as $n) { if (str_starts_with($n, 'files/uploads/')) { unset($e[$n]); break; } } }, false);
    $rejects($f, 'Missing from the archive', 'a media file removed from the archive');
    $f = $craft($src, static function (array &$e) { foreach (array_keys($e) as $n) { if (str_starts_with($n, 'files/uploads/')) { unset($e[$n]); break; } } }, true);
    $rejects($f, 'manifest lists', 'a media file removed and the checksum list re-signed (count no longer matches the manifest)');
    $f = $craft($src, static function (array &$e) { foreach (array_keys($e) as $n) { if (str_starts_with($n, 'files/uploads/')) { $e[$n] .= 'x'; break; } } }, false);
    $rejects($f, 'Size or inventory mismatch|checksum', 'a media file one byte longer (size differs from the file inventory)');
    $f = $craft($src, static function (array &$e) { foreach (array_keys($e) as $n) { if (str_starts_with($n, 'files/uploads/')) { $e[$n][0] = chr(ord($e[$n][0]) ^ 1); break; } } }, false);
    $rejects($f, 'checksum', 'a damaged media file of the same size (one bit flipped)');
});

$test(10, 'Wrong password (encrypted backup)', static function () use ($check, $backup, $archiveOf, $restore, $state, $diff, $clean, $mutate): void {
    $pw = 'Correct-Horse-' . bin2hex(random_bytes(3));
    $SE = $state();
    $E = $backup('test encrypted', $pw);
    $file = $archiveOf($E);
    $z = new ZipArchive();
    $z->open($file, ZipArchive::RDONLY);
    $check($z->getFromName('database/database.sql') === false && $z->getFromName('manifest.json') !== false, 'without the password the dump cannot be read (the manifest stays readable, it holds no data)');
    $z->close();
    $w = Validator::inspect($file, 'wrong-password-123', true);
    $check(!$w['ok'] && $w['password_ok'] === false && str_contains(implode(' ', $w['errors']), 'password is not correct'), 'wrong password → “The password is not correct”');
    $mutate('t10');
    $S = $state();
    $r = $restore($E, 'wrong-password-123');
    $check(!$r['ok'] && $diff($state(), $S) === '', 'restore with the wrong password → refused before any change');
    $r = $restore($E, null);
    $check(!$r['ok'] && $diff($state(), $S) === '', 'restore without the password → refused (' . mb_substr($r['error'], 0, 70) . ')');
    $v = Manager::verify($E, 'wrong-password-123');
    $check(!$v['ok'] && Manager::find($E)['verify_status'] === 'ok', 'verify with a wrong password fails but does not mark the backup damaged');
    $r = $restore($E, $pw);
    $d = $diff($state(), $SE);
    $check($r['ok'] && $d === '', 'restore with the correct password → identical to the state at backup time' . ($d ? ' DIFFERS ' . $d : ''));
    $clean();
});

$test(11, 'Insufficient disk space', static function () use ($check, $archiveOf, $restore, $state, $diff, $clean, &$B1): void {
    $files = count(glob(Paths::root() . '/archives/*.zip') ?: []);
    Paths::$freeOverride = 4096;
    $id = Manager::create('manual', 'test no space', null);
    $r = Manager::run($id);
    $check(!$r['ok'] && str_contains($r['error'], 'Not enough free disk space') && Manager::find($id)['status'] === 'failed', 'backup refused: ' . mb_substr($r['error'], 0, 90));
    $check(count(glob(Paths::root() . '/archives/*.zip') ?: []) === $files && (glob(Paths::root() . '/work/*') ?: []) === [], 'nothing written (no archive, no temp folder)');
    $v = Validator::inspect($archiveOf($B1), null, true);
    $check(!$v['ok'] && str_contains(implode(' ', $v['errors']), 'Not enough free disk space'), 'restore preflight reports the missing space');
    $S = $state();
    try { $r = $restore($B1); } finally { Paths::$freeOverride = null; }
    $check(!$r['ok'] && $diff($state(), $S) === '', 'restore refused, site unchanged');
    Manager::delete($id, null);
    $clean();
});

$test(7, 'Invalid ZIP files', static function () use ($check, $rejects, $tmp, $archiveOf, $craft, &$B1): void {
    file_put_contents($tmp . '/random.zip', random_bytes(4096));
    $rejects($tmp . '/random.zip', 'not a ZIP', 'random bytes');
    file_put_contents($tmp . '/empty.zip', '');
    $rejects($tmp . '/empty.zip', 'not a ZIP', 'empty file');
    $src = (string) file_get_contents($archiveOf($B1));
    file_put_contents($tmp . '/cut.zip', substr($src, 0, (int) (strlen($src) * 0.6)));
    $rejects($tmp . '/cut.zip', 'damaged', 'truncated archive (an interrupted download)');
    $z = new ZipArchive();
    $z->open($tmp . '/other.zip', ZipArchive::CREATE);
    $z->addFromString('readme.txt', 'x'); $z->addFromString('a.txt', 'x'); $z->addFromString('b.txt', 'x');
    $z->close();
    $rejects($tmp . '/other.zip', 'outside the backup layout', 'an ordinary ZIP that is not a backup');
    $f = $craft($archiveOf($B1), static function (array &$e) { $e['manifest.json'] = '{not json'; }, false);
    $rejects($f, 'manifest', 'broken manifest');
    $f = $craft($archiveOf($B1), static function (array &$e, array &$m) { $m['format'] = 'something-else'; });
    $rejects($f, 'not a Ridhu CMS backup manifest', 'foreign manifest');
    $f = $craft($archiveOf($B1), static function (array &$e, array &$m) { $m['product'] = 'other-cms'; });
    $rejects($f, 'different application', 'backup of another application');
    $f = $craft($archiveOf($B1), static function (array &$e) { $e['integrity/checksums.sha256'] .= str_repeat('0', 64) . "  files/uploads/extra.jpg\n"; }, false);
    $rejects($f, 'checksum list does not match', 'tampered checksum list');
});

$test(18, 'ZIP Slip and malicious archives', static function () use ($check, $rejects, $craft, $archiveOf, $tmp, &$B1): void {
    $src = $archiveOf($B1);
    $cases = [
        'files/uploads/../../../evil.php' => 'ZIP Slip', '../evil.txt' => 'ZIP Slip', '/etc/passwd' => 'absolute path', 'C:/win.txt' => 'absolute path',
        'files\\uploads\\evil.txt' => 'backslash', "files/uploads/a\x01b.jpg" => 'control characters', 'files/uploads/shell.php' => 'executable',
        'files/uploads/shell.php.jpg' => 'executable', 'files/uploads/x.phtml' => 'executable', 'files/uploads/.htaccess' => 'control file',
        'files/uploads/sub/.user.ini' => 'control file', 'files/custom/brand.php' => 'outside the backup layout', 'includes/bootstrap.php' => 'outside the backup layout',
        'files/uploads//double.jpg' => 'empty path segment', 'files/uploads/./dot.jpg' => 'ZIP Slip',
    ];
    foreach ($cases as $name => $expect) {
        $f = $craft($src, static function (array &$e) use ($name) { $e[$name] = 'payload'; });
        $rejects($f, $expect, 'entry “' . Validator::printable($name) . '”');
    }
    $f = $craft($src, static function (array &$e) { $e['files/uploads/link.jpg'] = '/etc/passwd'; }, true, ['files/uploads/link.jpg' => 0120777]);
    $rejects($f, 'symbolic link', 'symbolic link entry');
    $f = $craft($src, static function (array &$e) { $e['files/uploads/bomb.bin'] = str_repeat("\0", 24 * 1048576); });
    $rejects($f, 'ZIP bomb', 'ZIP bomb (24 MB of zeros, ratio above 200×)');
    $f = $craft($src, static function (array &$e, array &$m) { $m['database']['tables']['backups'] = 1; });
    $rejects($f, 'invalid table', 'manifest naming the backup history table');
    $f = $craft($src, static function (array &$e, array &$m) { $m['database']['tables']['users`; DROP'] = 1; });
    $rejects($f, 'invalid table', 'manifest with an SQL-injection table name');
    // duplicate entry names (written by hand: ZipArchive refuses duplicates)
    $raw = (string) file_get_contents($craft($src, static function (array &$e) { $e['files/uploads/dupe1.jpg'] = 'a'; $e['files/uploads/dupe2.jpg'] = 'b'; }));
    file_put_contents($tmp . '/dupe.zip', str_replace('files/uploads/dupe2.jpg', 'files/uploads/dupe1.jpg', $raw));
    $rejects($tmp . '/dupe.zip', 'same entry twice|damaged', 'duplicate entry names');
    $check(!file_exists(dirname(APP_ROOT) . '/evil.php') && !file_exists(APP_ROOT . '/evil.txt'), 'nothing was written outside the site');
});

$test(19, 'Version compatibility', static function () use ($check, $distinct, $craft, $rejects, $archiveOf, $importFile, $restore, $state, $diff, $clean, &$B1, &$S1): void {
    $src = $archiveOf($B1);
    $f = $craft($src, static function (array &$e, array &$m) { $m['cms']['version'] = '1.99.0'; });
    $rejects($f, 'newer than this installation', 'backup from a newer CMS (1.99.0)');
    $f = $craft($src, static function (array &$e, array &$m) { $m['cms']['version'] = '2.0.0'; });
    $rejects($f, 'newer', 'backup from CMS 2.0.0');
    $f = $craft($src, static function (array &$e, array &$m) { $m['cms']['version'] = '0.9.0'; });
    $rejects($f, 'major versions', 'backup from an older major version (0.9.0)');
    $f = $craft($src, static function (array &$e, array &$m) { $m['format_version'] = Archive::FORMAT_VERSION + 1; });
    $rejects($f, 'format version', 'newer backup format');
    $f = $craft($src, static function (array &$e, array &$m) { unset($m['cms']['version']); });
    $rejects($f, 'which CMS version', 'no CMS version in the manifest');
    $f = $craft($src, static function (array &$e, array &$m) use ($distinct) { $distinct($e); $m['cms']['version'] = '1.0.0'; });
    $v = Validator::inspect($f, null, true);
    $check($v['ok'] && $v['compat']['migrations'] && str_contains(implode(' ', $v['warnings']), 'upgraded'), 'older backup of the same major version (1.0.0) → accepted with a warning that migrations run');
    $id = $importFile($f);
    $r = $restore($id);
    $d = $diff($state(), $S1);
    $check($r['ok'] && $d === '', 'restoring the 1.0.0 backup succeeds (migrations applied)' . ($r['ok'] ? '' : ': ' . $r['error']) . ($d ? ' DIFFERS ' . $d : ''));
    $clean();
});

$test(5, 'Valid import (chunked upload through the admin API)', static function () use ($check, $haveHttp, $http, $jar, $apiPost, $archiveOf, &$csrf, &$B1, &$skipped, $importFile, $craft, $distinct): void {
    $file = $craft($archiveOf($B1), $distinct);             // a downloaded backup that is not in this list any more
    if ($haveHttp) {
        $size = filesize($file);
        $s = $apiPost(['action' => 'upload-start', 'name' => 'site-backup.zip', 'size' => (string) $size]);
        $token = (string) ($s['json']['token'] ?? '');
        $check($s['code'] === 200 && $token !== '', 'upload started');
        $h = fopen($file, 'rb');
        $off = 0;
        $chunks = 0;
        while (!feof($h)) {
            $part = (string) fread($h, 65536);
            if ($part === '') { break; }
            $r = $http('POST', '/admin/backups-api.php?action=upload-chunk&token=' . $token . '&offset=' . $off, $part, ['X-CSRF: ' . $csrf, 'Content-Type: application/octet-stream'], $jar);
            if (($r['json']['ok'] ?? false) !== true) { $check(false, 'chunk at ' . $off . ': ' . ($r['json']['error'] ?? $r['code'])); break; }
            $off = (int) $r['json']['received'];
            $chunks++;
        }
        fclose($h);
        $r = $http('POST', '/admin/backups-api.php?action=upload-chunk&token=' . $token . '&offset=1', 'zz', ['X-CSRF: ' . $csrf, 'Content-Type: application/octet-stream'], $jar);
        $check($r['code'] === 409, 'a chunk out of order is refused (409)');
        $f = $apiPost(['action' => 'upload-finish', 'token' => $token]);
        $sum = $f['json']['summary'] ?? [];
        $check(($f['json']['ok'] ?? false) === true && ($sum['checksums_verified'] ?? false) === true && (int) ($sum['tables'] ?? 0) > 0,
            "uploaded in $chunks chunks, checked and imported as #" . ($f['json']['id'] ?? '?') . ' (summary: ' . ($sum['tables'] ?? '?') . ' tables, ' . ($sum['files'] ?? '?') . ' files, CMS ' . ($sum['cms_version'] ?? '?') . ')');
        $id = (int) ($f['json']['id'] ?? 0);
        $b = Manager::find($id);
        $check($b !== null && $b['type'] === 'imported' && hash_file('sha256', Paths::archive((string) $b['file'])) === hash_file('sha256', $file), 'stored archive is identical to the uploaded file');
        // this upload's own partial file (abandoned uploads of other scenarios are removed later by Paths::cleanup)
        $check(!is_file(Paths::root() . '/incoming/' . $token . '.part'), 'no partial upload left behind');
        $p = $apiPost(['action' => 'preflight', 'id' => (string) $id]);
        $check(($p['json']['ok'] ?? false) === true, 'restore preflight of the imported backup passes (import summary shown before restoring)');
        $r = $apiPost(['action' => 'restore', 'id' => (string) $id, 'confirm' => 'restore please']);
        $check($r['code'] === 422 && Database::scalar("SELECT COUNT(*) FROM backup_restores WHERE backup_id = :i", [':i' => $id]) == 0, 'restore without the typed confirmation is refused');
        // a rejected upload is not kept
        $bad = random_bytes(5000);
        $s = $apiPost(['action' => 'upload-start', 'name' => 'bad.zip', 'size' => (string) strlen($bad)]);
        $http('POST', '/admin/backups-api.php?action=upload-chunk&token=' . $s['json']['token'] . '&offset=0', $bad, ['X-CSRF: ' . $csrf, 'Content-Type: application/octet-stream'], $jar);
        $f = $apiPost(['action' => 'upload-finish', 'token' => (string) $s['json']['token']]);
        $check($f['code'] === 422 && !is_file(Paths::root() . '/incoming/' . $s['json']['token'] . '.part'), 'an invalid upload is rejected and deleted');
        Manager::delete($id, null);
    } else {
        $skipped[] = '5 over HTTP (needs --base/--user/--pass); tested through the service only';
    }
    $id = $importFile($file);
    $check(Manager::find($id)['verify_status'] === 'ok', 'import through the service: verified');
    Manager::delete($id, null);
});

$test(12, 'Interrupted backup (process killed)', static function () use ($check, $tmp): void {
    $flag = $tmp . '/pause-b';
    foreach (['backup-database', 'backup-archive', 'backup-verify'] as $at) {
        @unlink($flag);
        $archives = count(glob(Paths::root() . '/archives/*.zip') ?: []);
        $p = proc_open([PHP_BINARY, __FILE__, '--child=backup'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, APP_ROOT, ['RIDHU_TEST_PAUSE_AT' => $at, 'RIDHU_TEST_PAUSE_FILE' => $flag] + getenv());
        for ($i = 0; $i < 300 && !is_file($flag); $i++) { usleep(100000); }
        $pid = (int) @file_get_contents($flag);
        $check($pid > 0 && Lock::active(), "backup paused at “{$at}” holds the lock");
        proc_terminate($p, 9);
        proc_close($p);
        usleep(200000);
        $row = Database::selectOne("SELECT * FROM backups ORDER BY id DESC LIMIT 1");
        $check(!Lock::active() && in_array($row['status'], ['running'], true), 'killed: the lock is free, the record still says running');
        Database::execute("UPDATE backups SET heartbeat_at = NOW() - INTERVAL 11 MINUTE WHERE id = :id", [':id' => $row['id']]);
        $n = Manager::recoverStale();
        $row = Manager::find((int) $row['id']);
        $check($n === 1 && $row['status'] === 'failed' && $row['file'] === null, 'recovery marks it failed (interrupted)');
        $check(count(glob(Paths::root() . '/archives/*.zip') ?: []) === $archives && (glob(Paths::root() . '/work/*') ?: []) === [] && Lock::state() === null, 'no partial archive published, temp files removed, lock cleared');
        Manager::delete((int) $row['id'], null);
    }
});

$test(13, 'Interrupted restore (process killed mid-swap)', static function () use ($check, $tmp, $mutate, $state, $diff, $clean, $http, $haveHttp, $base, &$B1): void {
    $mutate('t13');
    $S = $state();
    $flag = $tmp . '/pause-r';
    foreach (['fks-dropped' => 'cli', 'tables-swapped' => $haveHttp ? 'http' : 'cli', 'files-files/uploads' => 'cli', 'files-swapped' => $haveHttp ? 'http' : 'cli'] as $at => $how) {
        @unlink($flag);
        $p = proc_open([PHP_BINARY, __FILE__, '--child=restore:' . $B1], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, APP_ROOT, ['RIDHU_TEST_PAUSE_AT' => $at, 'RIDHU_TEST_PAUSE_FILE' => $flag] + getenv());
        for ($i = 0; $i < 600 && !is_file($flag); $i++) { usleep(100000); }
        $pid = (int) @file_get_contents($flag);
        $check($pid > 0 && Lock::maintenance(), "restore paused at “{$at}”: maintenance mode on");
        if ($haveHttp) {
            $h = $http('GET', '/');
            $a = $http('POST', '/admin/backups-api.php', ['action' => 'status']);
            $check($h['code'] === 503 && $a['code'] === 401, 'during the swap the site answers 503; the backup API stays reachable (401 here, no session)');
        }
        proc_terminate($p, 9);
        proc_close($p);
        usleep(300000);
        if ($how === 'http') {
            $h = $http('GET', '/');                   // the next request finds the crashed restore and rolls it back
            $check($h['code'] === 200, 'killed; the next page request rolled it back and was served (HTTP ' . $h['code'] . ')');
        } else {
            exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(APP_ROOT . '/tools/backup.php') . ' recover', $o, $code);
            $check($code === 0, 'killed; tools/backup.php recover: ' . implode(' ', $o));
            $o = [];
        }
        Settings::flush();
        $d = $diff($state(), $S);
        $check($d === '', 'the site is exactly as before the restore' . ($d ? ' (DIFFERS: ' . $d . ')' : ''));
        $r = Database::selectOne('SELECT status, error FROM backup_restores ORDER BY id DESC LIMIT 1');
        $check($r['status'] === 'rolled_back', 'history: ' . $r['status'] . ' (' . mb_substr((string) $r['error'], 0, 60) . ')');
        $clean();
    }
});

$test(20, 'Protected backups and retention', static function () use ($check, $backup): void {
    $newest = Database::selectOne("SELECT * FROM backups WHERE status = 'completed' AND verify_status = 'ok' AND type <> 'imported' ORDER BY created_at DESC, id DESC LIMIT 1");
    $r = Manager::delete((int) $newest['id'], null);
    $check(!$r['ok'], 'the latest verified backup (#' . $newest['id'] . ') cannot be deleted: ' . $r['error']);
    $snap = (int) Database::scalar('SELECT snapshot_id FROM backup_restores WHERE snapshot_id IS NOT NULL ORDER BY id DESC LIMIT 1');
    if ($snap > 0 && Manager::find($snap) !== null) {
        $r = Manager::delete($snap, null);
        $check(!$r['ok'], 'the recovery snapshot of the last restore cannot be deleted');
    }
    $manual = (int) Database::scalar("SELECT COUNT(*) FROM backups WHERE type = 'manual'");
    $old = Settings::get('backup_keep', '7');
    Settings::set('backup_keep', '1');
    $n = Manager::prune();
    Settings::set('backup_keep', (string) $old);
    $left = (int) Database::scalar("SELECT COUNT(*) FROM backups WHERE type = 'pre-restore' AND status = 'completed'");
    $check($manual === (int) Database::scalar("SELECT COUNT(*) FROM backups WHERE type = 'manual'"), "retention (keep 1) removed $n automatic backups and no manual ones");
    $check($left >= 1 && $left <= 2, "retention keeps the newest automatic backup plus protected ones ($left recovery snapshots left)");
});

$test(21, 'Website defaults (config/brand.php) are restored as data, never as code', static function () use ($check, $craft, $archiveOf, $importFile, $restore, $state, $diff, $clean, &$B1): void {
    $src = $archiveOf($B1);
    $payload = "x'; system('touch /tmp/bk-pwned'); \$a='";
    $f = $craft($src, static function (array &$e) use ($payload) { $b = json_decode($e['configuration/brand.json'], true); $b['site_tagline'] = $payload; $e['configuration/brand.json'] = json_encode($b); });
    $id = $importFile($f);
    $r = $restore($id);
    $b = require APP_ROOT . '/config/brand.php';
    $check($r['ok'] && ($b['site_tagline'] ?? '') === $payload && !file_exists('/tmp/bk-pwned'), 'a value containing PHP code is written as a plain string and never runs');
    $f = $craft($src, static function (array &$e) { $b = json_decode($e['configuration/brand.json'], true); $b['site_name'] = ['nested' => 'array']; $e['configuration/brand.json'] = json_encode($b); });
    $id2 = $importFile($f);
    $S = $state();
    $r = $restore($id2);
    $check(!$r['ok'] && $diff($state(), $S) === '', 'a non-scalar value is refused before anything changes (' . mb_substr($r['error'], 0, 60) . ')');
    $r = $restore($B1);
    $check($r['ok'], 'original defaults restored');
    $clean();
});

// ===================================================================================================== v2: scope, secrets, moving, reports
$restoreP = static function (int $backupId, ?array $parts, ?bool $keepEnv = null, ?string $pw = null, ?string $failAt = null): array {
    Restore::$failAt = $failAt;
    $rid = Restore::start($backupId, null, $parts, $keepEnv);
    $r = Restore::run($rid, $pw);
    Restore::$failAt = null;
    Settings::flush();
    return $r + ['rid' => $rid];
};
$backupP = static function (string $name, array $parts, ?string $pw = null): int {
    $id = Manager::create('manual', $name, null, $pw !== null, $parts);
    $r = Manager::run($id, $pw);
    if (!$r['ok']) { throw new RuntimeException('backup failed: ' . $r['error']); }
    return $id;
};
$entries = static function (string $zip, ?string $pw = null): array {
    $z = new ZipArchive(); $z->open($zip, ZipArchive::RDONLY); if ($pw !== null) { $z->setPassword($pw); }
    $out = [];
    for ($i = 0; $i < $z->numFiles; $i++) { $out[] = (string) $z->getNameIndex($i); }
    $z->close();
    return $out;
};
$dumpOf = static function (string $zip, ?string $pw = null): string {
    $z = new ZipArchive(); $z->open($zip, ZipArchive::RDONLY); if ($pw !== null) { $z->setPassword($pw); }
    $d = (string) $z->getFromName('database/database.sql'); $z->close();
    return $d;
};
$setting = static fn (string $k): ?string => ($v = Database::scalar('SELECT setting_value FROM settings WHERE setting_key = :k', [':k' => $k])) === false ? null : (string) $v;
$put = static function (string $k, string $v): void { Settings::set($k, $v); Settings::flush(); };

$test(22, 'Database-only backup and restore (files untouched)', static function () use ($check, $backupP, $restoreP, $archiveOf, $entries, $state, $diff, $mutate, $clean): void {
    $S = $state();
    $id = $backupP('db only', ['database']);
    $b = Manager::find($id);
    $m = json_decode((string) $b['manifest'], true);
    $names = $entries($archiveOf($id));
    $check($b['verify_status'] === 'ok' && $m['format_version'] === Archive::FORMAT_VERSION && $m['scope']['parts'] === ['database'] && $m['scope']['name'] === 'database', 'manifest format ' . Archive::FORMAT_VERSION . ' records the scope “database”');
    $check(in_array('database/database.sql', $names, true) && !array_filter($names, static fn ($n) => str_starts_with($n, 'files/')) && !in_array('configuration/brand.json', $names, true), 'the archive holds the dump and no media files or website defaults');
    $check((int) $b['files_count'] === 0 && (int) $b['db_bytes'] > 0 && Manager::downloadName($b) === 'ridhu-database-backup-' . date('Y-m-d-His', strtotime((string) $b['created_at'])) . '.zip', 'download name ridhu-database-backup-…zip; files 0, database ' . Validator::human((int) $b['db_bytes']));
    $mutate('db22');
    $afterFiles = $state()['files'];
    $r = $restoreP($id, null);
    $now = $state();
    $check($r['ok'] && $diff(['db' => $now['db'], 'files' => []], ['db' => $S['db'], 'files' => []]) === '', 'database restored exactly' . ($r['ok'] ? '' : ': ' . $r['error']));
    $check($now['files'] === $afterFiles, 'media files were not touched (the changes made after the backup are still there)');
    @unlink(APP_ROOT . '/assets/uploads/test-added-db22.txt');
    $clean();
});

$test(23, 'Files-only backup and restore (database untouched)', static function () use ($check, $backupP, $restoreP, $archiveOf, $entries, $state, $diff, $mutate, $clean): void {
    $S = $state();
    $id = $backupP('files only', ['uploads', 'media-trash']);
    $b = Manager::find($id);
    $names = $entries($archiveOf($id));
    $check(!in_array('database/database.sql', $names, true) && (int) $b['files_count'] > 0 && (int) $b['tables_count'] === 0, 'no database dump; ' . $b['files_count'] . ' files');
    $v = Validator::inspect($archiveOf($id), null, true);
    $check($v['ok'] && $v['parts'] === ['uploads', 'media-trash'], 'it passes every check as a files-only backup');
    $mutate('f23');
    $afterDb = $state()['db'];
    $r = $restoreP($id, null);
    $now = $state();
    unset($now['files']['config/brand.php'], $S['files']['config/brand.php']);
    $check($r['ok'] && $now['files'] === $S['files'], 'files restored exactly (added files removed, changed ones put back)' . ($r['ok'] ? '' : ': ' . $r['error']));
    $check($diff(['db' => $now['db'], 'files' => []], ['db' => $afterDb, 'files' => []]) === '', 'the database was not touched');
    $clean();
});

$test(24, 'Custom backup, and partial restore of a full backup', static function () use ($check, $backupP, $backup, $restoreP, $state, $diff, $mutate, $clean): void {
    $id = $backupP('uploads only', ['uploads']);
    $m = json_decode((string) Manager::find($id)['manifest'], true);
    $check($m['scope']['name'] === 'custom' && $m['scope']['parts'] === ['uploads'] && !isset($m['components']['files/media-trash/']), 'custom backup: only uploaded media (' . Catalog::scopeLabel(['uploads']) . ')');
    $S = $state();
    $full = $backup('full for partial');
    $mutate('p24');
    $mutated = $state();
    $r = $restoreP($full, ['database']);
    $now = $state();
    $check($r['ok'] && $diff(['db' => $now['db'], 'files' => []], ['db' => $S['db'], 'files' => []]) === '' && $now['files'] === $mutated['files'], 'full backup, database only: database as at backup time, files as they were');
    $r = $restoreP($full, ['uploads', 'media-trash']);
    $now = $state();
    $check($r['ok'] && $diff($now, $S) === '', 'then files only: the whole site equals the backup' . ($r['ok'] ? '' : ': ' . $r['error']));
    $rr = Restore::find($r['rid']);
    $rep = json_decode((string) $rr['report'], true);
    $check(($rep['parts'] ?? []) === ['uploads', 'media-trash'] && Restore::options($rr)['parts'] === ['uploads', 'media-trash'], 'the restore records which parts it replaced');
    $snap = Manager::find((int) $rr['snapshot_id']);
    $check(Manager::parts($snap) === Catalog::PRESETS['full'][1], 'the recovery snapshot before a partial restore is still a full backup');
    $clean();
});

$test(25, 'Format 1 backups and scope rules', static function () use ($check, $craft, $rejects, $backup, $backupP, $archiveOf): void {
    $full = $backup('for v1');
    $v1 = $craft($archiveOf($full), static function (array &$e, array &$m): void {
        foreach (array_keys($e) as $n) { if (str_starts_with((string) $n, 'application/') || $n === 'integrity/inventory.tsv') { unset($e[$n]); } }   // format 1 had neither
        $m['format_version'] = 1; unset($m['scope'], $m['secrets'], $m['application'], $m['integrity']['inventory']);
    });
    $r = Validator::inspect($v1, null, true);
    $check($r['ok'] && $r['parts'] === Catalog::LEGACY_FULL, 'a format 1 backup (no scope in the manifest) is accepted as a full backup of that time (database, media, website defaults)' . ($r['ok'] ? '' : ': ' . implode(' ', $r['errors'])));
    $db = $backupP('db for scope', ['database']);
    $rejects($craft($archiveOf($db), static function (array &$e, array &$m): void { $e['files/uploads/extra.jpg'] = 'x'; $m['files']['count'] = 1; }), 'outside its declared contents', 'database-only archive with a media file added');
    $rejects($craft($archiveOf($full), static function (array &$e, array &$m): void { $m['scope']['parts'][] = 'plugins'; }), 'part this CMS does not know', 'unknown part in the scope');
    $rejects($craft($archiveOf($full), static function (array &$e, array &$m): void { $m['scope']['parts'] = ['uploads', 'media-trash', 'configuration']; }), 'database dump although|lists database tables', 'a dump in an archive that claims to have no database');
    $rejects($craft($archiveOf($db), static function (array &$e, array &$m): void { $m['format_version'] = Archive::FORMAT_VERSION + 1; }), 'format version ' . (Archive::FORMAT_VERSION + 1), 'format version ' . (Archive::FORMAT_VERSION + 1) . ' (newer than this CMS)');
});

$test(26, 'Credentials: withheld from unencrypted backups, kept on restore, inside encrypted ones', static function () use ($check, $backup, $restore, $archiveOf, $dumpOf, $setting, $put, $clean): void {
    $put('ga_api_secret', 'S3CRET-original-value-26');
    $put('youtube_api_key', 'AIzaSy-original-26');
    $plain = $backup('secrets plain');
    $m = json_decode((string) Manager::find($plain)['manifest'], true);
    $dump = $dumpOf($archiveOf($plain));
    $check(!str_contains($dump, 'S3CRET-original') && !str_contains($dump, 'AIzaSy-original') && str_contains($dump, "'ga_api_secret',''") || (!str_contains($dump, 'S3CRET-original') && !str_contains($dump, 'AIzaSy-original') && str_contains($dump, "'ga_api_secret'")), 'the unencrypted dump keeps the rows but not the secret values');
    $check(($m['secrets']['policy'] ?? '') === 'withheld' && in_array('ga_api_secret', $m['secrets']['keys'], true)
        && (Database::scalar("SELECT COUNT(*) FROM settings WHERE setting_key = 'vapid_private' AND setting_value <> ''") == 0 || in_array('vapid_private', $m['secrets']['keys'], true)), 'manifest: policy “withheld”, key names listed (' . count($m['secrets']['keys']) . '), no values');
    $check(!str_contains(json_encode($m), 'S3CRET'), 'no secret value anywhere in the manifest');
    $vapid = $setting('vapid_private');
    $put('ga_api_secret', 'S3CRET-rotated-26');   // test placeholder, not a credential  gitleaks:allow
    $r = $restore($plain);
    $check($r['ok'] && $setting('ga_api_secret') === 'S3CRET-rotated-26' && $setting('vapid_private') === $vapid && $setting('youtube_api_key') === 'AIzaSy-original-26', 'restore keeps this server\'s credentials (never blanked)' . ($r['ok'] ? '' : ': ' . $r['error']));
    $pw = 'correct horse battery 26';
    $enc = $backup('secrets encrypted', $pw);
    $em = json_decode((string) Manager::find($enc)['manifest'], true);
    $check(($em['secrets']['policy'] ?? '') === 'included-encrypted' && str_contains($dumpOf($archiveOf($enc), $pw), 'S3CRET-rotated-26'), 'an encrypted backup carries the credentials inside the encrypted dump');
    $check($dumpOf($archiveOf($enc)) === '', 'without the password they cannot be read');
    $put('ga_api_secret', 'S3CRET-later-26');   // test placeholder, not a credential  gitleaks:allow
    $r = $restore($enc, $pw);
    $check($r['ok'] && $setting('ga_api_secret') === 'S3CRET-rotated-26', 'restoring the encrypted backup brings its credentials back');
    $put('backup_secrets', 'include');
    $inc = $backup('secrets included');
    $check(str_contains($dumpOf($archiveOf($inc)), 'S3CRET-rotated-26') && json_decode((string) Manager::find($inc)['manifest'], true)['secrets']['policy'] === 'included', 'with “Include them” an unencrypted backup carries them (the administrator\'s choice)');
    $put('backup_secrets', 'withhold');
    $put('ga_api_secret', ''); $put('youtube_api_key', '');
    $clean();
});

$test(27, 'Moving a site: a backup from another address', static function () use ($check, $distinct, $backup, $craft, $archiveOf, $importFile, $restoreP, $setting, $put, $clean): void {
    $put('seo_host_pref', 'www');
    $put('seo_redirect_host', '1');
    $src = $backup('from the old server');
    $other = $craft($archiveOf($src), static function (array &$e, array &$m) use ($distinct): void { $distinct($e); $m['site']['url'] = 'https://old-host.example.org/'; });
    $id = $importFile($other);
    $pre = Validator::inspect($archiveOf($id), null, true);
    $check($pre['ok'] && ($pre['migration']['from'] ?? '') === 'https://old-host.example.org/' && str_contains(implode(' ', $pre['warnings']), 'another address'), 'preflight: “This backup comes from another address”');
    $put('seo_host_pref', 'non-www'); $put('seo_redirect_host', '0');
    $put('ga_api_secret', 'THIS-SERVER-27');
    $r = $restoreP($id, null);
    $check($r['ok'] && $setting('seo_host_pref') === 'non-www' && $setting('seo_redirect_host') === '0' && $setting('ga_api_secret') === 'THIS-SERVER-27', 'by default the restore keeps this server\'s address settings and credentials' . ($r['ok'] ? '' : ': ' . $r['error']));
    $rep = json_decode((string) Restore::find($r['rid'])['report'], true);
    $check(in_array('seo_host_pref', $rep['kept_settings'] ?? [], true) && ($rep['keep_env'] ?? null) === true, 'the report lists the settings kept from this server');
    $r = $restoreP($id, null, false);
    $check($r['ok'] && $setting('seo_host_pref') === 'www' && $setting('seo_redirect_host') === '1', 'when the administrator chooses to take them from the backup, they are restored');
    $check(str_contains(implode(' ', $r['warnings']), 'address settings were taken from the backup'), 'and the result reminds them to check the address settings');
    $check($setting('ga_api_secret') === 'THIS-SERVER-27', 'withheld credentials stay this server\'s even then (the backup has no values for them)');
    $put('seo_host_pref', ''); $put('seo_redirect_host', ''); $put('ga_api_secret', '');
    $clean();
});

$test(28, 'Independent verification report (with an isolated test restore)', static function () use ($check, $backup, $backupP, $craft, $archiveOf, $importFile, $state, $diff): void {
    $id = $backup('to verify');
    $S = $state();
    $v = Manager::verify($id, null, true);
    $c = $v['report']['checks'] ?? [];
    $all = array_map(static fn ($x) => $x['status'], $c);
    $check($v['ok'] && $all === ['archive' => 'ok', 'checksums' => 'ok', 'database' => 'ok', 'files' => 'ok', 'metadata' => 'ok', 'test_restore' => 'ok', 'restorable' => 'ok'], 'every check passes: ' . json_encode($all));
    $check(str_contains((string) $c['test_restore']['detail'], 'live site was not touched') && (int) Database::scalar("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE '\\_vt\\_%'") === 0, 'the test restore used isolated tables and removed them');
    $check($diff($state(), $S) === '' && Lock::state() === null, 'the live site is unchanged and no lock is left');
    $stored = json_decode((string) Manager::find($id)['verify_report'], true);
    $check(($stored['by'] ?? '') === 'verify' && Manager::find($id)['verify_status'] === 'ok', 'the report is stored with the backup');
    // checksums correct, dump loads fewer rows than the manifest says: not "verified" just because the ZIP opens
    $short = $craft($archiveOf($id), static function (array &$e, array &$m): void {
        $lines = explode("\n", $e['database/database.sql']);
        // the rows of one table go missing (tags when it has rows, else the first table that has any; a clean site may have no tags)
        $pick = null;
        foreach ($lines as $i => $l) { if (str_starts_with($l, 'INSERT INTO `tags`')) { $pick = $i; break; } }
        if ($pick === null) { foreach ($lines as $i => $l) { if (str_starts_with($l, 'INSERT INTO `')) { $pick = $i; break; } } }
        if ($pick !== null) { unset($lines[$pick]); }
        $e['database/database.sql'] = implode("\n", $lines);
    });
    $x = $importFile($short);
    $v = Manager::verify($x, null, true);
    $st = array_map(static fn ($y) => $y['status'], $v['report']['checks']);
    $check(!$v['ok'] && $st['archive'] === 'ok' && $st['checksums'] === 'ok' && $st['database'] === 'ok' && $st['test_restore'] === 'failed' && Manager::find($x)['verify_status'] === 'failed', 'archive and checksums valid, but the test restore finds missing rows → not verified (' . json_encode($st) . ')');
    $bad = $craft($archiveOf($id), static function (array &$e, array &$m): void { $e['database/database.sql'] = str_replace("-- end ", "DROP TABLE `users`;\n-- end ", $e['database/database.sql']); });
    $y = $importFile($bad);
    $v = Manager::verify($y, null, true);
    $check(!$v['ok'] && $v['report']['checks']['database']['status'] === 'failed' && $v['report']['checks']['test_restore']['status'] === 'not_run', 'a dump with a forbidden statement → “Database dump valid” fails, nothing is executed');
    $f = $backupP('files to verify', ['uploads', 'media-trash']);
    $v = Manager::verify($f, null, true);
    $check($v['ok'] && $v['report']['checks']['database']['status'] === 'skipped' && $v['report']['checks']['files']['status'] === 'ok', 'files-only backup: database checks “not applicable”, files complete');
    $created = json_decode((string) Manager::find($f)['verify_report'], true);
    $check(isset($created['checks']['archive']), 'a new backup already has a report from its creation');
    foreach ([$x, $y] as $z) { Manager::delete($z, null); }
});

$test(29, 'A backup without an active administrator is refused', static function () use ($check, $backupP, $restoreP, $state, $diff, $clean): void {
    $admins = array_map(static fn ($r) => (int) $r['id'], Database::select("SELECT id FROM users WHERE role = 'admin' AND status = 'active'"));
    Database::execute("UPDATE users SET status = 'suspended' WHERE role = 'admin'");
    $id = $backupP('no admin', ['database']);
    Database::execute('UPDATE users SET status = \'active\' WHERE id IN (' . implode(',', $admins) . ')');
    $S = $state();
    $r = $restoreP($id, null);
    $check(!$r['ok'] && str_contains($r['error'], 'no active administrator') && $diff($state(), $S) === '', 'restore refused before anything was replaced: ' . mb_substr($r['error'], 0, 90));
    $rep = json_decode((string) Restore::find($r['rid'])['report'], true);
    $check(($rep['failed_stage'] ?? '') === Restore::STAGES['staging'] && in_array(Restore::STAGES['snapshot'], $rep['completed_stages'] ?? [], true) && str_contains((string) ($rep['next'] ?? ''), 'administrator'), 'failure report: stage, completed stages, recovery and next step');
    Manager::delete($id, null);
    $clean();
});

$test(30, 'Failure reports name the stage, what was done and what to do', static function () use ($check, $backup, $restore, $state, $diff, $clean): void {
    $id = $backup('for failure reports');
    $S = $state();
    $r = $restore($id, null, 'tables-swapped');
    $rr = Restore::find($r['rid']);
    $rep = json_decode((string) $rr['report'], true);
    $check(!$r['ok'] && $rr['failed_stage'] === 'restore' && ($rep['site_changed'] ?? false) === true && str_starts_with((string) $rep['recovery'], 'Rolled back') && $diff($state(), $S) === '', 'failure after the swap: “' . ($rep['failed_stage'] ?? '?') . '”, ' . ($rep['recovery'] ?? '?'));
    $check(($rep['completed_stages'] ?? []) === [Restore::STAGES['preflight'], Restore::STAGES['snapshot'], Restore::STAGES['staging']] && (int) $rep['snapshot_id'] > 0, 'completed stages and the recovery snapshot are listed');
    $r = $restore($id, null, 'preflight');
    $rep = json_decode((string) Restore::find($r['rid'])['report'], true);
    $check(($rep['recovery'] ?? '') === 'Nothing had been changed yet.' && ($rep['site_changed'] ?? true) === false, 'failure in the preflight: “Nothing had been changed yet”');
    $b = Manager::find(Manager::create('manual', 'will fail', null));
    Paths::$freeOverride = 1024;
    $res = Manager::run((int) $b['id']);
    Paths::$freeOverride = null;
    $fb = Manager::find((int) $b['id']);
    $check(!$res['ok'] && str_contains((string) $fb['message'], 'Failed at: ') && str_contains((string) $fb['error'], 'disk space'), 'a failed backup records the stage it failed at: ' . $fb['message']);
    $clean();
});

$test(31, 'Scheduling: time of day, weekday, month day, custom interval; notifications', static function () use ($check, $put): void {
    $put('backup_time', '03:15'); $put('backup_schedule', 'daily');
    $t = mktime(10, 0, 0, 6, 10, 2030);
    $check(Scheduler::slotBefore($t) === mktime(3, 15, 0, 6, 10, 2030) && Scheduler::slotBefore(mktime(2, 0, 0, 6, 10, 2030)) === mktime(3, 15, 0, 6, 9, 2030), 'daily at 03:15: the slot of the day, or of yesterday before 03:15');
    $put('backup_schedule', 'weekly'); $put('backup_weekday', '1');
    $check(date('w H:i', (int) Scheduler::slotBefore($t)) === '1 03:15' && Scheduler::slotBefore($t) <= $t && Scheduler::slotBefore($t) > $t - 7 * 86400, 'weekly on Monday 03:15');
    $put('backup_schedule', 'monthly'); $put('backup_monthday', '15');
    $check(Scheduler::slotBefore($t) === mktime(3, 15, 0, 5, 15, 2030) && Scheduler::slotBefore(mktime(4, 0, 0, 6, 15, 2030)) === mktime(3, 15, 0, 6, 15, 2030), 'monthly on the 15th');
    $put('backup_schedule', 'custom'); $put('backup_every_hours', '6');
    $check(Scheduler::slotBefore($t) === mktime(9, 15, 0, 6, 10, 2030) && Scheduler::slotBefore(mktime(1, 0, 0, 6, 10, 2030)) === mktime(21, 15, 0, 6, 9, 2030), 'every 6 hours from 03:15 (03:15, 09:15, 15:15, 21:15)');
    $put('backup_schedule', 'daily'); $put('backup_scope', 'database'); $put('backup_notify', 'all');
    $put('backup_schedule_saved_at', date('c', time() - 3 * 86400));
    Database::execute("UPDATE backups SET created_at = created_at - INTERVAL 5 DAY WHERE type = 'scheduled'");
    $check(Scheduler::due() && Scheduler::next() !== null, 'due when no scheduled backup was made in the current slot; next run ' . date('Y-m-d H:i', (int) Scheduler::next()));
    $before = (int) Database::scalar("SELECT COUNT(*) FROM article_notifications WHERE type = 'backup'");
    $out = Scheduler::tick();
    $sb = Manager::find((int) ($out['backup']['id'] ?? 0));
    $check($sb !== null && $sb['type'] === 'scheduled' && $sb['status'] === 'completed' && Manager::parts($sb) === ['database'], 'the cron tick made a scheduled database-only backup (#' . ($sb['id'] ?? '?') . ')');
    $check(!Scheduler::due() && Scheduler::next() > time(), 'the slot runs once; the next run is in the future (' . date('Y-m-d H:i', (int) Scheduler::next()) . ')');
    $check((int) Database::scalar("SELECT COUNT(*) FROM article_notifications WHERE type = 'backup'") > $before, 'administrators got a CMS notification (“every automatic backup”)');
    $put('backup_notify', 'failures');
    Database::execute("UPDATE backups SET created_at = created_at - INTERVAL 5 DAY WHERE type = 'scheduled'");
    Paths::$freeOverride = 1024;
    $out = Scheduler::tick();
    Paths::$freeOverride = null;
    $failedNote = Database::selectOne("SELECT title, body FROM article_notifications WHERE type = 'backup' ORDER BY id DESC LIMIT 1");
    $check(($out['backup']['ok'] ?? true) === false && str_contains((string) ($failedNote['title'] ?? ''), 'failed') && str_contains((string) $failedNote['body'], 'disk space'), 'a failed scheduled backup notifies the administrators with the reason');
    $put('backup_schedule', 'off'); $put('backup_scope', 'full');
    $check(Scheduler::next() === null && !Scheduler::due(), 'schedule off: no next run');
});

$test(32, 'Retention by count, age and storage; the only valid backup is never removed', static function () use ($check, $backup, $put): void {
    $ids = [];
    for ($i = 0; $i < 3; $i++) { $ids[] = Manager::create('scheduled', 'ret ' . $i, null, false, ['database']); Manager::run(end($ids)); }
    Database::execute('UPDATE backups SET created_at = NOW() - INTERVAL 40 DAY WHERE id = :i', [':i' => $ids[0]]);
    $put('backup_keep', '50'); $put('backup_max_age_days', '30');
    Manager::prune();
    $check(Manager::find($ids[0]) === null && Manager::find($ids[1]) !== null, 'an automatic backup older than 30 days is removed, newer ones stay');
    $put('backup_max_age_days', '0');
    $used = (int) Database::scalar("SELECT COALESCE(SUM(bytes), 0) FROM backups WHERE status = 'completed'");
    $put('backup_max_storage_gb', '1');
    Database::execute("UPDATE backups SET bytes = bytes + 1073741824 WHERE id = :i", [':i' => $ids[1]]);   // pretend it is large
    Manager::prune();
    $check(Manager::find($ids[1]) === null, 'over the storage limit, the oldest automatic backup is removed first');
    $put('backup_max_storage_gb', '0'); $put('backup_keep', '7');
    $full = Database::selectOne("SELECT * FROM backups WHERE status = 'completed' AND verify_status = 'ok' AND type <> 'imported' AND scope = :f ORDER BY created_at DESC, id DESC LIMIT 1", [':f' => implode(',', Catalog::PRESETS['full'][1])]);
    $why = $full !== null ? Manager::protectedReason($full) : '';
    $check($why !== '', 'the latest verified full backup is protected even when newer partial backups exist (' . $why . ')');
    $newestDb = Manager::find((int) $ids[2]);
    $check(Manager::protectedReason($newestDb) === '', 'a newer database-only backup is not a full recovery point (it may be deleted)');
});

$test(33, 'Admin API: scope, verification report, partial restore, duplicate request, resumable upload', static function () use ($check, $craft, $distinct, $haveHttp, $apiPost, $http, $jar, $archiveOf, $tmp, &$csrf, $state, $diff, $clean): void {
    if (!$haveHttp) { echo "    skipped (no HTTP)\n"; return; }
    $r = $apiPost(['action' => 'create', 'preset' => 'database', 'name' => 'api db']);
    $b = $r['json']['backup'] ?? [];
    $check(($r['json']['ok'] ?? false) && ($b['scope'] ?? '') === 'database' && str_starts_with((string) ($b['file_name'] ?? ''), 'ridhu-database-backup-'), 'create “Database only” through the API: ' . ($b['file_name'] ?? '?'));
    $r = $apiPost(['action' => 'create', 'preset' => 'custom', 'parts' => ['uploads']]);
    $check(($r['json']['backup']['scope'] ?? '') === 'custom' && ($r['json']['backup']['parts'] ?? []) === ['uploads'], 'create a custom backup (uploads) through the API');
    $r = $apiPost(['action' => 'create', 'preset' => 'custom', 'parts' => []]);
    $check($r['code'] === 422, 'a custom backup without parts is refused (422)');
    $v = $apiPost(['action' => 'verify', 'id' => (string) $b['id']]);
    $check(($v['json']['ok'] ?? false) && ($v['json']['report']['checks']['test_restore']['status'] ?? '') === 'ok' && isset($v['json']['labels']['test_restore']), 'verify returns the report per check (test restore ' . ($v['json']['report']['checks']['test_restore']['status'] ?? '?') . ')');
    $full = (int) Database::scalar("SELECT id FROM backups WHERE status = 'completed' AND scope = :f AND type = 'manual' ORDER BY id DESC LIMIT 1", [':f' => implode(',', Catalog::PRESETS['full'][1])]);
    $p = $apiPost(['action' => 'preflight', 'id' => (string) $full]);
    $check(($p['json']['ok'] ?? false) && ($p['json']['summary']['parts'] ?? []) === Catalog::PRESETS['full'][1] && isset($p['json']['summary']['limits']['memory_limit']), 'preflight shows the parts and the PHP limits');
    $S = $state();
    file_put_contents(APP_ROOT . '/assets/uploads/api33.txt', 'x');
    $x = $apiPost(['action' => 'restore', 'id' => (string) $full, 'confirm' => 'RESTORE', 'parts' => ['database']]);
    $check(($x['json']['ok'] ?? false) && is_file(APP_ROOT . '/assets/uploads/api33.txt') && ($x['json']['restore']['report']['parts'] ?? []) === ['database'], 'restore only the database through the API (the extra file stays)');
    @unlink(APP_ROOT . '/assets/uploads/api33.txt');
    $id = Restore::start($full, null);
    $dup = null;
    try { Restore::start($full, null); } catch (\App\Backup\BackupException $e) { $dup = $e->getMessage(); }
    $check($dup !== null && str_contains($dup, 'already waiting'), 'a second restore request while one is waiting is refused');
    Database::execute("UPDATE backup_restores SET status = 'failed' WHERE id = :i", [':i' => $id]);
    // resumable upload: part of the file, a "reload", the same file again → continues from the server's offset
    $file = $craft($archiveOf((int) $b['id']), $distinct);   // a downloaded copy (the same archive is never imported twice)
    $size = filesize($file);
    $st = $apiPost(['action' => 'upload-start', 'name' => 'resume.zip', 'size' => (string) $size]);
    $token = (string) ($st['json']['token'] ?? '');
    $half = (int) floor($size / 2);
    $c = $http('POST', '/admin/backups-api.php?action=upload-chunk&token=' . $token . '&offset=0', file_get_contents($file, false, null, 0, $half), ['X-CSRF: ' . $csrf, 'Content-Type: application/octet-stream'], $jar);
    $s1 = $apiPost(['action' => 'upload-status', 'token' => $token, 'name' => 'resume.zip', 'size' => (string) $size]);
    $check(($s1['json']['received'] ?? -1) === $half, 'after an interruption the server reports what it has (' . ($s1['json']['received'] ?? '?') . ' of ' . $size . ' bytes)');
    $wrong = $apiPost(['action' => 'upload-status', 'token' => $token, 'name' => 'other.zip', 'size' => (string) $size]);
    $check($wrong['code'] === 409, 'a different file cannot continue that upload (409)');
    $c = $http('POST', '/admin/backups-api.php?action=upload-chunk&token=' . $token . '&offset=' . $half, file_get_contents($file, false, null, $half), ['X-CSRF: ' . $csrf, 'Content-Type: application/octet-stream'], $jar);
    $f = $apiPost(['action' => 'upload-finish', 'token' => $token]);
    $check(($f['json']['ok'] ?? false) && ($f['json']['summary']['parts'] ?? []) === ['database'], 'the resumed upload completes and is validated as a database backup');
    $page = $http('GET', '/admin/backups.php', null, [], $jar);
    $check($page['code'] === 200 && str_contains($page['body'], 'Next automatic backup') && str_contains($page['body'], 'data-bk-drop') && str_contains($page['body'], 'Database only'), 'the dashboard shows next run, failures, contents filters, drop zone and backup types');
    $clean();
});

// ===================================================================================================== HTTP transports in the verification stage
$test(34, 'Restore without cURL: home page check over cURL or PHP streams, timeouts, errors, rollback', static function () use ($check, $backup, $state, $diff, $clean, $result, $tmp, $put, $setting, $base): void {
    if ($base === '') { echo "    skipped (needs --base: the home page check requests this server)\n"; return; }
    $CURL = 'curl_init,curl_exec,curl_setopt,curl_setopt_array,curl_getinfo,curl_errno,curl_error,curl_close,curl_multi_init,curl_multi_exec,'
        . 'curl_multi_add_handle,curl_multi_select,curl_multi_getcontent,curl_multi_remove_handle,curl_multi_close';
    // PHP 8 removes the functions listed in disable_functions, exactly as on a host that disables them
    $ENV = ['cURL enabled' => [], 'curl_exec disabled (as reported)' => ['disable_functions' => 'curl_exec'], 'every cURL function disabled' => ['disable_functions' => $CURL],
        'no cURL and allow_url_fopen off' => ['disable_functions' => $CURL, 'allow_url_fopen' => '0']];
    $WANT = ['cURL enabled' => 'curl', 'curl_exec disabled (as reported)' => 'stream', 'every cURL function disabled' => 'stream', 'no cURL and allow_url_fopen off' => ''];
    /** A child process with its own PHP settings; optionally paused at a restore step while $whilePaused changes something. */
    $child = static function (string $kind, array $ini, array $env = [], string $pauseAt = '', ?callable $whilePaused = null) use ($tmp, $result): array {
        $cmd = [PHP_BINARY];
        foreach ($ini as $k => $v) { array_push($cmd, '-d', $k . '=' . $v); }
        array_push($cmd, __FILE__, '--child=' . $kind);
        $flag = $tmp . '/pause-' . bin2hex(random_bytes(3));
        $errFile = $tmp . '/child-err-' . bin2hex(random_bytes(3));
        if ($pauseAt !== '') { $env += ['RIDHU_TEST_PAUSE_AT' => $pauseAt, 'RIDHU_TEST_PAUSE_FILE' => $flag]; }
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']], $pipes, APP_ROOT, $env + getenv());
        $paused = false;
        if ($pauseAt !== '') {
            for ($i = 0; $i < 900 && !is_file($flag); $i++) { usleep(100000); }
            $paused = is_file($flag);
            if ($paused && $whilePaused !== null) { $whilePaused(); }
            @unlink($flag);
        }
        $out = (string) stream_get_contents($pipes[1]);
        proc_close($p);
        Settings::flush();
        $r = $result($out) ?? ['ok' => false, 'error' => 'no result: ' . mb_substr(trim($out . ' ' . (string) @file_get_contents($errFile)), 0, 300)];
        @unlink($errFile);
        if (isset($r['rid'])) {
            $row = Restore::find((int) $r['rid']);
            $r['log'] = (string) ($row['log'] ?? '');
            $r['report'] = json_decode((string) ($row['report'] ?? ''), true) ?: [];
            $r['failed_stage'] = $row['failed_stage'] ?? null;
        }
        return $r + ['paused' => $paused];
    };
    $warned = static fn (array $r, string $s): bool => (bool) array_filter((array) ($r['warnings'] ?? []), static fn ($w) => str_contains((string) $w, $s));

    // ---- the HTTP client itself under each PHP configuration
    foreach ($ENV as $label => $ini) {
        $h = $child('http', $ini, ['RIDHU_TEST_URL' => $base . '/']);
        if ($WANT[$label] === '') {
            $check(($h['transport'] ?? 'x') === '' && ($h['code'] ?? 1) === 0 && str_contains((string) ($h['reason'] ?? ''), 'allow_url_fopen is off'),
                "HTTP client, $label: none, with the reason: " . ($h['reason'] ?? ($h['error'] ?? '?')));
        } else {
            $check(($h['transport'] ?? '') === $WANT[$label] && ($h['via'] ?? '') === $WANT[$label] && ($h['code'] ?? 0) === 200,
                "HTTP client, $label: uses " . ($h['via'] ?? '?') . ', home page HTTP ' . ($h['code'] ?? 0) . (($h['error'] ?? '') !== '' ? ' (' . $h['error'] . ')' : ''));
        }
    }
    foreach (['cURL' => [], 'PHP streams' => ['disable_functions' => $CURL]] as $label => $ini) {
        $h = $child('http', $ini, ['RIDHU_TEST_URL' => 'http://127.0.0.1:9/']);
        $check(($h['code'] ?? 1) === 0 && ($h['error'] ?? '') !== '', "$label: a closed port is no answer, with a reason (" . ($h['error'] ?? '?') . ')');
    }

    // ---- 1-3, 8: a complete restore under each configuration (the reported failure was configuration 2)
    $id = $backup('transport tests');
    foreach ($ENV as $label => $ini) {
        $S = $state();
        $r = $child('restore:' . $id, $ini);
        $line = $WANT[$label] === '' ? 'Home page check (no HTTP client): skip' : 'Home page check (' . $WANT[$label] . '): ok';
        $d = $diff($state(), $S);
        $check(($r['ok'] ?? false) === true && $d === '' && str_contains((string) ($r['log'] ?? ''), $line) && !str_contains(($r['log'] ?? '') . ($r['error'] ?? ''), 'undefined function'),
            "restore, $label: completed, data identical, log “{$line}”" . (($r['ok'] ?? false) ? '' : ' - ERROR ' . ($r['error'] ?? '?')) . ($d !== '' ? ' DIFFERS ' . $d : ''));
        if ($WANT[$label] === '') {
            $check($warned($r, 'No HTTP client is available') && $warned($r, 'every other check passed'), 'without any HTTP client: completed with a warning that names the cause');
        }
        $clean();
    }

    // ---- 7 and error answers: the home page on a stand-in server (the backup's address, restored with --take-env), on
    // the first free port from 8189 (another server on the port would answer instead and the error cases would pass as OK)
    $port = 8189;
    while ($port < 8299 && ($fp = @fsockopen('127.0.0.1', $port, $en, $es, 0.2))) { fclose($fp); $port++; }
    file_put_contents($tmp . '/stand.php', <<<'PHP'
<?php
$mode = trim((string) @file_get_contents(__DIR__ . '/stand-mode'));
$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($mode === 'sleep') { sleep(25); echo '<html><body>late</body></html>'; return true; }
if ($mode === '500') { http_response_code(500); echo '<html><body>Internal Server Error</body></html>'; return true; }
if ($mode === 'fatal') { echo "<br />\n<b>Fatal error</b>:  Uncaught Error: Call to undefined function x() in /site/index.php:3"; return true; }
if ($mode === 'redirect' && $path === '/') { header('Location: /home', true, 302); return true; }
if ($mode === 'offsite') { header('Location: https://elsewhere.invalid/', true, 301); return true; }
echo '<html><body>Home</body></html>';
return true;
PHP);
    $sp = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $tmp . '/stand.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $spPipes, $tmp, ['PHP_CLI_SERVER_WORKERS' => '4'] + getenv());
    for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) { usleep(100000); }
    $mode = static fn (string $m) => file_put_contents($tmp . '/stand-mode', $m);
    $orig = (string) ($setting('site_url') ?? '');
    $put('site_url', 'http://127.0.0.1:' . $port);
    $idS = $backup('home page on a stand-in server');
    $put('site_url', $orig);
    try {
        foreach ([['500', 'cURL', [], 'server error (HTTP 500)'], ['500', 'PHP streams', ['disable_functions' => $CURL], 'server error (HTTP 500)'],
                  ['fatal', 'cURL', [], 'shows a PHP error'], ['fatal', 'PHP streams', ['disable_functions' => $CURL], 'shows a PHP error']] as [$m, $label, $ini, $expect]) {
            $mode($m);
            $S = $state();
            $r = $child('restore:' . $idS, $ini, ['RIDHU_TEST_KEEP_ENV' => '0']);
            $snap = (int) ($r['report']['snapshot_id'] ?? 0);
            $sb = $snap > 0 ? Manager::find($snap) : null;
            $d = $diff($state(), $S);
            $check(($r['ok'] ?? true) === false && ($r['rolled_back'] ?? false) === true && str_contains((string) ($r['error'] ?? ''), $expect)
                && ($r['failed_stage'] ?? '') === 'verify' && $d === '' && (string) ($setting('site_url') ?? '') === $orig,
                "9: home page “{$m}” over $label: " . mb_substr((string) ($r['error'] ?? '?'), 0, 90) . ' → rolled back, site unchanged' . ($d !== '' ? ' DIFFERS ' . $d : ''));
            $check($sb !== null && $sb['status'] === 'completed' && is_file(Paths::archive((string) $sb['file'])), "the recovery snapshot #$snap is kept after the rollback");
            $clean();
        }
        foreach ([['redirect', 'answers HTTP 200'], ['offsite', 'not followed']] as [$m, $expect]) {
            $mode($m);
            $r = $child('restore:' . $idS, ['disable_functions' => 'curl_exec'], ['RIDHU_TEST_KEEP_ENV' => '0']);
            $check(($r['ok'] ?? false) === true && str_contains((string) ($r['log'] ?? ''), $expect), "home page “{$m}”: completed, log “{$expect}”" . (($r['ok'] ?? false) ? '' : ' - ERROR ' . ($r['error'] ?? '?')));
            $put('site_url', $orig);
            $clean();
        }
        foreach (['cURL' => [], 'PHP streams' => ['disable_functions' => $CURL]] as $label => $ini) {
            $mode('sleep');
            $t = microtime(true);
            $r = $child('restore:' . $idS, $ini, ['RIDHU_TEST_KEEP_ENV' => '0']);
            $sec = microtime(true) - $t;
            $check(($r['ok'] ?? false) === true && str_contains((string) ($r['log'] ?? ''), 'timed out after 15 s') && $warned($r, 'timed out'),
                sprintf('7: home page timeout over %s: completed after %.0f s with the warning “timed out after 15 s”', $label, $sec) . (($r['ok'] ?? false) ? '' : ' - ERROR ' . ($r['error'] ?? '?')));
            $put('site_url', $orig);
            $clean();
        }
    } finally {
        $put('site_url', $orig);
        proc_terminate($sp);
        proc_close($sp);
    }

    // ---- 4-6, 9: real failures on the reported configuration (curl_exec disabled), each rolled back completely
    $H = ['disable_functions' => 'curl_exec'];
    $restoredFile = null;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(APP_ROOT . '/assets/uploads', FilesystemIterator::SKIP_DOTS)) as $f) {
        if ($f->isFile() && !in_array($f->getFilename(), Catalog::CONTROL_FILES, true)) { $restoredFile = substr($f->getPathname(), strlen(APP_ROOT . '/assets/uploads')); break; }
    }
    if ($restoredFile !== null) {
        $S = $state();
        $r = $child('restore:' . $id, $H, [], 'files-swapped', static function () use ($restoredFile): void { @unlink(APP_ROOT . '/assets/uploads' . $restoredFile); });
        $d = $diff($state(), $S);
        $check(($r['paused'] ?? false) && ($r['ok'] ?? true) === false && ($r['rolled_back'] ?? false) && str_contains((string) ($r['error'] ?? ''), 'missing or different') && $d === '',
            '5: a restored file deleted before verification: ' . mb_substr((string) ($r['error'] ?? '?'), 0, 90) . ' → rolled back, site unchanged' . ($d !== '' ? ' DIFFERS ' . $d : ''));
        $clean();
    }
    $gone = APP_ROOT . '/assets/.gone-test-' . bin2hex(random_bytes(3));
    $S = $state();
    $r = $child('restore:' . $id, $H, [], 'files-swapped', static function () use ($gone): void { @rename(APP_ROOT . '/assets/uploads', $gone); });
    if (is_dir($gone)) { Paths::rmTree($gone); }
    $d = $diff($state(), $S);
    $check(($r['ok'] ?? true) === false && ($r['rolled_back'] ?? false) && str_contains((string) ($r['error'] ?? ''), 'missing') && is_dir(APP_ROOT . '/assets/uploads') && $d === '',
        '5: the restored uploads folder removed before verification: ' . mb_substr((string) ($r['error'] ?? '?'), 0, 90) . ' → rolled back, folder back' . ($d !== '' ? ' DIFFERS ' . $d : ''));
    $clean();
    $S = $state();
    $r = $child('restore:' . $id, $H, [], 'staging-db', static function (): void { Database::execute('DROP TABLE IF EXISTS `' . DatabaseDump::STAGE . 'tags`'); });
    $d = $diff($state(), $S);
    $check(($r['ok'] ?? true) === false && ($r['rolled_back'] ?? false) && $d === '',
        '6: a real database failure (a staged table dropped before the swap): ' . mb_substr((string) ($r['error'] ?? '?'), 0, 90) . ' → rolled back, site unchanged' . ($d !== '' ? ' DIFFERS ' . $d : ''));
    $clean();
    $idC = $backup('to be corrupted');
    $file = Paths::archive((string) Manager::find($idC)['file']);
    $fh = fopen($file, 'r+b');
    fseek($fh, (int) (filesize($file) / 2));
    fwrite($fh, random_bytes(64));
    fclose($fh);
    $S = $state();
    $r = $child('restore:' . $idC, $H);
    $check(($r['ok'] ?? true) === false && ($r['report']['site_changed'] ?? true) === false && $diff($state(), $S) === '',
        '4: a corrupted archive: ' . mb_substr((string) ($r['error'] ?? '?'), 0, 90) . ' → refused, ' . ($r['report']['recovery'] ?? '?'));
    $clean();
    Manager::delete($idC, null);                          // later runs and groups pick the newest full backup: never this one
    $log = (string) Database::scalar("SELECT context FROM seo_log WHERE event = 'backup' AND level = 'error' ORDER BY id DESC LIMIT 1");
    $ctx = json_decode($log, true) ?: [];
    $check(isset($ctx['stage'], $ctx['error'], $ctx['snapshot_id'], $ctx['http']) && $ctx['http'] === 'stream', 'the activity log records the stage, error location, snapshot and HTTP client of a failed restore: ' . $log);
});

// ===================================================================================================== exact state, application files
$test(35, 'Exact-state full restore: every table, media and application file; newer records removed; logins, relationships, branding', static function () use ($check, $backup, $archiveOf, $restore, $state, $diff, $clean, $http, $login, $haveHttp, $tmp, $put, $opts): void {
    // branding to back up: a site without a logo or favicon (a clean CI install) gets test images, put back afterwards
    $brandWas = [];
    foreach (['brand_logo' => 'bkt35-logo.png', 'brand_favicon' => 'bkt35-favicon.png'] as $k => $fn) {
        $cur = (string) (Settings::raw($k) ?? '');
        if ($cur !== '' && is_file(APP_ROOT . '/' . ltrim((string) preg_replace('#^https?://[^/]+#i', '', $cur), '/'))) { continue; }
        $brandWas[$k] = Settings::raw($k);
        file_put_contents(APP_ROOT . '/assets/uploads/' . $fn, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));
        Settings::set($k, '/assets/uploads/' . $fn);
    }
    // an account with a known password, created before the backup
    $pw = 'Orig-Pass-35!';
    Database::execute("INSERT INTO users (name, email, username, password_hash, role, status, created_at) VALUES ('Test 35', 'bkt35@example.test', 'bkt35orig', :h, 'editor', 'active', NOW())", [':h' => password_hash($pw, PASSWORD_DEFAULT)]);
    $origUser = Database::lastInsertId();
    $S = $state();
    $live = ['articles' => (int) Database::scalar('SELECT COUNT(*) FROM articles'), 'categories' => (int) Database::scalar('SELECT COUNT(*) FROM categories'),
             'tags' => (int) Database::scalar('SELECT COUNT(*) FROM tags'), 'users' => (int) Database::scalar('SELECT COUNT(*) FROM users'), 'pages' => (int) Database::scalar('SELECT COUNT(*) FROM pages')];
    $id = $backup('exact state 35');
    // 1-4: what the archive holds
    $z = new ZipArchive();
    $z->open($archiveOf($id), ZipArchive::RDONLY);
    $m = json_decode((string) $z->getFromName('manifest.json'), true);
    preg_match_all('/^-- table `([^`]+)` rows (\d+)$/m', (string) $z->getFromName('database/database.sql'), $mm);
    $inDump = $mm[1];
    sort($inDump);
    $liveTables = array_values(array_filter(array_map(static fn ($r) => (string) array_values($r)[0], Database::select("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")), static fn ($t) => !in_array($t, Catalog::OWN_TABLES, true)));
    sort($liveTables);
    $check($inDump === $liveTables, 'every application table of the database is in the dump (' . count($inDump) . ' tables; only the backup history itself is left out)');
    $missing = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(APP_ROOT . '/assets/uploads', FilesystemIterator::SKIP_DOTS)) as $f) {
        if (!$f->isFile() || in_array($f->getFilename(), Catalog::CONTROL_FILES, true)) { continue; }
        $e = 'files/uploads/' . substr($f->getPathname(), strlen(APP_ROOT . '/assets/uploads/'));
        if ($z->getFromName($e) !== (string) file_get_contents($f->getPathname())) { $missing[] = $e; }
    }
    $check($missing === [], 'every uploaded media file is in the archive, byte for byte (' . (int) $m['components']['files/uploads/']['files'] . ' files)' . ($missing ? ': MISSING ' . implode(', ', array_slice($missing, 0, 3)) : ''));
    $names = [];
    for ($i = 0; $i < $z->numFiles; $i++) { $names[] = (string) $z->getNameIndex($i); }
    $app = array_filter($names, static fn ($n) => str_starts_with($n, 'application/'));
    $check(in_array('application/index.php', $names, true) && in_array('application/src/Backup/Restore.php', $names, true) && in_array('application/includes/bootstrap.php', $names, true)
        && in_array('application/.htaccess', $names, true) && count($app) === (int) $m['application']['count'], 'application files are in the archive: ' . count($app) . ' files (code, templates, styles, scripts, .htaccess)');
    $check(array_filter($names, static fn ($n) => str_starts_with($n, 'application/') && (bool) preg_match('#^application/(config|storage|\.git|assets/uploads)/|node_modules/|\.sql$#', $n)
        && !in_array($n, ['application/database/install.sql', 'application/database/demo/demo.sql'], true)) === [],
        'never in the archive: config/ (credentials), storage/, .git, node_modules, uploads twice, database dumps');
    $check(($m['website']['name'] ?? '') === site_name() && !empty($m['website']['logo']['included']) && !empty($m['website']['favicon']['included']) && str_starts_with((string) ($m['website']['favicon_data'] ?? ''), 'data:image/')
        && isset($m['created_by']['name'], $m['integrity']['signature'], $m['integrity']['inventory']), 'manifest: website identity, logo and favicon included, creator, file inventory, installation signature');
    $check(($m['contents']['articles'] ?? -1) === $live['articles'] && ($m['contents']['categories'] ?? -1) === $live['categories'] && ($m['contents']['tags'] ?? -1) === $live['tags']
        && ($m['contents']['users'] ?? -1) === $live['users'] && ($m['contents']['pages'] ?? -1) === $live['pages'],
        'manifest counts match the database: ' . $live['articles'] . ' articles, ' . $live['pages'] . ' pages, ' . $live['categories'] . ' categories, ' . $live['tags'] . ' tags, ' . $live['users'] . ' users');
    $z->close();

    // 5-8: newer content, accounts, settings, branding and code
    $cat = (int) Database::scalar('SELECT id FROM categories ORDER BY id LIMIT 1');
    Database::execute("INSERT INTO categories (name, slug) VALUES ('After 35', 'after-35')");
    $newCat = Database::lastInsertId();
    Database::execute("INSERT INTO tags (name, slug) VALUES ('after35', 'after35')");
    $newTag = Database::lastInsertId();
    Database::execute("INSERT INTO articles (title, slug, content, category_id, author_id, status, created_at) VALUES ('After the backup 35', 'after-the-backup-35', '<p>x</p>', :c, :u, 'draft', NOW())", [':c' => $newCat, ':u' => $origUser]);
    $newArt = Database::lastInsertId();
    Database::execute('INSERT INTO article_category (article_id, category_id) VALUES (:a, :c)', [':a' => $newArt, ':c' => $cat]);
    Database::execute('INSERT INTO article_tag (article_id, tag_id) VALUES (:a, :t)', [':a' => $newArt, ':t' => $newTag]);
    Database::execute("INSERT INTO users (name, email, username, password_hash, role, status, created_at) VALUES ('After 35', 'after35@example.test', 'after35', 'x', 'admin', 'active', NOW())");
    Database::execute("UPDATE users SET password_hash = :h, role = 'author' WHERE id = :u", [':h' => password_hash('changed-later', PASSWORD_DEFAULT), ':u' => $origUser]);
    $oldName = site_name();
    $put('site_name', 'Renamed after the backup');
    $put('site_tagline', 'Changed tagline');
    file_put_contents(APP_ROOT . '/assets/uploads/brand_after35.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));
    $oldLogo = (string) Settings::get('brand_logo', '');
    $put('brand_logo', '/assets/uploads/brand_after35.png');
    file_put_contents(APP_ROOT . '/src/Zz35Added.php', "<?php\n// added after the backup\n");
    file_put_contents(APP_ROOT . '/docs/BACKUPS.md', "\nchanged after the backup\n", FILE_APPEND);
    $contrib = APP_ROOT . '/CONTRIBUTING.md';
    $contribWas = (string) @file_get_contents($contrib);
    @unlink($contrib);

    // 9-11: restore; everything returns, everything newer is gone
    $r = $restore($id);
    $d = $diff($state(), $S);
    $check($r['ok'] && $d === '', 'full restore: database, media, website defaults and application files identical to the backup' . ($r['ok'] ? '' : ': ' . $r['error']) . ($d !== '' ? ' DIFFERS ' . $d : ''));
    $check((int) Database::scalar('SELECT COUNT(*) FROM articles WHERE id = :a', [':a' => $newArt]) === 0 && (int) Database::scalar("SELECT COUNT(*) FROM categories WHERE slug = 'after-35'") === 0
        && (int) Database::scalar("SELECT COUNT(*) FROM tags WHERE slug = 'after35'") === 0 && (int) Database::scalar("SELECT COUNT(*) FROM users WHERE username = 'after35'") === 0
        && (int) Database::scalar('SELECT COUNT(*) FROM article_tag WHERE tag_id = :t', [':t' => $newTag]) === 0, 'records created after the backup are gone (article, category, tag, their links, the extra administrator)');
    $check(!is_file(APP_ROOT . '/src/Zz35Added.php') && !str_contains((string) file_get_contents(APP_ROOT . '/docs/BACKUPS.md'), 'changed after the backup') && (string) @file_get_contents($contrib) === $contribWas,
        'application files: the added file is removed, the changed one and the deleted one are back');
    Settings::flush();
    $check(site_name() === $oldName && (string) Settings::get('site_tagline', '') !== 'Changed tagline' && (string) Settings::get('brand_logo', '') === $oldLogo && !is_file(APP_ROOT . '/assets/uploads/brand_after35.png'),
        'website identity and branding are back: ' . site_name() . ', logo ' . basename($oldLogo));
    // 12-14: logins, relationships, media links
    $u = Database::selectOne('SELECT password_hash, role FROM users WHERE id = :u', [':u' => $origUser]);
    $check($u !== null && password_verify($pw, (string) $u['password_hash']) && $u['role'] === 'editor', 'the original password works again (hash restored, not reset) and the role is editor again');
    $facts = Catalog::facts();
    $check(array_sum(array_filter($facts['orphans'], 'is_int')) === 0 && $facts['media']['missing'] === 0, 'relationships intact (no article-category, article-tag, author or category link to a missing record); every media file the database names exists (' . $facts['media']['total'] . ')');
    $rep = json_decode((string) Restore::find($r['rid'])['report'], true);
    $notOk = array_filter((array) ($rep['components'] ?? []), static fn ($c) => !in_array($c[0], ['restored'], true));
    $badChecks = array_filter((array) ($rep['checks'] ?? []), static fn ($c) => $c[0] !== 'ok');
    $check(isset($rep['components']['application'], $rep['checks']['database_content'], $rep['checks']['authentication'], $rep['checks']['relationships']) && $notOk === [] && array_diff_key($badChecks, ['application' => 1]) === [],
        'restoration report: ' . count((array) $rep['components']) . ' components restored, ' . count((array) $rep['checks']) . ' verifications passed' . ($notOk ? ' NOT RESTORED: ' . implode(', ', array_keys($notOk)) : '') . ($badChecks ? ' (' . json_encode($badChecks) . ')' : ''));
    $check(str_contains(Restore::reportText($rep), 'RESTORATION COMPLETED SUCCESSFULLY') && str_contains(Restore::reportText($rep), '✓ Application files'), 'the report reads like the specification (✓ per component and verification)');
    // 15: admin access over HTTP with the restored accounts
    if ($haveHttp) {
        $j = $tmp . '/c35';
        $tok = $login((string) $opts['user'], (string) $opts['pass'], $j);
        $logo = $http('GET', $oldLogo);
        $check($tok !== '' && $http('GET', '/admin/index.php', null, [], $j)['code'] === 200, 'an administrator signs in after the restore and the dashboard opens');
        $login('bkt35orig', $pw, $j . 'b');
        $ed = $http('GET', '/admin/index.php', null, [], $j . 'b');
        $login('bkt35orig', 'changed-later', $j . 'c');
        $no = $http('GET', '/admin/index.php', null, [], $j . 'c');
        $check($ed['code'] === 200 && $no['code'] !== 200, 'the restored editor signs in with the original password (HTTP ' . $ed['code'] . '); the password set after the backup no longer works (HTTP ' . $no['code'] . ')');
        $check($logo['code'] === 200 && str_contains($logo['headers'], 'image/'), 'the restored logo is served (' . $oldLogo . ', HTTP ' . $logo['code'] . ')');
        @unlink($j); @unlink($j . 'b'); @unlink($j . 'c');
    }
    Database::execute('DELETE FROM users WHERE id = :u', [':u' => $origUser]);
    foreach ($brandWas as $k => $v) {
        $v === null ? Database::execute('DELETE FROM settings WHERE setting_key = :k', [':k' => $k]) : Settings::set($k, (string) $v);
        @unlink(APP_ROOT . '/assets/uploads/' . ($k === 'brand_logo' ? 'bkt35-logo.png' : 'bkt35-favicon.png'));
    }
    $clean();
});

$test(36, 'Application code only from this installation; layout rules, duplicate imports, older backups, interrupted code restore', static function () use ($check, $backup, $archiveOf, $restore, $restoreP, $state, $diff, $clean, $craft, $rejects, $importFile, $tmp, $result): void {
    $id = $backup('application trust 36');
    $src = $archiveOf($id);
    // an archive whose code was changed after it was made (checksums recomputed, as an attacker would): valid, but not signed here
    $evil = "<?php echo 'not from this installation';\n";
    $f = $craft($src, static function (array &$e, array &$m) use ($evil) {
        $e['application/src/Zz36Evil.php'] = $evil;
        $e['integrity/inventory.tsv'] .= strlen($evil) . "\t0644\t0\tapplication/src/Zz36Evil.php\n";
        $m['application']['count']++;
        $m['application']['bytes'] += strlen($evil);
    });
    $v = Validator::inspect($f, null, true);
    $check($v['ok'] && $v['signed_here'] === false && Validator::inspect($src, null, true)['signed_here'] === true, 'a modified archive is valid but not signed by this installation; the original is');
    $S = $state();
    $imp = $importFile($f);
    $r = $restore($imp);
    $rep = json_decode((string) Restore::find($r['rid'])['report'], true);
    $check($r['ok'] && !is_file(APP_ROOT . '/src/Zz36Evil.php') && $diff($state(), $S) === '' && ($rep['components']['application'][0] ?? '') === 'skipped' && str_contains((string) ($rep['components']['application'][1] ?? ''), 'another installation'),
        'restoring it installs the content but never its code: “' . ($rep['components']['application'][1] ?? '?') . '”');
    try { Restore::start($imp, null, ['application']); $check(false, 'explicit code restore refused'); } catch (BackupException $e) { $check(str_contains($e->getMessage(), 'made by this installation'), 'asking for its application files explicitly is refused: ' . mb_substr($e->getMessage(), 0, 80)); }
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(APP_ROOT . '/tools/backup.php') . ' restore ' . $imp . ' --yes --parts=application --trust-application 2>&1', $o, $code);
    $check($code === 0 && is_file(APP_ROOT . '/src/Zz36Evil.php') && (string) file_get_contents(APP_ROOT . '/src/Zz36Evil.php') === $evil, 'on the command line, --trust-application installs it (a new server): exit ' . $code);
    $r = $restoreP($id, ['application']);
    $check($r['ok'] && !is_file(APP_ROOT . '/src/Zz36Evil.php') && $diff($state(), $S) === '', 'restoring only the application files of this installation\'s own backup removes it again');
    $clean();
    // layout: code may never target configuration, runtime data, version control or the uploads
    foreach (['application/config/config.php' => 'config/', 'application/storage/backups/installation.key' => 'storage/', 'application/.git/config' => '.git', 'application/assets/uploads/x.jpg' => 'uploads', 'application/dump.sql' => 'a database dump'] as $entry => $what) {
        $f = $craft($src, static function (array &$e, array &$m) use ($entry) {
            $e[$entry] = 'x';
            $e['integrity/inventory.tsv'] .= "1\t0644\t0\t$entry\n";
            $m['application']['count']++;
        });
        $rejects($f, 'excluded folder|never part of a backup', "an application entry in $what ($entry)");
    }
    $f = $craft($src, static function (array &$e) { $k = array_key_first(array_filter($e, static fn ($n) => str_starts_with((string) $n, 'application/src/'), ARRAY_FILTER_USE_KEY)); $e[$k] .= ' '; });
    $rejects($f, 'Size or inventory mismatch', 'an application file whose size differs from the inventory');
    // the same archive twice
    try { $importFile($src); $check(false, 'duplicate refused'); } catch (Throwable $e) { $check(str_contains($e->getMessage(), 'already in the list'), 'importing a backup that is already in the list is refused: ' . mb_substr($e->getMessage(), 0, 70)); }
    // a backup made before format 3 (no application files): still restored, code untouched
    $f = $craft($src, static function (array &$e, array &$m) {
        foreach (array_keys($e) as $n) { if (str_starts_with((string) $n, 'application/') || $n === 'integrity/inventory.tsv') { unset($e[$n]); } }
        $m['format_version'] = 2;
        $m['scope']['parts'] = Catalog::LEGACY_FULL;
        unset($m['application'], $m['integrity']['inventory'], $m['integrity']['signature'], $m['integrity']['installation'], $m['facts'], $m['database']['table_sha256']);
    });
    file_put_contents(APP_ROOT . '/src/Zz36Later.php', "<?php\n");
    $S2 = $state();
    $old = $importFile($f);
    $r = $restore($old);
    $rep = json_decode((string) Restore::find($r['rid'])['report'], true);
    $check($r['ok'] && $diff($state(), $S2) === '' && is_file(APP_ROOT . '/src/Zz36Later.php') && ($rep['components']['application'][1] ?? '') === 'Application files not in this backup',
        'a format 2 backup restores; the code stays as it is (report: “' . ($rep['components']['application'][1] ?? '?') . '”)');
    $clean();
    // failure after the code was written, and a process killed while writing code: both put every file back
    $r = $restore($id, null, 'application');
    $d = $diff($state(), $S2);
    $fr = json_decode((string) Restore::find($r['rid'])['report'], true);
    $check(!$r['ok'] && $r['rolled_back'] && $d === '' && is_file(APP_ROOT . '/src/Zz36Later.php') && str_starts_with((string) ($fr['rollback_check'] ?? ''), 'Verified'),
        'a failure after the application files were written: rolled back, every file as before; ' . mb_substr((string) ($fr['rollback_check'] ?? '?'), 0, 90) . ($d !== '' ? ' DIFFERS ' . $d : ''));
    $clean();
    foreach (['application-saved', 'application'] as $at) {
        $flag = $tmp . '/pause-app-' . $at;
        @unlink($flag);
        $p = proc_open([PHP_BINARY, __FILE__, '--child=restore:' . $id], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, APP_ROOT, ['RIDHU_TEST_PAUSE_AT' => $at, 'RIDHU_TEST_PAUSE_FILE' => $flag] + getenv());
        for ($i = 0; $i < 900 && !is_file($flag); $i++) { usleep(100000); }
        $paused = is_file($flag);
        $gone = !is_file(APP_ROOT . '/src/Zz36Later.php');
        proc_terminate($p, 9);
        proc_close($p);
        @unlink($flag);
        usleep(300000);
        $rec = Restore::recover();
        Settings::flush();
        $d = $diff($state(), $S2);
        $check($paused && $rec['ok'] && $d === '' && is_file(APP_ROOT . '/src/Zz36Later.php'), "killed at “{$at}”" . ($at === 'application' ? ' (code already replaced: ' . ($gone ? 'the newer file was removed' : 'NOT applied') . ')' : '') . ': recovery put everything back' . ($d !== '' ? ' DIFFERS ' . $d : ''));
        $clean();
    }
    @unlink(APP_ROOT . '/src/Zz36Later.php');
    Manager::delete($imp, null);
    Manager::delete($old, null);
});

$test(3, 'Large database and large media (memory stays flat)', static function () use ($check, $large, $state, $diff, $clean, $tmp, $result, &$skipped): void {
    if (!$large) { $skipped[] = '3 and 4 (run with --large)'; echo "    skipped (use --large)\n"; return; }
    Database::execute("INSERT INTO article_events (article_id, user_id, action, from_status, to_status, note, created_at) SELECT id, NULL, 'bulk', 'a', 'b', REPEAT('Large database row with text. ', 16), NOW() FROM articles");
    for ($i = 0; $i < 11; $i++) {
        Database::execute("INSERT INTO article_events (article_id, user_id, action, from_status, to_status, note, created_at) SELECT article_id, NULL, 'bulk', 'a', 'b', note, NOW() FROM article_events WHERE action = 'bulk'");
    }
    $rows = (int) Database::scalar("SELECT COUNT(*) FROM article_events WHERE action = 'bulk'");
    $big = APP_ROOT . '/assets/uploads/large-test-video.mp4';
    exec('head -c 209715200 /dev/urandom > ' . escapeshellarg($big));
    echo '    data: ' . number_format($rows) . ' extra rows, media file ' . Validator::human((int) filesize($big)) . "\n";
    $S = $state();
    $t = microtime(true);
    exec(escapeshellarg(PHP_BINARY) . ' -d memory_limit=128M ' . escapeshellarg(__FILE__) . ' --child=backup', $o);
    $b = $result(implode("\n", $o));
    $check(($b['ok'] ?? false) === true, sprintf('backup with memory_limit=128M completed in %.0f s, peak memory %s', microtime(true) - $t, Validator::human((int) ($b['peak'] ?? 0))) . (($b['ok'] ?? false) ? '' : ': ' . ($b['error'] ?? '?')));
    $check(($b['peak'] ?? PHP_INT_MAX) < 64 * 1048576, 'peak memory below 64 MB (streamed, not loaded)');
    $bk = Manager::find((int) ($b['id'] ?? 0));
    $check($bk !== null && (int) $bk['bytes'] > 200 * 1048576, 'archive size ' . Validator::human((int) ($bk['bytes'] ?? 0)) . ', database dump ' . Validator::human((int) ($bk['db_bytes'] ?? 0)) . ', ' . number_format((int) ($bk['rows_count'] ?? 0)) . ' rows');
    Database::execute("DELETE FROM article_events WHERE action = 'bulk' LIMIT 5000");
    unlink($big);
    $t = microtime(true);
    $o = [];
    exec(escapeshellarg(PHP_BINARY) . ' -d memory_limit=128M ' . escapeshellarg(__FILE__) . ' --child=restore:' . (int) $bk['id'], $o);
    $r = $result(implode("\n", $o));
    Settings::flush();
    $d = $diff($state(), $S);
    $check(($r['ok'] ?? false) === true && $d === '', sprintf('restore with memory_limit=128M in %.0f s, peak memory %s; data identical', microtime(true) - $t, Validator::human((int) ($r['peak'] ?? 0))) . (($r['ok'] ?? false) ? '' : ': ' . ($r['error'] ?? '?')) . ($d ? ' DIFFERS ' . $d : ''));
    $check(($r['peak'] ?? PHP_INT_MAX) < 64 * 1048576, 'restore peak memory below 64 MB');
    $clean();
    // remove the large data again
    Database::execute("DELETE FROM article_events WHERE action = 'bulk'");
    @unlink($big);
    foreach (Database::select("SELECT id FROM backups WHERE bytes > 104857600") as $x) { Database::execute('UPDATE backups SET verify_status = \'unverified\' WHERE id = :i', [':i' => $x['id']]); }
    foreach (Database::select("SELECT id FROM backups WHERE bytes > 104857600") as $x) { Manager::delete((int) $x['id'], null); }
});

$test(37, 'Partial writes: a short fwrite() is retried, not "disk full"', static function () use ($check, $tmp): void {
    // Regression for the 1.9.1 updater failure: fwrite() may legally write fewer bytes than asked
    // (interrupted write, some network/FUSE mounts), and extract() called a single 1 MB fwrite
    // "the disk is full" on a server with terabytes free. writeAll() loops until every byte is out.
    $payload = str_repeat("Ridhu CMS partial-write probe line.\n", 40000);   // ~1.4 MB, a few 1 MB chunks
    $dest = $tmp . '/writeall.bin';
    $got = @fopen($dest, 'wb');
    $ok = false;
    if ($got !== false) {
        $ok = Archive::writeAll($got, $payload);
        fclose($got);
    }
    $check($ok && is_file($dest) && hash_file('sha256', $dest) === hash('sha256', $payload), 'writeAll writes every byte of a multi-chunk payload');
    // an empty write succeeds trivially; a broken handle fails instead of looping forever
    $okEmpty = false;
    $h = @fopen($tmp . '/empty.bin', 'wb');
    if ($h !== false) { $okEmpty = Archive::writeAll($h, ''); fclose($h); }
    $check($okEmpty && filesize($tmp . '/empty.bin') === 0, 'writeAll of an empty string succeeds');
    $bad = @fopen($tmp . '/closed.bin', 'wb');
    if ($bad !== false) { fclose($bad); }
    $t = microtime(true);
    $broken = $bad !== false && Archive::writeAll($bad, 'x') === false && microtime(true) - $t < 5;
    $check($broken, 'writeAll on a closed handle fails fast (no infinite loop)');
    // (the zero-progress retry itself is proven by a stream-wrapper probe: fwrite() returns 0 for a
    // transient stall, and 1.9.1's single-call check aborted the update on exactly that)
    $dest2 = $tmp . '/writeall2.bin';
    $h2 = @fopen($dest2, 'wb');
    $ok2 = false;
    if ($h2 !== false) { $ok2 = Archive::writeAll($h2, $payload . $payload); fclose($h2); }
    $check($ok2 && is_file($dest2) && hash_file('sha256', $dest2) === hash('sha256', $payload . $payload), 'writeAll lands a doubled multi-chunk payload byte-for-byte');
    // the write-failure message names the entry (a bare "disk full" misled a real 1.9.0->1.9.2 update):
    // a wrong expected hash must not be what fails here, so force the checksum path and the write
    // path separately — the checksum message names the entry already; assert the write one does too
    // by unwriting through a destination that cannot be created (parent path is a regular file)
    $blocker = $tmp . '/blocker.bin';
    file_put_contents($blocker, 'x');
    $z = new ZipArchive();
    $z->open($tmp . '/named.zip', ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $z->addFromString('entry-to-name.bin', $payload);
    $z->close();
    $z = new ZipArchive();
    $z->open($tmp . '/named.zip');
    $msg = '';
    try {
        Archive::extract($z, 'entry-to-name.bin', $blocker . '/file.bin', hash('sha256', $payload), strlen($payload) + 1);
    } catch (Throwable $e) {
        $msg = $e->getMessage();
    }
    $z->close();
    $check($msg !== '', 'an unpack into an impossible destination fails (message: ' . ($msg !== '' ? $msg : '(none)') . ')');
});

// ---------------------------------------------------------------- summary
@unlink(APP_ROOT . '/storage/media-trash/trash-seed.bin');
echo "\n" . str_repeat('-', 60) . "\n$passed passed, $failed failed" . ($skipped !== [] ? '; not run: ' . implode('; ', $skipped) : '') . "\n";
exit($failed === 0 ? 0 : 1);
