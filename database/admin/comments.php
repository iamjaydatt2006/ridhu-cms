<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Comments;

Auth::requirePermission('comments');

$tabs = Comments::ADMIN_TABS;
$back = static function (): string {
    $r = (string) ($_POST['return'] ?? '');
    return str_starts_with($r, 'comments.php') && !preg_match('/[\r\n]/', $r) ? $r : 'comments.php';
};

/* ---------- actions (all POST + CSRF, all logged) ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');
    $ids    = array_map('intval', (array) ($_POST['ids'] ?? []));
    if (isset($_POST['id'])) {
        $ids[] = (int) $_POST['id'];
    }
    $ids = array_values(array_unique(array_filter($ids)));
    $uid = Auth::id();
    $msg = '';
    if ($ids === []) {
        $msg = 'Select at least one comment first.';
    } elseif (isset(Comments::MOD_ACTIONS[$action])) {
        $n = Comments::moderate($ids, $action, $uid);
        $verb = ['approve' => 'approved', 'reject' => 'rejected', 'spam' => 'marked as spam', 'pending' => 'moved to pending', 'delete' => 'deleted', 'restore' => 'restored'][$action];
        $msg = $n === 0 ? 'Nothing changed.' : ($n === 1 ? '1 comment ' : $n . ' comments ') . $verb . '.';
    } elseif ($action === 'edit' && count($ids) === 1) {
        $msg = Comments::adminEdit($ids[0], (string) ($_POST['body'] ?? ''), $uid) ? 'Comment updated.' : 'The comment text cannot be empty.';
    } elseif ($action === 'dismiss') {
        $n = 0;
        foreach ($ids as $i) { $n += Comments::dismissReports($i, $uid); }
        $msg = $n . ' report' . ($n === 1 ? '' : 's') . ' dismissed.';
    } elseif ($action === 'purge') {
        if (!Auth::isAdmin()) {
            $msg = 'Only administrators can delete comments permanently.';
        } else {
            $done = 0;
            foreach ($ids as $i) { $done += Comments::purge($i, $uid) ? 1 : 0; }
            $skipped = count($ids) - $done;
            $msg = $done . ' comment' . ($done === 1 ? '' : 's') . ' permanently deleted.' . ($skipped > 0 ? ' ' . $skipped . ' kept: only removed, rejected or spam comments without replies can be deleted for good.' : '');
        }
    } else {
        $msg = 'Unknown action.';
    }
    $_SESSION['_admin_flash'] = $msg;
    redirect(base_url('admin/' . $back()));
}

/* ---------- one conversation ---------- */
$viewId = (int) ($_GET['view'] ?? 0);
$thread = $viewId > 0 ? Comments::adminThread($viewId) : [];

/* ---------- list ---------- */
$tab = (string) ($_GET['status'] ?? '');
if ($tab === 'trash') { $tab = 'deleted'; }
if (!array_key_exists($tab, $tabs)) { $tab = ''; }
$q       = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 120);
$article = (int) ($_GET['article'] ?? 0);
$sort    = in_array($_GET['sort'] ?? '', ['newest', 'oldest', 'reports', 'likes'], true) ? (string) $_GET['sort'] : 'newest';
$per     = in_array((int) ($_GET['per_page'] ?? 25), [10, 25, 50, 100], true) ? (int) ($_GET['per_page'] ?? 25) : 25;
$res     = Comments::adminSearch(['tab' => $tab, 'q' => $q, 'article' => $article, 'sort' => $sort, 'page' => (int) ($_GET['page'] ?? 1), 'per' => $per]);
$counts  = Comments::adminCounts();
$rows    = $res['rows'];
$self    = 'comments.php?' . http_build_query(array_filter(['status' => $tab, 'q' => $q, 'article' => $article ?: null, 'sort' => $sort !== 'newest' ? $sort : null, 'per_page' => $per !== 25 ? $per : null, 'page' => $res['page'] > 1 ? $res['page'] : null]));
$articleTitle = $article > 0 ? (string) App\Database::scalar('SELECT title FROM articles WHERE id = :id', [':id' => $article]) : '';

$flash = $_SESSION['_admin_flash'] ?? null;
unset($_SESSION['_admin_flash']);

