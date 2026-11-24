<?php

declare(strict_types=1);

/**
 * Admin → Pages: the list (search, status filters, pagination, publish / unpublish, duplicate, delete) and the editor
 * (title, address, text in the visual editor or HTML source, excerpt, featured image, SEO and social fields, author,
 * status and publication time, preview, autosave). The model is App\Pages; the public page is page.php.
 *
 * Every change is a POST with the session's CSRF token, needs the "pages" permission, and is validated on the server.
 * Saving checks the version the editor started from, so two people never overwrite each other silently; autosave
 * (pages.js) only writes the editor's private working copy.
 */
require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Pages;

Auth::requirePermission('pages');
$me = (int) Auth::id();
$json = static function (array $d, int $code = 200): never {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($d, JSON_UNESCAPED_UNICODE);
    exit;
};

// ---------------------------------------------------------------- autosave (pages.js, JSON)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_GET['action'] ?? '') === 'autosave') {
    $in = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($in) || !csrf_verify((string) ($_SERVER['HTTP_X_CSRF'] ?? ''))) {
        $json(['ok' => false, 'status' => 'session', 'error' => 'Security check failed: reload the page (your changes are kept on this device).'], 419);
    }
    $fields = is_array($in['fields'] ?? null) ? $in['fields'] : [];
    $fields = array_map(static fn ($v) => is_scalar($v) ? (string) $v : '', array_intersect_key($fields, array_flip(
        ['title', 'slug', 'body', 'body_mode', 'excerpt', 'meta_desc', 'seo_title', 'canonical_url', 'robots', 'og_title', 'og_desc', 'og_image', 'featured_image', 'image_alt', 'author_id', 'status', 'published_at'])));
    $r = Pages::autosave($me, (int) ($in['page_id'] ?? 0), (string) ($in['key'] ?? ''), (int) ($in['base_version'] ?? 0), $fields, (int) ($in['seq'] ?? 0));
    $json(['ok' => $r['status'] === 'saved' || $r['status'] === 'stale'] + $r, ['saved' => 200, 'stale' => 200, 'gone' => 410, 'too_large' => 413][$r['status']] ?? 400);
}

