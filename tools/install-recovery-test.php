<?php

declare(strict_types=1);

/**
 * Installer recovery scenarios, run against the installer classes (App\Installer, App\InstallDb, App\InstallConfig)
 * with a copy of the site that has no configuration.
 *
 *   php tools/install-recovery-test.php --root=/path/to/site-copy --db-host=127.0.0.1 --db-port=3306 --db-user=root \
 *       --db-pass=secret --db-name=ridhu_recovery_test
 *
 * Run it with `php -d disable_functions=link,symlink` to prove the configuration step needs neither (the cause of the
 * "An unexpected error stopped this step" failure on hosts that disable them).
 *
 * WARNING: every table of the named database is dropped before each scenario. Use a database that holds nothing you
 * need. The database must already exist. Exit 1 on the first failure.
 *
 * Scenarios: fresh install; failure of "Saving configuration" (unwritable folder, found before any table is created,
 * and found at the config stage); retry and resume after it with the tables and administrator kept; a new session
 * (lost state); no duplicate administrator; existing site with a lost configuration (data and credentials kept);
 * missing column (backup, repair, data kept); fresh installation (confirmation, backup, only CMS tables dropped,
 * unrelated tables kept); wrong credentials; existing/different configuration; concurrent step; finishing an
 * interrupted installation; request limit.
 */

$args = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/s', $a, $m)) { $args[$m[1]] = $m[2] ?? '1'; }
}
$root = rtrim((string) ($args['root'] ?? ''), '/');
if ($root === '' || !is_file($root . '/install.php')) {
    fwrite(STDERR, "usage: php tools/install-recovery-test.php --root=SITE_COPY --db-host=… --db-port=… --db-user=… --db-pass=… --db-name=…\n");
    exit(2);
}
$db = ['host' => $args['db-host'] ?? '127.0.0.1', 'port' => (int) ($args['db-port'] ?? 3306), 'user' => $args['db-user'] ?? 'root', 'pass' => $args['db-pass'] ?? '', 'name' => $args['db-name'] ?? 'ridhu_recovery_test'];

require $root . '/src/PasswordPolicy.php';
require $root . '/src/Infrastructure/Fs.php';
require $root . '/src/Installer.php';
require $root . '/src/DbCompat.php';
require $root . '/src/InstallDb.php';
require $root . '/src/InstallConfig.php';

use App\InstallConfig;
use App\InstallDb;
use App\Installer;

$pass = 0;
function ok(bool $c, string $what, string $detail = ''): void
{
    global $pass;
    if (!$c) {
        fwrite(STDERR, "FAIL: $what" . ($detail !== '' ? "\n      " . substr($detail, 0, 800) : '') . "\n");
        exit(1);
    }
    $pass++;
    echo "ok   $what\n";
}

$inst = new Installer($root);
$idb = new InstallDb($root);
$pdo = $inst->connect($db);
$cfgFile = $root . '/config/config.php';
$isRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;

/** Empty the test database and the installation files, as before a new scenario. */
function reset_env(): void
{
    global $pdo, $db, $root;
    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    foreach ($pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM) as $t) {
        $pdo->exec('DROP ' . (str_contains((string) $t[1], 'VIEW') ? 'VIEW' : 'TABLE') . ' `' . $t[0] . '`');
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
    @chmod($root . '/config', 0755);
    foreach (['config.php', 'install.lock', '.install-running'] as $f) { @unlink($root . '/config/' . $f); }
    foreach (glob($root . '/config/.config-*') ?: [] as $f) { @unlink($f); }
    foreach (glob($root . '/storage/install-backups/*') ?: [] as $f) { @unlink($f); }
    @rmdir($root . '/storage/install-backups');
}

/** A wizard session as install.php keeps it. */
function session(array $over = []): array
{
    global $db;
    return array_replace_recursive([
        'db' => $db,
        'site' => ['name' => 'Recovery Test', 'url' => 'https://example.test', 'timezone' => 'Asia/Kolkata', 'lang' => 'en'],
        'admin' => ['user' => 'owner', 'email' => 'owner@example.com', 'hash' => password_hash('Recovery-Test-1!', PASSWORD_BCRYPT)],
        'options' => ['demo' => false, 'create_db' => false, 'mode' => '', 'kind' => 'fresh', 'replace_confirmed' => false],
        'done' => [],
    ], $over);
}

