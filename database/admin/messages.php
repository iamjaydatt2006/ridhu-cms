<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\ContactMessages;

Auth::requirePermission('messages');

$isAjax = (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');
    $id     = (int) ($_POST['id'] ?? 0);
    $msg    = '';
    if ($action === 'read' && $id > 0)   { ContactMessages::markRead($id);   $msg = 'Marked as read.'; }
    if ($action === 'unread' && $id > 0) { ContactMessages::markUnread($id); $msg = 'Marked as unread.'; }
    if ($action === 'delete' && $id > 0) { ContactMessages::delete($id);     $msg = 'Message deleted.'; }
    if ($action === 'read_all')          { ContactMessages::markAllRead();   $msg = 'All messages marked as read.'; }
    if ($action === 'delete_read')       { ContactMessages::deleteRead();    $msg = 'Read messages deleted.'; }
    if ($isAjax) {
        header('Content-Type: application/json');
        echo json_encode(['ok' => true, 'unread' => ContactMessages::unreadCount()]);
        exit;
    }
    $_SESSION['_admin_flash'] = $msg;
    redirect(base_url('admin/messages.php'));
}

$rows   = ContactMessages::all();
$bulk   = bulk_resource('messages');
$bulkStates = bulk_states($bulk, array_map(static fn ($m) => (int) $m['id'], $rows));
$unread = ContactMessages::unreadCount();
$flash  = $_SESSION['_admin_flash'] ?? null;
unset($_SESSION['_admin_flash']);

$adminTitle  = 'Messages';
$adminActive = 'messages';
require __DIR__ . '/includes/head.php';

$initial = static function (string $n): string {
    $n = trim($n);
    return $n === '' ? '?' : mb_strtoupper(mb_substr($n, 0, 1));
};
$snippet = static function (string $t, int $n = 90): string {
    $t = trim((string) preg_replace('/\s+/u', ' ', $t));
    return mb_strlen($t) > $n ? mb_substr($t, 0, $n) . '…' : $t;
};
?>
<?php $total = count($rows); $readN = $total - $unread; ?>
<div class="page-head">
  <div>
    <h1><i class="fa-solid fa-envelope" aria-hidden="true"></i>Messages</h1>
    <p><span id="msgCount"><?= $total ?> message<?= $total === 1 ? '' : 's' ?></span> &middot; <span id="unreadCount"><?= $unread ?></span> unread &middot; from the website contact form</p>
  </div>
  <?php if ($rows !== []): ?>
  <div class="page-actions">
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="read_all"><button class="btn ghost" type="submit"<?= $unread === 0 ? ' disabled' : '' ?>><i class="fa-solid fa-check-double" aria-hidden="true"></i>Mark all as read</button></form>
    <form method="post" onsubmit="return confirm('Delete ALL read messages? This cannot be undone.');"><?= csrf_field() ?><input type="hidden" name="action" value="delete_read"><button class="btn danger" type="submit"<?= $readN === 0 ? ' disabled' : '' ?>><i class="fa-solid fa-trash" aria-hidden="true"></i>Delete read</button></form>
  </div>
  <?php endif; ?>
</div>

<?php if ($flash !== null && $flash !== ''): ?>
<div class="alert alert-success" role="status"><?= e((string) $flash) ?></div>
<?php endif; ?>

<?php if ($rows === []): ?>
  <div class="panel"><div class="empty"><i class="fa-solid fa-envelope-open" aria-hidden="true"></i><p>No messages yet. Submissions from the Contact form will appear here.</p></div></div>
<?php else: ?>
<?= bulk_toolbar($bulk, [], $total) ?>

