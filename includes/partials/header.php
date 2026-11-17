<?php
declare(strict_types=1);

/**
 * Shared site header: <head> + SEO, top bar, main nav (dynamic categories),
 * trending strip (dynamic) and the opening <main>.
 *
 * Pages set $meta (array) before requiring this file. See seo_defaults().
 *
 * @var array<string,mixed> $meta
 */

$seo      = seo_defaults($meta ?? []);
ob_start('seo_eager_first_image');   // first picture = LCP element: load it at once (see helpers.php)
// og:image must be an absolute URL for social scrapers (uploaded images are root-relative).
$ogImage  = (string) ($seo['og_image'] ?? '');
if ($ogImage !== '' && $ogImage[0] === '/') {
    $ogImage = base_url(ltrim($ogImage, '/'));
}
$navCats  = App\Categories::menu();
$navSubs  = App\Categories::menuChildren();
// Breaking-news ticker: stories marked "Breaking" in the admin; with none marked, the latest headlines
// (labelled "ताज़ा खबरें"); with no stories at all the ticker is hidden. Cached for a minute.
$bvTicker = App\Cache::remember('breaking_ticker_v2', 60, static function (): array {
    $rows = App\Articles::breaking(10);
    $live = $rows !== [];
    if (!$live) {
        $rows = App\Articles::latest(8);
    }
    $newest = App\Articles::latest(1)[0]['published_at'] ?? null;
    return ['live' => $live, 'updated' => $newest ? (string) $newest : '', 'items' => array_map(
        static fn (array $a): array => ['slug' => (string) $a['slug'], 'title' => (string) $a['title']],
        $rows
    )];
});
if ($bvTicker['items'] === []) {
    // no stories yet: keep the bar in place with a plain line (no link, not labelled as breaking)
    $bvTicker = ['live' => false, 'updated' => '', 'items' => [['slug' => '', 'title' => 'Stay connected with ' . (setting('site_name', '') ?: 'Blue Tick News') . ' for the latest news']]];
}
// Cache-busting asset version = newest mtime of the CSS/JS bundle, so any edit
// auto-busts the browser cache (no more manually bumping a hard-coded number).
$ver = (string) (@max(
    (int) @filemtime(APP_ROOT . '/assets/css/site.css'),
    (int) @filemtime(APP_ROOT . '/assets/js/main.js')
) ?: '1');
// Secondary navigation: trending topics (Admin → Settings → trending_tags).
$hdTags = array_values(array_filter(array_map('trim', explode(',', (string) setting('trending_tags', '')))));
$hdSite = (string) setting('site_name', 'Blue Tick News');
?>
<!DOCTYPE html>
<html lang="en" dir="ltr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="theme-color" content="#ffffff">
<meta name="csrf-token" content="<?= e(csrf_token()) ?>">
<meta name="like-url" content="<?= e(base_url('like.php')) ?>">
<meta name="share-url" content="<?= e(base_url('share.php')) ?>">

