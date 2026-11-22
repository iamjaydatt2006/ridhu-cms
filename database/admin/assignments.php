<?php

declare(strict_types=1);

/**
 * Assignment desk: stories assigned to reporters, contributors and editors (src/Collab/Assignments.php).
 * Everyone sees the stories they work on; people with the "assign" right see the whole desk and create new
 * assignments (a draft with a working headline, credited to the assigned reporter). An assignment is edited in the
 * story editor ("Assignment & team"), which this list links to.
 */

require __DIR__ . '/includes/guard.php';
require __DIR__ . '/includes/team-picker.php';

use App\Auth;
use App\Categories;
use App\Collab\Access;
use App\Collab\Assignments;
use App\Collab\Config as CC;

$me = (int) Auth::id();
$canAssign = Access::canAssign();
$errors = [];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_check();
    if (!$canAssign) {
        http_response_code(403);
        exit('You may not create assignments.');
    }
    $title = trim(mb_substr((string) ($_POST['title'] ?? ''), 0, 255));
    $cat = (int) ($_POST['category_id'] ?? 0);
    [$as, $errors] = Assignments::fromPost((array) ($_POST['assign'] ?? []));
    if ($title === '') {
        $errors[] = 'Write a working headline.';
    }
    if ($cat <= 0 || Categories::find($cat) === null) {
        $errors[] = 'Choose a section.';
    }
    if (empty($as['reporter_id'])) {
        $errors[] = 'Choose the reporter who writes the story.';
    }
    if ($errors === []) {
        $pdo = App\Database::pdo();
        $pdo->beginTransaction();
        try {
            $id = Assignments::createStory($title, $cat, (int) $as['reporter_id']);
            App\Workflow::log($id, 'create', 'draft', 'draft', 'Created from the assignment desk');
            Assignments::save($id, $as + ['status' => 'assigned']);
            App\Collab\Save::created($id);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        $_SESSION['_admin_flash'] = 'Assignment created and the team notified.';
        redirect(base_url('admin/article-edit.php?id=' . $id));
    }
}

$scope = $canAssign && ($_GET['scope'] ?? '') === 'all' ? 'all' : 'mine';
$filter = (string) ($_GET['f'] ?? 'open');
$filter = $filter === 'any' ? '' : $filter;
$filter = in_array($filter, ['', 'open', 'overdue'], true) || isset(CC::ASSIGNMENT_STATUSES[$filter]) ? $filter : 'open';
$search = trim(mb_substr((string) ($_GET['q'] ?? ''), 0, 100));
$counts = Assignments::counts($scope, $me, $search);
$total = $counts[$filter] ?? 0;
$pg = paginate($total, 20, [10, 20, 50, 100]);
$rows = Assignments::list($scope, $filter, $me, $pg['per_page'], $pg['offset'], $search);
$staff = Assignments::staff();
$flash = $_SESSION['_admin_flash'] ?? null;
unset($_SESSION['_admin_flash']);
$q = static fn (array $over): string => 'assignments.php?' . http_build_query(array_filter(array_merge(['scope' => $scope, 'f' => $filter === '' ? 'any' : $filter, 'q' => $search], $over), static fn ($v): bool => $v !== ''));
$showForm = $canAssign && ($errors !== [] || isset($_GET['new']));

$adminTitle = 'Assignments';
$adminActive = 'assignments';
require __DIR__ . '/includes/head.php';
?>
<div class="page-head">
  <div><h1>Assignments</h1><p><?= $scope === 'all' ? 'Every assignment on the desk' : 'Stories you work on' ?> · <?= number_format($total) ?> <?= $total === 1 ? 'assignment' : 'assignments' ?><?= $search !== '' ? ' matching “' . e($search) . '”' : '' ?></p></div>
  <?php if ($canAssign): ?><a class="btn" href="<?= e($q(['new' => '1'])) ?>#newAssign" data-na-toggle aria-controls="newAssign" aria-expanded="<?= $showForm ? 'true' : 'false' ?>"><i class="fa-solid fa-plus" aria-hidden="true"></i>New assignment</a><?php endif; ?>
</div>
<?php if ($flash !== null): ?><div class="alert alert-success" role="status"><?= e((string) $flash) ?></div><?php endif; ?>

<?php if ($canAssign): $in = (array) ($_POST['assign'] ?? []);
    $teamRole = [];
    foreach ((array) ($in['contributors'] ?? []) as $u) { $teamRole[(int) $u] = 'contributor'; }
    foreach ((array) ($in['reviewers'] ?? []) as $u) { $teamRole[(int) $u] ??= 'reviewer'; } ?>
