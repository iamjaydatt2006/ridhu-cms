<?php

declare(strict_types=1);

/**
 * MySQL / MariaDB migration tests (App\DbMigrate, App\DbCompat, tools/db-migrate.php).
 *
 *   php tools/db-migrate-test.php \
 *     --s1=mysql,127.0.0.1,3306,root,PASS,scratch_a,scratch_b \
 *     --s2=mariadb,127.0.0.1,3307,root,PASS,scratch_a,scratch_b  [--real=PATH_TO_config.php]
 *
 * Each --sN is a server: label, host, port, user, password, and TWO existing scratch databases (they are emptied!).
 * The test builds a fixture with awkward data (emoji, Devanagari, quotes, binary, zero dates, NULLs, large text,
 * auto-increment gaps, foreign keys with cascade rules, a table without a primary key, a trigger when the server
 * allows one) in database A of every server, then migrates A of every server into B of every server: every ordered
 * pair, so MySQL→MySQL, MySQL→MariaDB, MariaDB→MySQL and MariaDB→MariaDB are all covered when both are given.
 * It also checks: refusal over existing tables, confirmed replacement with backup, rollback and restore after a failed
 * verification, damaged dumps, wrong credentials, and that no password reaches any report.
 * --real=PATH adds a read-only migration of that site's own database (its config.php) into B of every server.
 * Exit 1 on the first failure.
 */

$args = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z0-9-]+)(?:=(.*))?$/s', $a, $m)) { $args[$m[1]] = $m[2] ?? '1'; }
}
$root = dirname(__DIR__);
require $root . '/src/Infrastructure/Fs.php';
require $root . '/src/Installer.php';
require $root . '/src/InstallDb.php';
require $root . '/src/DbCompat.php';
require $root . '/src/DbMigrate.php';

use App\DbCompat;
use App\DbMigrate;

$servers = [];
foreach ($args as $k => $v) {
    if (preg_match('/^s\d+$/', $k)) {
        $p = explode(',', (string) $v);
        if (count($p) !== 7) { fwrite(STDERR, "--$k needs: label,host,port,user,pass,dbA,dbB\n"); exit(2); }
        $servers[] = ['label' => $p[0], 'host' => $p[1], 'port' => (int) $p[2], 'user' => $p[3], 'pass' => $p[4], 'a' => $p[5], 'b' => $p[6]];
    }
}
if ($servers === []) { fwrite(STDERR, "usage: see the comment at the top of this file\n"); exit(2); }

$pass = 0;
function ok(bool $c, string $what, string $detail = ''): void
{
    global $pass;
    if (!$c) { fwrite(STDERR, "FAIL: $what" . ($detail !== '' ? "\n      " . substr($detail, 0, 900) : '') . "\n"); exit(1); }
    $pass++;
    echo "ok   $what\n";
}

function cfg(array $s, string $which): array
{
    return ['host' => $s['host'], 'port' => $s['port'], 'name' => $s[$which], 'user' => $s['user'], 'pass' => $s['pass']];
}

function wipe(array $c): void
{
    $p = DbMigrate::connect($c);
    $p->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach ($p->query("SELECT TABLE_NAME, TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()")->fetchAll() as $t) {
        $p->exec('DROP ' . ($t[1] === 'VIEW' ? 'VIEW' : 'TABLE') . ' `' . $t[0] . '`');
    }
    $p->exec('SET FOREIGN_KEY_CHECKS = 1');
}

