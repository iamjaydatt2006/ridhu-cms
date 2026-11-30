<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Categories;

Auth::requirePermission('categories');

$errors = [];
$form = ['id' => 0, 'name' => '', 'slug' => '', 'description' => '', 'color' => '#e00000', 'position' => Categories::nextPosition(), 'is_active' => 1, 'show_in_menu' => 1];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'delete') {
        $id = (int) ($_POST['id'] ?? 0);
        $ok = $id > 0 && Categories::delete($id);
        $_SESSION['_admin_flash'] = $ok ? 'Category deleted.' : 'Cannot delete — this category still has articles. Move them first.';
        redirect(base_url('admin/categories.php'));
    }

    if ($action === 'toggle') {
        $id    = (int) ($_POST['id'] ?? 0);
        $field = ($_POST['field'] ?? '') === 'show_in_menu' ? 'show_in_menu' : 'is_active';
        if (($c = Categories::find($id)) !== null) {
            $c[$field] = $c[$field] ? 0 : 1;
            Categories::update($id, $c);
        }
        $_SESSION['_admin_flash'] = 'Category updated.';
        redirect(base_url('admin/categories.php'));
    }

    // create / update
    $form = [
        'id'           => (int) ($_POST['id'] ?? 0),
        'name'         => trim((string) ($_POST['name'] ?? '')),
        'slug'         => trim((string) ($_POST['slug'] ?? '')),
        'description'  => trim((string) ($_POST['description'] ?? '')),
        'color'        => trim((string) ($_POST['color'] ?? '#e00000')),
        'position'     => (int) ($_POST['position'] ?? 0),
        'is_active'    => isset($_POST['is_active']) ? 1 : 0,
        'show_in_menu' => isset($_POST['show_in_menu']) ? 1 : 0,
    ];
    $form['slug'] = slugify($form['slug'] !== '' ? $form['slug'] : $form['name']);
    if (!preg_match('/^#[0-9a-fA-F]{3,8}$/', $form['color'])) {
        $form['color'] = '#e00000';
    }
    if ($form['name'] === '')          { $errors[] = 'Name is required.'; }
    if ($form['slug'] === '')          { $errors[] = 'A valid slug is required.'; }
    if ($errors === [] && Categories::slugTaken($form['slug'], $form['id'])) { $errors[] = 'That slug is already in use.'; }

    if ($errors === []) {
        if ($form['id'] > 0) { Categories::update($form['id'], $form); $msg = 'Category updated.'; }
        else                 { Categories::create($form);             $msg = 'Category created.'; }
        $_SESSION['_admin_flash'] = $msg;
        redirect(base_url('admin/categories.php'));
    }
}

if ($form['id'] === 0 && isset($_GET['edit']) && ($c = Categories::find((int) $_GET['edit'])) !== null) {
    $form = [
        'id' => (int) $c['id'], 'name' => $c['name'], 'slug' => $c['slug'],
        'description' => (string) ($c['description'] ?? ''), 'color' => (string) ($c['color'] ?? '#e00000'),
        'position' => (int) $c['position'], 'is_active' => (int) $c['is_active'], 'show_in_menu' => (int) $c['show_in_menu'],
    ];
}

$cats  = Categories::withCounts();
$bulk  = bulk_resource('categories');
$bulkStates = bulk_states($bulk, array_map(static fn ($c) => (int) $c['id'], $cats));
$flash = $_SESSION['_admin_flash'] ?? null;
unset($_SESSION['_admin_flash']);

$adminTitle  = 'Categories';
$adminActive = 'categories';
require __DIR__ . '/includes/head.php';

?>
<div class="page-head">
  <div><h1>Categories</h1><p><?= count($cats) ?> categor<?= count($cats) === 1 ? 'y' : 'ies' ?></p></div>
</div>

<?php if ($flash !== null): ?>
<div class="alert alert-success"><?= e((string) $flash) ?></div>
<?php endif; ?>
<?php if ($errors !== []): ?>
<div class="alert alert-danger"><?= e(implode(' ', $errors)) ?></div>
<?php endif; ?>

<?= bulk_toolbar($bulk, [], count($cats)) ?>

