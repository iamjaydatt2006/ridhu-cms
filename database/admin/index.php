<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';

use App\Articles;
use App\Database;
use App\Users;

$authorId       = App\Auth::isContributor() ? (int) App\Auth::id() : 0;
$totalArticles  = Articles::adminCount('', '', $authorId);
$published      = Articles::adminCount('published', '', $authorId);
$awaiting       = Articles::adminCount('pending', '', $authorId);
$pendingCom     = (int) Database::scalar("SELECT COUNT(*) FROM comments WHERE status = 'pending'");
$recent         = Articles::adminList(8, 0, '', '', $authorId);

// Surface the deploy risk: warn if the admin still uses the shipped default password.
$me = App\Auth::user();
$usingDefaultPw = false;
if (($me['role'] ?? '') === 'admin') {
    $h = (string) App\Database::scalar('SELECT password_hash FROM users WHERE id = :id', [':id' => (int) App\Auth::id()]);
    $usingDefaultPw = $h !== '' && password_verify('Admin@12345', $h);
}

/* ---- Pro dashboard data (everything scoped to the author for reporters/authors) ---- */
$aw      = $authorId > 0 ? ' AND author_id = ' . $authorId : '';
$pubNow  = "status = 'published' AND published_at <= NOW()";
$today   = (int) Database::scalar("SELECT COUNT(*) FROM articles WHERE {$pubNow} AND DATE(published_at) = CURDATE(){$aw}");
$yest    = (int) Database::scalar("SELECT COUNT(*) FROM articles WHERE {$pubNow} AND DATE(published_at) = DATE_SUB(CURDATE(), INTERVAL 1 DAY){$aw}");
$views30 = (int) Database::scalar("SELECT COALESCE(SUM(views),0) FROM articles WHERE {$pubNow} AND published_at >= DATE_SUB(NOW(), INTERVAL 30 DAY){$aw}");
$viewsAll = (int) Database::scalar("SELECT COALESCE(SUM(views),0) FROM articles WHERE status = 'published'{$aw}");
$unreadMsg = App\Auth::can('messages') ? (int) Database::scalar('SELECT COUNT(*) FROM contact_messages WHERE is_read = 0') : 0;
$pushSubs  = 0;
if (App\Auth::can('push')) {
    try { $pushSubs = App\WebPush::count(); } catch (Throwable $e) { $pushSubs = 0; }
}
$perDay = [];
foreach (Database::select("SELECT DATE(published_at) d, COUNT(*) c FROM articles WHERE {$pubNow} AND published_at >= DATE_SUB(CURDATE(), INTERVAL 13 DAY){$aw} GROUP BY DATE(published_at)") as $r) { $perDay[(string) $r['d']] = (int) $r['c']; }
$days = [];
for ($i = 13; $i >= 0; $i--) { $d = date('Y-m-d', strtotime("-{$i} day")); $days[] = ['d' => $d, 'c' => $perDay[$d] ?? 0]; }
$maxDay = max(1, ...array_column($days, 'c'));
$cats = Database::select("SELECT c.name, c.color, COUNT(*) n FROM articles a JOIN categories c ON c.id = a.category_id WHERE a.status = 'published'" . ($authorId > 0 ? " AND a.author_id = {$authorId}" : '') . " GROUP BY c.id, c.name, c.color ORDER BY n DESC LIMIT 6");
$catMax = max(1, ...array_map(static fn($r) => (int) $r['n'], $cats ?: [['n' => 1]]));
$topRead = Database::select("SELECT a.id, a.title, a.views, c.name AS category_name FROM articles a JOIN categories c ON c.id = a.category_id WHERE a.status = 'published' AND a.published_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)" . ($authorId > 0 ? " AND a.author_id = {$authorId}" : '') . " ORDER BY a.views DESC LIMIT 5");
if ($topRead === []) {
    $topRead = Database::select("SELECT a.id, a.title, a.views, c.name AS category_name FROM articles a JOIN categories c ON c.id = a.category_id WHERE a.status = 'published'" . ($authorId > 0 ? " AND a.author_id = {$authorId}" : '') . " ORDER BY a.views DESC LIMIT 5");
}
$waiting = (App\Auth::can('verify') || $authorId > 0) ? Database::select("SELECT a.id, a.title, a.created_at, u.name AS author_name FROM articles a JOIN users u ON u.id = a.author_id WHERE a.status = 'pending'{$aw} ORDER BY a.created_at ASC LIMIT 5") : [];
$delta = static function (int $now, int $prev): string {
    if ($now === $prev) { return '<span class="kd flat">same as yesterday</span>'; }
    $d = $now - $prev;
    return '<span class="kd ' . ($d > 0 ? 'up' : 'down') . '">' . ($d > 0 ? '<i class="fa-solid fa-arrow-trend-up" aria-hidden="true"></i> +' : '<i class="fa-solid fa-arrow-trend-down" aria-hidden="true"></i> ') . $d . ' vs yesterday</span>';
};
$hour  = (int) date('G');
$greet = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
$gaOn  = (string) setting('ga_measurement_id', '') !== '';
$gscOn = (string) setting('google_site_verification', '') !== '';