<form method="post" action="assignments.php" class="panel na" id="newAssign" aria-labelledby="naH"<?= $showForm ? '' : ' hidden' ?>>
  <div class="panel-head"><h2 class="panel-title" id="naH"><i class="fa-solid fa-clipboard-list" aria-hidden="true"></i>New assignment</h2>
    <p>Creates a draft credited to the reporter and notifies everyone you assign. Nothing is published.</p></div>
  <div class="panel-body">
    <?php if ($errors !== []): ?><div class="alert alert-danger" role="alert" tabindex="-1" id="naErr"><strong>Please fix:</strong><ul><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
    <?= csrf_field() ?>
    <div class="fields">
      <div class="field span-all"><label for="na-title">Working headline <span class="req" aria-hidden="true">*</span></label><input id="na-title" name="title" maxlength="255" required value="<?= e((string) ($_POST['title'] ?? '')) ?>" placeholder="What the story is about"></div>
      <div class="field"><label for="na-cat">Section <span class="req" aria-hidden="true">*</span></label><select id="na-cat" name="category_id" required><option value="">Choose…</option><?php foreach (Categories::all() as $c): ?><option value="<?= (int) $c['id'] ?>"<?= (int) ($_POST['category_id'] ?? 0) === (int) $c['id'] ? ' selected' : '' ?>><?= e((string) $c['name']) ?></option><?php endforeach; ?></select></div>
      <div class="field"><label for="na-rep">Reporter <span class="req" aria-hidden="true">*</span></label><select id="na-rep" name="assign[reporter_id]" required><option value="">Choose…</option><?php foreach ($staff as $u): ?><option value="<?= (int) $u['id'] ?>"<?= (int) ($in['reporter_id'] ?? 0) === (int) $u['id'] ? ' selected' : '' ?>><?= e($u['name']) ?> (<?= e($u['role']) ?>)</option><?php endforeach; ?></select></div>
      <div class="field"><label for="na-ed">Editor</label><select id="na-ed" name="assign[editor_id]"><option value="0">Any editor</option><?php foreach ($staff as $u): if (!in_array($u['role'], ['admin', 'editor'], true)) { continue; } ?><option value="<?= (int) $u['id'] ?>"<?= (int) ($in['editor_id'] ?? 0) === (int) $u['id'] ? ' selected' : '' ?>><?= e($u['name']) ?></option><?php endforeach; ?></select></div>
      <div class="field"><label for="na-pri">Priority</label><select id="na-pri" name="assign[priority]"><?php foreach (CC::PRIORITIES as $pk => $pl): ?><option value="<?= e($pk) ?>"<?= ($in['priority'] ?? 'normal') === $pk ? ' selected' : '' ?>><?= e($pl) ?></option><?php endforeach; ?></select></div>
      <div class="field"><label for="na-dl">Deadline <small>(<?= e(date_default_timezone_get()) ?>)</small></label><input id="na-dl" type="datetime-local" step="60" name="assign[deadline]" value="<?= e((string) ($in['deadline'] ?? '')) ?>"></div>
    </div>
    <div class="na-split">
      <?= team_picker('na-team', $staff, $teamRole) ?>
      <div class="field na-ins"><label for="na-ins">Internal instructions <small>(only the team sees them)</small></label><textarea id="na-ins" name="assign[instructions]" rows="8" maxlength="4000" placeholder="Angle, sources to call, length, photos needed…"><?= e((string) ($in['instructions'] ?? '')) ?></textarea></div>
    </div>
    <div class="na-act">
      <button class="btn" type="submit"><i class="fa-solid fa-paper-plane" aria-hidden="true"></i>Create and notify</button>
      <a class="btn ghost" href="<?= e($q([])) ?>" data-na-cancel>Cancel</a>
    </div>
  </div>
</form>
<?php endif; ?>

