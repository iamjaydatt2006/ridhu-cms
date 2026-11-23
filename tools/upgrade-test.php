<?php

declare(strict_types=1);

/**
 * Upgrade of an existing installation by replacing its files with a newer release package (the manual / FTP / cPanel
 * Git path; the one-click path is tools/update-test.php). Run it against a disposable installed copy:
 *
 *   php tools/upgrade-test.php BASE_URL --root=SITE --new=UNZIPPED_PACKAGE --db-host=… --db-port=… --db-user=… --db-pass=…
 *       --db-name=… --user=ADMIN --pass=PASSWORD [--log=PHP_ERROR_LOG] --yes
 *
 * Before: row counts of every table, the settings, a hash of every uploaded file, the published stories and the
 * administrator's sign-in. Then the package's files are copied over the site the way tools/deploy/cpanel-deploy.sh
 * does (config/, storage/ and the uploads are never written; install.php is not put back on an installed site), and
 * the first request runs the new version's upgrade steps and migrations. After: the new version runs and is recorded,
 * no table lost rows, every setting is still there and credentials, API keys and the site identity are unchanged,
 * uploads are byte-identical, stories still open, the administrator still signs in, the migrations are recorded, a
 * second request changes nothing, and the PHP error log shows no new errors.
 */
if (PHP_SAPI !== 'cli') { exit(2); }
$args = [];
foreach (array_slice($argv, 2) as $a) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/s', $a, $m)) { $args[$m[1]] = $m[2] ?? '1'; }
}
$base = rtrim((string) ($argv[1] ?? ''), '/');
$root = rtrim((string) ($args['root'] ?? ''), '/');
$new = rtrim((string) ($args['new'] ?? ''), '/');
if (!isset($args['yes']) || !preg_match('#^https?://#', $base) || !is_file($root . '/config/config.php') || !is_file($new . '/src/Cms.php') || !isset($args['db-name'], $args['user'], $args['pass'])) {
    fwrite(STDERR, "usage: php tools/upgrade-test.php BASE_URL --root=INSTALLED_SITE --new=UNZIPPED_PACKAGE --db-host=… --db-port=… --db-user=… --db-pass=… --db-name=… --user=ADMIN --pass=… --yes\n");
    exit(2);
}
$pdo = new PDO('mysql:host=' . ($args['db-host'] ?? '127.0.0.1') . ';port=' . (int) ($args['db-port'] ?? 3306) . ';dbname=' . $args['db-name'] . ';charset=utf8mb4',
    (string) ($args['db-user'] ?? 'root'), (string) ($args['db-pass'] ?? ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);

$pass = 0;
$fail = 0;
$check = static function (bool $ok, string $what, string $detail = '') use (&$pass, &$fail): void {
    $ok ? $pass++ : $fail++;
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . ($detail !== '' ? ' — ' . $detail : '') . "\n";
};
$version = static fn (string $dir): string => preg_match("/const VERSION = '([^']+)'/", (string) @file_get_contents($dir . '/src/Cms.php'), $m) ? $m[1] : '';
$http = static function (string $method, string $path, ?array $post = null, ?string $jar = null) use ($base): array {
    $c = curl_init($base . $path);
    curl_setopt_array($c, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 600]
        + ($jar !== null ? [CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar] : []) + ($post !== null ? [CURLOPT_POSTFIELDS => http_build_query($post)] : []));
    $b = (string) curl_exec($c);
    $r = ['code' => (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE), 'body' => $b];
    curl_close($c);
    return $r;
};
$signIn = static function () use ($http, $pdo, $args): bool {
    $jar = tempnam(sys_get_temp_dir(), 'upg');
    $p = $http('GET', '/admin/login.php', null, $jar);
    preg_match('/name="_csrf" value="([^"]+)"/', $p['body'], $m);
    try { $pdo->exec('DELETE FROM login_attempts'); } catch (Throwable) {}
    $http('POST', '/admin/login.php', ['_csrf' => $m[1] ?? '', 'identifier' => $args['user'], 'password' => $args['pass']], $jar);
    $d = $http('GET', '/admin/index.php', null, $jar);
    @unlink($jar);
    return $d['code'] === 200 && str_contains($d['body'], 'admin-csrf');
};
$state = static function () use ($pdo, $root): array {
    $tables = [];
    foreach ($pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_NUM) as $r) {
        $tables[$r[0]] = (int) $pdo->query('SELECT COUNT(*) FROM `' . $r[0] . '`')->fetchColumn();
    }
    $settings = $pdo->query('SELECT setting_key, setting_value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
    $uploads = [];
    if (is_dir($root . '/assets/uploads')) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/assets/uploads', FilesystemIterator::SKIP_DOTS)) as $f) {
            // the folder's protection file (.htaccess) is the package's to update; every other file is the site's media
            if ($f->isFile() && $f->getFilename() !== '.htaccess') { $uploads[substr($f->getPathname(), strlen($root) + 1)] = hash_file('sha256', $f->getPathname()); }
        }
    }
    $config = [];
    foreach (glob($root . '/config/*') ?: [] as $f) { if (is_file($f)) { $config[basename($f)] = hash_file('sha256', $f); } }
    $stories = $pdo->query("SELECT slug FROM articles WHERE status = 'published' ORDER BY published_at DESC LIMIT 5")->fetchAll(PDO::FETCH_COLUMN);
    return ['tables' => $tables, 'settings' => $settings, 'uploads' => $uploads, 'config' => $config, 'stories' => $stories];
};

