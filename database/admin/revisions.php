<?php

declare(strict_types=1);

/**
 * Revision history of a story (src/Collab/Revisions.php): every saved version with who, when and what changed;
 * view a version, compare any two (field by field, story text paragraph and word level), restore an older version
 * as a new version. Conflicting saves that were not applied are listed too, so nobody's work is lost.
 *
 *   revisions.php?id=N                 list
 *   revisions.php?id=N&rev=R           one revision (a conflicting save is compared with the current version)
 *   revisions.php?id=N&a=V&b=W         compare version V with version W
 *   POST restore=R                     restore (needs the right to change the story)
 *   revisions.php?id=N&cp=C            one of your autosave checkpoints, compared with the one before it
 *   revisions.php?draft=KEY[&cp=C]     the checkpoints of a new story that was never saved
 * Autosave checkpoints (src/Collab/Drafts.php) are private: everyone sees only their own.
 */

require __DIR__ . '/includes/guard.php';

use App\Collab\Access;
use App\Collab\Drafts;
use App\Collab\Merge;
use App\Collab\Revisions;
use App\Database;

$meId = (int) App\Auth::id();
$id = (int) ($_GET['id'] ?? 0);
$draftKey = $id === 0 && preg_match('/^[a-f0-9]{32}$/', (string) ($_GET['draft'] ?? '')) ? (string) $_GET['draft'] : null;
$cpRows = Drafts::checkpoints($id > 0 ? $id : null, $draftKey, $meId);
$cpView = null;
if (isset($_GET['cp'])) {
    $cp = Drafts::checkpointGet((int) $_GET['cp'], $meId);
    if ($cp === null || ($id > 0 ? (int) $cp['article_id'] !== $id : $cp['draft_key'] !== $draftKey)) {
        http_response_code(404);
        exit('Checkpoint not found.');
    }
    $prevId = 0;
    foreach ($cpRows as $i => $r) { if ((int) $r['id'] === (int) $cp['id']) { $prevId = (int) ($cpRows[$i + 1]['id'] ?? 0); break; } }
    $prev = $prevId > 0 ? Drafts::checkpointGet($prevId, $meId) : null;
    $cpView = ['cp' => $cp, 'prev' => $prev];
}
$cpSources = ['auto' => 'Autosave', 'blur' => 'Autosave', 'section' => 'Autosave', 'retry' => 'Autosave (after a retry)', 'leave' => 'Leaving the page', 'recover' => 'Recovered copy',
    'manual' => 'Kept on purpose', 'discard' => 'Before it was discarded', 'replaced' => 'Replaced by another tab', 'saved' => 'Left over after the story was saved'];
/** form field name → label, for comparing two checkpoints (the form fields as the editor shows them) */
$cpLabel = static function (string $k): string {
    $map = ['title' => 'Headline', 'subtitle' => 'Short description', 'slug' => 'Address (slug)', 'content' => 'Story text', 'featured_image' => 'Featured image', 'image_alt' => 'Image alt text',
        'image_caption' => 'Image caption', 'image_credit' => 'Image credit', 'image_photographer' => 'Photographer', 'image_description' => 'Image description', 'meta_title' => 'SEO title',
        'meta_desc' => 'Meta description', 'focus_keyword' => 'Focus keyword', 'meta_keywords' => 'Tags', 'canonical_url' => 'Canonical URL', 'robots' => 'Robots', 'schema_type' => 'Schema type',
        'og_title' => 'Open Graph title', 'og_desc' => 'Open Graph description', 'og_image' => 'Open Graph image', 'twitter_title' => 'X title', 'twitter_desc' => 'X description', 'twitter_image' => 'X image',
        'category_id' => 'Main category', 'categories[]' => 'Categories', 'authors[]' => 'Byline', 'primary_author' => 'Primary author', 'published_at' => 'Publication time', 'type' => 'Story type',
        'source' => 'Source', 'video_url' => 'Video', 'live[teams][]' => 'Editorial teams', 'ax_take[]' => 'Key takeaways'];
    return $map[$k] ?? $k;
};

