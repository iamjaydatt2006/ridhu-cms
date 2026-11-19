<?php

declare(strict_types=1);

/** Admin → SEO & Distribution → Redirects: old address → new address (301/302/307/308), hit counts, target check. */
require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Redirects;

Auth::requirePermission('seo');
$errors = [];
$editId = (int) ($_GET['edit'] ?? 0);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'delete') {
        Redirects::delete((int) ($_POST['id'] ?? 0));
        $_SESSION['_admin_flash'] = 'Redirect deleted.';
        redirect(base_url('admin/seo-redirects.php'));
    }
    if ($action === 'toggle') {
        App\Database::execute('UPDATE redirects SET is_active = 1 - is_active, updated_at = NOW() WHERE id = :id', [':id' => (int) ($_POST['id'] ?? 0)]);
        $_SESSION['_admin_flash'] = 'Redirect updated.';
        redirect(base_url('admin/seo-redirects.php'));
    }
    if ($action === 'save') {
        [$id, $errors] = Redirects::save($_POST + ['is_active' => isset($_POST['is_active']) ? '1' : ''], (int) ($_POST['id'] ?? 0), Auth::id());
        if ($errors === []) {
            $_SESSION['_admin_flash'] = 'Redirect saved.';
            redirect(base_url('admin/seo-redirects.php'));
        }
        $editId = (int) ($_POST['id'] ?? 0);
    }
}
$q = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100);
$pg = paginate(Redirects::page($q, 1, 0)[1], 50, [25, 50, 100]);
[$rows] = Redirects::page($q, $pg['per_page'], $pg['offset']);
$checks = [];
if (isset($_GET['check'])) {
    foreach ($rows as $r) { if ((int) $r['is_active'] === 1) { $checks[(int) $r['id']] = Redirects::check($r); } }
}
$edit = $editId > 0 ? App\Database::selectOne('SELECT * FROM redirects WHERE id = :id', [':id' => $editId]) : null;
$form = $errors !== [] ? $_POST : ($edit ?? ['from_path' => '', 'to_url' => '', 'code' => 301, 'note' => '', 'is_active' => 1]);
$flash = $_SESSION['_admin_flash'] ?? null;
unset($_SESSION['_admin_flash']);

$adminTitle  = 'Redirects';
$adminActive = 'seo-redirects';
require __DIR__ . '/includes/head.php';
?>
<div class="page-head"><div><h1>Redirects</h1><p>Send an old address to its replacement. A redirect is used only when the old address no longer exists on the site; renamed stories, categories and tags already redirect automatically.</p></div></div>
<?php if ($flash): ?><div class="alert alert-success" role="status"><?= e((string) $flash) ?></div><?php endif; ?>
<?php if ($errors): ?><div class="alert alert-danger" role="alert"><?= e(implode(' ', $errors)) ?></div><?php endif; ?>

<section class="panel" aria-labelledby="rdFormH">
  <div class="panel-head"><h2 class="panel-title" id="rdFormH"><?= $edit ? 'Edit redirect' : 'Add a redirect' ?></h2></div>
  <form method="post" class="panel-body form-stack">
    <?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= (int) ($edit['id'] ?? ($_POST['id'] ?? 0)) ?>">
    <div class="ml-fgrid">
      <div class="field"><label for="rdFrom">Old address</label><input id="rdFrom" name="from_path" required maxlength="255" value="<?= e((string) $form['from_path']) ?>" placeholder="/old-story-address" aria-describedby="rdFromH"><p class="hint" id="rdFromH">A path on this site. Admin, API and asset paths cannot be redirected.</p></div>
      <div class="field"><label for="rdTo">New address</label><input id="rdTo" name="to_url" required maxlength="500" value="<?= e((string) $form['to_url']) ?>" placeholder="/article/new-address or https://…"></div>
      <div class="field"><label for="rdCode">Type</label><select id="rdCode" name="code"><?php foreach (Redirects::CODES as $c => $l): ?><option value="<?= $c ?>"<?= (int) $form['code'] === $c ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
      <div class="field"><label for="rdNote">Note</label><input id="rdNote" name="note" maxlength="255" value="<?= e((string) ($form['note'] ?? '')) ?>"></div>
    </div>
    <label class="ml-inline"><input type="checkbox" name="is_active" value="1"<?= !empty($form['is_active']) ? ' checked' : '' ?>> Active</label>
    <div class="form-actions"><button class="btn" type="submit"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save redirect</button><?php if ($edit): ?><a class="btn ghost" href="seo-redirects.php">Cancel</a><?php endif; ?></div>
    <p class="hint">Deleted stories answer 410 Gone (Admin → Error Pages). Add a redirect here only when a real replacement exists.</p>
  </form>
