<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';
require __DIR__ . '/includes/push-ui.php';

use App\Auth;
use App\Push\Schema;
use App\Push\Subscribers;

Auth::requirePermission('push');
Schema::ready();

$f = [
    'status' => (string) ($_GET['status'] ?? ''), 'browser' => (string) ($_GET['browser'] ?? ''), 'device' => (string) ($_GET['device'] ?? ''),
    'group' => (int) ($_GET['group'] ?? 0), 'test' => !empty($_GET['test']), 'q' => trim((string) ($_GET['q'] ?? '')),
];

// CSV export of the filtered list (no endpoints, no keys)
if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="push-subscribers-' . date('Y-m-d') . '.csv"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    Subscribers::exportCsv($f, $out);
    fclose($out);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $act = (string) ($_POST['action'] ?? '');
    $ids = array_map('intval', (array) ($_POST['ids'] ?? []));
    $msg = null;
    switch ($act) {
        case 'group_save':
            $r = Subscribers::saveGroup((int) ($_POST['group_id'] ?? 0), (string) ($_POST['name'] ?? ''), (string) ($_POST['description'] ?? ''));
            $msg = $r['ok'] ? 'Group saved.' : null;
            if (!$r['ok']) { $_SESSION['_admin_err'] = $r['error']; }
            break;
        case 'group_delete':
            Subscribers::deleteGroup((int) ($_POST['group_id'] ?? 0));
            $msg = 'Group deleted. Its subscribers were not removed.';
            break;
        case 'add_group':
            $msg = Subscribers::addToGroup((int) ($_POST['target_group'] ?? 0), $ids) . ' subscriber(s) added to the group.';
            break;
        case 'remove_group':
            $msg = Subscribers::removeFromGroup((int) ($_POST['target_group'] ?? 0), $ids) . ' subscriber(s) removed from the group.';
            break;
        case 'test_on':
            $msg = Subscribers::setTest($ids, true) . ' marked as test device(s).';
            break;
        case 'test_off':
            $msg = Subscribers::setTest($ids, false) . ' no longer test device(s).';
            break;
        case 'deactivate':
            $msg = Subscribers::setStatus($ids, 'unsubscribed') . ' subscription(s) stopped. They receive nothing more.';
            break;
        case 'reactivate':
            $msg = Subscribers::setStatus($ids, 'active') . ' invalid subscription(s) re-activated for another try.';
            break;
        case 'delete':
            $msg = Subscribers::delete($ids) . ' record(s) deleted (only inactive subscriptions and test devices can be deleted).';
            break;
    }
    if ($msg) { $_SESSION['_admin_flash'] = $msg; }
    redirect(base_url('admin/push-subscribers.php' . (($q = (string) ($_POST['return'] ?? '')) !== '' && str_starts_with($q, '?') ? $q : '')));
}
$flash = $_SESSION['_admin_flash'] ?? null;
$err = $_SESSION['_admin_err'] ?? null;
unset($_SESSION['_admin_flash'], $_SESSION['_admin_err']);

$stats = Subscribers::stats();
$browsers = Subscribers::distribution('browser');
$devices = Subscribers::distribution('device');
$growth = Subscribers::growth(30);
$groups = Subscribers::groups();
$total = Subscribers::count($f);
$pg = paginate($total, 25, [25, 50, 100]);
$rows = Subscribers::search($f, $pg['per_page'], $pg['offset']);
$return = '?' . http_build_query(array_filter($_GET, static fn ($v) => is_scalar($v) && $v !== ''));

$adminTitle = 'Push subscribers';
$adminActive = 'push';
require __DIR__ . '/includes/head.php';

