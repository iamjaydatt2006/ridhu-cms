<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Collab\Config as CollabConfig;
use App\Database;
use App\Users;
use App\Articles;

Auth::requireRole('admin');

/*
 * One person's account, by the id in the URL. Everything shown comes from $person (never from the session: the signed-in
 * administrator is $adminMe in includes/head.php). A missing, malformed or deleted id answers 404 with a link back.
 */
$raw    = (string) ($_GET['id'] ?? '');
$id     = ctype_digit($raw) ? (int) $raw : 0;
$person = $id > 0 ? Users::find($id) : null;

if ($person === null) {
    http_response_code($raw === '' || $id === 0 ? 400 : 404);
    $adminTitle  = 'Person not found';
    $adminActive = 'reporters';
    require __DIR__ . '/includes/head.php';
    ?>
<div class="page-head"><div><h1>Person not found</h1><p><?= $raw === '' || $id === 0 ? 'The address has no valid account number.' : 'There is no account #' . (int) $id . '. It may have been deleted.' ?></p></div></div>
<div class="panel"><div class="panel-body pad"><a class="btn" href="reporters.php"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i>People &amp; Reporters</a></div></div>
<?php
    require __DIR__ . '/includes/foot.php';
    exit;
}

$pid      = (int) $person['id'];
$total    = Articles::countByAuthor($pid);                  // published stories credited to this person (same as the public page)
$articles = Articles::byAuthor($pid, 25, 0);
$credit   = App\Collab\Credits::creditsSql($pid);
$stats    = Database::selectOne(
    "SELECT SUM(a.status = 'published' AND a.author_id = :p1) AS as_primary,
            SUM(a.status = 'published' AND a.author_id <> :p2) AS as_credit,
            SUM(a.status IN ('draft','pending','approved','scheduled')) AS in_progress,
            COALESCE(SUM(CASE WHEN a.status = 'published' THEN a.views END), 0) AS views,
            MAX(CASE WHEN a.status = 'published' THEN a.published_at END) AS last_published
       FROM articles a WHERE $credit",
    [':p1' => $pid, ':p2' => $pid]
) ?? [];
$roles = [];
if ($articles !== []) {
    $ids = array_map(static fn (array $a): int => (int) $a['id'], $articles);
    foreach (Database::select('SELECT article_id, role FROM article_authors WHERE user_id = ? AND article_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', array_merge([$pid], $ids)) as $r) {
        $roles[(int) $r['article_id']] = (string) $r['role'];
    }
}
$primaryOf = array_flip(array_map('intval', array_column(Database::select('SELECT id FROM articles WHERE author_id = :p', [':p' => $pid]), 'id')));
$desig  = (string) (($person['designation'] ?? '') ?: ucfirst((string) $person['role']));
$social = [];
foreach (['social_twitter' => 'X (Twitter)', 'social_fb' => 'Facebook', 'social_linkedin' => 'LinkedIn', 'social_instagram' => 'Instagram', 'social_youtube' => 'YouTube', 'website' => 'Website'] as $k => $label) {
    $url = safe_http_url((string) ($person[$k] ?? ''));
    if ($url !== '') { $social[$label] = $url; }
}
$isActive = ($person['status'] ?? 'active') === 'active';

$adminTitle  = 'Author — ' . $person['name'];
$adminActive = 'reporters';
require __DIR__ . '/includes/head.php';
?>
<div class="page-head">
  <div><h1>Author details</h1><p>Account #<?= $pid ?> · profile &amp; published articles</p></div>
  <div class="page-actions">
    <a class="btn ghost" href="reporters.php"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i>Back</a>
    <a class="btn" href="reporter-edit.php?id=<?= $pid ?>"><i class="fa-solid fa-pen" aria-hidden="true"></i>Edit</a>
  </div>
</div>

