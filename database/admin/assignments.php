<?php

declare(strict_types=1);

/**
 * Assignment desk: stories assigned to reporters, contributors and editors (src/Collab/Assignments.php).
 * Everyone sees the stories they work on; people with the "assign" right see the whole desk and create new
 * assignments (a draft with a working headline, credited to the assigned reporter).
 */

require __DIR__ . '/includes/guard.php';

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
$total = Assignments::count($scope, $filter, $me);
$pg = paginate($total, 30, [30, 60, 100]);
$rows = Assignments::list($scope, $filter, $me, $pg['per_page'], $pg['offset']);
$staff = Assignments::staff();
$flash = $_SESSION['_admin_flash'] ?? null;
unset($_SESSION['_admin_flash']);
$q = static fn (array $over): string => 'assignments.php?' . http_build_query(array_filter(array_merge(['scope' => $scope, 'f' => $filter], $over), static fn ($v): bool => $v !== ''));

$adminTitle = 'Assignments';
$adminActive = 'assignments';
require __DIR__ . '/includes/head.php';
?>
<div class="page-head">
  <div><h1>Assignments</h1><p><?= $scope === 'all' ? 'The whole desk' : 'Stories you work on' ?> · <?= number_format($total) ?> shown</p></div>
  <?php if ($canAssign): ?><a class="btn" href="#newAssign"><i class="fa-solid fa-plus" aria-hidden="true"></i>New assignment</a><?php endif; ?>
</div>
<?php if ($flash !== null): ?><div class="alert alert-success" role="status"><?= e((string) $flash) ?></div><?php endif; ?>
<?php if ($errors !== []): ?><div class="alert alert-danger" role="alert"><strong>Please fix:</strong><ul style="margin:8px 0 0 20px"><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div><?php endif; ?>

<div class="panel">
  <div class="panel-head list-filters">
    <nav class="tabs" aria-label="Filter">
      <?php if ($canAssign): ?>
      <a href="<?= e($q(['scope' => 'mine'])) ?>"<?= $scope === 'mine' ? ' aria-current="page" class="on"' : '' ?>>Mine</a>
      <a href="<?= e($q(['scope' => 'all'])) ?>"<?= $scope === 'all' ? ' aria-current="page" class="on"' : '' ?>>Whole desk</a>
      <span aria-hidden="true" class="muted">|</span>
      <?php endif; ?>
      <?php foreach (['open' => 'Open', 'overdue' => 'Overdue', '' => 'All'] + CC::ASSIGNMENT_STATUSES as $fk => $fl): ?>
      <a href="<?= e($q(['f' => $fk === '' ? 'any' : $fk])) ?>"<?= $filter === $fk ? ' aria-current="page" class="on"' : '' ?>><?= e($fl) ?></a>
      <?php endforeach; ?>
    </nav>
  </div>
  <div class="panel-body tbl-wrap">
    <?php if ($rows === []): ?>
    <p class="hint">No assignments here.</p>
    <?php else: ?>
    <table>
      <thead><tr><th scope="col">Story</th><th scope="col">Reporter</th><th scope="col">Editor</th><th scope="col">Priority</th><th scope="col">Deadline</th><th scope="col">Status</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r): $dl = $r['deadline'] ? (int) strtotime((string) $r['deadline']) : 0; $late = $dl && $dl < time() && $r['status'] !== 'published'; ?>
        <tr>
          <td><a href="article-edit.php?id=<?= (int) $r['article_id'] ?>"><b><?= e((string) $r['title']) ?></b></a><br><small class="muted"><?= e(App\Workflow::STATUSES[(string) $r['article_status']] ?? '') ?> · v<?= (int) $r['version'] ?><?= (int) $r['team_n'] ? ' · team ' . (int) $r['team_n'] : '' ?><?= (int) $r['open_comments'] ? ' · ' . (int) $r['open_comments'] . ' open comment' . ((int) $r['open_comments'] === 1 ? '' : 's') : '' ?></small></td>
          <td><?= e((string) ($r['reporter_name'] ?? '—')) ?></td>
          <td><?= e((string) ($r['editor_name'] ?? 'Any')) ?></td>
          <td><span class="pri-<?= e((string) $r['priority']) ?>"><?= e(CC::PRIORITIES[(string) $r['priority']] ?? '') ?></span></td>
          <td><?= $dl ? '<time datetime="' . e(date('c', $dl)) . '"' . ($late ? ' class="pri-urgent"' : '') . '>' . e(date('M j, H:i', $dl)) . ($late ? ' · overdue' : '') . '</time>' : '—' ?></td>
          <td><span class="pill as-<?= e((string) $r['status']) ?>"><?= e(CC::ASSIGNMENT_STATUSES[(string) $r['status']] ?? '') ?></span></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?= pager($pg['page'], $pg['pages'], static fn (int $p): string => $q(['page' => (string) $p])) ?>
    <?php endif; ?>
  </div>