/** Run the given stages like install.php does (in order, stopping at the first failure). */
function run(array $s, array $stages = ['validate', 'connect', 'schema', 'admin', 'config', 'finalize']): array
{
    global $inst;
    $last = ['ok' => true, 'message' => ''];
    foreach ($stages as $st) {
        $last = $inst->runStage($st, $s) + ['stage' => $st];
        $last['stage'] = $st;
        if (!$last['ok']) {
            return $last;
        }
    }
    return $last;
}

/** What step 2 stores in the session after inspecting the database. */
function choose(?string $mode = null): array
{
    global $inst, $db;
    $r = $inst->inspectDatabase($db);
    $rep = $r['report'];
    $m = $mode ?? $rep['default_mode'];
    return ['options' => ['mode' => $m, 'kind' => $rep['kind'], 'replace_confirmed' => $m === 'reset']];
}

$count = static fn (string $sql): int => (int) $pdo->query($sql)->fetchColumn();
$ridhuTables = static fn (): int => count($GLOBALS['idb']->inspect($GLOBALS['pdo'])['ridhu']);

// ---------------------------------------------------------------- the catalog comes from install.sql
$cat = $idb->catalog();
ok(count($cat) === 16 && isset($cat['users']['columns']['password_hash']) && isset($cat['articles']['keys']['slug']), 'the schema catalog is parsed from database/install.sql (16 tables, columns, indexes)');
ok(isset($idb->knownTables()['schema_migrations']) && count($idb->knownTables()) > 16 && !isset($idb->knownTables()['wp_posts']), 'CMS tables are recognised by name, other applications\' are not');

// ---------------------------------------------------------------- A. fresh empty database
reset_env();
$rep = $inst->inspectDatabase($db)['report'];
ok($rep['kind'] === 'fresh' && $rep['modes'] === ['fresh'] && $rep['ridhu'] === [], 'A: an empty database is detected as fresh');
$s = session(['options' => ['mode' => 'fresh']]);
$r = run($s);
ok($r['ok'], 'A: fresh installation completes (validate, connect, schema, admin, config, finalize)', json_encode($r));
ok($ridhuTables() >= 16 && is_file($cfgFile) && is_file($root . '/config/install.lock'), 'A: tables, config/config.php and the lock exist');
$cfg = InstallConfig::load($cfgFile);
ok($cfg !== null && $cfg['db']['name'] === $db['name'] && $cfg['app']['base_url'] === 'https://example.test' && $cfg['app']['timezone'] === 'Asia/Kolkata' && $cfg['app']['locale'] === 'en' && $cfg['app']['debug'] === false && ($cfg['cms']['name'] ?? '') === 'Ridhu CMS', 'A: the generated configuration has the structure of config.sample.php');
ok(is_file($root . '/config/.htaccess') && (fileperms($cfgFile) & 0007) === 0, 'A: config/ is denied to the web and config.php is not world-readable');
ok($count("SELECT COUNT(*) FROM users WHERE role='admin'") === 1 && $count("SELECT COUNT(*) FROM users WHERE username='owner' AND password_hash LIKE '\$2y\$%'") === 1, 'A: exactly one administrator, bcrypt hash');
$state = json_decode((string) $pdo->query("SELECT setting_value FROM settings WHERE setting_key='install_state'")->fetchColumn(), true);
ok(!empty($state['completed_at']) && !empty($state['stages']['schema']['ok']) && !empty($state['stages']['admin']['ok']) && !empty($state['stages']['config']['ok']) && !str_contains((string) json_encode($state), $db['pass'] ?: "\0"), 'A: progress is recorded in the database, without credentials');
$rep = $idb->inspect($pdo);
ok($rep['kind'] === 'existing' && $rep['completed'], 'A: the finished installation is detected as an existing, completed one');

