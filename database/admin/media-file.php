<?php

declare(strict_types=1);

/**
 * Sends a library file to a signed-in user with the media permission: files in the Trash (preview,
 * download) and downloads of active files. The path always comes from the database, never from the
 * request, and must resolve inside /assets/uploads or /storage/media-trash.
 */
require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Media;
use App\MediaTrash;

Auth::requirePermission('media');

$file = null;
$name = 'file';
if (isset($_GET['trash'])) {
    $t = MediaTrash::find((int) $_GET['trash']);
    if ($t !== null && $t['status'] === 'trashed') {
        $file = MediaTrash::mainFile($t);
        $name = (string) ($t['original_name'] ?: 'file');
    }
} else {
    $m = Media::find((int) ($_GET['id'] ?? 0));
    if ($m !== null) {
        if ($m['status'] === 'trashed') {
            $t = App\Database::selectOne("SELECT * FROM media_trash WHERE media_id = :id AND kind = 'asset' AND status = 'trashed' ORDER BY id DESC LIMIT 1", [':id' => (int) $m['id']]);
            $file = $t !== null ? MediaTrash::mainFile($t) : null;
        } else {
            $rel = (string) $m['url'];
            if (($k = (string) ($_GET['size'] ?? '')) !== '' && ($d = Media::derivatives((int) $m['id'])[$k] ?? null)) {
                $rel = (string) $d['url'];
            }
            $file = Media::abs($rel);
        }
        $name = (string) ($m['filename'] ?: basename((string) $m['url']));
    }
}
$real = $file !== null ? realpath($file) : false;
$okRoots = array_filter([realpath(APP_ROOT . '/assets/uploads'), realpath(APP_ROOT . '/' . Media::TRASH)]);
$inside = $real !== false && array_filter($okRoots, static fn (string $r): bool => str_starts_with($real, $r . DIRECTORY_SEPARATOR)) !== [];
if (!$inside || !is_file($real)) {
    App\ErrorPages::send(404, ['admin' => true, 'message' => 'The file is not available.']);
}
$probe = App\ImageEngine::probe($real);
$mime = $probe['mime'] ?? (function_exists('finfo_open') ? (string) finfo_file(finfo_open(FILEINFO_MIME_TYPE), $real) : 'application/octet-stream');
$download = !empty($_GET['download']) || !str_starts_with($mime, 'image/');
header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($real));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=300');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox");
header('Content-Disposition: ' . ($download ? 'attachment' : 'inline') . '; filename="' . str_replace(['"', "\r", "\n"], '', basename($name)) . '"');
readfile($real);
