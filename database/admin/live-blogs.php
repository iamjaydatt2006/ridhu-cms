<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\LiveBlogs;

Auth::requirePermission('live');

// Settings tab (admins). The old list tabs (?tab=active …) open the list with the matching status filter.
$tab = ($_GET['tab'] ?? '') === 'settings' && Auth::isAdmin() ? 'settings' : '';
$legacy = ['active' => 'live', 'scheduled' => 'scheduled', 'drafts' => 'draft', 'completed' => 'completed'];
if (isset($legacy[(string) ($_GET['tab'] ?? '')]) && !isset($_GET['status'])) {
    $_GET['status'] = $legacy[(string) $_GET['tab']];
}
unset($_GET['tab']);
if ($tab === 'settings') {
    $_GET['tab'] = 'settings';
}

$settingErrors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && Auth::isAdmin()) {
    csrf_check();
    $settingErrors = LiveBlogs::saveSettings($_POST);       // every value validated; nothing is saved when one is wrong
    if ($settingErrors === []) {
        $_SESSION['_admin_flash'] = 'Live blog settings saved.';
        redirect(base_url('admin/live-blogs.php?tab=settings'));
    }
}
$flash = $_SESSION['_admin_flash'] ?? null;
unset($_SESSION['_admin_flash']);

$f = [
    'q'      => mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100),
    'status' => isset(LiveBlogs::LIST_STATUSES[(string) ($_GET['status'] ?? '')]) ? (string) $_GET['status'] : '',
    'from'   => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['from'] ?? '')) ? (string) $_GET['from'] : '',
    'to'     => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['to'] ?? '')) ? (string) $_GET['to'] : '',
];
$sort = array_key_exists((string) ($_GET['sort'] ?? ''), LiveBlogs::ADMIN_SORTS) ? (string) $_GET['sort'] : 'last';
$dir  = ($_GET['dir'] ?? '') === 'asc' ? 'asc' : 'desc';

$adminTitle  = 'Live Blogs';
$activeKeys  = ['live' => 'live-active', 'scheduled' => 'live-scheduled', 'draft' => 'live-drafts', 'completed' => 'live-completed'];
$adminActive = $tab === 'settings' ? 'live-settings' : ($activeKeys[$f['status']] ?? 'live-all');
require __DIR__ . '/includes/head.php';

$pillCls = ['live' => 'p-rej', 'paused' => 'p-pend', 'scheduled' => 'p-draft', 'completed' => 'p-pub', 'draft' => 'p-draft'];
$sortTh = static function (string $col, string $label) use ($sort, $dir): string {
    $next = ($sort === $col && $dir === 'desc') ? 'asc' : 'desc';
    $on = $sort === $col;
    return '<a class="th-sort" href="' . e(query_url('live-blogs.php', ['sort' => $col, 'dir' => $next, 'page' => null])) . '">' . e($label)
        . ' <i class="fa-solid ' . ($on ? ($dir === 'asc' ? 'fa-sort-up' : 'fa-sort-down') : 'fa-sort') . '" aria-hidden="true"' . ($on ? '' : ' style="opacity:.35"') . '></i>'
        . ($on ? '<span class="sr-only">(sorted ' . ($dir === 'asc' ? 'ascending' : 'descending') . ')</span>' : '') . '</a>';
};
$ariaSort = static fn (string $col): string => $sort === $col ? ' aria-sort="' . ($dir === 'asc' ? 'ascending' : 'descending') . '"' : '';
?>
<div class="page-head">
  <div><h1>Live Blogs</h1><p>Live blogs keep one permanent address while updates are added.</p></div>
  <div class="page-actions" style="display:flex;gap:8px;flex-wrap:wrap">
    <?php if (!Auth::isContributor() && Auth::can('live_publish')): ?><a class="btn ghost" href="editorial-teams.php"><i class="fa-solid fa-people-group" aria-hidden="true"></i>Editorial teams</a><?php endif; ?>
    <?php if (Auth::isAdmin()): ?><a class="btn ghost" href="live-blogs.php<?= $tab === 'settings' ? '' : '?tab=settings' ?>"><i class="fa-solid <?= $tab === 'settings' ? 'fa-list' : 'fa-gear' ?>" aria-hidden="true"></i><?= $tab === 'settings' ? 'All live blogs' : 'Settings' ?></a><?php endif; ?>
    <a class="btn" href="article-edit.php?type=live_blog"><i class="fa-solid fa-plus" aria-hidden="true"></i>Create live blog</a>
  </div>
</div>
<?php if ($flash): ?><div class="alert alert-success" role="status"><?= e((string) $flash) ?></div><?php endif; ?>

