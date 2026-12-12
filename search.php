<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

use App\Articles;

$q = trim((string) ($_GET['q'] ?? ''));
$q = mb_substr($q, 0, 150);

$perPage = max(4, (int) setting('posts_per_page', '12'));
$total   = $q !== '' ? Articles::countSearch($q) : 0;
// a page past the last one answers 404 (it used to repeat the last page under another address)
$pg      = App\Pagination::request($total, $perPage, static fn (int $p): string => base_url('search') . '?q=' . urlencode($q) . ($p > 1 ? '&page=' . $p : ''));
$results = $q !== '' ? Articles::search($q, $perPage, $pg->offset) : [];

$meta = App\Seo::forSearch($q);

require __DIR__ . '/includes/partials/header.php';
?>
<div class="wrap dyn">
  <div class="dyn-head"><h1><?= $q !== '' ? 'Search Results' : 'Search' ?></h1></div>

  <form class="search-form" method="get" action="<?= e(base_url('search')) ?>" role="search">
    <label class="sr-only" for="search-q">Search news</label>
    <input class="input" id="search-q" type="search" name="q" value="<?= e($q) ?>" placeholder="Search for news…" autofocus>
    <button type="submit" class="btn btn-primary"><?= icon('search') ?>Search</button>
  </form>

  <?php if ($q === ''): ?>
    <p class="muted">Enter a word above to search published articles.</p>
  <?php elseif ($results === []): ?>
    <div class="dyn-empty"><h2>No results found for &ldquo;<?= e($q) ?>&rdquo;</h2><p>Try another word or check your spelling.</p></div>
  <?php else: ?>
    <?= ad_block('search_top', 'Advertisement above the search results') ?>
    <p class="result-count"><?= number_format($total) ?> results for &ldquo;<strong><?= e($q) ?></strong>&rdquo;</p>
    <div class="dyn-grid" data-listing>
      <?php foreach ($results as $a) { card($a); } ?>
    </div>
    <?= $pg->nav('results', 'Search result pages') ?>
  <?php endif; ?>
</div>
<?php require __DIR__ . '/includes/partials/footer.php';
