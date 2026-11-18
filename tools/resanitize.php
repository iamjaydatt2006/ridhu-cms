<?php

declare(strict_types=1);

/**
 * Re-sanitise stored article and page HTML with the current allow-list.
 *   php tools/resanitize.php            dry run: report what would change
 *   php tools/resanitize.php --apply    write changes (a JSON backup of every changed row is saved first)
 * Rendering always sanitises too, so this only cleans what is stored.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/includes/bootstrap.php';

use App\Database;
use App\Html;

$apply   = in_array('--apply', $argv, true);
$changes = [];
foreach ([['articles', 'id', 'content'], ['pages', 'slug', 'body']] as [$table, $key, $col]) {
    foreach (Database::select("SELECT `$key` AS k, `$col` AS v FROM `$table`") as $r) {
        $old = (string) $r['v'];
        $new = Html::forStorage($old);
        if ($new !== $old) {
            $gone = Html::removed($old, $new);
            $changes[] = ['table' => $table, 'key' => $key, 'id' => $r['k'], 'col' => $col, 'old' => $old, 'new' => $new, 'removed' => $gone];
            printf("%-8s %-40s removed tags: %s | attributes: %s\n", $table, (string) $r['k'],
                implode(',', $gone['tags']) ?: '-', implode(',', $gone['attributes']) ?: '-');
        }
    }
}
echo count($changes) . " row(s) would change.\n";
if (!$apply || $changes === []) {
    echo $apply ? "Nothing to do.\n" : "Dry run. Re-run with --apply to write.\n";
    exit(0);
}
$dir = APP_ROOT . '/storage/backups';
if (!is_dir($dir) && !mkdir($dir, 0750, true)) {
    fwrite(STDERR, "Cannot create $dir\n");
    exit(1);
}
$file = $dir . '/resanitize-' . date('Ymd-His') . '.json';
file_put_contents($file, json_encode($changes, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
echo "Backup: $file\n";
$pdo = Database::pdo();
$pdo->beginTransaction();
try {
    foreach ($changes as $c) {
        // Content hash/modified_at are deliberately untouched: a security clean-up is not an editorial update.
        Database::execute("UPDATE `{$c['table']}` SET `{$c['col']}` = :v WHERE `{$c['key']}` = :k", [':v' => $c['new'], ':k' => $c['id']]);
    }
    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, 'Rolled back: ' . $e->getMessage() . "\n");
    exit(1);
}
echo "Applied.\n";
