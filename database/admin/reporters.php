<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Users;

// People management is admin-only.
Auth::requireRole('admin');

// Suspend / activate toggle.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (($_POST['action'] ?? '') === 'toggle') {
        $id = (int) ($_POST['id'] ?? 0);
        $to = ($_POST['to'] ?? '') === 'suspended' ? 'suspended' : 'active';
        if ($id > 0 && $id !== Auth::id() && ($u = Users::find($id)) !== null) {
            Users::update($id, [
                'name' => $u['name'], 'email' => $u['email'], 'username' => $u['username'],
                'role' => $u['role'], 'designation' => $u['designation'], 'status' => $to,
            ]);
        }
        $_SESSION['_admin_flash'] = 'User status updated.';
    }
    redirect(base_url('admin/reporters.php'));
}

$all     = Users::all();
$totalU  = count($all);
$perPage = 15;
$pages   = max(1, (int) ceil($totalU / $perPage));
$page    = min(max(1, (int) ($_GET['page'] ?? 1)), $pages);
$users   = array_slice($all, ($page - 1) * $perPage, $perPage);

$flash = $_SESSION['_admin_flash'] ?? null;
unset($_SESSION['_admin_flash']);

$adminTitle  = 'People & Reporters';
$adminActive = 'reporters';
require __DIR__ . '/includes/head.php';
?>
<div class="page-head">
  <div><h1>People &amp; Reporters</h1><p><?= $totalU ?> user<?= $totalU === 1 ? '' : 's' ?></p></div>
  <a class="btn" href="reporter-edit.php"><i class="fa-solid fa-user-plus" aria-hidden="true"></i>Add User</a>
</div>

<?php if ($flash !== null): ?>
<div class="alert alert-success"><?= e((string) $flash) ?></div>
<?php endif; ?>

<div class="panel">
  <div class="panel-body tbl-wrap">
    <table>
      <thead><tr><th scope="col">Name</th><th scope="col">Role</th><th scope="col">Articles</th><th scope="col">Status</th><th scope="col">Action</th></tr></thead>
      <tbody>
      <?php foreach ($users as $u): ?>
        <tr>
          <?php $av = trim((string) ($u['avatar'] ?? '')); $ini = mb_strtoupper(mb_substr((string) $u['name'], 0, 1)); ?>
          <td>
            <div style="display:flex;align-items:center;gap:12px">
              <span style="width:40px;height:40px;border-radius:50%;overflow:hidden;flex:0 0 auto;display:grid;place-items:center;background:var(--brand);color:#fff;font-weight:700;font-size:var(--fs-base)">
                <?php if ($av !== ''): ?><img src="<?= e($av) ?>" alt="<?= e($u['name']) ?>" title="<?= e($u['name']) ?>" loading="lazy" style="width:100%;height:100%;object-fit:cover"><?php else: ?><?= e($ini) ?><?php endif; ?>
              </span>
              <div><div class="t-title"><?= e($u['name']) ?></div><div style="font-size:var(--fs-xs);color:var(--muted)"><?= e($u['email']) ?> &middot; @<?= e($u['username']) ?></div></div>
            </div>
          </td>
          <td><span class="pill"><?= e(ucfirst((string) $u['role'])) ?></span></td>
          <td><?= (int) $u['article_count'] ?></td>
          <td><?= $u['status'] === 'active' ? '<span class="pill p-pub">Active</span>' : '<span class="pill p-draft">Suspended</span>' ?></td>
          <td><div class="row-act">
            <a title="View details" aria-label="View details" href="author-view.php?id=<?= (int) $u['id'] ?>"><i class="fa-solid fa-eye" aria-hidden="true"></i></a>
            <a title="Edit" aria-label="Edit" href="reporter-edit.php?id=<?= (int) $u['id'] ?>"><i class="fa-solid fa-pen" aria-hidden="true"></i></a>
            <?php if ((int) $u['id'] !== Auth::id()): ?>
            <form method="post" style="display:inline">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="toggle">
              <input type="hidden" name="id" value="<?= (int) $u['id'] ?>">
              <input type="hidden" name="to" value="<?= $u['status'] === 'active' ? 'suspended' : 'active' ?>">
              <button type="submit" title="<?= $u['status'] === 'active' ? 'Suspend' : 'Activate' ?>" aria-label="<?= $u['status'] === 'active' ? 'Suspend' : 'Activate' ?>" style="color:<?= $u['status'] === 'active' ? 'var(--muted)' : 'var(--success)' ?>"><i class="fa-solid <?= $u['status'] === 'active' ? 'fa-user-slash' : 'fa-user-check' ?>" aria-hidden="true"></i></button>
            </form>
            <?php endif; ?>
          </div></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?= admin_pager($page, $pages, 'reporters.php') ?>
<?php require __DIR__ . '/includes/foot.php';
