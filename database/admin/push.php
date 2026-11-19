<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Database;
use App\Settings;
use App\WebPush;

Auth::requirePermission('push');

$flash = null;
$err   = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');
    try {
        if ($action === 'auto') {
            $mode = (string) ($_POST['push_mode'] ?? 'off');
            $mode = in_array($mode, ['all', 'breaking', 'off'], true) ? $mode : 'off';
            Settings::set('push_mode', $mode);
            Settings::set('push_auto', $mode === 'off' ? '0' : '1');
            $flash = ['all' => 'Automatic push is ON for every newly published story.', 'breaking' => 'Automatic push is ON for Breaking stories only.', 'off' => 'Automatic push is OFF.'][$mode];
        } elseif ($action === 'custom') {
            $title = trim((string) ($_POST['title'] ?? ''));
            $body  = trim((string) ($_POST['body'] ?? ''));
            $url   = trim((string) ($_POST['url'] ?? ''));
            if ($title === '' || mb_strlen($title) > 80) {
                $err = 'Enter a title (up to 80 characters).';
            } elseif (mb_strlen($body) > 180) {
                $err = 'The text can be at most 180 characters.';
            } else {
                if ($url === '' || !preg_match('#^https?://#i', $url)) {
                    $url = base_url();
                }
                $r = WebPush::broadcast(['title' => $title, 'body' => $body, 'url' => $url, 'icon' => base_url('assets/img/favicon-192.png'), 'tag' => 'custom-' . time()]);
                $flash = "Sent to {$r['sent']} reader(s)" . ($r['removed'] ? ", {$r['removed']} expired subscription(s) removed" : '') . ($r['failed'] ? ", {$r['failed']} could not be reached" : '') . '.';
            }
        } elseif ($action === 'story') {
            WebPush::ensureArticleColumn();
            $a = Database::selectOne(
                "SELECT a.id, a.slug, a.title, a.featured_image, a.is_breaking, c.name AS category_name
                   FROM articles a LEFT JOIN categories c ON c.id = a.category_id
                  WHERE a.id = :i AND a.status = 'published'",
                [':i' => (int) ($_POST['id'] ?? 0)]
            );
            if ($a === null) {
                $err = 'That story is not published.';
            } else {
                $r = WebPush::broadcast(WebPush::messageForArticle($a));
                Database::execute('UPDATE articles SET push_sent_at = NOW() WHERE id = :i', [':i' => (int) $a['id']]);
                $flash = "“" . mb_substr((string) $a['title'], 0, 50) . "…” sent to {$r['sent']} reader(s)" . ($r['failed'] ? ", {$r['failed']} could not be reached" : '') . '.';
            }
        }
    } catch (Throwable $e) {
        error_log('[push-admin] ' . $e->getMessage());
        $err = 'Could not send: ' . $e->getMessage();
    }
    if ($flash !== null) {
        $_SESSION['_admin_flash'] = $flash;
    }
    if ($err !== null) {
        $_SESSION['_admin_err'] = $err;
    }
    redirect(base_url('admin/push.php'));
}

$flash = $_SESSION['_admin_flash'] ?? null;
$err   = $_SESSION['_admin_err'] ?? null;
unset($_SESSION['_admin_flash'], $_SESSION['_admin_err']);

WebPush::ensureArticleColumn();
$subs   = WebPush::count();
$mode   = WebPush::mode();
$last   = json_decode((string) setting('push_last', ''), true);
$recent = Database::select(
    "SELECT id, title, is_breaking, published_at, push_sent_at FROM articles
      WHERE status = 'published' AND published_at <= NOW() ORDER BY published_at DESC LIMIT 12"
);

$adminTitle  = 'Push notifications';
$adminActive = 'push';
require __DIR__ . '/includes/head.php';
?>
<?php
$modeLabel = ['all' => 'Every new story', 'breaking' => 'Breaking stories only', 'off' => 'Off'][$mode] ?? 'Off';
$siteHost  = (string) parse_url(base_url(), PHP_URL_HOST);
?>
<div class="page-head">
  <div>
    <h1><i class="fa-solid fa-bell" aria-hidden="true"></i>Push notifications</h1>
    <p>Browser notifications for readers who tapped “चालू करें” on the website.</p>
  </div>
  <div class="page-actions"><a class="btn ghost" href="#compose"><i class="fa-solid fa-paper-plane" aria-hidden="true"></i>Send a message</a></div>
</div>

<?php if ($flash !== null): ?>
<div class="alert alert-success" role="status"><?= e((string) $flash) ?></div>
<?php endif; ?>
<?php if ($err !== null): ?>
<div class="alert alert-danger" role="alert"><?= e((string) $err) ?></div>
<?php endif; ?>