<div class="inbox" id="inbox">
  <section class="inbox-list" aria-label="Inbox">
    <div class="inbox-tools">
      <label class="search-field"><span class="sr-only">Search messages</span><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
        <input type="search" id="mSearch" placeholder="Search name, email, subject…" autocomplete="off"></label>
    </div>
    <div class="inbox-tabs" role="group" aria-label="Filter messages">
      <button type="button" aria-pressed="true" data-f="all">All <span class="count" id="tabAll"><?= $total ?></span></button>
      <button type="button" aria-pressed="false" data-f="unread">Unread <span class="count" id="tabUnread"><?= $unread ?></span></button>
      <button type="button" aria-pressed="false" data-f="read">Read <span class="count" id="tabRead"><?= $readN ?></span></button>
    </div>
    <ul class="inbox-items" id="mList" aria-label="Messages">
      <?php foreach ($rows as $m):
          $isRead = (bool) $m['is_read'];
          $subj   = ($m['subject'] ?? '') !== '' ? (string) $m['subject'] : '(no subject)';
          $when   = (string) $m['created_at'];
          $iso    = date('c', (int) strtotime($when));
      ?>
      <li class="bulk-row">
        <?php if ($bulk !== null): ?><span class="im-ck"><?= bulk_check($bulk, (int) $m['id'], $bulkStates, 'message from ' . $m['name']) ?></span><?php endif; ?>
        <button type="button" class="im <?= $isRead ? 'read' : 'unread' ?>" data-id="<?= (int) $m['id'] ?>" data-read="<?= $isRead ? 1 : 0 ?>"
                data-q="<?= e(mb_strtolower($m['name'] . ' ' . $m['email'] . ' ' . $subj . ' ' . $m['body'])) ?>" aria-pressed="false">
          <span class="av" aria-hidden="true"><?= e($initial((string) $m['name'])) ?></span>
          <span class="tx">
            <span class="r1">
              <span class="nm"><i class="ud" aria-hidden="true"></i><span><?= e($m['name']) ?></span><?php if (!$isRead): ?><span class="sr-only"> (unread)</span><?php endif; ?></span>
              <time class="dt" datetime="<?= e($iso) ?>"><?= e(fmt_date($when, date('Y', (int) strtotime($when)) === date('Y') ? 'M j' : 'M j, Y')) ?></time>
            </span>
            <span class="sj"><?= e($subj) ?></span>
            <span class="sn"><?= e($snippet((string) $m['body'])) ?></span>
          </span>
          <template class="full">
            <div class="iv-head">
              <div>
                <h2><?= e($subj) ?></h2>
                <div class="iv-from">
                  <span class="av" aria-hidden="true"><?= e($initial((string) $m['name'])) ?></span>
                  <div><b><?= e($m['name']) ?></b>
                    <div class="iv-meta"><a href="mailto:<?= e($m['email']) ?>"><?= e($m['email']) ?></a><time datetime="<?= e($iso) ?>"><?= e(fmt_date($when, 'M j, Y · g:i A')) ?></time></div>
                  </div>
                </div>
              </div>
              <div class="iv-act">
                <a class="btn" href="mailto:<?= e($m['email']) ?>?subject=<?= e(rawurlencode('Re: ' . $subj)) ?>"><i class="fa-solid fa-reply" aria-hidden="true"></i>Reply</a>
                <button type="button" class="btn ghost js-toggle-read"><i class="fa-solid fa-envelope" aria-hidden="true"></i><span><?= $isRead ? 'Mark unread' : 'Mark read' ?></span></button>
                <button type="button" class="btn danger js-del"><i class="fa-solid fa-trash" aria-hidden="true"></i>Delete</button>
              </div>
            </div>
            <div class="iv-body"><?= e($m['body']) ?></div>
          </template>
        </button>
      </li>
      <?php endforeach; ?>
      <li class="empty" id="mNone" hidden><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i><p>No messages match.</p></li>
    </ul>
  </section>
  <section class="inbox-view" id="mView" aria-label="Message" aria-live="polite">
    <div class="iv-empty" id="mPlaceholder"><i class="fa-solid fa-envelope-open" aria-hidden="true"></i><p>Select a message to read it.</p></div>
    <div id="mDetail"></div>
  </section>
