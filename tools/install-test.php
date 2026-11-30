<?php

declare(strict_types=1);

/**
 * End-to-end test of the installation wizard over HTTP, against a copy of the site that has no configuration.
 *
 *   php tools/install-test.php http://127.0.0.1:8099 --root=/path/to/that/copy --db-host=127.0.0.1 --db-port=3306
 *       --db-user=root --db-pass=secret --db-name=ridhu_clean [--site-name="Example Studio"] [--admin=owner]
 *       [--admin-pass='Clean-Install-1!'] [--demo] [--nojs]   (--nojs: all stages in one form request, as without JavaScript)
 *
 * Checks: requirements page, server-side validation (database, website, administrator, weak passwords, demo
 * confirmation), CSRF, database errors without credentials in the page, "database missing" without creating it,
 * explicit creation, stage order, real stages and repeated stage requests, the completion page, the lock (a new
 * browser gets "Already installed", stage requests are refused, config/config.php is not rewritten), protection of
 * config files over HTTP, and that the administrator can sign in. Uses the database named by --db-name: it must not
 * exist yet or hold anything you need (the test creates it). Exit 1 on the first failure.
 */

$args = [];
foreach (array_slice($argv, 2) as $a) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/s', $a, $m)) { $args[$m[1]] = $m[2] ?? '1'; }
}
$base = rtrim((string) ($argv[1] ?? ''), '/');
$root = rtrim((string) ($args['root'] ?? ''), '/');
if ($base === '' || $root === '' || !is_file($root . '/install.php')) {
    fwrite(STDERR, "usage: php tools/install-test.php BASE_URL --root=SITE_COPY --db-host=… --db-port=… --db-user=… --db-pass=… --db-name=…\n");
    exit(2);
}
if (is_file($root . '/config/config.php') || is_file($root . '/config/install.lock') || is_file($root . '/config/config.local.php')) {
    fwrite(STDERR, "The site copy is already configured; use a fresh copy.\n");
    exit(2);
}
$db = ['host' => $args['db-host'] ?? '127.0.0.1', 'port' => $args['db-port'] ?? '3306', 'user' => $args['db-user'] ?? 'root', 'pass' => $args['db-pass'] ?? '', 'name' => $args['db-name'] ?? 'ridhu_install_test'];
$siteName = $args['site-name'] ?? 'Example Studio';
$adminUser = $args['admin'] ?? 'owner';
$adminPass = $args['admin-pass'] ?? 'Clean-Install-1!';
$demo = isset($args['demo']);
$nojs = isset($args['nojs']);

$pass = 0;
function ok(bool $c, string $what, string $detail = ''): void
{
    global $pass;
    if (!$c) {
        fwrite(STDERR, "FAIL: $what" . ($detail !== '' ? "\n      " . substr($detail, 0, 600) : '') . "\n");
        exit(1);
    }
    $pass++;
    echo "ok   $what\n";
}

/** A tiny browser: one cookie jar per instance. */
final class Browser
{
    private string $jar;
    public int $code = 0;
    public string $location = '';
    public function __construct(private string $base) { $this->jar = tempnam(sys_get_temp_dir(), 'inst'); }
    public function __destruct() { @unlink($this->jar); }
    public function req(string $path, ?array $post = null, array $headers = []): string
    {
        $c = curl_init($this->base . $path);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 120, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $headers]);
        if ($post !== null) { curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post)); }
        $raw = (string) curl_exec($c);
        $this->code = (int) curl_getinfo($c, CURLINFO_HTTP_CODE);
        $hs = (int) curl_getinfo($c, CURLINFO_HEADER_SIZE);
        $head = substr($raw, 0, $hs);
        $this->location = preg_match('/^Location:\s*(\S+)/mi', $head, $m) ? $m[1] : '';
        return substr($raw, $hs);
    }
    public function follow(string $path, ?array $post = null): string
    {
        $body = $this->req($path, $post);
        for ($i = 0; $i < 5 && $this->location !== ''; $i++) {
            $body = $this->req('/' . ltrim(preg_replace('#^https?://[^/]+#', '', $this->location), '/'));
        }
        return $body;
    }
    public static function csrf(string $html): string
    {
        return preg_match('/name="_csrf" value="([^"]+)"/', $html, $m) ? html_entity_decode($m[1]) : '';
    }
}