// ---------------------------------------------------------------- actions
$errors = [];
$form = null;          // what the editor shows after a failed save (the submitted values)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $op = (string) ($_POST['op'] ?? '');
    $id = (int) ($_POST['id'] ?? 0);
    $back = static function (): string {
        $b = (string) ($_POST['back'] ?? '');
        return preg_match('#^pages\.php(\?[A-Za-z0-9_=&%.+-]*)?$#', $b) ? $b : 'pages.php';
    };
    if ($op === 'delete') {
        $why = Pages::delete($id);
        $_SESSION[$why === '' ? '_admin_flash' : '_admin_flash_err'] = $why === '' ? 'Page deleted.' : $why;
        redirect(base_url('admin/' . $back()));
    }
    if ($op === 'duplicate') {
        $new = Pages::duplicate($id, $me);
        $_SESSION[$new > 0 ? '_admin_flash' : '_admin_flash_err'] = $new > 0 ? 'Copy created as a draft. Change its title and address, then publish it.' : 'This page no longer exists.';
        redirect(base_url('admin/pages.php' . ($new > 0 ? '?edit=' . $new : '')));
    }
    if ($op === 'publish_now' || $op === 'unpublish') {
        $why = Pages::setStatus($id, $op === 'publish_now' ? 'published' : 'draft', $me);
        $_SESSION[$why === '' ? '_admin_flash' : '_admin_flash_err'] = $why === '' ? ($op === 'publish_now' ? 'Page published.' : 'Page moved to drafts: readers no longer see it.') : $why;
        redirect(base_url('admin/' . $back()));
    }
    if ($op === 'discard_autosave') {
        Pages::clearAutosave($me, $id, (string) ($_POST['key'] ?? ''));
        $_SESSION['_admin_flash'] = 'The unsaved working copy was discarded.';
        redirect(base_url('admin/pages.php' . ($id > 0 ? '?edit=' . $id : '?new=1')));
    }
    if (in_array($op, ['save', 'draft', 'publish', 'preview'], true)) {
        $in = $_POST;
        if ($op === 'draft') { $in['status'] = 'draft'; }
        if ($op === 'publish') { $in['status'] = 'published'; }
        $cur = $id > 0 ? Pages::find($id) : null;
        if ($op === 'preview') {
            // the unsaved version, shown by page.php to this editor only (not stored in the page)
            [$row, $verr] = Pages::validate($in, $cur);
            if (isset($verr['title'])) {
                $_SESSION['_admin_flash_err'] = 'Enter a title to preview the page.';
                redirect(base_url('admin/pages.php' . ($id > 0 ? '?edit=' . $id : '?new=1')));
            }
            $tok = bin2hex(random_bytes(12));
            $_SESSION['_page_preview'] = array_slice(($_SESSION['_page_preview'] ?? []), -9, null, true);
            $_SESSION['_page_preview'][$tok] = $row + ['id' => $id, 'is_system' => (int) ($cur['is_system'] ?? 0), 'updated_at' => date('Y-m-d H:i:s')];
            redirect(base_url('page/' . rawurlencode($row['slug'] !== '' ? $row['slug'] : 'preview') . '?preview=' . $tok));
        }
        $r = Pages::store($in, $id, $me, (int) ($_POST['base_version'] ?? 0));
        if ($r['errors'] === []) {
            Pages::clearAutosave($me, $r['id'], (string) ($_POST['draft_key'] ?? ''));
            if ($id === 0) { Pages::clearAutosave($me, 0, (string) ($_POST['draft_key'] ?? '')); }
            $saved = Pages::find($r['id']);
            $st = $saved ? Pages::state($saved) : 'draft';
            $_SESSION['_admin_flash'] = ($id === 0 ? 'Page created' : 'Page saved') . ($st === 'published' ? ' and published.' : ($st === 'scheduled' ? ': it is published on ' . fmt_date((string) $saved['published_at'], 'j M Y, g:i A') . '.' : ' as a draft (readers do not see it).'));
            $_SESSION['_page_saved'] = $r['id'];                       // pages.js clears this device's copy
            redirect(base_url('admin/pages.php?edit=' . $r['id']));
        }
        $errors = $r['errors'];
        $form = array_merge($cur ?? [], $r['row'], [
            'id' => $id, 'body' => (string) ($_POST['body'] ?? ''),     // the text as written (not yet sanitised): nothing is lost
            'slug' => (string) ($_POST['slug'] ?? ($r['row']['slug'] ?? '')), 'version' => (int) ($_POST['base_version'] ?? 0),
            'published_at' => (string) ($_POST['published_at'] ?? ''), 'author_id' => (int) ($_POST['author_id'] ?? 0),
        ]);
    }
}

$flash = $_SESSION['_admin_flash'] ?? null;
$flashErr = $_SESSION['_admin_flash_err'] ?? null;
$justSaved = (int) ($_SESSION['_page_saved'] ?? 0);
unset($_SESSION['_admin_flash'], $_SESSION['_admin_flash_err'], $_SESSION['_page_saved']);

// ---------------------------------------------------------------- which view
$editing = null;
$isNew = false;
if ($form !== null) {
    $editing = $form;
    $isNew = (int) $form['id'] === 0;
} elseif (isset($_GET['edit'])) {
    $e = (string) $_GET['edit'];
    $editing = ctype_digit($e) ? Pages::find((int) $e) : Pages::bySlug($e);
    if ($editing !== null && !ctype_digit($e)) {
        redirect(base_url('admin/pages.php?edit=' . (int) $editing['id']));   // old links by slug
    }
    if ($editing === null) {
        $flashErr = 'That page does not exist (it may have been deleted).';
    }
} elseif (isset($_GET['new'])) {
    $isNew = true;
    $editing = ['id' => 0, 'title' => '', 'slug' => '', 'body' => '', 'excerpt' => '', 'meta_desc' => '', 'seo_title' => '', 'canonical_url' => '', 'robots' => '',
        'og_title' => '', 'og_desc' => '', 'og_image' => '', 'featured_image' => '', 'image_alt' => '', 'author_id' => $me, 'status' => 'draft', 'published_at' => '',
        'version' => 0, 'editor_mode' => 'visual', 'is_system' => 0, 'updated_at' => null, 'created_at' => null];
}

$adminTitle  = $editing !== null ? ($isNew ? 'New page' : 'Edit page') : 'Pages';
$adminActive = 'pages';
$adminRichText = $editing !== null;
require __DIR__ . '/includes/head.php';

