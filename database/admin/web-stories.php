<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Database;
use App\WebStories;

Auth::requirePermission('web_stories');
$canPublish = Auth::can('web_stories_publish');
$mine       = Auth::isContributor();

$tabs = ['' => 'All Stories', 'published' => 'Published', 'scheduled' => 'Scheduled', 'drafts' => 'Drafts', 'categories' => 'Story Categories', 'analytics' => 'Story Analytics', 'settings' => 'Story Settings'];
$tab  = array_key_exists((string) ($_GET['tab'] ?? ''), $tabs) ? (string) ($_GET['tab'] ?? '') : '';
if ($tab === 'settings' && !Auth::isAdmin()) {
    $tab = '';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $op  = (string) ($_POST['op'] ?? '');
    $id  = (int) ($_POST['id'] ?? 0);
    $msg = '';
    $s   = $id > 0 ? WebStories::find($id) : null;
    if ($op === 'settings') {
        if (!Auth::isAdmin()) {
            App\ErrorPages::send(403, ['admin' => true]);
        }
        $logo = trim((string) ($_POST['logo'] ?? ''));
        if ($logo !== '' && !preg_match('#^(https://[^\s"<>]+|/?assets/uploads/[A-Za-z0-9._/-]+)$#', $logo)) {
            $msg = 'The logo must be an https:// address or a file from the media library.';
        } else {
            App\Settings::setMany([
                'stories_logo' => $logo, 'stories_analytics' => isset($_POST['analytics']) ? '1' : '0', 'stories_index' => isset($_POST['index']) ? '1' : '0',
                'stories_template' => array_key_exists((string) ($_POST['template'] ?? ''), WebStories::TEMPLATES) ? (string) $_POST['template'] : 'photo',
                'stories_per_page' => (string) max(6, min(60, (int) ($_POST['per_page'] ?? 24))),
            ]);
            WebStories::changed();
            $msg = 'Story settings saved.';
        }
        $tab = 'settings';
    } elseif ($s === null) {
        $msg = 'Story not found.';
    } elseif ($mine && (int) $s['author_id'] !== (int) Auth::id()) {
        App\ErrorPages::send(403, ['admin' => true]);
    } elseif ($op === 'delete') {
        if (!$canPublish && $s['status'] !== 'draft') {
            $msg = 'You can delete your own drafts. Deleting a story that has been reviewed or published needs the "Publish web stories" permission.';
        } else {
            WebStories::delete($id);
            $msg = 'Story deleted. Its address now answers "410 Gone" if it was public.';
        }
    } elseif ($op === 'validate') {
        $r = App\AmpValidator::run($s);
        $msg = match ($r['status']) { 'PASS' => 'AMP validator: valid.', 'FAIL' => 'AMP validator: ' . count($r['errors']) . ' error(s). Open the story to see them.', default => 'AMP validator not run: ' . $r['reason'] };
    } else {
        $msg = WebStories::apply($id, $op, (string) ($_POST['when'] ?? ''), $canPublish) ?: 'Done.';
    }
    $_SESSION['_admin_flash'] = $msg;
    redirect(base_url('admin/web-stories.php' . ($tab !== '' ? '?tab=' . $tab : '')));
}
$flash = $_SESSION['_admin_flash'] ?? null;
unset($_SESSION['_admin_flash']);

$adminTitle  = 'Web Stories';
$adminActive = 'ws-' . match ($tab) { '' => 'all', 'drafts' => 'drafts', default => $tab };
require __DIR__ . '/includes/head.php';
$counts = WebStories::adminCounts();
$av = App\AmpValidator::available();
$pill = static fn (string $s): string => match ($s) {
    'published' => '<span class="pill p-pub">Published</span>', 'scheduled' => '<span class="pill p-pend">Scheduled</span>',
    'pending' => '<span class="pill p-pend">In review</span>', 'archived' => '<span class="pill">Archived</span>', default => '<span class="pill p-draft">Draft</span>',
};
$ampPill = static function (array $s): string {
    $st = (string) ($s['amp_status'] ?? '');
    if ($st === 'PASS') { return '<span class="pill p-pub">AMP valid</span>'; }
    if ($st === 'FAIL') { return '<span class="pill p-rej">AMP errors</span>'; }
    return '<span class="pill">' . ($st === 'NOT_TESTED' ? 'AMP not tested' : 'AMP not tested') . '</span>';
};
?>
<div class="page-head">
  <div><h1>Web Stories</h1><p>Full-screen AMP stories, each on its own address.</p></div>
  <a class="btn" href="web-story-edit.php"><i class="fa-solid fa-plus" aria-hidden="true"></i>Create story</a>