// ---------------------------------------------------------------- B. unwritable config folder: found early, nothing half-installed
if (!$isRoot) {
    reset_env();
    chmod($root . '/config', 0555);
    $r = run(session(['options' => ['mode' => 'fresh']]));
    ok(!$r['ok'] && $r['stage'] === 'validate' && $r['category'] === 'permissions' && str_contains($r['message'], 'config/') && $r['retry_safe'] === true && $r['manual'] === true && $r['fix'] !== '', 'B: an unwritable config/ is reported at the first stage, with category, fix, retry-safe and manual-action flags', json_encode($r));
    ok($ridhuTables() === 0, 'B: no table was created by the run that could not save its configuration');
    ok(!str_contains(json_encode($r), $db['pass'] ?: "\0") && !str_contains(json_encode($r), $root), 'B: the diagnosis shows no password and no server path');

    // ---- C. the configuration step fails after the tables exist (a folder that became unwritable), then recovery
    reset_env();
    $s = session(['options' => ['mode' => 'fresh']]);
    $r = run($s, ['validate', 'connect', 'schema', 'admin']);
    ok($r['ok'], 'C: stages up to the administrator succeeded', json_encode($r));
    $adminId = $count("SELECT id FROM users WHERE username='owner'");
    $pdo->exec("INSERT INTO tags (name, slug) VALUES ('keep-me', 'keep-me')");
    chmod($root . '/config', 0555);
    $r = run($s, ['config']);
    ok(!$r['ok'] && $r['category'] === 'permissions' && $r['retry_safe'] && !is_file($cfgFile) && glob($root . '/config/.config-*') === [], 'C: "Saving configuration" fails with a specific permissions diagnosis and leaves no temporary file', json_encode($r));
    // the user comes back in a NEW session (nothing but the database remembers): the earlier error 2 situation
    $rep = $inst->inspectDatabase($db)['report'];
    ok($rep['kind'] === 'interrupted' && $rep['default_mode'] === 'resume' && $rep['present'] === 16 && $rep['admin']['ready'] && $rep['missing'] === [] && in_array('schema', $rep['stages'], true) && in_array('admin', $rep['stages'], true), 'C: the 16 tables are detected as an interrupted installation (resume is the default), with admin and completed stages', json_encode($rep['stages']));
    $r = run(session(choose()), ['validate']);
    ok(!$r['ok'] && $r['category'] === 'permissions', 'C: retrying while the folder is still unwritable gives the same clear diagnosis', json_encode($r));
    chmod($root . '/config', 0755);
    $s2 = session(choose());
    $r = run($s2, ['validate', 'connect']);
    ok($r['ok'] && str_contains($r['message'], 'Resume'), 'C: connect no longer refuses the existing tables (resume chosen)', json_encode($r));
    $r = $inst->runStage('schema', $s2);
    ok($r['ok'] && str_contains($r['message'], '16 of 16 core tables already existed and were reused') && !str_contains($r['message'], 'created '), 'C: the schema stage reuses the 16 tables and repeats no SQL for them', json_encode($r));
    $r = $inst->runStage('admin', $s2);
    ok($r['ok'] && $count("SELECT COUNT(*) FROM users WHERE role='admin'") === 1 && $count("SELECT id FROM users WHERE username='owner'") === $adminId, 'C: the administrator is updated in place, never duplicated', json_encode($r));
    $r = run($s2, ['config', 'finalize']);
    ok($r['ok'] && is_file($cfgFile) && is_file($root . '/config/install.lock'), 'C: resuming completes the configuration and finalization', json_encode($r));
    ok($count("SELECT COUNT(*) FROM tags WHERE slug='keep-me'") === 1, 'C: existing rows survived the resume');
} else {
    echo "skip B, C: running as root, folder permissions cannot be restricted\n";
}