if ($draftKey !== null) {   // a new story that was never saved: only its checkpoints (no versions yet)
    if ($cpRows === [] && $cpView === null) {
        http_response_code(404);
        exit('No autosaved copies of this story.');
    }
    $adminTitle = 'Autosaved copies';
    $adminActive = 'articles';
    require __DIR__ . '/includes/head.php';
    echo '<div class="page-head"><div><h1>Autosaved copies</h1><p>A new story that was not saved yet. Only you can see these.</p></div><div class="btn-group">'
        . '<a class="btn ghost" href="article-edit.php?draft=' . e($draftKey) . '"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i>Back to the editor</a></div></div>';
    require __DIR__ . '/includes/checkpoints.php';
    require __DIR__ . '/includes/foot.php';
    exit;
}
$article = $id > 0 ? Database::selectOne('SELECT id, title, status, author_id, version, slug FROM articles WHERE id = :id', [':id' => $id]) : null;
if ($article === null) {
    http_response_code(404);
    exit('Story not found.');
}
if (!Access::canOpen($id)) {
    http_response_code(403);
    exit('You can only open the history of stories you work on.');
}
$canRestore = Access::canEdit($article);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_check();
    if (!$canRestore) {
        http_response_code(403);
        exit('Restoring needs the right to change this story' . (in_array($article['status'], ['published', 'scheduled', 'archived'], true) ? ' (the publish right for a live story)' : '') . '.');
    }
    try {
        $v = Revisions::restore($id, (int) ($_POST['restore'] ?? 0));
        $_SESSION['_admin_flash'] = 'Restored as version ' . $v . '. Nothing was deleted: the version you replaced is still in the history.';
        App\Collab\Save::announce($id, (string) $article['title'], $v, 'restore');
    } catch (\RuntimeException $e) {
        $_SESSION['_admin_flash_err'] = $e->getMessage();
        redirect(base_url('admin/revisions.php?id=' . $id));
    }
    redirect(base_url('admin/article-edit.php?id=' . $id));
}

$flash = $_SESSION['_admin_flash'] ?? null;
$flashErr = $_SESSION['_admin_flash_err'] ?? null;
unset($_SESSION['_admin_flash'], $_SESSION['_admin_flash_err']);

$total = Revisions::count($id);
$pg = paginate($total, 30, [30, 60, 100]);
$rows = Revisions::list($id, $pg['per_page'], $pg['offset']);
$versions = array_column(Database::select('SELECT version, user_name, created_at FROM article_revisions WHERE article_id = :a AND version IS NOT NULL ORDER BY version DESC LIMIT 500', [':a' => $id]), null, 'version');
$current = (int) $article['version'];

$labels = static fn (string $csv): string => implode(', ', array_map(static fn (string $f): string => Revisions::FIELDS[$f] ?? $f, array_filter(explode(',', $csv))));
$who = static function (array $r): string {
    $n = trim((string) $r['user_name']);
    return $n !== '' ? $n : ((string) $r['kind'] === 'baseline' ? '—' : 'System');
};

/* ---- what to show: one revision, a comparison, or the list ---- */
$view = null;     // ['title', 'left' => [label, snapshot], 'right' => [label, snapshot], 'rev' => row]
if (isset($_GET['rev'])) {
    $rev = Revisions::get((int) $_GET['rev']);
    if ($rev === null || (int) $rev['article_id'] !== $id) {
        http_response_code(404);
        exit('Revision not found.');
    }
    if ($rev['kind'] === 'conflict') {
        $view = ['title' => 'Conflicting save by ' . $who($rev) . ' (not applied)', 'rev' => $rev,
            'left' => ['Current version ' . $current, Revisions::snapshot($id)], 'right' => ['Their unsaved version (from version ' . (int) $rev['base_version'] . ')', $rev['data']]];
    } else {
        $prev = (int) $rev['version'] > 1 ? Revisions::atVersion($id, (int) $rev['version'] - 1) : null;
        $view = ['title' => 'Version ' . (int) $rev['version'], 'rev' => $rev,
            'left' => [$prev !== null ? 'Version ' . ((int) $rev['version'] - 1) : 'Before', $prev ?? array_map(static fn (): string => '', $rev['data'])],
            'right' => ['Version ' . (int) $rev['version'], $rev['data']]];
    }
} elseif (isset($_GET['a'], $_GET['b'])) {
    $a = (int) $_GET['a'];
    $b = (int) $_GET['b'];
    $sa = Revisions::atVersion($id, $a);
    $sb = $b === $current && Revisions::atVersion($id, $b) === null ? Revisions::snapshot($id) : Revisions::atVersion($id, $b);
    if ($sa === null || $sb === null) {
        $flashErr = 'One of those versions has no stored copy (history starts at the first tracked change).';
    } else {
        $view = ['title' => 'Version ' . $a . ' compared with version ' . $b, 'rev' => null, 'left' => ['Version ' . $a, $sa], 'right' => ['Version ' . $b, $sb]];
    }
}

$adminTitle = 'Revision history';
$adminActive = 'articles';
require __DIR__ . '/includes/head.php';
?>
<div class="page-head">
  <div><h1>Revision history</h1><p><?= e((string) $article['title']) ?> · current version <?= $current ?></p></div>
  <div class="btn-group">
    <?php if ($view !== null): ?><a class="btn ghost" href="revisions.php?id=<?= $id ?>"><i class="fa-solid fa-list" aria-hidden="true"></i>All revisions</a><?php endif; ?>
    <a class="btn ghost" href="article-edit.php?id=<?= $id ?>"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i>Back to the editor</a>
  </div>
