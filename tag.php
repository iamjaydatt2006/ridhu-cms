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

$meta = [
    'title'       => $name . ' — Latest News & Updates' . ($page > 1 ? ' (Page ' . $page . ')' : '') . ' — ' . setting('site_name', 'Blue Tick News'),
    'description' => 'Read all the latest news, updates and reports on ' . $name . ' at {{site_name}}.',
    'keywords'    => $name,
    'canonical'   => $url . ($page > 1 ? '?page=' . $page : ''),
    // An empty tag page has nothing to rank; keep it out of the index.
    'robots'      => $total > 0 ? 'index, follow, max-image-preview:large' : 'noindex, follow',
    'jsonld'      => [[
        '@context'        => 'https://schema.org',
        '@type'           => 'BreadcrumbList',
        'itemListElement' => [
            ['@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => base_url() . '/'],
            ['@type' => 'ListItem', 'position' => 2, 'name' => '#' . $name, 'item' => $url],
        ],
    ]],
];

require __DIR__ . '/includes/partials/header.php';
?>
<div class="wrap dyn">
  <nav class="dyn-breadcrumb" aria-label="Breadcrumb"><a href="<?= e(base_url()) ?>">Home</a> &rsaquo; <span>Tag</span></nav>
  <div class="dyn-head"><h1>#<?= e($name) ?></h1></div>

  <?php if ($results === []): ?>
    <div class="dyn-empty"><h2>No articles in this tag yet</h2><p>Articles will appear here soon.</p></div>
  <?php else: ?>
    <p class="result-count"><?= number_format($total) ?> articles</p>
    <div class="dyn-grid">
      <?php foreach ($results as $a) { card($a); } ?>
    </div>
    <?= pager($page, $pages, static fn (int $p): string => $url . ($p > 1 ? '?page=' . $p : '')) ?>
  <?php endif; ?>
</div>
<?php require __DIR__ . '/includes/partials/footer.php';
