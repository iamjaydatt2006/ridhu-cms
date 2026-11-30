<?php

declare(strict_types=1);

/**
 * Web wizard test of the interrupted-installation path (the two errors "Saving configuration failed" and "The database
 * already contains 16 Ridhu CMS tables"), against a copy of the site without configuration.
 *
 *   php tools/install-resume-test.php http://127.0.0.1:8099 --root=/path/to/that/copy --db-host=… --db-port=… \
 *       --db-user=… --db-pass=… --db-name=EXISTING_EMPTY_TEST_DATABASE
 *
 * Flow (the exact failure seen on Hostinger with MariaDB 11.8): browser A installs until the 16 tables and the administrator
 * exist, then "Saving configuration" fails (config/ made read-only; skipped as root; CI also disables link(), the real
 * cause). Between the attempts a tag, a category and another application's table are added. Browser B is a NEW session (lost session / another device): it must find the 16 tables, offer
 * Resume by default, reuse the tables, keep the one administrator, and finish. Also: a stale second tab is refused.
 * Every table of the named (existing) database is dropped first. Exit 1 on the first failure.
 */

$args = [];
foreach (array_slice($argv, 2) as $a) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/s', $a, $m)) { $args[$m[1]] = $m[2] ?? '1'; }
}
$base = rtrim((string) ($argv[1] ?? ''), '/');
$root = rtrim((string) ($args['root'] ?? ''), '/');
if ($base === '' || $root === '' || !is_file($root . '/install.php')) {
    fwrite(STDERR, "usage: php tools/install-resume-test.php BASE_URL --root=SITE_COPY --db-…\n");
    exit(2);
}
if (is_file($root . '/config/config.php') || is_file($root . '/config/install.lock')) {
    fwrite(STDERR, "The site copy is already configured; use a fresh copy.\n");
    exit(2);
}
$db = ['host' => $args['db-host'] ?? '127.0.0.1', 'port' => $args['db-port'] ?? '3306', 'user' => $args['db-user'] ?? 'root', 'pass' => $args['db-pass'] ?? '', 'name' => $args['db-name'] ?? 'ridhu_resume_test'];
$adminPass = 'Resume-Install-1!';
$skipPerm = function_exists('posix_geteuid') && posix_geteuid() === 0;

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
        $this->location = preg_match('/^Location:\s*(\S+)/mi', substr($raw, 0, $hs), $m) ? $m[1] : '';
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
    /** @return array<string,mixed> */
    public function stage(string $s, string $t): array
    {
        $raw = $this->req('/install.php', ['action' => 'stage', 'stage' => $s, '_csrf' => $t], ['Accept: application/json']);
        return (json_decode($raw, true) ?: ['ok' => false, 'message' => 'not JSON: ' . substr($raw, 0, 200)]) + ['http' => $this->code];
    }
}

/** Steps 1 to 5 of the wizard; returns the CSRF token. */
function wizard(Browser $b, array $db, string $adminPass, string $base): string
{
    $h = $b->follow('/install.php');
    $t = Browser::csrf($h);
    $b->follow('/install.php', ['action' => 'requirements', '_csrf' => $t]);
    return $t;
}
function dbPost(array $db, array $over = []): array
{
    return $over + ['db_host' => $db['host'], 'db_port' => $db['port'], 'db_name' => $db['name'], 'db_user' => $db['user'], 'db_pass' => $db['pass']];
}
function site_admin(Browser $b, string $t, string $base, string $adminPass): void
{
    $b->follow('/install.php', ['action' => 'site_save', '_csrf' => $t, 'site_name' => 'Resume Test', 'site_url' => $base, 'timezone' => 'Asia/Kolkata', 'site_lang' => 'en']);
    $b->follow('/install.php', ['action' => 'admin_save', '_csrf' => $t, 'admin_user' => 'owner', 'admin_email' => 'owner@example.com', 'admin_pass' => $adminPass, 'admin_confirm' => $adminPass]);
    $h = $b->follow('/install.php', ['action' => 'options_save', '_csrf' => $t]);
    ok(str_contains($h, 'data-stage="config"'), 'the installation page is reached');
}

$pdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s', $db['host'], (int) $db['port'], $db['name']), $db['user'], $db['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $tbl) { $pdo->exec('DROP TABLE `' . $tbl . '`'); }
$pdo->exec('SET FOREIGN_KEY_CHECKS=1');

