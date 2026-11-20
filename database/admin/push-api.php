<?php

declare(strict_types=1);

/**
 * JSON helpers for the Push notification pages (admin/push.js). Signed-in users with the "push" permission only;
 * every POST needs the admin CSRF token (X-CSRF header). Never returns subscription endpoints or keys.
 *
 *   GET  ?action=articles&q=…        published / scheduled stories for the article picker
 *   GET  ?action=context&id=…        placeholder values of one story
 *   POST action=audience             number of active subscribers for an audience
 *   POST action=status&id=…          progress counters of a notification
 *   POST action=mark_test            mark this browser's own subscription as a test device (endpoint from the browser)
 */

require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Database;
use App\Push\Notifications;
use App\Push\Payload;
use App\Push\Schema;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (!Auth::can('push')) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'You do not have permission to manage push notifications.']);
    exit;
}
Schema::ready();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$in = $method === 'POST' ? (json_decode((string) file_get_contents('php://input'), true) ?: $_POST) : $_GET;
if ($method === 'POST' && !csrf_verify((string) ($_SERVER['HTTP_X_CSRF'] ?? ($in['_csrf'] ?? '')))) {
    http_response_code(419);
    echo json_encode(['ok' => false, 'error' => 'Your session expired. Reload the page.']);
    exit;
}
$out = static function (array $d, int $code = 200): never {
    http_response_code($code);
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};

$action = (string) ($in['action'] ?? '');
switch ($action) {
    case 'articles':
        $q = trim((string) ($in['q'] ?? ''));
        $p = [];
        $w = "a.status IN ('published', 'scheduled')";
        if ($q !== '') {
            if (ctype_digit($q)) { $w .= ' AND a.id = :id'; $p[':id'] = (int) $q; }
            else { $w .= ' AND a.title LIKE :q'; $p[':q'] = '%' . addcslashes($q, '%_\\') . '%'; }
        }
        $rows = Database::select("SELECT a.id, a.title, a.status, a.published_at FROM articles a WHERE $w ORDER BY a.published_at DESC LIMIT 15", $p);
        $out(['ok' => true, 'items' => array_map(static fn ($r) => ['id' => (int) $r['id'], 'title' => (string) $r['title'], 'status' => (string) $r['status'], 'date' => fmt_date((string) $r['published_at'], 'j M Y, H:i')], $rows)]);

    case 'context':
        $a = Database::selectOne(
            'SELECT a.id, a.slug, a.title, a.subtitle, a.featured_image, a.published_at, a.status, c.name AS category_name, u.name AS author_name
               FROM articles a LEFT JOIN categories c ON c.id = a.category_id LEFT JOIN users u ON u.id = a.author_id WHERE a.id = :i',
            [':i' => (int) ($in['id'] ?? 0)]
        );
        if ($a === null) {
            $out(['ok' => false, 'error' => 'Story not found.'], 404);
        }
        $out(['ok' => true, 'id' => (int) $a['id'], 'title' => (string) $a['title'], 'status' => (string) $a['status'], 'context' => Payload::articleContext($a)]);

    case 'audience':
        $aud = Notifications::audience(is_array($in['audience'] ?? null) ? $in['audience'] : []);
        $out(['ok' => true, 'count' => Notifications::audienceCount($aud), 'label' => Notifications::audienceLabel($aud)]);

    case 'status':
        $n = Notifications::find((int) ($in['id'] ?? 0));
        if ($n === null) {
            $out(['ok' => false, 'error' => 'Not found.'], 404);
        }
        $c = Notifications::recount($n['id']);
        $out(['ok' => true, 'status' => $n['status'], 'label' => Notifications::STATUSES[$n['status']] ?? $n['status']] + $c);

    case 'mark_test':
        $ep = trim((string) ($in['endpoint'] ?? ''));
        $n = $ep === '' ? 0 : Database::execute("UPDATE push_subscriptions SET is_test = 1 WHERE endpoint_hash = :h AND status = 'active'", [':h' => hash('sha256', $ep)]);
        $found = $ep !== '' && (int) Database::scalar("SELECT COUNT(*) FROM push_subscriptions WHERE endpoint_hash = :h AND status = 'active' AND is_test = 1", [':h' => hash('sha256', $ep)]) === 1;
        $out(['ok' => $found, 'error' => $found ? null : 'This browser is not subscribed yet. Allow notifications, then try again.']);
}
$out(['ok' => false, 'error' => 'Unknown action.'], 400);
