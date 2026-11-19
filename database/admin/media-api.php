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
        } catch (\RuntimeException $e) {
            $out(['ok' => false, 'message' => $e->getMessage()], 422);
        }
        $out(['ok' => true] + $r);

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
