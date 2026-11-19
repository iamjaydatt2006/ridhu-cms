<?php

declare(strict_types=1);

/**
 * Web Stories discovery page: /web-stories/ (featured, latest, categories).
 * /web-stories.php, /web-stories and /web-story answer a 301 to this one address.
 */
require __DIR__ . '/includes/bootstrap.php';

use App\WebStories;

if (str_contains((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH), 'web-stories.php')) {
    redirect(base_url('web-stories/'), 301);
}

$cfg    = WebStories::settings();
$catSlug = (string) ($_GET['category'] ?? '');
$storyCat = $catSlug !== '' ? App\Categories::findBySlug($catSlug) : null;
$catId  = $storyCat ? (int) $storyCat['id'] : 0;
$total  = WebStories::countPublished($catId);
$pages  = max(1, (int) ceil($total / $cfg['per_page']));
$page   = min($pages, max(1, (int) ($_GET['page'] ?? 1)));
$stories = WebStories::published($cfg['per_page'], $catId, ($page - 1) * $cfg['per_page']);
$featured = $page === 1 && $catId === 0 ? WebStories::featured(6) : [];
$cats = WebStories::categoriesInUse();

$meta = App\Seo::forStories(array_map(static fn (array $s): string => WebStories::storyUrl((string) $s['slug']), array_slice($stories, 0, 30)), ['page' => $page, 'pages' => $pages, 'filtered' => $catId > 0]);
if ($storyCat) {
    $meta["title"] = $storyCat["name"] . " Web Stories";
}
require __DIR__ . '/includes/partials/header.php';
?>
<div class="wrap dyn">
  <?= breadcrumb_html($meta['breadcrumbs']) ?>
  <div class="dyn-head">
    <h1><?= $storyCat ? e((string) $storyCat['name']) . ' ' : '' ?>Web Stories</h1>
    <span class="more"><?= number_format($total) ?> <?= $total === 1 ? 'story' : 'stories' ?></span>
  </div>

  <?php if ($cats !== []): ?>
  <nav class="cat-subs" aria-label="Story categories">
    <a href="<?= e(base_url('web-stories/')) ?>"<?= $catId === 0 ? ' aria-current="page"' : '' ?>>All</a>
    <?php foreach ($cats as $c): ?><a href="<?= e(base_url('web-stories/?category=' . rawurlencode((string) $c['slug']))) ?>"<?= $catId === (int) $c['id'] ? ' aria-current="page"' : '' ?>><?= e((string) $c['name']) ?> (<?= (int) $c['n'] ?>)</a><?php endforeach; ?>
  </nav>
  <?php endif; ?>

  <?php if ($total === 0): ?>
    <div class="dyn-empty"><h2>No web stories yet</h2><p>No web stories have been published<?= $storyCat ? ' in ' . e((string) $storyCat['name']) : '' ?> yet. Please check back soon.</p></div>
  <?php else: ?>
    <?php if ($featured !== []): ?>
    <?php $stripStories = $featured; $stripTitle = 'Featured'; $stripId = 'ws-featured'; require __DIR__ . '/includes/partials/story-strip.php'; ?>
    <?php endif; ?>
    <section aria-labelledby="ws-latest"><header class="sec-head"><h2 class="sec-title" id="ws-latest"><?= $page === 1 && $catId === 0 ? 'Latest stories' : 'Stories' ?></h2></header>
    <div class="wsx-grid">
      <?php foreach ($stories as $s): $img = WebStories::cardImage($s); $u = WebStories::storyUrl((string) $s['slug']); $n = count(WebStories::pages($s)); ?>
      <a class="wsx-card" href="<?= e($u) ?>" data-story="<?= e($u) ?>" data-story-title="<?= e((string) $s['title']) ?>">
        <span class="wsx-img media-frame"><?php if ($img !== ''): ?><img loading="lazy" src="<?= e($img) ?>" alt="" width="360" height="640"><?php endif; ?></span>
        <span class="wsx-body">
          <span class="wsx-title"><?= e((string) $s['title']) ?></span>
          <span class="wsx-sub"><?= $n ?> pages<?= !empty($s['category_name']) ? ' · ' . e((string) $s['category_name']) : '' ?> · <time datetime="<?= e(date('c', (int) strtotime((string) $s['published_at']))) ?>"><?= e(fmt_date((string) $s['published_at'], 'M j, Y')) ?></time></span>
        </span>
      </a>
      <?php endforeach; ?>
    </div></section>
    <?= $pages > 1 ? pager($page, $pages, static fn (int $p): string => base_url('web-stories/' . ($catId ? '?category=' . rawurlencode((string) $storyCat['slug']) . ($p > 1 ? '&page=' . $p : '') : ($p > 1 ? '?page=' . $p : ''))), 'Web Stories pagination') : '' ?>
    <script src="<?= e(asset('js/story-player.js')) ?>?v=<?= (int) @filemtime(APP_ROOT . '/assets/js/story-player.js') ?>" defer></script>
  <?php endif; ?>
</div>
<?php require __DIR__ . '/includes/partials/footer.php';
