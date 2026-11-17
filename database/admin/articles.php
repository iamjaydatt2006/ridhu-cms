<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';

use App\Articles;

$status = (string) ($_GET['status'] ?? '');
$q      = trim((string) ($_GET['q'] ?? ''));
$valid  = ['', 'published', 'draft', 'pending', 'scheduled', 'trash'];
if (!in_array($status, $valid, true)) {
    $status = '';
}

// Approve / reject a reporter's pending article (editors & admins only).
$canApprove = App\Auth::can('verify');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['review'])) {
    csrf_check();
    if ($canApprove && ($aid = (int) ($_POST['id'] ?? 0)) > 0) {
        if ($_POST['review'] === 'approve')    { Articles::setStatus($aid, 'published'); App\IndexNow::notifyArticle($aid); $_SESSION['_admin_flash'] = 'Article approved & published.'; }
        elseif ($_POST['review'] === 'reject') { Articles::setStatus($aid, 'draft');     $_SESSION['_admin_flash'] = 'Article rejected — sent back to draft.'; }
    }
    $qs = array_filter(['status' => $status, 'q' => $q]);
    redirect(base_url('admin/articles.php') . ($qs ? '?' . http_build_query($qs) : ''));
}

$perPage = 20;
$page    = max(1, (int) ($_GET['page'] ?? 1));
$authorId = App\Auth::isContributor() ? (int) App\Auth::id() : 0;
$sort = in_array($_GET['sort'] ?? '', ['title', 'status', 'views', 'likes', 'shares', 'comments', 'published_at', 'created_at'], true) ? (string) $_GET['sort'] : 'created_at';
$dir  = ($_GET['dir'] ?? '') === 'asc' ? 'asc' : 'desc';
$total   = Articles::adminCount($status, $q, $authorId);
$pages   = max(1, (int) ceil($total / $perPage));
$page    = min($page, $pages);
$rows    = Articles::adminList($perPage, ($page - 1) * $perPage, $status, $q, $authorId, $sort, $dir);

// All categories per article (primary + extras from the pivot) for the Category column.
$catsByArticle = [];
$rowIds = array_map(static fn ($r) => (int) $r['id'], $rows);
if ($rowIds !== []) {
    $in  = implode(',', array_fill(0, count($rowIds), '?'));
    $pcs = App\Database::select(
        "SELECT ac.article_id, c.name, c.color FROM article_category ac
         JOIN categories c ON c.id = ac.category_id
         WHERE ac.article_id IN ($in) ORDER BY c.position",
        $rowIds
    );
    foreach ($pcs as $pc) {
        $catsByArticle[(int) $pc['article_id']][] = ['name' => (string) $pc['name'], 'color' => (string) $pc['color']];
    }
}

$flash = $_SESSION['_admin_flash'] ?? null;
unset($_SESSION['_admin_flash']);

$adminTitle  = 'All News';
$adminActive = 'articles';
require __DIR__ . '/includes/head.php';

$statusPill = static fn (string $s): string => match ($s) {
    'published' => '<span class="pill p-pub">Published</span>',
    'pending'   => '<span class="pill p-pend">Review</span>',
    'draft'     => '<span class="pill p-draft">Draft</span>',
    default     => '<span class="pill">' . e(ucfirst($s)) . '</span>',
};
$qs = static fn (array $extra): string => '?' . http_build_query(array_merge(['status' => $status, 'q' => $q, 'sort' => $sort, 'dir' => $dir], $extra));
$sortTh = static function (string $col, string $label) use ($status, $q, $sort, $dir): string {
    $nextDir = ($sort === $col && $dir === 'asc') ? 'desc' : 'asc';
    $arrow   = $sort === $col ? ' <i class="fa-solid ' . ($dir === 'asc' ? 'fa-sort-up' : 'fa-sort-down') . '" aria-hidden="true"></i><span class="sr-only">' . ($dir === 'asc' ? '(ascending)' : '(descending)') . '</span>' : ' <i class="fa-solid fa-sort" aria-hidden="true" style="opacity:.35"></i>';
    $url     = '?' . http_build_query(['status' => $status, 'q' => $q, 'sort' => $col, 'dir' => $nextDir]);
    return '<a href="' . e($url) . '" style="color:inherit;text-decoration:none;white-space:nowrap">' . e($label) . $arrow . '</a>';
};
?>
<div class="page-head">
  <div><h1>All News</h1><p><?= number_format($total) ?> article<?= $total === 1 ? '' : 's' ?></p></div>
  <a class="btn" href="article-edit.php"><i class="fa-solid fa-plus" aria-hidden="true"></i> Add New Article</a>
