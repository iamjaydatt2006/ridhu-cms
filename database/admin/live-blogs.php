<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\LiveBlogs;

Auth::requirePermission('live');

$tabs = ['' => 'All live blogs', 'active' => 'Active coverage', 'scheduled' => 'Scheduled coverage', 'drafts' => 'Drafts', 'completed' => 'Completed coverage', 'settings' => 'Settings'];
$tab  = array_key_exists((string) ($_GET['tab'] ?? ''), $tabs) ? (string) ($_GET['tab'] ?? '') : '';
if ($tab === 'settings' && !Auth::isAdmin()) {
    $tab = '';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && Auth::isAdmin()) {
    csrf_check();
    App\Settings::setMany([
        'live_refresh'    => (string) max(10, min(600, (int) ($_POST['refresh'] ?? 30))),
        'live_page_size'  => (string) max(5, min(100, (int) ($_POST['page_size'] ?? 20))),
        'live_schema_max' => (string) max(1, min(200, (int) ($_POST['schema_max'] ?? 50))),
        'live_polling'    => isset($_POST['polling']) ? '1' : '0',
    ]);
    $_SESSION['_admin_flash'] = 'Live blog settings saved.';
    redirect(base_url('admin/live-blogs.php?tab=settings'));
}
$flash = $_SESSION['_admin_flash'] ?? null;
unset($_SESSION['_admin_flash']);

$adminTitle  = 'Live Coverage';
$adminActive = 'live-' . ($tab === '' ? 'all' : $tab);
require __DIR__ . '/includes/head.php';
$counts = LiveBlogs::adminCounts();
$stateCls = ['live' => 'p-rej', 'paused' => 'p-pend', 'upcoming' => 'p-draft', 'ended' => 'p-draft'];
?>
<div class="page-head">
  <div><h1>Live Coverage</h1><p>Live blogs keep one permanent address while updates are added.</p></div>
  <a class="btn" href="article-edit.php?type=live_blog"><i class="fa-solid fa-plus" aria-hidden="true"></i>Create live blog</a>
</div>
<?php if ($flash): ?><div class="alert alert-success" role="status"><?= e((string) $flash) ?></div><?php endif; ?>
<nav class="ep-tabs" aria-label="Live blog lists">
  <?php foreach ($tabs as $k => $l): if ($k === 'settings' && !Auth::isAdmin()) { continue; } ?>
  <a class="btn sm<?= $tab === $k ? '' : ' ghost' ?>" href="live-blogs.php<?= $k !== '' ? '?tab=' . $k : '' ?>"<?= $tab === $k ? ' aria-current="page"' : '' ?>><?= e($l) ?><?= isset($counts[$k]) ? ' (' . $counts[$k] . ')' : '' ?></a>
  <?php endforeach; ?>
</nav>

<?php if ($tab === 'settings'): $s = LiveBlogs::settings(); ?>
<form method="post" class="panel" style="max-width:720px">
  <?= csrf_field() ?>
  <div class="panel-head"><h2 class="panel-title">Live blog settings</h2></div>
  <div class="panel-body form-stack">
    <label class="ep-check"><input type="checkbox" name="polling"<?= $s['polling'] ? ' checked' : '' ?>> Readers' pages check for new updates automatically</label>
    <div class="set-grid">
      <label class="f-label">Check every (seconds, 10–600)<input type="number" name="refresh" min="10" max="600" value="<?= $s['refresh'] ?>"></label>
      <label class="f-label">Updates shown before "Load earlier updates"<input type="number" name="page_size" min="5" max="100" value="<?= $s['page_size'] ?>"></label>
      <label class="f-label">Updates included in structured data (newest)<input type="number" name="schema_max" min="1" max="200" value="<?= $s['schema_max'] ?>"></label>
    </div>
    <p class="hint">Each live blog can set its own check interval. A browser waits longer after a failed check (up to 5 minutes), pauses while the tab is hidden, and stops once coverage has ended.</p>
    <button class="btn" type="submit"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save</button>
  </div>
</form>
<?php else: $rows = LiveBlogs::adminList($tab); ?>
<div class="panel"><div class="panel-body tbl-wrap"><table>
  <caption class="sr-only"><?= e($tabs[$tab]) ?></caption>
  <thead><tr><th scope="col">Live blog</th><th scope="col">Coverage</th><th scope="col">Blog status</th><th scope="col">Updates</th><th scope="col">Last update</th><th scope="col">Actions</th></tr></thead>
  <tbody>
  <?php if ($rows === []): ?><tr><td colspan="6" class="muted" style="text-align:center;padding:32px">Nothing here yet.</td></tr><?php endif; ?>
  <?php foreach ($rows as $r): ?>
    <tr><td><strong><?= e((string) $r['title']) ?></strong><div class="cm-adm-small"><?= e((string) ($r['author'] ?? '')) ?><?= $r['coverage_start'] ? ' · starts ' . e(date('j M, g:i A', (int) strtotime((string) $r['coverage_start']))) : '' ?></div></td>
      <td><span class="pill <?= $stateCls[$r['state']] ?? '' ?>"><?= $r['state'] === 'live' ? '<i class="fa-solid fa-circle" aria-hidden="true" style="font-size:8px"></i>' : '' ?><?= e(LiveBlogs::STATES[$r['state']] ?? $r['state']) ?></span></td>
      <td><?= e(App\Workflow::STATUSES[$r['status']] ?? $r['status']) ?></td>
      <td><?= (int) $r['published_n'] ?> published<?= (int) $r['waiting_n'] ? '<div class="cm-adm-small">' . (int) $r['waiting_n'] . ' waiting</div>' : '' ?></td>
      <td class="cm-adm-small"><?= $r['last_update'] ? e(date('j M, g:i A', (int) strtotime((string) $r['last_update']))) : '—' ?></td>
      <td><div class="cm-adm-acts">
        <a class="btn sm" href="live-updates.php?id=<?= (int) $r['id'] ?>"><i class="fa-solid fa-pen" aria-hidden="true"></i>Updates<span class="sr-only"> for <?= e((string) $r['title']) ?></span></a>
        <a class="btn sm ghost" href="article-edit.php?id=<?= (int) $r['id'] ?>"><i class="fa-solid fa-sliders" aria-hidden="true"></i>Details<span class="sr-only"> of <?= e((string) $r['title']) ?></span></a>
        <a class="btn sm ghost" href="<?= e(article_url((string) $r['slug'])) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-eye" aria-hidden="true"></i>View<span class="sr-only"> <?= e((string) $r['title']) ?> (opens in a new tab)</span></a>
      </div></td></tr>
  <?php endforeach; ?>
  </tbody></table></div></div>
<?php endif; ?>
<?php require __DIR__ . '/includes/foot.php';
