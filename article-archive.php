<?php

declare(strict_types=1);

/**
 * /article/ — every published article, newest first, with search, filters, sorting,
 * crawlable numbered pages (/article/?page=2, App\Pagination).
 */
require __DIR__ . '/includes/bootstrap.php';

use App\Archive;

$f        = Archive::articleFilters($_GET);
$filtered = Archive::isFiltered($f);
$query    = array_filter(['q' => $f['q'], 'cat' => $f['cat'], 'tag' => $f['tag'], 'author' => $f['author'], 'period' => $f['period'], 'show' => $f['show'],
                          'sort' => $f['sort'] !== 'new' ? $f['sort'] : ''], static fn ($v): bool => $v !== '');
$base     = articles_archive_url();
$per      = Archive::perPage('archive_articles_per_page', 12);
$total    = Archive::countArticles($f);
Archive::cleanQuery($base, $query);
$pg       = App\Pagination::request($total, $per, static fn (int $p): string => archive_page_url($base, $query, $p));
$page     = $pg->page;
$items    = Archive::articles($f, $per, $pg->offset);

$all      = $filtered ? Archive::countArticles(Archive::articleFilters([])) : $total;
$opts     = Archive::filterOptions();
$site     = site_name();
$meta = App\Seo::forArchive([
    'path' => $base, 'title' => $filtered ? ($f['q'] !== '' ? 'Articles matching “' . $f['q'] . '”' : 'Filtered articles') : 'All Articles', 'crumb' => 'All Articles', 'page' => $page, 'pages' => $pg->pages, 'total' => $total, 'filtered' => $filtered,
    'query' => $query, 'urls' => array_map(static fn (array $a): string => article_url((string) $a['slug']), $items),
    'desc' => 'Every article published on ' . $site . ', newest first: ' . number_format($all) . ' stories across national, world, sports, business, entertainment and local news.',
]);
require __DIR__ . '/includes/partials/header.php';
$sel = static fn (string $k, string $v): string => $f[$k] === $v ? ' selected' : '';
?>
<div class="wrap dyn arc">
  <?= breadcrumb_html($meta['breadcrumbs']) ?>
  <header class="arc-head">
    <h1>All Articles</h1>
    <p class="arc-desc">Every story published on <?= e($site) ?>, newest first. Search, filter by section, tag, author or date, or browse page by page.</p>
    <p class="arc-count"><?= icon('newspaper') ?><span><strong><?= number_format($all) ?></strong> published articles<?php if ($filtered): ?> · <strong><?= number_format($total) ?></strong> match your filters<?php endif; ?></span></p>
  </header>

  <form class="arc-filters" method="get" action="<?= e($base) ?>" role="search" aria-label="Search and filter articles">
    <div class="arc-search">
      <label for="arcQ" class="sr-only">Search articles by headline, text or author</label>
      <?= icon('search') ?><input id="arcQ" type="search" name="q" value="<?= e($f['q']) ?>" placeholder="Search headlines, text or authors" maxlength="100">
    </div>
    <div class="arc-selects">
      <div class="arc-field"><label for="arcCat">Section</label>
        <select id="arcCat" name="cat"><option value="">All sections</option><?php foreach ($opts['categories'] as $c): ?><option value="<?= e((string) $c['slug']) ?>"<?= $sel('cat', (string) $c['slug']) ?>><?= e((string) $c['name']) ?> (<?= (int) $c['n'] ?>)</option><?php endforeach; ?></select></div>
      <div class="arc-field"><label for="arcTag">Tag</label>
        <select id="arcTag" name="tag"><option value="">All tags</option><?php foreach ($opts['tags'] as $t): ?><option value="<?= e((string) $t['slug']) ?>"<?= $sel('tag', (string) $t['slug']) ?>><?= e((string) $t['name']) ?> (<?= (int) $t['n'] ?>)</option><?php endforeach; ?></select></div>
      <div class="arc-field"><label for="arcAuthor">Author</label>
        <select id="arcAuthor" name="author"><option value="">All authors</option><?php foreach ($opts['authors'] as $u): ?><option value="<?= e((string) $u['username']) ?>"<?= $sel('author', (string) $u['username']) ?>><?= e((string) $u['name']) ?> (<?= (int) $u['n'] ?>)</option><?php endforeach; ?></select></div>
      <div class="arc-field"><label for="arcPeriod">Published</label>
        <select id="arcPeriod" name="period"><option value="">Any time</option><?php foreach (Archive::PERIODS as $k => $l): ?><option value="<?= $k ?>"<?= $sel('period', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
      <div class="arc-field"><label for="arcShow">Show</label>
        <select id="arcShow" name="show"><option value="">All articles</option><?php foreach (Archive::SHOWS as $k => $l): ?><option value="<?= $k ?>"<?= $sel('show', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
      <div class="arc-field"><label for="arcSort">Sort</label>
        <select id="arcSort" name="sort"><?php foreach (Archive::SORTS as $k => $l): ?><option value="<?= $k ?>"<?= $sel('sort', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
    </div>
    <div class="arc-actions">
      <button type="submit" class="btn btn-primary"><?= icon('filter') ?>Apply</button>
      <?php if ($query !== []): ?><a class="btn btn-secondary" href="<?= e($base) ?>"><?= icon('xmark') ?>Clear filters</a><?php endif; ?>
    </div>
  </form>

  <section aria-labelledby="arcListH">
    <h2 class="arc-sec-title" id="arcListH"><?= $filtered ? 'Results' : ($f['sort'] === 'old' ? 'Oldest articles first' : ($f['sort'] === 'updated' ? 'Recently updated' : 'Latest articles')) ?></h2>
    <?php if ($items === []): ?>
      <div class="arc-empty" role="status">
        <h3>No articles match these filters</h3>
        <p>Try a shorter search or remove a filter.</p>
        <a class="btn btn-secondary" href="<?= e($base) ?>">Show all articles</a>
      </div>
    <?php else: ?>
      <div class="arc-grid" data-listing>
        <?php foreach ($items as $i => $a) { archive_card($a, $page === 1 && $i === 0); } ?>
      </div>
      <?= $pg->nav('articles', 'Article pages') ?>
    <?php endif; ?>
  </section>
</div>
<?php require __DIR__ . '/includes/partials/footer.php';