$bars = static function (array $dist, array $labels, int $sum): string {
    if ($dist === []) {
        return '<p class="hint">No active subscribers yet.</p>';
    }
    $h = '<ul class="push-bars">';
    foreach ($dist as $k => $n) {
        $pct = $sum > 0 ? round(100 * $n / $sum) : 0;
        $h .= '<li><span class="push-bar-l">' . e($labels[$k] ?? ucfirst((string) $k)) . '</span><span class="push-bar" aria-hidden="true"><span class="w-' . (int) (round($pct / 5) * 5) . '"></span></span><span class="push-bar-n">' . number_format($n) . ' <span class="hint">' . $pct . '%</span></span></li>';
    }
    return $h . '</ul>';
};
$maxG = max(1, ...array_map(static fn ($g) => max($g['new'], $g['lost']), $growth));
?>
<div class="page-head">
  <div><h1><i class="fa-solid fa-users" aria-hidden="true"></i>Subscribers</h1><p>Browsers that allowed notifications. Addresses and encryption keys of subscriptions stay on the server and are never shown.</p></div>
  <div class="page-actions push-btn-row">
    <button type="button" class="btn ghost" data-make-test hidden><i class="fa-solid fa-vial" aria-hidden="true"></i>Use this browser as a test device</button>
    <a class="btn ghost" href="<?= e(query_url('push-subscribers.php', ['export' => 'csv', 'page' => null])) ?>"><i class="fa-solid fa-file-csv" aria-hidden="true"></i>Export CSV</a>
  </div>
</div>
<?php push_nav('subscribers'); ?>
<?php if ($flash): ?><div class="alert alert-success" role="status"><?= e((string) $flash) ?></div><?php endif; ?>
<?php if ($err): ?><div class="alert alert-danger" role="alert"><?= e((string) $err) ?></div><?php endif; ?>
<p class="hint" data-make-test-status role="status" aria-live="polite"></p>

<div class="kpis push-kpis">
  <div class="kpi"><span class="kn"><?= number_format($stats['total']) ?></span><span class="kl">Total records</span></div>
  <div class="kpi"><span class="kn"><?= number_format($stats['active']) ?></span><span class="kl">Active</span><span class="hint"><?= number_format($stats['new_7d']) ?> new in 7 days</span></div>
  <div class="kpi"><span class="kn"><?= number_format($stats['unsubscribed']) ?></span><span class="kl">Unsubscribed</span></div>
  <div class="kpi"><span class="kn"><?= number_format($stats['expired'] + $stats['invalid']) ?></span><span class="kl">Expired or invalid</span><span class="hint"><?= $stats['expired'] ?> expired · <?= $stats['invalid'] ?> invalid</span></div>
  <div class="kpi"><span class="kn"><?= number_format($stats['test']) ?></span><span class="kl">Test devices</span></div>
</div>

<div class="push-3col">
  <section class="panel" aria-labelledby="h-br"><div class="panel-head"><h2 class="panel-title" id="h-br">Browsers</h2></div><div class="panel-body"><?= $bars($browsers, Subscribers::BROWSERS, $stats['active']) ?></div></section>
  <section class="panel" aria-labelledby="h-dv"><div class="panel-head"><h2 class="panel-title" id="h-dv">Devices</h2></div><div class="panel-body"><?= $bars($devices, Subscribers::DEVICES, $stats['active']) ?></div></section>
  <section class="panel" aria-labelledby="h-gr"><div class="panel-head"><h2 class="panel-title" id="h-gr">Last 30 days</h2><p><span class="push-key new"></span>new <span class="push-key lost"></span>unsubscribed or expired</p></div>
    <div class="panel-body">
      <div class="push-growth" role="img" aria-label="<?= e(array_sum(array_column($growth, 'new')) . ' new and ' . array_sum(array_column($growth, 'lost')) . ' lost subscriptions in the last 30 days') ?>">
        <?php foreach ($growth as $g): ?><span class="push-day" title="<?= e(date('j M', strtotime($g['day'])) . ': +' . $g['new'] . ' / −' . $g['lost']) ?>"><span class="new h-<?= (int) (round(20 * $g['new'] / $maxG) * 5) ?>"></span><span class="lost h-<?= (int) (round(20 * $g['lost'] / $maxG) * 5) ?>"></span></span><?php endforeach; ?>
      </div>
      <p class="hint"><?= number_format(array_sum(array_column($growth, 'new'))) ?> new · <?= number_format(array_sum(array_column($growth, 'lost'))) ?> lost</p>
    </div>
  </section>
