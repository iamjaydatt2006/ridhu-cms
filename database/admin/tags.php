<?php

declare(strict_types=1);

/**
 * Tags management: list (with story counts), search, add, rename / merge, delete.
 * Renaming or deleting also updates the Tags field of every story using the tag.
 */
require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Tags;

Auth::requirePermission('tags');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');
    $id     = (int) ($_POST['id'] ?? 0);
    $name   = trim((string) ($_POST['name'] ?? ''));
    $back   = 'admin/tags.php' . (($_POST['q'] ?? '') !== '' ? '?q=' . rawurlencode((string) $_POST['q']) : '');

    if ($action === 'create') {
        $_SESSION['_admin_flash'] = Tags::create($name) > 0 ? 'Tag added: #' . $name : 'Please enter a tag name.';
    } elseif ($action === 'rename' && $id > 0) {
        $old = Tags::find($id);
        $new = Tags::rename($id, $name);
        $_SESSION['_admin_flash'] = $new === 0 ? 'Please enter a tag name.'
            : ($new !== $id ? 'Merged #' . ($old['name'] ?? '') . ' into #' . $name . '.' : 'Tag renamed to #' . $name . '.');
    } elseif ($action === 'delete' && $id > 0) {
        $old = Tags::find($id);
        Tags::delete($id);
        $_SESSION['_admin_flash'] = 'Tag #' . ($old['name'] ?? '') . ' deleted and removed from its stories.';
    } elseif ($action === 'sync') {
        Tags::syncAll();
        $_SESSION['_admin_flash'] = 'Tags rebuilt from all stories.';
    }
    foreach (glob(APP_ROOT . '/storage/cache/*.cache') ?: [] as $f) {
        @unlink($f);
    }
    redirect(base_url($back));
}

$q       = trim((string) ($_GET['q'] ?? ''));
$perPage = 50;
$total   = Tags::adminCount($q);
$pages   = max(1, (int) ceil($total / $perPage));
$page    = min(max(1, (int) ($_GET['page'] ?? 1)), $pages);
$rows    = Tags::adminList($q, $perPage, ($page - 1) * $perPage);
$editId  = (int) ($_GET['edit'] ?? 0);
$bulk    = bulk_resource('tags');
$bulkStates = bulk_states($bulk, array_map(static fn ($t) => (int) $t['id'], $rows));
$flash   = $_SESSION['_admin_flash'] ?? null;
unset($_SESSION['_admin_flash']);

$adminTitle  = 'Tags';
$adminActive = 'tags';
require __DIR__ . '/includes/head.php';

$qs  = static fn (array $p): string => 'tags.php?' . http_build_query(array_filter($p + ['q' => $q], static fn ($v) => $v !== '' && $v !== 0 && $v !== 1));
?>
<div class="page-head">
  <div><h1>Tags</h1><p><?= number_format($total) ?> tag<?= $total === 1 ? '' : 's' ?><?= $q !== '' ? ' matching “' . e($q) . '”' : '' ?> &mdash; खबरों के “Tags” फ़ील्ड से अपने-आप बनते हैं</p></div>
  <form method="get" class="page-actions" role="search">
    <label class="search-field pa-grow"><span class="sr-only">Search tags</span><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i><input type="search" name="q" value="<?= e($q) ?>" placeholder="Search tags…"></label>
    <button class="btn" type="submit"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>Search</button>
  </form>
</div>

<?php if ($flash !== null): ?>
<div class="alert alert-success"><?= e((string) $flash) ?></div>
<?php endif; ?>

<?= bulk_toolbar($bulk, ['q' => $q], $total) ?>

