<?php

declare(strict_types=1);

/**
 * JSON endpoint of the newsroom collaboration system (collab.js). Signed-in staff only; every action checks on the
 * server that the person may open (or edit) the story; every POST needs the admin CSRF token (X-CSRF header, or
 * _csrf in the body for navigator.sendBeacon). Answers {ok:true,…} or {ok:false,error}.
 *
 *   POST beat               id, tab, dirty (0/1), activity, version     presence + what changed since: version, who saved,
 *                                                                          people here, open comments, unread notifications
 *   POST leave              id, tab                                      the tab closed
 *   POST autosave           id (0 = new story) | draft (key), base_version, fields, client {id, seq, rev, hash, source, force}
 *                                                                          the person's private working copy (Drafts::save):
 *                                                                          200 saved | 200 stale (ignored) | 409 conflict |
 *                                                                          429 throttled | 413 too large | 410 gone (a new
 *                                                                          story's key that was saved or discarded) | 403 | 419 | 500
 *   GET  draft              id | draft                                   the working copy (recovery)
 *   POST draft_discard      id | draft                                   (its last state is kept as a checkpoint)
 *   POST drafts_discard     keys (list of draft keys) | all=1            unsaved new stories of the signed-in person, for
 *                                                                          good (copy + checkpoints); never a saved story
 *   GET  checkpoint         cp                                           one of the person's own checkpoints (load into the editor)
 *   GET  token                                                           a fresh CSRF token for this session (after a sign-in)
 *   GET  comments           id, filter (open|all)
 *   POST comment            id, kind (comment|suggestion), body, anchor, from, to
 *   POST reply              comment_id, body
 *   POST comment_status     comment_id, status (resolved|open)
 *   POST accept             comment_id                                   apply a suggestion as a new version
 *   POST reject             comment_id, why
 *   GET  notifications      [unread=1]
 *   POST notif_read         ids (list) | all=1
 *   POST push_subscribe     endpoint, p256dh, auth                       staff browser push
 *   POST push_unsubscribe   endpoint
 */

