<?php

declare(strict_types=1);

/**
 * End-to-end test of the CMS update system (Admin → Updates) on a disposable copy of this site.
 *
 *   php tools/update-test.php --yes [--only=patch,rollback,…] [--keep] [--user=designqa --pass=…]
 *        [--db-host=127.0.0.1 --db-port=3307 --db-user=root --db-pass= --source-db=btn]
 *
 * Builds a copy of the working tree in /tmp/ridhu-update-test/site with its own database (bt_update_test, cloned from
 * the dev database on 127.0.0.1:3307), a fake GitHub API on 127.0.0.1:8199 (releases, ETag, rate limit, downtime,
 * redirects to the assets, cut-off downloads) and packages for newer versions built from this code
 * (tools/release-manifest.php). Every scenario drives the real admin API over HTTP (sign-in, CSRF, check, start,
 * status polling) and inspects the copy's files and database afterwards. The developer's own site and database are
 * never touched. Faults that cannot be produced for real on a dev machine (disk full, a missing extension, a backup or
 * extraction error, a write error mid-way, a killed process) use the test-mode fault switches of App\Update\Config,
 * which only exist when the copy's config sets update.test_mode.
 */
if (PHP_SAPI !== 'cli') { exit(2); }
$o = getopt('', ['yes', 'only:', 'keep', 'user:', 'pass:', 'db-host:', 'db-port:', 'db-user:', 'db-pass:', 'source-db:', 'port:']);
if (!isset($o['yes'])) {
    fwrite(STDERR, "Builds a disposable copy in /tmp and runs every update scenario: php tools/update-test.php --yes [--only=a,b] [--keep]\n");
    exit(2);
}
$REPO = dirname(__DIR__);
$T = '/tmp/ridhu-update-test';
$D = $T . '/site';
$P = $T . '/pristine';
$F = $T . '/fake';
$PORT = (int) ($o['port'] ?? 8188);                        // the copy's port (--port: when 8188 is busy with another site)
$SITE = 'http://127.0.0.1:' . $PORT;
$API = 'http://127.0.0.1:8199';
$DB = 'bt_update_test';
$USER = (string) ($o['user'] ?? 'designqa');
$PASS = (string) ($o['pass'] ?? 'DesignQA-2026!');
$only = isset($o['only']) ? array_filter(explode(',', (string) $o['only'])) : [];
$DBH = (string) ($o['db-host'] ?? '127.0.0.1');
$DBP = (int) ($o['db-port'] ?? 3307);
$DBU = (string) ($o['db-user'] ?? 'root');
$DBW = (string) ($o['db-pass'] ?? '');
$SRC = (string) ($o['source-db'] ?? 'btn');             // the database the copy is cloned from (never written)
if (!preg_match('/^[A-Za-z0-9_]+$/', $SRC)) { fwrite(STDERR, "invalid --source-db\n"); exit(2); }
// the password goes to the mysql / mysqldump commands in the environment: never on a command line, and no
// "insecure password" warning ends up in a dump that is written with 2>&1
putenv('MYSQL_PWD=' . $DBW);
$conn = '-h' . escapeshellarg($DBH) . ' -P' . $DBP . ' -u' . escapeshellarg($DBU);
$mysql = 'mysql ' . $conn;

$pass = 0;
$fail = 0;
$failed = [];
$scenario = '';
$check = static function (bool $ok, string $what, string $detail = '') use (&$pass, &$fail, &$failed, &$scenario): bool {
    $ok ? $pass++ : $fail++;
    if (!$ok) { $failed[] = $scenario . ': ' . $what; }
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . ($detail !== '' ? ' — ' . $detail : '') . "\n";
    return $ok;
};
$sh = static function (string $cmd, bool $must = true): string {
    exec($cmd . ' 2>&1', $out, $rc);
    if ($rc !== 0 && $must) {
        fwrite(STDERR, "command failed ($rc): $cmd\n" . implode("\n", array_slice($out, -20)) . "\n");
        exit(1);
    }
    return implode("\n", $out);
};
$pids = [];
register_shutdown_function(static function () use (&$pids, $o, $T, $D, $DB, $mysql): void {
    foreach ($pids as $pid) { @posix_kill($pid, SIGTERM); }
    if (is_dir($D . '/src/Update')) { @chmod($D . '/src/Update', 0755); }
    if (!isset($o['keep'])) {
        exec('rm -rf ' . escapeshellarg($T));
        exec($mysql . ' -e ' . escapeshellarg("DROP DATABASE IF EXISTS `$DB`"));
        echo "\nCleaned up: $T and database $DB removed.\n";
    } else {
        echo "\nKept: $T (database $DB). Servers stopped.\n";
    }
});

// ====================================================================== setup
echo "[setup]\n";
$t0 = microtime(true);
exec('rm -rf ' . escapeshellarg($T));
mkdir($D, 0755, true);
mkdir($F . '/state', 0755, true);
mkdir($F . '/pkgs', 0755, true);
// the working tree (committed and new files), admin from database/admin, like a deployment
$sh('cd ' . escapeshellarg($REPO) . " && git ls-files -co --exclude-standard -z | grep -zv '^reference/\\|^\\.localdb/\\|^dist/' | tar --null -T - -cf - | tar -xf - -C " . escapeshellarg($D));
$sh('rsync -a ' . escapeshellarg($REPO . '/database/admin/') . ' ' . escapeshellarg($D . '/admin/'));
$sh('rsync -a ' . escapeshellarg($REPO . '/assets/uploads/') . ' ' . escapeshellarg($D . '/assets/uploads/'));
// an installed site has config/config.php and the install lock (CI runs from config.local.php + the sample instead)
copy(is_file($REPO . '/config/config.php') ? $REPO . '/config/config.php' : $REPO . '/config/config.sample.php', $D . '/config/config.php');
is_file($REPO . '/config/install.lock') ? copy($REPO . '/config/install.lock', $D . '/config/install.lock') : file_put_contents($D . '/config/install.lock', date('c') . "\n");
file_put_contents($D . '/config/config.local.php', "<?php\n// update test copy (tools/update-test.php)\n\$c = require __DIR__ . '/config.php';\n"
    . '$c[\'db\'] = ' . var_export(['host' => $DBH, 'port' => $DBP, 'name' => $DB, 'user' => $DBU, 'pass' => $DBW, 'charset' => 'utf8mb4'], true) . ";\n"
    . "\$c['app']['debug'] = false;\n\$c['app']['base_url'] = '$SITE';\n"
    . "\$c['update'] = ['test_mode' => true, 'api_base' => '$API'];\nreturn \$c;\n");
