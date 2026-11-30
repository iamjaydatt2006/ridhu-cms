<?php

declare(strict_types=1);

/**
 * Roll the navigation back to how it was before migration 202612010001_navigation_menus (navigation v1).
 *
 *   php tools/nav-rollback.php            shows what would happen
 *   php tools/nav-rollback.php --yes      does it
 *
 * Use it together with the previous version of the code (before Admin → Navigation): the old header and footer
 * then show exactly the menu rows and trending topics they had. What it does:
 *   1. writes every row of nav_menus, nav_locations, nav_assignments and nav_items to
 *      storage/nav-rollback-YYYYmmdd-His.json (nothing is lost; the file can be used to recreate the menus);
 *   2. replaces the rows of nav_items with the snapshot the migration saved (setting nav_v1_snapshot), with their
 *      original ids, and puts the trending topics setting back;
 *   3. empties nav_assignments, nav_locations and nav_menus (the tables stay) and forgets the migration, so that
 *      running the new code again sets the menus up from the old ones as on the first upgrade.
 * Tables, columns, categories, pages and articles are never dropped or changed.
 */

if (PHP_SAPI !== 'cli') {
    exit("Command line only.\n");
}
require dirname(__DIR__) . '/includes/bootstrap.php';

use App\Database;

$yes = in_array('--yes', $argv, true);
$raw = Database::scalar("SELECT setting_value FROM settings WHERE setting_key = 'nav_v1_snapshot'");
$snap = is_string($raw) ? json_decode($raw, true) : null;
if (!is_array($snap) || !isset($snap['items']) || !is_array($snap['items'])) {
    fwrite(STDERR, "No snapshot (setting nav_v1_snapshot): the navigation migration has not run on this database, nothing to roll back.\n");
    exit(1);
}
$count = static fn (string $t): int => (int) Database::scalar("SELECT COUNT(*) FROM $t");
printf("Snapshot from %s: %d menu row(s), trending topics \"%s\".\n", (string) ($snap['at'] ?? '?'), count($snap['items']), (string) ($snap['trending_tags'] ?? ''));
printf("Now: %d menu(s), %d location(s), %d assignment(s), %d item(s).\n", $count('nav_menus'), $count('nav_locations'), $count('nav_assignments'), $count('nav_items'));
if (!$yes) {
    echo "Nothing changed. Run again with --yes to roll back.\n";
    exit(0);
}

$export = APP_ROOT . '/storage/nav-rollback-' . date('Ymd-His') . '.json';
$data = [];
foreach (['nav_menus', 'nav_locations', 'nav_assignments', 'nav_items'] as $t) {
    $data[$t] = Database::select("SELECT * FROM $t");
}
if (@file_put_contents($export, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX) === false) {
    fwrite(STDERR, "Could not write $export; nothing changed.\n");
    exit(1);
}
echo "Current menus saved to $export\n";

$legacyCols = ['id', 'menu', 'parent_id', 'label', 'type', 'url', 'category_id', 'position', 'is_active', 'new_tab', 'created_at', 'updated_at'];
$pdo = Database::pdo();
$pdo->beginTransaction();
try {
    Database::execute('DELETE FROM nav_assignments');
    Database::execute('DELETE FROM nav_locations');
    Database::execute('UPDATE nav_items SET parent_id = NULL');            // no cascade surprises while emptying
    Database::execute('DELETE FROM nav_items');
    Database::execute('DELETE FROM nav_menus');
    // parents first (the snapshot is ordered by id; a child always has a higher id than its parent in v1)
    foreach ($snap['items'] as $r) {
        $row = array_intersect_key($r, array_flip($legacyCols));
        $cols = array_keys($row);
        Database::execute('INSERT INTO nav_items (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_map(static fn (string $c): string => ':' . $c, $cols)) . ')',
            array_combine(array_map(static fn (string $c): string => ':' . $c, $cols), array_values($row)));
    }
    Database::execute("INSERT INTO settings (setting_key, setting_value) VALUES ('trending_tags', :v) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)",
        [':v' => (string) ($snap['trending_tags'] ?? '')]);
    Database::execute("DELETE FROM settings WHERE setting_key = 'nav_v1_snapshot'");
    Database::execute("DELETE FROM schema_migrations WHERE migration = '202612010001_navigation_menus'");
    Database::execute("DELETE FROM settings WHERE setting_key = 'upgrade_signature'");   // the next request re-checks the migrations
    $pdo->commit();
} catch (\Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, 'Rolled back, nothing changed: ' . $e->getMessage() . "\n");
    exit(1);
}
App\Cache::forgetHome();
App\Settings::flush();
printf("Done: %d menu row(s) restored. Deploy the previous version of the code to show them.\n", count($snap['items']));
