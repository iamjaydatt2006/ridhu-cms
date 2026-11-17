<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Media;

Auth::requirePermission('media');

header('Content-Type: application/json; charset=utf-8');
header('X-Robots-Tag: noindex');

/** Fail helper — CKEditor expects { error: { message } }. */
$fail = static function (string $msg, int $code = 400): never {
    http_response_code($code);
    echo json_encode(['error' => ['message' => $msg]]);
    exit;
};

// CSRF via header (the CKEditor XHR adapter) or form field.
$token = (string) ($_SERVER['HTTP_X_CSRF'] ?? ($_POST['_csrf'] ?? ''));
if (!csrf_verify($token)) {
    $fail('Security check failed — please reload the page.', 419);
}

if (!isset($_FILES['file']) || ($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
    $fail('No file received or upload failed (server limit is ' . ini_get('upload_max_filesize') . ').');
}

$f = $_FILES['file'];
if (($f['size'] ?? 0) > 2 * 1024 * 1024) {
    $fail('Maximum file size is 2 MB.');
}
if (!is_uploaded_file($f['tmp_name'])) {
    $fail('Invalid upload.');
}

$info    = @getimagesize($f['tmp_name']);
$allowed = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp'];
if ($info === false || !isset($allowed[$info[2]])) {
    $fail('Only JPG, PNG, GIF or WebP images are allowed.');
}

$dir  = dirname(__DIR__) . '/assets/uploads';
$ext  = $allowed[$info[2]];
$name = 'up_' . bin2hex(random_bytes(8)) . '.' . $ext;
if (!is_dir($dir)) {
    @mkdir($dir, 0775, true);
}
if (!move_uploaded_file($f['tmp_name'], $dir . '/' . $name)) {
    $fail('Could not save the uploaded file.', 500);
}

$w = (int) $info[0];
$h = (int) $info[1];

// Optimise every upload: optional centre-crop (e.g. "16:9" for featured images), cap the width,
// strip metadata and save as WebP — typically 60–80% smaller. GIFs (may be animated) are kept as-is.
$crop  = (string) ($_POST['crop'] ?? '');
$ratio = null;
if ($crop !== '' && preg_match('/^(\d{1,2}):(\d{1,2})$/', $crop, $cm) && (int) $cm[1] > 0 && (int) $cm[2] > 0) {
    $ratio = (int) $cm[1] / (int) $cm[2];
}
$opt = Media::optimize($dir . '/' . $name, (int) $info[2], $ratio, $ratio !== null ? 1280 : 1600);
if ($opt !== null) {
    [$name, $w, $h] = [$opt[0], $opt[1], $opt[2]];
    Media::makeVariants($dir . '/' . $name);   // 480 / 800 px copies for phones (srcset)
}

Media::create([
    'url' => 'assets/uploads/' . $name, 'type' => 'image', 'alt_text' => '',
    'width' => $w, 'height' => $h,
    'size_kb' => (int) round(filesize($dir . '/' . $name) / 1024), 'uploaded_by' => Auth::id(),
]);

// CKEditor SimpleUploadAdapter-style response.
// Root-relative URL so embedded images keep working across domains (dev → production).
echo json_encode(['url' => '/assets/uploads/' . $name]);
