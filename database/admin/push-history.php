<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';
require __DIR__ . '/includes/push-ui.php';

use App\Auth;
use App\Push\Notifications;
use App\Push\Schema;
use App\Push\Sender;
use App\Push\Subscribers;

Auth::requirePermission('push');
Schema::ready();

// actions on one notification
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $nid = (int) ($_POST['id'] ?? 0);
    $act = (string) ($_POST['action'] ?? '');
    $msg = null;
    $err = null;
    switch ($act) {
        case 'approve':
            if (Notifications::approve($nid)) { Sender::kick(); $msg = 'Approved. The notification is being sent (or waits for its scheduled time).'; } else { $err = 'This notification is no longer waiting for approval.'; }
            break;
        case 'cancel':
            $msg = Notifications::cancel($nid) ? 'Cancelled. Nothing more is sent.' : null;
            $err = $msg ? null : 'Only notifications that have not finished can be cancelled.';
            break;
        case 'retry':
            $n = Notifications::retryFailed($nid);
            if ($n > 0) { Sender::kick(); }
            $msg = $n > 0 ? "Retrying $n failed deliver" . ($n === 1 ? 'y' : 'ies') . '.' : null;
            $err = $msg ? null : 'There are no failed deliveries to active subscriptions to retry.';
            break;
        case 'send_now':                                                 // a scheduled one, right away
            $n = App\Database::execute("UPDATE push_notifications SET status = 'queued', scheduled_at = NULL, updated_at = NOW() WHERE id = :i AND status = 'scheduled'", [':i' => $nid]);
            if ($n) { Sender::kick(); }
            $msg = $n ? 'Sending now.' : null;
            $err = $msg ? null : 'Only scheduled notifications can be sent early.';
            break;
        case 'duplicate':
            $new = Notifications::duplicate($nid);
            if ($new) { $_SESSION['_admin_flash'] = 'Copied as a new draft.'; redirect(base_url('admin/push-compose.php?id=' . $new)); }
            $err = 'Could not copy it.';
            break;
        case 'delete':
            if (Notifications::delete($nid)) { $_SESSION['_admin_flash'] = 'Deleted.'; redirect(base_url('admin/push-history.php')); }
            $err = 'Only drafts and cancelled notifications can be deleted.';
            break;
    }
    if ($msg) { $_SESSION['_admin_flash'] = $msg; }
    if ($err) { $_SESSION['_admin_err'] = $err; }
    redirect(base_url('admin/push-history.php?id=' . $nid));
}
$flash = $_SESSION['_admin_flash'] ?? null;
$err = $_SESSION['_admin_err'] ?? null;
unset($_SESSION['_admin_flash'], $_SESSION['_admin_err']);

$id = (int) ($_GET['id'] ?? 0);
$n = $id > 0 ? Notifications::find($id) : null;

$adminTitle = $n ? 'Notification #' . $id : 'Notification history';
$adminActive = 'push';
require __DIR__ . '/includes/head.php';

$card = static fn (string $label, string $value, string $hint = ''): string => '<div class="kpi"><span class="kn">' . $value . '</span><span class="kl">' . e($label) . '</span>' . ($hint !== '' ? '<span class="hint">' . e($hint) . '</span>' : '') . '</div>';

if ($n !== null):
    $c = Notifications::recount($id);
    $n = Notifications::find($id);
    $live = in_array($n['status'], ['queued', 'sending'], true);
    $btn = static fn (string $action, string $label, string $icon, string $cls = 'ghost', string $confirm = ''): string => '<form method="post" class="inline-form">' . csrf_field()
        . '<input type="hidden" name="id" value="' . $n['id'] . '"><button class="btn sm ' . $cls . '" type="submit" name="action" value="' . $action . '"' . ($confirm !== '' ? ' data-confirm="' . e($confirm) . '"' : '') . '><i class="fa-solid ' . $icon . '" aria-hidden="true"></i>' . e($label) . '</button></form>';
