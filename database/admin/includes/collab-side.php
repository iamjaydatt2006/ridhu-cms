<?php
declare(strict_types=1);

/**
 * Article editor sidebar: byline & credits (multi-author picker), assignment, story team and contributions.
 * The picker works without JavaScript (hidden authors[] inputs in display order); collab.js adds search,
 * drag-and-drop ordering, keyboard reordering and the primary-author star.
 *
 * @var bool $editing @var int $id @var array $form @var array $credits @var list<array{user_id:int,role:string}> $creditList
 * @var bool $canCredit @var bool $canAssign @var ?array $assign @var array $team @var array $staff @var array $staffById
 */

use App\Collab\Config as CC;

$creditInfo = [];
foreach ($credits as $c) {
    $creditInfo[(int) $c['user_id']] = $c;
}
$missing = array_values(array_filter(array_column($creditList, 'user_id'), static fn (int $u): bool => !isset($staffById[$u]) && !isset($creditInfo[$u])));
$extraNames = App\Collab\Credits::names($missing);
$person = static function (int $uid) use ($staffById, $creditInfo, $extraNames): array {
    $s = $staffById[$uid] ?? null;
    $c = $creditInfo[$uid] ?? null;
    return [
        'name' => (string) ($s['name'] ?? $c['name'] ?? $extraNames[$uid] ?? ('#' . $uid)),
        'avatar' => (string) ($s['avatar'] ?? $c['avatar'] ?? ''),
        'designation' => (string) ($s['designation'] ?? $c['designation'] ?? ''),
        'active' => $s !== null,
    ];
};
$avatar = static function (string $name, string $src, string $cls = 'ap-av'): string {
    return $src !== ''
        ? '<img class="' . $cls . '" src="' . e(base_url(ltrim($src, '/'))) . '" alt="" width="32" height="32" loading="lazy">'
        : '<span class="' . $cls . '" aria-hidden="true">' . e(mb_strtoupper(mb_substr($name, 0, 1))) . '</span>';
};
$publicRoles = CC::publicRoles();
$primary = (int) $form['author_id'];
?>
      <section class="panel ae-sec" id="sec-author" aria-labelledby="h-author">
        <h2 class="panel-title side-title" id="h-author"><i class="fa-solid fa-user-pen" aria-hidden="true"></i>Byline &amp; credits</h2>
        <div class="ap" id="authorPicker" data-can="<?= $canCredit ? '1' : '0' ?>">
          <ol class="ap-list" id="apList" aria-label="Credited people, in byline order">
            <?php foreach ($creditList as $c): $uid = (int) $c['user_id']; $p = $person($uid); $isP = $uid === $primary; ?>
            <li class="ap-chip<?= $isP ? ' is-primary' : '' ?><?= !$p['active'] ? ' is-off' : '' ?>" data-id="<?= $uid ?>" data-name="<?= e($p['name']) ?>"<?= $canCredit ? ' draggable="true"' : '' ?>>
              <?php if ($canCredit): ?><span class="ap-grip" aria-hidden="true"><i class="fa-solid fa-grip-vertical"></i></span><?php endif; ?>
              <?= $avatar($p['name'], $p['avatar']) ?>
              <span class="ap-tx"><b class="ap-name"><?= e($p['name']) ?></b><?php if (!$p['active']): ?><small class="ap-off">Suspended: hidden from readers</small><?php elseif ($p['designation'] !== ''): ?><small><?= e($p['designation']) ?></small><?php endif; ?></span>
              <?php if ($canCredit): ?>
              <label class="sr-only" for="apRole<?= $uid ?>">Role of <?= e($p['name']) ?></label>
              <select class="ap-role" id="apRole<?= $uid ?>" data-role>
                <?php foreach (CC::ROLES as $rk => [$rl]): ?><option value="<?= e($rk) ?>"<?= $c['role'] === $rk ? ' selected' : '' ?>><?= e($rl) ?><?= in_array($rk, $publicRoles, true) ? '' : ' (internal)' ?></option><?php endforeach; ?>
              </select>
              <span class="ap-btns">
                <button type="button" class="icon-btn ap-star" data-act="primary" aria-pressed="<?= $isP ? 'true' : 'false' ?>" aria-label="Primary author: <?= e($p['name']) ?>" title="Primary author"><i class="fa-<?= $isP ? 'solid' : 'regular' ?> fa-star" aria-hidden="true"></i></button>
                <button type="button" class="icon-btn" data-act="up" aria-label="Move <?= e($p['name']) ?> up" title="Move up"><i class="fa-solid fa-arrow-up" aria-hidden="true"></i></button>
                <button type="button" class="icon-btn" data-act="down" aria-label="Move <?= e($p['name']) ?> down" title="Move down"><i class="fa-solid fa-arrow-down" aria-hidden="true"></i></button>
                <button type="button" class="icon-btn ap-x" data-act="remove" aria-label="Remove <?= e($p['name']) ?>" title="Remove"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
              </span>
              <input type="hidden" name="authors[]" value="<?= $uid ?>:<?= e($c['role']) ?>">
              <?php else: ?>
              <span class="pill"><?= e(CC::roleLabel($c['role'])) ?><?= $isP ? ' · primary' : '' ?></span>
              <?php endif; ?>
            </li>
            <?php endforeach; ?>
          </ol>
          <?php if ($canCredit): ?>
          <input type="hidden" name="primary_author" id="apPrimary" value="<?= $primary ?>">
          <div class="ap-add">
            <label for="apSearch" class="f-label-above">Add a person</label>
            <input type="search" id="apSearch" autocomplete="off" placeholder="Search reporters by name" role="combobox" aria-expanded="false" aria-controls="apResults" aria-autocomplete="list">
            <ul class="ap-results" id="apResults" role="listbox" aria-label="Matching people" hidden></ul>
            <noscript><select name="authors[]"><option value="">Add someone (without JavaScript)</option><?php foreach ($staff as $u): ?><option value="<?= (int) $u['id'] ?>:co_author"><?= e($u['name']) ?></option><?php endforeach; ?></select></noscript>
          </div>
          <p class="hint">Drag or use the arrows to set the byline order. ★ marks the primary author (author page, feeds). Shown to readers: <?= e(implode(', ', array_map([CC::class, 'roleLabel'], $publicRoles))) ?>; other roles are internal.</p>
          <?php else: ?>
          <p class="hint">Credits are set by editors. Working on a story never adds a public credit by itself.</p>
          <?php endif; ?>
        </div>
      </section>

      <section class="panel ae-sec" id="sec-assign" aria-labelledby="h-assign">
        <h2 class="panel-title side-title" id="h-assign"><i class="fa-solid fa-clipboard-list" aria-hidden="true"></i>Assignment &amp; team</h2>
        <?php
        $aRep = (int) ($_POST['assign']['reporter_id'] ?? ($assign['reporter_id'] ?? 0));
        $aEd  = (int) ($_POST['assign']['editor_id'] ?? ($assign['editor_id'] ?? 0));
        $aPri = (string) ($_POST['assign']['priority'] ?? ($assign['priority'] ?? 'normal'));
        $aDl  = (string) ($_POST['assign']['deadline'] ?? (!empty($assign['deadline']) ? date('Y-m-d\TH:i', (int) strtotime((string) $assign['deadline'])) : ''));
        $aIns = (string) ($_POST['assign']['instructions'] ?? ($assign['instructions'] ?? ''));
        $aSt  = (string) ($_POST['assign']['status'] ?? ($assign['status'] ?? 'assigned'));
        $teamRole = [];
        foreach ($team as $t) { $teamRole[(int) $t['user_id']] = (string) $t['role']; }
        if (isset($_POST['assign'])) {
            $teamRole = [];
            foreach ((array) ($_POST['assign']['contributors'] ?? []) as $u) { $teamRole[(int) $u] = 'contributor'; }
            foreach ((array) ($_POST['assign']['reviewers'] ?? []) as $u) { $teamRole[(int) $u] ??= 'reviewer'; }
        }
        ?>
        <?php if ($canAssign): ?>
        <details class="as-box"<?= $assign !== null || isset($_POST['assign']) ? ' open' : '' ?>>
          <summary><?= $assign !== null ? 'Edit assignment' : 'Assign this story' ?></summary>
          <input type="hidden" name="assign[on]" value="1">
          <div class="field"><label for="as-rep">Reporter</label>
            <select id="as-rep" name="assign[reporter_id]"><option value="0">Nobody yet</option>
              <?php foreach ($staff as $u): ?><option value="<?= (int) $u['id'] ?>"<?= $aRep === (int) $u['id'] ? ' selected' : '' ?>><?= e($u['name']) ?> (<?= e($u['role']) ?>)</option><?php endforeach; ?></select></div>
          <div class="field"><label for="as-ed">Editor</label>
            <select id="as-ed" name="assign[editor_id]"><option value="0">Any editor</option>
              <?php foreach ($staff as $u): if (!in_array($u['role'], ['admin', 'editor'], true)) { continue; } ?><option value="<?= (int) $u['id'] ?>"<?= $aEd === (int) $u['id'] ? ' selected' : '' ?>><?= e($u['name']) ?></option><?php endforeach; ?></select></div>
          <fieldset class="field as-team"><legend>Team <small>(access to the story, no public credit)</small></legend>
            <input type="search" class="as-filter" placeholder="Filter people" aria-label="Filter people">
            <div class="as-people">
              <?php foreach ($staff as $u): $r = $teamRole[(int) $u['id']] ?? ''; ?>
              <div class="as-person" data-name="<?= e(mb_strtolower($u['name'])) ?>">
                <span class="as-pn"><?= e($u['name']) ?></span>
                <label class="check"><input type="checkbox" name="assign[contributors][]" value="<?= (int) $u['id'] ?>"<?= $r === 'contributor' ? ' checked' : '' ?>> Contributor</label>
                <label class="check"><input type="checkbox" name="assign[reviewers][]" value="<?= (int) $u['id'] ?>"<?= $r === 'reviewer' ? ' checked' : '' ?>> Reviewer</label>
              </div>
              <?php endforeach; ?>
            </div>
          </fieldset>
          <div class="row as-row">
            <div class="field"><label for="as-pri">Priority</label><select id="as-pri" name="assign[priority]"><?php foreach (CC::PRIORITIES as $pk => $pl): ?><option value="<?= e($pk) ?>"<?= $aPri === $pk ? ' selected' : '' ?>><?= e($pl) ?></option><?php endforeach; ?></select></div>
            <div class="field"><label for="as-dl">Deadline</label><input id="as-dl" type="datetime-local" step="60" name="assign[deadline]" value="<?= e(substr($aDl, 0, 16)) ?>"></div>
          </div>
          <div class="field"><label for="as-st">Status</label><select id="as-st" name="assign[status]"><?php foreach (CC::ASSIGNMENT_STATUSES as $sk => $sl): ?><option value="<?= e($sk) ?>"<?= $aSt === $sk ? ' selected' : '' ?>><?= e($sl) ?></option><?php endforeach; ?></select>
            <p class="hint">Follows the workflow on its own (submit, request changes, approve, publish).</p></div>
          <div class="field"><label for="as-ins">Internal instructions</label><textarea id="as-ins" name="assign[instructions]" rows="3" maxlength="4000" placeholder="Angle, sources to call, length, photos needed…"><?= e($aIns) ?></textarea></div>
          <p class="hint">Saved with the story. Newly assigned people are notified.</p>
        </details>
        <?php elseif ($assign !== null): ?>
        <dl class="as-facts">
          <dt>Reporter</dt><dd><?= e((string) ($assign['reporter_name'] ?? '—')) ?></dd>
          <dt>Editor</dt><dd><?= e((string) ($assign['editor_name'] ?? 'Any editor')) ?></dd>
          <dt>Priority</dt><dd><?= e(CC::PRIORITIES[(string) $assign['priority']] ?? '') ?></dd>
          <?php if (!empty($assign['deadline'])): ?><dt>Deadline</dt><dd><?= e(date('M j, Y, H:i', (int) strtotime((string) $assign['deadline']))) ?></dd><?php endif; ?>
          <dt>Status</dt><dd><?= e(CC::ASSIGNMENT_STATUSES[(string) $assign['status']] ?? '') ?></dd>
        </dl>
        <?php if (!empty($assign['instructions'])): ?><div class="review-note"><strong>Instructions</strong><p><?= nl2br(e((string) $assign['instructions'])) ?></p></div><?php endif; ?>
        <?php if ($team !== []): ?><p class="hint">Team: <?= e(implode(', ', array_map(static fn (array $t): string => $t['name'] . ' (' . $t['role'] . ')', $team))) ?></p><?php endif; ?>
        <?php else: ?>
        <p class="hint">Not assigned. Editors assign stories here or on the Assignments page.</p>
        <?php endif; ?>
      </section>

      <?php if ($editing): $contrib = App\Collab\Activity::contributions($id); ?>
      <section class="panel ae-sec" id="sec-contrib" aria-labelledby="h-contrib">
        <h2 class="panel-title side-title" id="h-contrib"><i class="fa-solid fa-people-group" aria-hidden="true"></i>Contributions <small>internal</small></h2>
        <?php if ($contrib === []): ?><p class="hint">No saved changes recorded yet.</p><?php else: ?>
        <ul class="ct-list">
          <?php foreach ($contrib as $c): ?>
          <li><b><?= e($c['name']) ?></b><?php if ($c['credit'] !== ''): ?> <span class="pill"><?= e(CC::roleLabel($c['credit'])) ?></span><?php else: ?> <span class="pill">not credited</span><?php endif; ?>
            <small><?= (int) $c['saves'] ?> save<?= $c['saves'] === 1 ? '' : 's' ?> · +<?= number_format($c['words_added']) ?> / −<?= number_format($c['words_removed']) ?> words · <?= (int) $c['comments'] ?> comment<?= $c['comments'] === 1 ? '' : 's' ?><?= $c['reviews'] ? ' · ' . (int) $c['reviews'] . ' review step' . ($c['reviews'] === 1 ? '' : 's') : '' ?></small></li>
          <?php endforeach; ?>
        </ul>
        <?php endif; ?>
        <p class="hint">Who did what. Public credits are only those in “Byline &amp; credits”. <a href="revisions.php?id=<?= (int) $id ?>">Full history</a></p>
      </section>
      <?php endif; ?>