<div class="push-overview">
  <section class="panel" aria-labelledby="subsTitle">
    <div class="sub-stat">
      <span class="ic" aria-hidden="true"><i class="fa-solid fa-users"></i></span>
      <h2 class="sr-only" id="subsTitle">Subscribers</h2>
      <div class="stat-num"><?= number_format((int) $subs) ?></div>
      <p>reader<?= (int) $subs === 1 ? '' : 's' ?> can receive notifications</p>
      <dl>
        <dt>Automatic sending</dt><dd><?= e($modeLabel) ?></dd>
        <?php if (is_array($last)): ?>
        <dt>Last send</dt><dd><?= e((string) ($last['at'] ?? '—')) ?></dd>
        <dt>Delivered</dt><dd><?= (int) ($last['sent'] ?? 0) ?> / <?= (int) ($last['subs'] ?? 0) ?></dd>
        <?php endif; ?>
      </dl>
    </div>
  </section>

  <section class="panel" aria-labelledby="autoTitle">
    <div class="panel-head"><h2 class="panel-title" id="autoTitle">Send automatically when a story is published</h2></div>
    <form method="post" class="panel-body form-stack">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="auto">
      <fieldset>
        <legend class="sr-only">Automatic notification mode</legend>
        <div class="choice-list">
          <label class="choice"><input type="radio" name="push_mode" value="all"<?= $mode === 'all' ? ' checked' : '' ?>>
            <span><span class="choice-t">Every new story<span class="tagline">Recommended</span></span><span class="choice-d">Readers get a notification each time a story goes live.</span></span></label>
          <label class="choice"><input type="radio" name="push_mode" value="breaking"<?= $mode === 'breaking' ? ' checked' : '' ?>>
            <span><span class="choice-t">Only stories marked Breaking</span><span class="choice-d">Fewer, more important alerts. Tick “Breaking” in the article editor.</span></span></label>
          <label class="choice"><input type="radio" name="push_mode" value="off"<?= $mode === 'off' ? ' checked' : '' ?>>
            <span><span class="choice-t">Off — send manually only</span><span class="choice-d">Nothing is sent automatically. Use the form or the story list below.</span></span></label>
        </div>
      </fieldset>
      <div class="form-actions"><button class="btn" type="submit"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save setting</button></div>
    </form>
  </section>
</div>

<?php if (is_array($last)): ?>
<section class="panel" aria-labelledby="lastTitle">
  <div class="panel-head"><h2 class="panel-title" id="lastTitle">Last send</h2><span class="muted" style="font-size:var(--fs-sm)"><?= e((string) ($last['at'] ?? '')) ?></span></div>
  <div class="panel-body">
    <p style="margin-bottom:var(--sp-4)">“<?= e(mb_substr((string) ($last['title'] ?? ''), 0, 90)) ?>”</p>
    <div class="kpis">
      <div class="kpi"><span class="kl">Subscribers tried</span><span class="kn"><?= (int) ($last['subs'] ?? 0) ?></span></div>
      <div class="kpi"><span class="kl">Delivered</span><span class="kn"><?= (int) ($last['sent'] ?? 0) ?></span></div>
      <div class="kpi"><span class="kl">Expired &amp; removed</span><span class="kn"><?= (int) ($last['removed'] ?? 0) ?></span></div>
      <div class="kpi"><span class="kl">Failed</span><span class="kn"><?= (int) ($last['failed'] ?? 0) ?></span></div>
    </div>
    <?php if (!empty($last['codes'])): ?><p class="hint" style="margin-top:var(--sp-3)">Push-service replies: <?= e(json_encode($last['codes'])) ?><?= !empty($last['err']) ? ' · ' . e((string) $last['err']) : '' ?></p><?php endif; ?>
  </div>
</section>
<?php endif; ?>