?>
<div class="page-head">
  <div><h1><i class="fa-solid fa-bell" aria-hidden="true"></i>Notification #<?= $n['id'] ?></h1>
    <p><?= push_status_pill($n['status']) ?> <?= e(Notifications::SOURCES[$n['source']] ?? $n['source']) ?><?= $n['author'] ? ' · by ' . e((string) $n['author']) : '' ?> · <?= e(Notifications::audienceLabel($n['audience'])) ?></p></div>
  <div class="page-actions push-btn-row">
    <?php if ($n['status'] === 'pending_approval'): ?><?= $btn('approve', 'Approve and send', 'fa-check', '', 'Approve this notification and send it to the audience?') ?><?php endif; ?>
    <?php if (in_array($n['status'], Notifications::EDITABLE, true)): ?><a class="btn sm ghost" href="push-compose.php?id=<?= $n['id'] ?>"><i class="fa-solid fa-pen" aria-hidden="true"></i>Edit</a><?php endif; ?>
    <?php if ($n['status'] === 'scheduled'): ?><?= $btn('send_now', 'Send now', 'fa-paper-plane', 'ghost', 'Send this scheduled notification now?') ?><?php endif; ?>
    <?php if (in_array($n['status'], ['draft', 'pending_approval', 'scheduled', 'queued', 'sending'], true)): ?><?= $btn('cancel', 'Cancel', 'fa-ban', 'ghost danger', 'Cancel this notification? Deliveries not made yet are dropped.') ?><?php endif; ?>
    <?php if ($c['failed'] > 0 && !$live): ?><?= $btn('retry', 'Retry failed', 'fa-rotate-right') ?><?php endif; ?>
    <?= $btn('duplicate', 'Duplicate', 'fa-copy') ?>
    <?php if (in_array($n['status'], ['draft', 'cancelled'], true)): ?><?= $btn('delete', 'Delete', 'fa-trash-can', 'ghost danger', 'Delete this notification for good?') ?><?php endif; ?>
  </div>
</div>
<?php push_nav('history'); ?>
<?php if ($flash): ?><div class="alert alert-success" role="status"><?= e((string) $flash) ?></div><?php endif; ?>
<?php if ($err): ?><div class="alert alert-danger" role="alert"><?= e((string) $err) ?></div><?php endif; ?>
<?php if ($n['last_error']): ?><div class="alert alert-warning" role="status"><?= e((string) $n['last_error']) ?></div><?php endif; ?>

<div class="kpis push-kpis" data-push-progress="<?= $live ? $n['id'] : '' ?>">
  <?= $card('Recipients', '<span data-k="total">' . number_format($c['total']) . '</span>', 'active subscriptions in the audience') ?>
  <?= $card('Accepted for delivery', '<span data-k="delivered">' . number_format($c['delivered']) . '</span>', push_pct($c['delivered'], $c['total']) . ' · push service accepted it') ?>
  <?= $card('Shown', '<span data-k="shown">' . number_format($c['shown']) . '</span>', 'reported by the browser') ?>
  <?= $card('Clicks', '<span data-k="clicks">' . number_format($c['clicks']) . '</span>', push_pct($c['clicks'], $c['delivered']) . ' of accepted') ?>
  <?= $card('Failed', '<span data-k="failed">' . number_format($c['failed']) . '</span>') ?>
  <?= $card('Expired', '<span data-k="expired">' . number_format($c['expired']) . '</span>', 'subscription ended, removed from sending') ?>
  <?php if ($live || $c['pending'] > 0): ?><?= $card('Waiting', '<span data-k="pending">' . number_format($c['pending']) . '</span>', 'includes retries') ?><?php endif; ?>
</div>
<p class="hint push-note">“Accepted for delivery” means the browser vendor's push service took the message; it reaches the device when it is online (within the time to keep it). “Shown” and “Clicks” are reported back by the reader's browser when it can (not when the browser is closed or blocks the request), so they are lower bounds. Nobody can measure whether a notification was actually read.</p>

