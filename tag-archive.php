<?php

declare(strict_types=1);

/**
 * /tag/ — every tag used by at least one published article: tag cloud, trending (real counts from
 * the last 14 days), recently used, A–Z bar, search, sorting, numbered pages and Load More.
 */
require __DIR__ . '/includes/bootstrap.php';

use App\Archive;

$f       = Archive::tagFilters($_GET);
$query   = array_filter(['q' => $f['q'], 'letter' => $f['letter'], 'sort' => $f['sort'] !== 'popular' ? $f['sort'] : ''], static fn ($v): bool => $v !== '');
$base    = tags_url();
$per     = Archive::perPage('archive_tags_per_page', 24);
$total   = Archive::countTags($f);
$pages   = max(1, (int) ceil($total / $per));
$pageUrl = static fn (int $p): string => archive_page_url($base, $query, $p);
Archive::cleanQuery($base, $query);
$page    = Archive::page($pages, $pageUrl);
$tags    = Archive::tags($f, $per, ($page - 1) * $per);

$renderTag = static function (array $t): void { ?>
  <article class="tc" data-key="t<?= (int) $t['id'] ?>">
    <h2 class="tc-name"><a href="<?= e(tag_slug_url((string) $t['slug'])) ?>"><?= icon('tag') ?>#<?= e((string) $t['name']) ?></a></h2>
    <p class="tc-count"><?= number_format((int) $t['n']) ?> article<?= (int) $t['n'] === 1 ? '' : 's' ?> · last <time datetime="<?= e(date('c', strtotime((string) $t['last_at']))) ?>"><?= e(date('j M Y', strtotime((string) $t['last_at']))) ?></time></p>
    <?php if ($t['latest'] !== null): ?><p class="tc-latest"><span class="cc-lbl">Latest</span> <a href="<?= e(article_url((string) $t['latest']['slug'])) ?>"><?= e(mb_strimwidth((string) $t['latest']['title'], 0, 80, '…')) ?></a></p><?php endif; ?>
    <a class="tc-btn" href="<?= e(tag_slug_url((string) $t['slug'])) ?>">View articles<span class="sr-only"> tagged <?= e((string) $t['name']) ?></span><?= icon('arrow-right') ?></a>
  </article>
<?php };
feed_partial($page, $pages, static function () use ($tags, $renderTag): void { foreach ($tags as $t) { $renderTag($t); } });