</div>
<?php if ($flash): ?><div class="alert alert-success" role="status"><?= e((string) $flash) ?></div><?php endif; ?>
<nav class="ep-tabs" aria-label="Web story lists">
  <?php foreach ($tabs as $k => $l): if ($k === 'settings' && !Auth::isAdmin()) { continue; } ?>
  <a class="btn sm<?= $tab === $k ? '' : ' ghost' ?>" href="web-stories.php<?= $k !== '' ? '?tab=' . $k : '' ?>"<?= $tab === $k ? ' aria-current="page"' : '' ?>><?= e($l) ?><?= isset($counts[$k]) ? ' (' . $counts[$k] . ')' : '' ?></a>
  <?php endforeach; ?>
</nav>

<?php if ($tab === 'settings'): $st = WebStories::settings(); ?>
<form method="post" class="panel" style="max-width:760px">
  <?= csrf_field() ?><input type="hidden" name="op" value="settings">
  <div class="panel-head"><h2 class="panel-title">Story settings</h2></div>
  <div class="panel-body form-stack">
    <div class="f-label">Publisher logo for all stories (square, at least 96 x 96 px)
      <div style="display:flex;gap:8px"><input id="st-logo" name="logo" maxlength="255" value="<?= e((string) (App\Settings::raw('stories_logo') ?? '')) ?>" placeholder="Site icon is used when empty" style="flex:1;min-width:0" aria-label="Publisher logo address">
        <button type="button" class="btn media-pick-btn" data-target="#st-logo"><i class="fa-solid fa-images" aria-hidden="true"></i>Media</button>
        <button type="button" class="btn ghost media-upload-btn" data-target="#st-logo" data-crop="1:1"><i class="fa-solid fa-upload" aria-hidden="true"></i>Upload</button></div></div>
    <label class="f-label" style="max-width:320px">Default story template<select name="template"><?php foreach (WebStories::TEMPLATES as $k => $t): ?><option value="<?= $k ?>"<?= $st['default_template'] === $k ? ' selected' : '' ?>><?= e($t[0]) ?></option><?php endforeach; ?></select></label>
    <label class="f-label" style="max-width:240px">Stories per page on /web-stories/<input type="number" name="per_page" min="6" max="60" value="<?= $st['per_page'] ?>"></label>
    <label class="ep-check"><input type="checkbox" name="index"<?= $st['index'] ? ' checked' : '' ?>> Let search engines index stories</label>
    <label class="ep-check"><input type="checkbox" name="analytics"<?= $st['analytics'] ? ' checked' : '' ?>> Send story page views to Google Analytics (needs the Measurement ID in Site Settings)</label>
    <button class="btn" type="submit"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save</button>
  </div>
</form>

<?php elseif ($tab === 'categories'):
    $rows = Database::select("SELECT c.id, c.name, c.slug, COUNT(s.id) AS n, SUM(s.status = 'published') AS pub FROM categories c LEFT JOIN web_stories s ON s.category_id = c.id GROUP BY c.id, c.name, c.slug HAVING n > 0 ORDER BY n DESC");
    $none = (int) Database::scalar('SELECT COUNT(*) FROM web_stories WHERE category_id IS NULL'); ?>
