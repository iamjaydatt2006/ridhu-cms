<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Media;

Auth::requirePermission('media');

header('Content-Type: application/json; charset=utf-8');
header('X-Robots-Tag: noindex');

/** Fail helper — the editor (editor.js) reads { error: { message } }. */
$fail = static function (string $msg, int $code = 400): never {
    http_response_code($code);
    echo json_encode(['error' => ['message' => $msg]]);
    exit;
};

// CSRF via header (the editor's upload request) or form field.
$token = (string) ($_SERVER['HTTP_X_CSRF'] ?? ($_POST['_csrf'] ?? ''));
if (!csrf_verify($token)) {
    $fail('Security check failed — please reload the page.', 419);
}

if (!isset($_FILES['file'])) {
    $fail('No file received.');
}
// Optional centre-crop (e.g. "16:9" for featured images); a hint names the file after the story.
$crop  = (string) ($_POST['crop'] ?? '');
$ratio = null;
if ($crop !== '' && preg_match('/^(\d{1,2}):(\d{1,2})$/', $crop, $cm) && (int) $cm[1] > 0 && (int) $cm[2] > 0) {
    $ratio = (int) $cm[1] / (int) $cm[2];
}
try {
    $up = Media::storeUpload($_FILES['file'], [
        'ratio' => $ratio, 'max_w' => $ratio !== null ? 1280 : 1600, 'by' => Auth::id(),
        'hint' => trim((string) ($_POST['hint'] ?? '')), 'alt' => trim((string) ($_POST['alt'] ?? '')),
    ]);
} catch (\RuntimeException $e) {
    $fail($e->getMessage());
}
// The editor's response: the permanent URL of the stored file and its size.
// Root-relative URL so embedded images keep working across domains (dev → production).
echo json_encode(['url' => $up['url'], 'width' => $up['width'], 'height' => $up['height'], 'duplicate' => $up['duplicate']]);
