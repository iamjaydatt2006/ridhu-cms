<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Users;
use App\Articles;

Auth::requireRole('admin');

$id = (int) ($_GET['id'] ?? 0);
$u  = $id > 0 ? Users::find($id) : null;

if ($u === null) {
    $_SESSION['_admin_flash'] = 'User not found.';
    redirect(base_url('admin/reporters.php'));
}

$total    = Articles::countByAuthor($id);
$articles = Articles::byAuthor($id, 25, 0);
$avatar   = (string) ($u['avatar'] ?? '');
$desig    = (string) ($u['designation'] ?: ucfirst((string) $u['role']));

$adminTitle  = 'Author — ' . $u['name'];
$adminActive = 'reporters';
require __DIR__ . '/includes/head.php';
?>
<div class="page-head">
  <div><h1>Author details</h1><p>Profile &amp; published articles</p></div>
  <div style="display:flex;gap:8px">
    <a class="btn ghost" href="reporters.php"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i>Back</a>
    <a class="btn" href="reporter-edit.php?id=<?= (int) $u['id'] ?>"><i class="fa-solid fa-pen" aria-hidden="true"></i>Edit</a>
  </div>
</div>

<div class="author-grid">
  <!-- Profile card -->
  <div class="panel">
    <div class="panel-body pad" style="text-align:center">
      <div style="width:96px;height:96px;border-radius:50%;margin:4px auto 12px;overflow:hidden;background:var(--brand);display:grid;place-items:center;color:#fff;font-size:var(--fs-h1);font-weight:800">
        <?php if ($avatar !== ''): ?><img src="<?= e($avatar) ?>" alt="<?= e($u['name']) ?>" title="<?= e($u['name']) ?>" style="width:100%;height:100%;object-fit:cover">
        <?php else: ?><?= e(mb_strtoupper(mb_substr((string) $u['name'], 0, 1))) ?><?php endif; ?>
      </div>
      <h3 style="margin:0 0 2px;font-size:var(--fs-h4)"><?= e($u['name']) ?></h3>
      <div style="color:var(--muted);font-size:var(--fs-sm);margin-bottom:8px"><?= e($desig) ?></div>
      <span class="pill"><?= e(ucfirst((string) $u['role'])) ?></span>
      <?= ($u['status'] ?? 'active') === 'active' ? '<span class="pill p-pub">Active</span>' : '<span class="pill p-draft">Suspended</span>' ?>
      <div style="text-align:left;margin-top:16px;font-size:var(--fs-sm);line-height:1.9;border-top:1px solid var(--line);padding-top:12px">
        <div><b>Email:</b> <?= e($u['email']) ?></div>
        <div><b>Username:</b> @<?= e($u['username']) ?></div>
        <div><b>Articles:</b> <?= (int) $total ?></div>
        <?php if (!empty($u['social_twitter'])): ?><div><b>Twitter:</b> <a href="<?= e($u['social_twitter']) ?>" target="_blank" rel="noopener">link</a></div><?php endif; ?>
        <?php if (!empty($u['social_fb'])): ?><div><b>Facebook:</b> <a href="<?= e($u['social_fb']) ?>" target="_blank" rel="noopener">link</a></div><?php endif; ?>
      </div>
      <?php if (!empty($u['bio'])): ?>
      <p style="text-align:left;font-size:var(--fs-md);line-height:1.6;color:var(--ink);margin-top:12px"><?= e($u['bio']) ?></p>
      <?php endif; ?>
      <a class="btn ghost" style="margin-top:16px;width:100%;justify-content:center" href="<?= e(author_url((string) $u['username'])) ?>" target="_blank">View public profile <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>
    </div>
  </div>

  <!-- Their articles -->
  <div class="panel">
    <div class="panel-head"><h2 class="panel-title">Published articles (<?= (int) $total ?>)</h2></div>
    <div class="panel-body tbl-wrap">
      <?php if ($articles === []): ?>
      <p style="padding:20px;color:var(--muted)">No published articles yet.</p>
      <?php else: ?>
      <table>
        <thead><tr><th scope="col">Title</th><th scope="col">Category</th><th scope="col">Views</th><th scope="col">Published</th></tr></thead>
        <tbody>
        <?php foreach ($articles as $a): ?>
          <tr>
            <td><a class="t-title" href="article-edit.php?id=<?= (int) $a['id'] ?>"><?= e($a['title']) ?></a></td>
            <td><span class="pill"><?= e((string) ($a['category_name'] ?? '—')) ?></span></td>
            <td><?= number_format((int) ($a['views'] ?? 0)) ?></td>
            <td style="font-size:var(--fs-xs);color:var(--muted)"><?= e($a['published_at'] ? date('M j, Y', strtotime((string) $a['published_at'])) : '—') ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      <?php endif; ?>
    </div>
  </div>
</div>
<?php require __DIR__ . '/includes/foot.php';
