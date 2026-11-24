<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';

use App\Articles;

$status = (string) ($_GET['status'] ?? '');
$q      = trim((string) ($_GET['q'] ?? ''));
$valid  = array_merge([''], array_keys(App\Workflow::STATUSES));
if (!in_array($status, $valid, true)) {
    $status = '';
}

// Approve / reject a reporter's pending article (editors & admins only).
$canApprove = App\Auth::can('verify');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['review'])) {
    csrf_check();
    $_SESSION['_admin_flash'] = admin_review_action((int) ($_POST['id'] ?? 0), (string) $_POST['review'], (string) ($_POST['note'] ?? ''));
    redirect(query_url(base_url('admin/articles.php')));
}

$authorId = App\Auth::isContributor() ? (int) App\Auth::id() : 0;
$sort = in_array($_GET['sort'] ?? '', ['title', 'status', 'views', 'likes', 'shares', 'comments', 'published_at', 'created_at'], true) ? (string) $_GET['sort'] : 'created_at';
$dir  = ($_GET['dir'] ?? '') === 'asc' ? 'asc' : 'desc';
$total   = Articles::adminCount($status, $q, $authorId);
$pg      = paginate($total, 20, [10, 20, 50, 100]);
$page    = $pg['page'];
$perPage = $pg['per_page'];
$rows    = Articles::adminList($perPage, $pg['offset'], $status, $q, $authorId, $sort, $dir);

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

$bulk       = bulk_resource('articles');
$bulkStates = bulk_states($bulk, $rowIds);

$flash = $_SESSION['_admin_flash'] ?? null;
$flashErr = $_SESSION['_admin_flash_err'] ?? null;
unset($_SESSION['_admin_flash'], $_SESSION['_admin_flash_err']);

$adminTitle  = 'All News';
$adminActive = 'articles';
require __DIR__ . '/includes/head.php';

$statusPill = static fn (string $s): string => App\Workflow::pill($s);
$counts = [];
foreach (App\Database::select('SELECT a.status, COUNT(*) n FROM articles a' . ($authorId > 0 ? ' WHERE ' . App\Collab\Access::memberSql($authorId) : '') . ' GROUP BY a.status') as $cr) { $counts[(string) $cr['status']] = (int) $cr['n']; }
$qs = static fn (array $extra): string => '?' . http_build_query(array_merge(['status' => $status, 'q' => $q, 'sort' => $sort, 'dir' => $dir], $extra));
/* a sortable column header; $icon: a narrow count column shows an icon (its name stays for screen readers, as the
   tooltip, and as text in the phone "Sort by" strip) */
$sortTh = static function (string $col, string $label, string $icon = '') use ($status, $q, $sort, $dir): string {
    $nextDir = ($sort === $col && $dir === 'asc') ? 'desc' : 'asc';
    $arrow   = $sort === $col ? ' <i class="fa-solid ' . ($dir === 'asc' ? 'fa-sort-up' : 'fa-sort-down') . '" aria-hidden="true"></i><span class="sr-only">' . ($dir === 'asc' ? '(ascending)' : '(descending)') . '</span>' : ' <i class="fa-solid fa-sort" aria-hidden="true" style="opacity:.35"></i>';
    $url     = query_url('articles.php', ['sort' => $col, 'dir' => $nextDir, 'page' => null]);
    $text = $icon !== '' ? '<i class="fa-solid ' . e($icon) . ' th-ico" aria-hidden="true"></i><span class="th-lbl">' . e($label) . '</span>' : e($label);
    return '<a href="' . e($url) . '"' . ($icon !== '' ? ' title="' . e($label) . '"' : '') . ' style="color:inherit;text-decoration:none;white-space:nowrap">' . $text . $arrow . '</a>';
};
?>
<div class="page-head">
  <div><h1>All News</h1><p><?= number_format($total) ?> article<?= $total === 1 ? '' : 's' ?></p></div>
  <a class="btn" href="article-edit.php"><i class="fa-solid fa-plus" aria-hidden="true"></i> Add New Article</a>
