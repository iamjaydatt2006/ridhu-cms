<?php

declare(strict_types=1);

/**
 * Media helper for the web story editor (JSON):
 *   POST kind=image|video|captions + file     upload (CSRF token in header X-CSRF)
 *   GET  kind=lookup&url=…                    library details of an image (alt text, caption, credit, size)
 */
require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Media;
use App\StoryMedia;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$fail = static function (string $msg, int $code = 400): never {
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => ['message' => $msg]]);
    exit;
};
if (!Auth::can('web_stories') || !Auth::can('media')) {
    $fail('You do not have permission to upload story media.', 403);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    $url = (string) ($_GET['url'] ?? '');
    if (!preg_match('#^/?assets/uploads/[A-Za-z0-9._/-]+$#', $url) || str_contains($url, '..')) {
        $fail('Not a media library file.', 404);
    }
    $m = App\Database::selectOne('SELECT alt_text, caption, credit, width, height, size_kb, type FROM media WHERE url = :u', [':u' => ltrim($url, '/')]);
    echo json_encode(['ok' => true, 'meta' => $m ?: null]);
    exit;
}

if (!csrf_verify((string) ($_SERVER['HTTP_X_CSRF'] ?? ($_POST['_csrf'] ?? '')))) {
    $fail('Security check failed. Please reload the page.', 419);
}
// At most 12 uploads a minute per session.
if (!App\Comments::throttle('story_media', 12)) {
    header('Retry-After: 30');
    $fail('Too many uploads in a short time. Please wait a moment.', 429);
}
if (!isset($_FILES['file'])) {
    $fail('No file received.');
}
$kind = (string) ($_POST['kind'] ?? 'image');
try {
    if ($kind === 'video') {
        $r = StoryMedia::storeVideo($_FILES['file'], Auth::id());
        App\SeoLog::add('info', 'story_media', 'Video uploaded', ['url' => $r['url'], 'seconds' => $r['duration']]);
        echo json_encode(['ok' => true] + $r);
    } elseif ($kind === 'captions') {
        echo json_encode(['ok' => true] + StoryMedia::storeCaptions($_FILES['file']));
    } else {
        $crop = (string) ($_POST['crop'] ?? '');
        $ratio = preg_match('/^(\d{1,2}):(\d{1,2})$/', $crop, $cm) && (int) $cm[1] > 0 && (int) $cm[2] > 0 ? (int) $cm[1] / (int) $cm[2] : null;
        $up = Media::storeUpload($_FILES['file'], [
            'ratio' => $ratio, 'max_w' => 1440, 'by' => Auth::id(), 'hint' => trim((string) ($_POST['hint'] ?? '')),
            'alt' => trim((string) ($_POST['alt'] ?? '')), 'caption' => trim((string) ($_POST['caption'] ?? '')), 'credit' => trim((string) ($_POST['credit'] ?? '')),
        ]);
        $warn = [];
        if ($up['width'] < 720) { $warn[] = 'The image is ' . $up['width'] . ' px wide. 720 px or more is recommended for full-screen use.'; }
        echo json_encode(['ok' => true, 'url' => $up['url'], 'width' => $up['width'], 'height' => $up['height'], 'duplicate' => $up['duplicate'], 'warnings' => $warn]);
    }
} catch (\RuntimeException $e) {
    $fail($e->getMessage(), 422);
}
