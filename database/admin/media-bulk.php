<?php

declare(strict_types=1);

/**
 * Bulk actions of the media library (form POST from media.php). Each action reports exactly what it
 * did and what it skipped. Destructive actions re-check usage per file: anything used by published
 * content is skipped, never deleted. Heavy work (optimise, sizes, convert, usage scan) is queued as
 * background jobs.
 */
require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Database;
use App\Media;
use App\MediaGalleries;
use App\MediaJobs;
use App\MediaSettings;
use App\MediaTrash;

Auth::requirePermission('media');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    redirect(base_url('admin/media.php'));
}
csrf_check();

$back = (string) ($_POST['back'] ?? 'media.php');
if (!preg_match('#^media\.php(\?[^\s<>"]*)?$#', $back)) {
    $back = 'media.php';
}
$done = static function (string $msg, bool $error = false) use ($back): never {
    $_SESSION[$error ? '_admin_flash_err' : '_admin_flash'] = $msg;
    redirect(base_url('admin/' . $back));
};
$ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['ids'] ?? [])), static fn (int $i): bool => $i > 0)));
if ($ids === []) {
    $done('Select at least one file.', true);
}
$ids = array_slice($ids, 0, 500);
$in = implode(',', $ids);
$rows = Database::select("SELECT * FROM media WHERE id IN ($in) AND status = 'active'");
$n = count($rows);
$batch = 'bulk-' . bin2hex(random_bytes(4));
$by = Auth::id();
$plural = static fn (int $k, string $w): string => $k . ' ' . $w . ($k === 1 ? '' : 's');

