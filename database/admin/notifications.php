<?php

declare(strict_types=1);

/**
 * Newsroom notifications of the signed-in person (src/Collab/Notify.php): the list, mark as read, and preferences
 * per event (in the CMS, email, browser push on this person's devices).
 */

require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Collab\Config as CC;
use App\Collab\Notify;

$me = (int) Auth::id();
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_check();
    if (($_POST['action'] ?? '') === 'prefs') {
        Notify::savePrefs($me, (array) ($_POST['prefs'] ?? []));
        $_SESSION['_admin_flash'] = 'Notification preferences saved.';
        redirect(base_url('admin/notifications.php?tab=prefs'));
    }
    if (($_POST['action'] ?? '') === 'read_all') {
        Notify::markRead($me);
        $_SESSION['_admin_flash'] = 'All notifications marked as read.';
    }
    redirect(base_url('admin/notifications.php'));
}
$tab = ($_GET['tab'] ?? '') === 'prefs' ? 'prefs' : 'list';
$total = Notify::count($me);
$pg = paginate($total, 30, [30, 60, 100]);
$notes = Notify::list($me, $pg['per_page'], $pg['offset']);   // not $items: head.php reuses that name for the menu
$unread = Notify::unread($me);
$prefs = Notify::prefs($me);
$pushReady = App\Push\Config::enabled();
$vapid = $pushReady ? (string) (App\WebPush::keys()['public'] ?? '') : '';
$flash = $_SESSION['_admin_flash'] ?? null;
unset($_SESSION['_admin_flash']);

$adminTitle = 'Notifications';
$adminActive = 'notifications';
require __DIR__ . '/includes/head.php';
?>
<div class="page-head">
  <div><h1>Notifications</h1><p><?= number_format($unread) ?> unread</p></div>
  <?php if ($tab === 'list' && $unread > 0): ?>
  <form method="post"><?= csrf_field() ?><button class="btn ghost" name="action" value="read_all"><i class="fa-solid fa-check-double" aria-hidden="true"></i>Mark all as read</button></form>
  <?php endif; ?>
</div>
<?php if ($flash !== null): ?><div class="alert alert-success" role="status"><?= e((string) $flash) ?></div><?php endif; ?>
<nav class="tabs" aria-label="Notifications" style="margin-bottom:var(--sp-5)">
  <a href="notifications.php"<?= $tab === 'list' ? ' class="on" aria-current="page"' : '' ?>>All notifications</a>
  <a href="notifications.php?tab=prefs"<?= $tab === 'prefs' ? ' class="on" aria-current="page"' : '' ?>>Preferences</a>
</nav>

<?php if ($tab === 'list'): ?>
<div class="panel">
  <div class="panel-body">
    <?php if ($notes === []): ?><p class="hint">Nothing yet. You are notified when a story is assigned to you, someone mentions you, and when your stories move through review.</p>
    <?php else: ?>
    <ul class="nt-list">
      <?php foreach ($notes as $n): ?>
      <li class="<?= $n['read_at'] === null ? 'nt-new' : '' ?>"><a href="<?= e(base_url((string) $n['url'])) ?>" data-nt="<?= (int) $n['id'] ?>">
        <b><?= e((string) $n['title']) ?></b><?php if (!empty($n['body'])): ?><span><?= e(mb_strimwidth((string) $n['body'], 0, 240, '…')) ?></span><?php endif; ?>
        <small><?= e(CC::EVENTS[(string) $n['type']][0] ?? (string) $n['type']) ?> · <time datetime="<?= e(date('c', (int) strtotime((string) $n['created_at']))) ?>"><?= e(date('M j, H:i', (int) strtotime((string) $n['created_at']))) ?></time></small></a></li>
      <?php endforeach; ?>
    </ul>
    <?= pager($pg['page'], $pg['pages'], static fn (int $p): string => 'notifications.php?page=' . $p) ?>
    <?php endif; ?>
  </div>