// ---- browser A: installs until the administrator exists
$A = new Browser($base);
$tA = wizard($A, $db, $adminPass, $base);
$h = $A->follow('/install.php', dbPost($db, ['action' => 'db_save', '_csrf' => $tA]));
ok(str_contains($h, 'Your website'), 'A: an empty database continues');
site_admin($A, $tA, $base, $adminPass);
foreach (['validate', 'connect', 'schema', 'admin'] as $s) {
    $r = $A->stage($s, $tA);
    ok($r['ok'] === true, "A: stage $s", json_encode($r));
}
$tables = (int) $pdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ' . $pdo->quote($db['name']))->fetchColumn();
ok($tables === 16, 'A: the original failure state: exactly 16 Ridhu CMS tables and the administrator', "tables: $tables");
$snapTables = static function () use ($pdo, $db): array {
    $t = $pdo->query('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ' . $pdo->quote($db['name']) . ' ORDER BY TABLE_NAME')->fetchAll(PDO::FETCH_COLUMN);
    return array_map('strval', $t);
};
$adminBefore = $pdo->query("SELECT id, username, email, created_at FROM users WHERE role = 'admin'")->fetchAll(PDO::FETCH_ASSOC);
ok(count($adminBefore) === 1 && $adminBefore[0]['username'] === 'owner', 'A: one administrator (owner)');
// content written by the site owner between the attempts, and a table of another application in the same database
$pdo->exec("INSERT INTO tags (name, slug) VALUES ('Kept tag', 'kept-tag')");
$pdo->exec("INSERT INTO categories (name, slug) VALUES ('Kept category', 'kept-category')");
$pdo->exec('CREATE TABLE other_app_orders (id INT PRIMARY KEY, note VARCHAR(40)) ENGINE=InnoDB');
$pdo->exec("INSERT INTO other_app_orders VALUES (1, 'belongs to another app'), (2, 'also')");
$rowsBefore = [];
foreach ($snapTables() as $t) {
    $rowsBefore[$t] = (int) $pdo->query('SELECT COUNT(*) FROM `' . $t . '`')->fetchColumn();
}
$otherBefore = $pdo->query('SELECT * FROM other_app_orders ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$tablesBefore = $snapTables();

if (!$skipPerm) {
    chmod($root . '/config', 0555);
    $r = $A->stage('config', $tA);
    ok($r['ok'] === false && $r['category'] === 'permissions' && $r['retry_safe'] === true && $r['manual'] === true && ($r['fix'] ?? '') !== '' && str_contains((string) $r['message'], 'config/'), 'A: "Saving configuration" fails with a specific, actionable permissions error', json_encode($r));
    ok(!str_contains(json_encode($r), $db['pass'] ?: "\0") && !str_contains(json_encode($r), $root), 'A: the error shows neither credentials nor server paths');
    $h = $A->follow('/install.php?step=6');
    ok(str_contains($h, 'Stopped at:') && str_contains($h, 'File permissions') && str_contains($h, 'Retrying is safe') && str_contains($h, 'Retry failed step'), 'A: the install page shows the failed stage, the category, the fix and that retrying is safe');
}

// ---- browser B: a new session (the earlier session is gone); step 1 itself refuses a read-only config/, so it is opened for the wizard
if (!$skipPerm) { chmod($root . '/config', 0755); }
$B = new Browser($base);
$tB = wizard($B, $db, $adminPass, $base);
$h = $B->follow('/install.php', dbPost($db, ['action' => 'db_save', '_csrf' => $tB]));
ok(str_contains($h, 'Interrupted installation') && str_contains($h, 'Choose how to continue'), 'B: the 16 existing tables are detected instead of "replacing them was not confirmed"');
ok(preg_match('/id="m-resume"[^>]*checked/', $h) === 1 && str_contains($h, 'Administrator: an account exists (owner)'), 'B: Resume is the default and the existing administrator is reported');
ok(preg_match('/name="replace_ok"[^>]*checked/', $h) === 0, 'B: the destructive option is not preselected');
$h = $B->follow('/install.php', dbPost($db, ['action' => 'db_save', '_csrf' => $tB, 'db_mode' => 'resume']));
ok(str_contains($h, 'Your website'), 'B: continuing with Resume goes on to the website step');
site_admin($B, $tB, $base, $adminPass);
if (!$skipPerm) { chmod($root . '/config', 0555); }
$r = $B->stage('validate', $tB);
if (!$skipPerm) {
    ok($r['ok'] === false && $r['category'] === 'permissions', 'B: while config/ is still read-only the first stage reports it (before touching the database)', json_encode($r));
    chmod($root . '/config', 0755);
    $r = $B->stage('validate', $tB);
}
ok($r['ok'] === true, 'B: validate', json_encode($r));
foreach (['connect', 'schema', 'admin', 'config', 'finalize'] as $s) {
    $r = $B->stage($s, $tB);
    ok($r['ok'] === true, "B: stage $s: " . substr((string) $r['message'], 0, 140), json_encode($r));
    if ($s === 'schema') {
        ok(str_contains($r['message'], 'already existed and were reused'), 'B: the existing tables were reused, not imported again');
    }
}
$pdo->exec('USE `' . $db['name'] . '`');
ok((int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn() === 1, 'B: still exactly one administrator');
$adminAfter = $pdo->query("SELECT id, username, email, created_at FROM users WHERE role = 'admin'")->fetchAll(PDO::FETCH_ASSOC);
ok($adminAfter === $adminBefore, 'B: it is the same administrator row (id, username, e-mail, creation time unchanged)', json_encode([$adminBefore, $adminAfter]));
$tablesAfter = $snapTables();
$core = array_values(array_intersect($tablesBefore, $tablesAfter));
ok($core === $tablesBefore, 'B: all original 16 tables (and the other application\'s table) are still there', json_encode(array_diff($tablesBefore, $tablesAfter)));
$lost = [];
foreach ($rowsBefore as $t => $n) {
    $now = (int) $pdo->query('SELECT COUNT(*) FROM `' . $t . '`')->fetchColumn();
    if ($now < $n || ($t !== 'settings' && $t !== 'users' && $now !== $n)) { $lost[$t] = [$n, $now]; }
}
ok($lost === [], 'B: no table lost or gained rows through the retry (settings may gain the progress record)', json_encode($lost));
ok((int) $pdo->query("SELECT COUNT(*) FROM tags WHERE slug = 'kept-tag'")->fetchColumn() === 1 && (int) $pdo->query("SELECT COUNT(*) FROM categories WHERE slug = 'kept-category'")->fetchColumn() === 1, 'B: records written between the attempts are intact');
ok($pdo->query('SELECT * FROM other_app_orders ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) === $otherBefore, 'B: the unrelated table is untouched');
$dupes = $pdo->query('SELECT LOWER(TABLE_NAME) n, COUNT(*) c FROM information_schema.TABLES WHERE TABLE_SCHEMA = ' . $pdo->quote($db['name']) . ' GROUP BY LOWER(TABLE_NAME) HAVING c > 1')->fetchAll();
ok($dupes === [] && !in_array(true, array_map(static fn ($t): bool => str_starts_with((string) $t, '_') || str_contains((string) $t, 'probe'), $tablesAfter), true), 'B: no duplicate, staging or probe tables were left behind');
$cfg = (static fn (string $f): mixed => include $f)($root . '/config/config.php');
$re = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $cfg['db']['host'], (int) $cfg['db']['port'], $cfg['db']['name']), $cfg['db']['user'], $cfg['db']['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
ok((int) $re->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn() === 1, 'B: the saved configuration reconnects to the same database');
$state = json_decode((string) $re->query("SELECT setting_value FROM settings WHERE setting_key = 'install_state'")->fetchColumn(), true);
ok(!empty($state['completed_at']) && !empty($state['stages']['config']['ok']) && !empty($state['stages']['finalize']['ok']), 'B: the installation state in the database says finished');
ok(is_file($root . '/config/config.php') && is_file($root . '/config/install.lock'), 'B: configuration saved and installation locked');
$h = $B->follow('/install.php');
ok(str_contains($h, 'is ready'), 'B: the completion page is shown');

// ---- the stale session is refused; a refresh does not reinstall
if (!$skipPerm) {
    $r = $A->stage('config', $tA);
    ok($r['ok'] === false && $r['http'] === 409, 'A: a stale tab cannot run stages after the installation finished', json_encode($r));
}
$u = new Browser($base);
$lh = $u->follow('/admin/login.php');
$u->req('/admin/login.php', ['_csrf' => Browser::csrf($lh), 'identifier' => 'owner', 'password' => $adminPass]);
ok(str_contains($u->location, 'admin/index.php'), 'the administrator can sign in with the password from the resumed installation');

echo "\n$pass checks passed\n";
