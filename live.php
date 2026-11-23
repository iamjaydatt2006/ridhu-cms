<?php

declare(strict_types=1);

/**
 * /live/ — Live Updates: every public live blog (App\LiveBlogs::PUBLIC_SQL: published, never drafts). Without filters
 * the first page shows the coverage that is live now, what is scheduled and what ended recently, then every live
 * blog; search, a status filter, sorting, numbered pages (/live/?page=2) and Load More on top of them.
 */
require __DIR__ . '/includes/bootstrap.php';

use App\LiveBlogs;

$s     = LiveBlogs::settings();
$f     = ['q' => mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100), 'status' => isset(LiveBlogs::PUBLIC_FILTERS[(string) ($_GET['status'] ?? '')]) ? (string) $_GET['status'] : ''];
$sort  = isset(LiveBlogs::PUBLIC_SORTS[(string) ($_GET['sort'] ?? '')]) ? (string) $_GET['sort'] : 'updated';
$query = array_filter(['q' => $f['q'], 'status' => $f['status'], 'sort' => $sort !== 'updated' ? $sort : ''], static fn ($v): bool => $v !== '');
$filtered = $f['q'] !== '' || $f['status'] !== '';
$base  = live_url();
$per   = (int) $s['index_per_page'];
$total = LiveBlogs::publicCount($f);
$pages = max(1, (int) ceil($total / $per));
$pageUrl = static fn (int $p): string => archive_page_url($base, $query, $p);
$page  = App\Archive::page($pages, $pageUrl);           // ?page beyond the last page answers 404, page=1 redirects to the clean URL
$items = LiveBlogs::publicList($f, $per, ($page - 1) * $per, $sort);
$counts = LiveBlogs::publicCounts();

$badge = static function (array $r) use ($s): string {
    return match ((string) $r['state']) {
        'live'     => '<span class="lv-badge is-live' . ($s['badge_style'] === 'brand' ? ' is-brand' : '') . '"><span class="lb-dot" aria-hidden="true"></span>Live</span>',
        'paused'   => '<span class="lv-badge is-paused">Paused</span>',
        'upcoming' => '<span class="lv-badge is-upcoming">' . icon('clock') . 'Upcoming</span>',
        default    => '<span class="lv-badge is-ended">' . icon('check') . 'Completed</span>',
    };
};
$time = static fn (?string $dt): string => $dt ? '<time datetime="' . e(date('c', (int) strtotime($dt))) . '">' . e(date('j M Y, g:i A', (int) strtotime($dt))) . '</time>' : '–';
$card = static function (array $r, bool $eager = false) use ($badge, $time): void {
    $url  = article_url((string) $r['slug'], 'live_blog');
    $desc = trim((string) ($r['coverage_desc'] ?: $r['subtitle'] ?? ''));
    $img  = article_image($r, '640/360');
    $state = (string) $r['state'];
    ?>
    <article class="lv-card lv-<?= e($state) ?>" data-key="<?= (int) $r['id'] ?>">
      <a class="lv-img" href="<?= e($url) ?>" tabindex="-1" aria-hidden="true"><img src="<?= e($img) ?>" alt="" width="640" height="360" <?= $eager ? 'fetchpriority="high"' : 'loading="lazy"' ?> decoding="async"></a>
      <div class="lv-body">
        <p class="lv-meta-top"><?= $badge($r) ?><?php if (!empty($r['location'])): ?><span class="lv-loc"><?= icon('location-dot') ?><?= e((string) $r['location']) ?></span><?php endif; ?></p>
        <h3 class="lv-title"><a href="<?= e($url) ?>"><?= e((string) $r['title']) ?></a></h3>
        <?php if ($desc !== ''): ?><p class="lv-desc"><?= e(excerpt($desc, 26)) ?></p><?php endif; ?>
        <dl class="lv-facts">
          <?php if (!empty($r['author_name'])): ?><div><dt>By</dt><dd><?php $au = author_url((string) ($r['author_username'] ?? '')); ?><?= $au !== '' ? '<a href="' . e($au) . '">' . e((string) $r['author_name']) . '</a>' : e((string) $r['author_name']) ?></dd></div><?php endif; ?>
          <?php if (!empty($r['teams'])): ?><div><dt>Team</dt><dd><?= e(implode(', ', $r['teams'])) ?></dd></div><?php endif; ?>
          <div><dt><?= $state === 'upcoming' ? 'Starts' : 'Started' ?></dt><dd><?= $time((string) $r['start_at']) ?></dd></div>
          <?php if ($state === 'ended' && !empty($r['coverage_end'])): ?><div><dt>Ended</dt><dd><?= $time((string) $r['coverage_end']) ?></dd></div>
          <?php elseif ($state !== 'upcoming'): ?><div><dt>Updated</dt><dd><?= $time((string) $r['last_update']) ?></dd></div><?php endif; ?>
          <div><dt>Updates</dt><dd><?= number_format((int) $r['updates_n']) ?></dd></div>
        </dl>
        <a class="btn btn-secondary lv-go" href="<?= e($url) ?>"><?= $state === 'ended' ? 'Read all updates' : ($state === 'upcoming' ? 'See the coverage page' : 'View live updates') ?><span class="sr-only">: <?= e((string) $r['title']) ?></span></a>
      </div>
    </article>
<?php
};
feed_partial($page, $pages, static function () use ($items, $card): void { foreach ($items as $r) { $card($r); } });