</div>
<?php if ($flash !== null): ?><div class="alert alert-success" role="status"><?= e((string) $flash) ?></div><?php endif; ?>
<?php if ($flashErr !== null): ?><div class="alert alert-danger" role="alert"><?= e((string) $flashErr) ?></div><?php endif; ?>

<?php if ($cpView !== null): require __DIR__ . '/includes/checkpoints.php'; require __DIR__ . '/includes/foot.php'; exit; endif; ?>
<?php if (count($versions) > 1): ?>
<form method="get" class="panel" style="margin-bottom:var(--sp-5)">
  <div class="panel-body rv-pick">
    <input type="hidden" name="id" value="<?= $id ?>">
    <div class="field"><label for="rv-a">Compare version</label><select id="rv-a" name="a"><?php foreach ($versions as $v => $r): ?><option value="<?= (int) $v ?>"<?= (int) ($_GET['a'] ?? ($current - 1)) === (int) $v ? ' selected' : '' ?>><?= (int) $v ?> · <?= e((string) ($r['user_name'] ?: '—')) ?> · <?= e(date('M j, H:i', (int) strtotime((string) $r['created_at']))) ?></option><?php endforeach; ?></select></div>
    <div class="field"><label for="rv-b">with version</label><select id="rv-b" name="b"><?php foreach ($versions as $v => $r): ?><option value="<?= (int) $v ?>"<?= (int) ($_GET['b'] ?? $current) === (int) $v ? ' selected' : '' ?>><?= (int) $v ?> · <?= e((string) ($r['user_name'] ?: '—')) ?> · <?= e(date('M j, H:i', (int) strtotime((string) $r['created_at']))) ?></option><?php endforeach; ?></select></div>
    <button class="btn ghost" type="submit"><i class="fa-solid fa-code-compare" aria-hidden="true"></i>Compare</button>
  </div>
</form>
<?php endif; ?>

<?php if ($view !== null):
    [$lLabel, $L] = $view['left'];
    [$rLabel, $R] = $view['right'];
    $changed = Revisions::changed($L, $R);
    $rev = $view['rev']; ?>
