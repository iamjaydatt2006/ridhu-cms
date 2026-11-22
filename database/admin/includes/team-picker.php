<?php

declare(strict_types=1);

defined('APP_ROOT') || exit;   // a page fragment: only included by admin pages (after includes/guard.php)

/**
 * The story team picker (Assignments page and the editor's "Assignment & team" box): who may work on the story as a
 * contributor or reviewer. Being on the team gives access to the story in the CMS; it never adds a public credit
 * (bylines are chosen separately in "Credits").
 *
 * Posts assign[contributors][] and assign[reviewers][] (validated by App\Collab\Assignments::fromPost). A person is
 * a contributor or a reviewer, not both (the script unchecks the other box; the server keeps "contributor").
 * Editorial teams are a shortcut: "Add team" checks every active member of the team as a contributor.
 * Without JavaScript the full list of checkboxes still works.
 *
 * @param list<array{id:int,name:string,role:string,designation?:string}> $staff
 * @param array<int,string> $teamRole user id => contributor | reviewer
 */
function team_picker(string $id, array $staff, array $teamRole): string
{
    $teams = [];
    $members = [];
    try {
        $teams = array_values(array_filter(App\EditorialTeams::all(true), static fn (array $t): bool => $t['members'] > 0));
        foreach (App\Database::select("SELECT m.team_id, m.user_id FROM editorial_team_members m JOIN editorial_teams t ON t.id = m.team_id JOIN users u ON u.id = m.user_id
                                        WHERE t.status = 'active' AND u.status = 'active'") as $r) {
            $members[(int) $r['team_id']][] = (int) $r['user_id'];
        }
    } catch (\Throwable) {
        $teams = [];                                   // editorial teams not installed yet: the people list still works
    }
    $roleLabel = ['admin' => 'Administrator', 'editor' => 'Editor', 'reporter' => 'Reporter', 'author' => 'Author'];
    $nC = count(array_filter($teamRole, static fn ($r) => $r === 'contributor'));
    $nR = count(array_filter($teamRole, static fn ($r) => $r === 'reviewer'));
    ob_start(); ?>
<fieldset class="tp" id="<?= e($id) ?>" data-team-picker aria-describedby="<?= e($id) ?>-help">
  <legend>Team <small>access to the story, no public credit</small></legend>
  <p class="hint" id="<?= e($id) ?>-help">Contributors can edit the story; reviewers can read and comment. Bylines are set separately under Credits.</p>
  <div class="tp-tools">
    <label class="search-field tp-search"><span class="sr-only">Filter people and teams</span><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
      <input type="search" data-tp-filter placeholder="Filter people and teams" autocomplete="off"></label>
    <p class="tp-count" data-tp-count aria-live="polite"><?= $nC + $nR === 0 ? 'Nobody selected' : ($nC + $nR) . ' selected · ' . $nC . ' contributor' . ($nC === 1 ? '' : 's') . ', ' . $nR . ' reviewer' . ($nR === 1 ? '' : 's') ?></p>
  </div>
  <?php if ($teams !== []): ?>
  <div class="tp-teams">
    <label class="sr-only" for="<?= e($id) ?>-team">Add a whole editorial team as contributors</label>
    <select id="<?= e($id) ?>-team" data-tp-team-select>
      <option value="">Add a whole team as contributors…</option>
      <?php foreach ($teams as $t): ?><option value="<?= e(implode(',', $members[$t['id']] ?? [])) ?>"><?= e($t['name']) ?> (<?= (int) $t['members'] ?> <?= (int) $t['members'] === 1 ? 'person' : 'people' ?>)</option><?php endforeach; ?>
    </select>
    <button type="button" class="btn ghost" data-tp-team-add><i class="fa-solid fa-user-plus" aria-hidden="true"></i>Add team</button>
  </div>
  <?php endif; ?>
  <div class="tp-list" role="group" aria-label="People">
    <div class="tp-head" aria-hidden="true"><span>Person</span><span>Contributor</span><span>Reviewer</span></div>
    <?php foreach ($staff as $u): $uid = (int) $u['id']; $r = $teamRole[$uid] ?? ''; $nm = (string) $u['name'];
        $sub = trim(($roleLabel[$u['role']] ?? ucfirst((string) $u['role'])) . (($u['designation'] ?? '') !== '' ? ' · ' . $u['designation'] : '')); ?>
    <div class="tp-row<?= $r !== '' ? ' is-on' : '' ?>" data-tp-row data-id="<?= $uid ?>" data-name="<?= e(mb_strtolower($nm . ' ' . $u['role'] . ' ' . ($u['designation'] ?? '') . ' ' . ($u['username'] ?? ''))) ?>">
      <span class="tp-who"><span class="tp-n" id="<?= e($id) ?>-n<?= $uid ?>"><?= e($nm) ?></span><small><?= e($sub) ?></small></span>
      <label class="tp-ck"><input type="checkbox" name="assign[contributors][]" value="<?= $uid ?>"<?= $r === 'contributor' ? ' checked' : '' ?> aria-describedby="<?= e($id) ?>-n<?= $uid ?>" data-tp-role="contributor"><span>Contributor</span></label>
      <label class="tp-ck"><input type="checkbox" name="assign[reviewers][]" value="<?= $uid ?>"<?= $r === 'reviewer' ? ' checked' : '' ?> aria-describedby="<?= e($id) ?>-n<?= $uid ?>" data-tp-role="reviewer"><span>Reviewer</span></label>
    </div>
    <?php endforeach; ?>
    <p class="tp-empty" data-tp-empty hidden>No people match this filter.</p>
    <?php if ($staff === []): ?><p class="tp-empty">No active newsroom accounts. Add people under People &amp; Reporters.</p><?php endif; ?>
  </div>
</fieldset>
<?php
    static $js = false;
    if (!$js) {
        $js = true;
        echo '<script src="team-picker.js?v=' . (int) @filemtime(dirname(__DIR__) . '/team-picker.js') . '" defer></script>';
    }
    return (string) ob_get_clean();
}
