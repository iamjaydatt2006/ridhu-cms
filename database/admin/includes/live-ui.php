<?php

declare(strict_types=1);

defined('APP_ROOT') || exit;   // a page fragment: only included by admin pages (after includes/guard.php)

/**
 * Live blog admin pieces shared by Live updates (live-updates.php), the live blog editor (article-edit.php) and the
 * JSON endpoint (live-api.php), so the page and the AJAX answers render the same markup.
 *
 *   lu_can_write($blog, $meta)               may the signed-in user write updates on this live blog?
 *   lu_quick_form($id, $meta, $canPublish)  the Quick update box (live-admin.js sends it with fetch; works without JS too)
 *   lu_list_html($id, $canPublish)          the list of updates with their actions
 */

use App\Auth;
use App\LiveBlogs;

/** Admins and editors: every live blog. Reporters and authors: their own, or one whose team they are on. */
function lu_can_write(array $blog, array $meta): bool
{
    if (!Auth::can('live')) {
        return false;
    }
    if (!Auth::isContributor()) {
        return true;
    }
    // their own live blog, or one linked to an editorial team they are a member of (App\EditorialTeams)
    return (int) $blog['author_id'] === (int) Auth::id() || App\EditorialTeams::isMember((int) $blog['id'], (int) Auth::id());
}

function lu_status_pill(string $s): string
{
    return match ($s) {
        'published' => '<span class="pill p-pub">Published</span>', 'scheduled' => '<span class="pill p-pend">Scheduled</span>',
        'pending' => '<span class="pill p-pend">Waiting for approval</span>', default => '<span class="pill p-draft">Draft</span>',
    };
}

/** The Quick update box. Posts to live-updates.php without JavaScript; live-admin.js sends it to live-api.php. */
function lu_quick_form(int $articleId, array $meta, bool $canPublish): string
{
    $auto = (int) ($meta['auto_publish'] ?? 1) === 1 && $canPublish;
    $types = '';
    foreach (LiveBlogs::TYPES as $k => $l) {
        $types .= '<option value="' . e($k) . '">' . e($l) . '</option>';
    }
    $btn = static fn (string $op, string $label, string $icon, bool $primary): string =>
        '<button class="btn' . ($primary ? '' : ' ghost') . '" type="submit" name="op" value="' . $op . '"' . ($primary ? ' data-primary' : '') . '><i class="fa-solid ' . $icon . '" aria-hidden="true"></i>' . e($label) . '</button>';
    $buttons = $canPublish
        ? ($auto ? $btn('publish', 'Publish now', 'fa-paper-plane', true) . $btn('draft', 'Save draft', 'fa-floppy-disk', false)
                 : $btn('draft', 'Save draft', 'fa-floppy-disk', true) . $btn('publish', 'Publish now', 'fa-paper-plane', false))
          . $btn('schedule', 'Schedule', 'fa-clock', false)
        : $btn('submit', 'Send for approval', 'fa-paper-plane', true) . $btn('draft', 'Save draft', 'fa-floppy-disk', false);
    $sched = $canPublish
        ? '<label class="f-label lq-sched">Schedule for<input type="datetime-local" name="scheduled_for" data-lq-sched></label>'
        : '';
    $token = bin2hex(random_bytes(16));
    return '<form method="post" action="live-updates.php?id=' . $articleId . '" class="lq form-stack" data-live-quick data-article="' . $articleId . '" novalidate>'
        . csrf_field()
        . '<input type="hidden" name="article_id" value="' . $articleId . '"><input type="hidden" name="quick" value="1">'
        . '<input type="hidden" name="client_token" value="' . $token . '" data-lq-token>'
        . '<div class="lq-row"><label class="f-label">Type<select name="type">' . $types . '</select></label>'
        . '<label class="ep-check lq-imp"><input type="checkbox" name="is_important" value="1"> Important</label></div>'
        . '<label class="f-label">Heading (optional)<input name="heading" maxlength="200" autocomplete="off" placeholder="e.g. Counting begins in 543 seats"></label>'
        . '<label class="f-label">Update<textarea name="body" rows="5" required aria-describedby="lq-help-' . $articleId . '" placeholder="What happened? A blank line starts a new paragraph."></textarea></label>'
        . '<details class="lq-more"><summary>Photo' . ($canPublish ? ' and schedule' : '') . '</summary><div class="form-stack">'
        . '<div class="lq-img"><label class="f-label">Image<input id="lq-img-' . $articleId . '" name="image" maxlength="255" placeholder="Pick or upload"></label>'
        . '<button type="button" class="btn ghost media-pick-btn" data-target="#lq-img-' . $articleId . '"><i class="fa-solid fa-images" aria-hidden="true"></i>Media</button></div>'
        . '<label class="f-label">Alternative text (required with an image)<input name="image_alt" maxlength="255"></label>'
        . $sched . '</div></details>'
        . '<p class="hint" id="lq-help-' . $articleId . '">' . ($canPublish ? ($auto ? '“Publish now” is the default for this live blog. ' : 'This live blog saves quick updates as drafts by default. ') : '')
        . 'Press Ctrl+Enter to ' . ($auto ? 'publish' : ($canPublish ? 'save' : 'send')) . '. For formatting, embeds and sources use the full editor.</p>'
        . '<div class="lu-actions">' . $buttons . '</div>'
        . '<p class="lq-msg" role="status" aria-live="polite" data-lq-msg></p>'
        . '</form>';
}

