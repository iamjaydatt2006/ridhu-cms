<?php

declare(strict_types=1);

/**
 * Editorial teams (desks, bureaus) for live blogs: list, create, edit, deactivate / reactivate. Editors and
 * administrators. A team is not an author and not an account role: members of a team linked to a live blog can write
 * its updates (App\EditorialTeams).
 */
require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Database;
use App\EditorialTeams;

Auth::requirePermission('live');
if (Auth::isContributor() || !Auth::can('live_publish')) {
    App\ErrorPages::send(403, ['admin' => true, 'message' => 'Editorial teams are managed by editors and administrators.']);
}

$errors = [];
$editId = ctype_digit((string) ($_GET['edit'] ?? '')) ? (int) $_GET['edit'] : 0;
$new = isset($_GET['new']);
$form = ['name' => '', 'description' => '', 'status' => 'active', 'members' => []];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_check();
    $act = (string) ($_POST['action'] ?? '');
    $tid = ctype_digit((string) ($_POST['id'] ?? '')) ? (int) $_POST['id'] : 0;
    if ($act === 'save') {
        $form = ['name' => (string) ($_POST['name'] ?? ''), 'description' => (string) ($_POST['description'] ?? ''),
                 'status' => (string) ($_POST['status'] ?? 'active'), 'members' => array_values(array_filter((array) ($_POST['members'] ?? []), 'is_scalar'))];
        $r = EditorialTeams::save($tid, $form, (int) Auth::id());
        if ($r['ok']) {
            App\SeoLog::add('info', 'teams', ($tid > 0 ? 'Editorial team updated: ' : 'Editorial team created: ') . trim((string) $form['name']), ['by' => Auth::id()]);
            $_SESSION['_admin_flash'] = $tid > 0 ? 'Team saved.' : 'Team created.';
            redirect(base_url('admin/editorial-teams.php'));
        }
        $errors = $r['errors'];
        $editId = $tid;
        $new = $tid === 0;
    } elseif (in_array($act, ['deactivate', 'activate'], true) && $tid > 0 && EditorialTeams::find($tid) !== null) {
        EditorialTeams::setStatus($tid, $act === 'deactivate' ? 'inactive' : 'active');
        $_SESSION['_admin_flash'] = $act === 'deactivate' ? 'Team deactivated: it can no longer be added to live blogs; live blogs that have it keep it.' : 'Team reactivated.';
        redirect(base_url('admin/editorial-teams.php'));
    }
}
if ($editId > 0 && $errors === []) {
    $t = EditorialTeams::find($editId);
    if ($t === null) {
        http_response_code(404);
        $editId = 0;
        $errors[] = 'That team does not exist.';
    } else {
        $form = ['name' => (string) $t['name'], 'description' => (string) ($t['description'] ?? ''), 'status' => (string) $t['status'], 'members' => EditorialTeams::members($editId)];
    }
}
$flash = $_SESSION['_admin_flash'] ?? null;
unset($_SESSION['_admin_flash']);
$q = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 80);
$teams = EditorialTeams::all(false, $q);
$staff = Database::select("SELECT id, name, role, status FROM users WHERE role <> 'subscriber' ORDER BY status = 'suspended', name");
$memberNames = [];
foreach (Database::select('SELECT m.team_id, u.name FROM editorial_team_members m JOIN users u ON u.id = m.user_id ORDER BY u.name') as $m) { $memberNames[(int) $m['team_id']][] = (string) $m['name']; }

$adminTitle  = 'Editorial teams';
$adminActive = 'live-teams';
require __DIR__ . '/includes/head.php';
?>
<div class="page-head">
  <div><h1>Editorial teams</h1><p>Desks and bureaus that cover live blogs. Members can write updates on the live blogs of their teams.</p></div>
  <div class="page-actions">
    <a class="btn ghost" href="live-blogs.php"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i>Live blogs</a>
    <?php if (!$new && $editId === 0): ?><a class="btn" href="editorial-teams.php?new=1"><i class="fa-solid fa-plus" aria-hidden="true"></i>New team</a><?php endif; ?>
  </div>
</div>
<?php if ($flash): ?><div class="alert alert-success" role="status"><?= e((string) $flash) ?></div><?php endif; ?>
<?php if ($errors !== []): ?><div class="alert alert-danger" role="alert"><ul class="plain-list"><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div><?php endif; ?>

