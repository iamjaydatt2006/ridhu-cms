<?php

declare(strict_types=1);

/**
 * Admin → SEO & Distribution → SEO Audit.
 *  - Overview: indexable URLs, sitemap / feed / robots.txt status (from the stored validation and the files).
 *  - Content audit: every published story checked with the editor's rules (App\SeoAudit), plus duplicate
 *    titles and descriptions, missing images and alt text, read straight from the database.
 *  - Crawl diagnostics: App\SiteCrawler follows the site's own links and runs App\PageAudit on each page
 *    (broken links, redirect chains, canonical mismatches, metadata and structured-data errors).
 */
require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Database;
use App\Seo;
use App\SeoAudit;

Auth::requirePermission('seo');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'crawl') {
    csrf_check();
    @set_time_limit(120);
    // The crawl takes up to a minute. While this request keeps the session open, every other admin request of this
    // browser (another tab, autosave, a page change) waits for it and holds a PHP worker while waiting. Release the
    // session for the crawl and reopen it afterwards for the flash message.
    session_release();
    $r = App\SiteCrawler::run(rtrim(base_url(), '/'), ['max' => 800, 'seconds' => 60, 'audit' => true]);
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    App\Settings::set('seo_crawl_last', (string) json_encode([
        'at' => date('c'), 'pages' => count($r['pages']), 'codes' => array_count_values($r['pages']), 'complete' => $r['complete'],
        'seconds' => $r['seconds'], 'stopped' => $r['stopped'], 'audited' => $r['audited'], 'assets' => $r['assets'], 'problems' => array_slice($r['problems'], 0, 300), 'problem_count' => count($r['problems']),
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    App\SeoLog::add(count($r['problems']) === 0 ? 'success' : 'warning', 'crawl', 'Site crawl: ' . count($r['pages']) . ' pages, ' . count($r['problems']) . ' problem(s)');
    $_SESSION['_admin_flash'] = 'Crawl finished: ' . count($r['pages']) . ' pages in ' . $r['seconds'] . ' s, ' . count($r['problems']) . ' problem(s).' . ($r['complete'] ? '' : ($r['stopped'] !== '' ? ' The crawl stopped early: ' . $r['stopped'] . '.' : ' The time limit was reached before every page was visited; cron runs the full crawl daily.'));
    redirect(base_url('admin/seo-audit.php#crawl'));
}
$flash = $_SESSION['_admin_flash'] ?? null;
unset($_SESSION['_admin_flash']);

/* ---- content audit (database)
   Audits the newest 1,000 published stories and counts the whole table: a few hundred milliseconds and, with full story
   text loaded for every row, tens of megabytes. The result is the same for every administrator, so it is cached for five
   minutes under a "home_data_" key (dropped whenever a story changes) with only the columns the page shows; concurrent
   opens do not each recompute it (Cache::remember rebuilds once). */
$audit = App\Cache::remember('home_data_seoaudit_v1', 300, static function (): array {
    $rows = Database::select("SELECT a.*, c.name AS category_name FROM articles a LEFT JOIN categories c ON c.id = a.category_id
                               WHERE a.status = 'published' AND a.published_at <= NOW() ORDER BY a.published_at DESC LIMIT 1000");
    $byArticle = [];
    $counts = ['error' => 0, 'warn' => 0, 'info' => 0];
    App\Media::prime(array_column($rows, 'featured_image'));   // the library's alt texts in one query, not one per article
    $dupIndex = App\Articles::duplicateIndex();                 // and the duplicate check
    foreach ($rows as $a) {
        $f = array_values(array_filter(SeoAudit::article($a, (int) $a['id'], $dupIndex), static fn ($x) => $x['level'] !== 'ok'));
        foreach ($f as $x) { $counts[$x['level']] = ($counts[$x['level']] ?? 0) + 1; }
        if ($f !== []) {
            $byArticle[(int) $a['id']] = ['a' => ['slug' => $a['slug'], 'title' => $a['title'], 'category_name' => $a['category_name'], 'published_at' => $a['published_at']], 'f' => $f];
        }
    }
    unset($rows);
    return [
        'byArticle' => $byArticle, 'counts' => $counts,
        'dupTitles' => Database::select("SELECT title, COUNT(*) n, GROUP_CONCAT(id ORDER BY id) ids FROM articles WHERE status = 'published' GROUP BY title HAVING n > 1 ORDER BY n DESC LIMIT 50"),
        'dupDescs' => Database::select("SELECT COALESCE(NULLIF(meta_desc, ''), subtitle) d, COUNT(*) n, GROUP_CONCAT(id ORDER BY id) ids FROM articles
                                         WHERE status = 'published' AND COALESCE(NULLIF(meta_desc, ''), subtitle) IS NOT NULL GROUP BY d HAVING n > 1 ORDER BY n DESC LIMIT 50"),
        'stat' => Database::selectOne("SELECT COUNT(*) pub, SUM(robots = 'noindex') noindex, SUM(canonical_url IS NOT NULL AND canonical_url <> '') ext,
                                              SUM((meta_desc IS NULL OR meta_desc = '') AND (subtitle IS NULL OR subtitle = '')) nodesc,
                                              SUM(featured_image IS NULL OR featured_image = '') noimg, SUM(image_alt IS NULL OR image_alt = '') noalt,
                                              SUM(modified_at < published_at) baddates, SUM(published_at > NOW()) future
                                         FROM articles WHERE status = 'published'") ?? [],
        'noAuthorPage' => (int) Database::scalar("SELECT COUNT(DISTINCT a.author_id) FROM articles a JOIN users u ON u.id = a.author_id WHERE a.status = 'published' AND (u.username IS NULL OR u.username = '')"),
    ];
});
['byArticle' => $byArticle, 'counts' => $counts, 'dupTitles' => $dupTitles, 'dupDescs' => $dupDescs, 'stat' => $stat, 'noAuthorPage' => $noAuthorPage] = $audit;

/* ---- overview (files and stored checks) */
$val = App\SeoValidator::last();
$robots = App\RobotsTxt::validate(App\RobotsTxt::render());
$manifest = App\SitemapStore::manifest();
$smFailed = array_filter($manifest, static fn ($m) => !empty($m['error']) && (int) ($m['failed_at'] ?? 0) > (int) ($m['generated'] ?? 0));
$feedErr = $val ? array_filter($val['issues'] ?? [], static fn ($i) => $i['level'] === 'error' && preg_match('/feed|atom/', (string) $i['where'])) : [];
$crawl = json_decode((string) (App\Settings::raw('seo_crawl_last') ?? ''), true);
$crawlGroups = [];
foreach ((array) ($crawl['problems'] ?? []) as [$k, $u, $d]) { $crawlGroups[$k][] = [$u, $d]; }
$editUrl = static fn (int $id): string => 'article-edit.php?id=' . $id;

$adminTitle  = 'SEO Audit';
$adminActive = 'seo-audit';
require __DIR__ . '/includes/head.php';
$card = static fn (string $label, string $value, string $state, string $href = '', string $sub = ''): string =>
    '<' . ($href !== '' ? 'a href="' . e($href) . '"' : 'div') . ' class="db-stat' . ($state === 'bad' ? ' db-attn' : '') . '"><span class="db-l">' . e($label) . '</span><span class="db-n">' . e($value) . '</span>'
    . ($sub !== '' ? '<span class="db-s">' . e($sub) . '</span>' : '') . '</' . ($href !== '' ? 'a' : 'div') . '>';
?>
<div class="page-head"><div><h1>SEO Audit</h1><p>Everything here is read from the database, the generated files and the site's own pages. Nothing is changed automatically: each finding links to the place where you fix it.</p></div>
  <form method="post" class="page-actions"><?= csrf_field() ?><input type="hidden" name="action" value="crawl"><button class="btn" type="submit"><i class="fa-solid fa-spider" aria-hidden="true"></i>Run site crawl</button></form></div>
<?php if ($flash): ?><div class="alert alert-success" role="status"><?= e((string) $flash) ?></div><?php endif; ?>

<section aria-labelledby="ovH"><h2 class="sr-only" id="ovH">Overview</h2>
<div class="db-stats">
  <?= $card('Indexable URLs in sitemaps', number_format(App\Sitemap::totalUrls()), 'ok', 'seo.php?tab=sitemaps', 'excludes noindex and redirected pages') ?>
  <?= $card('Published articles', number_format((int) ($stat['pub'] ?? 0)), 'ok', 'articles.php?status=published', (int) ($stat['noindex'] ?? 0) . ' noindex · ' . (int) ($stat['ext'] ?? 0) . ' canonical elsewhere') ?>
  <?= $card('No meta description or summary', number_format((int) ($stat['nodesc'] ?? 0)), (int) ($stat['nodesc'] ?? 0) > 0 ? 'bad' : 'ok', '#sec-content', 'the opening text is used instead') ?>
  <?= $card('Duplicate titles', number_format(count($dupTitles)), $dupTitles ? 'bad' : 'ok', '#dups') ?>
  <?= $card('Lead images without alt text', number_format((int) ($stat['noalt'] ?? 0) - (int) ($stat['noimg'] ?? 0)), ((int) ($stat['noalt'] ?? 0) - (int) ($stat['noimg'] ?? 0)) > 0 ? 'bad' : 'ok', '#sec-content', (int) ($stat['noimg'] ?? 0) . ' articles have no lead image') ?>
  <?= $card('Broken internal links', $crawl ? (string) count(array_filter((array) ($crawl['problems'] ?? []), static fn ($p) => str_starts_with((string) $p[0], 'status-'))) : '—', $crawl && array_filter((array) ($crawl['problems'] ?? []), static fn ($p) => str_starts_with((string) $p[0], 'status-')) ? 'bad' : 'ok', '#crawl', $crawl ? 'crawl of ' . fmt_date((string) $crawl['at'], 'j M, H:i') : 'run a crawl') ?>
  <?= $card('Invalid structured data', $crawl ? (string) count(array_filter((array) ($crawl['problems'] ?? []), static fn ($p) => $p[0] === 'seo-error')) : '—', $crawl && array_filter((array) ($crawl['problems'] ?? []), static fn ($p) => $p[0] === 'seo-error') ? 'bad' : 'ok', '#crawl', 'metadata and JSON-LD errors') ?>
  <?= $card('Sitemaps', $smFailed === [] ? 'OK' : count($smFailed) . ' failed', $smFailed === [] ? 'ok' : 'bad', 'seo.php?tab=sitemaps', $val ? 'validated ' . fmt_date((string) $val['at'], 'j M, H:i') : 'not validated yet') ?>
  <?= $card('Feeds', $feedErr === [] ? 'OK' : count($feedErr) . ' error(s)', $feedErr === [] ? 'ok' : 'bad', 'seo.php?tab=feeds') ?>
  <?= $card('robots.txt', $robots['errors'] === [] ? 'OK' : count($robots['errors']) . ' error(s)', $robots['errors'] === [] ? 'ok' : 'bad', 'seo.php?tab=robots', count($robots['warnings']) . ' warning(s)') ?>
  <?= $card('Dates', (string) ((int) ($stat['baddates'] ?? 0) + (int) ($stat['future'] ?? 0)), ((int) ($stat['baddates'] ?? 0) + (int) ($stat['future'] ?? 0)) > 0 ? 'bad' : 'ok', '', 'modified before published, or published in the future') ?>
  <?= $card('Authors without a profile address', (string) $noAuthorPage, $noAuthorPage > 0 ? 'bad' : 'ok', 'reporters.php', 'a username gives the author a page') ?>
</div>
</section>

<section class="panel" id="sec-content" aria-labelledby="ctH">
  <div class="panel-head"><h2 class="panel-title" id="ctH">Content audit <span class="count"><?= count($byArticle) ?> article(s)</span></h2>
    <span class="hint"><?= (int) $counts['error'] ?> critical · <?= (int) $counts['warn'] ?> warnings · <?= (int) $counts['info'] ?> recommendations</span></div>
  <?php if ($byArticle === []): ?><div class="empty-s">No findings on published articles.</div><?php else: ?>
  <div class="tbl-wrap"><table class="tbl-cards" data-nosort aria-labelledby="ctH"><thead><tr><th scope="col">Article</th><th scope="col">Findings</th><th scope="col">Action</th></tr></thead><tbody>
    <?php uasort($byArticle, static fn ($x, $y) => (count(array_filter($y['f'], static fn ($i) => $i['level'] === 'error')) <=> count(array_filter($x['f'], static fn ($i) => $i['level'] === 'error'))) ?: (count($y['f']) <=> count($x['f'])));
    foreach (array_slice($byArticle, 0, 200, true) as $id => ['a' => $a, 'f' => $f]): ?>
    <tr><td class="ls-title"><a href="<?= e(article_url((string) $a['slug'])) ?>" target="_blank" rel="noopener"><?= e(mb_strimwidth((string) $a['title'], 0, 80, '…')) ?><span class="sr-only"> (opens in a new tab)</span></a><br><small class="hint"><?= e((string) $a['category_name']) ?> · <?= e(fmt_date((string) $a['published_at'], 'j M Y')) ?></small></td>
      <td><ul class="audit-f"><?php foreach ($f as $x): ?><li><span class="pill <?= $x['level'] === 'error' ? 'p-rej' : ($x['level'] === 'warn' ? 'p-pend' : 'p-draft') ?>"><?= $x['level'] === 'error' ? 'Critical' : ($x['level'] === 'warn' ? 'Warning' : 'Tip') ?></span> <?= e((string) $x['msg']) ?></li><?php endforeach; ?></ul></td>
      <td><a class="btn sm ghost" href="<?= e($editUrl($id)) ?>#seoHead">Fix in editor</a></td></tr>
    <?php endforeach; ?>
  </tbody></table></div>
  <?php endif; ?>
</section>

<section class="panel" id="dups" aria-labelledby="dpH">
  <div class="panel-head"><h2 class="panel-title" id="dpH">Duplicate titles and descriptions</h2></div>
  <?php if ($dupTitles === [] && $dupDescs === []): ?><div class="empty-s">No two published articles share a headline or description.</div><?php else: ?>
  <ul class="list-r">
    <?php foreach ($dupTitles as $d): ?><li><span class="pill p-pend">Title</span><span class="tx"><?= e((string) $d['title']) ?><small><?php foreach (explode(',', (string) $d['ids']) as $i): ?><a href="<?= e($editUrl((int) $i)) ?>">#<?= (int) $i ?></a> <?php endforeach; ?></small></span></li><?php endforeach; ?>
    <?php foreach ($dupDescs as $d): ?><li><span class="pill p-pend">Description</span><span class="tx"><?= e(mb_strimwidth((string) $d['d'], 0, 120, '…')) ?><small><?php foreach (explode(',', (string) $d['ids']) as $i): ?><a href="<?= e($editUrl((int) $i)) ?>">#<?= (int) $i ?></a> <?php endforeach; ?></small></span></li><?php endforeach; ?>
  </ul>
  <?php endif; ?>
</section>

<section class="panel" id="crawl" aria-labelledby="crH">
  <div class="panel-head"><h2 class="panel-title" id="crH">Crawl diagnostics</h2>
    <span class="hint"><?= $crawl ? fmt_date((string) $crawl['at'], 'j M Y, H:i') . ' · ' . (int) ($crawl['pages'] ?? 0) . ' pages · ' . (int) ($crawl['audited'] ?? 0) . ' audited · ' . (int) ($crawl['assets'] ?? 0) . ' files checked · ' . e((string) ($crawl['seconds'] ?? 0)) . ' s' . (empty($crawl['complete']) ? ' · stopped at the time limit' : '') : 'No crawl yet. Cron (tools/cron.php) runs one daily; or use “Run site crawl”.' ?></span></div>
  <?php if ($crawl && $crawlGroups === []): ?><div class="empty-s">No broken links, redirect chains, canonical mismatches or metadata errors found.</div>
  <?php elseif ($crawlGroups !== []): ?>
  <?php $labels = ['loop' => 'Redirect loops', 'redirect-chain' => 'Redirect chains', 'canonical-differs' => 'Canonical points elsewhere', 'seo-error' => 'Metadata / structured data errors', 'seo-warning' => 'Metadata warnings', 'duplicate-title' => 'Duplicate titles', 'duplicate-description' => 'Duplicate descriptions']; ?>
  <?php foreach ($crawlGroups as $k => $items): ?>
  <details class="audit-g"<?= str_starts_with($k, 'status-') || $k === 'seo-error' || $k === 'loop' ? ' open' : '' ?>><summary><?= e($labels[$k] ?? (str_starts_with($k, 'status-') ? 'Pages answering ' . substr($k, 7) : (str_starts_with($k, 'asset-') ? 'Files answering ' . substr($k, 6) : $k))) ?> <span class="count"><?= count($items) ?></span></summary>
    <ul class="list-r"><?php foreach (array_slice($items, 0, 60) as [$u, $d]): ?><li><span class="tx"><?= str_starts_with((string) $u, 'http') ? '<a href="' . e((string) $u) . '" target="_blank" rel="noopener">' . e(str_replace(rtrim(base_url(), '/'), '', (string) $u)) . '</a>' : e((string) $u) ?><small><?= e((string) $d) ?></small></span><?php if (str_starts_with((string) $u, 'http') && !str_starts_with($k, 'asset')): ?><a class="btn sm ghost" href="seo-schema.php?url=<?= e(rawurlencode(str_replace(rtrim(base_url(), '/'), '', (string) $u))) ?>">Inspect</a><?php endif; ?></li><?php endforeach; ?></ul>
  </details>
  <?php endforeach; ?>
  <?php endif; ?>
</section>
<?php require __DIR__ . '/includes/foot.php';