$adminTitle  = 'Dashboard';
$adminActive = 'dashboard';
require __DIR__ . '/includes/head.php';

/* "All sections": every sidebar item except the dashboard itself, grouped exactly like the
   sidebar — built from the same $nav definition (includes/head.php), so routes, permission
   checks, icons and badges always match. */
$tileGroups = [];
foreach ($nav as $gKey => [$gLabel, $gItems]) {
    $items = [];
    foreach ($gItems as [$href, $key, $label, $ic, , $badge]) {
        if ($href === 'index.php') { continue; }
        $items[] = ['href' => $href, 'key' => $key, 'icon' => $ic, 'label' => $label, 'badge' => (int) $badge];
    }
    if ($items !== []) { $tileGroups[] = ['key' => $gKey, 'title' => $gLabel, 'icon' => $navGroupIcons[$gKey] ?? 'fa-folder', 'items' => $items]; }
}

$statusPill = static function (string $s): string {
    return match ($s) {
        'published' => '<span class="pill p-pub">Published</span>',
        'pending'   => '<span class="pill p-pend">Review</span>',
        'draft'     => '<span class="pill p-draft">Draft</span>',
        default     => '<span class="pill">' . e(ucfirst($s)) . '</span>',
    };
};
?>
<div class="page-head">
  <div><h1><?= e($greet) ?>, <?= e(explode(' ', trim((string) (App\Auth::user()['name'] ?? 'Admin')))[0]) ?></h1><p><?= e(date('l, j F Y')) ?> — here is what is happening in the newsroom today.</p></div>
  <div class="qbtns"><a class="btn" href="article-edit.php"><i class="fa-solid fa-plus" aria-hidden="true"></i> Add New Article</a><?php if (App\Auth::can('verify')): ?><a class="btn alt" href="verify-news.php"><i class="fa-solid fa-clipboard-check" aria-hidden="true"></i>Review queue (<?= (int) $awaiting ?>)</a><?php endif; ?><a class="btn alt" href="<?= e(base_url()) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i>View site</a></div>
</div>

<?php if ($usingDefaultPw): ?>
<div class="alert alert-info">
  <strong>Security:</strong> You are still using the default admin password. <a href="reporters.php?edit=<?= (int) App\Auth::id() ?>">Change it now <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>
</div>
<?php endif; ?>

<div class="stats">
  <a class="stat" href="articles.php"><div class="ic bg-red"><i class="fa-solid fa-newspaper" aria-hidden="true"></i></div><div class="num"><?= number_format($totalArticles) ?></div><div class="lbl">Total Articles</div></a>
  <a class="stat" href="articles.php?status=published"><div class="ic bg-blue"><i class="fa-solid fa-eye" aria-hidden="true"></i></div><div class="num"><?= number_format($published) ?></div><div class="lbl">Published</div></a>
  <a class="stat"<?= App\Auth::can('verify') ? ' href="verify-news.php"' : '' ?>><div class="ic bg-green"><i class="fa-solid fa-check" aria-hidden="true"></i></div><div class="num"><?= number_format($awaiting) ?></div><div class="lbl">Awaiting Verification</div><?php if ($awaiting > 0): ?><span class="chg down">Review</span><?php endif; ?></a>
  <a class="stat"<?= App\Auth::can('comments') ? ' href="comments.php?status=pending"' : '' ?>><div class="ic bg-amber"><i class="fa-solid fa-comments" aria-hidden="true"></i></div><div class="num"><?= number_format($pendingCom) ?></div><div class="lbl">Pending Comments</div><?php if ($pendingCom > 0): ?><span class="chg down">Review</span><?php endif; ?></a>
</div>