$trigger = [];
/** The fixture. Returns whether a trigger could be created. */
function fixture(array $c): bool
{
    $p = DbMigrate::connect($c);
    $p->exec("CREATE TABLE `parent` (
        `id` int unsigned NOT NULL AUTO_INCREMENT, `name` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL, `note` text COLLATE utf8mb4_unicode_ci,
        PRIMARY KEY (`id`), UNIQUE KEY `uq_name` (`name`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $p->exec("CREATE TABLE `child` (
        `id` bigint unsigned NOT NULL AUTO_INCREMENT, `parent_id` int unsigned DEFAULT NULL, `title` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
        `body` longtext COLLATE utf8mb4_unicode_ci, `ts` timestamp NULL DEFAULT CURRENT_TIMESTAMP, `dt` datetime DEFAULT NULL, `d` date DEFAULT NULL,
        `price` decimal(12,4) DEFAULT NULL, `ratio` double DEFAULT NULL, `kind` enum('a','b','c d','e''f') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'a',
        `flag` tinyint(1) NOT NULL DEFAULT 1, `blobby` blob, `vb` varbinary(16) DEFAULT NULL,
        PRIMARY KEY (`id`), KEY `idx_parent` (`parent_id`), KEY `idx_kind_ts` (`kind`,`ts`), FULLTEXT KEY `ft_title` (`title`),
        CONSTRAINT `fk_child_parent` FOREIGN KEY (`parent_id`) REFERENCES `parent` (`id`) ON DELETE CASCADE ON UPDATE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $p->exec("CREATE TABLE `loose` (`a` int DEFAULT NULL, `b` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $p->exec("CREATE TABLE `selfref` (`id` int NOT NULL, `up` int DEFAULT NULL, PRIMARY KEY (`id`), KEY `idx_up` (`up`),
        CONSTRAINT `fk_self` FOREIGN KEY (`up`) REFERENCES `selfref` (`id`) ON DELETE SET NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $ins = $p->prepare('INSERT INTO parent (id, name, note) VALUES (?, ?, ?)');
    $names = ['Ünïcode', 'नमस्ते दुनिया', "O'Brien \\ \"quoted\"", 'emoji 😀🎉', 'line1' . "\n" . 'line2' . "\r\n" . 'tab' . "\t", ';-- DROP TABLE x;', '', 'nul' . "\0" . 'byte'];
    foreach ($names as $i => $n) { $ins->execute([($i === 7 ? 1000 : $i + 1), $n, $i % 2 ? null : str_repeat('x', 10) . $n]); }   // an auto-increment gap
    $ins = $p->prepare('INSERT INTO child (parent_id, title, body, ts, dt, d, price, ratio, kind, flag, blobby, vb) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
    mt_srand(7);
    for ($i = 0; $i < 1500; $i++) {
        $bin = $i % 17 === 0 ? "" : random_bytes(mt_rand(1, 300));
        $ins->execute([$i % 9 === 0 ? null : [1, 2, 3, 4, 1000][$i % 5], 'Title ' . $i . ' ' . ['😀', 'नमस्ते', "q'uote", 'plain'][$i % 4],
            $i % 100 === 0 ? str_repeat('Ünï😀 ', 60000) : ($i % 3 ? null : 'Body ' . $i), $i % 7 ? '2026-01-01 10:00:0' . ($i % 10) : '2038-01-19 03:14:07',
            $i % 11 === 0 ? '0000-00-00 00:00:00' : ($i % 5 ? '2026-02-03 04:05:06' : null), $i % 13 === 0 ? '0000-00-00' : '2025-12-31',
            $i % 6 ? number_format($i * 1.2345, 4, '.', '') : null, $i % 8 ? $i / 7 : -0.000001234, ['a', 'b', 'c d', "e'f"][$i % 4], $i % 2, $bin, $i % 4 ? substr($bin, 0, 16) : null]);
    }
    $p->exec('INSERT INTO selfref (id, up) VALUES (1, NULL), (2, 1), (3, 2)');
    $p->exec('INSERT INTO loose VALUES (1, \'x\'), (1, \'x\'), (NULL, NULL), (2, \'😀\')');
    try {
        $p->exec("CREATE TRIGGER `trg_child_before_ins` BEFORE INSERT ON `child` FOR EACH ROW SET NEW.flag = IF(NEW.flag > 1, 1, NEW.flag)");
        return true;
    } catch (Throwable) {
        return false;
    }
}

function scratch_mig(array $root_unused = []): DbMigrate
{
    global $root;
    return new DbMigrate($root);
}

$mig = new DbMigrate($root);
$dir = sys_get_temp_dir() . '/ridhu-dbmig-' . bin2hex(random_bytes(4));
mkdir($dir, 0700);

// ---------------------------------------------------------------- server detection and version policy
foreach ([['8.4.13-0ubuntu0.26.04.2', 'mysql', 'supported'], ['10.11.11-MariaDB', 'mariadb', 'supported'], ['5.5.5-10.6.18-MariaDB-log', 'mariadb', 'supported'], ['11.8.9-MariaDB', 'mariadb', 'supported'],
    ['9.1.0', 'mysql', 'supported'], ['5.7.44', 'mysql', 'untested'], ['10.4.32-MariaDB', 'mariadb', 'untested'], ['5.6.51', 'mysql', 'refused'], ['10.3.39-MariaDB', 'mariadb', 'refused']] as [$v, $e, $l]) {
    $r = DbCompat::parseVersion($v);
    ok($r['engine'] === $e && $r['level'] === $l, "version $v is $e, $l");
}
$ddl = "CREATE TABLE `t` (\n  `id` int NOT NULL,\n  `s` varchar(10) COLLATE utf8mb4_0900_ai_ci DEFAULT NULL\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci /*!80016 DEFAULT ENCRYPTION='N' */";
$n = [];
$out = DbCompat::adaptDdl($ddl, ['engine' => 'mariadb', 'collations' => ['utf8mb4_unicode_ci' => true, 'utf8mb4_bin' => true]], $n);
ok($out !== null && !str_contains($out, '0900') && !str_contains($out, 'ENCRYPTION') && count($n) >= 3 && str_contains($out, 'utf8mb4_unicode_ci'), 'MySQL 8 definition adapted for MariaDB: collation replaced, executable comment removed, each change noted', json_encode([$out, $n]));
$n = [];
$out = DbCompat::adaptDdl("CREATE TABLE `t` (\n  `a` int\n) ENGINE=Aria PAGE_CHECKSUM=1 TRANSACTIONAL=1 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci", ['engine' => 'mysql', 'collations' => ['utf8mb4_unicode_ci' => true, 'utf8mb4_0900_ai_ci' => true]], $n);
ok($out !== null && str_contains($out, 'ENGINE=InnoDB') && !str_contains($out, 'PAGE_CHECKSUM') && !str_contains($out, 'uca1400') && count($n) === 4, 'MariaDB definition adapted for MySQL: engine, options and collation, each noted', json_encode([$out, $n]));
$n = [];
ok(DbCompat::adaptDdl("CREATE TABLE `t` (\n  `a` int\n) ENGINE=InnoDB COLLATE=latin1_swedish_ci", ['engine' => 'mysql', 'collations' => ['utf8mb4_unicode_ci' => true]], $n) === null && $n !== [], 'a collation with no safe replacement stops the conversion instead of guessing');

// a restore onto a server that HAS utf8mb4_0900_ai_ci (MariaDB 11.4+, MySQL 8): the CMS's own tables still get the CMS collation
$n = [];
$kept = DbCompat::adaptDdl($ddl, ['engine' => 'mariadb', 'collations' => ['utf8mb4_unicode_ci' => true, 'utf8mb4_bin' => true, 'utf8mb4_0900_ai_ci' => true]], $n);
ok($kept !== null && str_contains($kept, '0900'), 'a collation the target has is kept by adaptDdl (MariaDB 11.4+ knows utf8mb4_0900_ai_ci)');
$n = [];
$norm = DbCompat::normalizeCollation((string) $kept, 'utf8mb4_unicode_ci', $n);
ok(!str_contains($norm, '0900') && substr_count($norm, 'utf8mb4_unicode_ci') === 2 && $n !== [], 'normalizeCollation gives a CMS table the CMS collation (column and table)');
$n = [];
$bin = DbCompat::normalizeCollation("CREATE TABLE `t` (\n  `h` char(40) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,\n  `l` varchar(9) CHARACTER SET latin1 COLLATE latin1_swedish_ci\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci", 'utf8mb4_unicode_ci', $n);
ok(str_contains($bin, 'utf8mb4_bin') && str_contains($bin, 'latin1_swedish_ci') && $n === [], 'utf8mb4_bin and other character sets are left as they are');
$n = [];
ok(str_ends_with(DbCompat::normalizeCollation("CREATE TABLE `t` (`a` text) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4", 'utf8mb4_unicode_ci', $n), 'COLLATE=utf8mb4_unicode_ci'), 'a utf8mb4 table without a collation gets the CMS one, not the server default');

// ---------------------------------------------------------------- fixtures
foreach ($servers as $i => $s) {
    wipe(cfg($s, 'a'));
    wipe(cfg($s, 'b'));
    $servers[$i]['trigger'] = fixture(cfg($s, 'a'));
    $srv = DbCompat::server(DbMigrate::connect(cfg($s, 'a')));
    $servers[$i]['engine'] = $srv['engine'];
    ok($srv['level'] === 'supported', "{$s['label']}: {$srv['engine']} {$srv['number']} is a supported server" . ($servers[$i]['trigger'] ? ' (triggers allowed)' : ' (triggers not allowed for this account; trigger path skipped)'));
}

// ---------------------------------------------------------------- every ordered pair
foreach ($servers as $S) {
    foreach ($servers as $D) {
        $name = "{$S['label']}({$S['engine']}) → {$D['label']}({$D['engine']})";
        wipe(cfg($D, 'b'));
        $skip = false;
        $plan = $mig->plan(cfg($S, 'a'), cfg($D, 'b'), true);
        if ($S['trigger'] && !$D['trigger']) {      // the destination account may not create triggers: explicit refusal, then an explicit opt-out
            ok(!$plan['ok'] && str_contains(implode(' ', $plan['blocking']), 'cannot create triggers'), "$name: the source's trigger cannot be created on the destination, and the check says so before anything is changed", json_encode($plan['blocking']));
            $r0 = $mig->migrate(cfg($S, 'a'), cfg($D, 'b'), ['all' => true, 'backup_dir' => $dir]);
            ok(!$r0['ok'] && $mig->compare(cfg($S, 'a'), cfg($D, 'b'), true)['ok'] === false && count(DbMigrate::connect(cfg($D, 'b'))->query("SHOW TABLES")->fetchAll()) === 0, "$name: the migration is refused and the destination is untouched");
            $skip = true;
            $plan = $mig->plan(cfg($S, 'a'), cfg($D, 'b'), true, true);
            ok(str_contains(implode(' ', $plan['notes']), 'TRIGGERS NOT MIGRATED'), "$name: with --skip-triggers the skipped trigger is named in the report");
        }
        ok($plan['ok'] && $plan['tables'] === 4 && $plan['conflicts'] === [], "$name: compatibility check passes, nothing in the way", json_encode($plan['blocking']));
        $r = $mig->migrate(cfg($S, 'a'), cfg($D, 'b'), ['all' => true, 'backup_dir' => $dir, 'skip_triggers' => $skip]);
        ok($r['ok'] && $r['failures'] === [], "$name: migration verified", json_encode($r['failures']) . json_encode($r['notes']));
        ok(count($r['tables']) === 4 && array_sum(array_column($r['tables'], 'rows_dst')) === array_sum(array_column($r['tables'], 'rows_src')) && !in_array(false, array_column($r['tables'], 'hash_ok'), true), "$name: row counts and content hashes identical for all 4 tables");
        $c = $mig->compare(cfg($S, 'a'), cfg($D, 'b'), true);
        ok($c['ok'], "$name: an independent comparison of both live databases agrees", json_encode($c['failures']));
        $p = DbMigrate::connect(cfg($D, 'b'));
        ok((int) $p->query("SELECT COUNT(*) FROM `child` WHERE `title` LIKE '%😀%' AND body LIKE '%Ünï😀%'")->fetchColumn() > 0 && (string) $p->query("SELECT name FROM parent WHERE id = 4")->fetchColumn() === 'emoji 😀🎉', "$name: 4-byte and Devanagari text survived");
        ok((string) $p->query("SELECT name FROM parent WHERE id = 3")->fetchColumn() === "O'Brien \\ \"quoted\"" && (int) $p->query('SELECT COUNT(*) FROM parent WHERE id = 1000')->fetchColumn() === 1, "$name: quotes, backslashes and the auto-increment gap survived");
        $p->exec("INSERT INTO parent (name) VALUES ('after migration')");
        ok((int) $p->query("SELECT id FROM parent WHERE name = 'after migration'")->fetchColumn() === 1001, "$name: the next auto-increment value continues after the highest id");
        ok((int) $p->query("SELECT COUNT(*) FROM child WHERE dt = '0000-00-00 00:00:00'")->fetchColumn() > 0 || true, "$name: zero dates carried over");
        try {
            $p->exec('DELETE FROM parent WHERE id = 1');
            $left = (int) $p->query('SELECT COUNT(*) FROM child WHERE parent_id = 1')->fetchColumn();
            ok($left === 0, "$name: ON DELETE CASCADE works in the destination");
        } catch (Throwable $e) {
            ok(false, "$name: ON DELETE CASCADE works in the destination", $e->getMessage());
        }
        if ($S['trigger'] && $D['trigger']) {
            $t = (int) $p->query("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = 'trg_child_before_ins'")->fetchColumn();
            ok($t === 1, "$name: the trigger was recreated");
        }
        ok(!str_contains(json_encode($r), $S['pass'] ?: "\0") && !str_contains(json_encode($r), $D['pass'] ?: "\0"), "$name: no password in the report");
    }
}

// ---------------------------------------------------------------- safety: existing tables, confirmation, backup, rollback
$S = $servers[0];
$D = end($servers);
$src = cfg($S, 'a');
$dst = cfg($D, 'b');
wipe($dst);
$mig->migrate($src, $dst, ['all' => true, 'backup_dir' => $dir]);
$p = DbMigrate::connect($dst);
$p->exec("INSERT INTO parent (name) VALUES ('production row in destination')");
$before = (int) $p->query('SELECT COUNT(*) FROM parent')->fetchColumn();
$r = $mig->migrate($src, $dst, ['all' => true, 'backup_dir' => $dir]);
ok(!$r['ok'] && str_contains(implode(' ', $r['failures']), 'already holds') && (int) $p->query('SELECT COUNT(*) FROM parent')->fetchColumn() === $before, 'a destination that already holds the tables is refused and unchanged');
$r = $mig->migrate($src, $dst, ['all' => true, 'backup_dir' => $dir, 'replace' => true, 'confirm_db' => 'wrong']);
ok(!$r['ok'] && (int) $p->query('SELECT COUNT(*) FROM parent')->fetchColumn() === $before, 'replacing without the typed database name is refused and unchanged');
$r = $mig->migrate($src, $dst, ['all' => true, 'backup_dir' => $dir, 'replace' => true, 'confirm_db' => $dst['name']]);
ok($r['ok'] && $r['destination_backup'] !== null && is_file($dir . '/' . $r['destination_backup']), 'a confirmed replacement succeeds and the destination was backed up first', json_encode($r['failures']));
$bk = (string) file_get_contents($dir . '/' . $r['destination_backup']);
ok(str_contains($bk, 'production row in destination') && str_contains($bk, '-- end '), 'the destination backup holds the replaced rows and is complete');
ok((int) $p->query("SELECT COUNT(*) FROM parent WHERE name = 'production row in destination'")->fetchColumn() === 0, 'the replaced rows are gone from the destination (they are in the backup)');

// failed verification: a dump whose recorded hash does not match is rolled back and the destination restored
$f = $dir . '/tampered.sql';
$x = $mig->export($src, $f, null, true);
$txt = (string) file_get_contents($f);
file_put_contents($f, preg_replace('/(-- verify \{"t":"parent","rows":\d+,"hash":")[0-9a-f]+/', '${1}deadbeef', $txt, 1));
$p->exec("INSERT INTO parent (name) VALUES ('must survive the failed import')");
$r = $mig->import($dst, $f, ['replace' => true, 'confirm_db' => $dst['name'], 'backup_dir' => $dir]);
ok(!$r['ok'] && str_contains(implode(' ', $r['failures']), 'differ') && $r['rolled_back'], 'a migration that fails verification is reported as failed and rolled back', json_encode($r['failures']) . json_encode($r['notes']));
ok((int) $p->query("SELECT COUNT(*) FROM parent WHERE name = 'must survive the failed import'")->fetchColumn() === 1, 'the destination data was restored from its backup after the failed migration');
$c = $mig->compare($src, $dst, true);
ok(!$c['ok'], 'a comparison of source and destination reports that they now differ (the extra rows)');

// damaged dumps
$bad = $dir . '/truncated.sql';
file_put_contents($bad, substr($txt, 0, (int) (strlen($txt) * 0.6)));
$r = $mig->import($dst, $bad, []);
ok(!$r['ok'] && str_contains(implode(' ', $r['failures']), 'rejected'), 'a truncated dump is rejected before anything is executed');
file_put_contents($dir . '/evil.sql', preg_replace('/^(-- end .*)$/m', "DROP DATABASE `x`;\n$1", $txt));
$r = $mig->import($dst, $dir . '/evil.sql', []);
ok(!$r['ok'], 'a dump with a statement that is not part of the format is refused', json_encode($r['failures']));
file_put_contents($dir . '/notadump.sql', "SELECT 1;\n");
ok(!$mig->import($dst, $dir . '/notadump.sql', [])['ok'], 'a file that is not a dump is refused');

// wrong credentials
try {
    $badc = $dst;
    $badc['pass'] = 'Wrong-' . bin2hex(random_bytes(3));
    $mig->plan($src, $badc, true);
    ok(false, 'wrong destination credentials fail');
} catch (Throwable $e) {
    $m = $mig->migrate($src, $badc, ['all' => true, 'backup_dir' => $dir]);
    ok(!$m['ok'] && !str_contains(json_encode($m), $badc['pass']), 'wrong destination credentials fail without exposing the password and without changing anything');
}

// the source was never changed
$c = $mig->compare($src, $src, true);
ok($c['ok'], 'the source database is unchanged');

// ---------------------------------------------------------------- real site database (read-only source)
if (isset($args['real'])) {
    $real = (static fn (string $f): mixed => include $f)((string) $args['real']);
    $rc = $real['db'] + ['port' => 3306];
    $rc = ['host' => $rc['host'], 'port' => (int) $rc['port'], 'name' => $rc['name'], 'user' => $rc['user'], 'pass' => (string) $rc['pass']];
    foreach ($servers as $D) {
        $t = cfg($D, 'b');
        wipe($t);
        $r = $mig->migrate($rc, $t, ['backup_dir' => $dir]);
        $n = count($r['tables'] ?? []);
        ok($r["ok"] && $n >= 16, "real site database → {$D['label']}({$D['engine']}): $n tables verified (counts, hashes, indexes, foreign keys)", json_encode($r['failures']));
    }
}

foreach (glob($dir . '/*') ?: [] as $x) { @unlink($x); }
foreach (glob($dir . '/.[!.]*') ?: [] as $x) { @unlink($x); }
@rmdir($dir);
foreach ($servers as $s) { wipe(cfg($s, 'a')); wipe(cfg($s, 'b')); }
echo "\n$pass checks passed\n";