$pill = static fn (string $s): string => match ($s) {
    'approved' => '<span class="pill p-pub">Approved</span>',
    'pending'  => '<span class="pill p-pend">Pending</span>',
    'rejected' => '<span class="pill p-rej">Rejected</span>',
    'spam'     => '<span class="pill p-rej">Spam</span>',
    'deleted', 'trash' => '<span class="pill p-draft">Deleted</span>',
    default    => '<span class="pill">' . e(ucfirst($s)) . '</span>',
};
$reasonLabel = static fn (string $r): string => Comments::REASONS[$r] ?? ucfirst($r);
$actionsFor = static function (array $c): array {
    $s = (string) $c['status'];
    return match (true) {
        $s === 'pending'  => ['approve', 'reject', 'spam', 'delete'],
        $s === 'approved' => ['reject', 'spam', 'delete'],
        in_array($s, ['rejected', 'spam'], true) => ['approve', 'delete'],
        default => ['restore'],
    };
};
$actLabel = ['approve' => ['Approve', 'fa-check'], 'reject' => ['Reject', 'fa-xmark'], 'spam' => ['Spam', 'fa-ban'], 'delete' => ['Delete', 'fa-trash'], 'restore' => ['Restore', 'fa-rotate-left'], 'pending' => ['Pending', 'fa-clock']];
$qs = static fn (array $over): string => 'comments.php?' . http_build_query(array_filter(array_merge(['status' => $tab, 'q' => $q, 'article' => $article ?: null, 'sort' => $sort !== 'newest' ? $sort : null, 'per_page' => $per !== 25 ? $per : null], $over), static fn ($v) => $v !== null && $v !== ''));

$adminTitle  = 'Comments';
$adminActive = 'comments';
require __DIR__ . '/includes/head.php';
?>
<div class="page-head">
  <div><h1>Comments</h1><p><?= number_format($counts['']) ?> comments &middot; <?= number_format($counts['pending']) ?> pending review &middot; <?= number_format($counts['reported']) ?> reported</p></div>
  <a class="btn ghost" href="settings.php#comments-settings"><i class="fa-solid fa-sliders" aria-hidden="true"></i>Comment settings</a>
</div>

<?php if ($flash !== null && $flash !== ''): ?>
<div class="alert alert-success" role="status"><?= e((string) $flash) ?></div>
<?php endif; ?>

<?php if ($thread !== []): $root = $thread[0]; ?>
<section class="panel cm-thread-panel" aria-labelledby="thread-h">
  <div class="panel-head"><h2 class="panel-title" id="thread-h">Conversation (<?= count($thread) ?> comment<?= count($thread) === 1 ? '' : 's' ?>)</h2>
    <a class="btn sm ghost" style="margin-left:auto" href="<?= e($qs(['view' => null])) ?>"><i class="fa-solid fa-xmark" aria-hidden="true"></i>Close</a></div>
  <div class="panel-body">
    <ol class="cm-adm-thread">
      <?php foreach ($thread as $t): ?>
      <li style="--d:<?= min(6, (int) $t['depth']) ?>"<?= (int) $t['id'] === $viewId ? ' class="is-cur" aria-current="true"' : '' ?>>
        <div class="cm-adm-meta"><strong><?= e((string) ($t['author'] ?: 'Guest')) ?></strong> <span class="muted"><?= e((string) $t['guest_email']) ?></span> <?= $pill((string) $t['status']) ?><?php if ((int) $t['reports'] > 0): ?> <span class="pill p-rej"><i class="fa-solid fa-flag" aria-hidden="true"></i><?= (int) $t['reports'] ?> report<?= (int) $t['reports'] === 1 ? '' : 's' ?></span><?php endif; ?>
          <span class="muted">#<?= (int) $t['id'] ?> &middot; <?= e(fmt_date((string) $t['created_at'], 'M j, Y g:i A')) ?><?= $t['edited_at'] ? ' &middot; edited' : '' ?></span></div>
        <p><?= nl2br(e((string) $t['body'])) ?></p>
      </li>
      <?php endforeach; ?>
    </ol>
    <?php $reports = Comments::reportsFor($viewId); if ($reports !== []): ?>
    <h3 class="cm-adm-sub">Reports on comment #<?= $viewId ?></h3>
    <div class="tbl-wrap"><table>
      <caption class="sr-only">Reports on comment <?= $viewId ?></caption>
      <thead><tr><th scope="col">Reason</th><th scope="col">Details</th><th scope="col">Status</th><th scope="col">Date</th></tr></thead>
      <tbody><?php foreach ($reports as $r): ?><tr><td><?= e($reasonLabel((string) $r['reason'])) ?></td><td><?= e((string) ($r['note'] ?? '')) ?></td><td><?= e(ucfirst((string) $r['status'])) ?><?= $r['reviewer'] ? ' by ' . e((string) $r['reviewer']) : '' ?></td><td><?= e(fmt_date((string) $r['created_at'], 'M j, Y g:i A')) ?></td></tr><?php endforeach; ?></tbody>
    </table></div>
    <form method="post" style="margin-top:12px"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $viewId ?>"><input type="hidden" name="return" value="<?= e($qs(['view' => $viewId])) ?>">
      <button class="btn sm ghost" name="action" value="dismiss"><i class="fa-solid fa-check-double" aria-hidden="true"></i>Dismiss open reports</button></form>
    <?php endif; ?>
    <?php $hist = Comments::logFor($viewId); if ($hist !== []): ?>
    <h3 class="cm-adm-sub">Moderation history of #<?= $viewId ?></h3>
    <ul class="cm-adm-log"><?php foreach ($hist as $h): ?><li><span class="muted"><?= e(fmt_date((string) $h['created_at'], 'M j, Y g:i A')) ?></span> <?= e((string) ($h['who'] ?? 'System')) ?>: <?= e(str_replace('_', ' ', (string) $h['action'])) ?><?= $h['detail'] ? ' (' . e((string) $h['detail']) . ')' : '' ?></li><?php endforeach; ?></ul>
    <?php endif; ?>
  </div>