</div>
<?php else: ?>
<form method="post" class="panel" style="max-width:860px">
  <?= csrf_field() ?><input type="hidden" name="action" value="prefs">
  <div class="panel-body tbl-wrap">
    <table class="nt-prefs">
      <thead><tr><th scope="col">Tell me when</th><th scope="col">In the CMS</th><th scope="col">Email<?= CC::emailOn() ? '' : ' <small>(off for the site)</small>' ?></th><th scope="col">Browser push</th></tr></thead>
      <tbody>
      <?php foreach (CC::EVENTS as $ev => [$label]): $p = $prefs[$ev]; ?>
        <tr><td><?= e($label) ?></td>
          <?php foreach (['inapp' => 'In the CMS', 'email' => 'Email', 'push' => 'Browser push'] as $ch => $chl): ?>
          <td><input type="checkbox" name="prefs[<?= e($ev) ?>][<?= $ch ?>]" value="1"<?= $p[$ch] ? ' checked' : '' ?> aria-label="<?= e($chl . ': ' . $label) ?>"></td>
          <?php endforeach; ?></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <p class="hint">Saving a story repeatedly sends at most one “updated” notice per story every 30 minutes. Autosaves never notify anyone.</p>
    <button class="btn" type="submit"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save preferences</button>
  </div>
</form>
<section class="panel" style="max-width:860px;margin-top:var(--sp-5)" aria-labelledby="pushH">
  <div class="panel-body">
    <h2 class="panel-title" id="pushH"><i class="fa-solid fa-bell" aria-hidden="true"></i>Browser push on this device</h2>
    <?php if (!$pushReady || $vapid === ''): ?>
    <p class="hint">Push notifications are switched off for the site (Admin → Push Notifications → Settings).</p>
    <?php else: ?>
    <p class="hint" id="spState">Checking this browser…</p>
    <div class="btn-group"><button type="button" class="btn ghost" id="spOn" hidden>Turn on for this browser</button><button type="button" class="btn ghost" id="spOff" hidden>Turn off for this browser</button></div>
    <p class="hint">You receive the events ticked under “Browser push” above, even when the CMS is closed. Uses the site’s own push service; no third party.</p>
    <script>
    (function(){
      var st = document.getElementById('spState'), on = document.getElementById('spOn'), off = document.getElementById('spOff');
      var csrf = document.querySelector('meta[name=admin-csrf]').content, key = <?= json_encode($vapid) ?>;
      if (!('serviceWorker' in navigator) || !('PushManager' in window)) { st.textContent = 'This browser does not support push notifications.'; return; }
      function b64(s){ s = s.replace(/-/g, '+').replace(/_/g, '/'); while (s.length % 4) s += '='; var r = atob(s), a = new Uint8Array(r.length); for (var i = 0; i < r.length; i++) a[i] = r.charCodeAt(i); return a; }
      function post(action, sub){ var j = sub.toJSON(); return fetch('collab-api.php?action=' + action, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF': csrf }, body: JSON.stringify({ action: action, endpoint: j.endpoint, p256dh: (j.keys || {}).p256dh, auth: (j.keys || {}).auth }) }).then(function(r){ return r.json(); }); }
      function show(sub){ st.textContent = sub ? 'Push is on for this browser.' : (Notification.permission === 'denied' ? 'Notifications are blocked for this site in the browser settings.' : 'Push is off for this browser.'); on.hidden = !!sub || Notification.permission === 'denied'; off.hidden = !sub; }
      navigator.serviceWorker.register('<?= e(base_url('sw.js')) ?>', { scope: '<?= e(rtrim((string) parse_url(base_url('/'), PHP_URL_PATH), '/') . '/') ?>' }).then(function(reg){
        return navigator.serviceWorker.ready.then(function(){ return reg.pushManager.getSubscription(); }).then(function(sub){
          show(sub);
          on.addEventListener('click', function(){
            reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: b64(key) }).then(function(s){ return post('push_subscribe', s).then(function(d){ if (!d.ok) throw new Error(d.error); show(s); }); })
              .catch(function(e){ st.textContent = 'Could not turn push on: ' + (e && e.message ? e.message : 'permission not given'); });
          });
          off.addEventListener('click', function(){ reg.pushManager.getSubscription().then(function(s){ if (!s) return show(null); return post('push_unsubscribe', s).then(function(){ show(null); }); }); });
        });
      }).catch(function(){ st.textContent = 'The service worker could not start, so push is not available here.'; });
    })();
    </script>
    <?php endif; ?>
  </div>
</section>
<?php endif; ?>
<?php require __DIR__ . '/includes/foot.php';
