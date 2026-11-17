<?php

declare(strict_types=1);

/**
 * Slug preview for the article / web-story editors: GET ?title=…&id=…[&type=story] → {"slug": "…"}.
 * Same rules as saving (Hindi → Roman letters, unique among articles or stories).
 */
require __DIR__ . '/includes/guard.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$title = trim((string) ($_GET['title'] ?? ''));
$id    = (int) ($_GET['id'] ?? 0);
if ($title === '') {
    echo json_encode(['slug' => '']);
    exit;
}

$base = slugify($title);
$slug = $base;
$n    = 2;
$taken = ($_GET['type'] ?? '') === 'story'
    ? static fn (string $s): bool => App\WebStories::slugTaken($s, $id)
    : static fn (string $s): bool => App\Articles::slugExists($s, $id);
while ($taken($slug)) {
    $slug = $base . '-' . $n++;
}
echo json_encode(['slug' => $slug]);