</div>

<form method="get" action="push-subscribers.php" class="panel push-filters" role="search">
  <div class="panel-body push-filter-row">
    <label class="f-label">Search<input type="search" name="q" value="<?= e($f['q']) ?>" placeholder="#id, browser version, system, language"></label>
    <label class="f-label">Status<select name="status"><option value="">Any</option><?php foreach (Subscribers::STATUSES as $k => $l): ?><option value="<?= $k ?>"<?= $f['status'] === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
    <label class="f-label">Browser<select name="browser"><option value="">Any</option><?php foreach (Subscribers::BROWSERS as $k => $l): ?><option value="<?= $k ?>"<?= $f['browser'] === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
    <label class="f-label">Device<select name="device"><option value="">Any</option><?php foreach (Subscribers::DEVICES as $k => $l): ?><option value="<?= $k ?>"<?= $f['device'] === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
    <label class="f-label">Group<select name="group"><option value="0">Any</option><?php foreach ($groups as $g): ?><option value="<?= $g['id'] ?>"<?= $f['group'] === $g['id'] ? ' selected' : '' ?>><?= e($g['name']) ?></option><?php endforeach; ?></select></label>
    <label class="check push-filter-check"><input type="checkbox" name="test" value="1"<?= $f['test'] ? ' checked' : '' ?>> Test devices</label>
    <div class="push-filter-go"><button class="btn sm" type="submit"><i class="fa-solid fa-filter" aria-hidden="true"></i>Apply</button> <a class="btn sm ghost" href="push-subscribers.php">Reset</a></div>
  </div>
</form>

<form method="post" action="push-subscribers.php" class="panel" aria-labelledby="h-subs">
  <?= csrf_field() ?>
  <input type="hidden" name="return" value="<?= e($return) ?>">
  <div class="panel-head"><h2 class="panel-title" id="h-subs"><?= number_format($total) ?> subscriber record<?= $total === 1 ? '' : 's' ?></h2>
    <div class="push-bulk">
      <label class="sr-only" for="s-group">Group</label>
      <select id="s-group" name="target_group"><option value="0">Group…</option><?php foreach ($groups as $g): ?><option value="<?= $g['id'] ?>"><?= e($g['name']) ?></option><?php endforeach; ?></select>
      <button class="btn sm ghost" name="action" value="add_group">Add to group</button>
      <button class="btn sm ghost" name="action" value="remove_group">Remove from group</button>
      <button class="btn sm ghost" name="action" value="test_on">Mark test</button>
      <button class="btn sm ghost" name="action" value="test_off">Unmark test</button>
      <button class="btn sm ghost" name="action" value="reactivate">Re-activate invalid</button>
      <button class="btn sm ghost danger" name="action" value="deactivate" data-confirm="Stop sending to the selected subscriptions?">Stop</button>
      <button class="btn sm ghost danger" name="action" value="delete" data-confirm="Delete the selected inactive records for good?">Delete</button>
    </div>
  </div>
  <div class="panel-body tbl-wrap">
    <table data-nosort class="push-table tbl-cards">
      <thead><tr><th scope="col" class="cb"><input type="checkbox" data-check-all aria-label="Select all on this page"></th><th scope="col">ID</th><th scope="col">Status</th><th scope="col">Browser</th><th scope="col">Device</th><th scope="col">System</th><th scope="col">Push service</th><th scope="col">Groups</th><th scope="col">Subscribed</th><th scope="col">Last delivery</th></tr></thead>
      <tbody>
      <?php if ($rows === []): ?><tr><td colspan="10" class="empty">No subscribers match. Readers subscribe with the prompt or the notification button on the website.</td></tr><?php endif; ?>
      <?php foreach ($rows as $r): ?>
        <tr>
          <td class="cb"><input type="checkbox" name="ids[]" value="<?= (int) $r['id'] ?>" aria-label="Select subscriber #<?= (int) $r['id'] ?>"></td>
          <td>#<?= (int) $r['id'] ?><?= $r['is_test'] ? ' <span class="pill p-ok">test</span>' : '' ?></td>
          <td><span class="pill <?= ['active' => 'p-pub', 'unsubscribed' => 'p-draft', 'expired' => 'p-pend', 'invalid' => 'p-rej'][$r['status']] ?? 'p-draft' ?>"><?= e(Subscribers::STATUSES[$r['status']] ?? $r['status']) ?></span></td>
          <td><?= e(Subscribers::BROWSERS[$r['browser']] ?? $r['browser']) ?></td>
          <td><?= e(Subscribers::DEVICES[$r['device']] ?? $r['device']) ?></td>
          <td><?= e(['windows' => 'Windows', 'macos' => 'macOS', 'android' => 'Android', 'ios' => 'iOS', 'linux' => 'Linux', 'chromeos' => 'ChromeOS'][$r['os']] ?? 'Other') ?><?= $r['lang'] ? ' · ' . e((string) $r['lang']) : '' ?></td>
          <td><?= e(Subscribers::SERVICES[$r['service']] ?? $r['service']) ?></td>
          <td class="wrap"><?= $r['groups'] ? e(implode(', ', $r['groups'])) : '<span class="muted">–</span>' ?></td>
          <td><?= e(fmt_date((string) $r['created_at'], 'j M Y')) ?></td>
          <td><?= $r['last_sent_at'] ? e(fmt_date((string) $r['last_sent_at'], 'j M, H:i')) . ' · ' . e((string) ($r['last_status'] ?? '')) . ($r['last_code'] ? ' (' . (int) $r['last_code'] . ')' : '') : '<span class="muted">never</span>' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</form>