</div>

<?php if ($canAssign): $in = (array) ($_POST['assign'] ?? []); ?>
<form method="post" class="panel" id="newAssign" style="margin-top:var(--sp-6);max-width:860px" aria-labelledby="naH">
  <div class="panel-head"><h2 class="panel-title" id="naH"><i class="fa-solid fa-clipboard-list" aria-hidden="true"></i>New assignment</h2></div>
  <div class="panel-body">
    <?= csrf_field() ?>
    <div class="field"><label for="na-title">Working headline <span class="req" aria-hidden="true">*</span></label><input id="na-title" name="title" maxlength="255" required value="<?= e((string) ($_POST['title'] ?? '')) ?>"></div>
    <div class="row as-row">
      <div class="field"><label for="na-cat">Section <span class="req" aria-hidden="true">*</span></label><select id="na-cat" name="category_id" required><option value="">Choose…</option><?php foreach (Categories::all() as $c): ?><option value="<?= (int) $c['id'] ?>"<?= (int) ($_POST['category_id'] ?? 0) === (int) $c['id'] ? ' selected' : '' ?>><?= e((string) $c['name']) ?></option><?php endforeach; ?></select></div>
      <div class="field"><label for="na-rep">Reporter <span class="req" aria-hidden="true">*</span></label><select id="na-rep" name="assign[reporter_id]" required><option value="">Choose…</option><?php foreach ($staff as $u): ?><option value="<?= (int) $u['id'] ?>"<?= (int) ($in['reporter_id'] ?? 0) === (int) $u['id'] ? ' selected' : '' ?>><?= e($u['name']) ?> (<?= e($u['role']) ?>)</option><?php endforeach; ?></select></div>
      <div class="field"><label for="na-ed">Editor</label><select id="na-ed" name="assign[editor_id]"><option value="0">Any editor</option><?php foreach ($staff as $u): if (!in_array($u['role'], ['admin', 'editor'], true)) { continue; } ?><option value="<?= (int) $u['id'] ?>"<?= (int) ($in['editor_id'] ?? 0) === (int) $u['id'] ? ' selected' : '' ?>><?= e($u['name']) ?></option><?php endforeach; ?></select></div>
    </div>
    <fieldset class="field as-team"><legend>Team <small>(access to the story, no public credit)</small></legend>
      <input type="search" class="as-filter" placeholder="Filter people" aria-label="Filter people">
      <div class="as-people">
        <?php foreach ($staff as $u): ?>
        <div class="as-person" data-name="<?= e(mb_strtolower($u['name'])) ?>"><span class="as-pn"><?= e($u['name']) ?></span>
          <label class="check"><input type="checkbox" name="assign[contributors][]" value="<?= (int) $u['id'] ?>"<?= in_array((string) $u['id'], (array) ($in['contributors'] ?? []), true) ? ' checked' : '' ?>> Contributor</label>
          <label class="check"><input type="checkbox" name="assign[reviewers][]" value="<?= (int) $u['id'] ?>"<?= in_array((string) $u['id'], (array) ($in['reviewers'] ?? []), true) ? ' checked' : '' ?>> Reviewer</label></div>
        <?php endforeach; ?>
      </div>
    </fieldset>
    <div class="row as-row">
      <div class="field"><label for="na-pri">Priority</label><select id="na-pri" name="assign[priority]"><?php foreach (CC::PRIORITIES as $pk => $pl): ?><option value="<?= e($pk) ?>"<?= ($in['priority'] ?? 'normal') === $pk ? ' selected' : '' ?>><?= e($pl) ?></option><?php endforeach; ?></select></div>
      <div class="field"><label for="na-dl">Deadline</label><input id="na-dl" type="datetime-local" step="60" name="assign[deadline]" value="<?= e((string) ($in['deadline'] ?? '')) ?>"></div>
    </div>
    <div class="field"><label for="na-ins">Internal instructions</label><textarea id="na-ins" name="assign[instructions]" rows="4" maxlength="4000"><?= e((string) ($in['instructions'] ?? '')) ?></textarea></div>
    <button class="btn" type="submit"><i class="fa-solid fa-paper-plane" aria-hidden="true"></i>Create and notify</button>
    <p class="hint">Creates a draft credited to the reporter. Nothing is published.</p>
  </div>
</form>
<script>
document.querySelectorAll('.as-filter').forEach(function(inp){ inp.addEventListener('input', function(){ var q = inp.value.trim().toLowerCase(); inp.parentNode.querySelectorAll('.as-person').forEach(function(p){ p.hidden = q !== '' && p.getAttribute('data-name').indexOf(q) === -1; }); }); });
</script>
<?php endif; ?>
<?php require __DIR__ . '/includes/foot.php';