<section class="panel" aria-labelledby="rvH">
  <div class="panel-head"><h2 class="panel-title" id="rvH"><?= e($view['title']) ?></h2></div>
  <div class="panel-body">
    <?php if ($rev !== null): ?>
    <dl class="as-facts">
      <dt>Saved by</dt><dd><?= e($who($rev)) ?><?php if (!empty($rev['user_id'])): $u = Database::selectOne('SELECT username, role FROM users WHERE id = :u', [':u' => (int) $rev['user_id']]); ?> <span class="muted">(@<?= e((string) ($u['username'] ?? '')) ?>, <?= e((string) ($u['role'] ?? '')) ?>)</span><?php endif; ?></dd>
      <dt>When</dt><dd><?= e(date('M j, Y, H:i:s', (int) strtotime((string) $rev['created_at']))) ?> (<?= e(date_default_timezone_get()) ?>)</dd>
      <dt>Type</dt><dd><?= e(Revisions::KINDS[(string) $rev['kind']] ?? (string) $rev['kind']) ?><?= $rev['note'] ? ': ' . e((string) $rev['note']) : '' ?></dd>
      <?php if ($rev['base_version']): ?><dt>Started from</dt><dd>version <?= (int) $rev['base_version'] ?></dd><?php endif; ?>
      <?php if ($rev['kind'] === 'conflict'): ?><dt>Resolved</dt><dd><?= $rev['resolved_at'] ? e(date('M j, H:i', (int) strtotime((string) $rev['resolved_at']))) : 'Not yet' ?></dd><?php endif; ?>
    </dl>
    <?php endif; ?>
    <?php if ($changed === []): ?>
    <p class="hint">No tracked field differs.</p>
    <?php else: ?>
    <h3 class="panel-title" style="margin:var(--sp-4) 0 var(--sp-2)">Changed fields</h3>
    <div class="rv-grid" role="table" aria-label="Changed fields">
      <div class="rv-h" role="columnheader">Field</div><div class="rv-h" role="columnheader"><?= e($lLabel) ?></div><div class="rv-h" role="columnheader"><?= e($rLabel) ?></div>
      <?php foreach ($changed as $f): if ($f === 'content') { continue; } ?>
      <div class="rv-f" role="cell"><?= e(Revisions::FIELDS[$f] ?? $f) ?></div>
      <div class="rv-val" role="cell"><?= nl2br(e(mb_strimwidth(Revisions::display($f, (string) ($L[$f] ?? '')), 0, 1500, '…')), false) ?></div>
      <div class="rv-val" role="cell"><?= nl2br(e(mb_strimwidth(Revisions::display($f, (string) ($R[$f] ?? '')), 0, 1500, '…')), false) ?></div>
      <?php endforeach; ?>
    </div>
    <?php if (in_array('content', $changed, true)): $d = Merge::textDiff((string) ($L['content'] ?? ''), (string) ($R['content'] ?? '')); ?>
    <h3 class="panel-title" style="margin:var(--sp-5) 0 var(--sp-2)">Story text <small class="muted">+<?= number_format($d['added']) ?> / −<?= number_format($d['removed']) ?> words</small></h3>
    <div class="rv-diff"><?= $d['html'] /* escaped text with <ins>/<del> (Merge::textDiff) */ ?></div>
    <?php endif; ?>
    <?php endif; ?>
    <?php if ($rev !== null && $rev['kind'] !== 'conflict' && $canRestore && (int) $rev['version'] !== $current): ?>
    <form method="post" style="margin-top:var(--sp-5)" data-confirm="Restore version <?= (int) $rev['version'] ?>? It becomes version <?= $current + 1 ?>; nothing is deleted.">
      <?= csrf_field() ?><input type="hidden" name="restore" value="<?= (int) $rev['id'] ?>">
      <button class="btn" type="submit"><i class="fa-solid fa-rotate-left" aria-hidden="true"></i>Restore this version</button>
      <p class="hint">The text, headline, images, SEO and settings of this version come back. The byline and the status (published, draft …) stay as they are now. A live story is updated at once.</p>
    </form>
    <?php elseif ($rev !== null && $rev['kind'] === 'conflict' && (int) $rev['user_id'] === (int) App\Auth::id() && $rev['resolved_at'] === null): ?>
    <p style="margin-top:var(--sp-4)"><a class="btn" href="article-edit.php?id=<?= $id ?>&amp;conflict=<?= (int) $rev['id'] ?>#cfPanel"><i class="fa-solid fa-code-merge" aria-hidden="true"></i>Resolve this conflict</a></p>
    <?php endif; ?>
  </div>
</section>
<?php else: ?>
<section class="panel" aria-labelledby="rvList">
  <div class="panel-head"><h2 class="panel-title" id="rvList"><?= number_format($total) ?> revision<?= $total === 1 ? '' : 's' ?></h2></div>
  <div class="panel-body tbl-wrap">
    <?php if ($rows === []): ?>
    <p class="hint">No history yet. It starts with the next saved change.</p>
    <?php else: ?>
    <table class="rv-table tbl-cards">
      <thead><tr><th scope="col">Version</th><th scope="col">Saved by</th><th scope="col">When</th><th scope="col">Changes</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r): $isC = $r['kind'] === 'conflict'; ?>
        <tr>
          <td class="rv-kind"><?php if ($isC): ?><span class="pill p-rej">Not applied</span><?php else: ?><b><?= (int) $r['version'] ?></b><?= (int) $r['version'] === $current ? ' <span class="pill p-ok">current</span>' : '' ?><?php endif; ?><br><small class="muted"><?= e(Revisions::KINDS[(string) $r['kind']] ?? (string) $r['kind']) ?></small></td>
          <td><?= e($who($r)) ?></td>
          <td><time datetime="<?= e(date('c', (int) strtotime((string) $r['created_at']))) ?>"><?= e(date('M j, Y, H:i', (int) strtotime((string) $r['created_at']))) ?></time></td>
          <td><span class="rv-fields"><?= e($labels((string) $r['changed_fields']) ?: '—') ?></span><?php if ($r['words_added'] || $r['words_removed']): ?><br><small>+<?= number_format((int) $r['words_added']) ?> / −<?= number_format((int) $r['words_removed']) ?> words</small><?php endif; ?><?= $r['note'] ? '<br><small class="muted">' . e((string) $r['note']) . '</small>' : '' ?></td>
          <td><div class="btn-group"><a class="btn ghost sm" href="revisions.php?id=<?= $id ?>&amp;rev=<?= (int) $r['id'] ?>"><?= $isC ? 'Compare' : 'View' ?></a></div></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?= pager($pg['page'], $pg['pages'], static fn (int $p): string => 'revisions.php?id=' . $id . '&page=' . $p) ?>
    <?php endif; ?>
  </div>
</section>
<?php require __DIR__ . '/includes/checkpoints.php'; ?>
<?php endif; ?>
<?php require __DIR__ . '/includes/foot.php';