<?php if ($tab === 'settings'): $s = $settingErrors !== [] ? array_merge(LiveBlogs::settings(), $_POST, ['polling' => !empty($_POST['polling']), 'show_author' => !empty($_POST['show_author']), 'auto_start' => !empty($_POST['auto_start']), 'badge_default' => !empty($_POST['badge_default']), 'notify_default' => !empty($_POST['notify_default'])]) : LiveBlogs::settings();
  $opt = static fn (string $k, string $v, string $l) => '<option value="' . $v . '"' . ((string) $s[$k] === $v ? ' selected' : '') . '>' . e($l) . '</option>';
  $chk = static fn (string $k) => !empty($s[$k]) ? ' checked' : ''; ?>
<?php if ($settingErrors !== []): ?><div class="alert alert-danger" role="alert"><ul class="plain-list"><?php foreach ($settingErrors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<form method="post" class="lb-settings" novalidate>
  <?= csrf_field() ?>
  <section class="panel"><div class="panel-head"><h2 class="panel-title">Updates on the live blog page</h2></div>
  <div class="panel-body form-stack">
    <div class="set-grid">
      <label class="f-label">Default order of updates (new live blogs)<select name="default_order"><?= $opt('default_order', 'newest', 'Newest first') . $opt('default_order', 'oldest', 'Oldest first') ?></select></label>
      <label class="f-label">Order once coverage is completed<select name="completed_order"><?= $opt('completed_order', 'same', 'As set for the live blog') . $opt('completed_order', 'oldest', 'Oldest first (reads like a story)') ?></select></label>
      <label class="f-label">Times of updates<select name="time_display"><?= $opt('time_display', 'site', 'Site time zone (' . date_default_timezone_get() . ')') . $opt('time_display', 'reader', 'Each reader\'s own time zone') ?></select></label>
      <label class="f-label">Updates per page before “Load earlier updates”<input type="number" name="page_size" min="5" max="100" value="<?= e((string) $s['page_size']) ?>"></label>
    </div>
    <label class="ep-check"><input type="checkbox" name="show_author" value="1"<?= $chk('show_author') ?>> Show who wrote each update (“By …”)</label>
    <label class="ep-check"><input type="checkbox" name="polling" value="1"<?= $chk('polling') ?>> Readers' pages check for new updates automatically</label>
    <label class="f-label lb-narrow">Check every (seconds, 10–600)<input type="number" name="refresh" min="10" max="600" value="<?= e((string) $s['refresh']) ?>"></label>
    <p class="hint">Each live blog can set its own interval. A browser waits longer after a failed check (up to 5 minutes), pauses while the tab is hidden and stops once coverage has ended.</p>
  </div></section>
  <section class="panel"><div class="panel-head"><h2 class="panel-title">Coverage and publishing</h2></div>
  <div class="panel-body form-stack">
    <label class="ep-check"><input type="checkbox" name="auto_start" value="1"<?= $chk('auto_start') ?>> Scheduled coverage goes live by itself at its start time (cron or the next visit; nobody needs to be signed in)</label>
    <label class="ep-check"><input type="checkbox" name="badge_default" value="1"<?= $chk('badge_default') ?>> New live blogs show the LIVE badge while live</label>
    <label class="f-label lb-narrow">LIVE badge colour<select name="badge_style"><?= $opt('badge_style', 'red', 'Red') . $opt('badge_style', 'brand', 'Brand colour') ?></select></label>
    <label class="ep-check"><input type="checkbox" name="notify_default" value="1"<?= $chk('notify_default') ?>> New live blogs send a push notification for important and breaking updates (needs Push to be set up; approval rules in Push → Settings)</label>
    <p class="hint">Expected end times never end coverage: only an editor marks it completed, and the actual end time is recorded then. The update history is always kept.</p>
  </div></section>
  <section class="panel"><div class="panel-head"><h2 class="panel-title">Live Updates page (<a href="<?= e(live_url()) ?>" target="_blank" rel="noopener">/live/</a>) and SEO</h2></div>
  <div class="panel-body form-stack">
    <div class="set-grid">
      <label class="f-label">Page title<input name="index_title" maxlength="70" required value="<?= e((string) $s['index_title']) ?>"></label>
      <label class="f-label">Live blogs per page<input type="number" name="index_per_page" min="6" max="48" value="<?= e((string) $s['index_per_page']) ?>"></label>
      <label class="f-label">Completed coverage<select name="completed_display"><?= $opt('completed_display', 'show', 'Show a “Recently completed” section') . $opt('completed_display', 'hide', 'Only in the full list') ?></select></label>
      <label class="f-label">Updates in structured data (newest)<input type="number" name="schema_max" min="1" max="200" value="<?= e((string) $s['schema_max']) ?>"></label>
    </div>
    <label class="f-label">Meta description<textarea name="index_description" rows="2" maxlength="200" placeholder="Live coverage on <?= e(site_name()) ?>: …"><?= e((string) $s['index_description']) ?></textarea></label>
    <p class="hint">Each live blog has its own SEO title, description, social image and noindex switch in its details (SEO panel). Published live blogs are in the sitemap at their /live/ address.</p>
  </div></section>
  <div class="form-actions"><button class="btn" type="submit"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save settings</button></div>
</form>
<?php else:
    $stats = LiveBlogs::adminStats();
    $total = LiveBlogs::adminTotal($f);
    $pg    = paginate($total, 20, [10, 20, 50, 100]);
    $rows  = LiveBlogs::adminSearch($f, $pg['per_page'], $pg['offset'], $sort, $dir);
    $teamNames = App\EditorialTeams::namesFor(array_column($rows, 'id'));
    $bulk  = bulk_resource('live_blogs');
    $bulkStates = bulk_states($bulk, array_map(static fn ($r) => (int) $r['id'], $rows));
    $kpi = static fn (string $label, int $n, string $status = '', string $hint = ''): string =>
        ($status !== '' ? '<a class="kpi" href="' . e('live-blogs.php?status=' . $status) . '">' : '<div class="kpi">')
        . '<span class="kn">' . number_format($n) . '</span><span class="kl">' . e($label) . '</span>' . ($hint !== '' ? '<span class="hint">' . e($hint) . '</span>' : '')
        . ($status !== '' ? '</a>' : '</div>');
?>
<div class="kpis lb-kpis" aria-label="Live blog numbers" role="group">
  <?= $kpi('Live blogs', $stats['total']) ?>
  <?= $kpi('Live now', $stats['live'], 'live') ?>
  <?= $kpi('Scheduled', $stats['scheduled'], 'scheduled') ?>
  <?= $kpi('Completed', $stats['completed'], 'completed') ?>
  <?= $kpi('Published updates', $stats['updates']) ?>
  <?= $kpi('Updated in the last 24 hours', $stats['recent'], '', 'live blogs with a new or edited update') ?>
</div>

<form method="get" action="live-blogs.php" class="panel lb-filters" role="search" aria-label="Filter live blogs">
  <div class="panel-body lb-filter-row">
    <label class="f-label">Search<input type="search" name="q" value="<?= e($f['q']) ?>" placeholder="Title or ID"></label>
    <label class="f-label">Status<select name="status"><option value="">Any</option><?php foreach (LiveBlogs::LIST_STATUSES as $k => $l): ?><option value="<?= $k ?>"<?= $f['status'] === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
    <label class="f-label">Created from<input type="date" name="from" value="<?= e($f['from']) ?>"></label>
    <label class="f-label">Created to<input type="date" name="to" value="<?= e($f['to']) ?>"></label>
    <input type="hidden" name="sort" value="<?= e($sort) ?>"><input type="hidden" name="dir" value="<?= e($dir) ?>">
    <div class="lb-filter-go"><button class="btn sm" type="submit"><i class="fa-solid fa-filter" aria-hidden="true"></i>Apply</button>
      <?php if (array_filter($f) !== []): ?><a class="btn sm ghost" href="live-blogs.php">Clear</a><?php endif; ?></div>
  </div>
</form>

<?= bulk_toolbar($bulk, $f, $total) ?>
<section class="panel" aria-labelledby="lb-list-h">
  <div class="panel-head"><h2 class="panel-title" id="lb-list-h"><?= $f['status'] !== '' ? 'Live blogs: ' . e(LiveBlogs::LIST_STATUSES[$f['status']]) : 'All live blogs' ?></h2></div>
  <div class="panel-body tbl-wrap"><table data-nosort aria-labelledby="lb-list-h" class="lb-table tbl-cards">
  <thead><tr>
    <?php if ($bulk !== null): ?><th scope="col" class="bulk-cell"><?= bulk_check_all('Select every live blog on this page') ?></th><?php endif; ?>
    <th scope="col"<?= $ariaSort('title') ?>><?= $sortTh('title', 'Article') ?></th>
    <th scope="col"<?= $ariaSort('status') ?>><?= $sortTh('status', 'Status') ?></th>
    <th scope="col" class="num"<?= $ariaSort('updates') ?>><?= $sortTh('updates', 'Updates') ?></th>
    <th scope="col"<?= $ariaSort('last') ?>><?= $sortTh('last', 'Last updated') ?></th>
    <th scope="col"<?= $ariaSort('created') ?>><?= $sortTh('created', 'Created') ?></th>
    <th scope="col"<?= $ariaSort('author') ?>><?= $sortTh('author', 'Created by') ?></th>
    <th scope="col">Actions</th></tr></thead>
  <tbody>
  <?php if ($rows === []): ?><tr><td colspan="<?= $bulk !== null ? 8 : 7 ?>" class="muted tbl-empty" style="text-align:center;padding:32px"><?= array_filter($f) !== [] ? 'No live blogs match these filters.' : 'No live blogs yet. <a href="article-edit.php?type=live_blog">Create the first one</a>.' ?></td></tr><?php endif; ?>
  <?php foreach ($rows as $r): $ls = (string) $r['list_status']; ?>
    <tr>
      <?php if ($bulk !== null): ?><td class="bulk-cell"><?= bulk_check($bulk, (int) $r['id'], $bulkStates, (string) $r['title']) ?></td><?php endif; ?>
      <td class="wrap cell-main"><a href="live-updates.php?id=<?= (int) $r['id'] ?>"><strong><?= e((string) $r['title']) ?></strong></a>
        <div class="cm-adm-small">#<?= (int) $r['id'] ?><?= !empty($r['coverage_title']) ? ' · ' . e((string) $r['coverage_title']) : '' ?><?= $ls === 'scheduled' && $r['coverage_start'] ? ' · starts ' . e(date('j M, g:i A', (int) strtotime((string) $r['coverage_start']))) : '' ?><?= $ls === 'completed' && $r['coverage_end'] ? ' · ended ' . e(date('j M, g:i A', (int) strtotime((string) $r['coverage_end']))) : '' ?></div>
        <?php if (!empty($teamNames[(int) $r['id']])): ?><div class="cm-adm-small"><i class="fa-solid fa-people-group" aria-hidden="true"></i> <?= e(implode(', ', $teamNames[(int) $r['id']])) ?></div><?php endif; ?></td>
      <td><span class="pill <?= $pillCls[$ls] ?? '' ?>"><?= $ls === 'live' ? '<i class="fa-solid fa-circle lb-adm-dot" aria-hidden="true"></i>' : '' ?><?= e(LiveBlogs::LIST_STATUSES[$ls] ?? $ls) ?></span>
        <?php if ($ls !== 'draft' && $r['status'] !== 'published'): ?><div class="cm-adm-small"><?= e(App\Workflow::STATUSES[$r['status']] ?? $r['status']) ?></div><?php endif; ?></td>
      <td class="num"><?= number_format((int) $r['published_n']) ?><?= (int) $r['waiting_n'] ? '<div class="cm-adm-small">+' . (int) $r['waiting_n'] . ' waiting</div>' : '' ?></td>
      <td class="cm-adm-small"><?php $lu = strtotime((string) $r['last_update']); ?><?= $lu && $lu > 86400 * 2 ? '<time datetime="' . e(date('c', $lu)) . '">' . e(date('j M Y, g:i A', $lu)) . '</time>' : '–' ?></td>
      <td class="cm-adm-small" data-label="Created"><time datetime="<?= e(date('c', (int) strtotime((string) $r['created_at']))) ?>"><?= e(date('j M Y', (int) strtotime((string) $r['created_at']))) ?></time></td>
      <td><?= e((string) ($r['author'] ?? '')) ?></td>
      <td><div class="cm-adm-acts">
        <a class="btn sm" href="live-updates.php?id=<?= (int) $r['id'] ?>"><i class="fa-solid fa-pen" aria-hidden="true"></i>Updates<span class="sr-only"> for <?= e((string) $r['title']) ?></span></a>
        <a class="btn sm ghost" href="article-edit.php?id=<?= (int) $r['id'] ?>"><i class="fa-solid fa-sliders" aria-hidden="true"></i>Details<span class="sr-only"> of <?= e((string) $r['title']) ?></span></a>
        <a class="btn sm ghost" href="<?= e(article_url((string) $r['slug']) . ($r['status'] === 'published' ? '' : '?preview=1')) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-eye" aria-hidden="true"></i>View<span class="sr-only"> <?= e((string) $r['title']) ?> (opens in a new tab)</span></a>
      </div></td></tr>
  <?php endforeach; ?>
  </tbody></table></div>
  <?= admin_pager_bar($pg, 'live-blogs.php', 'live blogs', [10, 20, 50, 100]) ?>
</section>
<?php endif; ?>
<?php require __DIR__ . '/includes/foot.php';
