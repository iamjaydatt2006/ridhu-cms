<?php

declare(strict_types=1);

/**
 * JSON endpoint of the media library: upload one file (the queue sends one request per file, so the
 * browser can show real progress and cancel), run queued background jobs of a batch, save an image
 * editor result. POST only; CSRF token in the X-CSRF header or _csrf field.
 */
require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Media;
use App\MediaJobs;

Auth::requirePermission('media');
header('Content-Type: application/json; charset=utf-8');
header('X-Robots-Tag: noindex');
header('Cache-Control: no-store');

$out = static function (array $d, int $code = 200): never {
    http_response_code($code);
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    $out(['ok' => false, 'message' => 'POST required.'], 405);
}
if (!csrf_verify((string) ($_SERVER['HTTP_X_CSRF'] ?? ($_POST['_csrf'] ?? '')))) {
    $out(['ok' => false, 'message' => 'Security check failed. Reload the page and try again.'], 419);
}
$action = (string) ($_GET['action'] ?? $_POST['action'] ?? '');

/** What the featured image field shows about a library image: sizes before and after, formats, text. */
function featured_info(array $m): array
{
    $id = (int) $m['id'];
    $d = Media::detail($id) ?? $m;
    $orig = (int) ($m['original_bytes'] ?: $m['bytes']);
    $now = (int) $m['bytes'];
    $formats = [['kind' => 'delivered', 'label' => 'Delivered', 'format' => strtoupper((string) $m['format']), 'bytes' => $now, 'width' => (int) $m['width'], 'height' => (int) $m['height']]];
    foreach (Media::derivatives($id) as $k => $x) {
        if ($k === 'optimized') { continue; }
        $formats[] = ['kind' => $k, 'label' => Media::KIND_LABELS[$k] ?? $k, 'format' => strtoupper((string) $x['format']), 'bytes' => (int) $x['bytes'], 'width' => (int) $x['width'], 'height' => (int) $x['height']];
    }
    return [
        'id' => $id, 'url' => '/' . ltrim((string) $m['url'], '/'), 'width' => (int) $m['width'], 'height' => (int) $m['height'],
        'format' => strtoupper((string) $m['format']), 'original_format' => strtoupper((string) ($m['original_format'] ?: $m['format'])),
        'original_width' => (int) ($m['original_width'] ?: $m['width']), 'original_height' => (int) ($m['original_height'] ?: $m['height']),
        'original_bytes' => $orig, 'bytes' => $now, 'savings' => $orig > 0 && $now < $orig ? (int) round((1 - $now / $orig) * 100) : 0,
        'optimize_status' => (string) $m['optimize_status'], 'optimize_note' => (string) ($m['optimize_error'] ?? ''),
        'formats' => $formats, 'item_url' => 'media-item.php?id=' . $id,
        'alt' => (string) ($d['alt_text'] ?? ''), 'caption' => (string) ($d['caption'] ?? ''), 'credit' => (string) ($d['credit'] ?? ''),
        'description' => (string) ($d['description'] ?? ''), 'photographer' => (string) ($d['creator'] ?? ''),
    ];
}
$batch = preg_match('/^[a-z0-9-]{4,40}$/', (string) ($_POST['batch'] ?? '')) ? (string) $_POST['batch'] : '';