/** One action button inside an update's action form. */
function lu_op_button(string $op, string $label, string $icon, int $uid, string $cls = 'ghost', string $confirm = '', bool $iconOnly = false): string
{
    return '<button class="btn sm ' . $cls . '" type="submit" name="op" value="' . e($op) . '"' . ($confirm !== '' ? ' data-confirm="' . e($confirm) . '"' : '')
        . ($iconOnly ? ' title="' . e($label) . '"' : '') . '><i class="fa-solid ' . $icon . '" aria-hidden="true"></i>'
        . ($iconOnly ? '<span class="sr-only">' . e($label) . ' update ' . $uid . '</span>' : e($label) . '<span class="sr-only"> update ' . $uid . '</span>') . '</button>';
}

/** The list of updates with their actions (pin, move, publish, unpublish, push, delete). */
function lu_list_html(int $articleId, bool $canPublish): string
{
    $updates = LiveBlogs::adminUpdates($articleId);
    $canPush = $canPublish && Auth::can('push') && App\Push\Config::enabled();
    // first / last movable (published, unpinned) update: no "up" on the first, no "down" on the last
    $movable = array_values(array_filter($updates, static fn (array $u): bool => $u['status'] === 'published' && !(int) $u['is_pinned']));
    $firstId = (int) ($movable[0]['id'] ?? 0);
    $lastId = (int) ($movable[count($movable) - 1]['id'] ?? 0);
    $h = '<ol class="lu-list" data-lu-list data-count="' . count($updates) . '">';
    if ($updates === []) {
        $h .= '<li class="muted lu-empty">No updates yet. The first one appears at the top of the live blog.</li>';
    }
    foreach ($updates as $u) {
        $uid = (int) $u['id'];
        $mine = (int) $u['author_id'] === (int) Auth::id();
        $pub = $u['status'] === 'published';
        $when = match ($u['status']) {
            'published' => e(date('j M, g:i A', (int) strtotime((string) $u['published_at']))) . ($u['modified_at'] ? ' · edited ' . e(date('g:i A', (int) strtotime((string) $u['modified_at']))) : ''),
            'scheduled' => 'for ' . e(date('j M, g:i A', (int) strtotime((string) $u['scheduled_for']))),
            default     => 'created ' . e(date('j M, g:i A', (int) strtotime((string) $u['created_at']))),
        };
        $h .= '<li class="lu-item' . ($u['is_pinned'] ? ' is-pinned' : '') . '" id="lu-' . $uid . '" data-uid="' . $uid . '">';
        $h .= '<div class="lu-meta">' . lu_status_pill((string) $u['status'])
            . ($u['is_pinned'] ? '<span class="pill"><i class="fa-solid fa-thumbtack" aria-hidden="true"></i>Pinned</span>' : '')
            . ($u['is_important'] ? '<span class="pill p-rej">Important</span>' : '')
            . '<span class="pill">' . e(LiveBlogs::TYPES[$u['type']] ?? (string) $u['type']) . '</span>'
            . (!empty($u['push_id']) ? '<a class="pill" href="push-history.php?id=' . (int) $u['push_id'] . '"><i class="fa-solid fa-bell" aria-hidden="true"></i>Push #' . (int) $u['push_id'] . '</a>' : '')
            . '<span class="muted">' . $when . ' · ' . e((string) ($u['author_name'] ?? '')) . ($pub ? ' · <code>#update-' . $uid . '</code>' : '') . '</span></div>';
        $h .= '<p class="lu-title">' . e((string) ($u['heading'] ?: mb_strimwidth(trim(html_entity_decode(strip_tags((string) $u['body']), ENT_QUOTES | ENT_HTML5, 'UTF-8')), 0, 140, '…') ?: '(photo or video)')) . '</p>';
        $h .= '<div class="lu-acts">';
        if ($canPublish || ($mine && !$pub)) {
            $h .= '<a class="btn sm ghost" href="live-updates.php?id=' . $articleId . '&amp;edit=' . $uid . '#lu-compose-h"><i class="fa-solid fa-pen" aria-hidden="true"></i>Edit<span class="sr-only"> update ' . $uid . '</span></a>';
        }
        if ($canPublish || ($mine && !$pub)) {
            $h .= '<form method="post" action="live-updates.php?id=' . $articleId . '" data-lu-op>' . csrf_field()
                . '<input type="hidden" name="article_id" value="' . $articleId . '"><input type="hidden" name="uid" value="' . $uid . '">';
            if ($canPublish) {
                if ($pub) {
                    if (!$u['is_pinned']) {
                        if ($uid !== $firstId) { $h .= lu_op_button('up', 'Move up', 'fa-arrow-up', $uid, 'ghost', '', true); }
                        if ($uid !== $lastId) { $h .= lu_op_button('down', 'Move down', 'fa-arrow-down', $uid, 'ghost', '', true); }
                    }
                    $h .= lu_op_button($u['is_pinned'] ? 'unpin' : 'pin', $u['is_pinned'] ? 'Unpin' : 'Pin', 'fa-thumbtack', $uid);
                    if ($canPush && empty($u['push_id'])) {
                        $h .= lu_op_button('push', 'Send push', 'fa-bell', $uid, 'ghost', 'Send a push notification for this update to all subscribers? Each update can be sent once.');
                    }
                    $h .= lu_op_button('unpublish', 'Unpublish', 'fa-eye-slash', $uid, 'ghost', 'Take this update off the live blog? It becomes a draft.');
                } else {
                    $h .= lu_op_button('publish_one', 'Publish', 'fa-paper-plane', $uid, '');
                }
                $h .= lu_op_button('delete', 'Delete', 'fa-trash', $uid, 'danger', 'Delete this update? It disappears from the live blog.');
            } else {
                $h .= lu_op_button('delete', 'Delete', 'fa-trash', $uid, 'danger', 'Delete this draft?');
            }
            $h .= '</form>';
        }
        $h .= '</div></li>';
    }
    return $h . '</ol>';
}