if ($editing === null):
    // ------------------------------------------------------------ the list
    $q = trim(mb_substr((string) ($_GET['q'] ?? ''), 0, 100));
    $state = isset(Pages::STATES[$_GET['status'] ?? '']) ? (string) $_GET['status'] : '';
    $counts = Pages::counts();
    $total = Pages::count($q, $state);
    $pg = paginate($total, 20, [20, 50, 100]);
    $rows = Pages::list($q, $state, $pg['per_page'], $pg['offset']);
    $here = query_url('pages.php');
    ?>
<div class="page-head">
  <div><h1><i class="fa-solid fa-file-lines" aria-hidden="true"></i>Pages</h1><p><?= number_format($counts['all']) ?> page<?= $counts['all'] === 1 ? '' : 's' ?> · About, Contact and the policies are built in; any other page lives at <code>/page/<i>address</i></code></p></div>
  <div class="page-actions"><a class="btn" href="pages.php?new=1"><i class="fa-solid fa-plus" aria-hidden="true"></i>New page</a></div>
</div>
<?php if ($flash): ?><div class="alert alert-success" role="status"><?= e((string) $flash) ?></div><?php endif; ?>
<?php if ($flashErr): ?><div class="alert alert-danger" role="alert"><?= e((string) $flashErr) ?></div><?php endif; ?>
<?php $unsaved = Pages::unsavedNew($me); if ($unsaved !== []): ?>
<div class="alert alert-warning" role="status"><strong>Unsaved new page<?= count($unsaved) === 1 ? '' : 's' ?>:</strong>
  <?php foreach ($unsaved as $u): $uf = json_decode((string) $u['fields'], true) ?: []; ?>
  <a href="pages.php?new=1&amp;draft=<?= e((string) $u['draft_key']) ?>"><?= e(trim((string) ($uf['title'] ?? '')) !== '' ? (string) $uf['title'] : 'Untitled') ?></a> <small>(autosaved <?= e(fmt_date((string) $u['updated_at'], 'j M, g:i A')) ?>)</small>
  <?php endforeach; ?></div>