<div class="panel"><div class="panel-head"><h2 class="panel-title">Stories per category</h2><a class="btn sm ghost" style="margin-left:auto" href="categories.php">Manage categories</a></div>
  <div class="panel-body tbl-wrap"><table><caption class="sr-only">Web stories per category</caption>
    <thead><tr><th scope="col">Category</th><th scope="col">Stories</th><th scope="col">Published</th><th scope="col">Public page</th></tr></thead>
    <tbody><?php foreach ($rows as $r): ?><tr><td><?= e((string) $r['name']) ?></td><td><?= (int) $r['n'] ?></td><td><?= (int) $r['pub'] ?></td><td><a href="<?= e(category_url((string) $r['slug'])) ?>" target="_blank" rel="noopener">Open<span class="sr-only"> <?= e((string) $r['name']) ?> (new tab)</span></a></td></tr><?php endforeach; ?>
    <?php if ($none): ?><tr><td><em>No category</em></td><td><?= $none ?></td><td colspan="2" class="muted">These stories do not appear on any category page.</td></tr><?php endif; ?></tbody></table></div></div>

<?php elseif ($tab === 'analytics'):
    $rows = Database::select("SELECT id, title, slug, views, published_at, slides FROM web_stories WHERE status = 'published' ORDER BY views DESC LIMIT 50");
    $total = (int) Database::scalar("SELECT COALESCE(SUM(views),0) FROM web_stories WHERE status = 'published'"); ?>
<div class="panel"><div class="panel-head"><h2 class="panel-title">Story views</h2></div>
  <div class="panel-body">
    <p class="hint">Counted each time a story page is requested from this site (<?= number_format($total) ?> in total). Views of a copy served by the Google AMP cache or another cache are not counted here.
      <?= App\Settings::get('ga_measurement_id') && WebStories::settings()['analytics'] ? 'Page-by-page views are also sent to Google Analytics, where you can see how far readers get.' : 'Add a Google Analytics Measurement ID in Site Settings to see page-by-page views and drop-off in Google Analytics.' ?></p>
    <div class="tbl-wrap"><table><caption class="sr-only">Views per story</caption>
      <thead><tr><th scope="col">Story</th><th scope="col">Pages</th><th scope="col">Views</th><th scope="col">Published</th></tr></thead>
      <tbody><?php if ($rows === []): ?><tr><td colspan="4" class="muted" style="text-align:center;padding:24px">No published stories.</td></tr><?php endif; foreach ($rows as $r): ?>
        <tr><td><a href="<?= e(WebStories::storyUrl((string) $r['slug'])) ?>" target="_blank" rel="noopener"><?= e((string) $r['title']) ?></a></td><td><?= count(WebStories::pages($r)) ?></td><td><?= number_format((int) $r['views']) ?></td><td class="cm-adm-small"><?= e(fmt_date((string) $r['published_at'], 'M j, Y')) ?></td></tr>
      <?php endforeach; ?></tbody></table></div>
  </div></div>

<?php else:
    $q = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100);
    $rows = WebStories::adminList($tab, $q);
    if ($mine) { $rows = array_values(array_filter($rows, static fn (array $r): bool => (int) $r['author_id'] === (int) Auth::id())); }
