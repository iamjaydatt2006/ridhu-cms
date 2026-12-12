<?php

declare(strict_types=1);

/**
 * Web Stories discovery: /web-stories/ (featured, trending, latest, categories, tags),
 * /web-stories/category/{slug} and /web-stories/tag/{slug}.
 * /web-stories.php, /web-stories and /web-story answer a 301 to /web-stories/.
 */
require __DIR__ . '/includes/bootstrap.php';

use App\WebStories;

$reqPath = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
if (str_contains($reqPath, 'web-stories.php')) {
    redirect(base_url('web-stories/'), 301);
}
// The older ?category=slug form moves to the clean address.
if (App\Url::route($reqPath) === 'web-stories/' && isset($_GET['category']) && ($old = App\Categories::findBySlug((string) $_GET['category'])) !== null) {
    redirect(base_url('web-stories/category/' . rawurlencode((string) $old['slug'])), 301);
}

$cfg      = WebStories::settings();
$catSlug  = (string) ($_GET['category'] ?? '');
$tagSlug  = strtolower((string) ($_GET['tag'] ?? ''));
$storyCat = $catSlug !== '' ? App\Categories::findBySlug($catSlug) : null;
$catId    = $storyCat ? (int) $storyCat['id'] : 0;
$tagName  = '';
if ($tagSlug !== '') {
    foreach (WebStories::tagsInUse(500) as $t) {
        if ($t['slug'] === $tagSlug) { $tagName = $t['name']; }
    }
}
if (($catSlug !== '' && $storyCat === null) || ($tagSlug !== '' && $tagName === '')) {
    http_response_code(404);
    require __DIR__ . '/404.php';
    exit;
}

// the preferred address of each list (App\Url::preferred): /web-stories/ ends with a slash, a category or tag list does not
$path     = $storyCat ? 'web-stories/category/' . rawurlencode((string) $storyCat['slug']) : ($tagName !== '' ? 'web-stories/tag/' . rawurlencode($tagSlug) : 'web-stories/');
$pageUrl  = static fn (int $p): string => base_url($path . ($p > 1 ? '?page=' . $p : ''));
// a page past the last one answers 404 (it used to repeat the last page under another address)
if ($tagName !== '') {
    $all     = WebStories::byTag($tagSlug, 500);
    $total   = count($all);
    $pg      = App\Pagination::request($total, $cfg['per_page'], $pageUrl);
    $stories = array_slice($all, $pg->offset, $cfg['per_page']);
} else {
    $total   = WebStories::countPublished($catId);
    $pg      = App\Pagination::request($total, $cfg['per_page'], $pageUrl);
    $stories = WebStories::published($cfg['per_page'], $catId, $pg->offset);
}
$page     = $pg->page;
$pages    = $pg->pages;
$home     = $catId === 0 && $tagName === '';
$featured = $home && $page === 1 ? WebStories::featured(6) : [];
$trend    = $home && $page === 1 ? WebStories::trending(6) : [];
// the highlight rows only when they add something: with few stories they would repeat the whole list below
if (count($featured) >= $total) { $featured = []; }
if (count($trend) >= $total) { $trend = []; }
$cats     = WebStories::categoriesInUse();
$tags     = WebStories::tagsInUse(14);
$heading  = $storyCat ? $storyCat['name'] . ' Web Stories' : ($tagName !== '' ? '#' . $tagName . ' Web Stories' : 'Web Stories');

$meta = App\Seo::forStories(array_map(static fn (array $s): string => WebStories::storyUrl((string) $s['slug']), array_slice($stories, 0, 30)), [
    'page' => $page, 'pages' => $pages, 'path' => $path, 'title' => $heading,
    'desc' => $storyCat ? 'Web stories from ' . $storyCat['name'] . ' on ' . App\Seo::siteName() . '.' : ($tagName !== '' ? 'Web stories tagged ' . $tagName . ' on ' . App\Seo::siteName() . '.' : ''),
    'crumb' => $storyCat ? [[(string) $storyCat['name'], App\Seo::canonical($path)]] : ($tagName !== '' ? [['#' . $tagName, App\Seo::canonical($path)]] : []),
]);
$feedSection = ['web-stories', $storyCat ? (string) $storyCat['slug'] : 'all', 'Web Stories'];
require __DIR__ . '/includes/partials/header.php';