require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Collab\Access;
use App\Collab\Drafts;
use App\Collab\Notes;
use App\Collab\Notify;
use App\Collab\Presence;
use App\Collab\Revisions;
use App\Database;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$out = static function (array $d, int $code = 200): never {
    http_response_code($code);
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};
$fail = static function (string $msg, int $code = 400) use ($out): never {   // a closure: PHP 8.1 rejects "never" on arrow functions
    $out(['ok' => false, 'error' => $msg], $code);
};

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$raw = $method === 'POST' ? (string) file_get_contents('php://input') : '';
if (strlen($raw) > Drafts::MAX_BYTES + 262144) {                 // refuse before decoding (the working copy limit plus room)
    $fail('This story is too large to autosave; press Save to keep your work.', 413);
}
$in = $method === 'POST' ? ((str_starts_with((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') ? json_decode($raw, true) : null) ?: $_POST) : $_GET;
$in = is_array($in) ? $in : [];
$action = (string) ($in['action'] ?? $_GET['action'] ?? '');

if ($method === 'POST' && !csrf_verify((string) ($_SERVER['HTTP_X_CSRF'] ?? ($in['_csrf'] ?? '')))) {
    $fail('Your session expired. Reload the page (your work is kept on this device).', 419);
}
$me = (int) Auth::id();
$meName = (string) (Auth::user()['name'] ?? '');
// release the session lock: heartbeats and autosaves must never queue behind each other or behind a save
session_write_close();

$story = static function (int $id) use ($fail): array {
    $a = $id > 0 ? Database::selectOne('SELECT id, title, status, author_id, version FROM articles WHERE id = :id', [':id' => $id]) : null;
    if ($a === null) {
        $fail('Story not found.', 404);
    }
    if (!Access::canOpen($id)) {
        $fail('You do not work on this story.', 403);
    }
    return $a;
};
/**
 * The working copy a request is about: [article id or null, draft key or null, current story version].
 * A story: the person must be able to open it, and to change it when $write. A new story: its draft key (32 hex);
 * every lookup is also scoped to the signed-in person, so a key never reaches anyone else's copy.
 */
$target = static function (array $in, bool $write) use ($story, $fail): array {
    $id = (int) ($in['id'] ?? 0);
    if ($id > 0) {
        $a = $story($id);
        if ($write && !Access::canEdit($a)) {
            $fail('You can read this story but not change it. Your changes are kept on this device.', 403);
        }
        return [$id, null, (int) $a['version']];
    }
    $key = (string) ($in['draft'] ?? '');
    if ($key !== '' && !preg_match('/^[a-f0-9]{32}$/', $key)) {
        $fail('Unknown working copy.', 422);
    }
    return [null, $key !== '' ? $key : null, 0];
};
$commentStory = static function (int $commentId) use ($story, $fail): array {
    $aid = (int) Database::scalar('SELECT article_id FROM article_comments WHERE id = :c', [':c' => $commentId]);
    if ($aid <= 0) {
        $fail('Comment not found.', 404);
    }
    return $story($aid);
};
$avatarUrl = static fn (string $a): string => avatar_url($a);   // '' → the initial (never another person's picture)
$commentJson = static function (array $c, array $article) use ($me, $avatarUrl): array {
    $canEdit = Access::canEdit($article);
    return [
        'id' => (int) $c['id'], 'kind' => (string) $c['kind'], 'status' => (string) $c['status'],
        'user' => (string) ($c['user_name'] ?? 'Former staff member'), 'avatar' => $avatarUrl((string) ($c['avatar'] ?? '')), 'mine' => (int) $c['user_id'] === $me,
        'body' => Notes::render((string) $c['body']), 'anchor' => (string) ($c['anchor_text'] ?? ''), 'anchor_key' => (string) ($c['anchor_key'] ?? ''),
        'from' => (string) ($c['suggest_from'] ?? ''), 'to' => (string) ($c['suggest_to'] ?? ''),
        'at' => date('c', (int) strtotime((string) $c['created_at'])), 'resolver' => (string) ($c['resolver_name'] ?? ''),
        'resolved_at' => $c['resolved_at'] ? date('c', (int) strtotime((string) $c['resolved_at'])) : '',
        'can_accept' => $c['kind'] === 'suggestion' && $c['status'] === 'open' && $canEdit,
        'replies' => array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'user' => (string) ($r['user_name'] ?? 'Former staff member'),
            'avatar' => $avatarUrl((string) ($r['avatar'] ?? '')), 'body' => Notes::render((string) $r['body']), 'at' => date('c', (int) strtotime((string) $r['created_at']))], $c['replies'] ?? []),
    ];
};

try {
    switch ($action) {
        case 'beat': {
            if ($method !== 'POST') { $fail('POST only.', 405); }
            $a = $story((int) ($in['id'] ?? 0));
            $id = (int) $a['id'];
            $tab = (string) ($in['tab'] ?? '');
            $last = Database::scalar('SELECT TIMESTAMPDIFF(SECOND, last_seen, NOW()) FROM article_presence WHERE article_id = :a AND user_id = :u AND tab = :t', [':a' => $id, ':u' => $me, ':t' => $tab]);
            if ($last === null || $last === false || (int) $last >= 4) {   // rate limit: one stored heartbeat per tab every 4 s (false = no row yet)
                Presence::beat($id, $me, $tab, !empty($in['dirty']), (string) ($in['activity'] ?? ''), (int) ($in['version'] ?? 0));
            }
            $latest = Revisions::latest($id);
            $people = Presence::here($id);
            foreach ($people as &$p) {
                $p['avatar'] = $avatarUrl($p['avatar']);
                $p['me'] = $p['user_id'] === $me;
            }
            unset($p);
            $out(['ok' => true, 'version' => (int) $a['version'], 'status' => (string) $a['status'],
                'latest' => $latest !== null ? ['version' => (int) $latest['version'], 'name' => (string) $latest['user_name'], 'user_id' => (int) $latest['user_id'], 'at' => date('c', (int) strtotime((string) $latest['created_at']))] : null,
                'people' => $people, 'comments_open' => Notes::openCount($id), 'unread' => Notify::unread($me), 'now' => date('c')]);
        }
        case 'leave': {
            if ($method !== 'POST') { $fail('POST only.', 405); }
            $id = (int) ($in['id'] ?? 0);
            if ($id > 0) {
                Presence::leave($id, $me, (string) ($in['tab'] ?? ''));
            }
            $out(['ok' => true]);
        }
        case 'autosave': {
            if ($method !== 'POST') { $fail('POST only.', 405); }
            [$aid, $key, $version] = $target($in, true);
            $fields = $in['fields'] ?? null;
            if (!is_array($fields) || $fields === []) {
                $fail('Nothing to save.', 422);
            }
            $client = is_array($in['client'] ?? null) ? $in['client'] : [];
            $r = Drafts::save($aid, $key, $me, max(0, (int) ($in['base_version'] ?? 0)), $fields, $client);
            $iso = static fn (string $t): string => $t !== '' ? date('c', (int) strtotime($t)) : '';
            $common = ['article_id' => $aid, 'draft_key' => $r['draft_key'], 'draft_id' => $r['draft_id'], 'rev' => $r['rev'], 'latest_version' => $version,
                'seq' => (int) ($client['seq'] ?? 0), 'client_hash' => (string) ($client['hash'] ?? '')];
            switch ($r['status']) {
                case 'saved':
                case 'unchanged':
                    $out(['ok' => true, 'success' => true, 'saved' => true, 'status' => 'saved', 'unchanged' => $r['status'] === 'unchanged',
                        'revision_id' => $r['checkpoint_id'], 'saved_at' => $iso($r['updated_at']), 'at' => $iso($r['updated_at']),
                        'message' => 'All changes saved.'] + $common);
                case 'stale':
                    $out(['ok' => true, 'success' => false, 'saved' => false, 'status' => 'stale', 'message' => 'A newer save of this tab was already stored; this one was ignored.'] + $common);
                case 'conflict':
                    $out(['ok' => false, 'success' => false, 'saved' => false, 'status' => 'conflict', 'server' => ['rev' => (int) $r['server']['rev'], 'at' => $iso((string) $r['server']['at'])],
                        'error' => 'Your working copy of this story was saved from another tab or device in the meantime. Nothing was overwritten.'] + $common, 409);
                case 'throttled':
                    header('Retry-After: 1');
                    $out(['ok' => false, 'success' => false, 'saved' => false, 'status' => 'throttled', 'retry_after' => 1, 'error' => 'Saving too often; trying again in a moment.'] + $common, 429);
                case 'too_large':
                    $out(['ok' => false, 'success' => false, 'saved' => false, 'status' => 'too_large', 'error' => 'This story is too large to autosave; press Save to keep your work.'] + $common, 413);
                case 'gone':
                    $out(['ok' => false, 'success' => false, 'saved' => false, 'status' => 'gone',
                        'error' => 'This story\'s autosaved copy was saved or discarded (perhaps in another tab). Nothing was written.'] + $common, 410);
            }
            $fail('Not saved.', 500);
        }
        case 'draft': {
            [$aid, $key] = $target($in, false);
            $d = Drafts::get($aid, $key, $me);
            $out(['ok' => true, 'draft' => $d === null ? null : ['fields' => $d['data'], 'base_version' => (int) $d['base_version'], 'rev' => (int) $d['rev'],
                'draft_key' => $d['draft_key'], 'client_hash' => (string) $d['client_hash'], 'at' => date('c', (int) strtotime((string) $d['updated_at']))]]);
        }
        case 'draft_discard': {
            if ($method !== 'POST') { $fail('POST only.', 405); }
            [$aid, $key] = $target($in, false);
            Drafts::discard($aid, $key, $me);
            $out(['ok' => true]);
        }
        case 'drafts_discard': {
            if ($method !== 'POST') { $fail('POST only.', 405); }
            $keys = null;
            if (empty($in['all'])) {
                $keys = array_values(array_filter((array) ($in['keys'] ?? []), 'is_string'));
                if ($keys === [] || count($keys) > 100) {
                    $fail('Choose the unsaved stories to discard.', 422);
                }
            }
            $removed = Drafts::discardForever($me, $keys);
            $out(['ok' => true, 'removed' => $removed, 'remaining' => count(Drafts::newStories($me))]);
        }
        case 'checkpoint': {
            $cp = Drafts::checkpointGet((int) ($in['cp'] ?? 0), $me);    // only the person's own checkpoints
            if ($cp === null) {
                $fail('Checkpoint not found.', 404);
            }
            if ($cp['article_id'] !== null) {
                $story((int) $cp['article_id']);
            }
            $out(['ok' => true, 'checkpoint' => ['id' => (int) $cp['id'], 'fields' => $cp['data'], 'base_version' => (int) $cp['base_version'],
                'source' => (string) $cp['source'], 'at' => date('c', (int) strtotime((string) $cp['created_at']))]]);
        }
        case 'token': {
            $out(['ok' => true, 'csrf' => csrf_token()]);
        }
        case 'comments': {
            $a = $story((int) ($in['id'] ?? 0));
            $all = ($in['filter'] ?? 'open') === 'all';
            $rows = Notes::list((int) $a['id']);
            if (!$all) {
                $rows = array_values(array_filter($rows, static fn (array $c): bool => $c['status'] === 'open'));
            }
            $out(['ok' => true, 'items' => array_map(static fn (array $c): array => $commentJson($c, $a), $rows), 'open' => Notes::openCount((int) $a['id'])]);
        }
        case 'comment': {
            if ($method !== 'POST') { $fail('POST only.', 405); }
            $a = $story((int) ($in['id'] ?? 0));
            $cid = Notes::add((int) $a['id'], ['kind' => (string) ($in['kind'] ?? 'comment'), 'body' => (string) ($in['body'] ?? ''),
                'anchor' => (string) ($in['anchor'] ?? ''), 'from' => (string) ($in['from'] ?? ''), 'to' => (string) ($in['to'] ?? '')]);
            $out(['ok' => true, 'id' => $cid]);
        }
        case 'reply': {
            if ($method !== 'POST') { $fail('POST only.', 405); }
            $cid = (int) ($in['comment_id'] ?? 0);
            $commentStory($cid);
            $out(['ok' => true, 'id' => Notes::reply($cid, (string) ($in['body'] ?? ''))]);
        }
        case 'comment_status': {
            if ($method !== 'POST') { $fail('POST only.', 405); }
            $cid = (int) ($in['comment_id'] ?? 0);
            $commentStory($cid);
            Notes::setStatus($cid, (string) ($in['status'] ?? 'open'));
            $out(['ok' => true]);
        }
        case 'accept': {
            if ($method !== 'POST') { $fail('POST only.', 405); }
            $cid = (int) ($in['comment_id'] ?? 0);
            $a = $commentStory($cid);
            if (!Access::canEdit($a)) {
                $fail('Only people who may change this story can accept suggestions.', 403);
            }
            $v = Notes::accept($cid);
            $out(['ok' => true, 'version' => $v]);
        }
        case 'reject': {
            if ($method !== 'POST') { $fail('POST only.', 405); }
            $cid = (int) ($in['comment_id'] ?? 0);
            $a = $commentStory($cid);
            if (!Access::canEdit($a)) {
                $fail('Only people who may change this story can reject suggestions.', 403);
            }
            Notes::reject($cid, (string) ($in['why'] ?? ''));
            $out(['ok' => true]);
        }
        case 'notifications': {
            $items = Notify::list($me, 15, 0, !empty($in['unread']));
            $out(['ok' => true, 'unread' => Notify::unread($me), 'items' => array_map(static fn (array $n): array => [
                'id' => (int) $n['id'], 'type' => (string) $n['type'], 'title' => (string) $n['title'], 'body' => (string) ($n['body'] ?? ''),
                'url' => base_url((string) $n['url']), 'read' => $n['read_at'] !== null, 'at' => date('c', (int) strtotime((string) $n['created_at'])),
            ], $items)]);
        }
        case 'notif_read': {
            if ($method !== 'POST') { $fail('POST only.', 405); }
            Notify::markRead($me, !empty($in['all']) ? null : array_map('intval', (array) ($in['ids'] ?? [])));
            $out(['ok' => true, 'unread' => Notify::unread($me)]);
        }
        case 'push_subscribe': {
            if ($method !== 'POST') { $fail('POST only.', 405); }
            $ok = Notify::subscribePush($me, (string) ($in['endpoint'] ?? ''), (string) ($in['p256dh'] ?? ''), (string) ($in['auth'] ?? ''), (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
            $ok ? $out(['ok' => true, 'devices' => Notify::pushDevices($me)]) : $fail('This browser’s push subscription was not accepted.');
        }
        case 'push_unsubscribe': {
            if ($method !== 'POST') { $fail('POST only.', 405); }
            Notify::unsubscribePush($me, (string) ($in['endpoint'] ?? ''));
            $out(['ok' => true, 'devices' => Notify::pushDevices($me)]);
        }
    }
    $fail('Unknown action.', 404);
} catch (\PDOException $e) {                  // a database error is not a message for the browser (SQL, table names)
    error_log('[collab-api] ' . $action . ': ' . $e->getMessage());
    $fail('The database did not answer. Your work is kept on this device; try again.', 503);
} catch (\RuntimeException $e) {
    $fail($e->getMessage(), 422);
} catch (\Throwable $e) {
    error_log('[collab-api] ' . $action . ': ' . $e->getMessage());
    $fail('Something went wrong on the server. Your work is kept on this device; try again.', 500);
}