switch ((string) ($_POST['action'] ?? '')) {
    case 'trash':
        $ok = 0;
        $skipped = [];
        foreach ($rows as $m) {
            $r = MediaTrash::trashAsset((int) $m['id'], $by);
            if ($r['ok']) { $ok++; } else { $skipped[] = $r['message']; }
        }
        $msg = $plural($ok, 'file') . ' moved to the Trash (deleted permanently after ' . MediaSettings::trashHours() . ' h unless restored).';
        if ($skipped !== []) {
            $msg .= ' Skipped ' . count($skipped) . ': ' . implode(' ', array_slice($skipped, 0, 5)) . (count($skipped) > 5 ? ' …' : '');
        }
        $done($msg, $ok === 0);

    case 'folder':
        $folder = (int) ($_POST['folder_id'] ?? 0);
        if (trim((string) ($_POST['new_folder'] ?? '')) !== '') {
            $folder = MediaGalleries::addTerm('media_folders', (string) $_POST['new_folder']);
        }
        foreach ($rows as $m) {
            Media::setFolder((int) $m['id'], $folder > 0 ? $folder : null);
        }
        Media::log(null, 'bulk', 'Moved ' . $plural($n, 'file') . ' to folder #' . $folder);
        $done($folder > 0 ? $plural($n, 'file') . ' moved to the folder.' : $plural($n, 'file') . ' removed from their folder.');

    case 'cat_add':
    case 'cat_remove':
        $cat = (int) ($_POST['category_id'] ?? 0);
        if ($_POST['action'] === 'cat_add' && trim((string) ($_POST['new_category'] ?? '')) !== '') {
            $cat = MediaGalleries::addTerm('media_categories', (string) $_POST['new_category']);
        }
        if ($cat <= 0) {
            $done('Choose a category.', true);
        }
        foreach ($rows as $m) {
            if ($_POST['action'] === 'cat_add') {
                Media::setCategories((int) $m['id'], [$cat], false);
            } else {
                Database::execute('DELETE FROM media_category_map WHERE media_id = :m AND category_id = :c', [':m' => (int) $m['id'], ':c' => $cat]);
            }
        }
        $done($_POST['action'] === 'cat_add' ? 'Category added to ' . $plural($n, 'file') . '.' : 'Category removed from ' . $plural($n, 'file') . '.');

    case 'meta':
        $media = [];
        foreach (['m_credit' => ['credit', 160], 'm_source' => ['source', 255]] as $k => [$col, $max]) {
            $v = trim(mb_substr(strip_tags((string) ($_POST[$k] ?? '')), 0, $max));
            if ($v !== '' && ($col !== 'source' || safe_http_url($v) !== '')) { $media[$col] = $v; }
        }
        $rights = [];
        foreach (['m_creator' => ['creator', 160], 'm_copyright_holder' => ['copyright_holder', 160]] as $k => [$col, $max]) {
            $v = trim(mb_substr(strip_tags((string) ($_POST[$k] ?? '')), 0, $max));
            if ($v !== '') { $rights[$col] = $v; }
        }
        $lic = (string) ($_POST['m_license_type'] ?? '');
        if ($lic !== '' && isset(MediaSettings::LICENSES[$lic])) { $rights['license_type'] = $lic; }
        if ($media === [] && $rights === []) {
            $done('Fill in at least one field to change.', true);
        }
        foreach ($rows as $m) {
            if ($media !== []) {
                $set = implode(', ', array_map(static fn ($c) => "`$c` = :$c", array_keys($media)));
                Database::execute("UPDATE media SET $set, updated_at = NOW() WHERE id = :id", array_combine(array_map(static fn ($c) => ":$c", array_keys($media)), array_values($media)) + [':id' => (int) $m['id']]);
            }
            if ($rights !== []) {
                Database::execute('INSERT IGNORE INTO media_metadata (media_id) VALUES (:id)', [':id' => (int) $m['id']]);
                $set = implode(', ', array_map(static fn ($c) => "`$c` = :$c", array_keys($rights)));
                Database::execute("UPDATE media_metadata SET $set, rights_status = IF(rights_status = 'unknown', 'entered', rights_status), updated_at = NOW() WHERE media_id = :id",
                    array_combine(array_map(static fn ($c) => ":$c", array_keys($rights)), array_values($rights)) + [':id' => (int) $m['id']]);
            }
        }
        Media::log(null, 'bulk', 'Updated credit/rights on ' . $plural($n, 'file'), ['fields' => array_keys($media + $rights)]);
        App\SitemapStore::dirty(['image']);
        $done('Updated ' . implode(', ', array_keys($media + $rights)) . ' on ' . $plural($n, 'file') . '.');

    case 'optimize':
        $q = 0;
        $skip = 0;
        foreach ($rows as $m) {
            if ($m['type'] === 'image' && $m['format'] !== 'svg' && (int) $m['animated'] !== 1 && in_array($m['optimize_status'], ['none', 'failed', 'pending'], true)) {
                MediaJobs::enqueue('optimize', (int) $m['id'], [], $batch, $by);
                $q++;
            } else {
                $skip++;
            }
        }
        $done($plural($q, 'file') . ' queued for optimisation.' . ($skip ? ' ' . $skip . ' skipped (already optimised, or not an image that can be optimised).' : '') . ' Jobs run in the background (cron, or Media → Settings & jobs → Run now).');

    case 'regenerate':
        $q = 0;
        foreach ($rows as $m) {
            if ($m['type'] === 'image' && $m['format'] !== 'svg' && (int) $m['animated'] !== 1) {
                MediaJobs::enqueue('derivatives', (int) $m['id'], [], $batch, $by);
                $q++;
            }
        }
        $done('Responsive sizes queued for ' . $plural($q, 'file') . '.');

    case 'convert':
        $fmt = (string) ($_POST['format'] ?? 'webp');
        if (!in_array($fmt, ['webp', 'avif', 'jpg', 'png'], true) || !App\ImageEngine::canWrite($fmt)) {
            $done('This server cannot write ' . strtoupper($fmt) . ' files.', true);
        }
        foreach ($rows as $m) {
            MediaJobs::enqueue('convert', (int) $m['id'], ['format' => $fmt], $batch, $by, 1);
        }
        $done('Conversion to ' . strtoupper($fmt) . ' queued for ' . $plural($n, 'file') . '. Files that are used anywhere will be skipped (see Settings & jobs for results).');

    case 'scan':
        foreach ($rows as $m) {
            MediaJobs::enqueue('usage', (int) $m['id'], [], $batch, $by);
        }
        MediaJobs::run(50, 10.0, $batch);
        $done('Usage checked for ' . $plural($n, 'file') . '. Use the “Not used” filter to find unused files.');

    case 'download':
        if (!class_exists('ZipArchive')) {
            $done('ZIP downloads need the PHP zip extension, which is not installed.', true);
        }
        $tmp = tempnam(sys_get_temp_dir(), 'mlzip');
        $zip = new ZipArchive();
        $zip->open($tmp, ZipArchive::OVERWRITE);
        $names = [];
        foreach ($rows as $m) {
            $f = Media::abs((string) $m['url']);
            if (is_file($f)) {
                $nm = basename($f);
                $i = 2;
                while (isset($names[$nm])) { $nm = pathinfo($f, PATHINFO_FILENAME) . '-' . $i++ . '.' . pathinfo($f, PATHINFO_EXTENSION); }
                $names[$nm] = true;
                $zip->addFile($f, $nm);
            }
        }
        $zip->close();
        Media::log(null, 'bulk', 'Downloaded ' . $plural(count($names), 'file') . ' as ZIP');
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="media-' . date('Ymd-His') . '.zip"');
        header('Content-Length: ' . filesize($tmp));
        header('X-Content-Type-Options: nosniff');
        readfile($tmp);
        @unlink($tmp);
        exit;

    case 'export':
        $data = Database::select("SELECT m.id, m.url, m.filename, m.title, m.alt_text, m.decorative, m.caption, m.description, m.credit, m.source, m.format, m.mime, m.width, m.height, m.bytes,
                                         m.original_format, m.original_width, m.original_height, m.original_bytes, m.optimize_status, m.created_at, u.name AS uploader,
                                         md.creator, md.copyright_holder, md.copyright_notice, md.license_type, md.license_url, md.usage_rights, md.attribution_required, md.attribution_text, md.rights_status
                                    FROM media m LEFT JOIN users u ON u.id = m.uploaded_by LEFT JOIN media_metadata md ON md.media_id = m.id WHERE m.id IN ($in) ORDER BY m.id");
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="media-metadata-' . date('Ymd-His') . '.csv"');
        header('X-Content-Type-Options: nosniff');
        $fh = fopen('php://output', 'w');
        fwrite($fh, "\xEF\xBB\xBF");
        fputcsv($fh, $data !== [] ? array_keys($data[0]) : ['id']);
        foreach ($data as $r) {
            // neutralise spreadsheet formulas in exported text
            fputcsv($fh, array_map(static fn ($v) => is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v, $r));
        }
        fclose($fh);
        exit;
}
$done('Unknown action.', true);
