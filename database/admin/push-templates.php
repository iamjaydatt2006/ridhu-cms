<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';
require __DIR__ . '/includes/push-ui.php';

use App\Auth;
use App\Push\Payload;
use App\Push\Schema;
use App\Push\Templates;

Auth::requirePermission('push');
Schema::ready();

$errors = [];
$editId = (int) ($_GET['id'] ?? 0);
$isNew = isset($_GET['new']);
$tpl = $editId > 0 ? Templates::find($editId) : null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $act = (string) ($_POST['action'] ?? '');
    $tid = (int) ($_POST['template_id'] ?? 0);
    if ($act === 'save') {
        $r = Templates::save($tid, $_POST);
        if ($r['ok']) {
            $_SESSION['_admin_flash'] = 'Template saved.';
            redirect(base_url('admin/push-templates.php?id=' . $r['id']));
        }
        $errors = $r['errors'];
        $editId = $tid;
        $isNew = $tid === 0;
        [$spec] = Payload::clean($_POST, true);
        $tpl = ['id' => $tid, 'kind' => (string) ($_POST['kind'] ?? 'custom'), 'name' => (string) ($_POST['name'] ?? ''), 'is_default' => !empty($_POST['is_default']) ? 1 : 0] + $spec;
    } elseif ($act === 'duplicate') {
        $new = Templates::duplicate($tid);
        $_SESSION['_admin_flash'] = $new ? 'Template copied.' : 'Could not copy the template.';
        redirect(base_url('admin/push-templates.php' . ($new ? '?id=' . $new : '')));
    } elseif ($act === 'delete') {
        Templates::delete($tid);
        $_SESSION['_admin_flash'] = 'Template deleted.';
        redirect(base_url('admin/push-templates.php'));
    }
}
$flash = $_SESSION['_admin_flash'] ?? null;
unset($_SESSION['_admin_flash']);
if ($isNew && $tpl === null) {
    $kind = isset(Templates::KINDS[$_GET['new'] ?? '']) ? (string) $_GET['new'] : 'custom';
    $tpl = ['id' => 0, 'kind' => $kind, 'name' => '', 'is_default' => 0] + Payload::blank();
}
$all = Templates::all();

$adminTitle = 'Push templates';
$adminActive = 'push';
require __DIR__ . '/includes/head.php';
?>
<div class="page-head">
  <div><h1><i class="fa-solid fa-layer-group" aria-hidden="true"></i>Notification templates</h1><p>Reusable texts and settings. The default template of “New article”, “Breaking news” and “Scheduled article” is used for automatic article notifications.</p></div>
  <div class="page-actions"><a class="btn" href="push-templates.php?new=custom"><i class="fa-solid fa-plus" aria-hidden="true"></i>New template</a></div>
</div>
<?php push_nav('templates'); ?>
<?php if ($flash): ?><div class="alert alert-success" role="status"><?= e((string) $flash) ?></div><?php endif; ?>
<?php if ($errors): ?><div class="alert alert-danger" role="alert">The template was not saved. Check the highlighted fields.</div><?php endif; ?>

<?php if ($tpl !== null): ?>
<form method="post" action="push-templates.php<?= $tpl['id'] ? '?id=' . $tpl['id'] : '?new=' . e($tpl['kind']) ?>" class="push-composer" data-push-composer data-sample-context novalidate>
  <?= csrf_field() ?>
  <input type="hidden" name="template_id" value="<?= (int) $tpl['id'] ?>">
  <div class="push-main">
    <section class="panel" aria-labelledby="t-head">
      <div class="panel-head"><h2 class="panel-title" id="t-head"><?= $tpl['id'] ? 'Edit template' : 'New template' ?></h2></div>
      <div class="panel-body form-stack">
        <div class="push-grid">
          <label class="f-label">Name<input name="name" value="<?= e($tpl['name']) ?>" maxlength="80" required<?= isset($errors['name']) ? ' aria-invalid="true"' : '' ?>></label>
          <label class="f-label">Type<select name="kind"><?php foreach (Templates::KINDS as $k => $l): ?><option value="<?= $k ?>"<?= $tpl['kind'] === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
        </div>
        <?= push_err($errors, 'name') ?>
        <label class="check"><input type="checkbox" name="is_default" value="1"<?= $tpl['is_default'] ? ' checked' : '' ?>> Default template of this type</label>
        <?php push_fields(Templates::spec($tpl + ['actions' => [], 'options' => Payload::blank()['options']]), $errors, true); ?>
      </div>
    </section>
    <div class="push-actions">
      <a class="btn ghost" href="push-templates.php">Back to the list</a>
      <button class="btn" type="submit" name="action" value="save"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save template</button>
    </div>
  </div>
  <aside class="push-side" aria-label="Preview">
    <section class="panel"><div class="panel-head"><h2 class="panel-title">Preview</h2><p>With a sample story for the placeholders.</p></div><div class="panel-body"><?php push_previews(); ?></div></section>
  </aside>
</form>
<?php endif; ?>

<section class="panel" aria-labelledby="t-list">
  <div class="panel-head"><h2 class="panel-title" id="t-list">Templates</h2></div>
  <div class="panel-body tbl-wrap">
    <table data-nosort>
      <thead><tr><th scope="col">Name</th><th scope="col">Type</th><th scope="col">Title</th><th scope="col">Message</th><th scope="col" class="num"><span class="sr-only">Actions</span></th></tr></thead>
      <tbody>
      <?php if ($all === []): ?><tr><td colspan="5" class="empty">No templates.</td></tr><?php endif; ?>
      <?php foreach ($all as $t): ?>
        <tr<?= $t['id'] === (int) ($tpl['id'] ?? 0) ? ' class="is-current"' : '' ?>>
          <td><a href="push-templates.php?id=<?= $t['id'] ?>"><b><?= e($t['name']) ?></b></a><?= $t['is_default'] ? ' <span class="pill p-pub">default</span>' : '' ?></td>
          <td><?= e(Templates::KINDS[$t['kind']] ?? $t['kind']) ?></td>
          <td class="wrap"><code><?= e($t['title']) ?></code></td>
          <td class="wrap"><code><?= e(mb_substr($t['body'], 0, 80)) ?></code></td>
          <td class="num push-btn-row">
            <a class="btn sm ghost" href="push-compose.php?template=<?= $t['id'] ?>"><i class="fa-solid fa-paper-plane" aria-hidden="true"></i>Use</a>
            <form method="post" class="inline-form"><?= csrf_field() ?><input type="hidden" name="template_id" value="<?= $t['id'] ?>">
              <button class="btn sm ghost" name="action" value="duplicate"><i class="fa-solid fa-copy" aria-hidden="true"></i>Duplicate</button>
              <button class="btn sm ghost danger" name="action" value="delete" data-confirm="Delete the template “<?= e($t['name']) ?>”?"><i class="fa-solid fa-trash-can" aria-hidden="true"></i>Delete</button></form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>
<script src="push.js?v=<?= (int) @filemtime(__DIR__ . '/push.js') ?>" defer></script>
<?php require __DIR__ . '/includes/foot.php';
