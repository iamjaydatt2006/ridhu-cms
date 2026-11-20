<?php

declare(strict_types=1);

/**
 * JSON for the live blog admin (live-admin.js): quick updates and update actions without a page reload.
 * Signed-in staff with the "live" permission who may write on the live blog; every POST needs the admin CSRF
 * token (X-CSRF header) and is rate-limited per user. Answers {ok, message, list (HTML), counts} or {ok:false, error}.
 *
 *   GET  ?action=list&article_id=N                     the update list (HTML)
 *   POST action=save  article_id, op (publish|draft|schedule|submit), heading, body (plain text), type,
 *                     is_important, image, image_alt, scheduled_for, client_token (32 hex: a resubmission creates nothing)
 *   POST action=op    article_id, uid, op (pin|unpin|up|down|publish_one|unpublish|delete|push)
 *   POST action=state article_id, state (upcoming|live|paused|ended)
 */

require __DIR__ . '/includes/guard.php';
require __DIR__ . '/includes/live-ui.php';

use App\Articles;
use App\Auth;
use App\LiveBlogs;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$out = static function (array $d, int $code = 200): never {
    http_response_code($code);
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};
$fail = static function (string $msg, int $code = 400) use ($out): never {   // a closure: PHP 8.1 rejects "never" on arrow functions
    $out(['ok' => false, 'error' => $msg], $code);
};

if (!Auth::can('live')) {
    $fail('You do not have permission to write live updates.', 403);
}
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$in = $method === 'POST' ? (json_decode((string) file_get_contents('php://input'), true) ?: $_POST) : $_GET;
if (!is_array($in)) {
    $fail('Bad request.');
}
if ($method === 'POST') {
    if (!csrf_verify((string) ($_SERVER['HTTP_X_CSRF'] ?? ($in['_csrf'] ?? '')))) {
        $fail('Your session expired. Reload the page.', 419);
    }
    // at most 60 changes a minute per person: generous for live coverage, stops a runaway script
    $key = 'live_rl_' . (int) Auth::id();
    $now = time();
    $hits = array_values(array_filter((array) (App\Cache::get($key) ?? []), static fn ($t): bool => $t > $now - 60));
    if (count($hits) >= 60) {
        header('Retry-After: 30');
        $fail('Too many changes in a minute. Please wait a moment.', 429);
    }
    $hits[] = $now;
    App\Cache::put($key, $hits, 60);
}

$id = (int) ($in['article_id'] ?? 0);
$blog = $id > 0 ? Articles::adminFind($id) : null;
if ($blog === null || ($blog['type'] ?? '') !== 'live_blog') {
    $fail('Live blog not found.', 404);
}
$meta = LiveBlogs::meta($id);
if (!lu_can_write($blog, $meta)) {
    $fail('You are not on the team of this live blog.', 403);
}
$canPublish = Auth::can('live_publish');
$reply = static function (string $message, array $extra = []) use ($out, $id, $canPublish): never {
    $out(['ok' => true, 'message' => $message, 'list' => lu_list_html($id, $canPublish), 'published' => LiveBlogs::countPublished($id)] + $extra);
};

$action = (string) ($in['action'] ?? '');
if ($method === 'GET' && $action === 'list') {
    $reply('');
}
if ($method !== 'POST') {
    $fail('Use POST.', 405);
}

switch ($action) {
    case 'save':
        $op = (string) ($in['op'] ?? '');
        $str = static fn (string $k): string => is_string($in[$k] ?? null) ? (string) $in[$k] : '';
        $form = [
            'type' => $str('type'), 'heading' => $str('heading'), 'body' => LiveBlogs::textToHtml($str('body')),
            'image' => $str('image'), 'image_alt' => $str('image_alt'), 'is_important' => !empty($in['is_important']) ? 1 : 0,
            'scheduled_for' => $str('scheduled_for'), 'client_token' => $str('client_token'),
        ];
        $res = LiveBlogs::saveUpdate($id, 0, $form, $op, (int) Auth::id(), $canPublish);
        if (!$res['ok']) {
            $out(['ok' => false, 'error' => implode(' ', $res['errors']), 'errors' => $res['errors']], 422);
        }
        $msg = match ($res['status']) {
            'published' => 'Published. Readers see it within ' . (int) ($meta['refresh_seconds'] ?: LiveBlogs::settings()['refresh']) . ' seconds.',
            'scheduled' => 'Scheduled.',
            'pending'   => 'Sent to an editor for approval.',
            default     => 'Draft saved.',
        };
        if (!empty($res['duplicate'])) {
            $msg = 'Already saved (the same submission arrived twice).';
        } elseif ($res['status'] === 'published' && $blog['status'] !== 'published') {
            $msg .= ' The live blog itself is not published yet, so readers cannot see it.';
        }
        $reply($msg, ['id' => $res['id'], 'status' => $res['status'], 'duplicate' => !empty($res['duplicate'])]);

    case 'op':
        $op = (string) ($in['op'] ?? '');
        $uid = (int) ($in['uid'] ?? 0);
        $target = LiveBlogs::findUpdate($uid);
        if ($target === null || (int) $target['article_id'] !== $id || $target['status'] === 'deleted') {
            $fail('That update no longer exists.', 404);
        }
        $mine = (int) $target['author_id'] === (int) Auth::id();
        if (!$canPublish && !($op === 'delete' && $mine && $target['status'] !== 'published')) {
            $fail('This needs the "Publish live updates" permission.', 403);
        }
        if ($op === 'push') {
            if (!Auth::can('push')) {
                $fail('Sending push notifications needs the Push permission.', 403);
            }
            $r = LiveBlogs::pushUpdate($uid);
            $r['ok'] ? $reply($r['message'], ['push_id' => $r['id']]) : $fail($r['message'], 409);
        }
        $err = match ($op) {
            'up', 'down' => LiveBlogs::move($uid, $op, (int) Auth::id()),
            'pin', 'unpin', 'delete', 'unpublish' => LiveBlogs::act($uid, $op, (int) Auth::id(), $canPublish),
            'publish_one' => LiveBlogs::act($uid, 'publish', (int) Auth::id(), $canPublish),
            default => 'Unknown action.',
        };
        if ($err !== '') {
            $fail($err, 409);
        }
        $reply(['pin' => 'Pinned to the top.', 'unpin' => 'Unpinned.', 'up' => 'Moved up.', 'down' => 'Moved down.', 'delete' => 'Deleted.',
                'unpublish' => 'Taken off the live blog (now a draft).', 'publish_one' => 'Published.'][$op]);

    case 'state':
        if (!$canPublish) {
            $fail('Changing the coverage state needs the "Publish live updates" permission.', 403);
        }
        $state = (string) ($in['state'] ?? '');
        $err = LiveBlogs::setState($id, $state, (int) Auth::id());
        if ($err !== '') {
            $fail($err, 422);
        }
        $reply('Coverage is now: ' . (LiveBlogs::STATES[$state] ?? $state) . '.', ['state' => $state]);

    default:
        $fail('Unknown action.');
}