<?php endif; ?>
<section class="panel" aria-labelledby="pgListH">
  <h2 class="sr-only" id="pgListH">All pages</h2>
  <div class="panel-head pg-tools">
    <nav class="tabs" aria-label="Filter by status">
      <?php foreach (['' => 'All'] + Pages::STATES as $k => $l): $n = $k === '' ? $counts['all'] : $counts[$k]; ?>
      <a href="<?= e(query_url('pages.php', ['status' => $k, 'page' => null])) ?>"<?= $state === $k ? ' aria-current="page"' : '' ?>><?= e($l) ?> <span class="count"><?= number_format($n) ?></span></a>
      <?php endforeach; ?>
    </nav>
    <form method="get" action="pages.php" role="search" class="pg-search">
      <?php if ($state !== ''): ?><input type="hidden" name="status" value="<?= e($state) ?>"><?php endif; ?>
      <label class="search-field"><span class="sr-only">Search pages</span><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
        <input type="search" name="q" value="<?= e($q) ?>" placeholder="Search title, address, text…" maxlength="100" autocomplete="off"></label>
      <button class="btn ghost sm" type="submit">Search</button>
    </form>
  </div>
  <?php if ($q !== ''): ?><p class="pg-note"><?= number_format($total) ?> result<?= $total === 1 ? '' : 's' ?> for “<?= e($q) ?>” · <a href="<?= e(query_url('pages.php', ['q' => null, 'page' => null])) ?>">Clear search</a></p><?php endif; ?>
  <div class="panel-body tbl-wrap">
    <table class="tbl-cards" data-nosort>
      <caption class="sr-only">Pages<?= $state !== '' ? ' (' . e(Pages::STATES[$state]) . ')' : '' ?></caption>
      <thead><tr><th scope="col">Page</th><th scope="col">Status</th><th scope="col">Author</th><th scope="col">Updated</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
      <tbody>
      <?php if ($rows === []): ?>
        <tr><td colspan="5" class="empty-cell"><?= $q !== '' ? 'No page matches “' . e($q) . '”.' : ($state !== '' ? 'No ' . e(strtolower(Pages::STATES[$state])) . ' pages.' : 'No pages yet.') ?> <a href="pages.php?new=1">Create a page</a></td></tr>
      <?php endif; foreach ($rows as $p): $stt = Pages::state($p); $sys = (int) $p['is_system'] === 1; $pid = (int) $p['id']; ?>
        <tr>
          <td><div class="t-title"><a href="pages.php?edit=<?= $pid ?>"><?= e((string) $p['title']) ?></a></div>
            <div class="t-sub"><?= e(Pages::path($p)) ?><?= $sys ? ' · built-in' : '' ?><?= $p['editor_mode'] === 'html' ? ' · HTML source' : '' ?></div></td>
          <td><span class="pill <?= ['published' => 'p-pub', 'scheduled' => 'p-sched', 'draft' => 'p-draft'][$stt] ?>"><?= e(Pages::STATES[$stt]) ?></span>
            <?php if ($stt === 'scheduled'): ?><div class="t-sub"><?= e(fmt_date((string) $p['published_at'], 'j M Y, g:i A')) ?></div><?php endif; ?></td>
          <td><?= e((string) ($p['author_name'] ?? '—')) ?></td>
          <td><time datetime="<?= e(date('c', (int) strtotime((string) $p['updated_at']))) ?>"><?= e(fmt_date((string) $p['updated_at'], 'j M Y, g:i A')) ?></time></td>
          <td><div class="pg-acts">
            <a class="btn sm" href="pages.php?edit=<?= $pid ?>"><i class="fa-solid fa-pen" aria-hidden="true"></i>Edit<span class="sr-only"> <?= e((string) $p['title']) ?></span></a>
            <a class="btn ghost sm" href="<?= e(Pages::url($p) . ($stt === 'published' ? '' : '?preview=1')) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-eye" aria-hidden="true"></i><?= $stt === 'published' ? 'View' : 'Preview' ?><span class="sr-only"> <?= e((string) $p['title']) ?> (opens in a new tab)</span></a>
            <form method="post" class="pg-inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $pid ?>"><input type="hidden" name="back" value="<?= e($here) ?>">
              <button class="btn ghost sm" type="submit" name="op" value="duplicate"><i class="fa-solid fa-copy" aria-hidden="true"></i>Duplicate<span class="sr-only"> <?= e((string) $p['title']) ?></span></button>
              <?php if (!$sys): ?>
              <?php if ($stt === 'draft'): ?><button class="btn ghost sm" type="submit" name="op" value="publish_now" data-confirm="Publish “<?= e((string) $p['title']) ?>” now? Readers will see it at <?= e(Pages::path($p)) ?>." data-confirm-ok="Publish"><i class="fa-solid fa-upload" aria-hidden="true"></i>Publish</button>
              <?php else: ?><button class="btn ghost sm" type="submit" name="op" value="unpublish" data-confirm="Unpublish “<?= e((string) $p['title']) ?>”? Readers will no longer see it." data-confirm-ok="Unpublish"><i class="fa-solid fa-eye-slash" aria-hidden="true"></i>Unpublish</button><?php endif; ?>
              <button class="btn ghost danger sm" type="submit" name="op" value="delete" data-confirm="Delete “<?= e((string) $p['title']) ?>” permanently?<?= $stt === 'published' ? ' Its address will answer “gone” from now on.' : '' ?> This cannot be undone." data-danger data-confirm-ok="Delete"><i class="fa-solid fa-trash" aria-hidden="true"></i>Delete<span class="sr-only"> <?= e((string) $p['title']) ?></span></button>
              <?php endif; ?>
            </form>
          </div></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <div class="pg-pager"><?= admin_pager_bar($pg, 'pages.php', 'pages', [20, 50, 100]) ?></div>
