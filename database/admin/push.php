<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';
require __DIR__ . '/includes/push-ui.php';

use App\Auth;
use App\Database;
use App\Push\Config;
use App\Push\Notifications;
use App\Push\Schema;
use App\Push\Subscribers;

Auth::requirePermission('push');
Schema::ready();

$flash = $_SESSION['_admin_flash'] ?? null;
$err = $_SESSION['_admin_err'] ?? null;
unset($_SESSION['_admin_flash'], $_SESSION['_admin_err']);

$stats = Subscribers::stats();
$t30 = Notifications::totals(['from' => date('Y-m-d', strtotime('-29 days')), 'to' => date('Y-m-d')]);
$pending = Notifications::pendingApproval(5);
$scheduled = array_map([Notifications::class, 'hydrate'], Database::select("SELECT n.*, NULL AS author FROM push_notifications n WHERE n.status = 'scheduled' ORDER BY n.scheduled_at LIMIT 5"));
$recent = Notifications::search([], 8, 0);
$cronLast = (string) (App\Settings::raw('push_cron_last') ?? '');
$modeLabel = ['all' => 'Every new story', 'breaking' => 'Breaking stories only', 'off' => 'Off'][Config::mode()];
$recentStories = Database::select("SELECT id, title, is_breaking, published_at, push_sent_at FROM articles WHERE status = 'published' AND published_at <= NOW() ORDER BY published_at DESC LIMIT 6");

$adminTitle = 'Push notifications';
$adminActive = 'push';
require __DIR__ . '/includes/head.php';
?>
<div class="page-head">
  <div><h1><i class="fa-solid fa-bell" aria-hidden="true"></i>Push notifications</h1><p>Browser notifications for readers who allowed them on the website.</p></div>
  <div class="page-actions"><a class="btn" href="push-compose.php"><i class="fa-solid fa-paper-plane" aria-hidden="true"></i>Compose</a></div>
</div>
<?php push_nav('overview'); ?>
<?php if ($flash): ?><div class="alert alert-success" role="status"><?= e((string) $flash) ?></div><?php endif; ?>
<?php if ($err): ?><div class="alert alert-danger" role="alert"><?= e((string) $err) ?></div><?php endif; ?>

<div class="kpis push-kpis">
  <a class="kpi" href="push-subscribers.php?status=active"><span class="kn"><?= number_format($stats['active']) ?></span><span class="kl">Active subscribers</span><span class="hint">+<?= number_format($stats['new_7d']) ?> in 7 days</span></a>
  <a class="kpi" href="push-history.php"><span class="kn"><?= number_format($t30['sent']) ?></span><span class="kl">Sent in 30 days</span><span class="hint"><?= number_format($t30['recipients']) ?> recipients</span></a>
  <div class="kpi"><span class="kn"><?= push_pct($t30['delivered'], $t30['recipients']) ?></span><span class="kl">Accepted for delivery</span><span class="hint"><?= number_format($t30['delivered']) ?> by the push services</span></div>
  <div class="kpi"><span class="kn"><?= push_pct($t30['clicks'], $t30['delivered']) ?></span><span class="kl">Click rate</span><span class="hint"><?= number_format($t30['clicks']) ?> clicks reported</span></div>
  <div class="kpi"><span class="kn"><?= e($modeLabel) ?></span><span class="kl">Automatic articles</span><span class="hint"><?= Config::bool('push_require_approval') ? 'with manual approval' : 'sent without approval' ?></span></div>
</div>