<section class="panel as-list" aria-labelledby="asListH">
  <h2 class="sr-only" id="asListH">Assignment list</h2>
  <div class="panel-head as-filters">
    <?php if ($canAssign): ?>
    <nav class="seg" aria-label="Whose assignments">
      <a href="<?= e($q(['scope' => 'mine', 'page' => ''])) ?>"<?= $scope === 'mine' ? ' aria-current="page"' : '' ?>>Mine</a>
      <a href="<?= e($q(['scope' => 'all', 'page' => ''])) ?>"<?= $scope === 'all' ? ' aria-current="page"' : '' ?>>Whole desk</a>
    </nav>
    <?php endif; ?>
    <form method="get" action="assignments.php" class="as-search" role="search">
      <input type="hidden" name="scope" value="<?= e($scope) ?>"><input type="hidden" name="f" value="<?= e($filter === '' ? 'any' : $filter) ?>">
      <label class="search-field"><span class="sr-only">Search assignments</span><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
        <input type="search" name="q" value="<?= e($search) ?>" placeholder="Search headline, reporter or editor" maxlength="100"></label>
      <button class="btn ghost" type="submit">Search</button>
      <?php if ($search !== ''): ?><a class="btn ghost" href="<?= e($q(['q' => '', 'page' => ''])) ?>">Clear</a><?php endif; ?>
    </form>
  </div>
  <nav class="tabs as-tabs" aria-label="Filter by status">
    <?php foreach (['open' => 'Open', 'overdue' => 'Overdue', '' => 'All'] + CC::ASSIGNMENT_STATUSES as $fk => $fl): ?>
    <a href="<?= e($q(['f' => $fk === '' ? 'any' : $fk, 'page' => ''])) ?>"<?= $filter === $fk ? ' aria-current="page"' : '' ?>><?= e($fl) ?> <span class="count"><?= number_format($counts[$fk] ?? 0) ?></span></a>
    <?php endforeach; ?>
  </nav>
  <div class="panel-body tbl-wrap">
    <?php if ($rows === []): ?>
    <div class="empty"><i class="fa-solid fa-clipboard-list" aria-hidden="true"></i>
      <p><?= $search !== '' ? 'No assignments match “' . e($search) . '”.' : ($filter === 'overdue' ? 'Nothing is overdue.' : ($scope === 'mine' ? 'No assignments for you here.' : 'No assignments here.')) ?></p>
      <?php if ($canAssign && $search === ''): ?><a class="btn ghost sm" href="<?= e($q(['new' => '1'])) ?>#newAssign" data-na-toggle aria-controls="newAssign">Create an assignment</a><?php endif; ?></div>
    <?php else: ?>
    <table class="as-table tbl-cards">
      <thead><tr><th scope="col">Story</th><th scope="col">Reporter</th><th scope="col">Editor</th><th scope="col">Priority</th><th scope="col">Deadline</th><th scope="col">Status</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r): $dl = $r['deadline'] ? (int) strtotime((string) $r['deadline']) : 0; $late = $dl && $dl < time() && $r['status'] !== 'published'; $aid = (int) $r['article_id']; ?>
        <tr>
          <td class="t-title"><a href="article-edit.php?id=<?= $aid ?>"><b><?= e((string) $r['title']) ?></b></a><br><small class="muted"><?= e(App\Workflow::STATUSES[(string) $r['article_status']] ?? '') ?> · v<?= (int) $r['version'] ?><?= (int) $r['team_n'] ? ' · team ' . (int) $r['team_n'] : '' ?><?= (int) $r['open_comments'] ? ' · ' . (int) $r['open_comments'] . ' open comment' . ((int) $r['open_comments'] === 1 ? '' : 's') : '' ?></small></td>
          <td><?= e((string) ($r['reporter_name'] ?? '—')) ?></td>
          <td><?= e((string) ($r['editor_name'] ?? 'Any')) ?></td>
          <td><span class="pri-<?= e((string) $r['priority']) ?>"><?= e(CC::PRIORITIES[(string) $r['priority']] ?? '') ?></span></td>
          <td><?= $dl ? '<time datetime="' . e(date('c', $dl)) . '"' . ($late ? ' class="pri-urgent"' : '') . '>' . e(date('M j, H:i', $dl)) . ($late ? ' · overdue' : '') . '</time>' : '—' ?></td>
          <td><span class="pill as-<?= e((string) $r['status']) ?>"><?= e(CC::ASSIGNMENT_STATUSES[(string) $r['status']] ?? '') ?></span></td>
          <td class="row-act"><a class="btn ghost sm" href="article-edit.php?id=<?= $aid ?>#sec-assign" aria-label="<?= e(($canAssign ? 'Edit the assignment of ' : 'Open ') . $r['title']) ?>"><?= $canAssign ? 'Edit' : 'Open' ?></a></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
  </div>
  <?= admin_pager_bar($pg, 'assignments.php', 'assignments', [10, 20, 50, 100]) ?>
</section>
<?php if ($canAssign): ?>
<script>
(function () {
  var form = document.getElementById('newAssign');
  if (!form) return;
  var toggles = document.querySelectorAll('[data-na-toggle]');
  function show(open) {
    form.hidden = !open;
    toggles.forEach(function (t) { t.setAttribute('aria-expanded', open ? 'true' : 'false'); });
    if (open) { form.scrollIntoView({ block: 'start' }); var f = document.getElementById('na-title'); if (f) f.focus({ preventScroll: true }); }
  }
  toggles.forEach(function (t) { t.addEventListener('click', function (e) { e.preventDefault(); show(form.hidden); }); });
  var c = form.querySelector('[data-na-cancel]');
  if (c) c.addEventListener('click', function (e) { e.preventDefault(); show(false); if (toggles[0]) toggles[0].focus(); });
  var err = document.getElementById('naErr'); if (err) err.focus();
})();
</script>
<?php endif; ?>
<?php require __DIR__ . '/includes/foot.php';
