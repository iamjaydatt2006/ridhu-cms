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
    redirect(base_url('admin/reporters.php') . ($_GET !== [] ? '?' . http_build_query($_GET) : ''));
}

$q      = trim(mb_substr((string) ($_GET['q'] ?? ''), 0, 100));
$fRole   = (string) ($_GET['role'] ?? '');
$fRole   = in_array($fRole, ['admin', 'editor', 'reporter', 'author'], true) ? $fRole : '';
$totalU = Users::count($q, $fRole);
$pg     = paginate($totalU, 20, [10, 20, 50, 100]);
$users  = Users::page($pg['per_page'], $pg['offset'], $q, $fRole);
$bulk   = bulk_resource('users');
$bulkStates = bulk_states($bulk, array_values(array_filter(array_map(static fn ($u) => (int) $u['id'], $users), static fn (int $i): bool => $i !== (int) Auth::id())));   // never your own account

$flash = $_SESSION['_admin_flash'] ?? null;
unset($_SESSION['_admin_flash']);

$adminTitle  = 'People & Reporters';
$adminActive = $fRole === 'author' ? 'authors' : 'reporters';
require __DIR__ . '/includes/head.php';
?>
<div class="page-head">
  <div><h1>People &amp; Reporters</h1><p><?= number_format($totalU) ?> user<?= $totalU === 1 ? '' : 's' ?><?= $q !== '' || $fRole !== '' ? ' matching filters' : '' ?></p></div>
  <a class="btn" href="reporter-edit.php"><i class="fa-solid fa-user-plus" aria-hidden="true"></i>Add User</a>
</div>

<?php if ($flash !== null): ?>
<div class="alert alert-success"><?= e((string) $flash) ?></div>
<?php endif; ?>

<?= bulk_toolbar($bulk, ['q' => $q, 'role' => $fRole], $totalU) ?>

<div class="panel">
  <div class="panel-head list-filters">
    <form method="get" action="reporters.php" class="filter-row" role="search">
      <label class="search-field"><span class="sr-only">Search people</span><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
        <input type="search" name="q" value="<?= e($q) ?>" placeholder="Name, email or username" autocomplete="off"></label>
      <label class="sr-only" for="fRole">Role</label>
      <select id="fRole" name="role" data-autosubmit-field>
        <option value="">All roles</option>
        <?php foreach (['admin' => 'Admin', 'editor' => 'Editor', 'reporter' => 'Reporter', 'author' => 'Author'] as $rv => $rl): ?>
        <option value="<?= $rv ?>"<?= $fRole === $rv ? ' selected' : '' ?>><?= $rl ?></option>
        <?php endforeach; ?>
      </select>
      <?php if ($pg['per_page'] !== 20): ?><input type="hidden" name="per_page" value="<?= $pg['per_page'] ?>"><?php endif; ?>
      <button type="submit" class="btn ghost sm"><i class="fa-solid fa-filter" aria-hidden="true"></i>Filter</button>
      <?php if ($q !== '' || $fRole !== ''): ?><a class="btn ghost sm" href="reporters.php"><i class="fa-solid fa-xmark" aria-hidden="true"></i>Clear</a><?php endif; ?>
    </form>
  </div>
  <div class="panel-body tbl-wrap">
    <table class="tbl-cards" aria-label="People and reporters">
      <thead><tr><?php if ($bulk !== null): ?><th scope="col" class="bulk-cell"><?= bulk_check_all('Select every person on this page') ?></th><?php endif; ?><th scope="col">Name</th><th scope="col">Role</th><th scope="col">Published</th><th scope="col">Status</th><th scope="col">Action</th></tr></thead>
      <tbody>
      <?php if ($users === []): ?>
        <tr><td colspan="<?= $bulk !== null ? 6 : 5 ?>" class="tbl-empty">No people match these filters.</td></tr>
      <?php endif; ?>
      <?php foreach ($users as $u): ?>
        <tr>
          <?php $av = avatar_url((string) ($u['avatar'] ?? '')); $ini = mb_strtoupper(mb_substr((string) $u['name'], 0, 1)); ?>
          <?php if ($bulk !== null): ?><td class="bulk-cell"><?= bulk_check($bulk, (int) $u['id'], $bulkStates, (string) $u['name']) ?></td><?php endif; ?>
          <td class="cell-main">
            <div class="u-cell">
              <span class="u-av"><?php if ($av !== ''): ?><img src="<?= e($av) ?>" alt="" loading="lazy"><?php else: ?><?= e($ini) ?><?php endif; ?></span>
              <div class="u-meta"><div class="t-title"><a href="author-view.php?id=<?= (int) $u['id'] ?>"><?= e($u['name']) ?></a></div><div class="u-sub"><span><?= e($u['email']) ?></span> <span>@<?= e($u['username']) ?></span></div></div>
            </div>
          </td>
          <td><span class="pill"><?= e(ucfirst((string) $u['role'])) ?></span></td>
          <td><?= (int) $u['article_count'] ?></td>
          <td><?= $u['status'] === 'active' ? '<span class="pill p-pub">Active</span>' : '<span class="pill p-draft">Suspended</span>' ?></td>
          <td><div class="row-act">
            <a title="View details" aria-label="View details" href="author-view.php?id=<?= (int) $u['id'] ?>"><i class="fa-solid fa-eye" aria-hidden="true"></i></a>
            <a title="Edit" aria-label="Edit" href="reporter-edit.php?id=<?= (int) $u['id'] ?>"><i class="fa-solid fa-pen" aria-hidden="true"></i></a>
            <?php if ((int) $u['id'] !== Auth::id()): ?>
            <form method="post" style="display:inline" data-confirm="<?= $u['status'] === 'active' ? 'Suspend ' . e($u['name']) . '? They will not be able to sign in.' : 'Activate ' . e($u['name']) . '?' ?>">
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
<?= admin_pager_bar($pg, 'reporters.php', 'people') ?>
<?php require __DIR__ . '/includes/foot.php';