<div class="author-grid" data-person="<?= $pid ?>">
  <div class="panel">
    <div class="panel-body pad av-card">
      <?= avatar_html((string) ($person['avatar'] ?? ''), (string) $person['name'], 96, 'av-lg', 'Profile picture of ' . (string) $person['name']) ?>
      <h2 class="av-name"><?= e($person['name']) ?></h2>
      <div class="av-desig"><?= e($desig) ?></div>
      <div class="av-pills">
        <span class="pill"><?= e(ucfirst((string) $person['role'])) ?></span>
        <?= $isActive ? '<span class="pill p-pub">Active</span>' : '<span class="pill p-draft">Suspended</span>' ?>
      </div>
      <dl class="av-facts">
        <dt>Email</dt><dd><a href="mailto:<?= e($person['email']) ?>"><?= e($person['email']) ?></a></dd>
        <dt>Username</dt><dd>@<?= e($person['username']) ?></dd>
        <dt>Joined</dt><dd><?= e(fmt_date((string) ($person['created_at'] ?? ''))) ?></dd>
        <dt>Last sign-in</dt><dd><?= !empty($person['last_login']) ? e(fmt_date((string) $person['last_login'], 'M j, Y H:i')) : 'Never' ?></dd>
        <?php foreach ($social as $label => $url): ?><dt><?= e($label) ?></dt><dd><a href="<?= e($url) ?>" target="_blank" rel="noopener"><?= e(preg_replace('#^https?://(www\.)?#', '', $url)) ?></a></dd><?php endforeach; ?>
      </dl>
      <?php if (trim((string) ($person['bio'] ?? '')) !== ''): ?><p class="av-bio"><?= e($person['bio']) ?></p><?php endif; ?>
      <?php if (trim((string) ($person['expertise'] ?? '')) !== ''): ?><p class="av-bio"><b>Covers:</b> <?= e($person['expertise']) ?></p><?php endif; ?>
      <?php if (($avPub = author_url((string) $person['username'])) !== ''): ?>
      <a class="btn ghost av-public" href="<?= e($avPub) ?>" target="_blank" rel="noopener">View public profile <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>
      <?php else: ?>
      <p class="hint"><?= $isActive ? 'No public profile (switch it on in Edit → Public author profile).' : 'Suspended accounts have no public profile.' ?></p>
      <?php endif; ?>
    </div>
  </div>

  <div class="av-main">
    <div class="stats av-stats" aria-label="Statistics">
      <div class="stat"><span class="lbl">Published</span><span class="num"><?= number_format($total) ?></span><span class="chg"><?= number_format((int) ($stats['as_primary'] ?? 0)) ?> as primary author, <?= number_format((int) ($stats['as_credit'] ?? 0)) ?> credited</span></div>
      <div class="stat"><span class="lbl">In progress</span><span class="num"><?= number_format((int) ($stats['in_progress'] ?? 0)) ?></span><span class="chg">drafts, pending, approved, scheduled</span></div>
      <div class="stat"><span class="lbl">Views</span><span class="num"><?= number_format((int) ($stats['views'] ?? 0)) ?></span><span class="chg">published stories</span></div>
      <div class="stat"><span class="lbl">Last published</span><span class="num av-num-sm"><?= !empty($stats['last_published']) ? e(fmt_date((string) $stats['last_published'])) : '—' ?></span><span class="chg">&nbsp;</span></div>
    </div>
    <div class="panel">
      <div class="panel-head"><h2 class="panel-title">Published articles (<?= number_format($total) ?>)</h2></div>
      <div class="panel-body tbl-wrap">
        <?php if ($articles === []): ?>
        <p class="empty-note">No published articles yet.</p>
        <?php else: ?>
        <table class="tbl-cards">
          <thead><tr><th scope="col">Title</th><th scope="col">Credit</th><th scope="col">Views</th><th scope="col">Published</th></tr></thead>
          <tbody>
          <?php foreach ($articles as $a): $aid = (int) $a['id']; ?>
            <tr>
              <td class="cell-main"><a class="t-title" href="article-edit.php?id=<?= $aid ?>"><?= e($a['title']) ?></a><small class="av-cat"><?= e((string) ($a['category_name'] ?? '—')) ?></small></td>
              <td><?= isset($primaryOf[$aid]) ? '<span class="pill p-pub" title="Primary author">Primary</span>' : '<span class="pill">' . e(CollabConfig::roleLabel($roles[$aid] ?? 'co_author')) . '</span>' ?></td>
              <td><?= number_format((int) ($a['views'] ?? 0)) ?></td>
              <td class="t-date"><?= e($a['published_at'] ? fmt_date((string) $a['published_at']) : '—') ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>
<?php require __DIR__ . '/includes/foot.php';
