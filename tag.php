<?php

declare(strict_types=1);

/** Public tag page (/tag/{slug}): every published story with that tag. */
require __DIR__ . '/includes/bootstrap.php';

use App\Articles;
use App\Tags;

$tag = Tags::bySlug((string) ($_GET['slug'] ?? ''));
if ($tag === null) {
    http_response_code(404);
    require __DIR__ . '/404.php';
    exit;
}

$perPage = max(4, (int) setting('posts_per_page', '12'));
$page    = max(1, (int) ($_GET['page'] ?? 1));
$total   = Articles::countByTag((int) $tag['id']);
$pages   = max(1, (int) ceil($total / $perPage));
$page    = min($page, $pages);
$results = Articles::byTag((int) $tag['id'], $perPage, ($page - 1) * $perPage);
$name    = (string) $tag['name'];
$url     = base_url('tag/' . rawurlencode((string) $tag['slug']));
$pageUrl = static fn (int $p): string => $url . ($p > 1 ? '?page=' . $p : '');
feed_partial($page, $pages, static function () use ($results): void { foreach ($results as $a) { card($a); } });

$meta = App\Seo::forTag($name, $url, array_map(static fn (array $a): string => article_url((string) $a['slug']), $results), $page, $pages, $total);

$feedSection = ['tag', (string) $tag['slug'], '#' . $name];   // feed autodiscovery for this section
require __DIR__ . '/includes/partials/header.php';
?>
<div class="wrap dyn">
  <?= breadcrumb_html($meta['breadcrumbs']) ?>
  <div class="dyn-head"><h1>#<?= e($name) ?></h1></div>

  <?php if ($results === []): ?>
    <div class="dyn-empty"><h2>No articles in this tag yet</h2><p>Articles will appear here soon.</p></div>
  <?php else: ?>
    <p class="result-count"><?= number_format($total) ?> articles</p>
    <div class="dyn-grid" data-feed>
      <?php foreach ($results as $a) { card($a); } ?>
    </div>
    <?= load_more($page, $pages, $pageUrl) ?>
    <?= pager($page, $pages, $pageUrl) ?>
  <?php endif; ?>
</div>
<?php require __DIR__ . '/includes/partials/footer.php';
