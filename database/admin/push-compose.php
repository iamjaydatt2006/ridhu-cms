<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';
require __DIR__ . '/includes/push-ui.php';

use App\Auth;
use App\Database;
use App\Push\Config;
use App\Push\Notifications;
use App\Push\Payload;
use App\Push\Schema;
use App\Push\Sender;
use App\Push\Subscribers;
use App\Push\Templates;

Auth::requirePermission('push');
Schema::ready();

/*
 * Notification composer: new notification, edit a draft / scheduled / waiting one, or start from a template or a
 * story. Buttons: Save draft · Send test (test devices only) · Send now / Schedule (after a summary).
 */
$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$existing = $id > 0 ? Notifications::find($id) : null;
if ($id > 0 && ($existing === null || !in_array($existing['status'], Notifications::EDITABLE, true))) {
    $_SESSION['_admin_err'] = 'Only drafts, scheduled notifications and those waiting for approval can be edited.';
    redirect(base_url('admin/push-history.php' . ($existing ? '?id=' . $id : '')));
}
$templates = Templates::all();
$groups = Subscribers::groups();
$errors = [];
$spec = $existing ? Notifications::spec($existing) : Payload::blank();
$aud = $existing ? $existing['audience'] : Notifications::audience([]);
$when = $existing && $existing['status'] === 'scheduled' ? 'later' : 'now';
$at = $existing ? push_local($existing['scheduled_at']) : '';
$articleId = $existing ? (int) $existing['article_id'] : (int) ($_GET['article'] ?? 0);
$templateId = $existing ? (int) $existing['template_id'] : (int) ($_GET['template'] ?? 0);