</section>
<?php
else:
    // ------------------------------------------------------------ the editor
    $pid = (int) $editing['id'];
    $sys = (int) ($editing['is_system'] ?? 0) === 1;
    $stt = $isNew ? 'draft' : Pages::state($editing + ['status' => $editing['status'] ?? 'draft']);
    $draftKey = $isNew ? (preg_match('/^[a-f0-9]{32}$/', (string) ($_GET['draft'] ?? ($_POST['draft_key'] ?? ''))) ? (string) ($_GET['draft'] ?? $_POST['draft_key']) : bin2hex(random_bytes(16))) : '';
    $auto = $form === null ? Pages::autosaved($me, $pid, $draftKey) : null;
    // a working copy that says nothing the page does not already say is not offered (and is removed); e.g. an
    // autosave that arrived just after the page was saved
    if ($auto !== null) {
        $differs = false;
        foreach ($auto['fields'] as $k => $val) {
            $have = $k === 'body_mode' ? (string) ($editing['editor_mode'] ?? 'visual') : ($k === 'published_at' && !empty($editing['published_at']) ? date('Y-m-d\TH:i', (int) strtotime((string) $editing['published_at'])) : (string) ($editing[$k] ?? ''));
            if ($k === 'body_mode') { $val = $val === 'html' ? 'html' : 'visual'; }
            if ($k === 'author_id' && (int) $val === (int) $have) { continue; }
            if (trim((string) $val) !== trim($have)) { $differs = true; break; }
        }
        if (!$differs) { Pages::clearAutosave($me, $pid, $draftKey); $auto = null; }
    }
    $v = static fn (string $k): string => (string) ($editing[$k] ?? '');
    $err = static fn (string $k): string => isset($errors[$k]) ? '<p class="field-error" id="err-' . $k . '">' . e($errors[$k]) . '</p>' : '';
    $inv = static fn (string $k): string => isset($errors[$k]) ? ' aria-invalid="true" aria-describedby="err-' . $k . '"' : '';
    $pubLocal = $v('published_at') !== '' ? date('Y-m-d\TH:i', (int) strtotime($v('published_at'))) : '';
    $mode = $v('editor_mode') === 'html' || ($_POST['body_mode'] ?? '') === 'html' ? 'html' : 'visual';
    $publicUrl = $isNew ? '' : Pages::url($editing);
    ?>
<div class="page-head">
  <div><h1><i class="fa-solid fa-file-lines" aria-hidden="true"></i><?= $isNew ? 'New page' : 'Edit page' ?></h1>
    <p><a href="pages.php"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i>All pages</a><?php if (!$isNew): ?> · <span class="pill <?= ['published' => 'p-pub', 'scheduled' => 'p-sched', 'draft' => 'p-draft'][$stt] ?>"><?= e(Pages::STATES[$stt]) ?></span><?= $sys ? ' · built-in page' : '' ?><?php endif; ?></p></div>
  <div class="page-actions pg-save-state"><span class="pg-state" id="pgState" role="status" aria-live="polite" data-state="<?= $justSaved === $pid && $pid > 0 ? 'saved' : 'idle' ?>"><?= $justSaved === $pid && $pid > 0 ? 'All changes saved' : ($isNew ? 'Not saved yet' : 'No changes') ?></span></div>