<div class="push-detail">
  <section class="panel" aria-labelledby="d-content">
    <div class="panel-head"><h2 class="panel-title" id="d-content">Content</h2></div>
    <div class="panel-body">
      <dl class="push-dl">
        <dt>Title</dt><dd><?= e($n['title']) ?></dd>
        <dt>Message</dt><dd><?= $n['body'] !== '' ? e($n['body']) : '<span class="muted">–</span>' ?></dd>
        <dt>Destination</dt><dd><?= $n['url'] !== '' ? '<a href="' . e(App\Push\Config::abs($n['url'])) . '" target="_blank" rel="noopener">' . e($n['url']) . '</a>' : '<span class="muted">Default (' . e(App\Push\Config::defaultUrl()) . ')</span>' ?></dd>
        <?php foreach (['icon' => 'Icon', 'image' => 'Image', 'badge' => 'Badge'] as $k => $l): ?>
        <dt><?= $l ?></dt><dd><?php if ($n[$k] !== ''): ?><img class="push-dl-img push-dl-<?= $k ?>" src="<?= e(App\Push\Config::abs($n[$k])) ?>" alt="" loading="lazy"> <span class="muted"><?= e($n[$k]) ?></span><?php else: ?><span class="muted">Default</span><?php endif; ?></dd>
        <?php endforeach; ?>
        <?php if ($n['actions']): ?><dt>Buttons</dt><dd><?= e(implode(' · ', array_map(static fn ($a) => $a['title'], $n['actions']))) ?></dd><?php endif; ?>
        <dt>Options</dt><dd><?= e('Priority ' . $n['options']['urgency'] . ', kept ' . round($n['options']['ttl'] / 3600, 1) . ' h' . ($n['options']['tag'] !== '' ? ', tag ' . $n['options']['tag'] : '') . ($n['options']['require_interaction'] ? ', stays on screen' : '') . ($n['options']['silent'] ? ', silent' : '') . ', click: ' . $n['options']['click']) ?></dd>
        <?php if ($n['article_id']): $storyLive = (bool) App\Database::scalar('SELECT COUNT(*) FROM articles WHERE id = :a', [':a' => (int) $n['article_id']]); ?><dt>Story</dt><dd><?= $storyLive ? '<a href="article-edit.php?id=' . (int) $n['article_id'] . '">#' . (int) $n['article_id'] . '</a>' : '#' . (int) $n['article_id'] . ' <span class="muted">(deleted)</span>' ?></dd><?php endif; ?>
      </dl>
    </div>
  </section>
  <section class="panel" aria-labelledby="d-time">
    <div class="panel-head"><h2 class="panel-title" id="d-time">Timeline</h2></div>
    <div class="panel-body">
      <dl class="push-dl">
        <dt>Created</dt><dd><?= e(fmt_date($n['created_at'], 'j M Y, H:i')) ?></dd>
        <?php if ($n['scheduled_at']): ?><dt>Scheduled for</dt><dd><?= e(fmt_date($n['scheduled_at'], 'j M Y, H:i')) ?> (<?= e(date_default_timezone_get()) ?>)</dd><?php endif; ?>
        <?php if ($n['approved_by']): ?><dt>Approved</dt><dd>yes</dd><?php endif; ?>
        <?php if ($n['started_at']): ?><dt>Sending started</dt><dd><?= e(fmt_date($n['started_at'], 'j M Y, H:i:s')) ?></dd><?php endif; ?>
        <?php if ($n['sent_at']): ?><dt>Finished</dt><dd><?= e(fmt_date($n['sent_at'], 'j M Y, H:i:s')) ?></dd><?php endif; ?>
      </dl>
      <?php $bd = Notifications::breakdown($id); if ($bd !== []): ?>
      <h3 class="push-h3">Push service answers</h3>
      <div class="tbl-wrap"><table data-nosort><thead><tr><th scope="col">Result</th><th scope="col">HTTP</th><th scope="col" class="num">Deliveries</th><th scope="col">Last error</th></tr></thead><tbody>
        <?php foreach ($bd as $r): ?><tr><td><?= e(ucfirst((string) $r['status'])) ?></td><td><?= $r['http_code'] !== null ? (int) $r['http_code'] : '–' ?></td><td class="num"><?= number_format((int) $r['n']) ?></td><td class="wrap"><?= e((string) ($r['error'] ?? '')) ?></td></tr><?php endforeach; ?>
      </tbody></table></div>
      <?php endif; ?>
      <?php $ba = Notifications::byAudience($id); if ($ba !== []): ?>
      <h3 class="push-h3">By browser and device</h3>
      <div class="tbl-wrap"><table data-nosort><thead><tr><th scope="col">Browser</th><th scope="col">Device</th><th scope="col" class="num">Recipients</th><th scope="col" class="num">Accepted</th><th scope="col" class="num">Clicks</th></tr></thead><tbody>
        <?php foreach ($ba as $r): ?><tr><td><?= e(Subscribers::BROWSERS[$r['browser']] ?? (string) $r['browser']) ?></td><td><?= e(Subscribers::DEVICES[$r['device']] ?? (string) $r['device']) ?></td><td class="num"><?= (int) $r['total'] ?></td><td class="num"><?= (int) $r['delivered'] ?></td><td class="num"><?= (int) $r['clicks'] ?></td></tr><?php endforeach; ?>
      </tbody></table></div>
      <?php endif; ?>
    </div>
  </section>