$b = new Browser($base);
$dbPost = static fn (array $over = []): array => $over + ['db_host' => $db['host'], 'db_port' => $db['port'], 'db_name' => $db['name'], 'db_user' => $db['user'], 'db_pass' => $db['pass']];

// ---- 1. requirements
$h = $b->follow('/install.php');
ok($b->code === 200 && str_contains($h, 'Check your server'), 'step 1 shows the server requirements');
ok(str_contains($h, 'status-row') && preg_match('/<strong>(\d+)<\/strong> failed/', $h, $m) === 1, 'requirements are listed with a pass / warning / fail tally');
ok(($m[1] ?? '') === '0', 'no requirement fails on this server', $m[0] ?? '');
ok(!str_contains($h, $root), 'no server path in the requirements page');
$t = Browser::csrf($h);
ok($t !== '', 'the form carries a CSRF token');
$b->req('/install.php', ['action' => 'requirements', '_csrf' => 'wrong']);
ok($b->location === '', 'a wrong CSRF token is refused');
$b->req('/install.php?step=4');
ok(str_contains($b->location, 'step=1'), 'steps that are not reached yet redirect back');
$h = $b->follow('/install.php', ['action' => 'requirements', '_csrf' => $t]);
ok(str_contains($h, 'Connect the database'), 'continue to step 2');