</div>
<script>
(function(){
  var CSRF = <?= json_encode(csrf_token()) ?>;
  var inbox = document.getElementById('inbox'), list = document.getElementById('mList'),
      detail = document.getElementById('mDetail'), ph = document.getElementById('mPlaceholder'),
      search = document.getElementById('mSearch'), none = document.getElementById('mNone');
  var tabs = Array.prototype.slice.call(document.querySelectorAll('.inbox-tabs [data-f]'));
  var filter = 'all', cur = null, narrow = window.matchMedia('(max-width:860px)');
  function items(){ return Array.prototype.slice.call(list.querySelectorAll('.im')); }
  function post(action, id){
    var fd = new FormData(); fd.append('_csrf', CSRF); fd.append('action', action); if (id) fd.append('id', id);
    return fetch('messages.php', {method:'POST', body:fd, headers:{'X-Requested-With':'fetch'}, credentials:'same-origin'})
      .then(function(r){ if(!r.ok) throw new Error(r.status); return r.json(); });
  }
  function fail(){ alert('That did not work — please reload the page and try again.'); }
  function counts(unread){
    var all = items().length, set = function(id, v){ var el = document.getElementById(id); if (el) el.textContent = v; };
    set('unreadCount', unread); set('tabUnread', unread); set('tabAll', all); set('tabRead', all - unread);
    set('msgCount', all + ' message' + (all === 1 ? '' : 's'));
    var badge = document.querySelector('.sb-nav a[href="messages.php"] .sb-badge'); if (badge) { badge.textContent = unread; badge.hidden = unread === 0; }
  }
  function apply(){
    var q = (search.value || '').toLowerCase().trim(), shown = 0;
    items().forEach(function(el){
      var r = el.dataset.read === '1';
      var ok = (filter === 'all' || (filter === 'unread' && !r) || (filter === 'read' && r)) && (!q || el.dataset.q.indexOf(q) !== -1);
      el.parentElement.hidden = !ok; if (ok) shown++;
    });
    none.hidden = shown !== 0;
  }
  function setRead(el, read){
    el.dataset.read = read ? '1' : '0';
    el.classList.toggle('read', read); el.classList.toggle('unread', !read);
    var sr = el.querySelector('.nm .sr-only'); if (sr) sr.remove();
    if (!read) { var s = document.createElement('span'); s.className = 'sr-only'; s.textContent = ' (unread)'; el.querySelector('.nm').appendChild(s); }
  }
  function showList(){ inbox.classList.remove('open'); if (cur) cur.focus(); }
  function wire(el){
    var t = detail.querySelector('.js-toggle-read'), d = detail.querySelector('.js-del');
    t.onclick = function(){
      var wasRead = el.dataset.read === '1'; t.disabled = true;
      post(wasRead ? 'unread' : 'read', el.dataset.id).then(function(r){
        setRead(el, !wasRead); t.querySelector('span').textContent = wasRead ? 'Mark read' : 'Mark unread';
        counts(r.unread); apply();
      }).catch(fail).then(function(){ t.disabled = false; });
    };
    d.onclick = function(){
      if (!confirm('Delete this message? This cannot be undone.')) return;
      d.disabled = true;
      post('delete', el.dataset.id).then(function(r){
        el.parentElement.remove(); detail.innerHTML = ''; ph.hidden = false; cur = null; inbox.classList.remove('open');
        counts(r.unread); apply();
      }).catch(function(){ d.disabled = false; fail(); });
    };
  }
  function open(el, focusDetail){
    if (cur) { cur.classList.remove('is-active'); cur.setAttribute('aria-pressed', 'false'); }
    cur = el; el.classList.add('is-active'); el.setAttribute('aria-pressed', 'true');
    ph.hidden = true;
    detail.innerHTML = el.querySelector('template.full').innerHTML;
    inbox.classList.add('open');
    var back = document.createElement('button');
    back.type = 'button'; back.className = 'btn ghost iv-back';
    back.innerHTML = '<i class="fa-solid fa-arrow-left" aria-hidden="true"></i>Inbox';
    back.onclick = showList;
    detail.querySelector('.iv-act').prepend(back);
    if (el.dataset.read === '0') {
      setRead(el, true);
      detail.querySelector('.js-toggle-read span').textContent = 'Mark unread';
      post('read', el.dataset.id).then(function(d){ counts(d.unread); apply(); }).catch(function(){});
    }
    wire(el);
    if (focusDetail && narrow.matches) { var h = detail.querySelector('h2'); if (h) { h.tabIndex = -1; h.focus(); } }
  }
  list.addEventListener('click', function(e){ var el = e.target.closest('.im'); if (el) open(el, true); });
  list.addEventListener('keydown', function(e){                 /* ↑/↓ move between messages */
    if (e.key !== 'ArrowDown' && e.key !== 'ArrowUp') return;
    var vis = items().filter(function(x){ return !x.parentElement.hidden; }), i = vis.indexOf(document.activeElement);
    if (i < 0) return; e.preventDefault();
    var n = vis[Math.min(vis.length - 1, Math.max(0, i + (e.key === 'ArrowDown' ? 1 : -1)))]; n.focus(); if (!narrow.matches) open(n);
  });
  document.addEventListener('keydown', function(e){ if (e.key === 'Escape' && inbox.classList.contains('open') && narrow.matches) showList(); });
  tabs.forEach(function(b){
    b.addEventListener('click', function(){
      tabs.forEach(function(x){ x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
      filter = b.dataset.f; apply();
    });
  });
  search.addEventListener('input', apply);
  var first = list.querySelector('.im.unread') || list.querySelector('.im');
  if (first && !narrow.matches) open(first);
})();
</script>
<?php endif; ?>
<?php require __DIR__ . '/includes/foot.php';
