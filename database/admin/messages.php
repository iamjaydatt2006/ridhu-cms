<?php

declare(strict_types=1);

/**
 * Messages from the website contact form: server-side search, Unread / Read filters and pages; reading a message,
 * marking it read or unread, deleting it, bulk actions (bulk.js), and replying by email (App\Mailer: SMTP from
 * config/config.php, else PHP mail()). Every reply attempt is recorded with the real result of the mail transport.
 * Works without JavaScript (links and forms); messages.js opens messages in place and posts with fetch.
 */
require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\ContactMessages;
use App\Mailer;

Auth::requirePermission('messages');

$isAjax = (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch');

$filter = (string) ($_GET['f'] ?? 'all');
$filter = isset(ContactMessages::FILTERS[$filter]) ? $filter : 'all';
$q = trim(mb_substr((string) ($_GET['q'] ?? ''), 0, 100));
$listUrl = static function (array $over = []) use ($filter, $q): string {
    $p = array_merge(['f' => $filter !== 'all' ? $filter : '', 'q' => $q, 'page' => (string) max(1, (int) ($_GET['page'] ?? 1)), 'per_page' => (string) ($_GET['per_page'] ?? '')], $over);
    if ((int) ($p['page'] ?? 1) <= 1) { unset($p['page']); }
    $p = array_filter($p, static fn ($v): bool => $v !== '' && $v !== null);
    return 'messages.php' . ($p !== [] ? '?' . http_build_query($p) : '');
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');
    $id     = (int) ($_POST['id'] ?? 0);
    $ok     = true;
    $msg    = '';
    $extra  = [];
    switch ($action) {
        case 'read':   $ok = $id > 0 && ContactMessages::markRead($id);   $msg = $ok ? 'Marked as read.' : 'This message no longer exists.'; break;
        case 'unread': $ok = $id > 0 && ContactMessages::markUnread($id); $msg = $ok ? 'Marked as unread.' : 'This message no longer exists.'; break;
        case 'delete': $ok = ContactMessages::delete($id);                $msg = $ok ? 'Message deleted.' : 'This message was already deleted.'; break;
        case 'read_all':
            $n = ContactMessages::markAllRead();
            $msg = $n > 0 ? number_format($n) . ' message' . ($n === 1 ? '' : 's') . ' marked as read.' : 'Every message was already read.';
            break;
        case 'delete_read':
            $n = ContactMessages::deleteRead();
            $msg = number_format($n) . ' read message' . ($n === 1 ? '' : 's') . ' deleted.';
            break;
        case 'reply':
            $r = ContactMessages::reply($id, (string) ($_POST['subject'] ?? ''), (string) ($_POST['body'] ?? ''), Auth::id());
            $ok = $r['ok'];
            $msg = $ok ? ($r['transport'] === 'mail'
                    ? 'Reply handed to the server\'s mail program (PHP mail()). It cannot confirm delivery; set an SMTP server in config/config.php for confirmed sending.'
                    : 'Reply sent: the mail server accepted it for delivery.')
                : 'The reply was not sent. ' . $r['error'];
            $extra = ['replies' => array_map(static fn (array $x): array => [
                'status' => $x['status'], 'subject' => $x['subject'], 'body' => $x['body'], 'error' => $x['error'], 'by' => (string) ($x['user_name'] ?? ''),
                'when' => fmt_date((string) $x['created_at'], 'M j, Y · g:i A'),
            ], ContactMessages::replies($id))];
            break;
        default:
            $ok = false;
            $msg = 'Unknown action.';
    }
    if ($isAjax) {
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        http_response_code($ok ? 200 : 422);
        echo json_encode(['ok' => $ok, 'message' => $msg, 'unread' => ContactMessages::unreadCount(), 'counts' => ContactMessages::counts($q)] + $extra, JSON_UNESCAPED_UNICODE);
        exit;
    }
    $_SESSION[$ok ? '_admin_flash' : '_admin_err'] = $msg;
    $back = (string) ($_POST['back'] ?? '');
    redirect(base_url('admin/' . (preg_match('#^messages\.php(\?[A-Za-z0-9_\-=&%.+]*)?$#', $back) ? $back : 'messages.php')));
}

$counts = ContactMessages::counts($q);
$total  = $counts[$filter];
$pg     = paginate($total, 20, [20, 50, 100]);
$rows   = ContactMessages::search($filter, $q, $pg['per_page'], $pg['offset']);
$selId  = (int) ($_GET['id'] ?? 0);
$sel    = null;
foreach ($rows as $r) { if ((int) $r['id'] === $selId) { $sel = $r; } }
if ($selId > 0 && $sel === null) {                         // a message from another page or filter, opened by its link
    $sel = ContactMessages::find($selId);
}
if ($sel !== null && (int) $sel['is_read'] === 0) {         // opening a message marks it read
    ContactMessages::markRead((int) $sel['id']);
    $sel['is_read'] = 1;
    foreach ($rows as &$r) { if ((int) $r['id'] === (int) $sel['id']) { $r['is_read'] = 1; } }
    unset($r);
    $counts = ContactMessages::counts($q);
}
$repliesBy = [];
$ids = array_map(static fn ($m) => (int) $m['id'], $rows);
if ($sel !== null && !in_array((int) $sel['id'], $ids, true)) { $ids[] = (int) $sel['id']; }
if ($ids !== []) {
    foreach (App\Database::select('SELECT r.message_id, r.subject, r.body, r.status, r.error, r.created_at, u.name AS user_name FROM contact_message_replies r LEFT JOIN users u ON u.id = r.user_id
                                    WHERE r.message_id IN (' . implode(',', $ids) . ') ORDER BY r.id ASC') as $rp) {
        $repliesBy[(int) $rp['message_id']][] = $rp;
    }
}
$bulk   = bulk_resource('messages');
$bulkStates = bulk_states($bulk, array_map(static fn ($m) => (int) $m['id'], $rows));
$unread = ContactMessages::unreadCount();
$all    = ContactMessages::count();
$flash  = $_SESSION['_admin_flash'] ?? null;
$ferr   = $_SESSION['_admin_err'] ?? null;
unset($_SESSION['_admin_flash'], $_SESSION['_admin_err']);
$here   = $listUrl();

$adminTitle  = 'Messages';
$adminActive = 'messages';
require __DIR__ . '/includes/head.php';

$initial = static function (string $n): string {
    $n = trim($n);
    return $n === '' ? '?' : mb_strtoupper(mb_substr($n, 0, 1));
};
$snippet = static function (string $t, int $n = 110): string {
    $t = trim((string) preg_replace('/\s+/u', ' ', $t));
    return mb_strlen($t) > $n ? mb_substr($t, 0, $n) . '…' : $t;
};
/** The message view (also used as the template of each list item). */
$detail = static function (array $m, array $replies) use ($initial, $here): string {
    $subj = ($m['subject'] ?? '') !== '' ? (string) $m['subject'] : '(no subject)';
    $when = (string) $m['created_at'];
    $iso  = date('c', (int) strtotime($when));
    $id   = (int) $m['id'];
    $read = (int) $m['is_read'] === 1;
    $valid = (bool) filter_var((string) $m['email'], FILTER_VALIDATE_EMAIL);
    ob_start(); ?>
    <article class="iv" data-id="<?= $id ?>" aria-labelledby="iv-h-<?= $id ?>">
      <div class="iv-head">
        <a class="btn ghost sm iv-back" href="<?= e($here) ?>" data-back><i class="fa-solid fa-arrow-left" aria-hidden="true"></i>Back to messages</a>
        <h2 id="iv-h-<?= $id ?>" tabindex="-1"><?= e($subj) ?></h2>
        <div class="iv-from">
          <span class="av" aria-hidden="true"><?= e($initial((string) $m['name'])) ?></span>
          <div><b><?= e((string) $m['name']) ?></b>
            <div class="iv-meta"><?php if ($valid): ?><a href="mailto:<?= e((string) $m['email']) ?>"><?= e((string) $m['email']) ?></a><?php else: ?><span><?= e((string) $m['email']) ?> <small>(not a valid address)</small></span><?php endif; ?>
              <time datetime="<?= e($iso) ?>"><?= e(fmt_date($when, 'M j, Y · g:i A')) ?></time></div>
          </div>
        </div>
        <div class="iv-act">
          <button type="button" class="btn js-reply"<?= $valid ? '' : ' disabled title="The sender did not leave a valid email address"' ?>><i class="fa-solid fa-reply" aria-hidden="true"></i>Reply</button>
          <form method="post" action="messages.php"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="back" value="<?= e($here) ?>">
            <button type="submit" class="btn ghost js-toggle-read" name="action" value="<?= $read ? 'unread' : 'read' ?>"><i class="fa-solid <?= $read ? 'fa-envelope' : 'fa-envelope-open' ?>" aria-hidden="true"></i><span><?= $read ? 'Mark unread' : 'Mark read' ?></span></button></form>
          <form method="post" action="messages.php" data-confirm="Delete this message from <?= e((string) $m['name']) ?>? This cannot be undone." data-danger><?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="back" value="<?= e($here) ?>">
            <button type="submit" class="btn danger js-del" name="action" value="delete" data-confirm-ok="Delete"><i class="fa-solid fa-trash" aria-hidden="true"></i>Delete</button></form>
        </div>
      </div>
      <div class="iv-body"><?= e((string) $m['body']) ?></div>
      <section class="iv-replies" aria-label="Replies"<?= $replies === [] ? ' hidden' : '' ?>>
        <h3>Replies</h3>
        <ol class="iv-rlist">
          <?php foreach ($replies as $rp): ?>
          <li class="iv-r <?= $rp['status'] === 'sent' ? 'is-sent' : 'is-failed' ?>">
            <div class="iv-r-h"><b><?= $rp['status'] === 'sent' ? 'Sent' : 'Not sent' ?></b> · <?= e(fmt_date((string) $rp['created_at'], 'M j, Y · g:i A')) ?><?= ($rp['user_name'] ?? '') !== '' ? ' · by ' . e((string) $rp['user_name']) : '' ?></div>
            <?php if ($rp['status'] !== 'sent' && $rp['error']): ?><p class="iv-r-err"><?= e((string) $rp['error']) ?></p><?php endif; ?>
            <p class="iv-r-s"><?= e((string) $rp['subject']) ?></p>
            <div class="iv-r-b"><?= e((string) $rp['body']) ?></div>
          </li>
          <?php endforeach; ?>
        </ol>
      </section>
      <?php if ($valid): ?>
      <form method="post" action="messages.php" class="iv-reply" data-reply-form id="rp-f-<?= $id ?>">
        <?= csrf_field() ?><input type="hidden" name="action" value="reply"><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="back" value="<?= e($here . (str_contains($here, '?') ? '&' : '?') . 'id=' . $id) ?>">
        <h3>Reply to <?= e((string) $m['name']) ?></h3>
        <div class="field"><label for="rp-to-<?= $id ?>">To</label><input id="rp-to-<?= $id ?>" type="email" value="<?= e((string) $m['email']) ?>" readonly></div>
        <div class="field"><label for="rp-s-<?= $id ?>">Subject</label><input id="rp-s-<?= $id ?>" name="subject" maxlength="200" required value="<?= e(str_starts_with(mb_strtolower($subj), 're:') ? $subj : 'Re: ' . $subj) ?>"></div>
        <div class="field"><label for="rp-b-<?= $id ?>">Message</label><textarea id="rp-b-<?= $id ?>" name="body" rows="7" maxlength="20000" required></textarea>
          <p class="hint">Their message is quoted below your reply. Sent with <?= e(Mailer::describe()) ?>.</p></div>
        <p class="iv-reply-st" role="status" aria-live="polite"></p>
        <div class="iv-reply-act">
          <button type="button" class="btn ghost js-reply-cancel">Cancel</button>
          <button type="submit" class="btn"><i class="fa-solid fa-paper-plane" aria-hidden="true"></i>Send reply</button>
        </div>
      </form>
      <?php endif; ?>
    </article>
    <?php
    return (string) ob_get_clean();
};
?>
<div class="page-head">
  <div>
    <h1><i class="fa-solid fa-envelope" aria-hidden="true"></i>Messages</h1>
    <p><span id="msgCount"><?= number_format($all) ?> message<?= $all === 1 ? '' : 's' ?></span> &middot; <span id="unreadCount"><?= number_format($unread) ?></span> unread &middot; from the website contact form</p>
  </div>
  <?php if ($all > 0): ?>
  <div class="page-actions">
    <form method="post" data-confirm="Mark every unread message as read?"><?= csrf_field() ?><input type="hidden" name="action" value="read_all"><input type="hidden" name="back" value="<?= e($here) ?>"><button class="btn ghost" type="submit" data-confirm-ok="Mark all as read"<?= $unread === 0 ? ' disabled' : '' ?>><i class="fa-solid fa-check-double" aria-hidden="true"></i>Mark all as read</button></form>
    <form method="post" data-confirm="Delete all <?= number_format($all - $unread) ?> read messages permanently? Unread messages are kept. This cannot be undone." data-danger><?= csrf_field() ?><input type="hidden" name="action" value="delete_read"><input type="hidden" name="back" value="<?= e($here) ?>"><button class="btn danger" type="submit" data-confirm-ok="Delete read messages"<?= $all - $unread === 0 ? ' disabled' : '' ?>><i class="fa-solid fa-trash" aria-hidden="true"></i>Delete read</button></form>
  </div>
  <?php endif; ?>
</div>

<?php if ($flash !== null && $flash !== ''): ?><div class="alert alert-success" role="status"><?= e((string) $flash) ?></div><?php endif; ?>
<?php if ($ferr !== null && $ferr !== ''): ?><div class="alert alert-danger" role="alert"><?= e((string) $ferr) ?></div><?php endif; ?>

<?php if ($all === 0): ?>
  <div class="panel"><div class="empty"><i class="fa-solid fa-envelope-open" aria-hidden="true"></i><p>No messages yet. Submissions from the Contact form will appear here.</p></div></div>
<?php else: ?>
<?= bulk_toolbar($bulk, ['status' => $filter !== 'all' ? $filter : '', 'q' => $q], $total) ?>

<div class="inbox<?= $sel !== null ? ' open' : '' ?>" id="inbox" data-csrf="<?= e(csrf_token()) ?>">
  <section class="inbox-list" aria-label="Inbox">
    <form class="inbox-tools" method="get" action="messages.php" role="search">
      <?php if ($filter !== 'all'): ?><input type="hidden" name="f" value="<?= e($filter) ?>"><?php endif; ?>
      <label class="search-field"><span class="sr-only">Search messages</span><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
        <input type="search" name="q" id="mSearch" value="<?= e($q) ?>" placeholder="Search name, email, subject, text…" autocomplete="off" maxlength="100"></label>
      <button class="btn ghost sm" type="submit">Search</button>
    </form>
    <nav class="inbox-tabs" aria-label="Filter messages">
      <?php foreach (ContactMessages::FILTERS as $fk => $fl): ?>
      <a href="<?= e($listUrl(['f' => $fk === 'all' ? '' : $fk, 'page' => ''])) ?>"<?= $filter === $fk ? ' aria-current="page"' : '' ?> data-f="<?= $fk ?>"><?= e($fl) ?> <span class="count" id="tab-<?= $fk ?>"><?= number_format($counts[$fk]) ?></span></a>
      <?php endforeach; ?>
    </nav>
    <?php if ($q !== ''): ?><p class="inbox-note"><?= number_format($total) ?> result<?= $total === 1 ? '' : 's' ?> for “<?= e($q) ?>” · <a href="<?= e($listUrl(['q' => '', 'page' => ''])) ?>">Clear search</a></p><?php endif; ?>
    <ul class="inbox-items" id="mList" aria-label="Messages">
      <?php foreach ($rows as $m):
          $isRead = (int) $m['is_read'] === 1;
          $subj   = ($m['subject'] ?? '') !== '' ? (string) $m['subject'] : '(no subject)';
          $when   = (string) $m['created_at'];
          $mid    = (int) $m['id'];
          $isSel  = $sel !== null && (int) $sel['id'] === $mid;
      ?>
      <li class="bulk-row">
        <?php if ($bulk !== null): ?><span class="im-ck"><?= bulk_check($bulk, $mid, $bulkStates, 'message from ' . $m['name']) ?></span><?php endif; ?>
        <a class="im <?= $isRead ? 'read' : 'unread' ?><?= $isSel ? ' is-active' : '' ?>" href="<?= e($here . (str_contains($here, '?') ? '&' : '?') . 'id=' . $mid) ?>" data-id="<?= $mid ?>" data-read="<?= $isRead ? 1 : 0 ?>"<?= $isSel ? ' aria-current="true"' : '' ?>>
          <span class="av" aria-hidden="true"><?= e($initial((string) $m['name'])) ?></span>
          <span class="tx">
            <span class="r1">
              <span class="nm"><i class="ud" aria-hidden="true"></i><span><?= e((string) $m['name']) ?></span><?php if (!$isRead): ?><span class="sr-only"> (unread)</span><?php endif; ?></span>
              <time class="dt" datetime="<?= e(date('c', (int) strtotime($when))) ?>"><?= e(fmt_date($when, date('Y', (int) strtotime($when)) === date('Y') ? 'M j' : 'M j, Y')) ?></time>
            </span>
            <span class="sj"><?= e($subj) ?><?php if ((int) $m['replies'] > 0): ?> <span class="im-replied" title="Replied"><i class="fa-solid fa-reply" aria-hidden="true"></i><span class="sr-only">(replied)</span></span><?php endif; ?></span>
            <span class="sn"><?= e($snippet((string) $m['body'])) ?></span>
          </span>
        </a>
        <template class="full"><?= $detail($m, $repliesBy[$mid] ?? []) ?></template>
      </li>
      <?php endforeach; ?>
      <?php if ($rows === []): ?>
      <li class="empty"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i><p><?= $q !== '' ? 'No messages match “' . e($q) . '”.' : ($filter === 'unread' ? 'No unread messages.' : ($filter === 'read' ? 'No read messages.' : 'No messages.')) ?></p></li>
      <?php endif; ?>
    </ul>
    <?php $saveId = $_GET['id'] ?? null; unset($_GET['id']); ?>
    <div class="inbox-pager"><?= admin_pager_bar($pg, 'messages.php', 'messages', [20, 50, 100]) ?></div>
    <?php if ($saveId !== null) { $_GET['id'] = $saveId; } ?>
  </section>
  <section class="inbox-view" id="mView" aria-label="Message">
    <div class="iv-empty" id="mPlaceholder"<?= $sel !== null ? ' hidden' : '' ?>><i class="fa-solid fa-envelope-open" aria-hidden="true"></i><p>Select a message to read it.</p></div>
    <div id="mDetail"><?= $sel !== null ? $detail($sel, $repliesBy[(int) $sel['id']] ?? []) : '' ?></div>
  </section>
</div>
<script src="messages.js?v=<?= (int) @filemtime(__DIR__ . '/messages.js') ?>" defer></script>
<?php endif; ?>
<?php require __DIR__ . '/includes/foot.php';