</div>
<?php else:
    // ---------------------------------------------------------------- list
    $f = [
        'status' => (string) ($_GET['status'] ?? ''), 'source' => (string) ($_GET['source'] ?? ''), 'q' => trim((string) ($_GET['q'] ?? '')),
        'from' => (string) ($_GET['from'] ?? date('Y-m-d', strtotime('-29 days'))), 'to' => (string) ($_GET['to'] ?? date('Y-m-d')),
    ];
    $total = Notifications::count($f);
    $pg = paginate($total, 20, [20, 50, 100]);
    $rows = Notifications::search($f, $pg['per_page'], $pg['offset']);
    $t = Notifications::totals($f);
    $pending = Notifications::pendingApproval();
?>
<div class="page-head">
  <div><h1><i class="fa-solid fa-clock-rotate-left" aria-hidden="true"></i>Notification history</h1><p>Every notification with its delivery results. Test sends are listed with Source: Test.</p></div>
  <div class="page-actions"><a class="btn" href="push-compose.php"><i class="fa-solid fa-plus" aria-hidden="true"></i>New notification</a></div>
</div>
<?php push_nav('history'); ?>
<?php if ($flash): ?><div class="alert alert-success" role="status"><?= e((string) $flash) ?></div><?php endif; ?>
<?php if ($err): ?><div class="alert alert-danger" role="alert"><?= e((string) $err) ?></div><?php endif; ?>

<?php if ($pending !== []): ?>
<section class="panel" aria-labelledby="h-approve">
  <div class="panel-head"><h2 class="panel-title" id="h-approve">Waiting for approval</h2><p>Automatic article notifications are held until an editor approves them (Settings → Manual approval).</p></div>
  <div class="panel-body tbl-wrap"><table data-nosort><thead><tr><th scope="col">Notification</th><th scope="col">Created</th><th scope="col" class="num"><span class="sr-only">Actions</span></th></tr></thead><tbody>
    <?php foreach ($pending as $p): ?><tr><td class="wrap"><a href="push-history.php?id=<?= $p['id'] ?>"><b><?= e($p['title']) ?></b></a><br><span class="muted"><?= e(mb_substr($p['body'], 0, 120)) ?></span></td><td><?= e(fmt_date($p['created_at'], 'j M, H:i')) ?></td>
      <td class="num"><form method="post" class="inline-form"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $p['id'] ?>"><button class="btn sm" name="action" value="approve" data-confirm="Approve and send this notification?"><i class="fa-solid fa-check" aria-hidden="true"></i>Approve</button> <button class="btn sm ghost danger" name="action" value="cancel" data-confirm="Discard this notification?">Discard</button></form></td></tr><?php endforeach; ?>
  </tbody></table></div>
</section>
<?php endif; ?>

<form method="get" action="push-history.php" class="panel push-filters" role="search">
  <div class="panel-body push-filter-row">
    <label class="f-label">Search<input type="search" name="q" value="<?= e($f['q']) ?>" placeholder="Title or message"></label>
    <label class="f-label">Status<select name="status"><option value="">Any</option><?php foreach (Notifications::STATUSES as $k => $l): ?><option value="<?= $k ?>"<?= $f['status'] === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
    <label class="f-label">Source<select name="source"><option value="">Composer and articles</option><?php foreach (Notifications::SOURCES as $k => $l): ?><option value="<?= $k ?>"<?= $f['source'] === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
    <label class="f-label">From<input type="date" name="from" value="<?= e($f['from']) ?>"></label>
    <label class="f-label">To<input type="date" name="to" value="<?= e($f['to']) ?>"></label>
    <div class="push-filter-go"><button class="btn sm" type="submit"><i class="fa-solid fa-filter" aria-hidden="true"></i>Apply</button> <a class="btn sm ghost" href="push-history.php?from=&amp;to=">All time</a></div>
  </div>
