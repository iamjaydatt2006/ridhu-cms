<?php

declare(strict_types=1);

/**
 * Admin → System → Newsroom Collaboration (administrators only): which credit roles appear publicly, one or two
 * approval steps, deadline reminders and email notifications. Rights per role stay in People → Permissions
 * (Assignments, Bylines & credits, Verify News, Publish directly).
 */

require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Collab\Config as CC;

Auth::requireRole('admin');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_check();
    CC::save($_POST);
    App\Cache::forget('home_data_v1');
    App\SitemapStore::dirtyAll();   // author pages and bylines may list other people now
    $_SESSION['_admin_flash'] = 'Newsroom collaboration settings saved.';
    redirect(base_url('admin/collab-settings.php'));
}
$flash = $_SESSION['_admin_flash'] ?? null;
unset($_SESSION['_admin_flash']);
$public = CC::publicRoles();

$adminTitle = 'Newsroom Collaboration';
$adminActive = 'collab-settings';
require __DIR__ . '/includes/head.php';
?>
<div class="page-head"><div><h1>Newsroom Collaboration</h1><p>Bylines, approvals and notifications for multi-author stories.</p></div></div>
<?php if ($flash !== null): ?><div class="alert alert-success" role="status"><?= e((string) $flash) ?></div><?php endif; ?>
<form method="post" class="panel" style="max-width:860px">
  <?= csrf_field() ?>
  <div class="panel-body">
    <fieldset class="field cs-list"><legend class="f-label-above">Roles shown to readers as authors</legend>
      <?php foreach (CC::ROLES as $k => [$label]): ?>
      <label class="check"><input type="checkbox" name="public_roles[]" value="<?= e($k) ?>"<?= in_array($k, $public, true) ? ' checked' : '' ?><?= $k === 'lead' ? ' disabled' : '' ?>> <?= e($label) ?><?= $k === 'lead' ? ' <small class="muted">(always)</small>' : '' ?></label>
      <?php endforeach; ?>
      <input type="hidden" name="public_roles[]" value="lead">
      <p class="hint">Public roles appear in the byline, the author box, author pages and the NewsArticle structured data (one Person per author). Other roles are internal credits. Suspended accounts never appear.</p>
    </fieldset>
    <fieldset class="field cs-list"><legend class="f-label-above">Approval</legend>
      <label class="check"><input type="radio" name="approval_steps" value="1"<?= CC::approvalSteps() === 1 ? ' checked' : '' ?>> One approval: an editor with “Verify News” approves</label>
      <label class="check"><input type="radio" name="approval_steps" value="2"<?= CC::approvalSteps() === 2 ? ' checked' : '' ?>> Two approvals: an editor approves, then a senior editor (with “Publish directly”) approves before it can be published or scheduled</label>
      <p class="hint">With two approvals only administrators can publish a story that was not approved twice.</p>
    </fieldset>
    <div class="field"><label for="cs-dl">Deadline reminder</label>
      <select id="cs-dl" name="deadline_hours"><?php foreach ([1, 2, 3, 6, 12, 24] as $h): ?><option value="<?= $h ?>"<?= CC::deadlineHours() === $h ? ' selected' : '' ?>><?= $h ?> hour<?= $h === 1 ? '' : 's' ?> before</option><?php endforeach; ?></select></div>
    <label class="check" style="min-height:32px;margin-bottom:var(--sp-2)"><input type="checkbox" name="email" value="1"<?= CC::emailOn() ? ' checked' : '' ?>> Send email notifications (each person chooses which ones in Notifications → Preferences)</label>
    <div class="row">
      <div class="field"><label for="cs-cpm">Autosave checkpoint every</label>
        <select id="cs-cpm" name="checkpoint_minutes"><?php foreach ([1, 2, 5, 10, 15, 30, 60] as $m): ?><option value="<?= $m ?>"<?= CC::checkpointMinutes() === $m ? ' selected' : '' ?>><?= $m ?> minute<?= $m === 1 ? '' : 's' ?> while editing</option><?php endforeach; ?></select></div>
      <div class="field"><label for="cs-cpk">Checkpoints kept per person and story</label>
        <input id="cs-cpk" name="checkpoint_keep" type="number" min="5" max="200" value="<?= CC::checkpointKeep() ?>"></div>
    </div>
    <p class="hint">Autosave stores every change at once; checkpoints are the snapshots of the working copy listed under History → Your autosaved copies. The newest one is never removed.</p>
    <p class="hint">Emails use the server’s mail function. Who may assign stories and set bylines: <a href="permissions.php">Permissions</a> (Assignments, Bylines &amp; credits).</p>
    <button class="btn" type="submit"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save settings</button>
  </div>
</form>
<?php require __DIR__ . '/includes/foot.php';
