<?php

declare(strict_types=1);

/**
 * JSON for the live blog page.
 *   ?id=N&rev=R           what changed after revision R (new, edited, removed updates, coverage state)
 * Older updates are navigated by the numbered ?page=N pages on the article page itself, never by
 * client-side appending, so this endpoint only reports changes a polling page has not shown yet.
 * Only published live blogs and published updates are ever returned.
 */
define('NO_SESSION', true);
require __DIR__ . '/includes/bootstrap.php';

use App\LiveBlogs;
use App\LiveView;

header('Content-Type: application/json; charset=utf-8');
header('X-Robots-Tag: noindex');
header('Access-Control-Allow-Origin: *');

// Polling reads are cheap when unchanged (ETag/revision), but an unbounded poller still costs a DB lookup per
// hit: the same per-IP limit as the public API's live read, applied only after the cheap param check.
if ((int) ($_GET['id'] ?? 0) > 0 && !App\Api\RateLimit::hit('live_feed_read', client_ip(), 240, 60, $retry)) {
    http_response_code(429);
    header('Retry-After: ' . max(1, $retry));
    header('Cache-Control: no-store');
    echo '{"ok":false,"error":{"code":429,"message":"Too many requests — please slow down."}}';
    exit;
}

$id = (int) ($_GET['id'] ?? 0);
$a  = $id > 0 ? App\Database::selectOne("SELECT id, type, status FROM articles WHERE id = :id AND type = 'live_blog' AND status = 'published' AND published_at <= NOW()", [':id' => $id]) : null;
if ($a === null) {
    http_response_code(404);
    header('Cache-Control: no-store');
    echo '{"ok":false,"error":{"code":404,"message":"Live blog not found."}}';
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