// ---------------------------------------------------------------- before
$from = $version($root);
$to = $version($new);
echo "[before: $from → $to]\n";
$check($from !== '' && $to !== '' && version_compare($to, $from, '>'), 'the package is newer than the installed site', "$from → $to");
$check($signIn(), 'the administrator signs in on ' . $from);
$before = $state();
// a media file uploaded by the site (not part of any package) must survive the upgrade
@mkdir($root . '/assets/uploads/upgrade-test', 0755, true);
file_put_contents($root . '/assets/uploads/upgrade-test/site-photo.jpg', random_bytes(4096));
$before = $state();
foreach ($before['stories'] as $slug) {
    $check($http('GET', '/article/' . rawurlencode($slug))['code'] === 200, 'story opens: ' . $slug);
}
$logFile = (string) ($args['log'] ?? '');                     // the web server's PHP error log (optional)
$logBefore = $logFile !== '' && is_file($logFile) ? (int) filesize($logFile) : 0;

// ---------------------------------------------------------------- replace the files (as tools/deploy/cpanel-deploy.sh)
echo "[replace files]\n";
$written = 0;
$kept = 0;
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($new, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if (!$f->isFile()) { continue; }
    $rel = substr($f->getPathname(), strlen($new) + 1);
    $dst = $root . '/' . $rel;
    $siteOwned = preg_match('#^(config/(config|config\.local)\.php|config/install\.lock)$#', $rel)
        || (preg_match('#^(assets/uploads|storage)/#', $rel) && !preg_match('#/\.htaccess$#', $rel))
        || ($rel === 'config/brand.php' && is_file($dst))
        || $rel === 'install.php';
    if ($siteOwned) { $kept++; continue; }
    @mkdir(dirname($dst), 0755, true);
    if (!copy($f->getPathname(), $dst . '.upg-tmp') || !rename($dst . '.upg-tmp', $dst)) {
        $check(false, 'write ' . $rel);
        continue;
    }
    $written++;
}
// the web server's OPcache re-reads changed files after opcache.revalidate_freq (2 s by default): an upload by FTP or
// Git behaves the same, so the first request comes after that
sleep(max(3, (int) ini_get('opcache.revalidate_freq') + 1));
$check($written > 0, 'package files copied', $written . ' written, ' . $kept . ' site files kept');

