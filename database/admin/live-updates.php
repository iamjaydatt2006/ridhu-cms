<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';
require __DIR__ . '/includes/live-ui.php';

use App\Articles;
use App\Auth;
use App\LiveBlogs;
use App\LiveView;

Auth::requirePermission('live');
$canPublish = Auth::can('live_publish');

$id   = (int) ($_GET['id'] ?? $_POST['article_id'] ?? 0);
$blog = $id > 0 ? Articles::adminFind($id) : null;

// No blog chosen: pick one.
if ($blog === null || ($blog['type'] ?? '') !== 'live_blog') {
    $adminTitle = 'Live Updates';
    $adminActive = 'live-updates';
    require __DIR__ . '/includes/head.php';
    $rows = array_values(array_filter(LiveBlogs::adminList(''), static fn (array $r): bool => lu_can_write($r, [])));   // reporters: their own and their teams' only
    ?>
<div class="page-head"><div><h1>Live Updates</h1><p>Choose a live blog to write updates for.</p></div>
  <a class="btn" href="article-edit.php?type=live_blog"><i class="fa-solid fa-plus" aria-hidden="true"></i>Create live blog</a></div>
<div class="panel"><div class="panel-body tbl-wrap"><table class="tbl-cards">
  <caption class="sr-only">Live blogs</caption>
  <thead><tr><th scope="col">Live blog</th><th scope="col">Coverage</th><th scope="col">Updates</th><th scope="col"><span class="sr-only">Open</span></th></tr></thead>
  <tbody><?php if ($rows === []): ?><tr><td colspan="4" class="muted" style="text-align:center;padding:32px">No live blogs yet.</td></tr><?php endif; foreach ($rows as $r): ?>
    <tr><td><strong><?= e((string) $r['title']) ?></strong></td><td><?= e(LiveBlogs::STATES[$r['state']] ?? $r['state']) ?></td><td><?= (int) $r['published_n'] ?> published<?= (int) $r['waiting_n'] ? ', ' . (int) $r['waiting_n'] . ' waiting' : '' ?></td>
      <td><a class="btn sm" href="live-updates.php?id=<?= (int) $r['id'] ?>"><i class="fa-solid fa-pen" aria-hidden="true"></i>Write updates</a></td></tr>
  <?php endforeach; ?></tbody></table></div></div>
<?php
    require __DIR__ . '/includes/foot.php';
    exit;
}

// Reporters may write on any live blog they are on the team of, or their own.
$meta = LiveBlogs::meta($id);
if (!lu_can_write($blog, $meta)) {
    App\ErrorPages::send(403, ['admin' => true]);
}

$editId = (int) ($_GET['edit'] ?? $_POST['update_id'] ?? 0);
$edit   = $editId > 0 ? LiveBlogs::findUpdate($editId) : null;
if ($edit !== null && ((int) $edit['article_id'] !== $id || $edit['status'] === 'deleted')) {
    $edit = null;
    $editId = 0;
}
// Writers without the publish right may only edit their own unpublished updates.
if ($edit !== null && !$canPublish && ((int) $edit['author_id'] !== (int) Auth::id() || $edit['status'] === 'published')) {
    $_SESSION['_admin_flash_err'] = 'Only editors who can publish live updates may change this update.';
    redirect(base_url('admin/live-updates.php?id=' . $id));
}

