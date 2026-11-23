<?php

declare(strict_types=1);

/**
 * Author directory /author/ (App\Authors): every public author (active staff account with a public profile), most
 * published stories first, with search by name or designation (?q=) and ?page=N. Each card: photo, name,
 * designation, short bio, topics, published story count, link to /author/{slug}/. No email, login name or role.
 */

require __DIR__ . '/includes/bootstrap.php';

use App\Authors;

$q       = trim(mb_substr((string) ($_GET['q'] ?? ''), 0, 80));
$perPage = 24;
$first   = Authors::directory($q, $perPage, 0);
$total   = $first['total'];
$pages   = max(1, (int) ceil($total / $perPage));
$pageUrl = static fn (int $p): string => Authors::directoryUrl() . (($x = http_build_query(array_filter(['q' => $q, 'page' => $p > 1 ? $p : null], static fn ($v): bool => $v !== null && $v !== ''))) !== '' ? '?' . $x : '');
$page    = App\Archive::page($pages, $pageUrl);   // ?page=1 → 301, past the end or malformed → 404
$list    = $page === 1 ? $first['items'] : Authors::directory($q, $perPage, ($page - 1) * $perPage)['items'];

$meta = App\Seo::forAuthorDirectory(array_map(static fn (array $a): string => Authors::url((string) $a['author_slug']), $list), $page, $pages, $total, $q);
require __DIR__ . '/includes/partials/header.php';
?>
<div class="wrap au-dir">
  <?= breadcrumb_html($meta['breadcrumbs']) ?>
  <header class="au-head">
    <h1 class="page-h1">Authors</h1>
    <p class="au-lede">The reporters, editors and contributors of <?= e(site_name()) ?>.</p>
    <form class="au-search" method="get" action="<?= e(Authors::directoryUrl()) ?>" role="search">
      <label class="sr-only" for="au-q">Search authors</label>
      <input id="au-q" type="search" name="q" value="<?= e($q) ?>" maxlength="80" placeholder="Search by name or role" autocomplete="off">
      <button class="btn" type="submit"><?= icon('magnifying-glass') ?><span>Search</span></button>
      <?php if ($q !== ''): ?><a class="au-clear" href="<?= e(Authors::directoryUrl()) ?>">Show all</a><?php endif; ?>
    </form>
    <p class="au-count" role="status"><?= $q !== '' ? number_format($total) . ' author' . ($total === 1 ? '' : 's') . ' matching “' . e($q) . '”' : number_format($total) . ' author' . ($total === 1 ? '' : 's') ?><?= $pages > 1 ? ' · page ' . $page . ' of ' . $pages : '' ?></p>
  </header>

  <?php if ($list === []): ?>
  <div class="dyn-empty">
    <h2><?= $q !== '' ? 'No author matches “' . e($q) . '”' : 'No authors yet' ?></h2>
    <p><?= $q !== '' ? 'Check the spelling, or <a href="' . e(Authors::directoryUrl()) . '">see all authors</a>.' : 'Author profiles appear here once they are published.' ?></p>
  </div>
  <?php else: ?>
  <ul class="au-grid">
    <?php foreach ($list as $a): $av = avatar_url((string) ($a['avatar'] ?? '')); $n = (int) $a['stories'];
      $topics = array_slice(array_values(array_filter(array_map('trim', explode(',', (string) ($a['expertise'] ?? ''))))), 0, 3); ?>
    <li class="au-card">
      <a class="au-link" href="<?= e(Authors::url((string) $a['author_slug'])) ?>">
        <span class="au-av"><?php if ($av !== ''): ?><img src="<?= e($av) ?>" alt="" width="96" height="96" loading="lazy" decoding="async"><?php else: ?><span aria-hidden="true"><?= e(mb_strtoupper(mb_substr((string) $a['name'], 0, 1))) ?></span><?php endif; ?></span>
        <span class="au-tx">
          <b class="au-name"><?= e((string) $a['name']) ?></b>
          <?php if (trim((string) $a['designation']) !== ''): ?><span class="au-desig"><?= e((string) $a['designation']) ?></span><?php endif; ?>
          <?php if (trim((string) $a['bio']) !== ''): ?><span class="au-bio"><?= e(excerpt((string) $a['bio'], 24)) ?></span><?php endif; ?>
          <?php if ($topics !== []): ?><span class="au-topics"><?= e(implode(' · ', $topics)) ?></span><?php endif; ?>
          <span class="au-n"><?= $n === 0 ? 'No articles yet' : number_format($n) . ' article' . ($n === 1 ? '' : 's') ?></span>
        </span>
      </a>
    </li>
    <?php endforeach; ?>
  </ul>
  <?= pager($page, $pages, $pageUrl) ?>
  <?php endif; ?>
</div>
<?php require __DIR__ . '/includes/partials/footer.php';
