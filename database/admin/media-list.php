<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Media;

Auth::requirePermission('media');

header('Content-Type: application/json; charset=utf-8');
header('X-Robots-Tag: noindex');

$items = array_map(
    static fn (array $m): array => [
        'url' => base_url((string) $m['url']),
        'alt' => (string) ($m['alt_text'] ?? ''),
    ],
    Media::all(200)
);

echo json_encode(['ok' => true, 'items' => $items]);