</div>

<?php if ($flash !== null): ?>
<div class="alert alert-success"><?= e((string) $flash) ?></div>
<?php endif; ?>
<?php if ($flashErr !== null): ?>
<div class="alert alert-danger"><?= e((string) $flashErr) ?></div>
<?php endif; ?>

<?= bulk_toolbar($bulk, ['status' => $status, 'q' => $q], $total) ?>

<div class="panel">
  <div class="panel-head" style="gap:12px;flex-wrap:wrap;align-items:center">
    <div style="display:flex;gap:8px;flex-wrap:wrap">
      <?php foreach (['' => 'All'] + App\Workflow::STATUSES as $val => $lbl): $cnt = $val === '' ? array_sum($counts) - ($counts['trash'] ?? 0) : ($counts[$val] ?? 0); if ($val !== '' && $cnt === 0 && $status !== $val) { continue; } ?>
      <a href="<?= e(query_url('articles.php', ['status' => $val, 'page' => null])) ?>" class="btn sm<?= $status === $val ? '' : ' ghost' ?>"<?= $status === $val ? ' aria-current="page"' : '' ?>><?= e($lbl) ?> <span class="cnt"><?= number_format($cnt) ?></span></a>
      <?php endforeach; ?>
    </div>
    <form method="get" action="articles.php" id="newsSearchForm" role="search" class="list-search">
      <input type="hidden" name="status" value="<?= e($status) ?>">
      <?php foreach (['sort' => $sort, 'dir' => $dir, 'per_page' => $perPage !== 20 ? $perPage : ''] as $hk => $hv): if ((string) $hv === '') { continue; } ?><input type="hidden" name="<?= $hk ?>" value="<?= e((string) $hv) ?>"><?php endforeach; ?>
      <label class="search-field"><span class="sr-only">Search articles</span><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
        <input id="newsSearch" type="search" name="q" value="<?= e($q) ?>" placeholder="Search title…" autocomplete="off"></label>
    </form>
    <div class="col-toggle">
      <button type="button" class="btn ghost" id="colToggleBtn" title="Show / hide columns" style="padding:8px 12px;gap:8px">
        <i class="fa-solid fa-table-columns" aria-hidden="true"></i> Columns
      </button>
      <div class="col-menu" id="colMenu" hidden>
        <strong>Show columns</strong>
        <label><input type="checkbox" data-col="4"> Category</label>
        <label><input type="checkbox" data-col="5"> Author</label>
        <label><input type="checkbox" data-col="6"> Status</label>
        <label><input type="checkbox" data-col="7"> Views</label>
        <label><input type="checkbox" data-col="8"> Likes</label>
        <label><input type="checkbox" data-col="9"> Shares</label>
        <label><input type="checkbox" data-col="10"> Comments</label>
        <label><input type="checkbox" data-col="11"> Date</label>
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
      var KEY = 'top-admin-news-cols-v2', hidden = {};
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
    <table class="tbl-cards" aria-label="News articles">
      <thead><tr><?php if ($bulk !== null): ?><th scope="col" class="bulk-cell"><?= bulk_check_all('Select every article on this page') ?></th><?php endif; ?><th scope="col" class="col-sn" style="width:44px">#</th><th scope="col"><?= $sortTh('title', 'Title') ?></th><th scope="col">Category</th><th scope="col">Author</th><th scope="col"><?= $sortTh('status', 'Status') ?></th><th scope="col" class="col-num"><?= $sortTh('views', 'Views', 'fa-eye') ?></th><th scope="col" class="col-num"><?= $sortTh('likes', 'Likes', 'fa-heart') ?></th><th scope="col" class="col-num"><?= $sortTh('shares', 'Shares', 'fa-share-nodes') ?></th><th scope="col" class="col-num"><?= $sortTh('comments', 'Comments', 'fa-comment') ?></th><th scope="col" class="col-fit"><?= $sortTh('created_at', 'Date') ?></th><th scope="col" class="col-fit">Action</th></tr></thead>
      <tbody>
      <?php if ($rows === []): ?>
        <tr><td colspan="<?= $bulk !== null ? 12 : 11 ?>" class="tbl-empty"><?= $status === 'trash' ? 'The Trash is empty.' : 'No articles found.' ?></td></tr>
      <?php else: $sn = ($page - 1) * $perPage; foreach ($rows as $a): $sn++; ?>
        <tr>
          <?php if ($bulk !== null): ?><td class="bulk-cell"><?= bulk_check($bulk, (int) $a['id'], $bulkStates, (string) $a['title']) ?></td><?php endif; ?>
          <td class="cell-sn" style="color:var(--muted);font-size:var(--fs-sm)"><?= $sn ?></td>
          <td class="cell-main"><div class="t-title" style="display:flex;align-items:center;gap:12px">
            <img src="<?= e(article_image($a)) ?>" alt="" width="54" height="38" loading="lazy" decoding="async" style="flex:0 0 auto;width:54px;height:38px;object-fit:cover;border-radius:0;background:#e9ecef">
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
          <td class="col-num"><?= $a['views'] ? number_format((int) $a['views']) : '—' ?></td>
          <td class="col-num"><?= number_format((int) ($a['likes'] ?? 0)) ?></td>
          <td class="col-num"><?= number_format((int) ($a['shares'] ?? 0)) ?></td>
          <td class="col-num"><?= number_format((int) ($a['comment_count'] ?? 0)) ?></td>
          <td class="nowrap col-fit"><?= e(fmt_date($a['published_at'] ?: $a['created_at'], 'M j, Y')) ?></td>
          <td class="col-fit"><div class="row-act">
            <a title="<?= $a['status'] === 'published' ? 'View' : 'Preview (unpublished)' ?>" aria-label="<?= $a['status'] === 'published' ? 'View' : 'Preview (unpublished)' ?>" target="_blank" rel="noopener" href="<?= e(article_url($a['slug']) . ($a['status'] === 'published' ? '' : '?preview=1')) ?>"><i class="fa-solid fa-eye" aria-hidden="true"></i></a>
            <a title="Edit" aria-label="Edit" href="article-edit.php?id=<?= (int) $a['id'] ?>"><i class="fa-solid fa-pen" aria-hidden="true"></i></a>
            <?php if ($canApprove && $a['status'] === 'pending'): ?><?= review_buttons((int) $a['id'], 'review') ?><?php endif; ?>
            <?php if ($a['status'] === 'trash'): ?>
            <form method="post" action="article-delete.php" style="display:inline" data-confirm="<?= e('Delete “' . $a['title'] . '” permanently? This cannot be undone.') ?>">
              <?= csrf_field() ?>
              <input type="hidden" name="id" value="<?= (int) $a['id'] ?>"><input type="hidden" name="mode" value="delete"><input type="hidden" name="back" value="<?= e(query_url('articles.php')) ?>">
              <button type="submit" title="Delete permanently" aria-label="Delete permanently" style="color:var(--danger)"><i class="fa-solid fa-trash-can" aria-hidden="true"></i></button>
            </form>
            <?php else: ?>
            <form method="post" action="article-delete.php" style="display:inline" data-confirm="<?= e('Move “' . $a['title'] . '” to the Trash? It can be restored from the Trash.') ?>">
              <?= csrf_field() ?>
              <input type="hidden" name="id" value="<?= (int) $a['id'] ?>"><input type="hidden" name="mode" value="trash"><input type="hidden" name="back" value="<?= e(query_url('articles.php')) ?>">
              <button type="submit" title="Move to Trash" aria-label="Move to Trash" style="color:var(--muted)"><i class="fa-solid fa-trash" aria-hidden="true"></i></button>
            </form>
            <?php endif; ?>
          </div></td>
        </tr>
      <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?= admin_pager_bar($pg, 'articles.php', 'articles') ?>
<?php require __DIR__ . '/includes/foot.php';
