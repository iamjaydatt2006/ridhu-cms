<?php

declare(strict_types=1);

/**
 * Collations of this site's database: report, and (only when asked, after a verified backup) convert the Ridhu CMS
 * tables that use another collation to utf8mb4_unicode_ci.
 *
 *   php tools/db-collation.php                       report (changes nothing)
 *   php tools/db-collation.php --json                the report as JSON
 *   php tools/db-collation.php --fix --backup=ID     convert the listed tables, after checking backup #ID
 *
 * Why: a comparison between two columns of different collations (a JOIN, an IN (subquery)) fails with error 1267
 * "Illegal mix of collations". Tables created by hand, by an older tool or by importing a dump without its COLLATE
 * clauses take the server's default (utf8mb4_general_ci on many hosts, utf8mb4_uca1400_ai_ci on MariaDB 11.4+).
 *
 * --fix requires backup #ID to be a completed backup of the database, verified, and made in the last 24 hours
 * (Admin → System → Backup & Restore, or php tools/backup.php create --scope=database). Each table is converted with
 * one ALTER TABLE … CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci: rows, indexes, unique keys, foreign
 * keys, column types and NULL / default settings are kept (utf8mb4 to utf8mb4 does not change any text type). InnoDB
 * applies each ALTER completely or not at all; if a unique key would become a duplicate under the new collation (two
 * values that the old one told apart), that table is left unchanged and named in the report. Other applications'
 * tables are never touched. To undo: restore backup #ID (Backup & Restore → Restore, database only).
 * Exit code: 0 = consistent (or converted), 1 = differences remain or a step failed, 2 = wrong usage.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('NO_SESSION', true);
require dirname(__DIR__) . '/includes/bootstrap.php';

use App\Backup\Catalog;
use App\Backup\Manager;
use App\Database;
use App\DbCompat;

$o = getopt('', ['fix', 'backup:', 'json']);
$pdo = Database::pdo();
$report = static fn (): array => DbCompat::collationReport($pdo, Catalog::tables(), Database::COLLATION);
$r = $report();

$tablesToFix = array_values(array_unique(array_merge(array_column($r['tables'], 0), array_column($r['columns'], 0))));
sort($tablesToFix);

if (isset($o['json']) && !isset($o['fix'])) {
    echo json_encode($r + ['tables_to_convert' => $tablesToFix], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
    exit($r['ok'] ? 0 : 1);
}

$c = $r['connection'];
echo "Session: client {$c['client']}, connection {$c['collation']}, results {$c['results']}; database default {$r['database']}\n";
echo 'Parameter vs literal comparison: ' . ($r['param_probe'] === 'ok' ? 'ok' : 'FAILS: ' . $r['param_probe']) . "\n";
if ($tablesToFix === []) {
    echo 'Every Ridhu CMS table and text column uses ' . $r['collation'] . ".\n";
    exit($r['ok'] ? 0 : 1);
}
echo count($r['tables']) . ' tables and ' . count($r['columns']) . ' text columns use another collation than ' . $r['collation'] . ":\n";
foreach ($r['tables'] as [$t, $coll]) { echo "  table  $t: $coll\n"; }
foreach ($r['columns'] as [$t, $col, $coll]) { echo "  column $t.$col: $coll\n"; }

if (!isset($o['fix'])) {
    echo "\nNothing was changed. To convert these " . count($tablesToFix) . " tables: make a database backup (Backup & Restore), then\n"
        . "  php tools/db-collation.php --fix --backup=<its number>\n";
    exit(1);
}

// ---- the backup must exist, contain the database, be verified and recent
$id = (int) ($o['backup'] ?? 0);
$b = $id > 0 ? Manager::find($id) : null;
$why = $id > 0 ? Manager::unusableForDatabaseChange($b) : 'give --backup=ID';
if ($why !== '') {
    fwrite(STDERR, 'Not converted: backup #' . $id . ': ' . $why . ".\n");
    exit(2);
}
echo "\nBackup #$id checked (completed, verified, contains the database, " . $b['created_at'] . "). Converting…\n";

$res = DbCompat::convertCollation($pdo, $tablesToFix, Database::COLLATION);
foreach ($res['converted'] as $t) { echo "  converted $t\n"; }
foreach ($res['failed'] as $t => $why) { echo "  NOT converted $t: $why\n"; }
$failed = $res['failed'];
$r = $report();
echo "\n" . ($r['ok'] ? 'Every Ridhu CMS table and text column now uses ' . $r['collation'] . '.' : count($r['tables']) . ' tables and ' . count($r['columns']) . ' columns still differ.') . "\n";
if ($failed !== []) {
    echo 'Tables left unchanged: ' . implode(', ', array_keys($failed)) . ". To undo the converted ones, restore backup #$id (database only).\n";
}
exit($r['ok'] && $failed === [] ? 0 : 1);