$form = [
    'type' => $edit['type'] ?? 'latest', 'heading' => $edit['heading'] ?? '', 'body' => $edit['body'] ?? '',
    'image' => $edit['image'] ?? '', 'image_alt' => $edit['image_alt'] ?? '', 'image_caption' => $edit['image_caption'] ?? '', 'image_credit' => $edit['image_credit'] ?? '',
    'video_url' => $edit['video_url'] ?? '', 'source_url' => $edit['source_url'] ?? '', 'source_label' => $edit['source_label'] ?? '',
    'is_important' => (int) ($edit['is_important'] ?? 0),
    'scheduled_for' => !empty($edit['scheduled_for']) ? date('Y-m-d\TH:i', (int) strtotime((string) $edit['scheduled_for'])) : '',
];
$errors = [];
$preview = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $op = (string) ($_POST['op'] ?? '');
    // Without JavaScript the list actions, the coverage buttons and the Quick update box post here (live-admin.js uses live-api.php).
    if ($op === 'state') {
        $err = $canPublish ? LiveBlogs::setState($id, (string) ($_POST['state'] ?? ''), (int) Auth::id()) : 'Changing the coverage state needs the "Publish live updates" permission.';
        $_SESSION[$err === '' ? '_admin_flash' : '_admin_flash_err'] = $err === '' ? 'Coverage is now: ' . (LiveBlogs::STATES[(string) $_POST['state']] ?? '') . '.' : $err;
        redirect(base_url('admin/live-updates.php?id=' . $id));
    }
    if (in_array($op, ['pin', 'unpin', 'delete', 'unpublish', 'publish_one', 'up', 'down', 'push'], true)) {
        $uid = (int) ($_POST['uid'] ?? 0);
        $target = LiveBlogs::findUpdate($uid);
        $msg = '';
        if ($target === null || (int) $target['article_id'] !== $id) {
            $err = 'That update no longer exists.';
        } elseif ($op === 'delete' && !$canPublish && ((int) $target['author_id'] !== (int) Auth::id() || $target['status'] === 'published')) {
            $err = 'You can only delete your own unpublished updates.';
        } elseif ($op === 'push') {
            $r = $canPublish && Auth::can('push') ? LiveBlogs::pushUpdate($uid) : ['ok' => false, 'message' => 'Sending push notifications needs the Push permission.'];
            $err = $r['ok'] ? '' : $r['message'];
            $msg = $r['message'];
        } elseif ($op === 'up' || $op === 'down') {
            $err = $canPublish ? LiveBlogs::move($uid, $op, (int) Auth::id()) : 'This needs the "Publish live updates" permission.';
        } else {
            $err = LiveBlogs::act($uid, $op === 'publish_one' ? 'publish' : $op, (int) Auth::id(), $canPublish);
        }
        $_SESSION[$err === '' ? '_admin_flash' : '_admin_flash_err'] = $err === '' ? ($msg ?: ['pin' => 'Update pinned to the top.', 'unpin' => 'Update unpinned.', 'delete' => 'Update deleted.', 'unpublish' => 'Update taken off the live blog (now a draft).', 'publish_one' => 'Update published.', 'up' => 'Update moved up.', 'down' => 'Update moved down.'][$op]) : $err;
        redirect(base_url('admin/live-updates.php?id=' . $id));
    }
    if (!empty($_POST['quick'])) {
        $_POST['body'] = LiveBlogs::textToHtml((string) ($_POST['body'] ?? ''));   // the Quick update box sends plain text
        $form['client_token'] = (string) ($_POST['client_token'] ?? '');
        $editId = 0;
        $edit = null;
    }
    foreach (array_keys($form) as $k) {
        $form[$k] = is_string($_POST[$k] ?? null) ? (string) $_POST[$k] : ($k === 'is_important' ? (isset($_POST[$k]) ? 1 : 0) : $form[$k]);
    }
    $form['is_important'] = isset($_POST['is_important']) ? 1 : 0;
    if ($op === 'preview') {
        $preview = ['id' => 0, 'author_name' => (string) (Auth::user()['name'] ?? ''), 'published_at' => $edit['published_at'] ?? date('Y-m-d H:i:s'), 'modified_at' => null, 'is_pinned' => $edit['is_pinned'] ?? 0] + $form;
        $preview['body'] = App\Html::forStorage((string) $form['body']);
    } else {
        $res = LiveBlogs::saveUpdate($id, $editId, $form + ['client_token' => (string) ($_POST['client_token'] ?? '')], $op, (int) Auth::id(), $canPublish);
        if ($res['ok']) {
            $_SESSION['_admin_flash'] = match ($res['status']) {
                'published' => $editId > 0 && ($edit['status'] ?? '') === 'published' ? 'Update corrected. Its original time is kept; readers see "Updated".' : 'Update published. Readers see it within ' . (int) ($meta['refresh_seconds'] ?: LiveBlogs::settings()['refresh']) . ' seconds.',
                'scheduled' => 'Update scheduled.',
                'pending'   => 'Update sent to an editor for approval.',
                default     => 'Draft saved.',
            };
            if ($blog['status'] !== 'published' && $res['status'] === 'published') {
                $_SESSION['_admin_flash'] .= ' The live blog itself is not published yet, so readers cannot see it.';
            }
            redirect(base_url('admin/live-updates.php?id=' . $id));
        }
        $errors = $res['errors'];
    }
}