// ---- 2. database
$h = $b->follow('/install.php', $dbPost(['action' => 'db_save', '_csrf' => $t, 'db_name' => 'bad name;', 'db_host' => 'http://x']));
ok(str_contains($h, 'Use up to 64 letters') && str_contains($h, 'host name or IP address only'), 'invalid database fields are rejected on the server');
$wrong = 'Wrong-Pass-' . bin2hex(random_bytes(3));
$h = $b->follow('/install.php', $dbPost(['action' => 'db_test', '_csrf' => $t, 'db_pass' => $wrong]));
ok(str_contains($h, 'Connection failed') && str_contains($h, 'rejected the username or password'), 'a wrong password gives a clear message');
ok(!str_contains($h, $wrong) && !str_contains($h, 'SQLSTATE') && !str_contains($h, 'Access denied for user'), 'the page never shows the password or the raw driver error');
$h = $b->follow('/install.php', $dbPost(['action' => 'db_test', '_csrf' => $t]));
ok(str_contains($h, 'does not exist') && !str_contains($h, 'Connection successful'), 'a missing database is reported, not created silently');
$pdo = new PDO(sprintf('mysql:host=%s;port=%d', $db['host'], (int) $db['port']), $db['user'], $db['pass']);
ok($pdo->query('SHOW DATABASES LIKE ' . $pdo->quote($db['name']))->fetchColumn() === false, 'the database was not created without permission');
ok($db['pass'] === '' || !str_contains($h, 'value="' . htmlspecialchars($db['pass']) . '"'), 'the database password is not written back into the form');
$h = $b->follow('/install.php', $dbPost(['action' => 'db_test', '_csrf' => $t, 'create_db' => '1']));
ok(str_contains($h, 'Connection successful') && str_contains($h, 'The database was created'), 'the database is created only when that option is ticked');
// a database that already holds CMS tables is inspected, and nothing continues until a way of continuing was chosen
$pdo->exec('CREATE TABLE `' . str_replace('`', '', $db['name']) . '`.`users` (id INT)');
$pdo->exec('CREATE TABLE `' . str_replace('`', '', $db['name']) . '`.`other_app_orders` (id INT)');
$h = $b->follow('/install.php', $dbPost(['action' => 'db_save', '_csrf' => $t, 'db_pass' => '', 'db_pass_keep' => '1']));
ok(str_contains($h, 'Interrupted installation') && str_contains($h, 'Choose how to continue') && str_contains($h, 'Resume installation') && str_contains($h, 'name="db_mode"'), 'existing CMS tables are detected and a recovery mode must be chosen');
ok(preg_match('/id="m-resume"[^>]*checked/', $h) === 1 && str_contains($h, 'tables of other applications (never touched)'), 'resume is the preselected default; unrelated tables are reported as untouched');
$h = $b->follow('/install.php', $dbPost(['action' => 'db_save', '_csrf' => $t, 'db_mode' => 'reset', 'replace_ok' => '1', 'replace_name' => 'nope']));
ok(str_contains($h, 'Type the database name exactly'), 'the destructive fresh installation needs the exact database name');
$h = $b->follow('/install.php', $dbPost(['action' => 'db_save', '_csrf' => $t, 'db_mode' => 'reset', 'replace_name' => $db['name']]));
ok(str_contains($h, 'Tick this box to replace'), 'the destructive fresh installation needs the confirmation box');
ok($pdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ' . $pdo->quote($db['name']) . " AND table_name IN ('users','other_app_orders')")->fetchColumn() == 2, 'nothing was dropped by those refused requests');
$pdo->exec('DROP TABLE `' . str_replace('`', '', $db['name']) . '`.`other_app_orders`');
$pdo->exec('DROP TABLE `' . str_replace('`', '', $db['name']) . '`.`users`');
$h = $b->follow('/install.php', $dbPost(['action' => 'db_save', '_csrf' => $t, 'db_pass' => '', 'db_pass_keep' => '1']));
ok(str_contains($h, 'Your website'), 'an empty database continues to step 3 (saved password kept)');

// ---- 3. website
$h = $b->follow('/install.php', ['action' => 'site_save', '_csrf' => $t, 'site_name' => '', 'site_url' => 'ftp://x', 'timezone' => 'Mars/Base', 'site_lang' => 'xx']);
ok(str_contains($h, 'Enter the name of your website') && str_contains($h, 'full address starting with https://') && str_contains($h, 'Choose a timezone') && str_contains($h, 'Choose a language'), 'website fields are validated on the server');
$h = $b->follow('/install.php', ['action' => 'site_save', '_csrf' => $t, 'site_name' => $siteName, 'site_url' => $base . '/', 'timezone' => 'Asia/Kolkata', 'site_lang' => 'en']);
ok(str_contains($h, 'Administrator account'), 'continue to step 4');

// ---- 4. administrator
$h = $b->follow('/install.php', ['action' => 'admin_save', '_csrf' => $t, 'admin_user' => 'a b', 'admin_email' => 'nope', 'admin_pass' => 'password1', 'admin_confirm' => 'password1']);
ok(str_contains($h, 'Use 3 to 80 letters') && str_contains($h, 'valid e-mail') && str_contains($h, 'too common'), 'weak passwords and invalid account details are rejected');
$h = $b->follow('/install.php', ['action' => 'admin_save', '_csrf' => $t, 'admin_user' => $adminUser, 'admin_email' => 'owner@example.com', 'admin_pass' => $adminUser . '-Strong-2026!', 'admin_confirm' => $adminUser . '-Strong-2026!']);
ok(str_contains($h, 'must not contain your username'), 'a password containing the username is rejected');
$h = $b->follow('/install.php', ['action' => 'admin_save', '_csrf' => $t, 'admin_user' => $adminUser, 'admin_email' => 'owner@example.com', 'admin_pass' => $adminPass, 'admin_confirm' => $adminPass . 'x']);
ok(str_contains($h, 'do not match'), 'the confirmation must match');
ok(!str_contains($h, htmlspecialchars($adminPass)), 'the administrator password is not written back into the page');
$h = $b->follow('/install.php', ['action' => 'admin_save', '_csrf' => $t, 'admin_user' => $adminUser, 'admin_email' => 'owner@example.com', 'admin_pass' => $adminPass, 'admin_confirm' => $adminPass]);
ok(str_contains($h, 'Options and review'), 'continue to step 5');
ok(preg_match('/id="o-demo"[^>]*>/', $h, $m) === 1 && !str_contains($m[0], 'checked'), 'demo content is off by default');

// ---- 5. options
$h = $b->follow('/install.php', ['action' => 'options_save', '_csrf' => $t, 'demo' => '1']);
ok(str_contains($h, 'Tick this box to confirm'), 'demo content needs a confirmation');
$opts = ['action' => 'options_save', '_csrf' => $t] + ($demo ? ['demo' => '1', 'demo_confirm' => '1'] : []);
$h = $b->follow('/install.php', $opts);
ok(str_contains($h, 'data-stage="validate"') && str_contains($h, 'data-stage="finalize"'), 'step 6 lists the six installation stages');

// ---- 6. stages (as the page's script sends them)
$stage = static function (string $s) use ($b, $t): array {
    $raw = $b->req('/install.php', ['action' => 'stage', 'stage' => $s, '_csrf' => $t], ['Accept: application/json']);
    return json_decode($raw, true) ?: ['ok' => false, 'message' => 'not JSON: ' . substr($raw, 0, 200)];
};
$r = $stage('schema');
ok($r['ok'] === false && str_contains($r['message'], 'has to finish first'), 'stages run in order only');
if ($nojs) {
    $b->req('/install.php', ['action' => 'install', '_csrf' => $t]);
    ok(str_contains($b->location, 'step=7'), 'one form request runs every stage (no JavaScript)', $b->location);
    ok(is_file($root . '/config/config.php') && is_file($root . '/config/install.lock'), 'config/config.php and the lock written');
} else {
    foreach (['validate', 'connect', 'schema', 'admin', 'config'] as $s) {
        $r = $stage($s);
        ok($r['ok'] === true, "stage $s: " . ($r['message'] ?? ''), json_encode($r));
    }
    $r = $stage('schema');
    ok($r['ok'] === true && str_contains((string) json_encode($r), 'tables created'), 'a repeated stage request does not run the stage again');
    ok(is_file($root . '/config/config.php') && !is_file($root . '/config/install.lock'), 'config/config.php written before the lock');
    $r = $stage('finalize');
    ok($r['ok'] === true && is_file($root . '/config/install.lock'), 'stage finalize: lock written and verified', json_encode($r));
}
ok((fileperms($root . '/config/config.php') & 0777) === 0640, 'config/config.php has mode 0640', decoct(fileperms($root . '/config/config.php') & 0777));
$cfgBefore = md5_file($root . '/config/config.php');

// ---- 7. done
$h = $b->follow('/install.php');
ok(str_contains($h, 'is ready') && str_contains($h, 'Installer locked') && str_contains($h, '/admin/login.php'), 'completion page with admin sign-in and lock status');
ok((strlen($db['pass']) < 6 || !str_contains($h, $db['pass'])) && !str_contains($h, $adminPass), 'no password on the completion page');

// ---- lock
$other = new Browser($base);
$h = $other->follow('/install.php');
ok(str_contains($h, 'Already installed') && !str_contains($h, 'Connect the database'), 'a new visitor sees "Already installed"');
$raw = $other->req('/install.php', ['action' => 'stage', 'stage' => 'schema', '_csrf' => Browser::csrf($h)], ['Accept: application/json']);
ok($other->code === 409 && str_contains($raw, 'already installed'), 'stage requests are refused after installation');
$other->follow('/install.php', ['action' => 'db_save', '_csrf' => Browser::csrf($h)] + $dbPost());
ok(md5_file($root . '/config/config.php') === $cfgBefore, 'config/config.php is never rewritten');
foreach (['/config/config.php', '/config/install.lock', '/database/install.sql', '/src/Installer.php', '/includes/auth-ui.php'] as $p) {
    $other->req($p);
    ok(in_array($other->code, [403, 404], true), "$p is not served (HTTP {$other->code})");
}

// ---- data + sign-in
$pdo->exec('USE `' . str_replace('`', '', $db['name']) . '`');
$row = $pdo->query("SELECT username, email, password_hash, status FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
ok($row['username'] === $adminUser && password_verify($adminPass, $row['password_hash']) && $row['status'] === 'active', 'administrator account stored with a bcrypt hash');
ok($pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'install_profile'")->fetchColumn() === ($demo ? 'demo' : 'clean'), 'install profile is ' . ($demo ? 'demo' : 'clean'));
if (!$demo) {   // the demo site brings its own name (applied by App\Upgrade on the first page view)
    ok($pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'site_name'")->fetchColumn() === $siteName, 'website name saved');
}
$u = new Browser($base);
$lh = $u->follow('/admin/login.php');
$u->req('/admin/login.php', ['_csrf' => Browser::csrf($lh), 'identifier' => $adminUser, 'password' => 'wrong-password']);
ok($u->code === 200 && $u->location === '', 'a wrong password does not sign in');
$u->req('/admin/login.php', ['_csrf' => Browser::csrf($lh), 'identifier' => $adminUser, 'password' => $adminPass]);
ok(str_contains($u->location, 'admin/index.php'), 'the new administrator can sign in');

echo "\n$pass checks passed\n";