$loadArticle = static function (int $aid): ?array {
    return $aid > 0 ? Database::selectOne(
        'SELECT a.id, a.slug, a.title, a.subtitle, a.featured_image, a.published_at, a.status, a.is_breaking, a.is_trending, c.name AS category_name, u.name AS author_name
           FROM articles a LEFT JOIN categories c ON c.id = a.category_id LEFT JOIN users u ON u.id = a.author_id WHERE a.id = :i', [':i' => $aid]) : null;
};
$article = $loadArticle($articleId);

// start from a template / a story (GET)
if (!$existing && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    $tpl = $templateId > 0 ? Templates::find($templateId) : null;
    if ($tpl === null && $article !== null) {
        $tpl = Templates::forKind((int) $article['is_breaking'] === 1 ? 'breaking' : ((int) $article['is_trending'] === 1 ? 'trending' : 'article'));
    }
    if ($tpl !== null) {
        $spec = Templates::spec($tpl);
        $templateId = $tpl['id'];
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? 'draft');
    $articleId = (int) ($_POST['article_id'] ?? 0);
    $article = $loadArticle($articleId);
    $templateId = (int) ($_POST['template_id'] ?? 0);
    if ($action === 'apply_template') {                                  // without JavaScript: fill from a template
        $tpl = Templates::find($templateId);
        if ($tpl !== null) {
            $spec = Templates::spec($tpl);
        } else {
            [$spec] = Payload::clean($_POST, true);
        }
    } else {
        [$spec, $errors] = Payload::clean($_POST, $article !== null);
        $aud = Notifications::audience((string) ($_POST['audience_mode'] ?? 'all') === 'all' ? [] : (array) ($_POST['aud'] ?? []));
        $when = (string) ($_POST['when'] ?? 'now') === 'later' ? 'later' : 'now';
        $at = (string) ($_POST['scheduled_at'] ?? '');
        $atTs = App\Workflow::parseLocal($at);
        if ($action === 'send' && $when === 'later') {
            if ($atTs === null) {
                $errors['scheduled_at'] = 'Choose the date and time to send.';
            } elseif ($atTs < time() + 60) {
                $errors['scheduled_at'] = 'Choose a time at least one minute from now (' . date_default_timezone_get() . ').';
            } elseif ($atTs > time() + 366 * 86400) {
                $errors['scheduled_at'] = 'Choose a time within the next year.';
            }
        }
        if ($action === 'send' && !Config::enabled()) {
            $errors['send'] = 'Push notifications are switched off in Settings.';
        }
        if ($action === 'send' && $when === 'now' && !isset($errors['send']) && Notifications::audienceCount($aud) === 0) {
            // never report "sending" when nobody can receive it
            $errors['send'] = 'Nobody would receive this notification: no active subscriber matches the audience (' . Notifications::audienceLabel($aud) . '). Change the audience, schedule it, or save it as a draft.';
        }
        if ($errors === []) {
            $spec = Payload::render($spec, $article !== null ? Payload::articleContext($article) : []);
            if ($spec['title'] === '') { $errors['title'] = 'The title is empty after filling in the placeholders.'; }
        }
        if ($errors === [] && $action === 'test') {
            $testAud = ['devices' => [], 'browsers' => [], 'groups' => [], 'test' => true];
            if (Notifications::audienceCount($testAud) === 0) {
                $errors['test'] = 'No test device yet. Open Subscribers and select “Use this browser as a test device”, or mark a subscriber as a test device.';
            } else {
                $tid = Notifications::create($spec, $testAud, 'now', null, ['source' => 'test']);
                $r = Sender::run(20.0, $tid);
                $n = Notifications::find($tid);
                $_SESSION['_admin_flash'] = 'Test sent: ' . $n['delivered'] . ' of ' . $n['total'] . ' test device(s) accepted by the push service'
                    . ($n['failed'] || $n['expired'] ? ' (' . ($n['failed'] + $n['expired']) . ' failed or expired)' : '') . ($r['skipped'] ? '. Another send is running; the test goes out with it.' : '.');
                $_SESSION['_push_form'] = $_POST;                    // keep the composer filled in
                redirect(base_url('admin/push-compose.php' . ($id ? '?id=' . $id : '') . '#composer'));
            }
        }
        if ($errors === [] && in_array($action, ['draft', 'send'], true)) {
            $mode = $action === 'draft' ? 'draft' : ($when === 'later' ? 'schedule' : 'now');
            $sched = $mode === 'schedule' ? date('Y-m-d H:i:s', (int) $atTs) : null;
            if ($existing) {
                Notifications::update($id, $spec, $aud, $mode, $sched);
                Database::execute('UPDATE push_notifications SET template_id = :t, article_id = :a WHERE id = :i', [':t' => $templateId ?: null, ':a' => $articleId ?: null, ':i' => $id]);
            } else {
                $id = Notifications::create($spec, $aud, $mode, $sched, ['template_id' => $templateId ?: null, 'article_id' => $articleId ?: null]);
            }
            if ($mode === 'now') {
                Sender::kick();
            }
            $_SESSION['_admin_flash'] = match ($mode) {
                'draft' => 'Draft saved.',
                'schedule' => 'Scheduled for ' . date('j M Y, H:i', (int) $atTs) . ' (' . date_default_timezone_get() . ').',
                default => 'Sending to ' . number_format(Notifications::audienceCount($aud)) . ' subscriber(s). Progress is shown below.',
            };
            redirect(base_url('admin/push-history.php?id=' . $id));
        }
    }
} elseif (isset($_SESSION['_push_form'])) {                         // after a test send
    [$spec] = Payload::clean($_SESSION['_push_form'], true);
    $aud = Notifications::audience((string) ($_SESSION['_push_form']['audience_mode'] ?? 'all') === 'all' ? [] : (array) ($_SESSION['_push_form']['aud'] ?? []));
    $articleId = (int) ($_SESSION['_push_form']['article_id'] ?? 0);
    $article = $loadArticle($articleId);
    unset($_SESSION['_push_form']);
}

$flash = $_SESSION['_admin_flash'] ?? null;
unset($_SESSION['_admin_flash']);
$stats = Subscribers::stats();
$audAll = ($aud['devices'] ?? []) === [] && ($aud['browsers'] ?? []) === [] && ($aud['groups'] ?? []) === [] && empty($aud['test']);
$tplJson = array_map(static fn ($t) => ['id' => $t['id'], 'kind' => $t['kind'], 'name' => $t['name']] + Templates::spec($t), $templates);

$adminTitle = $existing ? 'Edit notification' : 'Compose notification';
$adminActive = 'push';
require __DIR__ . '/includes/head.php';
?>
<div class="page-head">
  <div><h1><i class="fa-solid fa-paper-plane" aria-hidden="true"></i><?= $existing ? 'Edit notification #' . $id : 'Compose a notification' ?></h1>
    <p><?= number_format($stats['active']) ?> active subscriber<?= $stats['active'] === 1 ? '' : 's' ?><?= $stats['test'] ? ' · ' . $stats['test'] . ' test device' . ($stats['test'] === 1 ? '' : 's') : '' ?>. Times are in <?= e(date_default_timezone_get()) ?> (now <?= e(date('H:i')) ?>).</p></div>
</div>
<?php push_nav('compose'); ?>
<?php if ($flash !== null): ?><div class="alert alert-success" role="status"><?= e((string) $flash) ?></div><?php endif; ?>
<?php if ($errors !== []): ?><div class="alert alert-danger" role="alert" id="composer-errors"><?= e(implode(' ', array_unique(array_values($errors)))) ?></div><?php endif; ?>

<form method="post" action="push-compose.php<?= $existing ? '?id=' . $id : '' ?>" class="push-composer" id="composer" data-push-composer data-rate="<?= (int) Config::get('push_rate_per_minute') ?>" novalidate>
  <?= csrf_field() ?>
  <input type="hidden" name="id" value="<?= (int) ($existing ? $id : 0) ?>">
  <div class="push-main">
    <section class="panel" aria-labelledby="c-start">
      <div class="panel-head"><h2 class="panel-title" id="c-start">Start from</h2></div>
      <div class="panel-body form-stack">
        <div class="push-grid">
          <label class="f-label">Template
            <select name="template_id" id="c-template" data-templates='<?= e((string) json_encode($tplJson, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?>'>
              <option value="0">No template</option>
              <?php foreach (Templates::KINDS as $kind => $kl): $list = array_filter($templates, static fn ($t) => $t['kind'] === $kind); if ($list === []) { continue; } ?>
              <optgroup label="<?= e($kl) ?>"><?php foreach ($list as $t): ?><option value="<?= $t['id'] ?>"<?= $t['id'] === $templateId ? ' selected' : '' ?>><?= e($t['name']) ?><?= $t['is_default'] ? ' (default)' : '' ?></option><?php endforeach; ?></optgroup>
              <?php endforeach; ?>
            </select></label>
          <div class="field">
            <label for="c-article">Story <small>(fills the placeholders)</small></label>
            <input type="hidden" name="article_id" id="c-article-id" value="<?= (int) $articleId ?>">
            <input id="c-article" type="search" autocomplete="off" placeholder="Search a published or scheduled story" value="<?= e($article ? (string) $article['title'] : '') ?>" list="c-article-list" aria-describedby="c-article-help">
            <datalist id="c-article-list"></datalist>
            <p class="hint" id="c-article-help"><?= $article ? 'Selected: #' . (int) $article['id'] . ' (' . e((string) $article['status']) . ').' : 'Optional. Without a story, only {site_name} is filled in.' ?></p>
          </div>
        </div>
        <noscript><button class="btn sm ghost" type="submit" name="action" value="apply_template" formnovalidate>Apply template</button></noscript>
      </div>
    </section>

    <section class="panel" aria-labelledby="c-content">
      <div class="panel-head"><h2 class="panel-title" id="c-content">Content</h2></div>
      <div class="panel-body form-stack"><?php push_fields($spec, $errors, true); ?></div>
    </section>

    <section class="panel" aria-labelledby="c-aud">
      <div class="panel-head"><h2 class="panel-title" id="c-aud">Audience</h2><p>Only active subscriptions receive notifications. <span data-aud-count aria-live="polite"></span></p></div>
      <div class="panel-body form-stack">
        <div class="choice-list">
          <label class="choice"><input type="radio" name="audience_mode" value="all"<?= $audAll ? ' checked' : '' ?> data-aud-mode><span><span class="choice-t">All subscribers</span><span class="choice-d"><?= number_format($stats['active']) ?> active</span></span></label>
          <label class="choice"><input type="radio" name="audience_mode" value="filter"<?= $audAll ? '' : ' checked' ?> data-aud-mode><span><span class="choice-t">Selected subscribers</span><span class="choice-d">By device, browser, group, or test devices only</span></span></label>
        </div>
        <div class="push-aud" data-aud-filters<?= $audAll ? ' hidden' : '' ?>>
          <fieldset><legend>Device</legend><?php foreach (Subscribers::DEVICES as $k => $l): ?><label class="check"><input type="checkbox" name="aud[devices][]" value="<?= $k ?>"<?= in_array($k, $aud['devices'], true) ? ' checked' : '' ?>> <?= e($l) ?></label><?php endforeach; ?></fieldset>
          <fieldset><legend>Browser</legend><?php foreach (Subscribers::BROWSERS as $k => $l): ?><label class="check"><input type="checkbox" name="aud[browsers][]" value="<?= $k ?>"<?= in_array($k, $aud['browsers'], true) ? ' checked' : '' ?>> <?= e($l) ?></label><?php endforeach; ?></fieldset>
          <fieldset><legend>Groups</legend>
            <?php if ($groups === []): ?><p class="hint">No groups yet. Create them in <a href="push-subscribers.php#groups">Subscribers</a>.</p><?php endif; ?>
            <?php foreach ($groups as $g): ?><label class="check"><input type="checkbox" name="aud[groups][]" value="<?= $g['id'] ?>"<?= in_array($g['id'], $aud['groups'], true) ? ' checked' : '' ?>> <?= e($g['name']) ?> <span class="hint">(<?= $g['members'] ?>)</span></label><?php endforeach; ?>
          </fieldset>
          <label class="check"><input type="checkbox" name="aud[test]" value="1"<?= !empty($aud['test']) ? ' checked' : '' ?>> Test devices only</label>
          <p class="hint">Filters combine: a device type and a browser and (if chosen) membership in any of the groups.</p>
        </div>
      </div>
    </section>

    <section class="panel" aria-labelledby="c-when">
      <div class="panel-head"><h2 class="panel-title" id="c-when">When</h2></div>
      <div class="panel-body form-stack">
        <div class="choice-list">
          <label class="choice"><input type="radio" name="when" value="now"<?= $when === 'now' ? ' checked' : '' ?> data-when><span><span class="choice-t">Send immediately</span><span class="choice-d">Delivery starts right after you confirm.</span></span></label>
          <label class="choice"><input type="radio" name="when" value="later"<?= $when === 'later' ? ' checked' : '' ?> data-when><span><span class="choice-t">Schedule</span><span class="choice-d">Sent by the server at the chosen time (cron runs every minute).</span></span></label>
        </div>
        <div class="field" data-when-later<?= $when === 'later' ? '' : ' hidden' ?>>
          <label for="c-at">Date and time (<?= e(date_default_timezone_get()) ?>, UTC<?= e(date('P')) ?>)</label>
          <input id="c-at" type="datetime-local" step="60" name="scheduled_at" value="<?= e($at) ?>" min="<?= e(date('Y-m-d\TH:i', time() + 60)) ?>"<?= isset($errors['scheduled_at']) ? ' aria-invalid="true"' : '' ?>>
          <?= push_err($errors, 'scheduled_at') ?>
        </div>
      </div>
    </section>

    <div class="push-actions">
      <button class="btn ghost" type="submit" name="action" value="draft" formnovalidate><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save draft</button>
      <button class="btn ghost" type="submit" name="action" value="test"><i class="fa-solid fa-vial" aria-hidden="true"></i>Send test</button>
      <button class="btn" type="submit" name="action" value="send" data-push-summary data-confirm="Send this notification now to the selected subscribers?"><i class="fa-solid fa-paper-plane" aria-hidden="true"></i><span data-send-label><?= $when === 'later' ? 'Review and schedule' : 'Review and send' ?></span></button>
      <?= push_err($errors, 'test') . push_err($errors, 'send') ?>
    </div>
  </div>

  <aside class="push-side" aria-label="Preview">
    <section class="panel">
      <div class="panel-head"><h2 class="panel-title">Preview</h2><p>Updates as you type. Each browser and system draws notifications its own way; these are close approximations.</p></div>
      <div class="panel-body"><?php push_previews(); ?></div>
    </section>
  </aside>

  <dialog class="dlg push-dialog" id="push-summary" aria-labelledby="push-summary-title" aria-describedby="push-summary-state">
    <div class="dlg-box">
      <h2 class="dlg-h" id="push-summary-title">Check before sending</h2>
      <div class="dlg-body">
        <dl class="push-summary-list" data-summary></dl>
        <p class="dlg-note" id="push-summary-state" data-summary-state role="status"></p>
      </div>
      <div class="dlg-act">
        <button type="button" class="btn ghost" data-summary-cancel>Back to editing</button>
        <button type="button" class="btn" data-summary-ok><i class="fa-solid fa-paper-plane" aria-hidden="true"></i><span>Send now</span></button>
      </div>
    </div>
  </dialog>
</form>
<script src="push.js?v=<?= (int) @filemtime(__DIR__ . '/push.js') ?>" defer></script>
<?php require __DIR__ . '/includes/foot.php';