$updates = LiveBlogs::adminUpdates($id);
$state = (string) $meta['state'];
$flash = $_SESSION['_admin_flash'] ?? null;
$flashErr = $_SESSION['_admin_flash_err'] ?? null;
unset($_SESSION['_admin_flash'], $_SESSION['_admin_flash_err']);

$adminTitle = 'Live Updates — ' . (string) $blog['title'];
$adminActive = 'live-updates';
$adminRichText = true;
require __DIR__ . '/includes/head.php';
?>
<div class="page-head">
  <div><h1>Live updates</h1><p><?= e((string) $blog['title']) ?> &middot; coverage: <strong><?= e(LiveBlogs::STATES[$state] ?? '') ?></strong> &middot; blog status: <?= e(App\Workflow::STATUSES[$blog['status']] ?? $blog['status']) ?></p></div>
  <div style="display:flex;gap:8px;flex-wrap:wrap">
    <?php if ($canPublish): ?>
    <form method="post" class="lu-state" aria-label="Coverage state"><?= csrf_field() ?><input type="hidden" name="article_id" value="<?= $id ?>"><input type="hidden" name="op" value="state">
      <?php if ($state !== 'live'): ?><button class="btn" name="state" value="live"><i class="fa-solid fa-tower-broadcast" aria-hidden="true"></i><?= $state === 'ended' ? 'Reopen coverage' : ($state === 'paused' ? 'Resume coverage' : 'Go live') ?></button><?php endif; ?>
      <?php if ($state === 'live'): ?><button class="btn ghost" name="state" value="paused"><i class="fa-solid fa-pause" aria-hidden="true"></i>Pause</button><?php endif; ?>
      <?php if ($state !== 'ended'): ?><button class="btn ghost danger" name="state" value="ended" data-confirm="End coverage now? Readers see “Coverage ended” and the end time is recorded. You can reopen it later."><i class="fa-solid fa-flag-checkered" aria-hidden="true"></i>End coverage</button><?php endif; ?>
    </form>
    <?php endif; ?>
    <a class="btn ghost" href="article-edit.php?id=<?= $id ?>"><i class="fa-solid fa-pen-to-square" aria-hidden="true"></i>Edit live blog</a>
    <a class="btn ghost" href="<?= e(article_url((string) $blog['slug']) . ($blog['status'] === 'published' ? '' : '?preview=1')) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-eye" aria-hidden="true"></i>View<span class="sr-only"> (opens in a new tab)</span></a>
  </div>
</div>
<?php if ($flash): ?><div class="alert alert-success" role="status"><?= e((string) $flash) ?></div><?php endif; ?>
<?php if ($flashErr): ?><div class="alert alert-danger" role="alert"><?= e((string) $flashErr) ?></div><?php endif; ?>
<?php if ($errors): ?><div class="alert alert-danger" role="alert"><strong>Please fix:</strong><ul style="margin:8px 0 0 20px"><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div><?php endif; ?>

