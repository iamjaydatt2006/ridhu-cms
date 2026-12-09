<?php

declare(strict_types=1);

/**
 * Move a Ridhu CMS database between MySQL and MariaDB (either direction), or back it up, from the command line.
 *
 *   php tools/db-migrate.php check   --src-config=config/config.php --dst-host=… --dst-name=… --dst-user=…
 *   php tools/db-migrate.php copy    --src-config=config/config.php --dst-… [--backup-dir=DIR] [--replace --confirm-db=NAME]
 *   php tools/db-migrate.php export  --src-… --file=dump.sql
 *   php tools/db-migrate.php import  --dst-… --file=dump.sql [--replace --confirm-db=NAME --backup-dir=DIR]
 *   php tools/db-migrate.php compare --src-… --dst-…
 *
 * Database details: --src-config / --dst-config=PATH (a Ridhu config.php: its 'db' array), or --src-host, --src-port,
 * --src-name, --src-user and the password in the environment (RIDHU_SRC_PASS / RIDHU_DST_PASS) or in a file
 * (--src-pass-file=PATH). --src-pass=… also works but is visible to other users of the server: avoid it.
 * Nothing prints a password. --json prints the report as JSON. --all includes tables of other applications. --skip-triggers migrates without triggers (listed in the report) when the destination account may not create them.
 *
 * The source is only read. The destination must hold none of the tables, or --replace with --confirm-db=<its name>
 * (a validated backup of exactly those tables is made first and restored if the migration fails verification).
 * Exit code 0 only when every check passed.
 */

$args = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z0-9-]+)(?:=(.*))?$/s', $a, $m)) { $args[$m[1]] = $m[2] ?? '1'; }
    elseif (!isset($args['_cmd'])) { $args['_cmd'] = $a; }
}
$cmd = (string) ($args['_cmd'] ?? '');
$root = dirname(__DIR__);
require $root . '/src/Infrastructure/Fs.php';
require $root . '/src/Infrastructure/Storage.php';
require $root . '/src/Installer.php';
require $root . '/src/InstallDb.php';
require $root . '/src/DbCompat.php';
require $root . '/src/DbMigrate.php';

use App\DbMigrate;

function fail(string $m, int $code = 2): never
{
    fwrite(STDERR, $m . "\n");
    exit($code);
}

/** @return array{host:string,port:int,name:string,user:string,pass:string} */
function db_args(array $args, string $p, string $envName): array
{
    if (isset($args["$p-config"])) {
        $c = is_file($args["$p-config"]) ? (static fn (string $f): mixed => include $f)($args["$p-config"]) : null;
        if (!is_array($c) || !is_array($c['db'] ?? null)) { fail("--$p-config: not a Ridhu config file."); }
        $d = $c['db'];
        return ['host' => (string) $d['host'], 'port' => (int) ($d['port'] ?? 3306), 'name' => (string) $d['name'], 'user' => (string) $d['user'], 'pass' => (string) ($d['pass'] ?? '')];
    }
    foreach (['host', 'name', 'user'] as $k) {
        if (!isset($args["$p-$k"])) { fail("Missing --$p-$k (or --$p-config)."); }
    }
    $pass = getenv($envName);
    if (isset($args["$p-pass-file"])) { $pass = rtrim((string) @file_get_contents($args["$p-pass-file"]), "\r\n"); }
    elseif (isset($args["$p-pass"])) { $pass = $args["$p-pass"]; }
    return ['host' => $args["$p-host"], 'port' => (int) ($args["$p-port"] ?? 3306), 'name' => $args["$p-name"], 'user' => $args["$p-user"], 'pass' => $pass === false ? '' : (string) $pass];
}

