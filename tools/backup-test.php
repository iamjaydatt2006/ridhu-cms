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
use App\Backup\Catalog;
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
        $rid = Restore::start((int) $arg, null);
        $r = Restore::run($rid, $pw);
        echo "\nRESULT:" . json_encode(['rid' => $rid, 'ok' => $r['ok'], 'error' => $r['error'], 'peak' => memory_get_peak_usage(true)]);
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
    if ($body !== null) { $opt[CURLOPT_POSTFIELDS] = $body; }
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
    $check(!preg_grep('#(^|/)config\.php$|\.htaccess$#', $names), 'no config.php (credentials) and no server control files in the archive');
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
    $check((bool) preg_match('/content-disposition: attachment; filename="backup-[a-z0-9-]+-\d{4}-\d{2}-\d{2}-\d{6}-' . $B1 . '\.zip"/i', $h['headers']), 'readable file name in Content-Disposition; no server path in the URL');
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

$test(8, 'Corrupted database backup', static function () use ($check, $craft, $rejects, $archiveOf, $importFile, $restore, $state, $diff, $clean, &$B1): void {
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
    $f = $craft($src, static function (array &$e, array &$m) { $t = array_key_first($m['database']['tables']); $m['database']['tables'][$t] = (int) $m['database']['tables'][$t] + 5; });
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
    $rejects($f, 'checksum', 'a damaged media file');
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

$test(19, 'Version compatibility', static function () use ($check, $craft, $rejects, $archiveOf, $importFile, $restore, $state, $diff, $clean, &$B1, &$S1): void {
    $src = $archiveOf($B1);
    $f = $craft($src, static function (array &$e, array &$m) { $m['cms']['version'] = '1.9.0'; });
    $rejects($f, 'newer than this installation', 'backup from a newer CMS (1.9.0)');
    $f = $craft($src, static function (array &$e, array &$m) { $m['cms']['version'] = '2.0.0'; });
    $rejects($f, 'newer', 'backup from CMS 2.0.0');
    $f = $craft($src, static function (array &$e, array &$m) { $m['cms']['version'] = '0.9.0'; });
    $rejects($f, 'major versions', 'backup from an older major version (0.9.0)');
    $f = $craft($src, static function (array &$e, array &$m) { $m['format_version'] = Archive::FORMAT_VERSION + 1; });
    $rejects($f, 'format version', 'newer backup format');
    $f = $craft($src, static function (array &$e, array &$m) { unset($m['cms']['version']); });
    $rejects($f, 'which CMS version', 'no CMS version in the manifest');
    $f = $craft($src, static function (array &$e, array &$m) { $m['cms']['version'] = '1.0.0'; });
    $v = Validator::inspect($f, null, true);
    $check($v['ok'] && $v['compat']['migrations'] && str_contains(implode(' ', $v['warnings']), 'upgraded'), 'older backup of the same major version (1.0.0) → accepted with a warning that migrations run');
    $id = $importFile($f);
    $r = $restore($id);
    $d = $diff($state(), $S1);
    $check($r['ok'] && $d === '', 'restoring the 1.0.0 backup succeeds (migrations applied)' . ($r['ok'] ? '' : ': ' . $r['error']) . ($d ? ' DIFFERS ' . $d : ''));
    $clean();
});

$test(5, 'Valid import (chunked upload through the admin API)', static function () use ($check, $haveHttp, $http, $jar, $apiPost, $archiveOf, &$csrf, &$B1, &$skipped, $importFile): void {
    $file = $archiveOf($B1);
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
        $check((glob(Paths::root() . '/incoming/*') ?: []) === [], 'no partial upload left behind');
        $p = $apiPost(['action' => 'preflight', 'id' => (string) $id]);
        $check(($p['json']['ok'] ?? false) === true, 'restore preflight of the imported backup passes (import summary shown before restoring)');
        $r = $apiPost(['action' => 'restore', 'id' => (string) $id, 'confirm' => 'restore please']);
        $check($r['code'] === 422 && Database::scalar("SELECT COUNT(*) FROM backup_restores WHERE backup_id = :i", [':i' => $id]) == 0, 'restore without the typed confirmation is refused');
        // a rejected upload is not kept
        $bad = random_bytes(5000);
        $s = $apiPost(['action' => 'upload-start', 'name' => 'bad.zip', 'size' => (string) strlen($bad)]);
        $http('POST', '/admin/backups-api.php?action=upload-chunk&token=' . $s['json']['token'] . '&offset=0', $bad, ['X-CSRF: ' . $csrf, 'Content-Type: application/octet-stream'], $jar);
        $f = $apiPost(['action' => 'upload-finish', 'token' => (string) $s['json']['token']]);
        $check($f['code'] === 422 && (glob(Paths::root() . '/incoming/*') ?: []) === [], 'an invalid upload is rejected and deleted');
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

// ---------------------------------------------------------------- summary
@unlink(APP_ROOT . '/storage/media-trash/trash-seed.bin');
echo "\n" . str_repeat('-', 60) . "\n$passed passed, $failed failed" . ($skipped !== [] ? '; not run: ' . implode('; ', $skipped) : '') . "\n";
exit($failed === 0 ? 0 : 1);