// ---------------------------------------------------------------- D. repeated requests are idempotent
reset_env();
$s = session(['options' => ['mode' => 'fresh']]);
run($s, ['validate', 'connect', 'schema', 'admin']);
$pdo->exec("INSERT INTO tags (name, slug) VALUES ('keep-me', 'keep-me')");
$before = $count('SELECT COUNT(*) FROM users');
for ($i = 0; $i < 3; $i++) {
    $a = $inst->runStage('schema', $s);       // the same session replays the stage (its mode is still "fresh")
    $b = $inst->runStage('admin', $s);
    ok($a['ok'] && $b['ok'], "D: repeated schema/admin request #" . ($i + 1) . " succeeds", json_encode([$a, $b]));
}
ok($count("SELECT COUNT(*) FROM tags WHERE slug='keep-me'") === 1 && $count('SELECT COUNT(*) FROM users') === $before && $count("SELECT COUNT(*) FROM users WHERE role='admin'") === 1, 'D: repeated requests created no duplicate tables, rows or administrators and replaced nothing');
$r = run($s, ['config']);
$r2 = run($s, ['config']);
ok($r['ok'] && $r2['ok'] && str_contains($r2['message'], 'already saved'), 'D: saving the configuration twice keeps the first file', json_encode($r2));
ok(run($s, ['finalize'])['ok'], 'D: the installation is finalized');

// ---------------------------------------------------------------- E. existing production site whose config was lost
$pdo->exec("INSERT INTO articles (title, slug, content, author_id, category_id, status) SELECT 'Production article', 'prod-article', '<p>x</p>', (SELECT id FROM users LIMIT 1), (SELECT id FROM categories LIMIT 1), 'published'");
$pdo->exec("INSERT INTO users (name, email, username, password_hash, role, status) VALUES ('Editor', 'ed@example.com', 'editor1', '\$2y\$10\$abcdefghijklmnopqrstuuabcdefghijklmnopqrstuvwxyz0123456', 'editor', 'active')");
$hashBefore = (string) $pdo->query("SELECT password_hash FROM users WHERE role='admin'")->fetchColumn();
$totals = [$count('SELECT COUNT(*) FROM articles'), $count('SELECT COUNT(*) FROM users'), $count('SELECT COUNT(*) FROM tags'), $count('SELECT COUNT(*) FROM categories'), $count('SELECT COUNT(*) FROM settings')];
@unlink($cfgFile);
@unlink($root . '/config/install.lock');
$rep = $inst->inspectDatabase($db)['report'];
ok($rep['kind'] === 'existing' && $rep['has_content'] && $rep['modes'] === ['resume', 'reset'] && $rep['default_mode'] === 'resume', 'E: an existing site with content is detected as existing; resume is the default', json_encode($rep['kind']));
$s = session(choose() + ['admin' => ['user' => 'someone-else', 'email' => 'someone@example.com'], 'site' => ['name' => 'Name From The Form']]);
$r = run($s);
ok($r['ok'], 'E: missing configuration is recovered (resume)', json_encode($r));
ok($totals === [$count('SELECT COUNT(*) FROM articles'), $count('SELECT COUNT(*) FROM users'), $count('SELECT COUNT(*) FROM tags'), $count('SELECT COUNT(*) FROM categories'), $count('SELECT COUNT(*) FROM settings')], 'E: articles, users, tags, categories and settings are unchanged');
ok($totals[1] === $count('SELECT COUNT(*) FROM users') && $hashBefore === (string) $pdo->query("SELECT password_hash FROM users WHERE role='admin'")->fetchColumn() && $count("SELECT COUNT(*) FROM users WHERE username='someone-else'") === 0, 'E: existing accounts and passwords are untouched; no account was created from the form');
ok(is_file($cfgFile), 'E: config/config.php was recreated');
ok($count("SELECT COUNT(*) FROM settings WHERE setting_key='site_name' AND setting_value='Recovery Test'") === 1, 'E: the website name of the existing site was kept, not overwritten by the form');