$sections = [];
if (!$filtered && $page === 1) {
    $sections = [
        ['lvNow', 'Currently live', LiveBlogs::publicList(['status' => 'live'], 6, 0, 'updated'), 'Nothing is live right now.'],
        ['lvNext', 'Scheduled', LiveBlogs::publicList(['status' => 'scheduled'], 6, 0, 'oldest'), ''],
        ['lvDone', 'Recently completed', $s['completed_display'] === 'hide' ? [] : LiveBlogs::publicList(['status' => 'completed'], 6, 0, 'updated'), ''],
    ];
}
$title = (string) $s['index_title'];
$meta = App\Seo::forArchive([
    'path' => $base, 'title' => $filtered ? ($f['q'] !== '' ? 'Live blogs matching “' . $f['q'] . '”' : $title . ': ' . ['live' => 'live now', 'scheduled' => 'scheduled', 'completed' => 'completed'][$f['status']]) : $title,
    'crumb' => $title, 'page' => $page, 'pages' => $pages, 'total' => $total, 'filtered' => $filtered, 'query' => $query,
    'urls' => array_map(static fn (array $r): string => article_url((string) $r['slug'], 'live_blog'), $items),
    'desc' => (string) $s['index_description'] !== '' ? (string) $s['index_description'] : 'Live coverage on ' . site_name() . ': breaking news, results and events as they happen, with every update in one place.',
]);
require __DIR__ . '/includes/partials/header.php';
$sel = static fn (string $v, string $cur): string => $v === $cur ? ' selected' : '';
?>
<div class="wrap dyn arc lv-index">
  <?= breadcrumb_html($meta['breadcrumbs']) ?>
  <header class="arc-head">
    <h1><?= e($title) ?></h1>
    <p class="arc-desc"><?= e((string) ($meta['description'] ?? '')) ?></p>
    <p class="arc-count lv-counts"><span><strong><?= number_format($counts['live']) ?></strong> live now</span><span><strong><?= number_format($counts['scheduled']) ?></strong> scheduled</span><span><strong><?= number_format($counts['completed']) ?></strong> completed</span></p>
  </header>

  <?php foreach ($sections as [$hid, $label, $rows, $none]): if ($rows === [] && $none === '') { continue; } ?>
  <section class="lv-sec" aria-labelledby="<?= $hid ?>">
    <h2 class="arc-sec-title" id="<?= $hid ?>"><?= e($label) ?></h2>
    <?php if ($rows === []): ?><p class="lv-none"><?= e($none) ?></p><?php else: ?>
    <div class="lv-grid"><?php foreach ($rows as $i => $r) { $card($r, $hid === 'lvNow' && $i === 0); } ?></div>
    <?php endif; ?>
  </section>
  <?php endforeach; ?>

  <section class="lv-sec" aria-labelledby="lvAll">
    <h2 class="arc-sec-title" id="lvAll"><?= $filtered ? 'Results' : 'All live blogs' ?></h2>
    <form class="arc-filters lv-filters" method="get" action="<?= e($base) ?>" role="search" aria-label="Search and filter live blogs">
      <div class="arc-search"><label for="lvQ" class="sr-only">Search live blogs</label><?= icon('search') ?><input id="lvQ" type="search" name="q" value="<?= e($f['q']) ?>" placeholder="Search live blogs" maxlength="100"></div>
      <div class="arc-selects">
        <div class="arc-field"><label for="lvSt">Status</label><select id="lvSt" name="status"><option value="">All</option><option value="live"<?= $sel('live', $f['status']) ?>>Live now</option><option value="scheduled"<?= $sel('scheduled', $f['status']) ?>>Scheduled</option><option value="completed"<?= $sel('completed', $f['status']) ?>>Completed</option></select></div>
        <div class="arc-field"><label for="lvSort">Sort</label><select id="lvSort" name="sort"><?php foreach (LiveBlogs::PUBLIC_SORTS as $k => [$l]): ?><option value="<?= $k ?>"<?= $sel($k, $sort) ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
      </div>
      <div class="arc-actions"><button type="submit" class="btn btn-primary"><?= icon('filter') ?>Apply</button><?php if ($query !== []): ?><a class="btn btn-secondary" href="<?= e($base) ?>"><?= icon('xmark') ?>Clear</a><?php endif; ?></div>
    </form>
    <?php if ($items === []): ?>
      <div class="arc-empty" role="status">
        <h3><?= $filtered ? 'No live blogs match' : 'No live coverage yet' ?></h3>
        <p><?= $filtered ? 'Try another search or status.' : 'Live blogs appear here when coverage is published.' ?></p>
        <?php if ($filtered): ?><a class="btn btn-secondary" href="<?= e($base) ?>">Show all live blogs</a><?php endif; ?>
      </div>
    <?php else: ?>
      <?= pager_summary(['total' => $total, 'from' => ($page - 1) * $per + 1, 'to' => min($total, $page * $per)], 'live blogs') ?>
      <div class="lv-grid" data-feed><?php foreach ($items as $r) { $card($r); } ?></div>
      <?= load_more($page, $pages, $pageUrl, 'live blogs', $total, $per) ?>
      <?= pager($page, $pages, $pageUrl, 'Live blog pages') ?>
    <?php endif; ?>
  </section>
</div>
<?php require __DIR__ . '/includes/partials/footer.php';
