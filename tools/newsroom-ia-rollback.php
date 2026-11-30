<?php

declare(strict_types=1);

/**
 * Undo the navigation part of migration 202612020001_newsroom_ia (grouped main menu, drawer, footer columns).
 *
 *   php tools/newsroom-ia-rollback.php            shows what would happen
 *   php tools/newsroom-ia-rollback.php --yes      does it
 *
 * What it does:
 *   1. writes every row of nav_menus, nav_locations, nav_assignments and nav_items to
 *      storage/newsroom-ia-rollback-YYYYmmdd-His.json (nothing is lost);
 *   2. removes the menu and locations the migration added (Footer: contact & support, Explore, Legal & Policies),
 *      and puts the menus it changed back exactly as they were (same item ids), with their old assignments;
 *   3. resets the footer column titles it set, unless an admin has changed them since.
 * The pages it created (Editorial Policy, Corrections Policy, Editorial Team) are kept: delete them in Admin → Pages
 * if they are not wanted. Categories, articles and other pages are never changed. The migration stays recorded, so it
 * does not run again.
 */

if (PHP_SAPI !== 'cli') {
    exit("Command line only.\n");
}
require dirname(__DIR__) . '/includes/bootstrap.php';

use App\Database;

$yes = in_array('--yes', $argv, true);
$raw = Database::scalar("SELECT setting_value FROM settings WHERE setting_key = 'nav_ia_snapshot'");
$snap = is_string($raw) ? json_decode($raw, true) : null;
if (!is_array($snap) || !isset($snap['items'], $snap['menus'], $snap['created'])) {
    fwrite(STDERR, "No snapshot (setting nav_ia_snapshot): migration 202612020001_newsroom_ia has not run here, nothing to roll back.\n");
    exit(1);
}
if (!empty($snap['rolled_back'])) {
    fwrite(STDERR, 'Already rolled back on ' . $snap['rolled_back'] . ".\n");
    exit(1);
}
$menuIds = array_map(static fn (array $m): int => (int) $m['id'], $snap['menus']);
printf("Snapshot from %s. Menus to restore: %s. Added menus: %s; added locations: %s; pages kept: %s.\n",
    (string) $snap['at'], implode(', ', array_column($snap['menus'], 'slug')) ?: 'none',
    implode(', ', $snap['created']['menus']) ?: 'none', implode(', ', $snap['created']['locations']) ?: 'none', implode(', ', $snap['created']['pages']) ?: 'none');
if (!$yes) {
    echo "Nothing changed. Run again with --yes to roll back.\n";
    exit(0);
}

$export = APP_ROOT . '/storage/newsroom-ia-rollback-' . date('Ymd-His') . '.json';
$data = [];
foreach (['nav_menus', 'nav_locations', 'nav_assignments', 'nav_items'] as $t) {
    $data[$t] = Database::select("SELECT * FROM $t");
}
if (@file_put_contents($export, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX) === false) {
    fwrite(STDERR, "Could not write $export; nothing changed.\n");
    exit(1);
}
echo "Current menus saved to $export\n";

$ints = static fn (array $a): string => $a === [] ? '0' : implode(',', array_map('intval', $a));
$pdo = Database::pdo();
$pdo->beginTransaction();
try {
    Database::execute('DELETE FROM nav_locations WHERE id IN (' . $ints($snap['created']['locations']) . ')');   // their assignments go with them
    Database::execute('DELETE FROM nav_menus WHERE id IN (' . $ints($snap['created']['menus']) . ')');           // and these menus' items
    Database::execute('DELETE FROM nav_items WHERE menu_id IN (' . $ints($menuIds) . ')');
    usort($snap['items'], static fn (array $a, array $b): int => [(int) ($a['parent_id'] !== null), (int) $a['id']] <=> [(int) ($b['parent_id'] !== null), (int) $b['id']]);
    foreach ($snap['items'] as $r) {
        $cols = array_keys($r);
        Database::execute('INSERT INTO nav_items (`' . implode('`, `', $cols) . '`) VALUES (' . implode(', ', array_map(static fn (string $c): string => ':' . $c, $cols)) . ')',
            array_combine(array_map(static fn (string $c): string => ':' . $c, $cols), array_values($r)));
    }
    foreach ($snap['menus'] as $m) {
        Database::execute('UPDATE nav_menus SET name = :n, description = :d, max_visible = :x, rev = rev + 1, updated_at = NOW() WHERE id = :id',
            [':n' => $m['name'], ':d' => $m['description'], ':x' => (int) $m['max_visible'], ':id' => (int) $m['id']]);
    }
    $locs = array_values(array_unique(array_map(static fn (array $a): int => (int) $a['location_id'], $snap['assignments'])));
    Database::execute('DELETE FROM nav_assignments WHERE location_id IN (' . $ints($locs) . ')');
    foreach ($snap['assignments'] as $a) {
        Database::execute('INSERT INTO nav_assignments (location_id, device, menu_id, updated_at) VALUES (:l, :d, :m, NOW())',
            [':l' => (int) $a['location_id'], ':d' => (string) $a['device'], ':m' => (int) $a['menu_id']]);
    }
    $set = ['ap_ft_t_company' => 'Editorial & Newsroom', 'ap_ft_t_sections' => 'Important Categories', 'ap_ft_t_contact' => 'Contact & Support'];
    foreach ((array) ($snap['titles'] ?? []) as $k => $old) {
        $now = Database::scalar('SELECT setting_value FROM settings WHERE setting_key = :k', [':k' => $k]);
        if ($old === null && $now === ($set[$k] ?? null)) {
            Database::execute('DELETE FROM settings WHERE setting_key = :k', [':k' => $k]);   // the migration set it; nobody changed it since
        }
    }
    $snap['rolled_back'] = date('c');
    Database::execute("UPDATE settings SET setting_value = :v WHERE setting_key = 'nav_ia_snapshot'", [':v' => (string) json_encode($snap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    $pdo->commit();
} catch (\Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, 'Rolled back nothing: ' . $e->getMessage() . "\n");
    exit(1);
}
App\Nav::flush();
App\Settings::flush();
App\Cache::forgetHome();
echo "Done: the navigation is as it was before the newsroom migration.\n";