<section class="panel" id="compose" aria-labelledby="composeTitle">
  <div class="panel-head"><h2 class="panel-title" id="composeTitle">Send a message now</h2><p>Goes to all <?= number_format((int) $subs) ?> subscribed reader<?= (int) $subs === 1 ? '' : 's' ?> immediately.</p></div>
  <div class="panel-body compose">
    <form method="post" class="form-stack" id="pushForm" onsubmit="return confirm('Send this to all <?= (int) $subs ?> subscribed readers now?')">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="custom">
      <div class="field">
        <div class="f-head"><label for="pTitle">Title <span class="req" aria-hidden="true">*</span></label><span class="char-count" id="pTitleN" aria-live="polite">0 / 80</span></div>
        <input id="pTitle" name="title" maxlength="80" required placeholder="e.g. ब्रेकिंग • देश" aria-describedby="pTitleN">
      </div>
      <div class="field">
        <div class="f-head"><label for="pBody">Message <small>(optional)</small></label><span class="char-count" id="pBodyN" aria-live="polite">0 / 180</span></div>
        <textarea id="pBody" name="body" maxlength="180" rows="3" placeholder="One line of news" aria-describedby="pBodyN"></textarea>
      </div>
      <div class="field">
        <label for="pUrl">Opens this page <small>(optional)</small></label>
        <input id="pUrl" name="url" type="url" inputmode="url" placeholder="https://<?= e($siteHost) ?>/article/…" aria-describedby="pUrlHelp">
        <p class="hint" id="pUrlHelp">Leave blank to open the home page. Must start with https://</p>
      </div>
      <div class="form-actions">
        <button class="btn" type="submit"<?= (int) $subs === 0 ? ' disabled' : '' ?>><i class="fa-solid fa-paper-plane" aria-hidden="true"></i>Send to everyone</button>
        <?php if ((int) $subs === 0): ?><p class="hint">No subscribers yet — sending is disabled.</p><?php endif; ?>
      </div>
    </form>
    <div aria-hidden="true">
      <p class="hint" style="margin-bottom:var(--sp-2)">Preview</p>
      <div class="push-preview">
        <div class="pp-bar"><i class="fa-solid fa-bell"></i><?= e($siteHost) ?> · now</div>
        <div class="pp-body"><span class="pp-ic"><?= e(mb_strtoupper(mb_substr((string) setting('site_name', 'B'), 0, 1))) ?></span>
          <div><b id="ppTitle">Notification title</b><p id="ppBody">Your message appears here.</p><small id="ppUrl"><?= e(base_url()) ?></small></div></div>
      </div>
    </div>
  </div>
</section>

<section class="panel" aria-labelledby="recentTitle">
  <div class="panel-head"><h2 class="panel-title" id="recentTitle">Push one of the latest stories</h2></div>
  <div class="panel-body tbl-wrap">
    <table data-nosort aria-labelledby="recentTitle">
      <thead><tr><th scope="col">Story</th><th scope="col">Published</th><th scope="col">Push status</th><th scope="col" class="num"><span class="sr-only">Action</span></th></tr></thead>
      <tbody>
      <?php if ($recent === []): ?><tr><td colspan="4" class="empty">No published stories yet.</td></tr><?php endif; ?>
      <?php foreach ($recent as $a): ?>
        <tr>
          <td style="white-space:normal;min-width:260px"><?= $a['is_breaking'] ? '<span class="pill p-spam" style="margin-right:var(--sp-2)">Breaking</span>' : '' ?><?= e(mb_substr((string) $a['title'], 0, 90)) ?></td>
          <td><time datetime="<?= e(date('c', (int) strtotime((string) $a['published_at']))) ?>"><?= e(date('d M, H:i', (int) strtotime((string) $a['published_at']))) ?></time></td>
          <td><?= $a['push_sent_at'] ? '<span class="pill p-pub"><i class="fa-solid fa-check" aria-hidden="true"></i>Sent ' . e(date('d M H:i', (int) strtotime((string) $a['push_sent_at']))) . '</span>' : '<span class="muted">Not sent</span>' ?></td>
          <td class="num">
            <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="story"><input type="hidden" name="id" value="<?= (int) $a['id'] ?>">
              <button class="btn sm ghost" type="submit"<?= (int) $subs === 0 ? ' disabled' : '' ?> onclick="return confirm('Push this story to all <?= (int) $subs ?> subscribed readers?')"><i class="fa-solid fa-paper-plane" aria-hidden="true"></i><?= $a['push_sent_at'] ? 'Send again' : 'Send' ?></button></form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>
<script>
(function(){
  var home = <?= json_encode(base_url()) ?>;
  function bind(id, out, n, max, fallback){
    var i = document.getElementById(id), o = document.getElementById(out), c = document.getElementById(n);
    function upd(){ var v = i.value.trim(); if (c) c.textContent = i.value.length + ' / ' + max; if (o) o.textContent = v || fallback; }
    i.addEventListener('input', upd); upd();
  }
  bind('pTitle', 'ppTitle', 'pTitleN', 80, 'Notification title');
  bind('pBody', 'ppBody', 'pBodyN', 180, 'Your message appears here.');
  var u = document.getElementById('pUrl'), pu = document.getElementById('ppUrl');
  u.addEventListener('input', function(){ pu.textContent = /^https?:\/\//i.test(u.value.trim()) ? u.value.trim() : home; });
})();
</script>
<?php require __DIR__ . '/includes/foot.php';
