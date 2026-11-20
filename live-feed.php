<?php

declare(strict_types=1);

/**
 * JSON for the live blog page.
 *   ?id=N&rev=R           what changed after revision R (new, edited, removed updates, coverage state)
 *   ?id=N&order=&offset=  next page of older (or later) updates
 * Only published live blogs and published updates are ever returned.
 */
define('NO_SESSION', true);
require __DIR__ . '/includes/bootstrap.php';

use App\LiveBlogs;
use App\LiveView;

header('Content-Type: application/json; charset=utf-8');
header('X-Robots-Tag: noindex');

$id = (int) ($_GET['id'] ?? 0);
$a  = $id > 0 ? App\Database::selectOne("SELECT id, type, status FROM articles WHERE id = :id AND type = 'live_blog' AND status = 'published' AND published_at <= NOW()", [':id' => $id]) : null;
if ($a === null) {
    http_response_code(404);
    header('Cache-Control: no-store');
    echo '{"ok":false,"error":{"code":404,"message":"Live blog not found."}}';
    exit;
}

if (isset($_GET['offset'])) {
    $order = ($_GET['order'] ?? '') === 'oldest' ? 'oldest' : 'newest';
    $f = LiveBlogs::feed($id, $order, max(0, (int) $_GET['offset']));
    header('Cache-Control: public, max-age=15');
    echo json_encode(['ok' => true, 'html' => implode('', array_map([LiveView::class, 'update'], $f['items'])), 'count' => count($f['items']), 'more' => $f['more']], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

$since = max(0, (int) ($_GET['rev'] ?? 0));
$c = LiveBlogs::changes($id, $since);
$last = LiveBlogs::lastChange($id);
// Same revision = same answer, so a CDN or the browser may reuse it for a few seconds.
$etag = '"lb-' . $id . '-' . $c['rev'] . '-' . $since . '"';
header('Cache-Control: public, max-age=5');
header('ETag: ' . $etag);
if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
    http_response_code(304);
    exit;
}
echo json_encode([
    'ok'      => true,
    'rev'     => $c['rev'],
    'state'   => $c['state'],
    'stateLabel' => LiveBlogs::PUBLIC_STATES[$c['state']] ?? '',
    'total'   => LiveBlogs::countPublished($id),
    'updated' => $last ? ['iso' => date('c', (int) strtotime($last)), 'text' => date('M j, Y, g:i A T', (int) strtotime($last))] : null,
    'changed' => array_map(static fn (array $u): array => ['id' => (int) $u['id'], 'ts' => (int) strtotime((string) $u['published_at']), 'sort' => (int) $u['sort_key'], 'pinned' => (bool) $u['is_pinned'], 'html' => LiveView::update($u)], $c['changed']),
    'removed' => $c['removed'],
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
