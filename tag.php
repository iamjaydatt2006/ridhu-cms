<?php

declare(strict_types=1);

/** Public tag page (/tag/{slug}): every published story with that tag. */
require __DIR__ . '/includes/bootstrap.php';

use App\Articles;
use App\Tags;

$tag = Tags::bySlug((string) ($_GET['slug'] ?? ''));
App\PageCache::depend($tag === null ? 'missing:tag' : 'tag:' . (int) $tag['id']);   // this page is dropped when a story with this tag changes
if ($tag === null) {
    if (($moved = App\Archive::movedTo('tag', (string) ($_GET['slug'] ?? ''))) !== null) {   // renamed or merged: 301 to the current address
        $rest = array_diff_key($_GET, ['slug' => 1]);
        header('Location: ' . $moved . ($rest !== [] ? '?' . http_build_query($rest) : ''), true, 301);
        exit;
    }
    http_response_code(404);
    require __DIR__ . '/404.php';
    exit;
}

$perPage = max(4, (int) setting('posts_per_page', '12'));
$total   = Articles::countByTag((int) $tag['id']);
if ($total === 0) {                       // a tag only used on drafts or deleted articles is not a public page
    http_response_code(404);
    require __DIR__ . '/404.php';
    exit;
}
$pages   = max(1, (int) ceil($total / $perPage));
$name    = (string) $tag['name'];
$url     = tag_slug_url((string) $tag['slug']);
$pageUrl = static fn (int $p): string => $url . ($p > 1 ? '?page=' . $p : '');
$page    = App\Archive::page($pages, $pageUrl);   // ?page=1 → 301, past the end or malformed → 404
$results = Articles::byTag((int) $tag['id'], $perPage, ($page - 1) * $perPage);
feed_partial($page, $pages, static function () use ($results): void { foreach ($results as $a) { card($a); } });

$meta = App\Seo::forTag($name, $url, array_map(static fn (array $a): string => article_url((string) $a['slug']), $results), $page, $pages, $total);

$feedSection = ['tag', (string) $tag['slug'], '#' . $name];   // feed autodiscovery for this section
require __DIR__ . '/includes/partials/header.php';
?>
<div class="wrap dyn">
  <?= breadcrumb_html($meta['breadcrumbs']) ?>
  <div class="dyn-head"><h1>#<?= e($name) ?></h1><span class="more"><?= number_format($total) ?> published article<?= $total === 1 ? '' : 's' ?><?= $pages > 1 ? ' · page ' . $page . ' of ' . $pages : '' ?></span></div>
  <?php $relTags = App\Archive::relatedTags((int) $tag['id']); if ($relTags !== []): ?>
  <nav class="arc-related" aria-label="Related tags"><span class="arc-related-h"><?= icon('tags') ?>Related tags</span>
    <?php foreach ($relTags as $rt): ?><a href="<?= e(tag_slug_url((string) $rt['slug'])) ?>">#<?= e((string) $rt['name']) ?></a><?php endforeach; ?>
    <a class="arc-related-all" href="<?= e(tags_url()) ?>">All tags</a>
  </nav>
  <?php endif; ?>

  <?= ad_block('category_top', 'Advertisement above the stories') ?>
  <?php if ($results === []): ?>
    <div class="dyn-empty"><h2>No articles in this tag yet</h2><p>Articles will appear here soon.</p></div>
  <?php else: ?>
    <div class="dyn-grid" data-feed>
      <?php foreach ($results as $a) { card($a); } ?>
    </div>
    <?= load_more($page, $pages, $pageUrl, 'stories', $total, $perPage) ?>
    <?= pager($page, $pages, $pageUrl) ?>
  <?php endif; ?>
</div>
<?php require __DIR__ . '/includes/partials/footer.php';
