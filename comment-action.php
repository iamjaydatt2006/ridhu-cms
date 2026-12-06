<?php

declare(strict_types=1);

/**
 * JSON endpoint for the comment section (load, post, reply, like, report, edit, delete).
 * Every state-changing call is POST, needs the session CSRF token, and is checked again on the
 * server (permissions, parent, depth, rate limits). The browser script only displays the result.
 */
require __DIR__ . '/includes/bootstrap.php';

use App\CommentView;
use App\Comments;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$out = static function (array $data, int $code = 200): never {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};
$fail = static fn (string $msg, int $code = 400, array $extra = []) => $out(['ok' => false, 'message' => $msg] + $extra, $code);

$cfg    = Comments::cfg();
$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
$act    = (string) ($method === 'POST' ? ($_POST['a'] ?? '') : ($_GET['a'] ?? ''));

if (!$cfg['enabled']) {
    $fail('Comments are turned off.', 403);
}
if (!in_array($method, ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    $fail('Method not allowed.', 405);
}
if ($method === 'POST' && !csrf_verify($_POST['_csrf'] ?? '')) {
    $fail('Your session has expired. Please reload the page and try again.', 419);
}

$actor = Comments::actor($method === 'POST');
$ctxFor = static function (int $articleId) use ($actor): ?array {
    $a = Comments::openArticle($articleId);
    return $a === null ? null : [
        'article' => ['id' => (int) $a['id'], 'author_id' => (int) ($a['author_id'] ?? 0), 'slug' => (string) $a['slug']],
        'url'     => article_url((string) $a['slug']),
        'actor'   => $actor,
        'closed'  => (int) ($a['comments_closed'] ?? 0) === 1,
    ];
};
$ctxForComment = static function (int $commentId) use ($ctxFor): ?array {
    $aid = (int) \App\Database::scalar('SELECT article_id FROM comments WHERE id = :id', [':id' => $commentId]);
    return $aid > 0 ? $ctxFor($aid) : null;
};

/* ---------------- reading ---------------- */
if ($act === 'page') {
    $ctx = $ctxFor((int) ($_GET['article'] ?? 0)) ?? $fail('Story not found.', 404);
    $p   = Comments::page($ctx['article']['id'], $actor, (string) ($_GET['sort'] ?? ''), max(0, (int) ($_GET['offset'] ?? 0)));
    $out(['ok' => true, 'html' => CommentView::list($p['nodes'], $ctx), 'ids' => array_map(static fn ($n) => (int) $n['id'], $p['nodes']),
          'more' => $p['more'], 'next' => $p['next'], 'total' => $p['total'], 'sort' => $p['sort']]);
}

if ($act === 'replies') {
    $root = (int) ($_GET['root'] ?? 0);
    $ctx  = $ctxForComment($root) ?? $fail('Thread not found.', 404);
    $r    = Comments::moreReplies($root, max(0, (int) ($_GET['after'] ?? 0)), $actor);
    $items = [];
    $last = (int) ($_GET['after'] ?? 0);
    foreach ($r['rows'] as $row) {
        $last = max($last, (int) $row['id']);
        $items[] = ['id' => (int) $row['id'], 'parent' => (int) $row['parent_id'], 'html' => CommentView::item($row, $ctx)];
    }
    $remaining = 0;
    if ($r['more']) {
        $remaining = (int) \App\Database::scalar(
            "SELECT COUNT(*) FROM comments WHERE root_id = :r AND parent_id IS NOT NULL AND status = 'approved' AND id > :a",
            [':r' => $root, ':a' => $last]
        );
    }
    $out(['ok' => true, 'items' => $items, 'more' => $r['more'], 'last' => $last, 'remaining' => $remaining]);
}

if ($method !== 'POST') {
    $fail('Unknown request.', 404);
}

/* ---------------- writing ---------------- */
$id = (int) ($_POST['id'] ?? 0);

switch ($act) {
    case 'submit':
        $aid = (int) ($_POST['article_id'] ?? 0);
        $ctx = $ctxFor($aid) ?? $fail('This story is not open for comments.', 404);
        $parent = (int) ($_POST['parent_id'] ?? 0);
        $res = Comments::submit($aid, $parent > 0 ? $parent : null, $_POST, $actor, client_ip());
        if (!$res['ok']) {
            $out(['ok' => false, 'message' => reset($res['errors']) ?: 'Your comment could not be sent.', 'errors' => $res['errors']], $res['code']);
        }
        $data = ['ok' => true, 'status' => $res['status'], 'message' => $res['message'], 'id' => $res['id'], 'parent' => $parent,
                 'total' => Comments::countApproved($aid)];
        if ($res['id'] > 0 && $res['status'] === 'approved') {
            $row = Comments::one($res['id'], $actor);
            if ($row !== null) {
                $data['html'] = CommentView::item($row, $ctx);
                if ($parent > 0 && ($pr = Comments::one($parent, $actor)) !== null) {
                    $data['parent_html'] = CommentView::item($pr, $ctx);
                }
            }
        }
        $out($data);

    case 'like':
        $r = Comments::toggleLike($id, $actor);
        $out($r, $r['code']);

    case 'report':
        $r = Comments::report($id, (string) ($_POST['reason'] ?? ''), (string) ($_POST['note'] ?? ''), $actor);
        $out($r, $r['code']);

    case 'edit':
        $r = Comments::edit($id, (string) ($_POST['body'] ?? ''), $actor);
        if ($r['ok']) {
            $ctx = $ctxForComment($id);
            $row = Comments::one($id, $actor);
            if ($ctx !== null && $row !== null) {
                $r['html'] = CommentView::item($row, $ctx);
                $r['hidden'] = $row['status'] !== 'approved';
            }
            $r['total'] = Comments::countApproved((int) \App\Database::scalar('SELECT article_id FROM comments WHERE id = :id', [':id' => $id]));
        }
        $out($r, $r['code']);

    case 'delete':
        $aid = (int) \App\Database::scalar('SELECT article_id FROM comments WHERE id = :id', [':id' => $id]);
        $r = Comments::remove($id, $actor);
        if ($r['ok']) {
            $ctx = $ctxFor($aid);
            $row = Comments::one($id, $actor);
            $hasKids = (int) \App\Database::scalar("SELECT COUNT(*) FROM comments WHERE parent_id = :id AND status IN ('approved','deleted')", [':id' => $id]) > 0;
            $r['prune'] = !$hasKids;
            if ($ctx !== null && $row !== null && $hasKids) {
                $r['html'] = CommentView::item($row, $ctx);
            }
            $r['total'] = Comments::countApproved($aid);
        }
        $out($r, $r['code']);

    default:
        $fail('Unknown action.', 400);
}
