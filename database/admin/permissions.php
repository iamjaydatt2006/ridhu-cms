<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Permissions;

// Only an admin may change who can do what.
Auth::requireRole('admin');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (($_POST['action'] ?? '') === 'reset') {
        Permissions::reset();
        $_SESSION['_admin_flash'] = 'Permissions reset to the defaults.';
    } else {
        Permissions::save(is_array($_POST['perm'] ?? null) ? $_POST['perm'] : []);
        $_SESSION['_admin_flash'] = 'Permissions saved. They apply from the next page each user opens.';
    }
    redirect(base_url('admin/permissions.php'));
}

$map   = Permissions::map();
$flash = $_SESSION['_admin_flash'] ?? null;
unset($_SESSION['_admin_flash']);

$adminTitle  = 'Permissions';
$adminActive = 'permissions';
require __DIR__ . '/includes/head.php';
?>
<div class="page-head">
  <div><h1>User Permissions</h1><p>Choose what each role can open. Admin can always do everything.</p></div>
</div>

<?php if ($flash !== null): ?>
<div class="alert alert-success"><?= e((string) $flash) ?></div>
<?php endif; ?>

<form method="post" class="panel">
  <?= csrf_field() ?>
  <div class="panel-body tbl-wrap">
    <table data-nosort aria-label="Permissions by role">
      <thead>
        <tr>
          <th scope="col">Permission</th>
          <th scope="col" style="text-align:center">Admin</th>
          <th scope="col" style="text-align:center">Editor</th>
          <th scope="col" style="text-align:center">Reporter</th>
          <th scope="col" style="text-align:center">Author</th>
        </tr>
      </thead>
      <tbody>
        <tr>
          <td><strong>News</strong><br><small>Write and edit own news (reporter news goes to Verify first)</small></td>
          <td style="text-align:center"><i class="fa-solid fa-check" style="color:var(--success)" aria-hidden="true"></i><span class="sr-only">Allowed</span></td><td style="text-align:center"><i class="fa-solid fa-check" style="color:var(--success)" aria-hidden="true"></i><span class="sr-only">Allowed</span></td><td style="text-align:center"><i class="fa-solid fa-check" style="color:var(--success)" aria-hidden="true"></i><span class="sr-only">Allowed</span></td><td style="text-align:center"><i class="fa-solid fa-check" style="color:var(--success)" aria-hidden="true"></i><span class="sr-only">Allowed</span></td>
        </tr>
        <?php foreach (Permissions::CATALOG as $key => $def): ?>
        <tr>
          <td><strong><?= e($def[0]) ?></strong><br><small><?= e($def[1]) ?></small></td>
          <td style="text-align:center"><i class="fa-solid fa-check" style="color:var(--success)" aria-hidden="true"></i><span class="sr-only">Allowed</span></td>
          <?php foreach (Permissions::ROLES as $role): ?>
          <td style="text-align:center">
            <input type="checkbox" name="perm[<?= e($role) ?>][]" value="<?= e($key) ?>" style="width:18px;height:18px"
                   aria-label="<?= e($def[0] . ' for ' . $role) ?>"<?= in_array($key, $map[$role] ?? [], true) ? ' checked' : '' ?>>
          </td>
          <?php endforeach; ?>
        </tr>
        <?php endforeach; ?>
        <tr>
          <td><strong>Site Settings and People</strong><br><small>Settings, users and this screen — admin only, so no role can give itself admin rights</small></td>
          <td style="text-align:center"><i class="fa-solid fa-check" style="color:var(--success)" aria-hidden="true"></i><span class="sr-only">Allowed</span></td><td style="text-align:center"><span aria-hidden="true" class="muted">&mdash;</span><span class="sr-only">Not allowed</span></td><td style="text-align:center"><span aria-hidden="true" class="muted">&mdash;</span><span class="sr-only">Not allowed</span></td><td style="text-align:center"><span aria-hidden="true" class="muted">&mdash;</span><span class="sr-only">Not allowed</span></td>
        </tr>
      </tbody>
    </table>
  </div>
  <div class="panel-body" style="display:flex;gap:12px;flex-wrap:wrap">
    <button class="btn" type="submit"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save permissions</button>
    <button class="btn ghost" type="submit" name="action" value="reset"
            onclick="return confirm('Reset all permissions to the defaults?')"><i class="fa-solid fa-rotate-left" aria-hidden="true"></i>Reset to defaults</button>
  </div>
</form>
<?php require __DIR__ . '/includes/foot.php';
