<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\WebStories;

Auth::requirePermission('web_stories');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');
    $id     = (int) ($_POST['id'] ?? 0);

    if ($action === 'delete' && $id > 0) {
        WebStories::delete($id);
        $_SESSION['_admin_flash'] = 'Web story deleted.';
    } elseif ($action === 'toggle' && $id > 0 && ($s = WebStories::find($id)) !== null) {
        $s['status']       = ($s['status'] === 'published') ? 'draft' : 'published';
        $s['published_at']  = $s['status'] === 'published' && empty($s['published_at']) ? date('Y-m-d H:i:s') : $s['published_at'];
        $s['slides']        = (string) $s['slides']; // keep as-is (already JSON)
        WebStories::update($id, $s);
        $_SESSION['_admin_flash'] = 'Story ' . ($s['status'] === 'published' ? 'published' : 'moved to draft') . '.';
    }
    redirect(base_url('admin/web-stories.php'));
}

$stories = WebStories::all();
$flash   = $_SESSION['_admin_flash'] ?? null;
unset($_SESSION['_admin_flash']);

$adminTitle  = 'Web Stories';
$adminActive = 'web-stories';
require __DIR__ . '/includes/head.php';
?>
<div class="page-head">
  <div><h1>Web Stories</h1><p><?= count($stories) ?> stor<?= count($stories) === 1 ? 'y' : 'ies' ?></p></div>
  <a class="btn" href="web-story-edit.php"><i class="fa-solid fa-plus" aria-hidden="true"></i> Add New Story</a>
</div>

<?php if ($flash !== null): ?>
<div class="alert alert-success"><?= e((string) $flash) ?></div>
<?php endif; ?>

<div class="panel">
  <div class="panel-body tbl-wrap">
    <table>
      <thead><tr><th scope="col">Story</th><th scope="col">Slides</th><th scope="col">Status</th><th scope="col">Featured</th><th scope="col">Views</th><th scope="col">Action</th></tr></thead>
      <tbody>
      <?php if ($stories === []): ?>
        <tr><td colspan="6" style="text-align:center;padding:24px;color:var(--muted)">No web stories yet. <a href="web-story-edit.php">Create your first story →</a></td></tr>
      <?php endif; ?>
      <?php foreach ($stories as $s): $n = count(WebStories::slides($s)); $cover = (string) ($s['cover_image'] ?? ''); ?>
        <tr>
          <td>
            <div style="display:flex;align-items:center;gap:12px">
              <span style="flex:0 0 auto;width:44px;height:56px;border-radius:0;overflow:hidden;background:var(--surface-2,#eef);display:block">
                <?php if ($cover !== ''): ?><img src="<?= e($cover) ?>" alt="<?= e($s['title']) ?>" title="<?= e($s['title']) ?>" style="width:100%;height:100%;object-fit:cover" loading="lazy"><?php endif; ?>
              </span>
              <div>
                <div class="t-title"><?= e($s['title']) ?></div>
                <div style="font-size:var(--fs-xs);color:var(--muted)">/web-story/<?= e($s['slug']) ?></div>
              </div>
            </div>
          </td>
          <td><?= $n ?></td>
          <td>
            <form method="post" style="display:inline"><?= csrf_field() ?>
              <input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= (int) $s['id'] ?>">
              <button type="submit" title="Toggle publish"><?= $s['status'] === 'published' ? '<span class="pill p-pub">Published</span>' : '<span class="pill p-draft">Draft</span>' ?></button>
            </form>
          </td>
          <td><?= $s['is_featured'] ? '<span class="pill p-pub">Yes</span>' : '<span style="color:var(--muted)">—</span>' ?></td>
          <td><?= number_format((int) $s['views']) ?></td>
          <td><div class="row-act">
            <a title="Preview" aria-label="Preview" href="<?= e(base_url('web-story/' . rawurlencode((string) $s['slug']))) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-eye" aria-hidden="true"></i></a>
            <a title="Edit" aria-label="Edit" href="web-story-edit.php?id=<?= (int) $s['id'] ?>"><i class="fa-solid fa-pen" aria-hidden="true"></i></a>
            <form method="post" style="display:inline" onsubmit="return confirm('Delete &quot;<?= e(addslashes($s['title'])) ?>&quot;?');">
              <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $s['id'] ?>">
              <button type="submit" title="Delete" aria-label="Delete" style="color:var(--muted)"><i class="fa-solid fa-trash" aria-hidden="true"></i></button>
            </form>
          </div></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php require __DIR__ . '/includes/foot.php';