</section>
<?php endif; ?>

<div class="panel">
  <nav class="panel-head" aria-label="Comment status" style="gap:8px;flex-wrap:wrap">
    <?php foreach ($tabs as $k => [$lbl]): ?>
    <a href="<?= e($qs(['status' => $k, 'page' => null])) ?>" class="btn sm<?= $tab === $k ? '' : ' ghost' ?>"<?= $tab === $k ? ' aria-current="page"' : '' ?>><?= e($lbl) ?> (<?= number_format($counts[$k]) ?>)</a>
    <?php endforeach; ?>
  </nav>
  <form method="get" class="cm-adm-filter" role="search" aria-label="Filter comments">
    <input type="hidden" name="status" value="<?= e($tab) ?>">
    <?php if ($article > 0): ?><input type="hidden" name="article" value="<?= $article ?>"><?php endif; ?>
    <label class="f-label">Search<input type="search" name="q" value="<?= e($q) ?>" placeholder="Text, name, email, IP or story"></label>
    <label class="f-label">Sort<select name="sort">
      <?php foreach (['newest' => 'Newest first', 'oldest' => 'Oldest first', 'reports' => 'Most reported', 'likes' => 'Most liked'] as $k => $l): ?><option value="<?= $k ?>"<?= $sort === $k ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?>
    </select></label>
    <label class="f-label">Rows<select name="per_page"><?php foreach ([10, 25, 50, 100] as $n): ?><option<?= $per === $n ? ' selected' : '' ?>><?= $n ?></option><?php endforeach; ?></select></label>
    <button class="btn sm" type="submit"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>Apply</button>
    <?php if ($q !== '' || $article > 0 || $sort !== 'newest'): ?><a class="btn sm ghost" href="comments.php?status=<?= e($tab) ?>">Clear</a><?php endif; ?>
    <?php if ($article > 0): ?><p class="cm-adm-chip">Story: <strong><?= e(mb_strimwidth($articleTitle, 0, 70, '…')) ?></strong> <a href="<?= e($qs(['article' => null, 'page' => null])) ?>" aria-label="Remove story filter"><i class="fa-solid fa-xmark" aria-hidden="true"></i></a></p><?php endif; ?>
  </form>

  <form method="post" id="cm-bulk">
    <?= csrf_field() ?>
    <input type="hidden" name="return" value="<?= e($self) ?>">
    <div class="cm-adm-bulk">
      <label for="bulk-action" class="f-inline">With selected</label>
      <select id="bulk-action" name="action">
        <option value="">Choose an action</option>
        <option value="approve">Approve</option><option value="reject">Reject</option><option value="spam">Mark as spam</option>
        <option value="pending">Move to pending</option><option value="delete">Delete</option><option value="restore">Restore</option>
        <option value="dismiss">Dismiss reports</option>
        <?php if (Auth::isAdmin()): ?><option value="purge">Delete permanently</option><?php endif; ?>
      </select>
      <button class="btn sm" type="submit" data-confirm="Apply this action to the selected comments?">Apply</button>
      <span class="muted" id="bulk-n" aria-live="polite"></span>
    </div>
    <div class="panel-body tbl-wrap">
      <table class="cm-adm-tbl">
        <caption class="sr-only"><?= e($tabs[$tab][0]) ?> comments, page <?= $res['page'] ?> of <?= $res['pages'] ?></caption>
        <thead><tr>
          <th scope="col" class="cm-adm-ck"><input type="checkbox" id="ck-all" aria-label="Select all comments on this page"></th>
          <th scope="col">Author</th><th scope="col">Comment</th><th scope="col">Story</th><th scope="col">Status</th><th scope="col">Reports</th><th scope="col">Date</th><th scope="col">Actions</th>
        </tr></thead>
        <tbody>
        <?php if ($rows === []): ?>
          <tr><td colspan="8" style="text-align:center;padding:32px;color:var(--muted)">No comments here.</td></tr>
        <?php else: foreach ($rows as $c): $cid = (int) $c['id']; ?>
          <tr id="row-<?= $cid ?>">
            <td class="cm-adm-ck"><input type="checkbox" name="ids[]" value="<?= $cid ?>" aria-label="Select comment <?= $cid ?> by <?= e((string) ($c['author'] ?: 'Guest')) ?>"></td>
            <td><div style="font-weight:600"><?= e((string) ($c['author'] ?: 'Guest')) ?><?= $c['user_id'] ? ' <span class="pill">Staff</span>' : '' ?></div>
              <div class="cm-adm-small"><?= e((string) $c['guest_email']) ?></div>
              <div class="cm-adm-small">IP <?= e((string) ($c['ip_address'] ?? '—')) ?></div></td>
            <td class="cm-adm-body">
              <?php if ($c['parent_id']): ?><div class="cm-adm-small"><i class="fa-solid fa-reply" aria-hidden="true"></i> Reply to <?= e((string) ($c['parent_author'] ?: 'Guest')) ?>: “<?= e(mb_strimwidth((string) $c['parent_body'], 0, 60, '…')) ?>”</div><?php endif; ?>
              <div><?= e(mb_strimwidth((string) $c['body'], 0, 220, '…')) ?></div>
              <div class="cm-adm-small">#<?= $cid ?><?= (int) $c['replies'] > 0 ? ' · ' . (int) $c['replies'] . ' repl' . ((int) $c['replies'] === 1 ? 'y' : 'ies') : '' ?><?= (int) $c['likes'] > 0 ? ' · ' . (int) $c['likes'] . ' like' . ((int) $c['likes'] === 1 ? '' : 's') : '' ?><?= $c['edited_at'] ? ' · edited' : '' ?></div>
              <details class="cm-adm-edit"><summary>Edit text</summary>
                <label class="sr-only" for="edit-<?= $cid ?>">Comment text</label>
                <textarea id="edit-<?= $cid ?>" name="body" rows="4" form="edit-form-<?= $cid ?>"><?= e((string) $c['body']) ?></textarea>
                <button class="btn sm" type="submit" form="edit-form-<?= $cid ?>"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save text</button>
              </details>
            </td>
            <td><a href="<?= e($qs(['article' => (int) $c['article_id'], 'page' => null])) ?>" style="color:inherit;font-size:var(--fs-sm)" title="Show only comments on this story"><?= e(mb_strimwidth((string) $c['article_title'], 0, 50, '…')) ?></a>
              <div class="cm-adm-small"><a href="<?= e(article_url((string) $c['article_slug'])) ?><?= $c['status'] === 'approved' ? '#comment-' . $cid : '#comments' ?>" target="_blank" rel="noopener">View story<span class="sr-only"> (opens in a new tab)</span></a></div></td>
            <td><?= $pill((string) $c['status']) ?></td>
            <td><?= (int) $c['reports'] > 0 ? '<a class="pill p-rej" href="' . e($qs(['view' => $cid])) . '#thread-h"><i class="fa-solid fa-flag" aria-hidden="true"></i>' . (int) $c['reports'] . '</a>' : '<span class="muted">0</span>' ?></td>
            <td style="white-space:nowrap"><?= e(fmt_date((string) $c['created_at'], 'M j, Y')) ?><div class="cm-adm-small"><?= e(fmt_date((string) $c['created_at'], 'g:i A')) ?></div></td>
            <td><div class="cm-adm-acts">
              <?php foreach ($actionsFor($c) as $a): [$l, $ic] = $actLabel[$a]; ?>
              <button type="submit" form="act-form-<?= $cid ?>" name="action" value="<?= $a ?>" class="btn sm <?= $a === 'delete' ? 'danger' : 'ghost' ?>"<?= $a === 'delete' ? ' data-confirm="Delete this comment? Replies stay and show “This comment has been removed.”"' : '' ?>><i class="fa-solid <?= $ic ?>" aria-hidden="true"></i><?= $l ?><span class="sr-only"> comment <?= $cid ?></span></button>
              <?php endforeach; ?>
              <a class="btn sm ghost" href="<?= e($qs(['view' => $cid, 'page' => $res['page'] > 1 ? $res['page'] : null])) ?>#thread-h"><i class="fa-solid fa-comments" aria-hidden="true"></i>Conversation<span class="sr-only"> for comment <?= $cid ?></span></a>
            </div></td>
          </tr>
        <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </form>
  <?php foreach ($rows as $c): $cid = (int) $c['id']; ?>
  <form method="post" id="act-form-<?= $cid ?>" hidden><?= csrf_field() ?><input type="hidden" name="id" value="<?= $cid ?>"><input type="hidden" name="return" value="<?= e($self) ?>"></form>
  <form method="post" id="edit-form-<?= $cid ?>" hidden class="cm-edit-form" data-id="<?= $cid ?>"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $cid ?>"><input type="hidden" name="action" value="edit"><input type="hidden" name="return" value="<?= e($self) ?>"></form>
  <?php endforeach; ?>

  <?php if ($res['pages'] > 1): ?>
  <nav class="cm-adm-pager" aria-label="Pagination">
    <span class="muted"><?= number_format(($res['page'] - 1) * $res['per'] + 1) ?>–<?= number_format(min($res['total'], $res['page'] * $res['per'])) ?> of <?= number_format($res['total']) ?></span>
    <?php if ($res['page'] > 1): ?><a class="btn sm ghost" href="<?= e($qs(['page' => $res['page'] - 1])) ?>" rel="prev"><i class="fa-solid fa-chevron-left" aria-hidden="true"></i>Previous</a><?php endif; ?>
    <span aria-current="page" class="btn sm">Page <?= $res['page'] ?> of <?= $res['pages'] ?></span>
    <?php if ($res['page'] < $res['pages']): ?><a class="btn sm ghost" href="<?= e($qs(['page' => $res['page'] + 1])) ?>" rel="next">Next<i class="fa-solid fa-chevron-right" aria-hidden="true"></i></a><?php endif; ?>
  </nav>
  <?php endif; ?>
</div>

<script>
(function () {
  var all = document.getElementById('ck-all');
  var boxes = function () { return document.querySelectorAll('#cm-bulk input[name="ids[]"]'); };
  var out = document.getElementById('bulk-n');
  var sync = function () {
    var n = Array.prototype.filter.call(boxes(), function (b) { return b.checked; }).length;
    out.textContent = n ? n + ' selected' : '';
    if (all) { all.checked = n > 0 && n === boxes().length; all.indeterminate = n > 0 && n < boxes().length; }
  };
  if (all) { all.addEventListener('change', function () { boxes().forEach(function (b) { b.checked = all.checked; }); sync(); }); }
  document.getElementById('cm-bulk').addEventListener('change', function (e) { if (e.target.name === 'ids[]') { sync(); } });
  document.getElementById('cm-bulk').addEventListener('submit', function (e) {
    if (e.submitter && e.submitter.form !== this) { return; }
    if (!document.getElementById('bulk-action').value) { e.preventDefault(); out.textContent = 'Choose an action first.'; document.getElementById('bulk-action').focus(); }
  });
})();
</script>
<?php require __DIR__ . '/includes/foot.php';