$card = static function (array $s): void {
    $img = WebStories::cardImage($s); $u = WebStories::storyUrl((string) $s['slug']);
    ?>
      <a class="wsx-card" href="<?= e($u) ?>" data-story="<?= e($u) ?>" data-story-title="<?= e((string) $s['title']) ?>">
        <span class="wsx-img media-frame"><?php if ($img !== ''): ?><img loading="lazy" src="<?= e($img) ?>" alt="<?= e((string) $s['title']) ?>" width="360" height="640"><?php endif; ?></span>
        <span class="wsx-body">
          <?php if (!empty($s['category_name'])): ?><span class="wsx-cat"><?= e((string) $s['category_name']) ?></span><?php endif; ?>
          <span class="wsx-title"><?= e((string) $s['title']) ?></span>
          <span class="wsx-sub"><?= e(App\Seo::siteName()) ?> · <time datetime="<?= e(date('c', (int) strtotime((string) $s['published_at']))) ?>"><?= e(fmt_date((string) $s['published_at'], 'M j, Y')) ?></time><?= ($s['live_mode'] ?? 'off') === 'live' ? ' · <strong class="wsx-live">Live</strong>' : '' ?></span>
        </span>
      </a>
    <?php
};
?>
<div class="wrap dyn">
  <?= breadcrumb_html($meta['breadcrumbs']) ?>
  <div class="dyn-head">
    <h1><?= e($heading) ?></h1>
    <span class="more"><?= number_format($total) ?> <?= $total === 1 ? 'story' : 'stories' ?> · <a href="<?= e(App\Feed::url('rss', 'web-stories', $storyCat ? (string) $storyCat['slug'] : 'all')) ?>">RSS</a></span>
  </div>

  <?php if ($cats !== []): ?>
  <nav class="cat-subs" aria-label="Story categories">
    <a href="<?= e(base_url('web-stories/')) ?>"<?= $home ? ' aria-current="page"' : '' ?>>All</a>
    <?php foreach ($cats as $c): ?><a href="<?= e(base_url('web-stories/category/' . rawurlencode((string) $c['slug']))) ?>"<?= $catId === (int) $c['id'] ? ' aria-current="page"' : '' ?>><?= e((string) $c['name']) ?> (<?= (int) $c['n'] ?>)</a><?php endforeach; ?>
  </nav>
  <?php endif; ?>
  <?php if ($tags !== []): ?>
  <nav class="cat-subs" aria-label="Story tags">
    <?php foreach ($tags as $t): ?><a href="<?= e(base_url('web-stories/tag/' . rawurlencode($t['slug']))) ?>"<?= $tagSlug === $t['slug'] ? ' aria-current="page"' : '' ?>>#<?= e($t['name']) ?></a><?php endforeach; ?>
  </nav>
  <?php endif; ?>

  <?php if ($total === 0): ?>
    <div class="dyn-empty"><h2>No web stories yet</h2><p>No web stories have been published here yet. Please check back soon.</p></div>
  <?php else: ?>
    <?php if ($featured !== []): $stripStories = $featured; $stripTitle = 'Featured'; $stripId = 'ws-featured'; require __DIR__ . '/includes/partials/story-strip.php'; endif; ?>
    <?php if ($trend !== []): $stripStories = $trend; $stripTitle = 'Trending stories'; $stripId = 'ws-trending'; require __DIR__ . '/includes/partials/story-strip.php'; endif; ?>
    <section aria-labelledby="ws-latest"><header class="sec-head"><h2 class="sec-title" id="ws-latest"><?= $home && $page === 1 ? 'Latest stories' : 'Stories' ?></h2></header>
    <div class="wsx-grid"><?php foreach ($stories as $s) { $card($s); } ?></div></section>
    <?= $pg->nav('stories', 'Web Stories pagination') ?>
    <script src="<?= e(asset('js/story-player.js')) ?>?v=<?= (int) @filemtime(APP_ROOT . '/assets/js/story-player.js') ?>" defer></script>
  <?php endif; ?>
</div>
<?php require __DIR__ . '/includes/partials/footer.php';