</div>

<?php if ($flash !== null): ?>
<div class="alert alert-success"><?= e((string) $flash) ?></div>
<?php endif; ?>

<div class="panel">
  <div class="panel-head" style="gap:12px;flex-wrap:wrap;align-items:center">
    <div style="display:flex;gap:8px;flex-wrap:wrap">
      <?php foreach (['' => 'All', 'published' => 'Published', 'draft' => 'Draft', 'pending' => 'Pending', 'scheduled' => 'Scheduled', 'trash' => 'Trash'] as $val => $lbl): ?>
      <a href="?status=<?= e($val) ?><?= $q !== '' ? '&q=' . urlencode($q) : '' ?>" class="btn sm<?= $status === $val ? '' : ' ghost' ?>"><?= e($lbl) ?></a>
      <?php endforeach; ?>
    </div>
    <form method="get" action="articles.php" id="newsSearchForm" role="search" style="margin-left:auto;flex:0 1 280px;min-width:0">
      <input type="hidden" name="status" value="<?= e($status) ?>">
      <label class="search-field"><span class="sr-only">Search articles</span><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
        <input id="newsSearch" type="search" name="q" value="<?= e($q) ?>" placeholder="Search title…" autocomplete="off"></label>
    </form>
    <div class="col-toggle">
      <button type="button" class="btn ghost" id="colToggleBtn" title="Show / hide columns" style="padding:8px 12px;gap:8px">
        <i class="fa-solid fa-table-columns" aria-hidden="true"></i> Columns
      </button>
      <div class="col-menu" id="colMenu" hidden>
        <strong>Show columns</strong>
        <label><input type="checkbox" data-col="3"> Category</label>
        <label><input type="checkbox" data-col="4"> Author</label>
        <label><input type="checkbox" data-col="5"> Status</label>
        <label><input type="checkbox" data-col="6"> Views</label>
        <label><input type="checkbox" data-col="7"> Likes</label>
        <label><input type="checkbox" data-col="8"> Shares</label>
        <label><input type="checkbox" data-col="9"> Comments</label>
        <label><input type="checkbox" data-col="10"> Date</label>
      </div>
    </div>
    <script>
    (function(){
      var f = document.getElementById('newsSearchForm'), i = document.getElementById('newsSearch');
      if(!f || !i) return;
      if (i.value){ i.focus(); var v = i.value; i.value=''; i.value=v; }   /* restore cursor after auto-search reload */
      var t; i.addEventListener('input', function(){ clearTimeout(t); t = setTimeout(function(){ f.submit(); }, 450); });
    })();
    /* column show/hide (persisted) — run after DOM so the table exists */
    document.addEventListener('DOMContentLoaded', function(){
      var table = document.querySelector('.panel table');
      var btn = document.getElementById('colToggleBtn'), menu = document.getElementById('colMenu');
      if(!table || !btn || !menu) return;
      var KEY = 'top-admin-news-cols', hidden = {};
      try { hidden = JSON.parse(localStorage.getItem(KEY) || '{}') || {}; } catch(e){}
      function apply(n, show){ table.querySelectorAll('tr > :nth-child(' + n + ')').forEach(function(c){ c.style.display = show ? '' : 'none'; }); }
      menu.querySelectorAll('input[data-col]').forEach(function(cb){
        var n = cb.getAttribute('data-col'); cb.checked = !hidden[n]; apply(n, cb.checked);
        cb.addEventListener('change', function(){
          apply(n, cb.checked);
          if(cb.checked){ delete hidden[n]; } else { hidden[n] = 1; }
          try { localStorage.setItem(KEY, JSON.stringify(hidden)); } catch(e){}
        });
      });
      btn.addEventListener('click', function(e){ e.stopPropagation(); menu.hidden = !menu.hidden; });
      document.addEventListener('click', function(e){ if(!menu.contains(e.target) && !btn.contains(e.target)) menu.hidden = true; });
    });
    </script>
  </div>
  <div class="panel-body tbl-wrap">
    <table>
      <thead><tr><th scope="col" style="width:44px">#</th><th scope="col"><?= $sortTh('title', 'Title') ?></th><th scope="col">Category</th><th scope="col">Author</th><th scope="col"><?= $sortTh('status', 'Status') ?></th><th scope="col"><?= $sortTh('views', 'Views') ?></th><th scope="col"><?= $sortTh('likes', 'Likes') ?></th><th scope="col"><?= $sortTh('shares', 'Shares') ?></th><th scope="col"><?= $sortTh('comments', 'Comments') ?></th><th scope="col"><?= $sortTh('created_at', 'Date') ?></th><th scope="col">Action</th></tr></thead>
      <tbody>
      <?php if ($rows === []): ?>
        <tr><td colspan="11" style="text-align:center;padding:32px;color:var(--muted)">No articles found.</td></tr>
      <?php else: $sn = ($page - 1) * $perPage; foreach ($rows as $a): $sn++; ?>
        <tr>
          <td style="color:var(--muted);font-size:var(--fs-sm)"><?= $sn ?></td>
          <td><div class="t-title" style="display:flex;align-items:center;gap:12px">
            <a href="article-edit.php?id=<?= (int) $a['id'] ?>" tabindex="-1" aria-hidden="true" style="flex:0 0 auto;line-height:0"><img src="<?= e(article_image($a)) ?>" alt="" loading="lazy" style="width:54px;height:38px;object-fit:cover;border-radius:0;background:#e9ecef"></a>
            <a href="article-edit.php?id=<?= (int) $a['id'] ?>" style="color:inherit"><?= e($a['title']) ?></a>
          </div></td>
          <td><?php
            $cats = [(string) $a['category_name']];
            foreach ($catsByArticle[(int) $a['id']] ?? [] as $xc) {
                if (strcasecmp((string) $xc['name'], (string) $a['category_name']) !== 0) { $cats[] = (string) $xc['name']; }
            }
          ?><span style="font-size:var(--fs-sm);line-height:1.5"><?= e(implode(', ', $cats)) ?></span></td>
          <td><?= e($a['author_name']) ?></td>
          <td><?= $statusPill($a['status']) ?></td>
          <td><?= $a['views'] ? number_format((int) $a['views']) : '—' ?></td>
          <td><?= number_format((int) ($a['likes'] ?? 0)) ?></td>
          <td><?= number_format((int) ($a['shares'] ?? 0)) ?></td>
          <td><?= number_format((int) ($a['comment_count'] ?? 0)) ?></td>
          <td class="nowrap"><?= e(fmt_date($a['published_at'] ?: $a['created_at'], 'M j, Y')) ?></td>
          <td><div class="row-act">
            <a title="<?= $a['status'] === 'published' ? 'View' : 'Preview (unpublished)' ?>" aria-label="<?= $a['status'] === 'published' ? 'View' : 'Preview (unpublished)' ?>" target="_blank" rel="noopener" href="<?= e(article_url($a['slug']) . ($a['status'] === 'published' ? '' : '?preview=1')) ?>"><i class="fa-solid fa-eye" aria-hidden="true"></i></a>
            <a title="Edit" aria-label="Edit" href="article-edit.php?id=<?= (int) $a['id'] ?>"><i class="fa-solid fa-pen" aria-hidden="true"></i></a>
            <?php if ($canApprove && $a['status'] === 'pending'): ?>
            <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $a['id'] ?>"><button type="submit" name="review" value="approve" class="ok" title="Approve &amp; publish" aria-label="Approve &amp; publish"><i class="fa-solid fa-check" aria-hidden="true"></i></button></form>
            <form method="post" style="display:inline" onsubmit="return confirm('Reject this article? It will be sent back to draft.');"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $a['id'] ?>"><button type="submit" name="review" value="reject" class="del" title="Reject (back to draft)" aria-label="Reject (back to draft)"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button></form>
            <?php endif; ?>
            <form method="post" action="article-delete.php" style="display:inline" onsubmit="return confirm('Delete &quot;<?= e(addslashes($a['title'])) ?>&quot;? This cannot be undone.');">
              <?= csrf_field() ?>
              <input type="hidden" name="id" value="<?= (int) $a['id'] ?>">
              <button type="submit" title="Delete" aria-label="Delete" style="color:var(--muted)"><i class="fa-solid fa-trash" aria-hidden="true"></i></button>
            </form>
          </div></td>
        </tr>
      <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php if ($pages > 1): ?>
<div class="dyn-pager" style="margin-top:20px">
  <?php for ($p = 1; $p <= $pages; $p++): ?>
    <?php if ($p === $page): ?><span class="cur"><?= $p ?></span>
    <?php else: ?><a href="<?= e($qs(['page' => $p])) ?>"><?= $p ?></a><?php endif; ?>
  <?php endfor; ?>
</div>
<?php endif; ?>
<?php require __DIR__ . '/includes/foot.php';