foreach (['storage/cache', 'storage/logs', 'storage/sessions', 'storage/backups', 'errors'] as $d) { @mkdir($D . '/' . $d, 0755, true); }
// database: a clone of the dev database
$sh($mysql . ' -e ' . escapeshellarg("DROP DATABASE IF EXISTS `$DB`; CREATE DATABASE `$DB` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"));
$sh('mysqldump ' . $conn . ' --single-transaction --routines --no-tablespaces ' . $SRC . ' | ' . $mysql . ' ' . $DB);
$pdo = new PDO("mysql:host=$DBH;port=$DBP;dbname=$DB;charset=utf8mb4", $DBU, $DBW, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$setting = static function (string $k, ?string $v) use ($pdo): void {
    if ($v === null) { $pdo->prepare('DELETE FROM settings WHERE setting_key = ?')->execute([$k]); return; }
    $pdo->prepare('INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute([$k, $v]);
};
$setting('site_url', $SITE);
foreach (['seo_redirect_host', 'seo_force_https', 'seo_host_pref'] as $k) { $setting($k, null); }
$setting('backup_schedule', 'off');
$sh('cd ' . escapeshellarg($D) . ' && php -r ' . escapeshellarg('require "includes/bootstrap.php"; App\ErrorPages::writeStatic();'));
// The copy runs this code under the version number 1.2.0, so the scenarios can publish fixed newer versions
// (1.2.1 patch, 1.3.0 minor, 2.0.0 major …) whatever App\Cms::VERSION the working tree carries. Only the constant
// differs; every file is the code under test.
// Release signatures: the copy trusts a throwaway Ed25519 key made for this run (never the real release key, whose
// secret half lives only in the RELEASE_SIGNING_KEY secret of the release workflow); every test package is signed with it.
$testKey = sodium_crypto_sign_keypair();
$TEST_SK = sodium_crypto_sign_secretkey($testKey);
$TEST_PK = bin2hex(sodium_crypto_sign_publickey($testKey));
$withTestKey = static fn (string $php): string => (string) preg_replace("/const RELEASE_PUBLIC_KEY = '[^']*'/", "const RELEASE_PUBLIC_KEY = '$TEST_PK'", $php);
/** the .sig asset of a package, as tools/package.sh writes it (signed with $sk: the run's test key by default) */
$sign = static function (string $dir, string $zipName, ?string $sk = null) use ($TEST_SK): void {
    $msg = 'ridhu-cms-release:' . hash_file('sha256', $dir . '/' . $zipName) . ':' . $zipName;
    file_put_contents($dir . '/' . $zipName . '.sig', base64_encode(sodium_crypto_sign_detached($msg, $sk ?? $TEST_SK)) . "\n");
};
file_put_contents($D . '/src/Cms.php', $withTestKey((string) preg_replace("/const VERSION = '[^']+'/", "const VERSION = '1.2.0'", (string) file_get_contents($D . '/src/Cms.php'))));
$version = (static fn (string $f): string => preg_match("/const VERSION = '([^']+)'/", (string) file_get_contents($f), $m) ? $m[1] : '')($D . '/src/Cms.php');
echo "  copy of $version at $D\n";

// ---------------------------------------------------------------------- packages (newer versions of this code)
/** Files a release ships: what tools/deploy/cpanel-deploy.sh deploys (+ the guides), admin/ from database/admin/. */
$shipList = static function () use ($REPO, $sh): array {
    $out = [];
    foreach (explode("\0", $sh('cd ' . escapeshellarg($REPO) . ' && git ls-files -co --exclude-standard -z')) as $f) {
        if ($f === '' || !is_file($REPO . '/' . $f) || is_link($REPO . '/' . $f)) { continue; }
        if (preg_match('#^(lib/vendor|assets/vendor)/#', $f)) { $out[$f] = $f; continue; }
        if (preg_match('#^(\.git/|\.github/|\.gitignore$|\.gitattributes$|\.editorconfig$|\.cpanel\.yml$|\.gitleaksignore$|docs/|reference/|composer\.(json|lock)$|router\.php$|dist/|\.localdb/|admin/)#', $f)) { continue; }
        if (preg_match('#\.md$#', $f) && !in_array($f, ['README.md', 'CHANGELOG.md', 'INSTALL.md', 'DEPLOYMENT.md', 'SECURITY.md'], true)) { continue; }
        if (str_starts_with($f, 'tools/') && !in_array($f, ['tools/.htaccess', 'tools/cron.php', 'tools/backup.php', 'tools/resanitize.php'], true) && !preg_match('#^tools/xsd/.*\.xsd$#', $f)) { continue; }
        if (preg_match('#^(config/(config|config\.local)\.php|config/install\.lock)$#', $f)) { continue; }
        if (preg_match('#\.sql$#', $f) && !in_array($f, ['database/install.sql', 'database/demo/demo.sql'], true)) { continue; }
        $out[str_starts_with($f, 'database/admin/') ? 'admin/' . substr($f, 15) : $f] = $f;
    }
    ksort($out);
    return $out;
};
$ship = $shipList();
/**
 * Build ridhu-cms-v$v.zip (+ .sha256, release.json) into fake/pkgs/v$v/. $mod changes the build folder first.
 */
$build = static function (string $v, ?callable $mod = null, array $manifestArgs = []) use ($REPO, $F, $T, $ship, $sh, $withTestKey, $sign): string {
    $b = $T . '/build-' . $v;
    exec('rm -rf ' . escapeshellarg($b));
    foreach ($ship as $to => $from) {
        @mkdir(dirname($b . '/' . $to), 0755, true);
        copy($REPO . '/' . $from, $b . '/' . $to);
    }
    $cms = (string) file_get_contents($b . '/src/Cms.php');
    file_put_contents($b . '/src/Cms.php', $withTestKey((string) preg_replace("/const VERSION = '[^']+'/", "const VERSION = '$v'", $cms)));
    // a visible change in many files (each class file gets a comment), so the update really replaces files
    $n = 0;
    foreach (glob($b . '/src/*.php') ?: [] as $f) {
        $c = (string) file_get_contents($f);
        if (!str_contains($c, '?>') && $n++ < 40) { file_put_contents($f, rtrim($c) . "\n// update-test build $v\n"); }
    }
    file_put_contents($b . '/assets/update-test-marker.txt', "build $v\n");
    if ($mod !== null) { $mod($b); }
    $sh('php ' . escapeshellarg($REPO . '/tools/release-manifest.php') . ' ' . escapeshellarg($b) . ' --commit=test' . $v . ' ' . implode(' ', array_map('escapeshellarg', $manifestArgs)));
    $dir = $F . '/pkgs/v' . $v;
    @mkdir($dir, 0755, true);
    $zipName = 'ridhu-cms-v' . $v . '.zip';
    $z = new ZipArchive();
    $z->open($dir . '/' . $zipName, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($b, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->isFile()) { $z->addFile($f->getPathname(), ltrim(substr($f->getPathname(), strlen($b)), '/')); }
    }
    $z->close();
    file_put_contents($dir . '/' . $zipName . '.sha256', hash_file('sha256', $dir . '/' . $zipName) . '  ' . $zipName . "\n");
    $sign($dir, $zipName);
    copy($b . '/release.json', $dir . '/release.json');
    exec('rm -rf ' . escapeshellarg($b));
    return $dir;
};
$migration = static fn (string $name, string $body): callable => static function (string $b) use ($name, $body): void {
    file_put_contents($b . '/database/migrations/' . $name . '.php', "<?php\n\ndeclare(strict_types=1);\n\nreturn ['description' => 'update test', 'up' => static function (): void {\n$body\n}];\n");
};
$markerMig = $migration('202611260002_update_test_marker', "    App\\Database::execute('CREATE TABLE IF NOT EXISTS upd_test_marker (id INT PRIMARY KEY, note VARCHAR(40)) ENGINE=InnoDB');\n    App\\Database::execute(\"INSERT IGNORE INTO upd_test_marker VALUES (1, 'migrated')\");");
$build('1.2.1');
$build('1.3.0', $markerMig);
$build('2.0.0', $markerMig);
$build('1.4.0-beta.1');
$build('1.2.2', $migration('202611260001_update_test_fails', "    App\\Database::execute('CREATE TABLE IF NOT EXISTS upd_fail_partial (id INT PRIMARY KEY) ENGINE=InnoDB');\n    throw new RuntimeException('column upd_x cannot be added (test)');"));
$build('1.2.4');                                                            // its .sha256 is replaced below
file_put_contents($F . '/pkgs/v1.2.4/ridhu-cms-v1.2.4.zip.sha256', str_repeat('ab', 32) . '  ridhu-cms-v1.2.4.zip' . "\n");
// 1.2.3: an entry that climbs out of the site folder (the checksum is right: only the content check can catch it)
$d123 = $build('1.2.3');
$z = new ZipArchive();
$z->open($d123 . '/ridhu-cms-v1.2.3.zip');
$z->addFromString('../../evil-update-test.php', '<?php echo "pwned";');
$z->close();
file_put_contents($d123 . '/ridhu-cms-v1.2.3.zip.sha256', hash_file('sha256', $d123 . '/ridhu-cms-v1.2.3.zip') . '  ridhu-cms-v1.2.3.zip' . "\n");
$sign($d123, 'ridhu-cms-v1.2.3.zip');
// 1.2.6: no signature at all; 1.2.7: signed, but with another key (both must be refused before anything is changed)
$d126 = $build('1.2.6');
unlink($d126 . '/ridhu-cms-v1.2.6.zip.sig');
$d127 = $build('1.2.7');
$sign($d127, 'ridhu-cms-v1.2.7.zip', sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()));
// 1.2.5: ships a config/config.php (production secrets must never travel in a package)
$build('1.2.5', static function (string $b): void { file_put_contents($b . '/config/config.php', "<?php return ['db' => ['pass' => 'leaked']];\n"); });
echo '  packages built: ' . implode(', ', array_map('basename', glob($F . '/pkgs/*') ?: [])) . "\n";

// ---------------------------------------------------------------------- fake GitHub
file_put_contents($F . '/router.php', <<<'PHP'
<?php
// fake GitHub for tools/update-test.php: GET /repos/{repo}/releases, /download/{tag}/{asset} → 302 → /assets/{tag}/{asset}
$st = __DIR__ . '/state';
$mode = is_file("$st/mode") ? trim((string) file_get_contents("$st/mode")) : 'ok';
$uri = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
file_put_contents("$st/requests.log", date('H:i:s') . ' ' . $uri . ' ' . ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') . "\n", FILE_APPEND);
if ($uri === '/repos/iamjaydatt2006/ridhu-cms/releases') {
    if ($mode === 'down') { http_response_code(503); echo 'unavailable'; return true; }
    if ($mode === 'ratelimit') {
        http_response_code(403);
        header('x-ratelimit-remaining: 0');
        header('x-ratelimit-reset: ' . (time() + 1800));
        echo '{"message":"API rate limit exceeded"}';
        return true;
    }
    $body = (string) @file_get_contents("$st/releases.json");
    $etag = '"' . md5($body) . '"';
    header('ETag: ' . $etag);
    if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) { http_response_code(304); return true; }
    header('Content-Type: application/json');
    echo $body;
    return true;
}
if (preg_match('#^/download/(v[^/]+)/([^/]+)$#', $uri, $m)) {
    header('Location: /assets/' . $m[1] . '/' . $m[2], true, 302);
    return true;
}
if (preg_match('#^/assets/(v[^/]+)/([^/]+)$#', $uri, $m) && is_file(__DIR__ . '/pkgs/' . $m[1] . '/' . $m[2])) {
    $f = __DIR__ . '/pkgs/' . $m[1] . '/' . $m[2];
    header('Content-Type: application/octet-stream');
    header('Content-Length: ' . filesize($f));
    if ($mode === 'truncate' && str_ends_with($f, '.zip')) {
        $h = fopen($f, 'rb');
        echo fread($h, (int) (filesize($f) / 3));
        flush();
        exit;                                   // the connection ends early: Content-Length promised more
    }
    readfile($f);
    return true;
}
http_response_code(404);
echo 'not found';
return true;
PHP);
$rel = static function (string $v, array $x = []) use ($F, $API): array {
    $dir = $F . '/pkgs/v' . $v;
    $assets = [];
    foreach (glob($dir . '/*') ?: [] as $f) {
        $assets[] = ['name' => basename($f), 'size' => filesize($f), 'browser_download_url' => $API . '/download/v' . $v . '/' . basename($f)];
    }
    return $x + ['tag_name' => 'v' . $v, 'name' => 'Ridhu CMS ' . $v, 'draft' => false, 'prerelease' => str_contains($v, '-'),
        'published_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 3600), 'html_url' => 'https://github.com/iamjaydatt2006/ridhu-cms/releases/tag/v' . $v,
        'body' => "## What's new in $v\n\n- **Faster** pages and `safer` updates\n- See [the docs](https://github.com/iamjaydatt2006/ridhu-cms)\n\n<script>alert('x')</script>", 'assets' => $assets];
};
$publish = static function (array $releases, string $mode = 'ok') use ($F): void {
    file_put_contents($F . '/state/releases.json', json_encode($releases, JSON_UNESCAPED_SLASHES));
    file_put_contents($F . '/state/mode', $mode);
};
$publish([$rel($version, ['assets' => []])]);

// ---------------------------------------------------------------------- servers
foreach ([$PORT, 8199] as $port) {                         // another server on these ports would answer instead of the copy
    $fp = @fsockopen('127.0.0.1', $port, $en, $es, 0.5);
    if ($fp !== false) { fclose($fp); fwrite(STDERR, "Port $port is in use; stop that server first.\n"); exit(1); }
}
// opcache.revalidate_freq=0: every request checks the files' timestamps. $reset puts the copy's files back between
// scenarios behind the server's back (the updater itself invalidates OPcache for what it changes); with PHP's default of
// 2 s, a worker could still run the previous scenario's src/Cms.php (version 1.3.0) right after the reset, and the
// release check made then would store "1.3.0 is not newer than the installed 1.3.0" (Update now stays disabled).
$start = static function (string $dir, string $addr, string $router, string $log) use (&$pids): void {
    $cmd = 'cd ' . escapeshellarg($dir) . ' && PHP_CLI_SERVER_WORKERS=6 exec php -d max_execution_time=0 -d opcache.revalidate_freq=0 -S ' . $addr . ' ' . escapeshellarg($router) . ' > ' . escapeshellarg($log) . ' 2>&1 & echo $!';
    $pids[] = (int) trim((string) shell_exec($cmd));
};
$start($D, '127.0.0.1:' . $PORT, 'router.php', $T . '/site-server.log');
$start($F, '127.0.0.1:8199', 'router.php', $T . '/fake-server.log');
usleep(800000);

// the pristine state every scenario starts from (files: rsync; database: dump)
$sh('cd ' . escapeshellarg($D) . ' && php -r ' . escapeshellarg('require "includes/bootstrap.php"; App\Upgrade::run(true); echo App\Migrations::current();'));
$sh('rsync -a --delete ' . escapeshellarg($D . '/') . ' ' . escapeshellarg($P . '/'));
$sh('mysqldump ' . $conn . ' --single-transaction --no-tablespaces ' . $DB . ' > ' . escapeshellarg($T . '/pristine.sql'));
$reset = static function () use ($sh, $D, $P, $T, $mysql, $DB): void {
    @chmod($D . '/src/Update', 0755);
    $sh('rsync -a --delete ' . escapeshellarg($P . '/') . ' ' . escapeshellarg($D . '/'));
    $sh($mysql . ' -e ' . escapeshellarg("DROP DATABASE IF EXISTS `$DB`; CREATE DATABASE `$DB` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"));
    $sh($mysql . ' ' . $DB . ' < ' . escapeshellarg($T . '/pristine.sql'));
};
$faults = static function (array $f) use ($D): void {
    @mkdir($D . '/storage/updates', 0775, true);
    $f === [] ? @unlink($D . '/storage/updates/test-faults.json') : file_put_contents($D . '/storage/updates/test-faults.json', json_encode($f));
};

// ---------------------------------------------------------------------- HTTP as the administrator
$jar = $T . '/cookies';
$http = static function (string $method, string $path, ?array $post = null, array $opt = []) use ($SITE, $jar): array {
    $c = curl_init(preg_match('#^https?://#', $path) ? $path : $SITE . $path);
    $h = [];
    curl_setopt_array($c, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => $opt['timeout'] ?? 900,
        CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar, CURLOPT_HTTPHEADER => $opt['headers'] ?? []]
        + ($post !== null ? [CURLOPT_POSTFIELDS => http_build_query($post)] : []));
    $b = (string) curl_exec($c);
    $r = ['code' => (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE), 'body' => $b, 'errno' => curl_errno($c)];
    return $r;
};
$csrf = '';
$login = static function () use ($http, $pdo, $USER, $PASS, &$csrf, $jar): bool {
    @unlink($jar);
    $p = $http('GET', '/admin/login.php');
    preg_match('/name="_csrf" value="([^"]+)"/', $p['body'], $m);
    $pdo->exec('DELETE FROM login_attempts');
    $http('POST', '/admin/login.php', ['_csrf' => $m[1] ?? '', 'identifier' => $USER, 'password' => $PASS]);
    $u = $http('GET', '/admin/updates.php');
    if ($u['code'] !== 200 || !preg_match('/name="admin-csrf" content="([^"]+)"/', $u['body'], $cm)) { return false; }
    $csrf = $cm[1];
    return true;
};
$api = static function (string $action, array $data = [], array $opt = []) use ($http, &$csrf): array {
    $r = $http('POST', '/admin/updates-api.php', ['action' => $action] + $data, $opt + ['headers' => ['X-CSRF: ' . $csrf, 'Accept: application/json']]);
    $j = json_decode($r['body'], true);
    return (is_array($j) ? $j : ['ok' => false, 'error' => 'non-JSON HTTP ' . $r['code'] . ': ' . substr($r['body'], 0, 200)]) + ['_code' => $r['code'], '_errno' => $r['errno']];
};
$freshCheck = static function () use ($setting, $api): array {
    $setting('update_status', null);
    $setting('update_releases_cache', null);
    return $api('check');
};
$wait = static function (int $id, int $limit = 240) use ($api): array {
    $t = time();
    $seen = [];
    do {
        $s = $api('status', ['id' => $id], ['timeout' => 30]);
        $j = $s['job'] ?? null;
        if (is_array($j)) {
            $seen[$j['stage']] = true;
            if (in_array($j['status'], ['completed', 'failed', 'rolled_back'], true)) { $j['_stages'] = array_keys($seen); return $j; }
        }
        usleep(400000);
    } while (time() - $t < $limit);
    return ['status' => 'timeout', '_stages' => array_keys($seen)];
};
/** Start an update over HTTP and wait for its end. */
$update = static function (string $v) use ($api, $wait): array {
    $r = $api('start', ['version' => $v, 'confirm' => 'UPDATE']);
    if (empty($r['id'])) { return ['status' => 'not-started', 'error' => $r['error'] ?? '?', '_start' => $r]; }
    return $wait((int) $r['id']) + ['_start' => $r];
};
// what must survive every update or rollback
$fingerprint = static function () use ($D, $pdo): array {
    $files = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($D, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        $rel = substr($f->getPathname(), strlen($D) + 1);
        if (!$f->isFile() || preg_match('#^(storage/|errors/[^/]+\.html$)#', $rel)) { continue; }
        $files[$rel] = hash_file('sha256', $f->getPathname());
    }
    $rows = [];
    foreach (['articles', 'users', 'categories', 'media', 'web_stories', 'live_blogs', 'comments', 'pages', 'tags', 'redirects', 'advertisements'] as $t) {
        try { $rows[$t] = (int) $pdo->query("SELECT COUNT(*) FROM `$t`")->fetchColumn(); } catch (Throwable) { $rows[$t] = -1; }
    }
    $secret = $pdo->query("SELECT setting_key, setting_value FROM settings WHERE setting_key REGEXP 'secret|token|passw|api_?key|smtp|vapid|private' ORDER BY setting_key")->fetchAll(PDO::FETCH_KEY_PAIR);
    $content = (string) $pdo->query('SELECT MD5(GROUP_CONCAT(id, title, content ORDER BY id)) FROM articles')->fetchColumn();
    return ['files' => $files, 'rows' => $rows, 'secrets' => md5(json_encode($secret)), 'nsecrets' => count($secret), 'content' => $content];
};
$appSame = static function (array $a, array $b) use ($check): void {
    $diff = [];
    foreach ($a['files'] + $b['files'] as $k => $_) {
        if (($a['files'][$k] ?? null) !== ($b['files'][$k] ?? null)) { $diff[] = $k; }
    }
    $check($diff === [], 'every site file is exactly as before (code, config, uploads, .htaccess)', $diff === [] ? count($a['files']) . ' files' : count($diff) . ' differ: ' . implode(', ', array_slice($diff, 0, 5)));
    $check($a['rows'] === $b['rows'] && $a['content'] === $b['content'], 'content rows unchanged', json_encode($b['rows']));
    $check($a['secrets'] === $b['secrets'], 'credentials and API keys in the settings unchanged', $b['nsecrets'] . ' secret settings');
};
$dataKept = static function (array $a, array $b) use ($check): void {
    $up = static fn (array $f, string $p): array => array_filter($f, static fn ($k) => str_starts_with($k, $p), ARRAY_FILTER_USE_KEY);
    $check($up($a['files'], 'assets/uploads/') === $up($b['files'], 'assets/uploads/'), 'uploads unchanged', count($up($b['files'], 'assets/uploads/')) . ' files');
    $check($up($a['files'], 'config/') === $up($b['files'], 'config/'), 'config/ unchanged (config.php, config.local.php, brand.php, install.lock)');
    $check($a['rows'] === $b['rows'] && $a['content'] === $b['content'], 'content rows unchanged', json_encode($b['rows']));
    $check($a['secrets'] === $b['secrets'], 'credentials and API keys in the settings unchanged', $b['nsecrets'] . ' secret settings');
};
$installed = static fn (): string => (static fn (string $f): string => preg_match("/const VERSION = '([^']+)'/", (string) file_get_contents($f), $m) ? $m[1] : '')($D . '/src/Cms.php');
$lockState = static fn (): ?array => is_file($D . '/storage/backups/lock.json') ? json_decode((string) file_get_contents($D . '/storage/backups/lock.json'), true) : null;
$table = static function (string $t) use ($pdo): bool { return (bool) $pdo->query("SHOW TABLES LIKE " . $pdo->quote($t))->fetchColumn(); };
$failedClean = static function (array $j, string $stage, array $before, string $needle = '') use ($check, $installed, $lockState, $fingerprint, $appSame, $SITE): void {
    $check($j['status'] === 'failed' || $j['status'] === 'rolled_back', 'the update failed', $j['status'] . ($j['error'] ?? '' ? ': ' . mb_strimwidth((string) $j['error'], 0, 160, '…') : ''));
    $check(($j['failed_stage'] ?? '') === $stage, 'it stopped at "' . $stage . '"', (string) ($j['failed_stage'] ?? ''));
    if ($needle !== '') { $check(stripos((string) ($j['error'] ?? ''), $needle) !== false, 'the reason is given', $needle); }
    $check(!preg_match('#/tmp/|/home/|' . preg_quote($SITE, '#') . '#', (string) ($j['error'] ?? '')), 'the message shows no server paths');
    $check($installed() === App_VERSION_BEFORE, 'the previous version still runs', $installed());
    $check($lockState() === null, 'no lock or maintenance left behind');
    $appSame($before, $fingerprint());
};
define('App_VERSION_BEFORE', $version);
$homeOk = static function () use ($http, $check): void {
    $h = $http('GET', '/');
    $check($h['code'] === 200 && !preg_match('#(Fatal|Parse) error#', $h['body']), 'the home page works', 'HTTP ' . $h['code']);
};