</div>
<?php if ($flash): ?><div class="alert alert-success" role="status"><?= e((string) $flash) ?></div><?php endif; ?>
<?php if ($flashErr): ?><div class="alert alert-danger" role="alert"><?= e((string) $flashErr) ?></div><?php endif; ?>
<?php if ($errors !== []): ?><div class="alert alert-danger" role="alert" tabindex="-1" id="pgErrors"><strong>The page was not saved:</strong><ul><?php foreach ($errors as $m): ?><li><?= e($m) ?></li><?php endforeach; ?></ul><p>Your changes are still in the form.</p></div><?php endif; ?>
<?php if ($auto !== null): ?>
<div class="alert alert-warning pg-restore" role="alert" id="pgRestore">
  <p><strong>Unsaved changes from <?= e(fmt_date((string) $auto['updated_at'], 'j M Y, g:i A')) ?></strong> were kept as your working copy<?= !$isNew && (int) $auto['base_version'] !== (int) $editing['version'] ? ', made on an older version of this page' : '' ?>. Restore them into the form, or discard them.</p>
  <div class="pg-restore-act"><button type="button" class="btn" id="pgRestoreBtn"><i class="fa-solid fa-rotate-left" aria-hidden="true"></i>Restore changes</button>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="op" value="discard_autosave"><input type="hidden" name="id" value="<?= $pid ?>"><input type="hidden" name="key" value="<?= e($draftKey) ?>"><button class="btn ghost" type="submit" data-confirm="Discard the unsaved working copy? The page stays as it was saved." data-confirm-ok="Discard">Discard</button></form></div>
  <script type="application/json" id="pgAutosaved"><?= json_encode($auto['fields'], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
</div>
<?php endif; ?>

<form method="post" action="pages.php" class="form-grid pg-form" id="pgForm" autocomplete="off" novalidate
      data-page-id="<?= $pid ?>" data-version="<?= (int) $v('version') ?>" data-key="<?= e($draftKey) ?>" data-saved="<?= $justSaved === $pid && $pid > 0 ? '1' : '0' ?>" data-system="<?= $sys ? '1' : '0' ?>" data-csrf="<?= e(csrf_token()) ?>">
  <?= csrf_field() ?>
  <input type="hidden" name="id" value="<?= $pid ?>">
  <input type="hidden" name="base_version" value="<?= (int) $v('version') ?>">
  <input type="hidden" name="draft_key" value="<?= e($draftKey) ?>">
  <div class="pg-main">
    <section class="panel"><div class="panel-body pad pg-fields">
      <div class="field"><div class="f-head"><label for="pg-title">Title <span class="req" aria-hidden="true">*</span></label><span class="char-count" data-count="pg-title" data-max="160"></span></div>
        <input id="pg-title" name="title" maxlength="160" required value="<?= e($v('title')) ?>"<?= $inv('title') ?>><?= $err('title') ?></div>
      <div class="field"><label for="pg-slug">Address</label>
        <div class="pg-slug"><span class="pg-slug-pre" aria-hidden="true"><?= e(rtrim(base_url(), '/')) ?><?= $sys ? '/' : '/page/' ?></span>
          <input id="pg-slug" name="slug" maxlength="160" value="<?= e($v('slug')) ?>"<?= $sys ? ' readonly' : '' ?> pattern="[A-Za-z0-9-]*" aria-describedby="pg-slug-h<?= isset($errors['slug']) ? ' err-slug' : '' ?>"<?= isset($errors['slug']) ? ' aria-invalid="true"' : '' ?> data-auto="<?= $isNew && $v('slug') === '' ? '1' : '0' ?>"><?php if ($sys): ?><span class="pg-slug-pre" aria-hidden="true">.php</span><?php endif; ?></div>
        <p class="hint" id="pg-slug-h"><?= $sys ? 'Built-in pages keep their address.' : 'Letters, digits and hyphens. Left empty, it is made from the title (and kept unique). Changing the address of a published page sends readers from the old address to the new one.' ?></p><?= $err('slug') ?></div>
      <div class="field pg-body"><label for="pg-body">Text</label>
        <textarea id="pg-body" name="body" data-richtext data-mode="<?= $mode ?>" rows="22"<?= $inv('body') ?>><?= e($v('body')) ?></textarea><?= $err('body') ?></div>
      <div class="field"><div class="f-head"><label for="pg-excerpt">Excerpt <small>(a short summary: search results and shares use it when there is no meta description)</small></label><span class="char-count" data-count="pg-excerpt" data-max="500"></span></div>
        <textarea id="pg-excerpt" name="excerpt" rows="3" maxlength="500"<?= $inv('excerpt') ?>><?= e($v('excerpt')) ?></textarea><?= $err('excerpt') ?></div>
    </div></section>

    <section class="panel" aria-labelledby="pgSeoH"><div class="panel-head"><h2 class="panel-title" id="pgSeoH"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>Search and social</h2></div>
      <div class="panel-body pad pg-fields">
        <div class="field"><div class="f-head"><label for="pg-seo-title">SEO title <small>(the title in search results; the page title when empty)</small></label><span class="char-count" data-count="pg-seo-title" data-max="60"></span></div>
          <input id="pg-seo-title" name="seo_title" maxlength="160" value="<?= e($v('seo_title')) ?>"<?= $inv('seo_title') ?>><?= $err('seo_title') ?></div>
        <div class="field"><div class="f-head"><label for="pg-meta">Meta description</label><span class="char-count" data-count="pg-meta" data-max="160"></span></div>
          <textarea id="pg-meta" name="meta_desc" rows="2" maxlength="255"<?= $inv('meta_desc') ?>><?= e($v('meta_desc')) ?></textarea><?= $err('meta_desc') ?></div>
        <div class="row">
          <div class="field"><label for="pg-canon">Canonical address <small>(only when the same text is published elsewhere)</small></label>
            <input id="pg-canon" name="canonical_url" type="url" maxlength="255" inputmode="url" placeholder="https://…" value="<?= e($v('canonical_url')) ?>"<?= $inv('canonical_url') ?>><?= $err('canonical_url') ?></div>
          <div class="field"><label for="pg-robots">Search engines</label>
            <select id="pg-robots" name="robots"><option value="">Show in search results</option><option value="noindex"<?= $v('robots') === 'noindex' ? ' selected' : '' ?>>Hide from search results (noindex)</option></select></div>
        </div>
        <div class="field"><div class="f-head"><label for="pg-og-title">Social title <small>(Facebook, WhatsApp, X; the SEO title when empty)</small></label><span class="char-count" data-count="pg-og-title" data-max="90"></span></div>
          <input id="pg-og-title" name="og_title" maxlength="160" value="<?= e($v('og_title')) ?>"<?= $inv('og_title') ?>><?= $err('og_title') ?></div>
        <div class="field"><div class="f-head"><label for="pg-og-desc">Social description</label><span class="char-count" data-count="pg-og-desc" data-max="200"></span></div>
          <textarea id="pg-og-desc" name="og_desc" rows="2" maxlength="300"<?= $inv('og_desc') ?>><?= e($v('og_desc')) ?></textarea><?= $err('og_desc') ?></div>
        <div class="field"><label for="pg-og-image">Social image <small>(the featured image when empty; 1200 × 630 px is best)</small></label>
          <div class="pg-img-row"><input id="pg-og-image" name="og_image" maxlength="255" value="<?= e($v('og_image')) ?>" placeholder="/assets/uploads/…"<?= $inv('og_image') ?>>
            <button type="button" class="btn ghost media-pick-btn" data-target="#pg-og-image"><i class="fa-solid fa-images" aria-hidden="true"></i>Media</button></div><?= $err('og_image') ?></div>
      </div></section>
  </div>

  <aside class="pg-side">
    <section class="panel" aria-labelledby="pgPubH"><div class="panel-head"><h2 class="panel-title" id="pgPubH"><i class="fa-solid fa-paper-plane" aria-hidden="true"></i>Publish</h2></div>
      <div class="panel-body pad pg-fields">
        <?php if ($sys): ?>
        <p class="hint">A built-in page: always published at <a href="<?= e($publicUrl) ?>" target="_blank" rel="noopener"><?= e(Pages::path($editing)) ?></a>.</p>
        <input type="hidden" name="status" value="published">
        <?php else: ?>
        <p class="pg-status-line">Status: <strong><?= e($isNew ? 'Not saved yet' : Pages::STATES[$stt]) ?></strong><?= $stt === 'draft' && !$isNew ? ' · only editors see it' : '' ?></p>
        <input type="hidden" name="status" value="<?= e($v('status') === 'published' ? 'published' : 'draft') ?>">
        <div class="field"><label for="pg-pub">Publication time <small>(a future time schedules the page)</small></label>
          <input id="pg-pub" type="datetime-local" name="published_at" value="<?= e($pubLocal) ?>"<?= $inv('published_at') ?>><?= $err('published_at') ?></div>
        <?php endif; ?>
        <div class="field"><label for="pg-author">Author</label>
          <select id="pg-author" name="author_id"<?= $inv('author_id') ?>><option value="0">— none —</option>
            <?php foreach (Pages::authors() as $u): ?><option value="<?= $u['id'] ?>"<?= (int) $v('author_id') === $u['id'] ? ' selected' : '' ?>><?= e($u['name']) ?></option><?php endforeach; ?></select><?= $err('author_id') ?></div>
        <?php if (!$isNew): ?>
        <dl class="pg-times">
          <?php if ($v('published_at') !== '' && $v('status') === 'published'): ?><dt>Published</dt><dd><?= e(fmt_date($v('published_at'), 'j M Y, g:i A')) ?></dd><?php endif; ?>
          <dt>Last saved</dt><dd><?= e(fmt_date($v('updated_at'), 'j M Y, g:i A')) ?></dd>
          <?php if ($v('created_at') !== ''): ?><dt>Created</dt><dd><?= e(fmt_date($v('created_at'), 'j M Y, g:i A')) ?></dd><?php endif; ?>
        </dl>
        <?php endif; ?>
        <div class="pg-buttons">
          <?php if ($sys): ?>
          <button class="btn" type="submit" name="op" value="save" data-save-shortcut><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save</button>
          <?php else: ?>
          <button class="btn" type="submit" name="op" value="publish"<?= $v('status') === 'published' && !$isNew ? ' data-save-shortcut' : '' ?>><i class="fa-solid fa-upload" aria-hidden="true"></i><?= $v('status') === 'published' && !$isNew ? 'Update' : 'Publish' ?></button>
          <button class="btn ghost" type="submit" name="op" value="draft"<?= $v('status') === 'published' && !$isNew ? '' : ' data-save-shortcut' ?>><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i><?= $v('status') === 'published' && !$isNew ? 'Unpublish and save as draft' : 'Save draft' ?></button>
          <?php endif; ?>
          <button class="btn ghost" type="submit" name="op" value="preview" formtarget="_blank" formnovalidate><i class="fa-solid fa-eye" aria-hidden="true"></i>Preview<span class="sr-only"> (opens in a new tab)</span></button>
          <?php if (!$isNew && $stt === 'published'): ?><a class="btn ghost" href="<?= e($publicUrl) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i>View page<span class="sr-only"> (opens in a new tab)</span></a><?php endif; ?>
        </div>
      </div></section>
    <section class="panel" aria-labelledby="pgImgH"><div class="panel-head"><h2 class="panel-title" id="pgImgH"><i class="fa-solid fa-image" aria-hidden="true"></i>Featured image</h2></div>
      <div class="panel-body pad pg-fields">
        <div class="pg-img-prev" id="pgImgPrev"><?= $v('featured_image') !== '' ? '<img src="' . e($v('featured_image')) . '" alt="">' : '<span>No image</span>' ?></div>
        <div class="field"><label for="pg-image">Image address</label>
          <input id="pg-image" name="featured_image" maxlength="255" value="<?= e($v('featured_image')) ?>" placeholder="/assets/uploads/…"<?= $inv('featured_image') ?>><?= $err('featured_image') ?></div>
        <div class="pg-img-row"><button type="button" class="btn ghost media-pick-btn" data-target="#pg-image"><i class="fa-solid fa-images" aria-hidden="true"></i>Media Library</button>
          <button type="button" class="btn ghost media-upload-btn" data-target="#pg-image"><i class="fa-solid fa-upload" aria-hidden="true"></i>Upload</button>
          <button type="button" class="btn text" id="pgImgClear"<?= $v('featured_image') === '' ? ' hidden' : '' ?>>Remove</button></div>
        <div class="field"><label for="pg-alt">Image description (alternative text)</label>
          <input id="pg-alt" name="image_alt" maxlength="255" value="<?= e($v('image_alt')) ?>"<?= $inv('image_alt') ?>><?= $err('image_alt') ?></div>
      </div></section>
    <?php if (!$isNew && !$sys): ?>
    <section class="panel pg-danger" aria-labelledby="pgMoreH"><div class="panel-head"><h2 class="panel-title" id="pgMoreH">More</h2></div>
      <div class="panel-body pad pg-buttons">
        <button class="btn ghost" type="submit" name="op" value="duplicate" form="pgDup"><i class="fa-solid fa-copy" aria-hidden="true"></i>Duplicate</button>
        <button class="btn ghost danger" type="submit" name="op" value="delete" form="pgDel" data-confirm="Delete “<?= e($v('title')) ?>” permanently?<?= $stt === 'published' ? ' Its address will answer “gone” from now on.' : '' ?> This cannot be undone." data-danger data-confirm-ok="Delete"><i class="fa-solid fa-trash" aria-hidden="true"></i>Delete page</button>
      </div></section>
    <?php endif; ?>
  </aside>
</form>
<?php if (!$isNew): ?>
<form method="post" id="pgDup" hidden><?= csrf_field() ?><input type="hidden" name="id" value="<?= $pid ?>"></form>
<form method="post" id="pgDel" data-confirm="Delete “<?= e($v('title')) ?>” permanently? This cannot be undone." data-danger hidden><?= csrf_field() ?><input type="hidden" name="id" value="<?= $pid ?>"></form>
<?php endif; ?>
<script src="pages.js?v=<?= (int) @filemtime(__DIR__ . '/pages.js') ?>" defer></script>
<?php endif;
require __DIR__ . '/includes/foot.php';