</form>

<div class="kpis push-kpis">
  <?= $card('Notifications', number_format($t['notifications']), number_format($t['sent']) . ' sent') ?>
  <?= $card('Recipients', number_format($t['recipients'])) ?>
  <?= $card('Accepted for delivery', number_format($t['delivered']), push_pct($t['delivered'], $t['recipients'])) ?>
  <?= $card('Shown', number_format($t['shown']), 'browser receipts') ?>
  <?= $card('Clicks', number_format($t['clicks']), 'click rate ' . push_pct($t['clicks'], $t['delivered'])) ?>
  <?= $card('Failed / expired', number_format($t['failed']) . ' / ' . number_format($t['expired'])) ?>
</div>

<section class="panel" aria-labelledby="h-list">
  <div class="panel-head"><h2 class="panel-title" id="h-list">Notifications</h2></div>
  <div class="panel-body tbl-wrap">
    <table data-nosort aria-labelledby="h-list" class="push-table tbl-cards">
      <thead><tr><th scope="col">Notification</th><th scope="col">Status</th><th scope="col">Source</th><th scope="col">Created</th><th scope="col">Scheduled</th><th scope="col">Sent</th>
        <th scope="col">Audience</th><th scope="col" class="num">Recipients</th><th scope="col" class="num">Accepted</th><th scope="col" class="num">Failed</th><th scope="col" class="num">Expired</th><th scope="col" class="num">Shown</th><th scope="col" class="num">Clicks</th></tr></thead>
      <tbody>
      <?php if ($rows === []): ?><tr><td colspan="13" class="empty">No notifications in this period. <a href="push-compose.php">Compose one</a>.</td></tr><?php endif; ?>
      <?php foreach ($rows as $r): ?>
        <tr>
          <td class="wrap push-cell-n"><?php if ($r['icon'] !== ''): ?><img src="<?= e(App\Push\Config::abs($r['icon'])) ?>" alt="" width="32" height="32" loading="lazy"><?php else: ?><span class="push-cell-ic" aria-hidden="true"><i class="fa-solid fa-bell"></i></span><?php endif; ?>
            <span><a href="push-history.php?id=<?= $r['id'] ?>"><b><?= e(mb_substr($r['title'], 0, 80)) ?></b></a><span class="muted"><?= e(mb_substr($r['body'], 0, 100)) ?></span><?php if ($r['image'] !== ''): ?><span class="hint"><i class="fa-regular fa-image" aria-hidden="true"></i> with image</span><?php endif; ?></span></td>
          <td><?= push_status_pill($r['status']) ?></td>
          <td><?= e(Notifications::SOURCES[$r['source']] ?? $r['source']) ?></td>
          <td><span class="cell-stack"><?= e(fmt_date($r['created_at'], 'j M, H:i')) ?><br><small class="muted"><?= e((string) ($r['author'] ?? '') !== '' ? 'by ' . $r['author'] : (in_array($r['source'], ['article', 'live'], true) ? 'automatic' : 'by an unknown account')) ?></small></span></td>
          <td><?= $r['scheduled_at'] ? e(fmt_date($r['scheduled_at'], 'j M, H:i')) : '–' ?></td>
          <td><?= $r['sent_at'] ? e(fmt_date($r['sent_at'], 'j M, H:i')) : '–' ?></td>
          <td class="wrap"><small><?= e(Notifications::audienceLabel((array) $r['audience'])) ?></small></td>
          <td class="num"><?= number_format($r['total']) ?></td>
          <td class="num"><?= number_format($r['delivered']) ?></td>
          <td class="num"><?= number_format($r['failed']) ?></td>
          <td class="num"><?= number_format($r['expired']) ?></td>
          <td class="num"><?= number_format($r['shown']) ?></td>
          <td class="num"><?= number_format($r['clicks']) ?><?= $r['delivered'] ? ' <span class="hint">' . push_pct($r['clicks'], $r['delivered']) . '</span>' : '' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?= admin_pager_bar($pg, 'push-history.php', 'notifications', [20, 50, 100]) ?>
</section>
<?php endif; ?>
<script src="push.js?v=<?= (int) @filemtime(__DIR__ . '/push.js') ?>" defer></script>
<?php require __DIR__ . '/includes/foot.php';