// ---------------------------------------------------------------- first request: upgrade steps and migrations
echo "[after]\n";
$t = microtime(true);
$h = $http('GET', '/');
$check($h['code'] === 200 && !preg_match('#(Fatal|Parse) error#', $h['body']), 'the first request (runs the upgrade) answers the home page', 'HTTP ' . $h['code'] . sprintf(', %.1f s', microtime(true) - $t));
$h2 = $http('GET', '/');
$check($h2['code'] === 200, 'the second request answers too');
$after = $state();
$check($version($root) === $to, 'the code is ' . $to, $version($root));
$check(($after['settings']['cms_version_installed'] ?? '') === $to, 'cms_version_installed = ' . $to, (string) ($after['settings']['cms_version_installed'] ?? '(none)'));
$lost = [];
foreach ($before['tables'] as $t => $n) {
    if ($t === 'login_attempts' || $t === 'backups' || $t === 'backup_restores') { continue; }
    if (!isset($after['tables'][$t])) { $lost[] = "$t (dropped)"; } elseif ($after['tables'][$t] < $n) { $lost[] = "$t ($n → {$after['tables'][$t]})"; }
}
$check($lost === [], 'no table dropped, no rows lost', $lost === [] ? count($before['tables']) . ' tables checked' : implode(', ', $lost));
$newTables = array_diff(array_keys($after['tables']), array_keys($before['tables']));
echo '       new tables: ' . ($newTables === [] ? 'none' : implode(', ', $newTables)) . "\n";
$missing = array_diff(array_keys($before['settings']), array_keys($after['settings']));
$check($missing === [], 'every setting is still there', $missing === [] ? count($before['settings']) . ' settings' : implode(', ', array_slice($missing, 0, 8)));
$identity = '/^(site_|contact_|social_|smtp|mail_|push_|vapid|seo_host|seo_redirect|ga_|gtm_|adsense|org_|brand_)|secret|token|passw|api_?key|private|license/i';
$changed = [];
foreach ($before['settings'] as $k => $v) {
    if (preg_match($identity, (string) $k) && array_key_exists($k, $after['settings']) && $after['settings'][$k] !== $v) { $changed[] = $k; }
}
$check($changed === [], 'site identity, contact details, credentials and API keys unchanged', $changed === [] ? '' : implode(', ', $changed));
$check($after['uploads'] === $before['uploads'], 'uploaded media byte-identical', count($after['uploads']) . ' files');
$check(is_file($new . '/assets/uploads/.htaccess') && hash_file('sha256', $root . '/assets/uploads/.htaccess') === hash_file('sha256', $new . '/assets/uploads/.htaccess'), 'the uploads protection file is the new version\'s');
$check($after['config'] === $before['config'], 'config/ byte-identical (database credentials, install lock, brand defaults)', implode(', ', array_keys($after['config'])));
$check(!is_file($root . '/install.php') || is_file($root . '/config/install.lock'), 'the installer stays locked');
foreach ($before['stories'] as $slug) {
    $check($http('GET', '/article/' . rawurlencode($slug))['code'] === 200, 'story still opens: ' . $slug);
}
$check($http('GET', '/assets/uploads/upgrade-test/site-photo.jpg')['code'] === 200, 'an uploaded file is still served');
$check($signIn(), 'the administrator still signs in');
try {
    $mig = $pdo->query("SELECT migration, status FROM schema_migrations ORDER BY migration")->fetchAll(PDO::FETCH_KEY_PAIR);
} catch (Throwable) {
    $mig = [];
}
$bad = array_filter($mig, static fn ($s) => $s !== 'applied');
$check($mig !== [] && $bad === [], 'database migrations recorded and applied', count($mig) . ' applied' . ($bad ? '; not applied: ' . implode(', ', array_keys($bad)) : ''));
$files = glob($new . '/database/migrations/*.php') ?: [];
$check(count($mig) === count($files), 'every migration of the package ran once', count($mig) . ' of ' . count($files));
$pre = (int) $pdo->query("SELECT COUNT(*) FROM backups WHERE type = 'pre-update' AND status = 'completed' AND name LIKE " . $pdo->quote('%→ ' . $to))->fetchColumn();
$check($pre >= 1, 'a backup was made before the database changed (Backup & Restore → "Before an update")', $pre . ' pre-update backup(s)');
$http('GET', '/');
$again = $state();
$check(($again['tables']['schema_migrations'] ?? -1) === ($after['tables']['schema_migrations'] ?? -2) && ($again['tables']['backups'] ?? 0) === ($after['tables']['backups'] ?? 0)
    && ($again['settings']['upgrade_signature'] ?? '') === ($after['settings']['upgrade_signature'] ?? 'x'), 'a further request does not run the upgrade again (no new migration, backup or signature)');
$log = $logFile !== '' && is_file($logFile) ? (string) file_get_contents($logFile, false, null, $logBefore) : '';
if ($logFile !== '') $check(!preg_match('/\[Upgrade\] step .* failed|PHP (Fatal|Parse|Warning)/', $log), 'no upgrade step failed, no PHP errors in the error log', trim(mb_substr($log, 0, 300)));
@unlink($root . '/assets/uploads/upgrade-test/site-photo.jpg');
@rmdir($root . '/assets/uploads/upgrade-test');
echo "\n" . ($fail === 0 ? 'PASSED' : 'FAILED') . ": $pass checks passed, $fail failed ($from → $to)\n";
exit($fail === 0 ? 0 : 1);