<?php /* outside the form above: the pager has its own GET form (rows per page), and forms cannot be nested */ ?>
<?= admin_pager_bar($pg, 'push-subscribers.php', 'subscribers', [25, 50, 100]) ?>

<section class="panel" id="groups" aria-labelledby="h-groups">
  <div class="panel-head"><h2 class="panel-title" id="h-groups">Groups</h2><p>Send to part of your readers (for example newsroom staff, a city edition). Add subscribers above with “Add to group”. Topic groups that readers choose themselves can be added later on the same structure.</p></div>
  <div class="panel-body">
    <div class="tbl-wrap"><table data-nosort><thead><tr><th scope="col">Name</th><th scope="col">Description</th><th scope="col" class="num">Active members</th><th scope="col" class="num"><span class="sr-only">Actions</span></th></tr></thead><tbody>
      <?php if ($groups === []): ?><tr><td colspan="4" class="empty">No groups yet.</td></tr><?php endif; ?>
      <?php foreach ($groups as $g): ?>
      <tr><td><a href="push-subscribers.php?group=<?= $g['id'] ?>"><?= e($g['name']) ?></a><?= $g['type'] === 'topic' ? ' <span class="pill">topic</span>' : '' ?></td><td class="wrap"><?= e((string) $g['description']) ?></td><td class="num"><?= number_format($g['members']) ?></td>
        <td class="num"><form method="post" class="inline-form"><?= csrf_field() ?><input type="hidden" name="group_id" value="<?= $g['id'] ?>"><button class="btn sm ghost danger" name="action" value="group_delete" data-confirm="Delete the group “<?= e($g['name']) ?>”? Subscribers stay.">Delete</button></form></td></tr>
      <?php endforeach; ?>
    </tbody></table></div>
    <form method="post" class="push-group-form">
      <?= csrf_field() ?>
      <input type="hidden" name="group_id" value="0">
      <label class="f-label">New group name<input name="name" maxlength="80" required></label>
      <label class="f-label">Description <small>(optional)</small><input name="description" maxlength="255"></label>
      <div><button class="btn sm" name="action" value="group_save"><i class="fa-solid fa-plus" aria-hidden="true"></i>Create group</button></div>
    </form>
  </div>
</section>
<script src="push.js?v=<?= (int) @filemtime(__DIR__ . '/push.js') ?>" defer></script>
<?php require __DIR__ . '/includes/foot.php';
