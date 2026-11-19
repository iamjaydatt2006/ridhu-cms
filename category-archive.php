<?php

declare(strict_types=1);

/**
 * /category/ — directory of every active category with its published article count and latest story.
 * Order: most recently active first (configurable in Admin → Settings → Content, or ?order=).
 */
require __DIR__ . '/includes/bootstrap.php';

use App\Archive;

$q       = is_string($_GET['q'] ?? null) ? mb_substr(trim(strip_tags($_GET['q'])), 0, 60) : '';
$reqOrd  = is_string($_GET['order'] ?? null) && isset(Archive::CATEGORY_ORDERS[$_GET['order']]) ? (string) $_GET['order'] : '';
$order   = Archive::categoryOrder($reqOrd);
$query   = array_filter(['q' => $q, 'order' => $reqOrd !== '' && $reqOrd !== Archive::categoryOrder() ? $reqOrd : ''], static fn ($v): bool => $v !== '');
$base    = categories_url();
$per     = Archive::perPage('archive_categories_per_page', 12);
$total   = Archive::countCategories($q);
$pages   = max(1, (int) ceil($total / $per));
$pageUrl = static fn (int $p): string => archive_page_url($base, $query, $p);
Archive::cleanQuery($base, $query);
$page    = Archive::page($pages, $pageUrl);
$cats    = Archive::categories($order, $per, ($page - 1) * $per, $q);

$renderCard = static function (array $c): void { ?>
  <article class="cc" data-key="c<?= (int) $c['id'] ?>">
    <a class="cc-img media-frame" href="<?= e(category_url((string) $c['slug'])) ?>" tabindex="-1" aria-hidden="true">
      <?php if ($c['image'] !== null): ?><img src="<?= e(article_image($c['image'], '640/360')) ?>"<?= img_srcset((string) $c['image']['featured_image'], '(max-width:576px) 100vw, (max-width:992px) 50vw, 320px') ?> alt="" width="640" height="360" loading="lazy" decoding="async">
      <?php else: ?><span class="cc-ph"><?= icon('folder') ?></span><?php endif; ?>
    </a>
    <div class="cc-body">
      <h2 class="cc-title"><a href="<?= e(category_url((string) $c['slug'])) ?>"><?= e((string) $c['name']) ?></a></h2>
      <?php if (trim((string) $c['description']) !== ''): ?><p class="cc-desc"><?= e(mb_strimwidth(trim(strip_tags((string) $c['description'])), 0, 140, '…')) ?></p><?php endif; ?>
      <p class="cc-count"><?= icon('newspaper') ?><?= (int) $c['n'] === 0 ? 'No published articles yet' : number_format((int) $c['n']) . ' published article' . ((int) $c['n'] === 1 ? '' : 's') ?></p>
      <?php if ($c['latest'] !== null): ?>
      <p class="cc-latest"><span class="cc-lbl">Latest</span> <a href="<?= e(article_url((string) $c['latest']['slug'])) ?>"><?= e(mb_strimwidth((string) $c['latest']['title'], 0, 90, '…')) ?></a>
        <time datetime="<?= e(date('c', strtotime((string) $c['latest']['published_at']))) ?>"><?= e(date('j M Y', strtotime((string) $c['latest']['published_at']))) ?></time></p>
      <?php endif; ?>
      <a class="btn btn-secondary cc-btn" href="<?= e(category_url((string) $c['slug'])) ?>">View all articles<span class="sr-only"> in <?= e((string) $c['name']) ?></span><?= icon('arrow-right') ?></a>
    </div>
  </article>
<?php };
feed_partial($page, $pages, static function () use ($cats, $renderCard): void { foreach ($cats as $c) { $renderCard($c); } });

$site = (string) setting('site_name', 'Blue Tick News');
$meta = App\Seo::forArchive([
    'path' => $base, 'title' => 'News Categories', 'crumb' => 'Categories', 'page' => $page, 'pages' => $pages, 'total' => $total, 'filtered' => $q !== '' || $query !== [],
    'query' => $query, 'urls' => array_map(static fn (array $c): string => category_url((string) $c['slug']), $cats),
    'desc' => 'All ' . $total . ' news sections on ' . $site . ' with the number of published articles and the latest story in each.',
]);
require __DIR__ . '/includes/partials/header.php';
?>
<div class="wrap dyn arc">
  <?= breadcrumb_html($meta['breadcrumbs']) ?>
  <header class="arc-head">
    <h1>Categories</h1>
    <p class="arc-desc">Every news section on <?= e($site) ?>, with how many articles each one has and its latest story.</p>
    <p class="arc-count"><?= icon('folder') ?><span><strong><?= number_format(Archive::countCategories()) ?></strong> active categories · <a href="<?= e(articles_archive_url()) ?>">all articles</a></span></p>
  </header>

  <form class="arc-filters arc-filters--slim" method="get" action="<?= e($base) ?>" role="search" aria-label="Find a category">
    <div class="arc-search"><label for="ccQ" class="sr-only">Find a category by name</label><?= icon('search') ?><input id="ccQ" type="search" name="q" value="<?= e($q) ?>" placeholder="Find a category" maxlength="60"></div>
    <div class="arc-field"><label for="ccOrder">Order</label>
      <select id="ccOrder" name="order"><?php foreach (Archive::CATEGORY_ORDERS as $k => $l): ?><option value="<?= $k ?>"<?= $order === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
    <div class="arc-actions"><button type="submit" class="btn btn-primary"><?= icon('filter') ?>Apply</button><?php if ($query !== []): ?><a class="btn btn-secondary" href="<?= e($base) ?>"><?= icon('xmark') ?>Clear</a><?php endif; ?></div>
  </form>

  <?php if ($cats === []): ?>
    <div class="arc-empty" role="status"><h2>No categories found</h2><p><?= $q !== '' ? 'No category name contains “' . e($q) . '”.' : 'No categories have been published yet.' ?></p><a class="btn btn-secondary" href="<?= e($base) ?>">Show all categories</a></div>
  <?php else: ?>
    <?= pager_summary(['total' => $total, 'from' => ($page - 1) * $per + 1, 'to' => min($total, $page * $per)], 'categories') ?>
    <div class="cc-grid" data-feed>
      <?php foreach ($cats as $c) { $renderCard($c); } ?>
    </div>
    <?= load_more($page, $pages, $pageUrl, 'categories', $total, $per) ?>
    <?= pager($page, $pages, $pageUrl, 'Category pages') ?>
  <?php endif; ?>
</div>
<?php require __DIR__ . '/includes/partials/footer.php';
