<?php

declare(strict_types=1);

/**
 * Central robots/indexing regression test (App\Seo::resolveRobots() + the page builders).
 *
 * Covers the indexing policy end to end without a database or a web request:
 *   php tools/seo-indexing-test.php        exit 0 = all pass
 *
 *  - every URL of the §7 matrix (indexable editorial pages vs noindex pagination,
 *    directory listings, tag archives, search and utility pages);
 *  - edge cases: ?page=1 / 0 / negative / non-numeric / very large page numbers,
 *    parameter order, multiple parameters, trailing slashes, URL-encoded paths,
 *    missing REQUEST_URI, unknown routes, and unrelated query parameters;
 *  - exactly one <meta name="robots"> in the rendered head for every case, with
 *    canonical / prev / next / Open Graph / JSON-LD intact;
 *  - the builders (forTag, forCategory, forAuthor, forArchive, forStories,
 *    forSearch) agree with the resolver;
 *  - robots.txt validation rejects Disallow rules that would hide a noindex page.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('APP_ROOT', dirname(__DIR__));
spl_autoload_register(static function (string $class): void {          // the app's own autoloader (bootstrap.php)
    if (!str_starts_with($class, 'App\\')) {
        return;
    }
    $f = APP_ROOT . '/src/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($f)) {
        require $f;
    }
});
require APP_ROOT . '/includes/helpers.php';           // e(), base_url(), … (no config, no database)

use App\RobotsTxt;
use App\Seo;

// Settings::load() reads the `settings` table; without a database it would try to
// connect (and fail). Seed the in-memory cache instead — every read then falls back
// to the documented defaults, which is exactly the configuration under test.
$settingsCache = new ReflectionProperty(App\Settings::class, 'cache');
$settingsCache->setAccessible(true);
$settingsCache->setValue(null, []);

$pass = $fail = 0;
$t = static function (string $name, bool $ok, string $detail = '') use (&$pass, &$fail): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($detail !== '' ? '  — ' . $detail : '') . "\n";
    $ok ? $pass++ : $fail++;
};

$INDEX   = Seo::ROBOTS_INDEX;
$NOINDEX = Seo::ROBOTS_NOINDEX;

/** The decision the resolver makes for a URI when every builder proposes "index". */
$resolves = static fn (string $uri, string $builder = Seo::ROBOTS_INDEX): string =>
    Seo::resolveRobots($builder, null, $uri);

/* ------------------------------------------------------------ §7 matrix */
$matrix = [
    // [uri, expected]
    ['/', $INDEX],
    ['/article/example-news', $INDEX],
    ['/article/', $NOINDEX],
    ['/article/?page=16', $NOINDEX],
    ['/category/', $NOINDEX],
    ['/category/business', $INDEX],
    ['/category/india', $INDEX],
    ['/category/business?page=2', $NOINDEX],
    ['/tag/', $NOINDEX],
    ['/tag/galwan', $NOINDEX],
    ['/tag/galwan?page=2', $NOINDEX],
    ['/tag/?page=3', $NOINDEX],
    ['/live/', $INDEX],
    ['/live/election-updates', $INDEX],
    ['/live/?page=2', $NOINDEX],
    ['/web-stories/', $INDEX],
    ['/web-stories/example-story', $INDEX],
    ['/web-stories/?page=2', $NOINDEX],
    ['/author/john', $INDEX],
    ['/author/john?page=2', $NOINDEX],
    ['/search?q=technology', $NOINDEX],
    ['/search', $NOINDEX],
    ['/login', $NOINDEX],
];
foreach ($matrix as [$uri, $want]) {
    $t("matrix $uri", $resolves($uri) === $want, $resolves($uri));
}