if (!$login()) { fwrite(STDERR, "Could not sign in as $USER on the copy.\n"); exit(1); }
printf("  ready in %.1f s\n", microtime(true) - $t0);

$scenarios = [];
$run = static function (string $name, callable $fn) use (&$scenarios): void { $scenarios[$name] = $fn; };

// ====================================================================== scenarios
$run('no-update', static function () use ($publish, $rel, $version, $freshCheck, $check, $http, $api, $F) {
    $publish([$rel($version), $rel('9.9.9', ['draft' => true]), $rel('1.4.0-beta.1'), ['tag_name' => 'nightly', 'draft' => false, 'prerelease' => false, 'assets' => []]]);
    $r = $freshCheck();
    $check($r['ok'] === true, 'check succeeds', (string) ($r['error'] ?? ''));
    $check(array_key_exists('latest', $r) && $r['latest'] === null, 'no update offered (draft 9.9.9, beta 1.4.0-beta.1 and a non-version tag are ignored on the stable channel)');
    $p = $http('GET', '/admin/updates.php');
    $check(str_contains($p['body'], 'Your Ridhu CMS is up to date.'), 'page: "Your Ridhu CMS is up to date."');
    $check(!preg_match(App_BADGE, $p['body']), 'no badge on Updates');
    $r2 = $api('check');
    $check($r2['ok'] === false && str_contains((string) $r2['error'], 'wait'), 'a second manual check within 30 s is refused', (string) $r2['error']);
    // ETag: an unchanged list costs no rate limit
    App_reset_attempt();
    $r3 = $api('check');
    $log = (string) file_get_contents($F . '/state/requests.log');
    $check($r3['ok'] === true && str_contains($log, '/releases "'), 'the next check sends If-None-Match and gets 304 (cached)');
    // beta channel
    $api('settings', ['auto_check' => '1', 'channel' => 'beta', 'hours' => '6', 'auto_install' => 'off', 'notify' => '1']);
    App_reset_attempt();
    $b = $api('check');
    $check(($b['latest']['version'] ?? '') === '1.4.0-beta.1', 'the beta channel offers 1.4.0-beta.1', (string) ($b['latest']['version'] ?? 'none'));
    $api('settings', ['auto_check' => '1', 'channel' => 'stable', 'hours' => '6', 'auto_install' => 'off', 'notify' => '1']);
});
$run('github-down', static function () use ($publish, $rel, $freshCheck, $check, $http) {
    $publish([$rel('1.2.1')], 'down');
    $r = $freshCheck();
    $check($r['ok'] === false && str_contains((string) $r['error'], '503'), 'GitHub down: the check reports it', (string) $r['error']);
    $p = $http('GET', '/admin/updates.php');
    $check($p['code'] === 200 && str_contains($p['body'], 'The last check for updates failed'), 'the page shows the failed check and still works');
    $h = $http('GET', '/');
    $check($h['code'] === 200, 'the site is not affected');
});
$run('rate-limit', static function () use ($publish, $rel, $freshCheck, $check, $api) {
    $publish([$rel('1.2.1')], 'ratelimit');
    $r = $freshCheck();
    $check($r['ok'] === false && str_contains((string) $r['error'], 'rate limit'), 'rate limit reported', (string) $r['error']);
    App_reset_attempt();
    $r2 = $api('check');
    $check($r2['ok'] === false && str_contains((string) $r2['error'], 'rate limit'), 'no request to GitHub until the reset time', (string) $r2['error']);
});
$run('patch', static function () use ($publish, $rel, $freshCheck, $check, $update, $installed, $fingerprint, $dataKept, $http, $pdo, $lockState, $homeOk, $D, $T, $DBH, $DBP, $DB, $DBU, $DBW) {
    $publish([$rel('1.2.1'), $rel('1.2.0', ['assets' => []])]);
    $r = $freshCheck();
    $check(($r['latest']['version'] ?? '') === '1.2.1' && ($r['latest']['kind'] ?? '') === 'patch', 'patch 1.2.1 offered', (string) ($r['latest']['kind'] ?? ''));
    $check(!empty($r['latest']['compat']['ok']), 'compatible with this server', implode(' ', (array) ($r['latest']['compat']['problems'] ?? [])));
    $check(str_contains((string) ($r['latest']['notes_html'] ?? ''), '<strong>Faster</strong>') && !str_contains((string) $r['latest']['notes_html'], '<script'), 'release notes rendered as safe Markdown');
    $dash = $http('GET', '/admin/index.php');
    $check(str_contains($dash['body'], 'An updated version of Ridhu CMS is available.'), 'dashboard notice');
    $check((bool) preg_match(App_BADGE, $dash['body']), 'sidebar badge on Updates');
    $before = $fingerprint();
    $nb0 = (int) $pdo->query("SELECT COUNT(*) FROM backups WHERE type = 'pre-update'")->fetchColumn();
    // a request that is still running when maintenance mode starts: a session that keeps querying until 3 s after it
    $hold = $T . '/held-request.php';
    file_put_contents($hold, '<?php $p = new PDO(' . var_export("mysql:host=$DBH;port=$DBP;dbname=$DB", true) . ', ' . var_export($DBU, true) . ', ' . var_export($DBW, true) . ');'
        . '$f = ' . var_export($D . '/storage/backups/lock.json', true) . '; $end = null; $t0 = time();'
        . 'while (time() - $t0 < 300) { $p->query("SELECT 1"); $s = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;'
        . 'if ($end === null && !empty($s["maintenance"])) { $end = microtime(true) + 3; } if ($end !== null && microtime(true) >= $end) { break; } usleep(200000); }');
    $holder = proc_open([PHP_BINARY, $hold], [1 => ['file', '/dev/null', 'w'], 2 => ['file', $T . '/held-request.log', 'w']], $holderPipes);
    $t = microtime(true);
    $j = $update('1.2.1');
    if (is_resource($holder)) { proc_terminate($holder); proc_close($holder); }
    $check($j['status'] === 'completed', 'update completed', ($j['error'] ?? '') . sprintf(' (%.0f s)', microtime(true) - $t));
    $check((bool) preg_match('/Waited (\d+(?:\.\d)?) s for \d+ running request\(s\) to finish/', (string) ($j['log'] ?? ''), $dm) && (float) $dm[1] >= 1.5,
        'files are installed only after the requests that were running when maintenance mode started have finished', (string) ($dm[0] ?? 'no wait recorded'));
    $check($installed() === '1.2.1', 'the code is 1.2.1');
    $check(is_file($D . '/assets/update-test-marker.txt') && str_contains((string) file_get_contents($D . '/assets/update-test-marker.txt'), '1.2.1'), 'new files are in place');
    $log = (string) ($j['log'] ?? '');
    $steps = ['Checking the release', 'Creating a full backup', 'Downloading', 'Verifying the checksum', 'Extracting', 'Enabling maintenance mode', 'Installing new files', 'database migrations', 'Verifying the installation', 'Finishing'];
    $missing = array_filter($steps, static fn ($x) => !str_contains($log, $x));
    $check($missing === [], 'the job log records all 10 stages in order', 'polled: ' . implode(' → ', (array) $j['_stages']) . ($missing ? '; missing ' . implode(', ', $missing) : ''));
    $rep = (array) ($j['report'] ?? []);
    $check(!empty($rep['backup']['verified']) && $j['backup_id'] > 0, 'a verified backup was made first', 'backup #' . $j['backup_id']);
    $b = $pdo->query('SELECT type, status, verify_status FROM backups WHERE id = ' . (int) $j['backup_id'])->fetch();
    $check(($b['type'] ?? '') === 'pre-update' && $b['status'] === 'completed' && $b['verify_status'] === 'ok', 'the backup is listed in Backup & Restore (pre-update, verified)');
    $check($j['migration_status'] === 'ok', 'migrations: ok');
    $check(($rep['package']['sha256'] ?? '') === hash_file('sha256', App_FAKE . '/pkgs/v1.2.1/ridhu-cms-v1.2.1.zip'), 'the SHA-256 of the package was verified');
    $check(($rep['package']['signature'] ?? '') === 'verified', 'the Ed25519 signature of the package was verified', (string) ($rep['package']['signature'] ?? 'none'));
    $fails = array_filter((array) ($rep['checks'] ?? []), static fn ($c) => $c[0] === 'fail');
    $check($fails === [] && count((array) ($rep['checks'] ?? [])) >= 10, 'post-update verification passed', count((array) ($rep['checks'] ?? [])) . ' checks: ' . implode('; ', array_map(static fn ($c) => $c[1], array_slice((array) ($rep['checks'] ?? []), 0, 12))));
    $check($lockState() === null, 'maintenance mode is off');
    $homeOk();
    $dataKept($before, $fingerprint());
    $st = (string) $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'cms_version_installed'")->fetchColumn();
    $check($st === '1.2.1', 'cms_version_installed = 1.2.1', $st);
    $nb = (int) $pdo->query("SELECT COUNT(*) FROM backups WHERE type = 'pre-update'")->fetchColumn();
    $check($nb === $nb0 + 1, 'exactly one new pre-update backup (none from the upgrade step)', ($nb - $nb0) . ' new');
    $check(is_file($D . '/storage/updates/installed.json'), 'the installed file list is recorded');
    $check(!is_dir($D . '/storage/updates/work/' . $j['id']), 'temporary files removed');
    $p = $http('GET', '/admin/updates.php');
    $check(str_contains($p['body'], 'Your Ridhu CMS is up to date.') || !str_contains($p['body'], 'An updated version of Ridhu CMS is available.'), 'afterwards: no update offered');
});
$run('minor', static function () use ($publish, $rel, $freshCheck, $check, $update, $installed, $fingerprint, $dataKept, $table, $pdo, $homeOk) {
    $publish([$rel('1.3.0'), $rel('1.2.1')]);
    $r = $freshCheck();
    $check(($r['latest']['version'] ?? '') === '1.3.0' && ($r['latest']['kind'] ?? '') === 'minor', 'minor 1.3.0 offered (newest of two)', (string) ($r['latest']['version'] ?? ''));
    $before = $fingerprint();
    $j = $update('1.3.0');
    $check($j['status'] === 'completed', 'update completed', (string) ($j['error'] ?? ''));
    $check($installed() === '1.3.0', 'the code is 1.3.0');
    $check($table('upd_test_marker') && $pdo->query('SELECT note FROM upd_test_marker WHERE id = 1')->fetchColumn() === 'migrated', 'the new migration ran (table created, row written)');
    $m = $pdo->query("SELECT status, batch FROM schema_migrations WHERE migration = '202611260002_update_test_marker'")->fetch();
    $check(($m['status'] ?? '') === 'applied', 'schema_migrations records it', json_encode($m));
    $check(in_array('202611260002_update_test_marker', (array) ($j['report']['migrations']['applied'] ?? []), true), 'the update report lists the applied migration');
    $homeOk();
    $dataKept($before, $fingerprint());
});
$run('major', static function () use ($publish, $rel, $freshCheck, $check, $update, $installed, $api, $D, $pdo) {
    $publish([$rel('2.0.0'), $rel('1.3.0')]);
    $api('settings', ['auto_check' => '1', 'channel' => 'stable', 'hours' => '6', 'auto_install' => 'minor', 'notify' => '1']);
    $r = $freshCheck();
    $check(($r['latest']['kind'] ?? '') === 'major', 'major 2.0.0 offered as major', (string) ($r['latest']['kind'] ?? ''));
    $p = $GLOBALS['http']('GET', '/admin/updates.php');
    $check(str_contains($p['body'], 'This is a major version'), 'the page warns about a major version');
    // cron with "install minor automatically": a major version is never installed on its own
    $out = (string) shell_exec('cd ' . escapeshellarg($D) . ' && php -r ' . escapeshellarg('require "includes/bootstrap.php"; echo json_encode(App\Update\Checker::tick());'));
    $tick = json_decode($out, true);
    $check(is_array($tick) && $tick['installed'] === null && $installed() === '1.2.0', 'automatic installs skip a major version', $out);
    $j = $update('2.0.0');
    $check($j['status'] === 'completed' && $installed() === '2.0.0', 'manual update to 2.0.0 completed', (string) ($j['error'] ?? ''));
    $api('settings', ['auto_check' => '1', 'channel' => 'stable', 'hours' => '6', 'auto_install' => 'off', 'notify' => '1']);
});
$run('auto-minor', static function () use ($publish, $rel, $freshCheck, $check, $installed, $api, $D, $pdo) {
    $publish([$rel('1.3.0')]);
    $api('settings', ['auto_check' => '1', 'channel' => 'stable', 'hours' => '6', 'auto_install' => 'minor', 'notify' => '1']);
    $freshCheck();
    $out = (string) shell_exec('cd ' . escapeshellarg($D) . ' && php tools/cron.php 2>&1');
    $check($installed() === '1.3.0', 'cron installed the allowed minor release automatically', trim(implode(' | ', array_filter(explode("\n", $out), static fn ($l) => str_contains($l, 'update')))));
    $src = (string) $pdo->query('SELECT source FROM cms_updates ORDER BY id DESC LIMIT 1')->fetchColumn();
    $check($src === 'auto', 'history records it as automatic', $src);
});
$run('cron-runner', static function () use ($publish, $rel, $freshCheck, $check, $api, $wait, $installed, $pdo, $D, $lockState) {
    // a working command-line cron (a completed tick just now): the manual update waits for it and runs there, outside
    // the web server (no LiteSpeed signals or process limits), and a second start is refused while it waits
    $publish([$rel('1.2.1')]);
    $freshCheck();
    $pdo->exec("INSERT INTO cron_ticks (source, status, started_at, finished_at, seconds) VALUES ('cli', 'ok', NOW(), NOW(), 1.0)");
    $r = $api('start', ['version' => '1.2.1', 'confirm' => 'UPDATE']);
    $check(!empty($r['id']) && ($r['runner'] ?? '') === 'cron', 'with a working cron the update is handed to the scheduled task', json_encode($r));
    $id = (int) ($r['id'] ?? 0);
    $s = $api('status', ['id' => $id]);
    $check(($s['job']['status'] ?? '') === 'queued' && str_contains((string) ($s['job']['message'] ?? ''), 'scheduled task'), 'the page says it waits for the scheduled task', (string) ($s['job']['message'] ?? ''));
    $again = $api('start', ['version' => '1.2.1', 'confirm' => 'UPDATE']);
    $check(empty($again['id']) && ($again['_code'] ?? 0) === 409, 'a second start while it waits is refused', (string) ($again['error'] ?? ''));
    $out = (string) shell_exec('cd ' . escapeshellarg($D) . ' && php tools/cron.php 2>&1');
    $j = $wait($id, 60);
    $check($j['status'] === 'completed' && $installed() === '1.2.1', 'the scheduled task installed it', $j['status'] . ' ' . ($j['error'] ?? '') . ' | ' . trim(implode(' | ', array_filter(explode("\n", $out), static fn ($l) => str_contains($l, 'update')))));
    $check(str_contains((string) ($j['log'] ?? ''), 'Running in the scheduled task (command-line PHP'), 'the log says it ran on the command line');
    $check($lockState() === null && glob($D . '/storage/updates/work/*') === [], 'no lock and no work folder left behind');
});
$run('cron-fallback', static function () use ($publish, $rel, $freshCheck, $check, $api, $wait, $installed, $pdo) {
    // the cron looked healthy but did not take the job: after Updater::CRON_PICKUP s the Updates page's request runs it
    $publish([$rel('1.2.1')]);
    $freshCheck();
    $pdo->exec("INSERT INTO cron_ticks (source, status, started_at, finished_at, seconds) VALUES ('cli', 'ok', NOW(), NOW(), 1.0)");
    $r = $api('start', ['version' => '1.2.1', 'confirm' => 'UPDATE']);
    $id = (int) ($r['id'] ?? 0);
    $check($id > 0 && ($r['runner'] ?? '') === 'cron', 'handed to the scheduled task', json_encode($r));
    $s = $api('status', ['id' => $id]);
    $check(($s['job']['status'] ?? '') === 'queued', 'before the pick-up time the page does not take it over', (string) ($s['job']['status'] ?? ''));
    $pdo->exec('UPDATE cms_updates SET created_at = NOW() - INTERVAL 130 SECOND WHERE id = ' . $id);
    $j = $wait($id, 120);
    $check($j['status'] === 'completed' && $installed() === '1.2.1', 'the web request took the waiting update over and installed it', $j['status'] . ' ' . ($j['error'] ?? ''));
    $check(str_contains((string) ($j['log'] ?? ''), 'Running in the web server'), 'the log says the web server ran it');
    $check((int) $pdo->query("SELECT COUNT(*) FROM cms_updates WHERE id = $id AND status = 'completed'")->fetchColumn() === 1
        && (int) $pdo->query("SELECT COUNT(*) FROM cms_updates WHERE status IN ('queued','running')")->fetchColumn() === 0, 'it ran exactly once (no second runner, no job left open)');
});
$run('invalid-package', static function () use ($publish, $rel, $freshCheck, $check, $update, $fingerprint, $failedClean, $T) {
    $publish([$rel('1.2.3')]);
    $freshCheck();
    $before = $fingerprint();
    $j = $update('1.2.3');
    $failedClean($j, 'verify', $before, 'Unsafe entry');
    $check(!is_file(dirname($T) . '/evil-update-test.php') && !is_file($T . '/evil-update-test.php'), 'nothing was written outside the site');
    $publish([$rel('1.2.5')]);
    $freshCheck();
    $j = $update('1.2.5');
    $failedClean($j, 'verify', $before, 'never be shipped');
});
$run('checksum-mismatch', static function () use ($publish, $rel, $freshCheck, $update, $fingerprint, $failedClean) {
    $publish([$rel('1.2.4')]);
    $freshCheck();
    $before = $fingerprint();
    $failedClean($update('1.2.4'), 'verify', $before, 'checksum does not match');
});
$run('signature', static function () use ($publish, $rel, $freshCheck, $update, $fingerprint, $failedClean) {
    $publish([$rel('1.2.6')]);
    $freshCheck();
    $before = $fingerprint();
    $failedClean($update('1.2.6'), 'verify', $before, 'no valid signature');
    $publish([$rel('1.2.7')]);
    $freshCheck();
    $failedClean($update('1.2.7'), 'verify', $before, 'signature does not match');
});
$run('low-disk', static function () use ($publish, $rel, $freshCheck, $update, $fingerprint, $failedClean, $faults, $pdo, $check) {
    $publish([$rel('1.2.1')]);
    $freshCheck();
    $faults(['disk_free' => 5_000_000]);
    $before = $fingerprint();
    $failedClean($j = $update('1.2.1'), 'requirements', $before, 'free disk space');
    $check(empty($j['backup_id']), 'no backup was started');
    $faults([]);
});
$run('missing-extension', static function () use ($publish, $rel, $freshCheck, $update, $fingerprint, $failedClean, $faults, $check) {
    $publish([$rel('1.2.1')]);
    $faults(['missing_extension' => 'mbstring']);
    $r = $freshCheck();
    $check(empty($r['latest']['compat']['ok']) && str_contains(implode(' ', (array) ($r['latest']['compat']['problems'] ?? [])), 'mbstring'), 'the check shows the release cannot be installed here');
    $p = $GLOBALS['http']('GET', '/admin/updates.php');
    $check((bool) preg_match('#data-up-open disabled#', $p['body']), 'the Update now button is disabled');
    $before = $fingerprint();
    $failedClean($update('1.2.1'), 'requirements', $before, 'mbstring');
    $faults([]);
});
$run('permissions', static function () use ($publish, $rel, $freshCheck, $update, $fingerprint, $failedClean, $D) {
    $publish([$rel('1.2.1')]);
    $freshCheck();
    $before = $fingerprint();
    chmod($D . '/src/Update', 0555);
    $j = $update('1.2.1');
    chmod($D . '/src/Update', 0755);
    $failedClean($j, 'requirements', $before, 'src/Update/');
});
$run('backup-failure', static function () use ($publish, $rel, $freshCheck, $update, $fingerprint, $failedClean, $faults) {
    $publish([$rel('1.2.1')]);
    $freshCheck();
    $faults(['backup' => true]);
    $before = $fingerprint();
    $failedClean($update('1.2.1'), 'backup', $before, 'backup could not be created');
    $faults([]);
});
$run('download-interrupted', static function () use ($publish, $rel, $freshCheck, $update, $fingerprint, $failedClean, $F) {
    $publish([$rel('1.2.1')]);
    $freshCheck();
    file_put_contents($F . '/state/mode', 'truncate');
    $before = $fingerprint();
    $failedClean($update('1.2.1'), 'download', $before, 'download');
    file_put_contents($F . '/state/mode', 'ok');
});
$run('extract-failure', static function () use ($publish, $rel, $freshCheck, $update, $fingerprint, $failedClean, $faults) {
    $publish([$rel('1.2.1')]);
    $freshCheck();
    $faults(['extract' => true]);
    $before = $fingerprint();
    $failedClean($update('1.2.1'), 'extract', $before, 'Extraction failed');
    $faults([]);
});
$run('migration-failure', static function () use ($publish, $rel, $freshCheck, $update, $fingerprint, $failedClean, $check, $table, $pdo) {
    $publish([$rel('1.2.2')]);
    $freshCheck();
    $before = $fingerprint();
    $j = $update('1.2.2');
    $failedClean($j, 'migrate', $before, 'upd_x cannot be added');
    $check($j['status'] === 'rolled_back' && $j['rollback_status'] === 'ok' && $j['migration_status'] === 'reverted', 'rolled back: files and database restored', $j['status'] . ' / ' . $j['rollback_status'] . ' / ' . $j['migration_status']);
    $check(!$table('upd_fail_partial'), 'the half-applied migration\'s table is gone (database restored from the backup)');
    $check(!(bool) $pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE migration LIKE '%update_test_fails'")->fetchColumn(), 'schema_migrations as before');
    $check((int) $pdo->query('SELECT COUNT(*) FROM cms_updates WHERE id = ' . (int) $j['id'])->fetchColumn() === 1, 'the history keeps the failed attempt (cms_updates is not part of the restore)');
});
$run('apply-failure', static function () use ($publish, $rel, $freshCheck, $update, $fingerprint, $failedClean, $faults, $check) {
    $publish([$rel('1.2.1')]);
    $freshCheck();
    $faults(['apply' => true]);
    $before = $fingerprint();
    $j = $update('1.2.1');
    $failedClean($j, 'apply', $before, 'could not be written');
    $check($j['status'] === 'rolled_back' && $j['rollback_status'] === 'ok', 'files rolled back', $j['status']);
    $faults([]);
});
$run('verify-failure', static function () use ($publish, $rel, $freshCheck, $update, $fingerprint, $failedClean, $faults, $check) {
    $publish([$rel('1.3.0')]);
    $freshCheck();
    $faults(['verify' => true]);
    $before = $fingerprint();
    $j = $update('1.3.0');
    $failedClean($j, 'verify_install', $before, 'installation check failed');
    $check($j['migration_status'] === 'reverted' && !$GLOBALS['table']('upd_test_marker'), 'the migration was undone with the database restore');
    $faults([]);
});
$run('browser-disconnect', static function () use ($publish, $rel, $freshCheck, $check, $api, $wait, $installed, $http, &$csrf) {
    $publish([$rel('1.2.1')]);
    $freshCheck();
    // the browser sends "start" and goes away after 1 second (closed tab, lost network)
    $r = $http('POST', '/admin/updates-api.php', ['action' => 'start', 'version' => '1.2.1', 'confirm' => 'UPDATE'], ['timeout' => 1, 'headers' => ['X-CSRF: ' . $csrf]]);
    $id = (int) ($GLOBALS['pdo']->query("SELECT MAX(id) FROM cms_updates")->fetchColumn());
    $j = $wait($id);
    $check($j['status'] === 'completed' && $installed() === '1.2.1', 'the update finished on the server without the browser', 'job #' . $id . ' ' . $j['status']);
    // a reload of the page shows the result
    $p = $http('GET', '/admin/updates.php');
    $check(str_contains($p['body'], 'Ridhu CMS has been successfully updated!'), 'after a reload the page shows the result');
});
$run('concurrent', static function () use ($publish, $rel, $freshCheck, $check, $api, $wait, $installed, $http, &$csrf, $pdo) {
    $publish([$rel('1.2.1')]);
    $freshCheck();
    $mh = curl_multi_init();
    $hs = [];
    for ($i = 0; $i < 3; $i++) {
        $c = curl_init(App_SITE . '/admin/updates-api.php');
        curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query(['action' => 'start', 'version' => '1.2.1', 'confirm' => 'UPDATE']),
            CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => App_JAR, CURLOPT_HTTPHEADER => ['X-CSRF: ' . $csrf], CURLOPT_TIMEOUT => 600]);
        curl_multi_add_handle($mh, $c);
        $hs[] = $c;
    }
    do { curl_multi_exec($mh, $act); curl_multi_select($mh, 0.2); } while ($act > 0);
    $codes = array_map(static fn ($c) => (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE), $hs);
    sort($codes);
    $jobs = (int) $pdo->query("SELECT COUNT(*) FROM cms_updates WHERE to_version = '1.2.1'")->fetchColumn();
    $check($jobs === 1, 'three simultaneous "Update now" requests create one update', 'answers ' . implode(', ', $codes) . ', jobs ' . $jobs);
    $id = (int) $pdo->query("SELECT MAX(id) FROM cms_updates")->fetchColumn();
    $j = $wait($id);
    $check($j['status'] === 'completed' && $installed() === '1.2.1', 'that update completed', $j['status']);
    $r = $api('start', ['version' => '1.2.1', 'confirm' => 'UPDATE']);
    $check(empty($r['ok']), 'starting again after it is installed is refused', (string) ($r['error'] ?? ''));
});
$run('crash-recovery', static function () use ($publish, $rel, $freshCheck, $check, $api, $wait, $installed, $http, $faults, $lockState, $fingerprint, $appSame, $pdo) {
    $publish([$rel('1.3.0')]);
    $freshCheck();
    $faults(['kill_after_apply' => true]);
    $before = $fingerprint();
    $r = $api('start', ['version' => '1.3.0', 'confirm' => 'UPDATE']);
    $id = (int) ($r['id'] ?? 0);
    for ($i = 0; $i < 300 && !(($s = $lockState()) !== null && !empty($s['maintenance']) && $pdo->query("SELECT stage FROM cms_updates WHERE id = $id")->fetchColumn() === 'apply' && str_contains((string) $pdo->query("SELECT log FROM cms_updates WHERE id = $id")->fetchColumn(), 'Files installed')); $i++) { usleep(300000); }
    usleep(800000);
    $faults([]);
    $check($installed() === '1.3.0' && ($lockState()['kind'] ?? '') === 'update', 'the process died after installing the files (new code on disk, lock state left)', 'code ' . $installed());
    // the next visitor's request finds the interrupted update and rolls it back before answering
    $h = $http('GET', '/');
    $check($installed() === '1.2.0', 'the next request rolled the files back', 'code ' . $installed() . ', home HTTP ' . $h['code']);
    $u = $pdo->query("SELECT status, rollback_status, error FROM cms_updates WHERE id = $id")->fetch();
    $check(($u['status'] ?? '') === 'rolled_back' && str_contains((string) $u['error'], 'interrupted'), 'the history shows the interrupted update as rolled back', (string) ($u['status'] ?? ''));
    $check($lockState() === null, 'maintenance mode is off again');
    $appSame($before, $fingerprint());
    $h2 = $http('GET', '/');
    $check($h2['code'] === 200, 'the home page works');
});
$run('success-ui', static function () use ($publish, $rel, $freshCheck, $check, $api, $wait, $faults, $pdo, $http, $installed) {
    $publish([$rel('1.3.0')]);
    $freshCheck();
    $p = $http('GET', '/admin/updates.php');
    $check(str_contains($p['body'], 'An updated version of Ridhu CMS is available.') && str_contains($p['body'], 'Update now to 1.3.0'), 'page: update available, Update now button');
    $check(str_contains($p['body'], 'What&apos;s new in 1.3.0') || str_contains($p['body'], 'What&#039;s new in 1.3.0'), 'page: changelog from the release notes');
    $check(!str_contains($p['body'], "<script>alert('x')</script>"), 'raw HTML in the notes is not rendered');
    // maintenance mode while the files change: visitors get 503, the Updates page keeps working and shows the job
    $faults(['pause_after_apply' => 4]);
    $s = $api('start', ['version' => '1.3.0', 'confirm' => 'UPDATE']);
    $id = (int) ($s['id'] ?? 0);
    for ($i = 0; $i < 200 && !str_contains((string) $pdo->query("SELECT log FROM cms_updates WHERE id = $id")->fetchColumn(), 'Files installed'); $i++) { usleep(100000); }
    $home = $http('GET', '/');
    $check($home['code'] === 503 && str_contains($home['body'], '<html'), 'visitors see the 503 maintenance page while files change', 'HTTP ' . $home['code']);
    $up = $http('GET', '/admin/updates.php');
    $check($up['code'] === 200 && (bool) preg_match('#<section class="panel bk-progress" id="upProgress" aria-labelledby="upProgH" data-id="' . $id . '">#', $up['body']), 'a reload of the Updates page during the update shows its progress', 'HTTP ' . $up['code']);
    $faults([]);
    $j = $wait($id);
    $check($j['status'] === 'completed' && $installed() === '1.3.0', 'update completed', (string) ($j['error'] ?? ''));
    $check($http('GET', '/')['code'] === 200, 'the site answers again after the update');
    $p = $http('GET', '/admin/updates.php?job=' . $j['id']);
    foreach (['Ridhu CMS has been successfully updated!', '<dt>Previous version</dt><dd>1.2.0</dd>', '<dt>Current version</dt><dd>1.3.0</dd>', '<dt>Backup</dt><dd>Verified', '<dt>Database migrations</dt><dd>Successful', '<dt>Installation verification</dt><dd>Passed'] as $s) {
        $check(str_contains($p['body'], $s), 'page: ' . strip_tags($s));
    }
    $check((bool) preg_match('#1\.2\.0 → 1\.3\.0</a>#u', $p['body']), 'history lists 1.2.0 → 1.3.0');
});
$run('browser-ui', static function () use ($publish, $rel, $freshCheck, $check, $faults, $installed, $REPO, $SITE, $USER, $PASS) {
    if (!is_dir($REPO . '/tools/a11y/node_modules/puppeteer-core') || trim((string) shell_exec('command -v node')) === '') {
        echo "  skip (needs node and tools/a11y/node_modules)\n";
        return;
    }
    $publish([$rel('1.3.0')]);
    $freshCheck();
    $faults(['pause_after_apply' => 3]);
    exec('node ' . escapeshellarg($REPO . '/tools/a11y/updates-ui.mjs') . ' ' . escapeshellarg($SITE) . ' --yes --version=1.3.0 --user=' . escapeshellarg($USER) . ' --pass=' . escapeshellarg($PASS) . ' 2>&1', $out, $rc);
    $faults([]);
    foreach ($out as $l) {
        if (preg_match('/^(PASS|FAIL) (.*)$/', $l, $m)) { $check($m[1] === 'PASS', 'browser: ' . $m[2]); }
    }
    $check($rc === 0 && $installed() === '1.3.0', 'browser run finished, 1.3.0 installed through the page', 'exit ' . $rc);
});
$run('security', static function () use ($check, $http, $SITE, $API) {
    $r = $http('GET', '/admin/updates-api.php?internal=migrate', null, ['headers' => ['X-Ridhu-Restore-Check: guess']]);
    $check($r['code'] === 403, 'internal actions refuse a wrong token', 'HTTP ' . $r['code']);
    $r = $http('POST', '/admin/updates-api.php', ['action' => 'check'], ['headers' => []]);
    $check($r['code'] === 419, 'actions without the CSRF token are refused', 'HTTP ' . $r['code']);
    @unlink(App_JAR . '.anon');
    $c = curl_init($SITE . '/admin/updates-api.php');
    curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => 'action=status', CURLOPT_RETURNTRANSFER => true]);
    curl_exec($c);
    $check((int) curl_getinfo($c, CURLINFO_RESPONSE_CODE) === 401, 'not signed in: refused');
    $p = $http('GET', '/admin/updates.php');
    $check(!preg_match('#/tmp/ridhu|/home/#', $p['body']), 'the page shows no server paths');
    // the trust rules (in the copy's code, test mode on: the fake API is allowed, nothing else)
    $out = (string) shell_exec('cd ' . escapeshellarg(App_D) . ' && php -r ' . escapeshellarg('require "includes/bootstrap.php"; use App\Update\Config as C; echo json_encode([C::trustedUrl("https://objects.githubusercontent.com/x"), C::trustedUrl("http://github.com/x"), C::trustedUrl("https://evil.example/x"), C::trustedUrl("https://github.com.evil.example/x"), C::trustedUrl("' . $API . '/x")]);'));
    $check($out === '[true,false,false,false,true]', 'downloads only over HTTPS from GitHub hosts (and the test server in test mode)', $out);
});

