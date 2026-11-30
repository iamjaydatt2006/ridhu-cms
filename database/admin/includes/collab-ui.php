<?php
declare(strict_types=1);

defined('APP_ROOT') || exit;   // a page fragment: only included by admin pages (after includes/guard.php)

/**
 * Article editor: collaboration toolbar, conflict resolution, recovery notice and the internal comments drawer
 * (included by article-edit.php above the form). Behaviour: collab.js. Server rules: src/Collab.
 *
 * @var bool $editing @var int $id @var array $form @var string $status @var ?array $conflict @var array $openConflicts
 * @var ?array $assign @var bool $canEditStory @var int $baseVersion @var int $meId @var array $wfAllowed
 */

use App\Collab\Config as CC;
use App\Collab\Merge;
use App\Collab\Revisions;

$latest   = $editing ? Revisions::latest($id) : null;
$openN    = $editing ? App\Collab\Notes::openCount($id) : 0;
$newDrafts = !$editing && $draftKey === null ? App\Collab\Drafts::newStories($meId) : [];
$asLabel  = $assign !== null ? (CC::ASSIGNMENT_STATUSES[(string) $assign['status']] ?? '') : '';
$dueTs    = $assign !== null && !empty($assign['deadline']) ? (int) strtotime((string) $assign['deadline']) : 0;
$canSubmitTop = $editing && in_array('submit', $wfAllowed, true);
$verLabel = $editing ? 'Version ' . (int) $baseVersion . ($latest !== null && !empty($latest['user_name']) ? ' · saved by ' . $latest['user_name'] . ' ' . date('M j, H:i', (int) strtotime((string) $latest['created_at'])) : '') : 'Not saved yet';
?>
<div class="cb-bar" id="collabBar" role="region" aria-label="Collaboration">
  <div class="cb-people" id="cbPeople" aria-live="polite" aria-label="People working on this story">
    <span class="cb-solo"><?= $editing ? 'Only you' : 'New story' ?></span>
  </div>
  <?php if ($assign !== null): ?>
  <span class="pill cb-assign as-<?= e((string) $assign['status']) ?>" title="Assignment status"><i class="fa-solid fa-clipboard-list" aria-hidden="true"></i><?= e($asLabel) ?><?php if ($dueTs): ?><span class="cb-due<?= $dueTs < time() && $assign['status'] !== 'published' ? ' is-late' : '' ?>"> · due <?= e(date('M j, H:i', $dueTs)) ?></span><?php endif; ?></span>
  <?php endif; ?>
  <span class="cb-save" id="cbSave" data-state="<?= $editing ? 'saved' : 'new' ?>" aria-live="polite"><i class="fa-solid fa-circle-check" aria-hidden="true"></i><span class="cb-save-t"><?= $editing ? 'All changes saved' : 'Not saved yet' ?></span></span>
  <button type="button" class="btn ghost sm cb-retry" id="cbRetry" hidden><i class="fa-solid fa-rotate-right" aria-hidden="true"></i>Retry now</button>
  <span class="cb-ver" id="cbVer"><?= e($verLabel) ?></span>
  <div class="cb-actions">
    <?php if ($editing): ?>
    <a class="btn ghost sm" href="revisions.php?id=<?= (int) $id ?>"><i class="fa-solid fa-clock-rotate-left" aria-hidden="true"></i>History</a>
    <button type="button" class="btn ghost sm" id="cbComments" aria-controls="clDrawer" aria-expanded="false"><i class="fa-regular fa-comment" aria-hidden="true"></i>Comments<span class="cb-count" id="cbCount"<?= $openN ? '' : ' hidden' ?>><?= (int) $openN ?></span></button>
    <?php endif; ?>
    <?php if ($canSubmitTop): ?>
    <button type="submit" form="articleForm" class="btn sm" name="wf_action" value="submit" data-wf="submit"><i class="fa-solid fa-paper-plane" aria-hidden="true"></i>Submit for review</button>
    <?php endif; ?>
  </div>
</div>
<div class="alert alert-info cb-notice" id="cbNotice" role="status" hidden></div>
<div class="alert alert-warning cb-recover" id="cbRecover" role="region" aria-label="Unsaved work" hidden>
  <p><strong class="cb-recover-h">Unsaved changes found.</strong> <span class="cb-recover-t"></span></p>
  <div class="btn-group"><button type="button" class="btn sm" data-recover="restore"><i class="fa-solid fa-rotate-left" aria-hidden="true"></i>Restore them</button><button type="button" class="btn ghost sm" data-recover="alt" hidden></button><button type="button" class="btn ghost sm" data-recover="discard">Discard</button></div>