$hl      = $query === [] && $page === 1 ? Archive::tagHighlights() : ['cloud' => [], 'trending' => [], 'recent' => []];
$letters = Archive::tagLetters();
$allTags = $query === [] ? $total : Archive::countTags(Archive::tagFilters([]));
$site    = (string) setting('site_name', 'Blue Tick News');
$meta = App\Seo::forArchive([
    'path' => $base, 'title' => 'Topics and Tags', 'crumb' => 'Tags', 'page' => $page, 'pages' => $pages, 'total' => $total, 'filtered' => $query !== [],
    'query' => $query, 'urls' => array_map(static fn (array $t): string => tag_slug_url((string) $t['slug']), $tags),
    'desc' => 'Browse ' . $allTags . ' topics covered on ' . $site . ': the most used tags, what is trending this fortnight and an A–Z list.',
]);
require __DIR__ . '/includes/partials/header.php';
$maxN = max(1, ...array_map(static fn ($t) => (int) $t['n'], $hl['cloud'] ?: [['n' => 1]]));
?>
<div class="wrap dyn arc">
  <?= breadcrumb_html($meta['breadcrumbs']) ?>
  <header class="arc-head">
    <h1>Topics and Tags</h1>
    <p class="arc-desc">Every topic used in a published article on <?= e($site) ?>. Open a tag to read all its stories.</p>
    <p class="arc-count"><?= icon('tags') ?><span><strong><?= number_format($allTags) ?></strong> tags in use<?php if ($query !== []): ?> · <strong><?= number_format($total) ?></strong> match<?php endif; ?></span></p>
  </header>

  <?php if ($hl['cloud'] !== []): ?>
  <div class="tg-high">
    <section class="tg-box tg-cloud-box" aria-labelledby="tgCloudH">
      <h2 class="arc-sec-title" id="tgCloudH">Popular tags</h2>
      <ul class="tg-cloud" role="list">
        <?php foreach ($hl['cloud'] as $t): $lvl = 1 + (int) floor(((int) $t['n'] / $maxN) * 3.99); ?>
        <li><a class="tg-w<?= min(4, $lvl) ?>" href="<?= e(tag_slug_url((string) $t['slug'])) ?>">#<?= e((string) $t['name']) ?> <span class="tg-n"><?= (int) $t['n'] ?><span class="sr-only"> articles</span></span></a></li>
        <?php endforeach; ?>
      </ul>
    </section>
    <?php if ($hl['trending'] !== []): ?>
    <section class="tg-box" aria-labelledby="tgTrendH">
      <h2 class="arc-sec-title" id="tgTrendH">Trending · last 14 days</h2>
      <ol class="tg-rank"><?php foreach ($hl['trending'] as $t): ?><li><a href="<?= e(tag_slug_url((string) $t['slug'])) ?>">#<?= e((string) $t['name']) ?></a><span><?= (int) $t['n'] ?> new article<?= (int) $t['n'] === 1 ? '' : 's' ?></span></li><?php endforeach; ?></ol>
    </section>
    <?php endif; ?>
    <section class="tg-box" aria-labelledby="tgRecentH">
      <h2 class="arc-sec-title" id="tgRecentH">Recently used</h2>
      <ol class="tg-rank"><?php foreach ($hl['recent'] as $t): ?><li><a href="<?= e(tag_slug_url((string) $t['slug'])) ?>">#<?= e((string) $t['name']) ?></a><span><time datetime="<?= e(date('c', strtotime((string) $t['last_at']))) ?>"><?= e(date('j M', strtotime((string) $t['last_at']))) ?></time></span></li><?php endforeach; ?></ol>
    </section>
  </div>
  <?php endif; ?>

  <form class="arc-filters arc-filters--slim" method="get" action="<?= e($base) ?>" role="search" aria-label="Find a tag">
    <div class="arc-search"><label for="tgQ" class="sr-only">Search tags</label><?= icon('search') ?><input id="tgQ" type="search" name="q" value="<?= e($f['q']) ?>" placeholder="Search tags" maxlength="60"></div>
    <?php if ($f['letter'] !== ''): ?><input type="hidden" name="letter" value="<?= e($f['letter']) ?>"><?php endif; ?>
    <div class="arc-field"><label for="tgSort">Sort</label><select id="tgSort" name="sort"><?php foreach (Archive::TAG_SORTS as $k => $l): ?><option value="<?= $k ?>"<?= $f['sort'] === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
    <div class="arc-actions"><button type="submit" class="btn btn-primary"><?= icon('filter') ?>Apply</button><?php if ($query !== []): ?><a class="btn btn-secondary" href="<?= e($base) ?>"><?= icon('xmark') ?>Clear</a><?php endif; ?></div>
  </form>

  <nav class="tg-az" aria-label="Tags by first letter">
    <a href="<?= e(archive_page_url($base, array_diff_key($query, ['letter' => 1]), 1)) ?>"<?= $f['letter'] === '' ? ' aria-current="page"' : '' ?>>All</a>
    <?php foreach (array_merge(range('A', 'Z'), ['0']) as $L): $has = in_array($L, $letters, true); $lbl = $L === '0' ? '#' : $L; ?>
      <?php if ($has): ?><a href="<?= e(archive_page_url($base, ['letter' => $L] + array_diff_key($query, ['letter' => 1]), 1)) ?>"<?= $f['letter'] === $L ? ' aria-current="page"' : '' ?><?= $L === '0' ? ' aria-label="Digits and other scripts"' : '' ?>><?= $lbl ?></a>
      <?php else: ?><span aria-hidden="true"><?= $lbl ?></span><?php endif; ?>
    <?php endforeach; ?>
  </nav>

  <?php if ($tags === []): ?>
    <div class="arc-empty" role="status"><h2>No tags found</h2><p><?= $f['q'] !== '' ? 'No tag in use contains “' . e($f['q']) . '”.' : 'No tags match.' ?></p><a class="btn btn-secondary" href="<?= e($base) ?>">Show all tags</a></div>
  <?php else: ?>
    <?= pager_summary(['total' => $total, 'from' => ($page - 1) * $per + 1, 'to' => min($total, $page * $per)], 'tags') ?>
    <div class="tc-grid" data-feed>
      <?php foreach ($tags as $t) { $renderTag($t); } ?>
    </div>
    <?= load_more($page, $pages, $pageUrl, 'tags', $total, $per) ?>
    <?= pager($page, $pages, $pageUrl, 'Tag pages') ?>
  <?php endif; ?>
</div>
<?php require __DIR__ . '/includes/partials/footer.php';