// ====================================================================== run
define('App_FAKE', $F);
define('App_BADGE', '#href="updates\.php"[^>]*>\s*<i[^>]*></i><span class="sb-label">Updates</span><span class="sb-badge">#');
define('App_SITE', $SITE);
define('App_JAR', $jar);
define('App_D', $D);
$GLOBALS['http'] = $http;
$GLOBALS['pdo'] = $pdo;
$GLOBALS['table'] = $table;
function App_reset_attempt(): void
{
    $pdo = $GLOBALS['pdo'];
    $s = json_decode((string) $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'update_status'")->fetchColumn(), true) ?: [];
    $s['attempt_at'] = 0;
    $pdo->prepare("UPDATE settings SET setting_value = ? WHERE setting_key = 'update_status'")->execute([json_encode($s)]);
}
$n = 0;
foreach ($scenarios as $name => $fn) {
    if ($only !== [] && !in_array($name, $only, true)) { continue; }
    $scenario = $name;
    echo "\n[" . ++$n . ' ' . $name . "]\n";
    $reset();
    // no recent command-line cron tick: updates run in the web request unless a scenario sets one up (cron-runner)
    try { $pdo->exec('DELETE FROM cron_ticks'); } catch (Throwable) { }
    if (!$login()) { $check(false, 'sign in'); continue; }
    $t = microtime(true);
    try {
        $fn();
    } catch (Throwable $e) {
        $check(false, 'scenario crashed', $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    }
    printf("  (%.1f s)\n", microtime(true) - $t);
}
$log = (string) @file_get_contents($T . '/site-server.log');
preg_match_all('#PHP (Fatal error|Parse error|Warning|Deprecated)[^\n]*#', $log, $pm);
$scenario = 'server log';
echo "\n[server log]\n";
$check($pm[0] === [], 'no PHP errors or warnings in the site server log', implode(' | ', array_slice(array_unique($pm[0]), 0, 5)));
echo "\n" . ($fail === 0 ? 'PASSED' : 'FAILED') . ": $pass checks passed, $fail failed\n";
foreach ($failed as $f) { echo "  - $f\n"; }
exit($fail === 0 ? 0 : 1);
