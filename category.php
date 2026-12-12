<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

use App\Articles;
use App\Categories;

$slug = trim((string) ($_GET['slug'] ?? ''));
$category = $slug !== '' ? Categories::findBySlug($slug) : null;
App\PageCache::depend($category === null ? 'missing:category' : 'category:' . (int) $category['id']);   // dropped when a story in this category changes

if ($category === null) {
    if (($moved = App\Archive::movedTo('category', $slug)) !== null) {   // renamed or merged: 301 to the current address
        $rest = array_diff_key($_GET, ['slug' => 1]);
        header('Location: ' . $moved . ($rest !== [] ? '?' . http_build_query($rest) : ''), true, 301);
        exit;
    }
    http_response_code(404);
    require __DIR__ . '/404.php';
    exit;
}

$catId   = (int) $category['id'];
$perPage = max(4, (int) setting('posts_per_page', '12'));
$total   = Articles::countByCategory($catId);
$pg      = App\Pagination::request($total, $perPage, static fn (int $p): string => category_url($category['slug']) . ($p > 1 ? '?page=' . $p : ''));
$page    = $pg->page;
$pages   = $pg->pages;
$offset  = $pg->offset;

$items    = Articles::byCategory($catId, $perPage, $offset);
$vids     = Articles::byType('video', 4);

$catParents = [];
for ($pc = $category, $guard = 0; !empty($pc['parent_id']) && $guard < 4; $guard++) {
    $pc = Categories::find((int) $pc['parent_id']);
    if (!$pc) { break; }
    array_unshift($catParents, [(string) $pc['name'], category_url((string) $pc['slug'])]);
}
$meta = App\Seo::forCategory($category, $catParents, array_map(static fn (array $a): string => article_url((string) $a['slug']), $items), $page, $pages, $total);