// ---------------------------------------------------------------- F. missing column: incompatible, backup, repair, data kept
@unlink($cfgFile);
@unlink($root . '/config/install.lock');
$pdo->exec('ALTER TABLE tags DROP COLUMN slug');   // simulate an older or damaged schema (the unique key on it goes with it)
$pdo->exec('DROP TABLE comments');
$rep = $inst->inspectDatabase($db)['report'];
ok($rep['kind'] === 'incompatible' && in_array('comments', $rep['missing'], true) && ($rep['missing_columns']['tags'] ?? []) === ['slug'] && $rep['modes'] === ['repair', 'reset'], 'F: a missing table and a missing column are identified; only repair and fresh installation are offered', json_encode([$rep['kind'], $rep['missing'], $rep['missing_columns']]));
$r = run(session(choose('resume')), ['validate', 'connect', 'schema']);
ok(!$r['ok'] && $r['stage'] === 'connect', 'F: resume is not accepted for a database that needs repair', json_encode($r));
$s = session(choose('repair'));
$r = run($s, ['validate', 'connect', 'schema', 'admin', 'config', 'finalize']);
ok($r['ok'], 'F: repair completes the installation', json_encode($r));
$bk = glob($root . '/storage/install-backups/pre-install-*.sql') ?: [];
ok(count($bk) === 1 && str_contains((string) file_get_contents($bk[0]), 'CREATE TABLE `articles`') && str_contains((string) file_get_contents($bk[0]), 'Production article') && str_contains((string) file_get_contents($bk[0]), '-- End of backup'), 'F: a verified backup of the existing tables was written first');
ok(is_file($root . '/storage/install-backups/.htaccess') && (fileperms($bk[0]) & 0007) === 0, 'F: the backup folder is denied to the web and the file is not world-readable');
$rep = $inst->inspectDatabase($db)['report'];
ok($rep['missing'] === [] && $rep['missing_columns'] === [] && $rep['kind'] === 'existing', 'F: the schema is complete again', json_encode([$rep['missing'], $rep['missing_columns']]));
ok($count("SELECT COUNT(*) FROM articles WHERE slug='prod-article'") === 1 && $count("SELECT COUNT(*) FROM tags WHERE name='keep-me'") === 1, 'F: existing articles and tags were preserved by the repair');

// ---------------------------------------------------------------- G. fresh installation over an existing site (destructive, explicit)
$pdo->exec('CREATE TABLE other_app_orders (id INT PRIMARY KEY, note VARCHAR(20))');
$pdo->exec("INSERT INTO other_app_orders VALUES (1, 'not yours')");
@unlink($cfgFile);
@unlink($root . '/config/install.lock');
$c = choose('reset');
$c['options']['replace_confirmed'] = false;
$s = session($c);
$r = run($s, ['validate', 'connect']);
ok(!$r['ok'] && $r['category'] === 'confirmation', 'G: replacing the tables without confirmation is refused', json_encode($r));
ok($count('SELECT COUNT(*) FROM articles') === 1, 'G: nothing was dropped');
$s = session(choose('reset'));
$r = run($s);
ok($r['ok'], 'G: fresh installation with confirmation completes', json_encode($r));
ok($count('SELECT COUNT(*) FROM articles') === 0 && $count("SELECT COUNT(*) FROM users WHERE username='owner'") === 1, 'G: the CMS tables were recreated and hold the new administrator');
ok($count('SELECT COUNT(*) FROM other_app_orders') === 1 && (string) $pdo->query('SELECT note FROM other_app_orders')->fetchColumn() === 'not yours', 'G: an unrelated table is untouched');
$bk = glob($root . '/storage/install-backups/pre-install-*.sql') ?: [];
ok(count($bk) >= 2 && str_contains((string) file_get_contents(end($bk)), 'prod-article'), 'G: the replaced data is in a backup first');