<?php if ($new || $editId > 0): ?>
<form method="post" action="editorial-teams.php" class="panel et-form">
  <?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= (int) $editId ?>">
  <div class="panel-head"><h2 class="panel-title"><?= $editId > 0 ? 'Edit team' : 'New team' ?></h2></div>
  <div class="panel-body form-stack">
    <div class="field"><label class="f-label-above" for="et-name">Name <span class="req" aria-hidden="true">*</span></label><input id="et-name" name="name" required maxlength="80" value="<?= e($form['name']) ?>" placeholder="e.g. Business Desk"></div>
    <div class="field"><label class="f-label-above" for="et-desc">Description</label><input id="et-desc" name="description" maxlength="255" value="<?= e($form['description']) ?>" placeholder="What the team covers"></div>
    <div class="field"><label class="f-label-above" for="et-members">Members</label>
      <select id="et-members" name="members[]" multiple size="6" class="ms-native" data-multiselect data-ms-placeholder="Search people…" aria-describedby="et-members-h">
        <?php foreach ($staff as $s): ?><option value="<?= (int) $s['id'] ?>"<?= in_array((int) $s['id'], array_map('intval', $form['members']), true) ? ' selected' : '' ?>><?= e((string) $s['name']) ?> (<?= e((string) $s['role']) ?><?= $s['status'] !== 'active' ? ', suspended' : '' ?>)</option><?php endforeach; ?>
      </select>
      <p class="hint" id="et-members-h">Reporters and authors in the team can write and edit updates on its live blogs. Editors and administrators can already work on every live blog.</p></div>
    <fieldset class="field"><legend class="f-label-above">Status</legend>
      <label class="check"><input type="radio" name="status" value="active"<?= $form['status'] !== 'inactive' ? ' checked' : '' ?>> Active: can be chosen for live blogs</label>
      <label class="check"><input type="radio" name="status" value="inactive"<?= $form['status'] === 'inactive' ? ' checked' : '' ?>> Inactive: kept on the live blogs that have it, cannot be added to others</label>
    </fieldset>
    <div class="form-actions"><button class="btn" type="submit"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save team</button> <a class="btn ghost" href="editorial-teams.php">Cancel</a></div>
  </div>
</form>
<?php endif; ?>

<section class="panel" aria-labelledby="et-list-h">
  <div class="panel-head"><h2 class="panel-title" id="et-list-h">Teams (<?= count($teams) ?>)</h2>
    <form method="get" action="editorial-teams.php" role="search" class="et-search"><label class="sr-only" for="et-q">Search teams</label><input id="et-q" type="search" name="q" value="<?= e($q) ?>" placeholder="Search teams"><button class="btn sm ghost" type="submit">Search</button></form></div>
  <?php if ($teams === []): ?>
  <div class="empty"><p><?= $q !== '' ? 'No team matches “' . e($q) . '”.' : 'No editorial teams yet. Create one for each desk or bureau that covers live blogs.' ?></p><?php if ($q === ''): ?><a class="btn" href="editorial-teams.php?new=1"><i class="fa-solid fa-plus" aria-hidden="true"></i>New team</a><?php endif; ?></div>
  <?php else: ?>
  <div class="tbl-wrap"><table class="tbl-cards" data-nosort aria-labelledby="et-list-h">
    <thead><tr><th scope="col">Team</th><th scope="col">Members</th><th scope="col" class="num">Live blogs</th><th scope="col">Status</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
    <tbody>
    <?php foreach ($teams as $t): ?>
      <tr>
        <td class="cell-main"><a href="editorial-teams.php?edit=<?= $t['id'] ?>"><strong><?= e($t['name']) ?></strong></a><?php if ($t['description'] !== ''): ?><small class="et-sub"><?= e($t['description']) ?></small><?php endif; ?></td>
        <td data-label="Members"><?= $memberNames[$t['id']] ?? [] ? e(implode(', ', array_slice($memberNames[$t['id']], 0, 4)) . (count($memberNames[$t['id']]) > 4 ? ' +' . (count($memberNames[$t['id']]) - 4) : '')) : '<span class="muted">None</span>' ?></td>
        <td data-label="Live blogs" class="num"><?= number_format($t['blogs']) ?></td>
        <td data-label="Status"><?= $t['status'] === 'active' ? '<span class="pill p-pub">Active</span>' : '<span class="pill p-draft">Inactive</span>' ?></td>
        <td><div class="row-act">
          <a href="editorial-teams.php?edit=<?= $t['id'] ?>" title="Edit" aria-label="Edit <?= e($t['name']) ?>"><i class="fa-solid fa-pen" aria-hidden="true"></i></a>
          <form method="post" action="editorial-teams.php"<?= $t['status'] === 'active' ? ' data-confirm="Deactivate ' . e($t['name']) . '? It stays on the live blogs that have it."' : '' ?>><?= csrf_field() ?><input type="hidden" name="id" value="<?= $t['id'] ?>"><input type="hidden" name="action" value="<?= $t['status'] === 'active' ? 'deactivate' : 'activate' ?>">
            <button type="submit" title="<?= $t['status'] === 'active' ? 'Deactivate' : 'Reactivate' ?>" aria-label="<?= ($t['status'] === 'active' ? 'Deactivate ' : 'Reactivate ') . e($t['name']) ?>"><i class="fa-solid <?= $t['status'] === 'active' ? 'fa-toggle-on' : 'fa-toggle-off' ?>" aria-hidden="true"></i></button></form>
        </div></td>
      </tr>
    <?php endforeach; ?>
    </tbody></table></div>
  <?php endif; ?>
</section>
<script src="multiselect.js?v=<?= (int) @filemtime(__DIR__ . '/multiselect.js') ?>" defer></script>
<?php require __DIR__ . '/includes/foot.php';