/* ------------------------------------------------------------ pagination edge cases */
$pagination = [
    ['/category/business?page=1', $INDEX, 'page=1 is not paginated'],
    ['/live/?page=1', $INDEX, 'page=1 is not paginated'],
    ['/category/business?page=0', $INDEX, 'page=0 ignored'],
    ['/article/?page=0', $NOINDEX, 'directory listing stays noindex'],
    ['/category/business?page=-3', $INDEX, 'negative ignored'],
    ['/live/?page=abc', $INDEX, 'non-numeric ignored'],
    ['/live/?page=2.5', $INDEX, 'decimal ignored'],
    ['/live/?page=', $INDEX, 'empty ignored'],
    ['/live/?page=999999999999999999999', $NOINDEX, 'very large page'],
    ['/article/?page=16&q=monsoon', $NOINDEX, 'page first'],
    ['/article/?q=monsoon&page=16', $NOINDEX, 'page last (order-free)'],
    ['/category/business?sort=new&page=2&utm_source=x', $NOINDEX, 'extra params'],
    ['/live/?page=2&page=1', $INDEX, 'parse_str keeps the last duplicate (PHP semantics)'],
    ['/?page=2', $NOINDEX, 'global rule reaches the homepage too'],
    ['/article/example-news?page=2', $NOINDEX, 'global rule reaches detail pages'],
];
foreach ($pagination as [$uri, $want, $why]) {
    $t("pagination $uri ($why)", $resolves($uri) === $want, $resolves($uri));
}

/* ------------------------------------------------------------ paths, encoding, query */
$paths = [
    ['/tag', $NOINDEX, 'bare tag directory'],
    ['/tag/', $NOINDEX, 'tag directory with slash'],
    ['/tag/galwan/', $NOINDEX, 'tag detail with trailing slash'],
    ['/TAG/Galwan', $NOINDEX, 'case-insensitive tag archive'],
    ['/article', $NOINDEX, 'bare article directory'],
    ['/category', $NOINDEX, 'bare category directory'],
    ['/category/business/', $INDEX, 'category detail trailing slash'],
    ['/live', $INDEX, 'bare live index (301s to /live/)'],
    ['/author/', $INDEX, 'author directory keeps the builder decision'],
    ['/author/john/', $INDEX, 'author profile trailing slash'],
    ['/%74ag/galwan', $NOINDEX, 'URL-encoded path (%74ag)'],
    ['/tag%2Fgalwan', $NOINDEX, 'encoded slash inside a segment'],
    ['//tag//galwan', $NOINDEX, 'duplicate slashes collapse'],
    ['/search.php?q=x', $NOINDEX, 'search.php alias'],
    ['/search/', $NOINDEX, 'search with slash'],
    ['/search?s=technology', $NOINDEX, 's parameter on the search route'],
    ['/admin/login.php', $NOINDEX, 'admin login'],
    ['/login.php', $NOINDEX, 'login.php alias'],
    ['/some-unknown-page', $INDEX, 'unknown route keeps the builder decision'],
    ['/page/about-us', $INDEX, 'static page'],
    ['/about-us.php', $INDEX, 'built-in page'],
    ['/gallery/spring-fair', $INDEX, 'gallery'],
    ['/web-stories/category/business', $INDEX, 'web-story category listing'],
];
foreach ($paths as [$uri, $want, $why]) {
    $t("paths $uri ($why)", $resolves($uri) === $want, $resolves($uri));
}

/* unrelated query parameters must never noindex an editorial page */
$unrelated = [
    '/article/example-news?utm_source=newsletter&fbclid=abc',
    '/category/business?sort=new&order=active',
    '/live/election-updates?src=push',
    '/web-stories/example-story?ref=share',
    '/author/john?tab=stories',
    '/about-us.php?from=nav',
];
foreach ($unrelated as $uri) {
    $t("unrelated params stay indexable $uri", $resolves($uri) === $INDEX, $resolves($uri));
}

/* a non-empty s= anywhere is an internal search view */
$t('generic ?s= is a search view', $resolves('/article/?s=monsoon') === $NOINDEX, $resolves('/article/?s=monsoon'));
$t('empty ?s= is not a search view', $resolves('/live/?s=') === $INDEX, $resolves('/live/?s='));

/* missing / malformed REQUEST_URI */
$t('missing REQUEST_URI falls back to index', $resolves('') === $INDEX, $resolves(''));
$t('query-only URI', $resolves('?page=2') === $NOINDEX, $resolves('?page=2'));
$t('no leading slash', $resolves('tag/galwan') === $NOINDEX, $resolves('tag/galwan'));