// ---------------------------------------------------------------- H. credentials and existing configuration
reset_env();
$bad = $db;
$bad['pass'] = 'Wrong-Pass-' . bin2hex(random_bytes(3));
$r = $inst->inspectDatabase($bad);
ok(!$r['ok'] && str_contains($r['message'], 'rejected the username or password') && !str_contains($r['message'], $bad['pass']), 'H: wrong database credentials give a clear message without the password');
$s = session(['options' => ['mode' => 'fresh']]);
run($s, ['validate', 'connect', 'schema', 'admin', 'config']);
$other = $s;
$other['db']['name'] = $db['name'] . '_x';
$r = InstallConfig::save($root, $other['db'], $s['site']);
ok(!$r['ok'] && $r['category'] === 'existing_config', 'H: an existing configuration with other database settings is never overwritten', json_encode($r));
file_put_contents($cfgFile, "<?php\nthis is not php {{");
$r = InstallConfig::save($root, $s['db'], $s['site']);
ok(!$r['ok'] && $r['category'] === 'existing_config' && str_contains($r['fix'], 'config.php.broken'), 'H: a damaged configuration is reported with how to move it away, not overwritten');
@unlink($cfgFile);
$r = InstallConfig::save($root, ['port' => 99999] + $s['db'], $s['site']);
ok(!$r['ok'] && $r['category'] === 'validation', 'H: invalid configuration values are rejected before anything is written');
ok(InstallConfig::save($root, $s['db'], $s['site'])['ok'] && InstallConfig::load($cfgFile) !== null, 'H: a missing configuration file is recreated from the details');
ok(strlen(InstallConfig::render($s['db'], ['name' => "O'Brien \\ \"News\"", 'url' => 'https://example.test', 'timezone' => 'UTC', 'lang' => 'en'])) > 0
    && (static function () use ($s): bool {
        $f = sys_get_temp_dir() . '/cfg-' . bin2hex(random_bytes(4)) . '.php';
        $d = $s['db'];
        $d['pass'] = "p'a\"s\\s\$x{\n}";
        file_put_contents($f, InstallConfig::render($d, ['name' => "O'Brien \\ \"News\" \$x", 'url' => 'https://example.test', 'timezone' => 'UTC', 'lang' => 'en']));
        $c = include $f;
        @unlink($f);
        return $c['db']['pass'] === $d['pass'] && $c['app']['name'] === "O'Brien \\ \"News\" \$x";
    })(), 'H: quotes, backslashes and $ in the password or name survive the generated PHP');

// ---------------------------------------------------------------- I. a second request while a step runs
reset_env();
$s = session(['options' => ['mode' => 'fresh']]);
run($s, ['validate', 'connect']);
$holder = $inst->connect($db);
$lockName = 'ridhu-install:' . substr(md5($db['name']), 0, 16);
$holder->query("SELECT GET_LOCK('$lockName', 0)")->fetchColumn();
$r = $inst->runStage('schema', $s);
ok(!$r['ok'] && $r['category'] === 'concurrent' && $r['retry_safe'] && $ridhuTables() === 0, 'I: a step that is already running elsewhere is not repeated in parallel', json_encode($r));
$holder->query("SELECT RELEASE_LOCK('$lockName')")->fetchColumn();
ok($inst->runStage('schema', $s)['ok'], 'I: after it finished, the step runs');

// ---------------------------------------------------------------- J. finishing an interrupted installation (lost session after the configuration)
reset_env();
$s = session(['options' => ['mode' => 'fresh']]);
$r = run($s, ['validate', 'connect', 'schema', 'admin', 'config']);
ok($r['ok'] && is_file($cfgFile) && !is_file($root . '/config/install.lock'), 'J: configuration saved, finalization not done yet');
$u = $inst->unfinished();
ok($u !== null && in_array('config', $u['stages'], true), 'J: the installer recognises the unfinished installation from config/config.php and the database', json_encode($u));
$r = $inst->finishUnfinished();
ok($r['ok'] && is_file($root . '/config/install.lock') && $inst->unfinished() === null, 'J: it can be finished without any form data, and is closed afterwards', json_encode($r));
ok($inst->finishUnfinished()['ok'] === false, 'J: finishing again is refused (the installer stays closed)');
ok(preg_match('/^[0-9a-f]{64}$/', hash('sha256', 'x')) === 1 && $inst->throttle('t-' . bin2hex(random_bytes(3)), 2, 60), 'J: the request limiter allows the first requests');
$bucket = 'lim-' . bin2hex(random_bytes(3));
$inst->throttle($bucket, 2, 60); $inst->throttle($bucket, 2, 60);
ok($inst->throttle($bucket, 2, 60) === false, 'J: the request limiter refuses the third request in the window');

reset_env();
echo "\n$pass checks passed\n";