<div class="lu-grid">
  <div class="lu-col">
  <?php if (!$edit): ?>
  <section class="panel" aria-labelledby="lq-h">
    <div class="panel-head"><h2 class="panel-title" id="lq-h"><i class="fa-solid fa-bolt" aria-hidden="true"></i>Quick update</h2></div>
    <div class="panel-body"><?= lu_quick_form($id, $meta, $canPublish) ?></div>
  </section>
  <?php endif; ?>
  <section class="panel" aria-labelledby="lu-compose-h">
    <div class="panel-head"><h2 class="panel-title" id="lu-compose-h"><?= $edit ? 'Edit update' : 'New update (full editor)' ?></h2>
      <?php if ($edit): ?><a class="btn sm ghost" style="margin-left:auto" href="live-updates.php?id=<?= $id ?>">Cancel editing</a><?php endif; ?></div>
    <div class="panel-body">
      <?php if ($preview !== null): ?>
      <div class="lu-preview" aria-labelledby="lu-prev-h"><h3 id="lu-prev-h" class="lu-sub">Preview (not saved)</h3><?= LiveView::update($preview, true) ?></div>
      <?php endif; ?>
      <?php if ($edit && ($edit['status'] ?? '') === 'published'): ?>
      <p class="hint"><i class="fa-solid fa-clock" aria-hidden="true"></i> Published <?= e(date('j M Y, g:i A T', (int) strtotime((string) $edit['published_at']))) ?>. Saving a correction keeps this time and adds an "Updated" time.</p>
      <?php endif; ?>
      <form method="post" class="form-stack" id="lu-form" novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="article_id" value="<?= $id ?>"><input type="hidden" name="update_id" value="<?= $editId ?>">
        <div class="set-grid">
          <label class="f-label">Type<select name="type"><?php foreach (LiveBlogs::TYPES as $k => $l): ?><option value="<?= $k ?>"<?= $form['type'] === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
          <label class="ep-check" style="align-self:end"><input type="checkbox" name="is_important" value="1"<?= $form['is_important'] ? ' checked' : '' ?>> Highlight as important</label>
        </div>
        <label class="f-label">Heading (optional)<input name="heading" maxlength="200" value="<?= e((string) $form['heading']) ?>" placeholder="e.g. Counting begins in 543 seats"></label>
        <div><label class="f-label-above" for="lu-body">Update text</label>
          <textarea id="lu-body" name="body" data-richtext style="min-height:180px"><?= e((string) $form['body']) ?></textarea></div>
        <fieldset class="lu-fs"><legend>Photo</legend>
          <div style="display:flex;gap:8px"><label class="sr-only" for="lu-img">Image address</label><input id="lu-img" name="image" maxlength="255" value="<?= e((string) $form['image']) ?>" placeholder="Pick or upload" style="flex:1;min-width:0">
            <button type="button" class="btn media-pick-btn" data-target="#lu-img"><i class="fa-solid fa-images" aria-hidden="true"></i>Media</button>
            <button type="button" class="btn ghost media-upload-btn" data-target="#lu-img"><i class="fa-solid fa-upload" aria-hidden="true"></i>Upload</button></div>
          <label class="f-label">Alternative text (required with a photo)<input name="image_alt" maxlength="255" value="<?= e((string) $form['image_alt']) ?>"></label>
          <div class="set-grid"><label class="f-label">Caption<input name="image_caption" maxlength="255" value="<?= e((string) $form['image_caption']) ?>"></label>
            <label class="f-label">Credit<input name="image_credit" maxlength="160" value="<?= e((string) $form['image_credit']) ?>" placeholder="e.g. PTI"></label></div>
        </fieldset>
        <label class="f-label">Video (YouTube link or https:// .mp4)<input name="video_url" maxlength="255" value="<?= e((string) $form['video_url']) ?>"></label>
        <div class="set-grid"><label class="f-label">Source link<input name="source_url" maxlength="255" value="<?= e((string) $form['source_url']) ?>" placeholder="https://…"></label>
          <label class="f-label">Source name<input name="source_label" maxlength="120" value="<?= e((string) $form['source_label']) ?>" placeholder="e.g. Election Commission"></label></div>
        <?php if ($canPublish): ?><label class="f-label" style="max-width:280px">Schedule for (optional)<input type="datetime-local" name="scheduled_for" value="<?= e((string) $form['scheduled_for']) ?>"></label><?php endif; ?>
        <div class="lu-actions">
          <?php if ($canPublish): ?>
          <button class="btn" type="submit" name="op" value="publish"><i class="fa-solid fa-paper-plane" aria-hidden="true"></i><?= $edit && $edit['status'] === 'published' ? 'Save correction' : 'Publish now' ?></button>
          <?php if (!$edit || $edit['status'] !== 'published'): ?><button class="btn ghost" type="submit" name="op" value="schedule"><i class="fa-solid fa-clock" aria-hidden="true"></i>Schedule</button><?php endif; ?>
          <?php else: ?>
          <button class="btn" type="submit" name="op" value="submit"><i class="fa-solid fa-paper-plane" aria-hidden="true"></i>Send for approval</button>
          <?php endif; ?>
          <?php if (!$edit || $edit['status'] !== 'published'): ?><button class="btn ghost" type="submit" name="op" value="draft"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save draft</button><?php endif; ?>
          <button class="btn ghost" type="submit" name="op" value="preview"><i class="fa-solid fa-eye" aria-hidden="true"></i>Preview</button>
        </div>
      </form>
    </div>
  </section>

  </div>
  <section class="panel" aria-labelledby="lu-list-h">
    <div class="panel-head"><h2 class="panel-title" id="lu-list-h">Updates (<span data-lu-count><?= count($updates) ?></span>)</h2>
      <p class="hint lu-list-hint">Work in progress first, then pinned, then the published updates in the order readers see them (newest first). Arrows move an update one place.</p></div>
    <div data-lu-wrap><?= lu_list_html($id, $canPublish) ?></div>
    <p class="sr-only" role="status" aria-live="polite" data-lu-status></p>
  </section>
</div>
<?php $sp = LiveBlogs::schemaPreview($blog); ?>
<section class="panel" style="margin-top:16px" aria-labelledby="lu-sd-h">
  <div class="panel-head"><h2 class="panel-title" id="lu-sd-h">Structured data preview</h2></div>
  <div class="panel-body">
    <p class="hint">The LiveBlogPosting markup the public page prints, built from the published updates only. It is checked against the schema.org vocabulary with <code>node tools/a11y/schema-check.mjs URL</code>. Google may or may not show a rich result; valid markup does not guarantee one.</p>
    <?php if ($sp['issues'] === []): ?><p><span class="pill p-pub">No problems found</span> in the fields this page can check.</p><?php endif; ?>
    <ul class="lu-issues"><?php foreach ($sp['issues'] as $is): ?><li><span class="pill <?= $is['level'] === 'error' ? 'p-rej' : 'p-pend' ?>"><?= $is['level'] === 'error' ? 'Error' : 'Warning' ?></span> <?= e($is['text']) ?></li><?php endforeach; ?></ul>
    <details><summary>Show JSON-LD</summary><pre class="lu-json" tabindex="0"><?= e((string) json_encode($sp['node'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) ?></pre></details>
  </div>
</section>
<?php if ($blog['status'] === 'published'): ?>
<section class="panel" style="margin-top:16px" aria-labelledby="lu-sn-h">
  <div class="panel-head"><h2 class="panel-title" id="lu-sn-h">Standalone HTML snippet</h2></div>
  <div class="panel-body form-stack">
    <p class="hint">A self-contained copy of the published updates (timeline, anchors and LiveBlogPosting JSON-LD) for pasting into another page or a newsletter. It is a snapshot: it does not refresh on its own, so generate it again after new updates.</p>
    <details><summary>Show snippet</summary>
      <label class="sr-only" for="lu-snippet">HTML snippet</label>
      <textarea id="lu-snippet" class="lu-snippet" rows="14" readonly spellcheck="false"><?= e(App\LiveView::snippet($id)) ?></textarea>
      <p style="margin-top:8px"><button type="button" class="btn sm ghost" data-copy="#lu-snippet"><i class="fa-solid fa-copy" aria-hidden="true"></i>Copy snippet</button></p>
    </details>
  </div>
</section>
<?php endif; ?>
<script src="live-admin.js?v=<?= (int) @filemtime(__DIR__ . '/live-admin.js') ?>" defer></script>
<?php require __DIR__ . '/includes/foot.php';
