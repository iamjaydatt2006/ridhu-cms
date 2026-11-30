<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';
require __DIR__ . '/includes/push-ui.php';

use App\Auth;
use App\Push\Config;
use App\Push\Notifications;
use App\Push\Payload;
use App\Push\Schema;
use App\Push\Sender;
use App\Push\Templates;
use App\Settings;
use App\WebPush;

Auth::requireRole('admin');
Schema::ready();

$errors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $act = (string) ($_POST['action'] ?? 'save');
    if ($act === 'save') {
        $in = $_POST;
        foreach (['push_enabled', 'push_require_approval', 'push_article_image', 'push_prompt_enabled', 'push_footer_toggle'] as $b) {
            $in[$b] = !empty($_POST[$b]) ? '1' : '0';                    // unticked boxes are not sent
        }
        $errors = Config::save($in);
        if ($errors === []) {
            $_SESSION['_admin_flash'] = 'Settings saved.';
            redirect(base_url('admin/push-settings.php'));
        }
    } elseif ($act === 'regenerate') {
        if (trim((string) ($_POST['confirm'] ?? '')) !== 'NEW KEYS') {
            $_SESSION['_admin_err'] = 'Type NEW KEYS to confirm. Nothing was changed.';
        } elseif (WebPush::keys()['source'] === 'config') {
            $_SESSION['_admin_err'] = 'The key is set in config/config.php (push.vapid_private); change it there.';
        } else {
            WebPush::regenerateKeys();
            $_SESSION['_admin_flash'] = 'New VAPID keys created. Existing subscriptions were marked invalid; readers subscribe again on their next visit.';
        }
        redirect(base_url('admin/push-settings.php#vapid'));
    } elseif ($act === 'test') {
        $aud = ['devices' => [], 'browsers' => [], 'groups' => [], 'test' => true];
        if (Notifications::audienceCount($aud) === 0) {
            $_SESSION['_admin_err'] = 'No test device yet. In Subscribers, use “Use this browser as a test device”.';
        } else {
            [$spec] = Payload::clean(['title' => Config::defaultTitle(), 'body' => 'Test notification from ' . site_name() . ' · ' . date('H:i:s'), 'options' => ['tag' => 'test']]);
            $id = Notifications::create($spec, $aud, 'now', null, ['source' => 'test']);
            Sender::run(20.0, $id);
            $n = Notifications::find($id);
            $_SESSION['_admin_flash'] = 'Test notification: ' . $n['delivered'] . ' of ' . $n['total'] . ' test device(s) accepted by the push service.';
        }
        redirect(base_url('admin/push-settings.php'));
    }
}
$flash = $_SESSION['_admin_flash'] ?? null;
$err = $_SESSION['_admin_err'] ?? null;
unset($_SESSION['_admin_flash'], $_SESSION['_admin_err']);
$v = static fn (string $k): string => (string) ($_POST[$k] ?? Config::get($k));
$keys = WebPush::keys();
$cronLast = (string) (Settings::raw('push_cron_last') ?? '');
$cronOk = $cronLast !== '' && strtotime($cronLast) > time() - 300;
$mode = $_POST['push_mode'] ?? Config::mode();

$adminTitle = 'Push settings';
$adminActive = 'push';
require __DIR__ . '/includes/head.php';
$chk = static fn (string $k, string $label, string $hint = ''): string => '<label class="check"><input type="checkbox" name="' . $k . '" value="1"' . ((string) ($_POST[$k] ?? Config::get($k)) === '1' ? ' checked' : '') . '> ' . e($label) . ($hint !== '' ? ' <span class="hint">' . e($hint) . '</span>' : '') . '</label>';
$num = static fn (string $k, string $label, int $min, int $max, string $unit = ''): string => '<label class="f-label">' . e($label) . '<span class="push-num"><input type="number" name="' . $k . '" min="' . $min . '" max="' . $max . '" value="' . e($v($k)) . '">' . ($unit !== '' ? '<span class="hint">' . e($unit) . '</span>' : '') . '</span></label>';
$txt = static fn (string $k, string $label, int $max, string $ph = ''): string => '<label class="f-label">' . e($label) . '<input name="' . $k . '" maxlength="' . $max . '" value="' . e($v($k)) . '" placeholder="' . e($ph) . '"></label>';
$pt = Config::promptTexts();
?>
<div class="page-head">
  <div><h1><i class="fa-solid fa-sliders" aria-hidden="true"></i>Push settings</h1><p>One place for everything about push notifications.</p></div>
  <div class="page-actions"><form method="post" class="inline-form"><?= csrf_field() ?><button class="btn ghost" name="action" value="test"><i class="fa-solid fa-vial" aria-hidden="true"></i>Send a test notification</button></form></div>