<!-- SEO -->
<title><?= e($seo['title']) ?></title>
<meta name="description" content="<?= e($seo['description']) ?>">
<?php if (!empty($seo['keywords'])): ?>
<meta name="keywords" content="<?= e($seo['keywords']) ?>">
<?php endif; ?>
<meta name="author" content="<?= e($seo['site_name']) ?>">
<meta name="robots" content="<?= e($seo['robots']) ?>">
<link rel="canonical" href="<?= e($seo['canonical']) ?>">
<?php if (!empty($seo['prev'])): ?><link rel="prev" href="<?= e((string) $seo['prev']) ?>">
<?php endif; ?><?php if (!empty($seo['next'])): ?><link rel="next" href="<?= e((string) $seo['next']) ?>">
<?php endif; ?>
<link rel="alternate" type="application/rss+xml" title="<?= e($seo['site_name']) ?> — RSS" href="<?= e(base_url('feed')) ?>">
<meta name="push-api" content="<?= e(base_url('api/v1/push')) ?>">
<meta name="push-sw" content="<?= e(base_url('sw.js')) ?>">
<?php
  // Search-engine / social site-ownership checks (Admin → Site Settings → Tracking & Analytics).
  foreach (['google_site_verification' => 'google-site-verification', 'bing_site_verification' => 'msvalidate.01', 'facebook_domain_verification' => 'facebook-domain-verification'] as $vk => $vn) {
      $vv = preg_replace('/[^A-Za-z0-9_\-]/', '', (string) setting($vk, ''));
      if ($vv !== '') { echo '<meta name="' . $vn . '" content="' . e($vv) . '">' . "
"; }
  }
?>

<!-- hreflang: this is an English site — en/x-default both point to THIS page (matches canonical). -->
<link rel="alternate" hreflang="en" href="<?= e($seo['canonical']) ?>">
<link rel="alternate" hreflang="x-default" href="<?= e($seo['canonical']) ?>">

<!-- Open Graph -->
<meta property="og:type" content="<?= e($seo['og_type']) ?>">
<meta property="og:site_name" content="<?= e($seo['site_name']) ?>">
<meta property="og:title" content="<?= e($seo['title']) ?>">
<meta property="og:description" content="<?= e($seo['description']) ?>">
<meta property="og:url" content="<?= e($seo['canonical']) ?>">
<meta property="og:image" content="<?= e($ogImage) ?>">
<meta property="og:locale" content="en_IN">
<?php if (!empty($seo['article']) && is_array($seo['article'])): $art = $seo['article']; ?>
<?php if (!empty($art['published'])): ?><meta property="article:published_time" content="<?= e($art['published']) ?>">
<?php endif; ?><?php if (!empty($art['modified'])): ?><meta property="article:modified_time" content="<?= e($art['modified']) ?>">
<?php endif; ?><?php if (!empty($art['section'])): ?><meta property="article:section" content="<?= e($art['section']) ?>">
<?php endif; ?><?php foreach (array_slice((array) ($art['tags'] ?? []), 0, 10) as $tag): ?><meta property="article:tag" content="<?= e($tag) ?>">
<?php endforeach; ?>
<?php endif; ?>

<!-- Twitter Card -->
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="<?= e($seo['title']) ?>">
<meta name="twitter:description" content="<?= e($seo['description']) ?>">
<meta name="twitter:image" content="<?= e($ogImage) ?>">
<?php
  // twitter:site handle derived from the admin X/Twitter URL setting (Settings → Social Links).
  $twHandle = '';
  $sx = trim((string) setting('social_x', ''));
  if ($sx !== '' && $sx !== '#' && preg_match('#(?:twitter\.com|x\.com)/@?([A-Za-z0-9_.]{1,30})#i', $sx, $twm)) {
      $twHandle = '@' . trim($twm[1], '.');
  }
?>
<?php if ($twHandle !== ''): ?>
<meta name="twitter:site" content="<?= e($twHandle) ?>">
<?php endif; ?>

<!-- Favicon -->
<?php $favicon = brand_asset('brand_favicon', 'img/favicon-192.png'); ?>
<link rel="icon" href="<?= e($favicon) ?>">
<link rel="shortcut icon" href="<?= e($favicon) ?>">
<link rel="apple-touch-icon" href="<?= e(brand_asset('brand_favicon', 'img/apple-touch-icon.png')) ?>">
<link rel="manifest" href="<?= e(base_url('manifest.php')) ?>">

<!-- Fonts -->
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:opsz,wght@14..32,400..700&display=swap" rel="stylesheet">

<!-- Styles -->
<link rel="stylesheet" href="<?= asset('css/site.css') ?>?v=<?= $ver ?>">
<!-- Admin Branding colour theme (Settings → Branding) — shared by site + admin -->
<?= brand_theme_css() ?>

<!-- Schema.org JSON-LD -->
<?php foreach ($seo['jsonld'] as $block): ?>
<script type="application/ld+json"><?= json_encode($block, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?></script>
<?php endforeach; ?>

<?php /* Google tag (gtag.js) — id managed in Admin → Site Settings → Tracking. Sanitised to [A-Za-z0-9-]. */ ?>
<?php /* Analytics (ga_measurement_id) and Ads (google_ads_id) share one gtag.js; each ID is configured once. */ ?>
<?php
$gtagIds = [];
foreach (['ga_measurement_id', 'google_ads_id'] as $gk) {
    $gv = preg_replace('/[^A-Za-z0-9\-]/', '', (string) setting($gk, ''));
    if ($gv !== '' && !in_array($gv, $gtagIds, true)) {
        $gtagIds[] = $gv;
    }
}
?>
<?php if ($gtagIds !== []): ?>
<!-- Google tag (gtag.js) -->
<script async src="https://www.googletagmanager.com/gtag/js?id=<?= $gtagIds[0] ?>"></script>
<script>
  window.dataLayer = window.dataLayer || [];
  function gtag(){dataLayer.push(arguments);}
  gtag('js', new Date());
<?php foreach ($gtagIds as $gid): ?>
  gtag('config', '<?= $gid ?>');
<?php endforeach; ?>
</script>
<?php endif; ?>
</head>
<body>
<a class="skip-link" href="#main-content">Skip to main content</a>

<!-- ====================  HEADER: utility bar + masthead  ==================== -->
<header class="site-header">
  <div class="util-bar">
    <div class="wrap util-inner">
      <ul class="util-list">
        <li class="util-date"><time datetime="<?= e(date('Y-m-d')) ?>"><?= e(date('D, M j, Y')) ?></time><?php if ($bvTicker['updated'] !== ''): ?><span class="util-upd" aria-hidden="true">|</span><span class="util-upd">Updated <?= e(date('h:i A', (int) strtotime($bvTicker['updated']))) ?> IST</span><?php endif; ?></li>
        <li class="util-hide-sm"><a href="<?= e(base_url('web-stories.php')) ?>"<?= ($seo['active'] === 'web-stories') ? ' aria-current="page"' : '' ?>>Web Stories</a></li>
        <li class="util-hide-sm"><a href="<?= e(base_url('feed')) ?>">RSS</a></li>
        <li class="util-hide-sm util-follow" aria-label="Follow us"><?= follow_icons('sm') ?></li>
      </ul>
      <a class="util-signin" href="<?= e(base_url('admin/login.php')) ?>">Sign In</a>
    </div>
  </div>

  <div class="masthead">
    <div class="wrap masthead-inner">
      <button class="icon-btn tp-ham" id="hamburger" type="button" aria-label="Open menu" aria-controls="drawer" title="Menu">
        <?= icon('menu') ?>
      </button>
      <a class="tp-brand" href="<?= e(base_url()) ?>" aria-label="<?= e($hdSite) ?> home">
        <img class="brand-word" src="<?= e(brand_asset('brand_logo', 'img/logo.webp')) ?>" width="1200" height="177" alt="<?= e($hdSite) ?>"
             onerror="this.style.display='none';this.nextElementSibling.style.display='block'">
        <span class="brand-fallback" hidden><?= e($hdSite) ?></span>
      </a>
      <a class="icon-btn mh-search" href="<?= e(base_url('search')) ?>" aria-label="Search" title="Search">
        <?= icon('search') ?>
      </a>
    </div>
  </div>
</header>

<!-- ====================  PRIMARY NAV (dynamic categories)  ==================== -->
<nav class="tp-nav" aria-label="Main menu">
  <div class="wrap tp-nav-inner">
    <a class="tp-nav-logo" href="<?= e(base_url()) ?>" aria-label="<?= e($hdSite) ?> home" tabindex="-1"><img src="<?= e(brand_asset('brand_logo', 'img/logo.webp')) ?>" width="1200" height="177" alt=""></a>
    <?php /* Every category sits in the bar; whatever doesn't fit moves into "More" (assets/js/main.js → fitMenu). */ ?>
    <ul class="tp-menu" id="tpMenu">
      <li><a href="<?= e(base_url()) ?>"<?= ($seo['active'] === 'home') ? ' class="active" aria-current="page"' : '' ?>>Home</a></li>
      <?php foreach ($navCats as $cat): $subs = ($seo['active'] === 'home') ? [] : ($navSubs[(int) $cat['id']] ?? []); $isAct = $seo['active'] === $cat['slug'] || in_array($seo['active'], array_column($subs, 'slug'), true); ?>
      <li class="mi<?= $subs !== [] ? ' has-sub' : '' ?>"><a href="<?= e(category_url($cat['slug'])) ?>"<?= $isAct ? ' class="active" aria-current="page"' : '' ?>><?= e($cat['name']) ?></a>
        <?php if ($subs !== []): ?><div class="drop sub"><?php foreach ($subs as $s): ?><a href="<?= e(category_url($s['slug'])) ?>"><?= e($s['name']) ?></a><?php endforeach; ?></div><?php endif; ?>
      </li>
      <?php endforeach; ?>
      <li class="tp-more" hidden><a href="#" aria-haspopup="true">More <?= icon('chevron-down', 'cr') ?></a><div class="drop"></div></li>
    </ul>
    <div class="tp-nav-right">
      <a class="icon-btn tp-srch" id="searchToggle" href="<?= e(base_url('search')) ?>" aria-label="Search" title="Search">
        <?= icon('search') ?>
      </a>
      <button class="icon-btn js-open-drawer" type="button" aria-label="All sections" aria-controls="drawer" title="All sections">
        <?= icon('menu') ?>
      </button>
    </div>
  </div>
</nav>

<?php if ($hdTags !== []): ?>
<!-- ====================  SECONDARY NAV: trending topics  ==================== -->
<nav class="sub-nav" aria-label="Trending topics">
  <div class="wrap sub-nav-inner">
    <span class="sub-nav-label">Trending</span>
    <ul class="sub-nav-list">
      <?php foreach ($hdTags as $hdTag): ?><li><a href="<?= e(base_url('search?q=' . urlencode($hdTag))) ?>"><?= e($hdTag) ?></a></li><?php endforeach; ?>
    </ul>
  </div>
</nav>
<?php endif; ?>

<!-- ====================  BREAKING / LATEST TICKER  ==================== -->
<?php if ($bvTicker['items'] !== []): ?>
<div class="wrap">
  <div class="bv-breaking<?= $bvTicker['live'] ? ' is-live' : '' ?>" role="region" aria-label="<?= $bvTicker['live'] ? 'Breaking News' : 'Latest News' ?>">
    <span class="bv-br-label"><?= $bvTicker['live'] ? 'Breaking' : 'Latest' ?></span>
    <div class="bv-br-view">
      <div class="bv-br-track" style="--bv-dur:<?= max(30, count($bvTicker['items']) * 9) ?>s">
        <?php for ($s = 0; $s < 2; $s++): ?>
        <span class="bv-br-set"<?= $s ? ' aria-hidden="true"' : '' ?>><?php foreach ($bvTicker['items'] as $it): ?><?php if ($it['slug'] !== ''): ?><a href="<?= e(article_url($it['slug'])) ?>"<?= $s ? ' tabindex="-1"' : '' ?>><?= e($it['title']) ?></a><?php else: ?><span class="bv-br-plain"><?= e($it['title']) ?></span><?php endif; ?><?php endforeach; ?></span>
        <?php endfor; ?>
      </div>
    </div>
  </div>
</div>
<?php endif; ?>

<!-- ====================  LEADERBOARD AD  ==================== -->
<?php if ($adHtml = ad_slot('header_leaderboard', '970x90')): ?>
<div class="wrap tp-ad">
  <div class="lbl">Advertisement</div>
  <?= $adHtml ?>
</div>
<?php endif; ?>

<main id="main-content">
