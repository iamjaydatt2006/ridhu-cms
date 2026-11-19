<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';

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
    $rows = LiveBlogs::adminList('');
    ?>
<div class="page-head"><div><h1>Live Updates</h1><p>Choose a live blog to write updates for.</p></div>
  <a class="btn" href="article-edit.php?type=live_blog"><i class="fa-solid fa-plus" aria-hidden="true"></i>Create live blog</a></div>
<div class="panel"><div class="panel-body tbl-wrap"><table>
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
$team = array_map('intval', array_filter(explode(',', (string) $meta['team'])));
if (Auth::isContributor() && (int) $blog['author_id'] !== (int) Auth::id() && !in_array((int) Auth::id(), $team, true)) {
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
    if (in_array($op, ['pin', 'unpin', 'delete', 'unpublish', 'publish_one'], true)) {
        $uid = (int) ($_POST['uid'] ?? 0);
        $target = LiveBlogs::findUpdate($uid);
        if ($target === null || (int) $target['article_id'] !== $id) {
            $err = 'That update no longer exists.';
        } elseif ($op === 'delete' && !$canPublish && ((int) $target['author_id'] !== (int) Auth::id() || $target['status'] === 'published')) {
            $err = 'You can only delete your own unpublished updates.';
        } else {
            $err = LiveBlogs::act($uid, $op === 'publish_one' ? 'publish' : $op, (int) Auth::id(), $canPublish);
        }
        $_SESSION[$err === '' ? '_admin_flash' : '_admin_flash_err'] = $err === '' ? ['pin' => 'Update pinned to the top.', 'unpin' => 'Update unpinned.', 'delete' => 'Update deleted.', 'unpublish' => 'Update taken off the live blog (now a draft).', 'publish_one' => 'Update published.'][$op] : $err;
        redirect(base_url('admin/live-updates.php?id=' . $id));
    }
    foreach (array_keys($form) as $k) {
        $form[$k] = is_string($_POST[$k] ?? null) ? (string) $_POST[$k] : ($k === 'is_important' ? (isset($_POST[$k]) ? 1 : 0) : $form[$k]);
    }
    $form['is_important'] = isset($_POST['is_important']) ? 1 : 0;
    if ($op === 'preview') {
        $preview = ['id' => 0, 'author_name' => (string) (Auth::user()['name'] ?? ''), 'published_at' => $edit['published_at'] ?? date('Y-m-d H:i:s'), 'modified_at' => null, 'is_pinned' => $edit['is_pinned'] ?? 0] + $form;
        $preview['body'] = App\Html::forStorage((string) $form['body']);
    } else {
        $res = LiveBlogs::saveUpdate($id, $editId, $form, $op, (int) Auth::id(), $canPublish);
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
$flash = $_SESSION['_admin_flash'] ?? null;
$flashErr = $_SESSION['_admin_flash_err'] ?? null;
unset($_SESSION['_admin_flash'], $_SESSION['_admin_flash_err']);
$pill = static fn (string $s): string => match ($s) {
    'published' => '<span class="pill p-pub">Published</span>', 'scheduled' => '<span class="pill p-pend">Scheduled</span>',
    'pending' => '<span class="pill p-pend">Waiting for approval</span>', default => '<span class="pill p-draft">Draft</span>',
};

$adminTitle = 'Live Updates — ' . (string) $blog['title'];
$adminActive = 'live-updates';
$adminRichText = true;
require __DIR__ . '/includes/head.php';
?>
<div class="page-head">
  <div><h1>Live updates</h1><p><?= e((string) $blog['title']) ?> &middot; <?= e(LiveBlogs::STATES[$meta['state']] ?? '') ?> &middot; blog status: <?= e(App\Workflow::STATUSES[$blog['status']] ?? $blog['status']) ?></p></div>
  <div style="display:flex;gap:8px;flex-wrap:wrap">
    <a class="btn ghost" href="article-edit.php?id=<?= $id ?>"><i class="fa-solid fa-pen-to-square" aria-hidden="true"></i>Edit live blog</a>
    <a class="btn ghost" href="<?= e(article_url((string) $blog['slug']) . ($blog['status'] === 'published' ? '' : '?preview=1')) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-eye" aria-hidden="true"></i>View<span class="sr-only"> (opens in a new tab)</span></a>
  </div>
</div>
<?php if ($flash): ?><div class="alert alert-success" role="status"><?= e((string) $flash) ?></div><?php endif; ?>
<?php if ($flashErr): ?><div class="alert alert-danger" role="alert"><?= e((string) $flashErr) ?></div><?php endif; ?>
<?php if ($errors): ?><div class="alert alert-danger" role="alert"><strong>Please fix:</strong><ul style="margin:8px 0 0 20px"><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div><?php endif; ?>

<div class="lu-grid">
  <section class="panel" aria-labelledby="lu-compose-h">
    <div class="panel-head"><h2 class="panel-title" id="lu-compose-h"><?= $edit ? 'Edit update' : 'New update' ?></h2>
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

  <section class="panel" aria-labelledby="lu-list-h">
    <div class="panel-head"><h2 class="panel-title" id="lu-list-h">Updates (<?= count($updates) ?>)</h2></div>
    <ol class="lu-list">
      <?php if ($updates === []): ?><li class="muted" style="padding:24px">No updates yet. The first one appears at the top of the live blog.</li><?php endif; ?>
      <?php foreach ($updates as $u): $uid = (int) $u['id']; $mine = (int) $u['author_id'] === (int) Auth::id(); ?>
      <li class="lu-item<?= $u['is_pinned'] ? ' is-pinned' : '' ?>">
        <div class="lu-meta"><?= $pill((string) $u['status']) ?>
          <?php if ($u['is_pinned']): ?><span class="pill"><i class="fa-solid fa-thumbtack" aria-hidden="true"></i>Pinned</span><?php endif; ?>
          <span class="pill"><?= e(LiveBlogs::TYPES[$u['type']] ?? $u['type']) ?></span>
          <span class="muted"><?php if ($u['status'] === 'published'): ?><?= e(date('j M, g:i A', (int) strtotime((string) $u['published_at']))) ?><?= $u['modified_at'] ? ' · edited ' . e(date('g:i A', (int) strtotime((string) $u['modified_at']))) : '' ?><?php elseif ($u['status'] === 'scheduled'): ?>for <?= e(date('j M, g:i A', (int) strtotime((string) $u['scheduled_for']))) ?><?php else: ?>created <?= e(date('j M, g:i A', (int) strtotime((string) $u['created_at']))) ?><?php endif; ?> · <?= e((string) ($u['author_name'] ?? '')) ?></span></div>
        <p class="lu-title"><?= e((string) ($u['heading'] ?: mb_strimwidth(trim(strip_tags((string) $u['body'])), 0, 120, '…') ?: '(photo or video)')) ?></p>
        <div class="lu-acts">
          <?php if ($canPublish || ($mine && $u['status'] !== 'published')): ?><a class="btn sm ghost" href="live-updates.php?id=<?= $id ?>&amp;edit=<?= $uid ?>#lu-compose-h"><i class="fa-solid fa-pen" aria-hidden="true"></i>Edit<span class="sr-only"> update <?= $uid ?></span></a><?php endif; ?>
          <?php if ($canPublish): ?>
          <form method="post"><?= csrf_field() ?><input type="hidden" name="article_id" value="<?= $id ?>"><input type="hidden" name="uid" value="<?= $uid ?>">
            <?php if ($u['status'] === 'published'): ?>
            <button class="btn sm ghost" name="op" value="<?= $u['is_pinned'] ? 'unpin' : 'pin' ?>"><i class="fa-solid fa-thumbtack" aria-hidden="true"></i><?= $u['is_pinned'] ? 'Unpin' : 'Pin' ?><span class="sr-only"> update <?= $uid ?></span></button>
            <button class="btn sm ghost" name="op" value="unpublish" data-confirm="Take this update off the live blog? It becomes a draft."><i class="fa-solid fa-eye-slash" aria-hidden="true"></i>Unpublish<span class="sr-only"> update <?= $uid ?></span></button>
            <?php else: ?>
            <button class="btn sm" name="op" value="publish_one"><i class="fa-solid fa-paper-plane" aria-hidden="true"></i>Publish<span class="sr-only"> update <?= $uid ?></span></button>
            <?php endif; ?>
            <button class="btn sm danger" name="op" value="delete" data-confirm="Delete this update? It disappears from the live blog."><i class="fa-solid fa-trash" aria-hidden="true"></i>Delete<span class="sr-only"> update <?= $uid ?></span></button>
          </form>
          <?php elseif ($mine && $u['status'] !== 'published'): ?>
          <form method="post"><?= csrf_field() ?><input type="hidden" name="article_id" value="<?= $id ?>"><input type="hidden" name="uid" value="<?= $uid ?>">
            <button class="btn sm danger" name="op" value="delete" data-confirm="Delete this draft?"><i class="fa-solid fa-trash" aria-hidden="true"></i>Delete<span class="sr-only"> update <?= $uid ?></span></button></form>
          <?php endif; ?>
        </div>
      </li>
      <?php endforeach; ?>
    </ol>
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
<?php require __DIR__ . '/includes/foot.php';
