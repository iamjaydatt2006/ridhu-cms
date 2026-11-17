<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

use App\Articles;
use App\Categories;

$slug = trim((string) ($_GET['slug'] ?? ''));
$category = $slug !== '' ? Categories::findBySlug($slug) : null;

if ($category === null) {
    http_response_code(404);
    require __DIR__ . '/404.php';
    exit;
}

$catId   = (int) $category['id'];
$perPage = max(4, (int) setting('posts_per_page', '12'));
$page    = max(1, (int) ($_GET['page'] ?? 1));
$total   = Articles::countByCategory($catId);
$pages   = max(1, (int) ceil($total / $perPage));
$page    = min($page, $pages);
$offset  = ($page - 1) * $perPage;

$items    = Articles::byCategory($catId, $perPage, $offset);
$mostRead = Articles::mostRead(6);
$vids     = Articles::byType('video', 4);

$canonical = category_url($category['slug']) . ($page > 1 ? '?page=' . $page : '');
$meta = [
    'title'       => ($category['meta_title'] ?: $category['name']) . ' — ' . setting('site_name', 'Blue Tick News'),
    'description' => $category['meta_desc'] ?: ($category['name'] . ' — latest news, updates and analysis.'),
    'canonical'   => $canonical,
    'prev'        => $page > 1 ? category_url($category['slug']) . ($page > 2 ? '?page=' . ($page - 1) : '') : null,
    'next'        => $page < $pages ? category_url($category['slug']) . '?page=' . ($page + 1) : null,
    'active'      => $category['slug'],
    'jsonld'      => [[
        '@context'    => 'https://schema.org',
        '@type'       => 'CollectionPage',
        'name'        => $category['name'],
        'url'         => category_url($category['slug']),
        'inLanguage'  => 'en',
        'isPartOf'    => ['@type' => 'WebSite', 'url' => base_url() . '/'],
        'publisher'   => ['@type' => 'NewsMediaOrganization', 'name' => setting('site_name', 'Blue Tick News')],
    ]],
];

require __DIR__ . '/includes/partials/header.php';
?>
<div class="wrap dyn">
  <div class="dyn-head">
    <h1><?= e($category['name']) ?></h1>
    <span class="more"><?= (int) $total ?> Articles</span>
  </div>
  <?php $subCats = Categories::children($catId); if ($subCats !== []): ?>
  <nav class="cat-subs" aria-label="<?= e($category['name']) ?>">
    <?php foreach ($subCats as $s): ?><a href="<?= e(category_url($s['slug'])) ?>"><?= e($s['name']) ?></a><?php endforeach; ?>
  </nav>
  <?php endif; ?>

  <div class="dyn-layout">
    <!-- Main column -->
    <div class="dyn-main">
      <?php if ($items === []): ?>
      <div class="dyn-empty"><h2>No articles yet</h2><p>Check back soon for the latest <?= e($category['name']) ?> news.</p></div>
      <?php else: ?>
      <div class="dyn-grid">
        <?php foreach ($items as $a) { card($a); } ?>
      </div>

      <?= pager($page, $pages, static fn (int $p): string => category_url($category['slug']) . ($p > 1 ? '?page=' . $p : '')) ?>
      <?php endif; ?>
    </div>

    <!-- Sidebar -->
    <aside class="dyn-side-col">
      <?php if ($mostRead !== []): ?>
      <div class="dyn-widget">
        <h2 class="widget-title">Most Read</h2>
        <ol class="dyn-rank">
          <?php foreach ($mostRead as $i => $a): ?>
          <li><span class="n"><?= $i + 1 ?></span><a href="<?= e(article_url($a['slug'])) ?>"><?= e($a['title']) ?></a></li>
          <?php endforeach; ?>
        </ol>
      </div>
      <?php endif; ?>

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
        <div class="yt-live"><iframe src="<?= e($sbEmbed) ?>" title="<?= e(setting('site_name', 'Blue Tick News')) ?> Live TV" loading="lazy" frameborder="0" allow="accelerometer; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share" allowfullscreen></iframe></div>
      </div>
      <?php endif; ?>

      <?php if ($adHtml = ad_slot('sidebar_300x250', '300x250')): ?>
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
    </aside>
  </div>
</div>
<?php require __DIR__ . '/includes/partials/footer.php';
