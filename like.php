<?php

declare(strict_types=1);

/**
 * AJAX like toggle endpoint.
 *   POST  { id, _csrf }   →   JSON { ok, liked, likes }
 * One like per article per session (clicking again un-likes).
 */

require __DIR__ . '/includes/bootstrap.php';

use App\Articles;

header('Content-Type: application/json; charset=utf-8');
header('X-Robots-Tag: noindex');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
        echo json_encode(['ok' => false, 'error' => 'method']);
    }
    exit;
}

// CSRF (same token as the rest of the site).
if (!csrf_verify($_POST['_csrf'] ?? null)) {
    http_response_code(419);
    echo json_encode(['ok' => false, 'error' => 'csrf']);
    exit;
}

// Rate-limit: at most 40 like actions per minute per session (anti-abuse).
$now = time();
$_SESSION['_like_hits'] = array_values(array_filter((array) ($_SESSION['_like_hits'] ?? []), static fn ($t): bool => $t > $now - 60));
if (count($_SESSION['_like_hits']) >= 40) {
    http_response_code(429);
    echo json_encode(['ok' => false, 'error' => 'rate']);
    exit;
}
$_SESSION['_like_hits'][] = $now;

$id = (int) ($_POST['id'] ?? 0);
if ($id <= 0 || !Articles::exists($id)) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'notfound']);
    exit;
}

$_SESSION['liked'] = $_SESSION['liked'] ?? [];

if (in_array($id, $_SESSION['liked'], true)) {
    $likes = Articles::removeLike($id);
    $_SESSION['liked'] = array_values(array_diff($_SESSION['liked'], [$id]));
    $liked = false;
} else {
    $likes = Articles::addLike($id);
    $_SESSION['liked'][] = $id;
    $liked = true;
}

echo json_encode(['ok' => true, 'liked' => $liked, 'likes' => $likes]);
