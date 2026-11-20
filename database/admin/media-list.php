<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Media;

Auth::requirePermission('media');

header('Content-Type: application/json; charset=utf-8');
header('X-Robots-Tag: noindex');

// newest active public images; the thumbnail size keeps the picker light
$rows = Media::all(200);
$thumbs = [];
if ($rows !== []) {
    foreach (App\Database::select("SELECT media_id, url FROM media_derivatives WHERE kind = 'thumb' AND media_id IN (" . implode(',', array_map(static fn ($m) => (int) $m['id'], $rows)) . ')') as $d) {
        $thumbs[(int) $d['media_id']] = base_url((string) $d['url']);
    }
}
$items = array_map(
    static fn (array $m): array => [
        'id' => (int) $m['id'], 'url' => base_url((string) $m['url']), 'thumb' => $thumbs[(int) $m['id']] ?? null,
        'alt' => (int) $m['decorative'] === 1 ? '' : (string) ($m['alt_text'] ?? ''), 'title' => (string) ($m['title'] ?? ''),
        'width' => (int) $m['width'], 'height' => (int) $m['height'], 'has_alpha' => (int) ($m['has_alpha'] ?? 0) === 1,
    ],
    $rows
);

echo json_encode(['ok' => true, 'items' => $items]);