<div class="kpis">
  <a class="kpi" href="articles.php?status=published"><div class="kl">Published today</div><div class="kn"><?= number_format($today) ?></div><?= $delta($today, $yest) ?></a>
  <div class="kpi"><div class="kl">Views · 30 days</div><div class="kn"><?= number_format($views30) ?></div><span class="kd flat"><?= number_format($viewsAll) ?> all time</span></div>
  <?php if (App\Auth::can('messages')): ?><a class="kpi" href="messages.php"><div class="kl">Unread messages</div><div class="kn"><?= number_format($unreadMsg) ?></div><span class="kd <?= $unreadMsg ? 'down' : 'flat' ?>"><?= $unreadMsg ? 'needs a reply' : 'all caught up' ?></span></a><?php endif; ?>
  <?php if (App\Auth::can('push')): ?><a class="kpi" href="push.php"><div class="kl">Push subscribers</div><div class="kn"><?= number_format($pushSubs) ?></div><span class="kd flat">readers with alerts on</span></a><?php endif; ?>
</div>

<div class="pro-grid">
  <div class="panel c8">
    <div class="panel-head"><h2 class="panel-title">Stories published · last 14 days</h2><span class="kd flat"><?= array_sum(array_column($days, 'c')) ?> total</span></div>
    <div class="panel-body">
      <div class="chart" role="img" aria-label="Stories published per day for the last 14 days">
        <?php foreach ($days as $d): ?><div class="bar<?= $d['c'] === 0 ? ' zero' : '' ?>" title="<?= e(date('d M', strtotime($d['d']))) ?>: <?= $d['c'] ?>"><b><?= $d['c'] ?></b><i style="height:<?= max(3, (int) round($d['c'] / $maxDay * 100)) ?>%"></i></div><?php endforeach; ?>
      </div>
      <div class="chart-x"><?php foreach ($days as $d): ?><span><?= e(date('j', strtotime($d['d']))) ?></span><?php endforeach; ?></div>
    </div>
  </div>
  <div class="panel c4">
    <div class="panel-head"><h2 class="panel-title">Top categories</h2><?php if (App\Auth::can('categories')): ?><a href="categories.php">Manage</a><?php endif; ?></div>
    <div class="panel-body">
      <?php if ($cats === []): ?><div class="empty-s" style="padding:8px 0">No published stories yet.</div><?php endif; ?>
      <?php foreach ($cats as $c): ?>
      <div class="hbar"><span class="l"><?= e((string) $c['name']) ?></span><span class="t"><i style="width:<?= max(4, (int) round((int) $c['n'] / $catMax * 100)) ?>%"></i></span><span class="n"><?= (int) $c['n'] ?></span></div>
      <?php endforeach; ?>
    </div>
  </div>

  <div class="panel c7">
    <div class="panel-head"><h2 class="panel-title">Most read · last 30 days</h2><a href="articles.php?status=published">All stories</a></div>
    <?php if ($topRead === []): ?><div class="empty-s">No data yet.</div><?php else: ?>
    <ol class="list-r">
      <?php foreach ($topRead as $i => $t): ?>
      <li><span class="rk"><?= $i + 1 ?></span><span class="tx"><a href="article-edit.php?id=<?= (int) $t['id'] ?>"><?= e((string) $t['title']) ?></a><small><?= e((string) $t['category_name']) ?></small></span><span class="vw"><?= number_format((int) $t['views']) ?> views</span></li>
      <?php endforeach; ?>
    </ol>
    <?php endif; ?>
  </div>
  <div class="panel c5">
    <div class="panel-head"><h2 class="panel-title">Needs attention</h2></div>
    <ul class="list-r">
      <?php foreach ($waiting as $w): ?>
      <li><span class="rk warn">!</span><span class="tx"><a href="<?= App\Auth::can('verify') ? 'verify-news.php' : 'article-edit.php?id=' . (int) $w['id'] ?>"><?= e((string) $w['title']) ?></a><small>Awaiting review · <?= e((string) $w['author_name']) ?> · <?= e(date('d M, H:i', (int) strtotime((string) $w['created_at']))) ?></small></span></li>
      <?php endforeach; ?>
      <?php if (App\Auth::can('comments') && $pendingCom > 0): ?><li><span class="rk warn"><?= (int) $pendingCom ?></span><span class="tx"><a href="comments.php?status=pending">Comments waiting for approval</a></span></li><?php endif; ?>
      <?php if ($unreadMsg > 0): ?><li><span class="rk warn"><?= (int) $unreadMsg ?></span><span class="tx"><a href="messages.php">Unread contact messages</a></span></li><?php endif; ?>
      <?php if ($waiting === [] && ($pendingCom === 0 || !App\Auth::can('comments')) && $unreadMsg === 0): ?><li class="empty-s" style="display:block">Nothing is waiting. Great work!</li><?php endif; ?>
    </ul>
  </div>

  <?php if (($me['role'] ?? '') === 'admin'): ?>
  <div class="panel c4">
    <div class="panel-head"><h2 class="panel-title">Site health</h2><a href="settings.php">Settings</a></div>
    <div class="health">
      <div><span><span class="dot<?= $gaOn ? '' : ' off' ?>"></span>Google Analytics</span><strong><?= $gaOn ? 'Connected' : 'Not set' ?></strong></div>
      <div><span><span class="dot<?= $pushSubs > 0 ? '' : ' off' ?>"></span>Web push</span><strong><?= number_format($pushSubs) ?> readers</strong></div>
      <div><span><span class="dot<?= $usingDefaultPw ? ' off' : '' ?>"></span>Admin password</span><strong><?= $usingDefaultPw ? 'Default — change' : 'Secure' ?></strong></div>
      <div><span><span class="dot<?= $gscOn ? '' : ' off' ?>"></span>Search Console tag</span><strong><?= $gscOn ? 'Set' : 'Not set' ?></strong></div>
    </div>
  </div>
  <?php endif; ?>
  <div class="panel c<?= ($me['role'] ?? '') === 'admin' ? '8' : '12' ?>">
    <div class="panel-head"><h2 class="panel-title">Latest stories</h2><a href="articles.php">View all</a></div>
    <div class="panel-body tbl-wrap">
      <table data-nosort>
        <thead><tr><th scope="col">Story</th><th scope="col">Category</th><th scope="col">Status</th><th scope="col">Views</th></tr></thead>
        <tbody>
        <?php foreach ($recent as $a): ?>
          <tr><td class="ls-title"><a href="article-edit.php?id=<?= (int) $a['id'] ?>"><?= e(mb_substr((string) $a['title'], 0, 70)) ?></a><br><small style="color:var(--mute,var(--muted))"><?= e((string) $a['author_name']) ?> · <?= e(date('d M, H:i', (int) strtotime((string) ($a['published_at'] ?: $a['created_at'])))) ?></small></td><td><?= e((string) $a['category_name']) ?></td><td><?= $statusPill((string) $a['status']) ?></td><td><?= number_format((int) $a['views']) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<section class="panel" aria-labelledby="allSections">
  <div class="panel-head">
    <h2 class="panel-title" id="allSections">All sections</h2>
    <p>Every part of the admin you have access to, grouped as in the sidebar.</p>
  </div>
  <div class="panel-body">
    <div class="nav-grid">
      <?php foreach ($tileGroups as $g): $n = count($g['items']); ?>
      <nav class="nav-group" aria-labelledby="ng-<?= e($g['key']) ?>">
        <h3 class="nav-group-head" id="ng-<?= e($g['key']) ?>">
          <i class="fa-solid <?= e($g['icon']) ?>" aria-hidden="true"></i>
          <span class="nav-group-title"><?= e($g['title']) ?></span>
          <span class="count" aria-label="<?= $n ?> item<?= $n === 1 ? '' : 's' ?>"><?= $n ?></span>
        </h3>
        <ul class="nav-list">
          <?php foreach ($g['items'] as $it): $on = $it['key'] === $adminActive; ?>
          <li>
            <a class="nav-item<?= $on ? ' active' : '' ?>" href="<?= e($it['href']) ?>"<?= $on ? ' aria-current="page"' : '' ?>>
              <i class="fa-solid <?= e($it['icon']) ?> nav-item-ic" aria-hidden="true"></i>
              <span class="nav-item-label"><?= e($it['label']) ?></span>
              <?php if ($it['badge'] > 0): ?><span class="sb-badge" aria-label="<?= $it['badge'] ?> pending"><?= $it['badge'] ?></span><?php endif; ?>
              <i class="fa-solid fa-chevron-right nav-item-go" aria-hidden="true"></i>
            </a>
          </li>
          <?php endforeach; ?>
        </ul>
      </nav>
      <?php endforeach; ?>
    </div>
  </div>
</section>
<?php require __DIR__ . '/includes/foot.php';