/* ------------------------------------------------------------ builder interplay */
// a builder's explicit noindex is never undone; a private value stays private.
$t('explicit noindex kept on an indexable URL', $resolves('/article/example-news', Seo::ROBOTS_NOINDEX) === $NOINDEX);
$t('private kept everywhere', $resolves('/category/business?page=2', Seo::ROBOTS_PRIVATE) === Seo::ROBOTS_PRIVATE);
$t('builder noindex kept on /', $resolves('/', Seo::ROBOTS_NOINDEX) === $NOINDEX);

// normalize() is the enforcement point the shared header uses.
foreach (['/tag/galwan' => $NOINDEX, '/category/business?page=2' => $NOINDEX, '/category/business' => $INDEX, '/article/?page=16' => $NOINDEX] as $uri => $want) {
    $_SERVER['REQUEST_URI'] = $uri;
    $ctx = Seo::normalize(['type' => 'page', 'title' => 'X', 'robots' => Seo::ROBOTS_INDEX]);
    $t("normalize() enforces $uri", $ctx['robots'] === $want, $ctx['robots']);
}
unset($_SERVER['REQUEST_URI']);

/* ------------------------------------------------------------ pageNumber() */
$t('pageNumber parses 2', Seo::pageNumber(['page' => '2']) === 2);
$t('pageNumber parses huge values without overflow', Seo::pageNumber(['page' => '99999999999999999999999']) > 1);
$t('pageNumber rejects non-numeric', Seo::pageNumber(['page' => 'abc']) === 0 && Seo::pageNumber(['page' => '-2']) === 0 && Seo::pageNumber(['page' => '0']) === 0);
$t('pageNumber tolerates arrays', Seo::pageNumber(['page' => ['2']]) === 0);

/* ------------------------------------------------------------ thin categories */
$t('categoryMin default is 3', App\SeoConfig::categoryMin() === 3);
$t('category page 1 with 2 stories is noindex', Seo::robotsForCategory(2, 1) === $NOINDEX);
$t('category page 1 with 3 stories is index', Seo::robotsForCategory(3, 1) === $INDEX);
$t('category page 2 always noindex', Seo::robotsForCategory(99, 2) === $NOINDEX);
$t('explicit category noindex wins', Seo::robotsForCategory(99, 1, true) === $NOINDEX);

/* ------------------------------------------------------------ rendered head: exactly one robots meta */
$headCases = [
    // [uri, builder type, expected robots, self-referencing canonical the page carries]
    ['/tag/galwan', 'tag', $NOINDEX, 'https://example.com/tag/galwan'],
    ['/category/business?page=2', 'category', $NOINDEX, 'https://example.com/category/business?page=2'],
    ['/category/business', 'category', $INDEX, 'https://example.com/category/business'],
    ['/article/?page=16', 'archive', $NOINDEX, 'https://example.com/article/?page=16'],
    ['/search?q=technology', 'search', $NOINDEX, 'https://example.com/search'],
    ['/live/?page=2', 'archive', $NOINDEX, 'https://example.com/live/?page=2'],
    ['/web-stories/?page=2', 'stories', $NOINDEX, 'https://example.com/web-stories/?page=2'],
    ['/author/john?page=2', 'author', $NOINDEX, 'https://example.com/author/john?page=2'],
    ['/', 'home', $INDEX, 'https://example.com/'],
];
foreach ($headCases as [$uri, $type, $want, $canon]) {
    $_SERVER['REQUEST_URI'] = $uri;
    $html = Seo::head(['type' => $type, 'title' => 'Headline', 'description' => 'A description.', 'canonical' => $canon, 'robots' => Seo::ROBOTS_INDEX]);
    $count = substr_count($html, 'name="robots"');
    $robots = preg_match('#<meta name="robots" content="([^"]*)"#', $html, $m) ? $m[1] : '';
    $t("head($uri) exactly one robots meta", $count === 1, "count=$count");
    $t("head($uri) robots value", $robots === $want, $robots);
    $t("head($uri) canonical kept (self-referencing)", str_contains($html, 'rel="canonical" href="' . $canon . '"'));
    $t("head($uri) OG + JSON-LD intact", str_contains($html, 'og:title') && str_contains($html, 'application/ld+json'));
}
unset($_SERVER['REQUEST_URI']);