</div>
<?php if ($newDrafts !== []): $ndN = count($newDrafts); ?>
<section class="cb-drafts" id="cbDrafts" aria-labelledby="cbDraftsH">
  <details>
    <summary>
      <i class="fa-solid fa-file-pen" aria-hidden="true"></i>
      <strong id="cbDraftsH">Unsaved new stories</strong>
      <span class="cb-count" id="cbDraftsN"><?= $ndN ?></span>
      <span class="cb-d-sub">autosaved, only you can see them</span>
      <i class="fa-solid fa-chevron-down cb-d-chev" aria-hidden="true"></i>
    </summary>
    <ul class="cb-drafts-l" id="cbDraftsL">
      <?php foreach ($newDrafts as $nd): $ndT = $nd['title'] !== '' ? $nd['title'] : 'Untitled story'; ?>
      <li data-key="<?= e($nd['draft_key']) ?>">
        <span class="cb-d-info">
          <a class="cb-d-t" href="article-edit.php?draft=<?= e($nd['draft_key']) ?>"><?= e($ndT) ?></a>
          <span class="cb-d-m"><?= (int) $nd['words'] ?> words · autosaved <time datetime="<?= e(date('c', (int) strtotime((string) $nd['updated_at']))) ?>"><?= e(date('M j, H:i', (int) strtotime((string) $nd['updated_at']))) ?></time></span>
        </span>
        <span class="cb-d-a">
          <a class="btn sm" href="article-edit.php?draft=<?= e($nd['draft_key']) ?>" aria-label="Continue “<?= e($ndT) ?>”"><i class="fa-solid fa-pen" aria-hidden="true"></i>Continue</a>
          <a class="btn ghost sm" href="revisions.php?draft=<?= e($nd['draft_key']) ?>" aria-label="Autosave history of “<?= e($ndT) ?>”"><i class="fa-solid fa-clock-rotate-left" aria-hidden="true"></i><span class="hide-sm">History</span></a>
          <button type="button" class="btn ghost sm danger" data-draft-discard aria-label="Discard “<?= e($ndT) ?>”"><i class="fa-solid fa-trash-can" aria-hidden="true"></i><span class="hide-sm">Discard</span></button>
        </span>
      </li>
      <?php endforeach; ?>
    </ul>
    <?php if ($ndN > 1): ?>
    <div class="cb-drafts-f"><button type="button" class="btn ghost sm danger" data-draft-discard-all><i class="fa-solid fa-trash-can" aria-hidden="true"></i>Discard all</button></div>
    <?php endif; ?>
  </details>
</section>
<?php endif; ?>
<?php if (!$canEditStory): ?>
<div class="alert alert-info" role="note">This story is <?= e(strtolower(App\Workflow::STATUSES[$status] ?? $status)) ?>. You can read it, comment and suggest edits; changing it needs the publish right.</div>
<?php endif; ?>
<?php if ($conflict === null && $openConflicts !== []): $oc = $openConflicts[0]; ?>
<div class="alert alert-warning" role="note">You have a save from <?= e(date('M j, H:i', (int) strtotime((string) $oc['created_at']))) ?> that was not applied because the story changed in between. It is kept safely.
  <a href="article-edit.php?id=<?= (int) $id ?>&amp;conflict=<?= (int) $oc['id'] ?>#cfPanel">Review and resolve it</a> · <a href="revisions.php?id=<?= (int) $id ?>&amp;rev=<?= (int) $oc['id'] ?>">Compare</a></div>
<?php endif; ?>

<?php if ($conflict !== null):
    $st = $conflict['state'];
    $th = (array) $conflict['theirs'];
    $thAt = !empty($th['at']) ? date('M j, H:i', (int) strtotime((string) $th['at'])) : '';
    $show = static fn (string $f, string $v): string => nl2br(e(mb_strimwidth(Revisions::display($f, $v), 0, 600, '…')), false);
    $blk = static function (array $blocks): string {
        if ($blocks === []) { return '<p class="cf-empty">(nothing)</p>'; }
        return implode('', array_map(static fn (string $b): string => '<p>' . e(mb_strimwidth(Merge::text($b), 0, 900, '…')) . '</p>', $blocks));
    };
    $k = 0; ?>
