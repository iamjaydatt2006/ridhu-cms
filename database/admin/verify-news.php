<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Articles;

// Approval is for admins and editors only.
Auth::requirePermission('verify');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $id     = (int) ($_POST['id'] ?? 0);
    $action = (string) ($_POST['action'] ?? '');
    $msg    = '';
    if ($id > 0) {
        if ($action === 'approve')     { Articles::setStatus($id, 'published'); App\IndexNow::notifyArticle($id); $msg = 'Article approved &amp; published.'; }
        elseif ($action === 'reject')  { Articles::setStatus($id, 'draft');     $msg = 'Article sent back to the reporter as draft.'; }
    }
    $_SESSION['_admin_flash'] = $msg;
    redirect(base_url('admin/verify-news.php'));
}

$rows  = Articles::adminList(100, 0, 'pending', '');
$total = Articles::adminCount('pending');

// All categories per pending article (primary + extras) for the Category column.
$catsByArticle = [];
$vIds = array_map(static fn ($r) => (int) $r['id'], $rows);
if ($vIds !== []) {
    $in = implode(',', array_fill(0, count($vIds), '?'));
    foreach (App\Database::select("SELECT ac.article_id, c.name, c.color FROM article_category ac JOIN categories c ON c.id = ac.category_id WHERE ac.article_id IN ($in) ORDER BY c.position", $vIds) as $pc) {
        $catsByArticle[(int) $pc['article_id']][] = ['name' => (string) $pc['name'], 'color' => (string) $pc['color']];
    }
}

$flash = $_SESSION['_admin_flash'] ?? null;
unset($_SESSION['_admin_flash']);

$adminTitle  = 'Verify News';
$adminActive = 'verify';
require __DIR__ . '/includes/head.php';
?>
<div class="page-head">
  <div><h1>Verify News</h1><p><?= $total ?> article<?= $total === 1 ? '' : 's' ?> awaiting approval</p></div>
</div>

<?php if ($flash !== null && $flash !== ''): ?>
<div class="alert alert-success"><?= $flash ?></div>
<?php endif; ?>

<div class="panel">
  <div class="panel-body tbl-wrap">
    <table>
      <thead><tr><th scope="col">Title</th><th scope="col">Category</th><th scope="col">Reporter</th><th scope="col">Submitted</th><th scope="col">Action</th></tr></thead>
      <tbody>
      <?php if ($rows === []): ?>
        <tr><td colspan="5" style="text-align:center;padding:32px;color:var(--muted)">Nothing pending review. All caught up &#127881;</td></tr>
      <?php else: foreach ($rows as $a): ?>
        <tr>
          <td><div class="t-title"><a href="article-edit.php?id=<?= (int) $a['id'] ?>" style="color:inherit"><?= e($a['title']) ?></a></div></td>
          <td><?php
            $vcats = [(string) $a['category_name']];
            foreach ($catsByArticle[(int) $a['id']] ?? [] as $xc) {
                if (strcasecmp((string) $xc['name'], (string) $a['category_name']) !== 0) { $vcats[] = (string) $xc['name']; }
            }
          ?><span style="font-size:var(--fs-sm);line-height:1.5"><?= e(implode(', ', $vcats)) ?></span></td>
          <td><?= e($a['author_name']) ?></td>
          <td><?= e(fmt_date($a['created_at'], 'M j, Y')) ?></td>
          <td><div class="row-act">
            <a title="Review" aria-label="Review" href="article-edit.php?id=<?= (int) $a['id'] ?>"><i class="fa-solid fa-eye" aria-hidden="true"></i></a>
            <form method="post" style="display:inline">
              <?= csrf_field() ?>
              <input type="hidden" name="id" value="<?= (int) $a['id'] ?>">
              <input type="hidden" name="action" value="approve">
              <button type="submit" class="ok" title="Approve &amp; publish" aria-label="Approve &amp; publish"><i class="fa-solid fa-check" aria-hidden="true"></i></button>
            </form>
            <form method="post" style="display:inline" onsubmit="return confirm('Send this back to the reporter as a draft?');">
              <?= csrf_field() ?>
              <input type="hidden" name="id" value="<?= (int) $a['id'] ?>">
              <input type="hidden" name="action" value="reject">
              <button type="submit" class="del" title="Reject (back to draft)" aria-label="Reject (back to draft)"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
            </form>
          </div></td>
        </tr>
      <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
</div>
<?php require __DIR__ . '/includes/foot.php';