/* ------------------------------------------------------------ builders agree with the policy */
$_SERVER['REQUEST_URI'] = '/tag/galwan';
$tag = Seo::forTag('Galwan', 'https://example.com/tag/galwan', [], 1, 1, 50);
$t('forTag() is noindex even with 50 stories', $tag['robots'] === $NOINDEX, $tag['robots']);

$_SERVER['REQUEST_URI'] = '/category/business';
$cat = Seo::forCategory(['slug' => 'business', 'name' => 'Business'], [], [], 1, 1, 10);
$t('forCategory() page 1 with 10 stories indexes', $cat['robots'] === $INDEX, $cat['robots']);
$_SERVER['REQUEST_URI'] = '/category/business?page=2';
$cat2 = Seo::forCategory(['slug' => 'business', 'name' => 'Business'], [], [], 2, 3, 10);
$t('forCategory() page 2 is noindex', $cat2['robots'] === $NOINDEX, $cat2['robots']);
$t('forCategory() page 2 canonical stays self-referencing', str_contains($cat2['canonical'], '?page=2'), $cat2['canonical']);
$t('forCategory() page 2 keeps a rel=prev', ($cat2['prev'] ?? '') !== '' && !str_contains($cat2['prev'], '?page=2'), (string) ($cat2['prev'] ?? ''));

$_SERVER['REQUEST_URI'] = '/article/?page=16';
$arc = Seo::forArchive(['path' => 'article/', 'title' => 'Articles', 'desc' => 'All articles.', 'crumb' => 'Articles', 'urls' => [], 'page' => 16, 'pages' => 20, 'total' => 500]);
$t('forArchive(/article/) page 16 is noindex', $arc['robots'] === $NOINDEX, $arc['robots']);

$_SERVER['REQUEST_URI'] = '/live/';
$live = Seo::forArchive(['path' => 'live/', 'title' => 'Live Updates', 'desc' => 'Live.', 'crumb' => 'Live Updates', 'urls' => [], 'page' => 1, 'pages' => 3, 'total' => 40]);
$t('forArchive(/live/) page 1 indexes', $live['robots'] === $INDEX, $live['robots']);
$_SERVER['REQUEST_URI'] = '/live/?page=2';
$live2 = Seo::forArchive(['path' => 'live/', 'title' => 'Live Updates', 'desc' => 'Live.', 'crumb' => 'Live Updates', 'urls' => [], 'page' => 2, 'pages' => 3, 'total' => 40]);
$t('forArchive(/live/) page 2 is noindex', $live2['robots'] === $NOINDEX, $live2['robots']);

$_SERVER['REQUEST_URI'] = '/search?q=technology';
$t('forSearch() is noindex', Seo::forSearch('technology')['robots'] === $NOINDEX);
unset($_SERVER['REQUEST_URI']);

/* ------------------------------------------------------------ sitemap section list
   Read the class file directly: loading App\Sitemap would need a database. */
$src = (string) file_get_contents(APP_ROOT . '/src/Sitemap.php');
$t('tag section removed from the sitemap', !str_contains($src, "'tag-sitemap'") && !str_contains($src, "'tag'      =>"));
$t('sitemap eligibility excludes per-item noindex', str_contains($src, "robots <> 'noindex'"));
$t('category sitemap uses the thin-category rule', str_contains($src, 'categoryEligible'));

/* ------------------------------------------------------------ robots.txt must not hide a noindex page */
$t('default robots.txt stays valid', RobotsTxt::validate(RobotsTxt::defaultText())['errors'] === []);
$bad = "User-agent: *\nAllow: /\nDisallow: /tag/\nDisallow: /*?page=\nSitemap: {{sitemap}}\n";
$r = RobotsTxt::validate($bad);
$t('Disallow of /tag/ and ?page= is an error for *', $r['errors'] !== [], implode(' | ', $r['errors']));
$badDir = "User-agent: *\nDisallow: /article/\nSitemap: {{sitemap}}\n";
$r = RobotsTxt::validate($badDir);
$t('Disallow of /article/ is an error for *', $r['errors'] !== [], implode(' | ', $r['errors']));
$ok = "User-agent: *\nAllow: /\nDisallow: /admin/\nDisallow: /api/\nSitemap: {{sitemap}}\n";
$t('ordinary security disallows still pass', RobotsTxt::validate($ok)['errors'] === [], implode(' | ', RobotsTxt::validate($ok)['errors']));

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