<section class="panel cf-panel" id="cfPanel" aria-labelledby="cfHead">
  <div class="panel-head"><h2 class="panel-title" id="cfHead"><i class="fa-solid fa-code-merge" aria-hidden="true"></i>Your save was not applied: the story changed while you were editing</h2></div>
  <div class="panel-body">
    <p>You started from version <?= (int) $conflict['base'] ?>. <strong><?= e((string) ($th['name'] ?? 'Someone')) ?></strong> saved version <?= (int) $conflict['current'] ?><?= $thAt !== '' ? ' at ' . e($thAt) : '' ?>.
      Changes to different fields and paragraphs were combined; the places below were changed by both of you. Your version is kept as revision #<?= (int) $conflict['rev'] ?> and is not lost.</p>
    <form method="post" action="article-edit.php?id=<?= (int) $id ?>" class="cf-form">
      <?= csrf_field() ?><input type="hidden" name="resolve_conflict" value="<?= (int) $conflict['rev'] ?>">
      <?php foreach ((array) $st['fields'] as $c): $f = (string) $c['field']; ?>
      <fieldset class="cf-item">
        <legend><?= e(Revisions::FIELDS[$f] ?? $f) ?></legend>
        <div class="cf-sides">
          <label class="cf-side"><input type="radio" name="pick[f:<?= e($f) ?>]" value="mine" checked><span class="cf-who">Yours</span><div class="cf-val"><?= $show($f, (string) $c['mine']) ?></div></label>
          <label class="cf-side"><input type="radio" name="pick[f:<?= e($f) ?>]" value="theirs"><span class="cf-who"><?= e((string) ($th['name'] ?? 'Theirs')) ?> (version <?= (int) $conflict['current'] ?>)</span><div class="cf-val"><?= $show($f, (string) $c['theirs']) ?></div></label>
        </div>
      </fieldset>
      <?php endforeach; ?>
      <?php if (is_array($st['content'] ?? null)): foreach ($st['content'] as $c): if (!is_array($c)) { continue; } ?>
      <fieldset class="cf-item">
        <legend>Story text, change <?= $k + 1 ?> of <?= (int) $st['chunks'] ?></legend>
        <?php if (!empty($c['base'])): ?><details class="cf-base"><summary>Before either change</summary><?= $blk((array) $c['base']) ?></details><?php endif; ?>
        <div class="cf-sides">
          <label class="cf-side"><input type="radio" name="pick[c:<?= $k ?>]" value="mine" checked><span class="cf-who">Yours</span><div class="cf-val"><?= $blk((array) $c['mine']) ?></div></label>
          <label class="cf-side"><input type="radio" name="pick[c:<?= $k ?>]" value="theirs"><span class="cf-who"><?= e((string) ($th['name'] ?? 'Theirs')) ?></span><div class="cf-val"><?= $blk((array) $c['theirs']) ?></div></label>
        </div>
        <label class="check cf-both"><input type="radio" name="pick[c:<?= $k ?>]" value="both"> Keep both (yours first)</label>
      </fieldset>
      <?php $k++; endforeach; endif; ?>
      <div class="btn-group">
        <button class="btn" type="submit"><i class="fa-solid fa-check" aria-hidden="true"></i>Use these choices</button>
        <a class="btn ghost" href="revisions.php?id=<?= (int) $id ?>&amp;rev=<?= (int) $conflict['rev'] ?>"><i class="fa-solid fa-code-compare" aria-hidden="true"></i>Compare versions</a>
        <a class="btn ghost" href="article-edit.php?id=<?= (int) $id ?>" data-confirm="Open the latest version? Your conflicting save stays in the history (revision #<?= (int) $conflict['rev'] ?>)."><i class="fa-solid fa-rotate" aria-hidden="true"></i>Open the latest version</a>
      </div>
      <p class="hint">Nothing is saved until you press Save after choosing. If someone saves again in the meantime, your next save is merged with that too.</p>
    </form>
  </div>
</section>
<?php endif; ?>

<?php if ($editing): ?>
<aside class="cl-drawer" id="clDrawer" aria-labelledby="clHead" hidden>
  <div class="cl-head">
    <h2 id="clHead"><i class="fa-regular fa-comments" aria-hidden="true"></i>Comments &amp; suggestions <small>internal, never shown on the site</small></h2>
    <button type="button" class="icon-btn" id="clClose" aria-label="Close comments" title="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
  </div>
  <form class="cl-new" id="clNew" novalidate>
    <div class="cl-kind" role="radiogroup" aria-label="Type">
      <label><input type="radio" name="kind" value="comment" checked> Comment</label>
      <label><input type="radio" name="kind" value="suggestion"> Suggest an edit</label>
    </div>
    <div class="field"><label for="clAnchor">About</label>
      <select id="clAnchor" name="anchor"><option value="">The whole story</option></select></div>
    <div class="cl-sug" hidden>
      <div class="field"><label for="clFrom">Replace these words</label><textarea id="clFrom" name="from" rows="2" maxlength="2000" placeholder="Copy the exact words from the paragraph"></textarea></div>
      <div class="field"><label for="clTo">With</label><textarea id="clTo" name="to" rows="2" maxlength="2000"></textarea></div>
    </div>
    <div class="field cl-body-f"><label for="clBody">Comment <small>@username mentions a colleague</small></label>
      <textarea id="clBody" name="body" rows="3" maxlength="5000" aria-describedby="clMentionHint"></textarea>
      <div class="cl-mentions" id="clMentions" role="listbox" aria-label="Mention" hidden></div>
      <p class="hint sr-only" id="clMentionHint">Type @ and a name to mention someone; arrow keys choose, Enter inserts.</p></div>
    <div class="cl-new-foot"><button type="submit" class="btn sm"><i class="fa-solid fa-paper-plane" aria-hidden="true"></i>Post</button><span class="cl-msg" role="status" aria-live="polite"></span></div>
  </form>
  <div class="cl-filter" role="tablist" aria-label="Show">
    <button type="button" role="tab" aria-selected="true" data-f="open">Open</button><button type="button" role="tab" aria-selected="false" data-f="all">All</button>
  </div>
  <div class="cl-list" id="clList" aria-live="polite"><p class="hint">Loading…</p></div>
</aside>
<div class="cl-scrim" id="clScrim" hidden></div>
<?php endif; ?>
