<?php

declare(strict_types=1);

/** Story search for pickers (Appearance → Homepage manual sections): GET ?q=… or ?ids=1,2 → JSON. */
require __DIR__ . '/includes/guard.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

// any signed-in staff member (the guard): it only lists published headlines, for pickers such as Read Also cards
if (!App\Auth::check()) {
    http_response_code(403);
    echo json_encode(['error' => 'forbidden']);
    exit;
}

$ids = array_values(array_filter(array_map('intval', explode(',', (string) ($_GET['ids'] ?? ''))), static fn (int $i): bool => $i > 0));
if ($ids !== []) {
    $rows = App\Database::select(
        // people who review or publish see every status; others see published headlines only (as the search below)
        'SELECT id, title, status, published_at FROM articles WHERE id IN (' . implode(',', array_slice($ids, 0, 50)) . ')'
            . (App\Auth::isAdmin() || App\Auth::can('publish') || App\Auth::can('verify') ? '' : " AND status = 'published'")
    );
} else {
    $q = trim(mb_substr((string) ($_GET['q'] ?? ''), 0, 100));
    if (mb_strlen($q) < 2) {
        echo json_encode(['items' => []]);
        exit;
    }
    $rows = App\Database::select(
        "SELECT id, title, status, published_at FROM articles
          WHERE status = 'published' AND (title LIKE :q OR id = :id)
          ORDER BY published_at DESC, id DESC LIMIT 12",
        [':q' => '%' . addcslashes($q, '%_\\') . '%', ':id' => ctype_digit($q) ? (int) $q : 0]
    );
}
echo json_encode(['items' => array_map(static fn (array $r): array => [
    'id' => (int) $r['id'], 'title' => (string) $r['title'], 'status' => (string) $r['status'],
    'date' => $r['published_at'] ? date('M j, Y', strtotime((string) $r['published_at'])) : '',
], $rows)], JSON_UNESCAPED_UNICODE);
