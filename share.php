<?php

declare(strict_types=1);

/**
 * AJAX share-count endpoint.
 *   POST  { id, _csrf }   →   JSON { ok, shares }
 * Counts at most one share per article per session (clicking another platform
 * for the same story won't keep inflating the number).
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

if (!csrf_verify($_POST['_csrf'] ?? null)) {
    http_response_code(419);
    echo json_encode(['ok' => false, 'error' => 'csrf']);
    exit;
}

// Rate-limit: at most 60 share pings per minute per session.
$now = time();
$_SESSION['_share_hits'] = array_values(array_filter((array) ($_SESSION['_share_hits'] ?? []), static fn ($t): bool => $t > $now - 60));
if (count($_SESSION['_share_hits']) >= 60) {
    http_response_code(429);
    echo json_encode(['ok' => false, 'error' => 'rate']);
    exit;
}
$_SESSION['_share_hits'][] = $now;

$id = (int) ($_POST['id'] ?? 0);
if ($id <= 0 || !Articles::exists($id)) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'notfound']);
    exit;
}

$_SESSION['shared'] = $_SESSION['shared'] ?? [];
if (in_array($id, $_SESSION['shared'], true)) {
    $shares = (int) App\Database::scalar('SELECT shares FROM articles WHERE id = :id', [':id' => $id]);
} else {
    $shares = Articles::addShare($id);
    $_SESSION['shared'][] = $id;
}

echo json_encode(['ok' => true, 'shares' => $shares]);