switch ($action) {
    case 'upload':
        if (!isset($_FILES['file'])) {
            // an over-large body arrives with no files at all
            $out(['ok' => false, 'message' => 'No file received. It may be larger than the server accepts (' . Media::humanBytes(App\MediaSettings::serverLimitBytes()) . ').'], 413);
        }
        $folder = (int) ($_POST['folder'] ?? 0);
        try {
            $r = Media::storeUpload($_FILES['file'], ['by' => Auth::id(), 'sync' => false, 'batch' => $batch, 'folder' => $folder > 0 && App\Database::scalar('SELECT id FROM media_folders WHERE id = :id', [':id' => $folder]) ? $folder : null]);
        } catch (\PDOException $e) {
            error_log('[media-api] upload: ' . $e->getMessage());
            $out(['ok' => false, 'message' => 'The database did not answer; the file was not added. Try again.'], 503);
        } catch (\RuntimeException $e) {
            $out(['ok' => false, 'message' => $e->getMessage()], 422);
        }
        $out(['ok' => true] + $r);

    /* ---- featured image field (featured-image.js): upload → optimise → save details, one request per stage ---- */
    case 'featured_upload':
        if (!isset($_FILES['file'])) {
            $out(['ok' => false, 'stage' => 'upload', 'code' => 'too_large', 'message' => 'No file arrived. It is probably larger than the server accepts (' . Media::humanBytes(App\MediaSettings::serverLimitBytes()) . ').'], 413);
        }
        $ext = strtolower(pathinfo((string) ($_FILES['file']['name'] ?? ''), PATHINFO_EXTENSION));
        $okExt = ['jpg', 'jpeg', 'png', 'gif', 'webp'] + (App\MediaSettings::on('media_allow_avif') ? [5 => 'avif'] : []);
        if (!in_array($ext, $okExt, true)) {
            $out(['ok' => false, 'stage' => 'upload', 'code' => 'type', 'message' => 'A featured image must be a ' . strtoupper(implode(', ', array_diff($okExt, ['jpeg']))) . ' file' . ($ext !== '' ? ' (this one is .' . $ext . ')' : '') . '.'], 415);
        }
        try {
            // the file's real type is read from its bytes (App\Media::storeFile); the name and the browser's type are not trusted
            $r = Media::storeUpload($_FILES['file'], ['by' => Auth::id(), 'sync' => false, 'hint' => trim((string) ($_POST['hint'] ?? '')),
                'alt' => trim((string) ($_POST['alt'] ?? ''))]);
        } catch (\PDOException $e) {
            error_log('[media-api] featured_upload: ' . $e->getMessage());
            $out(['ok' => false, 'stage' => 'upload', 'code' => 'storage', 'message' => 'The database did not answer; the image was not added. Try again.'], 503);
        } catch (\RuntimeException $e) {
            $msg = $e->getMessage();
            $code = str_contains($msg, 'not accepted') ? 'type' : (str_contains($msg, 'damaged') || str_contains($msg, 'dimensions') ? 'corrupt' : (str_contains($msg, 'limit is') ? 'too_large' : (str_contains($msg, 'writable') ? 'storage' : 'invalid')));
            $out(['ok' => false, 'stage' => 'upload', 'code' => $code, 'message' => $msg], $code === 'storage' ? 507 : 422);
        }
        $m = Media::find((int) $r['id']);
        if ($m === null || $m['type'] !== 'image') {
            $out(['ok' => false, 'stage' => 'upload', 'code' => 'type', 'message' => 'This file is not an image.'], 415);
        }
        $out(['ok' => true, 'id' => (int) $r['id'], 'duplicate' => (bool) $r['duplicate'], 'message' => $r['message'],
              'needs_optimize' => !$r['duplicate'] && in_array((string) $m['optimize_status'], ['pending', 'failed'], true)] + featured_info($m));

    case 'featured_process':
        $id = (int) ($_POST['id'] ?? 0);
        $m = Media::find($id);
        if ($m === null || $m['status'] !== 'active') {
            $out(['ok' => false, 'stage' => 'optimize', 'code' => 'missing', 'message' => 'The uploaded file is no longer in the Media Library.'], 404);
        }
        $ratio = null;
        if (preg_match('/^(\d{1,2}):(\d{1,2})$/', (string) ($_POST['crop'] ?? ''), $cm) && (int) $cm[1] > 0 && (int) $cm[2] > 0) {
            $ratio = (int) $cm[1] / (int) $cm[2];
        }
        $msg = match ((string) $m['optimize_status']) {
            'skipped' => (string) ($m['optimize_error'] ?: 'Optimisation is switched off in Media Settings; the image is used as uploaded.'),
            'none' => 'Nothing to optimise for this file.',
            default => 'Already optimised.',
        };
        $ok = true;
        if (in_array((string) $m['optimize_status'], ['pending', 'failed'], true)) {
            @set_time_limit(120);
            $res = Media::process($id, array_filter(['ratio' => $ratio, 'max_w' => $ratio !== null ? 1280 : 1600], static fn ($v): bool => $v !== null));
            $ok = $res['ok'];
            $msg = $res['message'];
            if ($ok) {
                App\MediaJobs::enqueue('usage', $id);
            }
        }
        $m = (array) Media::find($id);
        $out(['ok' => $ok, 'stage' => 'optimize', 'code' => $ok ? '' : 'optimize', 'message' => $ok ? $msg : $msg . ' The original upload is kept and can be used as it is.'] + featured_info($m), $ok ? 200 : 422);

    case 'featured_meta':
        $id = (int) ($_POST['id'] ?? 0);
        $m = Media::find($id);
        if ($m === null) {
            $out(['ok' => false, 'stage' => 'save', 'code' => 'missing', 'message' => 'The image is no longer in the Media Library.'], 404);
        }
        // only the fields that were sent are changed; the library's other text stays as it was
        $cur = (array) Media::detail($id);
        $pick = static fn (string $k, string $col) => array_key_exists($k, $_POST) ? (string) $_POST[$k] : (string) ($cur[$col] ?? '');
        Media::updateMeta($id, ['alt_text' => $pick('alt', 'alt_text'), 'title' => (string) ($cur['title'] ?? ''), 'caption' => $pick('caption', 'caption'),
            'description' => $pick('description', 'description'), 'credit' => $pick('credit', 'credit')]);
        if (array_key_exists('photographer', $_POST)) {
            Media::setCreator($id, (string) $_POST['photographer']);
        }
        $out(['ok' => true, 'stage' => 'save', 'message' => 'Image details saved in the Media Library.'] + featured_info((array) Media::find($id)));

    case 'featured_info':
        $m = App\Database::selectOne("SELECT * FROM media WHERE url = :u AND status = 'active' LIMIT 1", [':u' => ltrim((string) parse_url((string) ($_POST['url'] ?? ''), PHP_URL_PATH), '/')]);
        if ($m === null) {
            $out(['ok' => false, 'message' => 'Not a Media Library image.'], 404);
        }
        $out(['ok' => true] + featured_info($m));

    case 'run_jobs':
        $ran = MediaJobs::run(6, 8.0, $batch !== '' ? $batch : null);
        $state = $batch !== '' ? MediaJobs::batch($batch) : [];
        $pending = count(array_filter($state, static fn (array $j): bool => in_array($j['status'], ['pending', 'processing'], true)));
        $out(['ok' => true, 'ran' => $ran, 'batch' => array_map(static fn (array $j): array => [
            'id' => (int) $j['id'], 'type' => (string) $j['type'], 'media_id' => $j['media_id'] !== null ? (int) $j['media_id'] : null, 'status' => (string) $j['status'],
            'result' => $j['result'], 'error' => $j['error'], 'format' => $j['format'], 'bytes' => $j['bytes'] !== null ? (int) $j['bytes'] : null,
        ], $state), 'pending' => $pending]);

    case 'edit':
        $id = (int) ($_POST['id'] ?? 0);
        $raw = json_decode((string) ($_POST['ops'] ?? ''), true);
        if (!is_array($raw)) {
            $out(['ok' => false, 'message' => 'No changes received.'], 422);
        }
        $ops = ['rotate' => (int) ($raw['rotate'] ?? 0), 'flip_h' => !empty($raw['flip_h']), 'flip_v' => !empty($raw['flip_v'])];
        if (isset($raw['crop']) && is_array($raw['crop']) && count($raw['crop']) === 4) {
            $c = array_map('intval', array_values($raw['crop']));
            if ($c[2] > 0 && $c[3] > 0) {
                $ops['crop'] = [max(0, $c[0]), max(0, $c[1]), $c[2], $c[3]];
            }
        }
        foreach (['width', 'height'] as $k) {
            if (isset($raw[$k]) && (int) $raw[$k] > 0) {
                $ops[$k] = min(10000, (int) $raw[$k]);
            }
        }
        $mode = ($_POST['mode'] ?? '') === 'replace' ? 'replace' : 'new';
        $r = Media::saveEdit($id, $ops, $mode, Auth::id());
        $out($r + ($r['ok'] ? ['next' => 'media-item.php?id=' . (int) $r['id']] : []), $r['ok'] ? 200 : 422);
}
$out(['ok' => false, 'message' => 'Unknown action.'], 400);