<div class="rep-grid">
  <div class="panel">
    <div class="panel-body tbl-wrap">
      <table class="tbl-cards" aria-label="Tags">
        <thead><tr><?php if ($bulk !== null): ?><th scope="col" class="bulk-cell"><?= bulk_check_all('Select every tag on this page') ?></th><?php endif; ?><th scope="col">Tag</th><th scope="col">Stories</th><th scope="col">Action</th></tr></thead>
        <tbody>
        <?php if ($rows === []): ?>
          <tr><td colspan="<?= $bulk !== null ? 4 : 3 ?>" style="text-align:center;color:var(--muted);padding:24px"><?= $q !== '' ? 'No tags match your search.' : 'No tags yet — they appear here when you publish stories with tags.' ?></td></tr>
        <?php endif; ?>
        <?php foreach ($rows as $t): $tid = (int) $t['id']; ?>
          <tr>
            <?php if ($bulk !== null): ?><td class="bulk-cell"><?= bulk_check($bulk, $tid, $bulkStates, '#' . $t['name']) ?></td><?php endif; ?>
            <td>
              <?php if ($editId === $tid): ?>
              <form method="post" style="display:flex;gap:8px;align-items:center">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="rename"><input type="hidden" name="id" value="<?= $tid ?>"><input type="hidden" name="q" value="<?= e($q) ?>">
                <input name="name" value="<?= e($t['name']) ?>" maxlength="100" required autofocus style="padding:8px 12px">
                <button class="btn" type="submit" style="padding:8px 16px"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save</button>
                <a href="<?= e($qs(['page' => $page])) ?>" style="font-size:var(--fs-sm)">Cancel</a>
              </form>
              <div style="font-size:var(--fs-xs);color:var(--muted);margin-top:4px">किसी मौजूदा टैग का नाम देंगे तो दोनों एक हो जाएँगे (merge)।</div>
              <?php else: ?>
              <div class="t-title">#<?= e($t['name']) ?></div>
              <div style="font-size:var(--fs-xs);color:var(--muted)">/tag/<?= e($t['slug']) ?></div>
              <?php endif; ?>
            </td>
            <td><?= (int) $t['posts'] ?></td>
            <td><div class="row-act">
              <a title="View page" aria-label="View page" target="_blank" rel="noopener" href="<?= e(base_url('tag/' . rawurlencode((string) $t['slug']))) ?>"><i class="fa-solid fa-eye" aria-hidden="true"></i></a>
              <a title="Rename / merge" aria-label="Rename" href="<?= e($qs(['edit' => $tid, 'page' => $page])) ?>"><i class="fa-solid fa-pen" aria-hidden="true"></i></a>
              <form method="post" style="display:inline" onsubmit="return confirm('Delete #<?= e(addslashes((string) $t['name'])) ?>? It will be removed from <?= (int) $t['posts'] ?> stor<?= (int) $t['posts'] === 1 ? 'y' : 'ies' ?>.');">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $tid ?>"><input type="hidden" name="q" value="<?= e($q) ?>">
                <button type="submit" title="Delete" aria-label="Delete" style="color:var(--muted)"><i class="fa-solid fa-trash" aria-hidden="true"></i></button>
              </form>
            </div></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php if ($pages > 1): ?>
    <div style="display:flex;gap:8px;flex-wrap:wrap;padding:16px 20px;border-top:1px solid var(--border)">
      <?php for ($p = 1; $p <= $pages; $p++): ?>
        <a href="<?= e($qs(['page' => $p])) ?>" class="btn<?= $p === $page ? '' : ' ghost' ?>" style="padding:8px 12px"><?= $p ?></a>
      <?php endfor; ?>
    </div>
    <?php endif; ?>
  </div>

  <div style="display:flex;flex-direction:column;gap:20px">
    <div class="panel">
      <div class="panel-head"><h2 class="panel-title">Add Tag</h2></div>
      <div class="panel-body pad">
        <form method="post" style="display:flex;flex-direction:column;gap:12px">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="create">
          <label class="f-label">Name<input name="name" maxlength="100" required placeholder="जैसे: जोधपुर, क्रिकेट, IPL 2026"></label>
          <button class="btn" type="submit" style="justify-content:center"><i class="fa-solid fa-plus" aria-hidden="true"></i>Add Tag</button>
        </form>
        <p style="font-size:var(--fs-xs);color:var(--muted);margin:12px 0 0;line-height:1.6">नए टैग पोस्ट लिखते समय सुझाव में दिखेंगे। हर टैग का अपना पेज बनता है, जैसे <code>/tag/jodhapur</code>।</p>
      </div>
    </div>
    <div class="panel">
      <div class="panel-head"><h2 class="panel-title">Repair</h2></div>
      <div class="panel-body pad">
        <form method="post">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="sync">
          <p style="font-size:var(--fs-sm);color:var(--muted);margin:0 0 12px;line-height:1.6">सभी खबरों के Tags फ़ील्ड से टैग लिस्ट दोबारा बनाएँ (गिनती गलत लगे तो)।</p>
          <button class="btn ghost" type="submit" style="justify-content:center;width:100%"><i class="fa-solid fa-arrows-rotate" aria-hidden="true"></i>Rebuild tags</button>
        </form>
      </div>
    </div>
  </div>
</div>
<?php require __DIR__ . '/includes/foot.php';