?>
<?php if (!$av['ok']): ?><p class="notice notice--warn" role="note">AMP validator not available: <?= e($av['reason']) ?> Stories are shown as "AMP not tested" until it runs. <code>node tools/amp/validate.mjs URL</code> can be used from a computer that has Node.js.</p><?php endif; ?>
<div class="panel">
  <form method="get" class="cm-adm-filter" role="search" aria-label="Search stories"><input type="hidden" name="tab" value="<?= e($tab) ?>">
    <label class="f-label">Search<input type="search" name="q" value="<?= e($q) ?>" placeholder="Story title"></label><button class="btn sm" type="submit">Search</button></form>
  <div class="panel-body tbl-wrap"><table>
    <caption class="sr-only"><?= e($tabs[$tab]) ?></caption>
    <thead><tr><th scope="col">Story</th><th scope="col">Status</th><th scope="col">AMP</th><th scope="col">Pages</th><th scope="col">Views</th><th scope="col">Date</th><th scope="col">Actions</th></tr></thead>
    <tbody>
    <?php if ($rows === []): ?><tr><td colspan="7" class="muted" style="text-align:center;padding:32px">No stories here. <a href="web-story-edit.php">Create one</a>.</td></tr><?php endif; ?>
    <?php foreach ($rows as $r): $id = (int) $r['id']; $img = WebStories::cardImage($r); ?>
      <tr><td><div style="display:flex;gap:10px;align-items:center"><?php if ($img !== ''): ?><img src="<?= e($img) ?>" alt="" width="36" height="64" style="object-fit:cover;background:#eee;flex:none"><?php endif; ?>
          <div><strong><a href="web-story-edit.php?id=<?= $id ?>"><?= e((string) $r['title']) ?></a></strong><div class="cm-adm-small"><?= e((string) ($r['category_name'] ?? 'No category')) ?> · <?= e((string) ($r['author_name'] ?? '')) ?><?= ($r['live_mode'] ?? 'off') !== 'off' ? ' · live story' : '' ?></div></div></div></td>
        <td><?= $pill((string) $r['status']) ?></td><td><?= $ampPill($r) ?></td><td><?= count(WebStories::pages($r)) ?></td><td><?= number_format((int) $r['views']) ?></td>
        <td class="cm-adm-small"><?= e(fmt_date((string) ($r['status'] === 'published' || $r['status'] === 'scheduled' ? $r['published_at'] : $r['modified_at']), 'M j, g:i A')) ?></td>
        <td><div class="cm-adm-acts">
          <a class="btn sm ghost" href="web-story-edit.php?id=<?= $id ?>"><i class="fa-solid fa-pen" aria-hidden="true"></i>Edit<span class="sr-only"> <?= e((string) $r['title']) ?></span></a>
          <a class="btn sm ghost" href="<?= e(WebStories::storyUrl((string) $r['slug']) . ($r['status'] === 'published' ? '' : '?preview=1')) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-eye" aria-hidden="true"></i><?= $r['status'] === 'published' ? 'View' : 'Preview' ?><span class="sr-only"> <?= e((string) $r['title']) ?> (new tab)</span></a>
          <form method="post"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>">
            <?php if ($r['status'] === 'draft'): ?><button class="btn sm ghost" name="op" value="submit"><i class="fa-solid fa-paper-plane" aria-hidden="true"></i>Send for review<span class="sr-only"> <?= e((string) $r['title']) ?></span></button><?php endif; ?>
            <?php if ($canPublish && in_array($r['status'], ['draft', 'pending', 'archived'], true)): ?><button class="btn sm" name="op" value="publish"><i class="fa-solid fa-circle-check" aria-hidden="true"></i>Publish<span class="sr-only"> <?= e((string) $r['title']) ?></span></button><?php endif; ?>
            <?php if ($canPublish && $r['status'] === 'published'): ?><button class="btn sm ghost" name="op" value="unpublish" data-confirm="Take this story off the site? It becomes a draft."><i class="fa-solid fa-eye-slash" aria-hidden="true"></i>Unpublish<span class="sr-only"> <?= e((string) $r['title']) ?></span></button>
              <button class="btn sm ghost" name="op" value="archive"><i class="fa-solid fa-box-archive" aria-hidden="true"></i>Archive<span class="sr-only"> <?= e((string) $r['title']) ?></span></button><?php endif; ?>
            <?php if ($av['ok']): ?><button class="btn sm ghost" name="op" value="validate"><i class="fa-solid fa-shield-halved" aria-hidden="true"></i>Validate AMP<span class="sr-only"> <?= e((string) $r['title']) ?></span></button><?php endif; ?>
            <?php if ($canPublish || $r['status'] === 'draft'): ?><button class="btn sm danger" name="op" value="delete" data-confirm="Delete this story permanently?"><i class="fa-solid fa-trash" aria-hidden="true"></i>Delete<span class="sr-only"> <?= e((string) $r['title']) ?></span></button><?php endif; ?>
          </form></div></td></tr>
    <?php endforeach; ?></tbody></table></div></div>
<?php endif; ?>
<?php require __DIR__ . '/includes/foot.php';