<div class="rep-grid">
  <div class="panel">
    <div class="panel-body tbl-wrap">
      <table class="tbl-cards" aria-label="Categories">
        <thead><tr><?php if ($bulk !== null): ?><th scope="col" class="bulk-cell"><?= bulk_check_all('Select every category') ?></th><?php endif; ?><th scope="col">Category</th><th scope="col">Pos</th><th scope="col">In menu</th><th scope="col">Active</th><th scope="col">Articles</th><th scope="col">Action</th></tr></thead>
        <tbody>
        <?php foreach ($cats as $c): ?>
          <tr>
            <?php if ($bulk !== null): ?><td class="bulk-cell"><?= bulk_check($bulk, (int) $c['id'], $bulkStates, (string) $c['name']) ?></td><?php endif; ?>
            <td><div class="t-title"><span class="cat-dot"><i style="background:<?= e((string) ($c['color'] ?? '#e00000')) ?>"></i><?= e($c['name']) ?></span></div><div style="font-size:var(--fs-xs);color:var(--muted)">/<?= e($c['slug']) ?></div></td>
            <td><?= (int) $c['position'] ?></td>
            <td><form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="field" value="show_in_menu"><input type="hidden" name="id" value="<?= (int) $c['id'] ?>"><button type="submit" title="Shown by the automatic category lists of Admin → Navigation"><?= $c['show_in_menu'] ? '<span class="pill p-pub">Yes</span>' : '<span class="pill p-draft">No</span>' ?></button></form></td>
            <td><form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="field" value="is_active"><input type="hidden" name="id" value="<?= (int) $c['id'] ?>"><button type="submit" title="Toggle active"><?= $c['is_active'] ? '<span class="pill p-pub">Active</span>' : '<span class="pill p-draft">Off</span>' ?></button></form></td>
            <td><?= (int) $c['article_count'] ?></td>
            <td><div class="row-act">
              <a title="Edit" aria-label="Edit" href="categories.php?edit=<?= (int) $c['id'] ?>"><i class="fa-solid fa-pen" aria-hidden="true"></i></a>
              <form method="post" style="display:inline" onsubmit="return confirm('Delete &quot;<?= e(addslashes($c['name'])) ?>&quot;?');">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
                <button type="submit" title="<?= (int) $c['article_count'] > 0 ? 'Has articles — cannot delete' : 'Delete' ?>" aria-label="<?= (int) $c['article_count'] > 0 ? 'Has articles — cannot delete' : 'Delete' ?>"<?= (int) $c['article_count'] > 0 ? ' disabled style="opacity:.35;color:var(--muted);cursor:not-allowed"' : ' style="color:var(--muted)"' ?>><i class="fa-solid fa-trash" aria-hidden="true"></i></button>
              </form>
            </div></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>

  <div class="panel">
    <div class="panel-head"><h2 class="panel-title"><?= $form['id'] ? 'Edit Category' : 'Add Category' ?></h2></div>
    <div class="panel-body pad">
      <form method="post" autocomplete="off" style="display:flex;flex-direction:column;gap:12px">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="id" value="<?= (int) $form['id'] ?>">
        <label class="f-label">Name<input name="name" value="<?= e($form['name']) ?>" required></label>
        <label class="f-label">Slug<input name="slug" value="<?= e($form['slug']) ?>" placeholder="auto from name"></label>
        <label class="f-label">Description<input name="description" value="<?= e($form['description']) ?>"></label>
        <div style="display:flex;gap:12px;align-items:flex-end">
          <label class="f-label">Colour<input type="color" name="color" value="<?= e($form['color']) ?>" style="width:56px;height:36px;padding:2px;border:1px solid var(--line);border-radius:0;background:var(--surface,#fff);cursor:pointer"></label>
          <label class="f-label" style="flex:1">Position<input type="number" name="position" value="<?= (int) $form['position'] ?>"></label>
        </div>
        <label style="display:flex;gap:8px;align-items:center;font-size:var(--fs-sm);font-weight:600"><input type="checkbox" name="is_active" <?= $form['is_active'] ? 'checked' : '' ?>> Active</label>
        <label style="display:flex;gap:8px;align-items:center;font-size:var(--fs-sm);font-weight:600"><input type="checkbox" name="show_in_menu" <?= $form['show_in_menu'] ? 'checked' : '' ?>> Show in menu</label>
        <p class="hint">Menus that use “All menu categories” in <a href="navigation.php">Navigation</a> show it (and the app). An inactive category is never shown.</p>
        <button class="btn" type="submit" style="justify-content:center"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i><?= $form['id'] ? 'Update Category' : 'Create Category' ?></button>
        <?php if ($form['id']): ?><a href="categories.php" style="text-align:center;font-size:var(--fs-sm);color:var(--muted)">Cancel edit</a><?php endif; ?>
      </form>
    </div>
  </div>
</div>
<?php require __DIR__ . '/includes/foot.php';