function show(array $r, bool $json): void
{
    unset($r['plan']['conflicts']);
    if ($json) {
        echo json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
        return;
    }
    foreach ($r['steps'] ?? [] as $s) { echo "  • $s\n"; }
    if (isset($r['tables']) && $r['tables'] !== []) {
        $bad = array_filter($r['tables'], static fn (array $t): bool => !$t['hash_ok'] || $t['rows_src'] !== $t['rows_dst']);
        echo '  • ' . count($r['tables']) . ' tables compared (row counts and content hashes): ' . (count($r['tables']) - count($bad)) . " identical\n";
    }
    foreach (array_slice((array) ($r['notes'] ?? []), 0, 30) as $n) { echo "  note: $n\n"; }
    foreach (array_slice((array) ($r['converted'] ?? []), 0, 30) as $n) { echo "  converted: $n\n"; }
    foreach ((array) ($r['failures'] ?? []) as $f) { echo "  FAILED: $f\n"; }
    if (!empty($r['rolled_back'])) { echo "  The destination was rolled back.\n"; }
    echo ($r['ok'] ? 'OK' : 'NOT SUCCESSFUL') . "\n";
}

$json = isset($args['json']);
$mig = new DbMigrate($root);
$opts = ['replace' => isset($args['replace']), 'confirm_db' => (string) ($args['confirm-db'] ?? ''), 'all' => isset($args['all']), 'skip_triggers' => isset($args['skip-triggers'])];
if (isset($args['backup-dir'])) { $opts['backup_dir'] = $args['backup-dir']; }
try {
    switch ($cmd) {
        case 'check':
            $p = $mig->plan(db_args($args, 'src', 'RIDHU_SRC_PASS'), db_args($args, 'dst', 'RIDHU_DST_PASS'), $opts['all'], $opts['skip_triggers']);
            show(['ok' => $p['ok'], 'steps' => ["{$p['source']['engine']} {$p['source']['number']} → {$p['destination']['engine']} {$p['destination']['number']}: {$p['tables']} tables"],
                'notes' => $p['notes'], 'failures' => array_merge($p['blocking'], $p['conflicts'] !== [] ? [count($p['conflicts']) . ' of the tables already exist in the destination (use --replace --confirm-db=NAME, or an empty database)'] : [])], $json);
            exit($p['ok'] && $p['conflicts'] === [] ? 0 : 1);
        case 'copy':
            $r = $mig->migrate(db_args($args, 'src', 'RIDHU_SRC_PASS'), db_args($args, 'dst', 'RIDHU_DST_PASS'), $opts + ['tick' => $json ? null : static function (string $t, int $i, int $n): void { fwrite(STDERR, "\r  exporting $i/$n    "); }]);
            if (!$json) { fwrite(STDERR, "\n"); }
            show($r, $json);
            exit($r['ok'] ? 0 : 1);
        case 'export':
            if (!isset($args['file'])) { fail('Missing --file.'); }
            $x = $mig->export(db_args($args, 'src', 'RIDHU_SRC_PASS'), (string) $args['file'], null, $opts['all']);
            show(['ok' => true, 'steps' => [count($x['tables']) . " tables, {$x['rows']} rows written to " . basename((string) $args['file']) . ' (sha256 ' . substr($x['sha256'], 0, 16) . '…)'],
                'notes' => $x['source_changed'] !== [] ? ['The source changed while it was read: ' . implode(', ', $x['source_changed'])] : []], $json);
            exit(0);
        case 'import':
            if (!isset($args['file'])) { fail('Missing --file.'); }
            $r = $mig->import(db_args($args, 'dst', 'RIDHU_DST_PASS'), (string) $args['file'], $opts);
            show($r + ['steps' => []], $json);
            exit($r['ok'] ? 0 : 1);
        case 'compare':
            $r = $mig->compare(db_args($args, 'src', 'RIDHU_SRC_PASS'), db_args($args, 'dst', 'RIDHU_DST_PASS'), $opts['all']);
            show($r, $json);
            exit($r['ok'] ? 0 : 1);
        default:
            fail("usage: php tools/db-migrate.php check|copy|export|import|compare [options] (see the comment at the top of this file)");
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Failed: ' . preg_replace("/for user '[^']*'@'[^']*'/i", 'for the database user', $e->getMessage()) . "\n");
    exit(1);
}