</section>

<section class="panel" aria-labelledby="rdListH">
  <div class="panel-head"><h2 class="panel-title" id="rdListH">Redirects <span class="count"><?= (int) $pg['total'] ?></span></h2>
    <form method="get" class="filters" role="search"><label class="sr-only" for="rdQ">Search redirects</label><input id="rdQ" type="search" name="q" value="<?= e($q) ?>" placeholder="Search addresses"><button class="btn sm ghost" type="submit">Search</button>
      <?php if ($rows !== []): ?><a class="btn sm ghost" href="<?= e(query_url('seo-redirects.php', ['check' => 1])) ?>">Check targets</a><?php endif; ?></form></div>
  <?php if ($rows === []): ?><div class="empty-s">No redirects yet.</div><?php else: ?>
  <div class="tbl-wrap"><table class="tbl-cards" data-nosort>
    <thead><tr><th scope="col">Old address</th><th scope="col">New address</th><th scope="col">Type</th><th scope="col">Hits</th><th scope="col">Last used</th><?php if ($checks): ?><th scope="col">Target</th><?php endif; ?><th scope="col">Actions</th></tr></thead>
    <tbody><?php foreach ($rows as $r): $rid = (int) $r['id']; ?>
      <tr<?= (int) $r['is_active'] === 0 ? ' class="is-off"' : '' ?>>
        <td class="ls-title"><code><?= e((string) $r['from_path']) ?></code><?= (int) $r['is_active'] === 0 ? ' <span class="pill">Off</span>' : '' ?><?= $r['note'] ? '<br><small class="hint">' . e((string) $r['note']) . '</small>' : '' ?></td>
        <td><code><?= e((string) $r['to_url']) ?></code></td>
        <td><?= (int) $r['code'] ?></td><td><?= number_format((int) $r['hits']) ?></td><td><?= $r['last_hit'] ? e(fmt_date((string) $r['last_hit'], 'j M Y, H:i')) : '—' ?></td>
        <?php if ($checks): $ck = $checks[$rid] ?? null; ?><td><?php if ($ck): ?><span class="pill <?= $ck['status'] === 200 ? 'p-pub' : 'p-rej' ?>"><?= $ck['status'] ?: 'no answer' ?></span><?php endif; ?></td><?php endif; ?>
        <td class="actions"><a class="btn sm ghost" href="seo-redirects.php?edit=<?= $rid ?>">Edit<span class="sr-only"> <?= e((string) $r['from_path']) ?></span></a>
          <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= $rid ?>"><button class="btn sm ghost" type="submit"><?= (int) $r['is_active'] ? 'Turn off' : 'Turn on' ?></button></form>
          <form method="post" style="display:inline" data-confirm="Delete this redirect?"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $rid ?>"><button class="btn sm danger" type="submit">Delete</button></form></td>
      </tr>
    <?php endforeach; ?></tbody>
  </table></div>
  <?php endif; ?>
</section>
<?= admin_pager_bar($pg, 'seo-redirects.php', 'redirects', [25, 50, 100]) ?>
<?php require __DIR__ . '/includes/foot.php';