<div class="push-2col">
  <section class="panel" aria-labelledby="o-wait">
    <div class="panel-head"><h2 class="panel-title" id="o-wait">Waiting</h2></div>
    <div class="panel-body">
      <?php if ($pending === [] && $scheduled === []): ?><p class="empty-line">Nothing is waiting for approval or scheduled.</p><?php endif; ?>
      <ul class="push-list">
        <?php foreach ($pending as $p): ?><li><?= push_status_pill('pending_approval') ?> <a href="push-history.php?id=<?= $p['id'] ?>"><?= e(mb_substr($p['title'] . ' · ' . $p['body'], 0, 90)) ?></a></li><?php endforeach; ?>
        <?php foreach ($scheduled as $s): ?><li><?= push_status_pill('scheduled') ?> <a href="push-history.php?id=<?= $s['id'] ?>"><?= e(mb_substr($s['title'], 0, 70)) ?></a> <span class="muted"><?= e(fmt_date($s['scheduled_at'], 'j M, H:i')) ?></span></li><?php endforeach; ?>
      </ul>
    </div>
  </section>
  <section class="panel" aria-labelledby="o-sys">
    <div class="panel-head"><h2 class="panel-title" id="o-sys">System</h2></div>
    <div class="panel-body">
      <dl class="push-dl">
        <dt>Sending</dt><dd><?= Config::enabled() ? 'On' : 'Off' ?></dd>
        <dt>Cron</dt><dd><?= $cronLast !== '' ? 'last run ' . e(fmt_date($cronLast, 'j M, H:i')) . (strtotime($cronLast) < time() - 300 ? ' <span class="pill p-pend">late</span>' : '') : '<span class="pill p-pend">no run recorded</span>' ?></dd>
        <dt>Test devices</dt><dd><?= number_format($stats['test']) ?><?= $stats['test'] === 0 ? ' · <a href="push-subscribers.php">add this browser</a>' : '' ?></dd>
        <dt>Expired / invalid</dt><dd><?= number_format($stats['expired'] + $stats['invalid']) ?></dd>
      </dl>
    </div>
  </section>
</div>

<section class="panel" aria-labelledby="o-recent">
  <div class="panel-head"><h2 class="panel-title" id="o-recent">Recent notifications</h2><a class="btn sm ghost" href="push-history.php">All history</a></div>
  <div class="panel-body tbl-wrap">
    <table data-nosort><thead><tr><th scope="col">Notification</th><th scope="col">Status</th><th scope="col">Sent / scheduled</th><th scope="col" class="num">Recipients</th><th scope="col" class="num">Accepted</th><th scope="col" class="num">Clicks</th></tr></thead><tbody>
      <?php if ($recent === []): ?><tr><td colspan="6" class="empty">No notifications yet. <a href="push-compose.php">Compose the first one</a>.</td></tr><?php endif; ?>
      <?php foreach ($recent as $r): ?><tr><td class="wrap"><a href="push-history.php?id=<?= $r['id'] ?>"><?= e(mb_substr($r['title'], 0, 80)) ?></a></td><td><?= push_status_pill($r['status']) ?></td>
        <td><?= e(fmt_date($r['sent_at'] ?? $r['scheduled_at'] ?? $r['created_at'], 'j M, H:i')) ?></td><td class="num"><?= number_format($r['total']) ?></td><td class="num"><?= number_format($r['delivered']) ?></td><td class="num"><?= number_format($r['clicks']) ?></td></tr><?php endforeach; ?>
    </tbody></table>
  </div>
</section>

<section class="panel" aria-labelledby="o-stories">
  <div class="panel-head"><h2 class="panel-title" id="o-stories">Latest stories</h2><p>Compose a notification for a story (its template and placeholders are filled in).</p></div>
  <div class="panel-body tbl-wrap">
    <table data-nosort><thead><tr><th scope="col">Story</th><th scope="col">Published</th><th scope="col">Notification</th><th scope="col" class="num"><span class="sr-only">Action</span></th></tr></thead><tbody>
      <?php if ($recentStories === []): ?><tr><td colspan="4" class="empty">No published stories yet.</td></tr><?php endif; ?>
      <?php foreach ($recentStories as $a): ?><tr><td class="wrap"><?= $a['is_breaking'] ? '<span class="pill p-spam">Breaking</span> ' : '' ?><?= e(mb_substr((string) $a['title'], 0, 90)) ?></td>
        <td><?= e(fmt_date((string) $a['published_at'], 'j M, H:i')) ?></td>
        <td><?= $a['push_sent_at'] ? '<span class="pill p-pub">Queued ' . e(fmt_date((string) $a['push_sent_at'], 'j M H:i')) . '</span>' : '<span class="muted">none</span>' ?></td>
        <td class="num"><a class="btn sm ghost" href="push-compose.php?article=<?= (int) $a['id'] ?>"><i class="fa-solid fa-paper-plane" aria-hidden="true"></i>Compose</a></td></tr><?php endforeach; ?>
    </tbody></table>
  </div>
</section>
<?php require __DIR__ . '/includes/foot.php';