$feedSection = ['category', (string) $category['slug'], (string) $category['name']];   // feed autodiscovery for this section
require __DIR__ . '/includes/partials/header.php';
?>
<div class="wrap dyn">
  <?= breadcrumb_html($meta['breadcrumbs']) ?>
  <div class="dyn-head">
    <h1><?= e($category['name']) ?></h1>
    <span class="more"><?= number_format($total) ?> published article<?= $total === 1 ? '' : 's' ?><?= $pages > 1 ? ' · page ' . $page . ' of ' . $pages : '' ?></span>
  </div>
  <?php if (trim((string) ($category['description'] ?? '')) !== ''): ?><p class="arc-desc cat-desc"><?= e(trim(strip_tags((string) $category['description']))) ?></p><?php endif; ?>
  <?php $relCats = App\Archive::relatedCategories($category); if ($relCats !== []): ?>
  <nav class="arc-related" aria-label="Related categories"><span class="arc-related-h"><?= icon('folder') ?>Related</span>
    <?php foreach ($relCats as $rc): ?><a href="<?= e(category_url((string) $rc['slug'])) ?>"><?= e((string) $rc['name']) ?></a><?php endforeach; ?>
    <a class="arc-related-all" href="<?= e(categories_url()) ?>">All categories</a>
  </nav>
  <?php endif; ?>
  <?php $subCats = Categories::children($catId); if ($subCats !== []): ?>
  <nav class="cat-subs" aria-label="<?= e($category['name']) ?>">
    <?php foreach ($subCats as $s): ?><a href="<?= e(category_url($s['slug'])) ?>"><?= e($s['name']) ?></a><?php endforeach; ?>
  </nav>
  <?php endif; ?>

  <?php if ($page === 1): $stripStories = App\WebStories::published(8, $catId); $stripTitle = $category['name'] . ' Web Stories'; $stripId = 'sec-cat-stories'; require __DIR__ . '/includes/partials/story-strip.php'; endif; ?>
  <div class="dyn-layout">
    <!-- Main column -->
    <div class="dyn-main">
      <?= ad_block('category_top', 'Advertisement above the stories') ?>
      <?php if ($items === []): ?>
      <div class="dyn-empty"><h2>No articles yet</h2><p>Check back soon for the latest <?= e($category['name']) ?> news, or <a href="<?= e(articles_archive_url()) ?>">browse all articles</a>.</p></div>
      <?php else: ?>
      <div class="dyn-grid" data-listing>
        <?php foreach ($items as $a) { card($a); } ?>
      </div>

      <?= $pg->nav('stories', $category['name'] . ' pages') ?>
      <?php endif; ?>
    </div>

    <!-- Sidebar -->
    <aside class="dyn-side-col">
      <?= ad_block('sidebar_top', 'Advertisement at the top of the sidebar', 'dyn-widget ad-slot') ?>
      <?php
      // editorial widgets up to about the height of this page's story list, without the stories it already shows
      $sidePick = new App\Layout\Picker();
      $sidePick->mark($items);
      $widgets = App\Layout\Widgets::build($sidePick, App\Layout\Picker::height($items, static fn (array $a): float => App\Layout\Fit::card($a)) - ($vids !== [] ? 400 : 0));
      $variant = 'dyn';
      require __DIR__ . '/includes/partials/side-widgets.php';
      ?>

      <?php
      // Sidebar "Live TV": a manually-set live id wins; otherwise play the channel's
      // uploads playlist (derived from a UC… id, or resolved via the API). Mirrors the
      // main Live TV page so this widget never embeds an empty/broken video id.
      $sbLiveRaw = trim((string) setting('youtube_live_id', ''));
      $sbLiveId  = preg_match('#^[A-Za-z0-9_-]{11}$#', $sbLiveRaw) ? $sbLiveRaw : ''; // ignore non-id values (e.g. a full URL)
      $sbChannel = trim((string) setting('youtube_channel_id', ''));
      $sbCh      = \App\YouTube::channel();
      $sbUploads = is_array($sbCh) ? (string) ($sbCh['uploads'] ?? '') : '';
      if ($sbUploads === '' && preg_match('#^UC[\w-]{20,}$#', $sbChannel)) {
          $sbUploads = 'UU' . substr($sbChannel, 2);
      }
      $sbHasVideos = !is_array($sbCh) || (int) ($sbCh['videos'] ?? 0) !== 0; // hide if the channel has 0 uploads
      if ($sbLiveId !== '') {
          $sbEmbed = 'https://www.youtube-nocookie.com/embed/' . rawurlencode($sbLiveId) . '?rel=0';
      } elseif ($sbUploads !== '' && $sbHasVideos) {
          $sbEmbed = 'https://www.youtube.com/embed/videoseries?list=' . rawurlencode($sbUploads) . '&rel=0&modestbranding=1';
      } else {
          $sbEmbed = '';
      }
      ?>
      <?php if ($sbEmbed !== ''): ?>
      <div class="dyn-widget">
        <h2 class="widget-title">Live TV</h2>
        <div class="yt-live"><iframe src="<?= e($sbEmbed) ?>" title="<?= e(site_name()) ?> Live TV" loading="lazy" frameborder="0" allow="accelerometer; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share" allowfullscreen></iframe></div>
      </div>
      <?php endif; ?>

      <?php
      // the box would stand directly under the top banner, or (with no videos after it) end the sidebar right above the
      // footer banner: then it is left out (one banner per spot)
      $sbBoxOk = ($widgets !== [] || $sbEmbed !== '' || !ad_shown('sidebar_top')) && ($vids !== [] || !ad_available('footer'));
      ?>
      <?php if ($sbBoxOk && ($adHtml = ad_slot('sidebar_300x250', '300x250'))): ?>
      <div class="dyn-widget ad-slot">
        <span class="ad-tag">Advertisement</span>
        <?= $adHtml ?>
      </div>
      <?php endif; ?>

      <?php if ($vids !== []): ?>
      <div class="dyn-widget">
        <h2 class="widget-title">Latest Videos</h2>
        <ol class="dyn-rank dyn-rank--video">
          <?php foreach ($vids as $a): ?>
          <li><?= icon('play', 'n') ?><a href="<?= e(article_url($a['slug'])) ?>"><?= e($a['title']) ?></a></li>
          <?php endforeach; ?>
        </ol>
      </div>
      <?php endif; ?>
      <?= ($vids !== [] || !ad_shown('sidebar_300x250')) && !ad_available('footer') ? ad_block('sidebar_bottom', 'Advertisement at the bottom of the sidebar', 'dyn-widget ad-slot') : '' /* never directly under another banner, nor right above the footer banner */ ?>
    </aside>
  </div>
</div>
<?php require __DIR__ . '/includes/partials/footer.php';
