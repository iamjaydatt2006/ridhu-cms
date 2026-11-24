<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Database;
use App\Media;

Auth::requirePermission('media');

header('Content-Type: application/json; charset=utf-8');
header('X-Robots-Tag: noindex');
header('Cache-Control: no-store');

/*
 * The Media Library picker (admin.js → RidhuMediaPicker): active public images, newest first, one page at a time.
 *   GET media-list.php?q=…&format=jpg|png|webp|gif|avif|svg&page=1&per=40
 * Read-only (no CSRF needed); the same permission as the library. Without parameters it answers as before (the first
 * 200 images), so older callers keep working.
 */
$str    = static fn (string $k): string => is_string($_GET[$k] ?? null) ? (string) $_GET[$k] : '';   // arrays (q[]=…) are ignored
$q      = mb_substr(trim($str('q')), 0, 100);
$format = $str('format');
$format = in_array($format, ['jpg', 'png', 'webp', 'gif', 'avif', 'svg'], true) ? $format : '';
$paged  = isset($_GET['page']) || isset($_GET['per']);
$per    = $paged ? max(1, min(100, (int) ($str('per') ?: 40))) : 200;
$page   = max(1, (int) $str('page'));

$f = ['type' => 'image', 'visibility' => 'public', 'q' => $q];
if ($format !== '') {
    $f['format'] = $format;
}
try {
    [$rows, $total] = Media::search($f, $per, ($page - 1) * $per);
    $thumbs = [];
    if ($rows !== []) {
        foreach (Database::select("SELECT media_id, url FROM media_derivatives WHERE kind = 'thumb' AND media_id IN (" . implode(',', array_map(static fn ($m) => (int) $m['id'], $rows)) . ')') as $d) {
            $thumbs[(int) $d['media_id']] = base_url((string) $d['url']);
        }
    }
} catch (\Throwable $e) {
    error_log('[media-list] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => ['message' => 'The Media Library could not be read. Try again in a moment.']]);
    exit;
}

$items = array_map(
    static function (array $m) use ($thumbs): array {
        $name = trim((string) ($m['title'] ?? '')) ?: trim((string) ($m['original_name'] ?? '')) ?: basename((string) $m['url']);
        return [
            'id' => (int) $m['id'], 'url' => base_url((string) $m['url']), 'thumb' => $thumbs[(int) $m['id']] ?? null,
            'alt' => (int) $m['decorative'] === 1 ? '' : (string) ($m['alt_text'] ?? ''), 'title' => (string) ($m['title'] ?? ''),
            'name' => $name, 'format' => strtoupper((string) ($m['format'] ?? '')),
            'width' => (int) $m['width'], 'height' => (int) $m['height'], 'has_alpha' => (int) ($m['has_alpha'] ?? 0) === 1,
            'decorative' => (int) $m['decorative'] === 1, 'caption' => (string) ($m['caption'] ?? ''), 'credit' => (string) ($m['credit'] ?? ''),
        ];
    },
    $rows
);

echo json_encode([
    'ok' => true, 'items' => $items, 'total' => $total, 'page' => $page, 'per' => $per,
    'pages' => max(1, (int) ceil($total / $per)), 'more' => $page * $per < $total,
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
