<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';

use App\Articles;
use App\Auth;
use App\Database;
use App\Media;

/* Every number below is read from the database (reporters and authors see their own articles only). */
$authorId = Auth::isContributor() ? (int) Auth::id() : 0;
$aw       = $authorId > 0 ? ' AND author_id = ' . $authorId : '';
$art = Database::selectOne("SELECT COUNT(*) total, SUM(status = 'published') pub, SUM(status = 'draft') draft, SUM(status = 'scheduled') sched,
                                   SUM(status = 'pending') pend FROM articles WHERE status <> 'trash'{$aw}") ?? [];
$canCom   = Auth::can('comments');
$com      = $canCom ? (Database::selectOne("SELECT COUNT(*) total, SUM(status = 'pending') pend FROM comments WHERE status <> 'deleted'") ?? []) : [];
$canMedia = Auth::can('media');
$mstats   = $canMedia ? Media::stats() : null;
$stories  = Auth::can('web_stories') ? (int) Database::scalar("SELECT COUNT(*) FROM web_stories WHERE status <> 'trash'") : null;
$people   = Auth::isAdmin() ? (Database::selectOne("SELECT SUM(role = 'reporter') rep, SUM(role = 'author') auth, SUM(role = 'editor') ed FROM users WHERE status = 'active'") ?? []) : null;
$unread   = Auth::can('messages') ? App\ContactMessages::unreadCount() : 0;

$recent = Articles::adminList(6, 0, '', '', $authorId);
$recentComments = $canCom ? Database::select("SELECT c.id, COALESCE(u.name, c.guest_name, 'Reader') AS author_name, c.body, c.status, c.created_at, a.title, a.id AS article_id
                                                FROM comments c LEFT JOIN articles a ON a.id = c.article_id LEFT JOIN users u ON u.id = c.user_id
                                               WHERE c.status <> 'deleted' AND c.deleted_at IS NULL ORDER BY c.created_at DESC LIMIT 5") : [];
$recentMsgs = Auth::can('messages') ? Database::select('SELECT id, name, subject, is_read, created_at FROM contact_messages ORDER BY created_at DESC LIMIT 5') : [];
$recentMedia = $canMedia ? Database::select("SELECT m.id, m.url, m.filename, m.width, m.height, m.alt_text, m.created_at, m.has_alpha,
                                                    (SELECT d.url FROM media_derivatives d WHERE d.media_id = m.id AND d.kind = 'thumb') AS thumb
                                               FROM media m WHERE m.status = 'active' AND m.type = 'image' ORDER BY m.id DESC LIMIT 8") : [];

/* publishing activity: last 14 days */
$perDay = [];
foreach (Database::select("SELECT DATE(published_at) d, COUNT(*) c FROM articles WHERE status = 'published' AND published_at <= NOW() AND published_at >= DATE_SUB(CURDATE(), INTERVAL 13 DAY){$aw} GROUP BY DATE(published_at)") as $r) {
    $perDay[(string) $r['d']] = (int) $r['c'];
}
$days = [];
for ($i = 13; $i >= 0; $i--) { $d = date('Y-m-d', strtotime("-{$i} day")); $days[] = ['d' => $d, 'c' => $perDay[$d] ?? 0]; }
$maxDay = max(1, ...array_column($days, 'c'));
$sum14 = array_sum(array_column($days, 'c'));
$upcoming = Database::select("SELECT id, title, published_at FROM articles WHERE status = 'scheduled'{$aw} ORDER BY published_at ASC LIMIT 4");

/* default admin password warning */
$usingDefaultPw = Auth::isAdmin() && password_verify('Admin@12345', (string) Database::scalar('SELECT password_hash FROM users WHERE id = :id', [':id' => (int) Auth::id()]));

/* system health (admins): the same checks as System → Health, summarised */
$health = [];
if (Auth::isAdmin()) {
    $cron = (string) (App\Settings::raw('seo_cron_last') ?? '');
    $jobs = App\MediaJobs::counts();
    $free = @disk_free_space(APP_ROOT);
    $health = [
        ['Cron', $cron !== '' && strtotime($cron) > time() - 3600, $cron !== '' ? 'Last run ' . fmt_date($cron, 'j M, H:i') : 'No run recorded'],
        ['WebP encoding', App\ImageEngine::canWrite('webp'), App\ImageEngine::canWrite('webp') ? 'Available' : 'Not available'],
        ['Media jobs', $jobs['failed'] === 0, $jobs['pending'] . ' waiting, ' . $jobs['failed'] . ' failed'],
        ['Disk space', $free === false || $free > 1073741824, $free !== false ? Media::humanBytes((int) $free) . ' free' : 'Unknown'],
        ['Admin password', !$usingDefaultPw, $usingDefaultPw ? 'Default: change it' : 'Changed'],
    ];
}

$hour  = (int) date('G');
$greet = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
$n = static fn ($v): string => number_format((int) $v);

$adminTitle  = 'Dashboard';
$adminActive = 'dashboard';
require __DIR__ . '/includes/head.php';
?>
<div class="page-head">
  <div><h1><?= e($greet) ?>, <?= e(explode(' ', trim((string) (Auth::user()['name'] ?? 'Admin')))[0]) ?></h1><p><?= e(date('l, j F Y')) ?></p></div>
  <div class="page-actions">
    <a class="btn" href="article-edit.php"><i class="fa-solid fa-plus" aria-hidden="true"></i>Add New Article</a>
    <a class="btn ghost" href="<?= e(base_url()) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i>View site<span class="sr-only"> (opens in a new tab)</span></a>
  </div>
</div>

<?php $cmsUpdate = Auth::isAdmin() && App\Update\Config::notify() ? App\Update\Checker::available() : null; if ($cmsUpdate !== null): ?>
<div class="alert alert-info" role="status"><span><strong>An updated version of Ridhu CMS is available.</strong> Version <?= e((string) $cmsUpdate['version']) ?> is ready to install (you have <?= e(App\Cms::VERSION) ?>). <a href="updates.php">Review the release and update now</a>.</span></div>
<?php endif; ?>
<?php if ($usingDefaultPw): ?>
<div class="alert alert-warning" role="alert"><span><strong>Security:</strong> you are still using the default admin password. <a href="reporter-edit.php?id=<?= (int) Auth::id() ?>">Change it now</a>.</span></div>
<?php endif; ?>

<section aria-labelledby="dbStatsH">
  <h2 class="sr-only" id="dbStatsH">Statistics</h2>
  <div class="db-stats">
    <a class="db-stat" href="articles.php"><span class="db-l"><i class="fa-solid fa-newspaper" aria-hidden="true"></i><?= $authorId ? 'My articles' : 'Articles' ?></span><span class="db-n"><?= $n($art['total'] ?? 0) ?></span><span class="db-s"><?= $n($art['pub'] ?? 0) ?> published</span></a>
    <a class="db-stat" href="articles.php?status=draft"><span class="db-l"><i class="fa-solid fa-file-pen" aria-hidden="true"></i>Drafts</span><span class="db-n"><?= $n($art['draft'] ?? 0) ?></span><span class="db-s">not submitted</span></a>
    <a class="db-stat" href="articles.php?status=scheduled"><span class="db-l"><i class="fa-solid fa-calendar" aria-hidden="true"></i>Scheduled</span><span class="db-n"><?= $n($art['sched'] ?? 0) ?></span><span class="db-s">publish automatically</span></a>
    <a class="db-stat<?= (int) ($art['pend'] ?? 0) > 0 ? ' db-attn' : '' ?>" href="<?= Auth::can('verify') ? 'verify-news.php' : 'articles.php?status=pending' ?>"><span class="db-l"><i class="fa-solid fa-clipboard-check" aria-hidden="true"></i>Pending verification</span><span class="db-n"><?= $n($art['pend'] ?? 0) ?></span><span class="db-s"><?= (int) ($art['pend'] ?? 0) > 0 ? 'waiting for review' : 'nothing waiting' ?></span></a>
    <?php if ($canCom): ?><a class="db-stat<?= (int) ($com['pend'] ?? 0) > 0 ? ' db-attn' : '' ?>" href="comments.php?status=pending"><span class="db-l"><i class="fa-solid fa-comments" aria-hidden="true"></i>Comments</span><span class="db-n"><?= $n($com['total'] ?? 0) ?></span><span class="db-s"><?= $n($com['pend'] ?? 0) ?> pending</span></a><?php endif; ?>
    <?php if ($mstats !== null): ?><a class="db-stat" href="media.php"><span class="db-l"><i class="fa-solid fa-images" aria-hidden="true"></i>Media files</span><span class="db-n"><?= $n($mstats['files']) ?></span><span class="db-s"><?= e(Media::humanBytes($mstats['bytes'] + $mstats['derivative_bytes'])) ?> used</span></a><?php endif; ?>
    <?php if ($stories !== null): ?><a class="db-stat" href="web-stories.php"><span class="db-l"><i class="fa-solid fa-mobile-screen" aria-hidden="true"></i>Web Stories</span><span class="db-n"><?= $n($stories) ?></span><span class="db-s">all statuses</span></a><?php endif; ?>
    <?php if ($people !== null): ?><a class="db-stat" href="reporters.php"><span class="db-l"><i class="fa-solid fa-users" aria-hidden="true"></i>Authors and reporters</span><span class="db-n"><?= $n((int) ($people['rep'] ?? 0) + (int) ($people['auth'] ?? 0)) ?></span><span class="db-s"><?= $n($people['auth'] ?? 0) ?> authors · <?= $n($people['rep'] ?? 0) ?> reporters</span></a><?php endif; ?>
  </div>
</section>

<div class="db-grid">
  <section class="panel db-c8" aria-labelledby="dbActH">
    <?php
      // display only: the data above is unchanged. Range for the heading, bar height relative to the busiest day.
      $t0 = strtotime($days[0]['d']); $t1 = strtotime($days[count($days) - 1]['d']);
      $range = date('M', $t0) === date('M', $t1) ? date('j', $t0) . '–' . date('j M', $t1) : date('j M', $t0) . ' – ' . date('j M', $t1);
      $today = date('Y-m-d');
    ?>
    <div class="panel-head"><h2 class="panel-title" id="dbActH">Publishing activity</h2><span class="hint"><?= $sum14 ?> published · <?= e($range) ?></span></div>
    <div class="panel-body">
      <div class="act" role="img" aria-label="Articles published per day, last 14 days: <?= e(implode(', ', array_map(static fn ($d) => date('j M', strtotime($d['d'])) . ' ' . $d['c'], $days))) ?>">
        <div class="act-grid" style="--n:<?= count($days) ?>">
          <?php foreach ($days as $k => $d):
              $ts = strtotime($d['d']);
              $pct = $d['c'] > 0 ? max(2, round($d['c'] / $maxDay * 100, 1)) : 0;
              $cls = ($d['c'] === 0 ? ' is-zero' : '') . ($d['d'] === $today ? ' is-today' : '') . ($k < 4 ? ' is-start' : ($k >= count($days) - 4 ? ' is-end' : '')) . ($pct > 62 ? ' is-tall' : ''); ?>
          <div class="act-col<?= $cls ?>" style="--h:<?= $pct ?>%;--i:<?= $k ?>">
            <div class="act-plot"><div class="act-bar">
              <?php if ($d['c'] > 0): ?><span class="act-n"><?= $d['c'] ?></span><?php endif; ?>
              <span class="act-tip"><b><?= e(date('D, j M', $ts)) ?><?= $d['d'] === $today ? ' · today' : '' ?></b><span><?= $d['c'] > 0 ? $d['c'] . ($d['c'] === 1 ? ' article' : ' articles') . ' published' : 'No articles published' ?></span></span>
            </div></div>
            <div class="act-x"><span class="act-d"><?= e(date('j', $ts)) ?></span><span class="act-w"><?= e(substr(date('D', $ts), 0, 2)) ?></span></div>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
      <?php if ($upcoming !== []): ?>
      <h3 class="db-sub">Next scheduled</h3>
      <ul class="list-r"><?php foreach ($upcoming as $u): ?><li><span class="tx"><a href="article-edit.php?id=<?= (int) $u['id'] ?>"><?= e((string) $u['title']) ?></a><small><?= e(fmt_date((string) $u['published_at'], 'j M, H:i')) ?></small></span></li><?php endforeach; ?></ul>
      <?php endif; ?>
    </div>
  </section>

  <section class="panel db-c4" aria-labelledby="dbQuickH">
    <div class="panel-head"><h2 class="panel-title" id="dbQuickH">Quick actions</h2></div>
    <div class="panel-body db-quick">
      <a class="btn ghost block" href="article-edit.php"><i class="fa-solid fa-pen-to-square" aria-hidden="true"></i>Write an article</a>
      <?php if (Auth::can('verify')): ?><a class="btn ghost block" href="verify-news.php"><i class="fa-solid fa-clipboard-check" aria-hidden="true"></i>Review queue (<?= $n($art['pend'] ?? 0) ?>)</a><?php endif; ?>
      <?php if (Auth::can('live')): ?><a class="btn ghost block" href="article-edit.php?type=live_blog"><i class="fa-solid fa-tower-broadcast" aria-hidden="true"></i>Start a live blog</a><?php endif; ?>
      <?php if (Auth::can('web_stories')): ?><a class="btn ghost block" href="web-story-edit.php"><i class="fa-solid fa-mobile-screen" aria-hidden="true"></i>Create a web story</a><?php endif; ?>
      <?php if ($canMedia): ?><a class="btn ghost block" href="media.php"><i class="fa-solid fa-cloud-arrow-up" aria-hidden="true"></i>Upload media</a><?php endif; ?>
      <?php if ($canCom): ?><a class="btn ghost block" href="comments.php?status=pending"><i class="fa-solid fa-comments" aria-hidden="true"></i>Moderate comments (<?= $n($com['pend'] ?? 0) ?>)</a><?php endif; ?>
    </div>
  </section>

  <section class="panel db-c8" aria-labelledby="dbArtH">
    <div class="panel-head"><h2 class="panel-title" id="dbArtH">Recent articles</h2><a href="articles.php">All articles</a></div>
    <?php if ($recent === []): ?><div class="empty-s">No articles yet. <a href="article-edit.php">Write the first one</a>.</div><?php else: ?>
    <div class="panel-body tbl-wrap">
      <table data-nosort class="tbl-cards" aria-labelledby="dbArtH">
        <thead><tr><th scope="col">Article</th><th scope="col">Category</th><th scope="col">Status</th><th scope="col">Views</th></tr></thead>
        <tbody>
        <?php foreach ($recent as $a): ?>
          <tr><td class="ls-title"><a href="article-edit.php?id=<?= (int) $a['id'] ?>"><?= e(mb_strimwidth((string) $a['title'], 0, 80, '…')) ?></a><br><small class="hint"><?= e((string) $a['author_name']) ?> · <?= e(fmt_date((string) ($a['published_at'] ?: $a['created_at']), 'j M, H:i')) ?></small></td>
            <td><?= e((string) $a['category_name']) ?></td><td><?= App\Workflow::pill((string) $a['status']) ?></td><td><?= $n($a['views']) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>
  </section>

  <?php if ($health !== []): ?>
  <section class="panel db-c4" aria-labelledby="dbHealthH">
    <div class="panel-head"><h2 class="panel-title" id="dbHealthH">System health</h2><a href="system.php">Details</a></div>
    <ul class="list-r sys-list"><?php foreach ($health as [$l, $ok, $d]): ?><li><span class="tx"><?= e($l) ?><small><?= e($d) ?></small></span><span class="pill <?= $ok ? 'p-pub' : 'p-pend' ?>"><?= $ok ? 'OK' : 'Check' ?></span></li><?php endforeach; ?></ul>
  </section>
  <?php endif; ?>

  <?php if ($canCom): ?>
  <section class="panel db-c6" aria-labelledby="dbComH">
    <div class="panel-head"><h2 class="panel-title" id="dbComH">Recent comments</h2><a href="comments.php">All comments</a></div>
    <?php if ($recentComments === []): ?><div class="empty-s">No comments yet.</div><?php else: ?>
    <ul class="list-r"><?php foreach ($recentComments as $c): ?>
      <li><span class="tx"><a href="comments.php?view=<?= (int) $c['id'] ?>"><?= e(mb_strimwidth(trim(strip_tags((string) $c['body'])), 0, 90, '…')) ?></a><small><?= e((string) $c['author_name']) ?><?= $c['title'] ? ' on “' . e(mb_strimwidth((string) $c['title'], 0, 50, '…')) . '”' : '' ?> · <?= e(fmt_date((string) $c['created_at'], 'j M, H:i')) ?></small></span>
        <span class="pill <?= $c['status'] === 'pending' ? 'p-pend' : ($c['status'] === 'approved' ? 'p-pub' : 'p-draft') ?>"><?= e(ucfirst((string) $c['status'])) ?></span></li>
    <?php endforeach; ?></ul>
    <?php endif; ?>
  </section>
  <?php endif; ?>

  <?php if (Auth::can('messages')): ?>
  <section class="panel db-c6" aria-labelledby="dbMsgH">
    <div class="panel-head"><h2 class="panel-title" id="dbMsgH">Recent messages<?= $unread > 0 ? ' <span class="count">' . $n($unread) . ' unread</span>' : '' ?></h2><a href="messages.php">Inbox</a></div>
    <?php if ($recentMsgs === []): ?><div class="empty-s">No messages yet.</div><?php else: ?>
    <ul class="list-r"><?php foreach ($recentMsgs as $msg): ?>
      <li><span class="tx"><a href="messages.php"><?= e(mb_strimwidth((string) ($msg['subject'] ?: '(no subject)'), 0, 80, '…')) ?></a><small><?= e((string) $msg['name']) ?> · <?= e(fmt_date((string) $msg['created_at'], 'j M, H:i')) ?></small></span><?php if ((int) $msg['is_read'] === 0): ?><span class="pill p-ok">Unread</span><?php endif; ?></li>
    <?php endforeach; ?></ul>
    <?php endif; ?>
  </section>
  <?php endif; ?>

  <?php if ($canMedia): ?>
  <section class="panel db-c8" aria-labelledby="dbMedH">
    <div class="panel-head"><h2 class="panel-title" id="dbMedH">Recently uploaded</h2><a href="media.php">Media Library</a></div>
    <?php if ($recentMedia === []): ?><div class="empty-s">No images in the library yet. <a href="media.php">Upload images</a>.</div><?php else: ?>
    <ul class="db-media" role="list"><?php foreach ($recentMedia as $mm): ?>
      <li><a href="media-item.php?id=<?= (int) $mm['id'] ?>"><span class="db-media-th media-thumb<?= (int) $mm['has_alpha'] === 1 ? ' is-alpha' : '' ?>"><img src="<?= e(base_url((string) ($mm['thumb'] ?: $mm['url']))) ?>" alt="" loading="lazy"<?= (int) $mm['width'] > 0 ? ' width="' . (int) $mm['width'] . '" height="' . (int) $mm['height'] . '"' : '' ?>></span><span class="db-media-n" title="<?= e((string) ($mm['filename'] ?: basename((string) $mm['url']))) ?>"><?= e((string) ($mm['filename'] ?: basename((string) $mm['url']))) ?></span></a></li>
    <?php endforeach; ?></ul>
    <?php endif; ?>
  </section>

  <section class="panel db-c4" aria-labelledby="dbStoreH">
    <div class="panel-head"><h2 class="panel-title" id="dbStoreH">Storage</h2><?php if (Auth::isAdmin()): ?><a href="media-settings.php">Media settings</a><?php endif; ?></div>
    <?php $tot = max(1, $mstats['bytes'] + $mstats['derivative_bytes'] + $mstats['trash_bytes']); ?>
    <div class="panel-body">
      <div class="db-bar" role="img" aria-label="Storage: delivered files <?= e(Media::humanBytes($mstats['bytes'])) ?>, responsive sizes <?= e(Media::humanBytes($mstats['derivative_bytes'])) ?>, trash <?= e(Media::humanBytes($mstats['trash_bytes'])) ?>">
        <i class="b1" style="width:<?= round($mstats['bytes'] / $tot * 100, 1) ?>%"></i><i class="b2" style="width:<?= round($mstats['derivative_bytes'] / $tot * 100, 1) ?>%"></i><i class="b3" style="width:<?= round($mstats['trash_bytes'] / $tot * 100, 1) ?>%"></i>
      </div>
      <dl class="ml-dl db-store">
        <dt><i class="sw b1" aria-hidden="true"></i>Delivered files</dt><dd><?= e(Media::humanBytes($mstats['bytes'])) ?> · <?= $n($mstats['files']) ?> files</dd>
        <dt><i class="sw b2" aria-hidden="true"></i>Responsive sizes</dt><dd><?= e(Media::humanBytes($mstats['derivative_bytes'])) ?></dd>
        <dt><i class="sw b3" aria-hidden="true"></i>Trash</dt><dd><?= e(Media::humanBytes($mstats['trash_bytes'])) ?> · <?= $n($mstats['trash_files']) ?> items</dd>
        <dt>Saved by optimisation</dt><dd><?= e(Media::humanBytes($mstats['saved_bytes'])) ?></dd>
        <dt>Optimised images</dt><dd><?= $n($mstats['optimized']) ?> of <?= $n($mstats['images']) ?></dd>
      </dl>
    </div>
  </section>
  <?php endif; ?>
</div>
<?php require __DIR__ . '/includes/foot.php';
