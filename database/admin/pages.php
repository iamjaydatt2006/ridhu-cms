<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Pages;

Auth::requirePermission('pages');

$errors  = [];
$editing = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $slug = (string) ($_POST['slug'] ?? '');
    $page = Pages::bySlug($slug);
    if ($page !== null) {
        $title = trim((string) ($_POST['title'] ?? ''));
        $meta  = trim((string) ($_POST['meta_desc'] ?? ''));
        $body  = App\Html::forStorage((string) ($_POST['body'] ?? '')); // sanitised before storing (and again on render)
        if ($title === '') {
            $errors[] = 'Title is required.';
        }
        if ($errors === []) {
            Pages::save($slug, ['title' => $title, 'meta_desc' => $meta, 'body' => $body]);
            $_SESSION['_admin_flash'] = 'Page saved.';
            redirect(base_url('admin/pages.php?edit=' . urlencode($slug)));
        }
        $editing = ['slug' => $slug, 'title' => $title, 'meta_desc' => $meta, 'body' => $body];
    } else {
        $errors[] = 'Unknown page.';
    }
}

if ($editing === null && isset($_GET['edit'])) {
    $editing = Pages::bySlug((string) $_GET['edit']);
}

$allPages = Pages::all();
$pgTotal  = count($allPages);
$pgPages  = max(1, (int) ceil($pgTotal / 20));
$pgPage   = min(max(1, (int) ($_GET['page'] ?? 1)), $pgPages);
$pages    = array_slice($allPages, ($pgPage - 1) * 20, 20);
$flash = $_SESSION['_admin_flash'] ?? null;
unset($_SESSION['_admin_flash']);

$adminTitle  = 'Pages';
$adminActive = 'pages';
$adminRichText = true;
require __DIR__ . '/includes/head.php';

?>
<div class="page-head">
  <div><h1>Pages</h1><p>Static content pages &mdash; stored in the database</p></div>
</div>

<?php if ($flash !== null): ?>
<div class="alert alert-success"><?= e((string) $flash) ?></div>
<?php endif; ?>
<?php if ($errors !== []): ?>
<div class="alert alert-danger"><?= e(implode(' ', $errors)) ?></div>
<?php endif; ?>

<?php if ($editing !== null): ?>
  <div class="panel">
    <div class="panel-head"><h2 class="panel-title">Editing: <?= e($editing['title']) ?></h2><a href="pages.php" style="margin-left:auto;font-size:var(--fs-sm);color:var(--muted)"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i>Back to list</a></div>
    <div class="panel-body pad">
      <form method="post" autocomplete="off" style="display:flex;flex-direction:column;gap:16px">
        <?= csrf_field() ?>
        <input type="hidden" name="slug" value="<?= e($editing['slug']) ?>">
        <label class="f-label">Title<input name="title" value="<?= e($editing['title']) ?>" required></label>
        <label class="f-label">Meta description (SEO)<input name="meta_desc" value="<?= e((string) ($editing['meta_desc'] ?? '')) ?>"></label>
        <label class="f-label">Body<textarea data-richtext name="body" rows="22" style="resize:vertical"><?= e((string) ($editing['body'] ?? '')) ?></textarea></label>
        <div style="display:flex;gap:12px">
          <button class="btn" type="submit" style="padding:12px 24px"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save Page</button>
          <a class="btn ghost" target="_blank" rel="noopener" href="<?= e(base_url($editing['slug'] . '.php')) ?>">View page<i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i><span class="sr-only"> (opens in a new tab)</span></a>
        </div>
      </form>
    </div>
  </div>
<?php else: ?>
  <div class="panel">
    <div class="panel-body tbl-wrap">
      <table class="tbl-cards" aria-label="Pages">
        <thead><tr><th scope="col">Page</th><th scope="col">URL</th><th scope="col">Updated</th><th scope="col">Action</th></tr></thead>
        <tbody>
        <?php if ($pages === []): ?>
          <tr><td colspan="4" style="text-align:center;padding:32px;color:var(--muted)">No pages found. The standard pages (About, Contact, Privacy, Terms…) are created by the installer; restore them from a backup if they were removed.</td></tr>
        <?php else: foreach ($pages as $p): ?>
          <tr>
            <td><div class="t-title"><?= e($p['title']) ?></div></td>
            <td><a href="<?= e(base_url($p['slug'] . '.php')) ?>" target="_blank" rel="noopener" style="color:inherit;font-size:var(--fs-sm)">/<?= e($p['slug']) ?>.php</a></td>
            <td><?= e($p['updated_at'] ? fmt_date($p['updated_at'], 'M j, Y') : '—') ?></td>
            <td><a class="btn" href="pages.php?edit=<?= e(urlencode($p['slug'])) ?>" style="padding:4px 16px"><i class="fa-solid fa-pen" aria-hidden="true"></i>Edit</a></td>
          </tr>
        <?php endforeach; endif; ?>
        </tbody>
      </table>
      <?= admin_pager($pgPage, $pgPages, 'pages.php') ?>
    </div>
  </div>
<?php endif; ?>
<?php require __DIR__ . '/includes/foot.php';