</div>
<?php push_nav('settings'); ?>
<?php if ($flash): ?><div class="alert alert-success" role="status"><?= e((string) $flash) ?></div><?php endif; ?>
<?php if ($err): ?><div class="alert alert-danger" role="alert"><?= e((string) $err) ?></div><?php endif; ?>
<?php if ($errors): ?><div class="alert alert-danger" role="alert"><?= e(implode(' ', $errors)) ?></div><?php endif; ?>
<?php if (!$cronOk): ?><div class="alert alert-warning" role="status">Cron has not run tools/cron.php in the last 5 minutes<?= $cronLast !== '' ? ' (last ' . e(fmt_date($cronLast, 'j M, H:i')) . ')' : '' ?>. Scheduled notifications and retries are then only sent when pages are visited. <a href="hosting.php#cron">Add the cron job</a> (Hosting &amp; Server).</div><?php endif; ?>

<form method="post" class="push-settings">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="save">
  <section class="panel" aria-labelledby="s-gen"><div class="panel-head"><h2 class="panel-title" id="s-gen">General</h2></div>
    <div class="panel-body form-stack">
      <?= $chk('push_enabled', 'Push notifications are on', 'Off: nothing is sent and the website offers no subscription.') ?>
      <div class="push-grid">
        <?= $txt('push_default_title', 'Default title', 120, site_name()) ?>
        <?= $txt('push_default_url', 'Default destination URL', 500, base_url('/')) ?>
        <label class="f-label">Default priority<select name="push_urgency"><?php foreach (Config::URGENCY as $k => $l): ?><option value="<?= $k ?>"<?= $v('push_urgency') === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
        <?= $num('push_ttl', 'Keep for offline devices', 60, 2419200, 'seconds (86400 = 1 day)') ?>
        <?= $txt('push_lang', 'Notification language', 12, (string) setting('site_lang', 'en')) ?>
      </div>
      <p class="hint">Icons, badge and the default image: <a href="push-branding.php">Icons &amp; branding</a>. Reusable texts: <a href="push-templates.php">Templates</a>.</p>
    </div></section>

  <section class="panel" aria-labelledby="s-auto"><div class="panel-head"><h2 class="panel-title" id="s-auto">Automatic article notifications</h2><p>When a story is published (also on schedule). Each story can override this in the editor.</p></div>
    <div class="panel-body form-stack">
      <div class="choice-list">
        <?php foreach (['all' => ['Every newly published story', 'Uses the “New article” template, or “Breaking news” for stories marked Breaking.'], 'breaking' => ['Only stories marked Breaking', 'Fewer, more important alerts.'], 'off' => ['Off', 'Only notifications you compose, or stories set to “Send” in the editor.']] as $k => [$t, $d]): ?>
        <label class="choice"><input type="radio" name="push_mode" value="<?= $k ?>"<?= $mode === $k ? ' checked' : '' ?>><span><span class="choice-t"><?= e($t) ?></span><span class="choice-d"><?= e($d) ?></span></span></label>
        <?php endforeach; ?>
      </div>
      <?= $chk('push_require_approval', 'Manual approval: automatic notifications wait in History until an editor approves them') ?>
      <?= $chk('push_article_image', 'Show the featured image of the story (where the browser supports images)') ?>
      <p class="hint">A story is announced once: saving it again, unpublishing and republishing, or bulk publishing never sends it twice. Drafts are never sent. Stories published more than 6 hours ago (re-publishing an old story) are not announced unless they are Breaking or set to “Send”.</p>
    </div></section>

  <section class="panel" aria-labelledby="s-prompt"><div class="panel-head"><h2 class="panel-title" id="s-prompt">Website subscription prompt</h2><p>The site's own invitation appears first; the browser's permission question only follows a click on “<?= e($pt['allow']) ?>”.</p></div>
    <div class="panel-body form-stack">
      <?= $chk('push_prompt_enabled', 'Show the invitation to readers') ?>
      <?= $chk('push_footer_toggle', 'Show a “Notifications” on / off button in the footer', 'Lets readers subscribe later or unsubscribe at any time.') ?>
      <div class="push-grid">
        <?= $num('push_prompt_views', 'Show from page view number', 1, 20) ?>
        <?= $num('push_prompt_delay', 'Delay on the page', 0, 600, 'seconds') ?>
        <?= $num('push_prompt_reask', 'After “Not now”, ask again after', 1, 365, 'days') ?>
        <label class="f-label">Position<select name="push_prompt_position"><?php foreach (Config::POSITIONS as $k => $l): ?><option value="<?= $k ?>"<?= $v('push_prompt_position') === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
        <?= $txt('push_prompt_title', 'Heading', 120, $pt['title']) ?>
        <?= $txt('push_prompt_text', 'Text', 300, $pt['text']) ?>
        <?= $txt('push_prompt_allow', 'Accept button', 30, $pt['allow']) ?>
        <?= $txt('push_prompt_deny', 'Decline button', 30, $pt['deny']) ?>
      </div>
      <p class="hint">The invitation is never shown again after the reader declined it in the browser, and not before the waiting time after “Not now”. Empty texts use the defaults shown (in the site language).</p>
    </div></section>

  <section class="panel" aria-labelledby="s-del"><div class="panel-head"><h2 class="panel-title" id="s-del">Delivery and retention</h2></div>
    <div class="panel-body form-stack">
      <div class="push-grid">
        <?= $num('push_rate_per_minute', 'Deliveries per minute (rate limit)', 60, 60000) ?>
        <?= $num('push_concurrency', 'Parallel requests', 1, 50) ?>
        <?= $num('push_retention_logs', 'Keep delivery logs', 7, 3650, 'days') ?>
        <?= $num('push_retention_notifications', 'Keep notification history', 30, 3650, 'days') ?>
        <?= $num('push_retention_subs', 'Delete unsubscribed / expired records after', 7, 3650, 'days') ?>
      </div>
      <p class="hint">Temporary failures (push service busy, timeouts) are retried up to <?= Sender::MAX_ATTEMPTS ?> times over about 20 minutes. Expired subscriptions (404 / 410) stop receiving at once; rejected ones (400 / 403) are marked invalid. Cron (tools/cron.php) sends scheduled notifications and retries every minute<?= $cronLast !== '' ? '; last run ' . e(fmt_date($cronLast, 'j M, H:i:s')) : '' ?>.</p>
    </div></section>

  <section class="panel" aria-labelledby="s-tz"><div class="panel-head"><h2 class="panel-title" id="s-tz">Time zone</h2></div>
    <div class="panel-body"><p>Scheduled notifications use the website's time zone: <strong><?= e(date_default_timezone_get()) ?></strong> (UTC<?= e(date('P')) ?>, now <?= e(date('j M Y, H:i')) ?>). It is set with <code>app.timezone</code> in config/config.php, so stories and notifications always share one clock.</p></div></section>

  <section class="panel" id="vapid" aria-labelledby="s-vapid"><div class="panel-head"><h2 class="panel-title" id="s-vapid">VAPID (server identity)</h2><p>Browsers accept messages only from the server key they subscribed with. The private key never leaves the server.</p></div>
    <div class="panel-body form-stack">
      <div class="field"><label for="s-pub">Public key</label><input id="s-pub" value="<?= e($keys['public']) ?>" readonly class="mono"></div>
      <p class="hint">Private key: stored <?= $keys['source'] === 'config' ? 'in config/config.php (push.vapid_private)' : 'in the database (settings), readable only by the server' ?>. It is not shown here.</p>
      <?= $txt('push_vapid_subject', 'Contact for the push services', 200, WebPush::subject()) ?>
      <p class="hint">mailto:you@example.com or an https:// address; push services use it if they need to reach you.</p>
    </div></section>

  <div class="push-actions"><button class="btn" type="submit"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save settings</button></div>
</form>

<section class="panel" aria-labelledby="s-regen">
  <div class="panel-head"><h2 class="panel-title" id="s-regen">Replace the VAPID keys</h2><p>Only if the private key was exposed. Every current subscription stops working; readers who come back are subscribed again automatically.</p></div>
  <form method="post" class="panel-body push-inline-danger"><?= csrf_field() ?>
    <label class="f-label">Type NEW KEYS to confirm<input name="confirm" autocomplete="off"></label>
    <button class="btn ghost danger" name="action" value="regenerate" data-confirm="Replace the keys? All current subscriptions stop working."><i class="fa-solid fa-key" aria-hidden="true"></i>Replace keys</button>
  </form>
</section>
<?php require __DIR__ . '/includes/foot.php';
