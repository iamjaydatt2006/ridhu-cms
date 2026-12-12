<?php

declare(strict_types=1);

/**
 * App\Url without a database or a web server: the preferred form of every route type (the table .htaccess and
 * router.php apply) and the route of a request at a domain root, in a subfolder and in a nested folder.
 *   php tools/url-test.php
 */
require dirname(__DIR__) . '/src/Url.php';

use App\Url;

$pass = 0;
$fail = 0;
$eq = static function (mixed $got, mixed $want, string $what) use (&$pass, &$fail): void {
    $ok = $got === $want;
    $ok ? $pass++ : $fail++;
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . ($ok ? '' : '  [got ' . var_export($got, true) . ', want ' . var_export($want, true) . ']') . "\n";
};

// listing folders end with a slash, single pages do not, author profiles keep theirs; both forms map to one
$table = [
    'article' => 'article/', 'article/' => 'article/', 'category' => 'category/', 'tag/' => 'tag/', 'live' => 'live/',
    'author' => 'author/', 'web-stories' => 'web-stories/', 'web-stories/' => 'web-stories/', 'sitemap' => 'sitemap/',
    'article/budget-2026' => 'article/budget-2026', 'article/budget-2026/' => 'article/budget-2026',
    'category/city/' => 'category/city', 'category/tag' => 'category/tag', 'tag/supreme-court/' => 'tag/supreme-court',
    'live/election-results/' => 'live/election-results', 'gallery/floods/' => 'gallery/floods', 'page/about/' => 'page/about',
    'web-stories/monsoon-in-pictures/' => 'web-stories/monsoon-in-pictures',
    'web-stories/tag/viral-photos' => 'web-stories/tag/viral-photos', 'web-stories/tag/viral-photos/' => 'web-stories/tag/viral-photos',
    'web-stories/category/city/' => 'web-stories/category/city',
    'author/jane-doe' => 'author/jane-doe/', 'author/jane-doe/' => 'author/jane-doe/', 'search/' => 'search', 'search' => 'search',
    // no rule: left as they are
    '' => null, 'web-stories/tag/' => null, 'web-stories/category' => null, 'about-us.php' => null, 'admin/' => null,
    'assets/css/site.css' => null, 'feed/category/city.xml' => null, 'article/a/b' => null, 'sitemap.xml' => null,
];
foreach ($table as $route => $want) {
    $eq(Url::preferred($route), $want, 'preferred("' . $route . '")');
}
// the preferred form is a fixed point: redirecting to it can never loop
foreach (array_unique(array_filter($table)) as $p) {
    $eq(Url::preferred($p), $p, 'preferred("' . $p . '") is its own preferred form');
}

// the route of a request below the installation folder (root, subfolder, nested folder)
foreach (['' => '', '/cms' => '/cms', '/apps/news' => '/apps/news'] as $label => $folder) {
    $at = $label === '' ? 'the domain root' : $folder;
    $eq(Url::route($folder . '/', $folder), '', 'home page at ' . $at);
    $eq(Url::route($folder, $folder), '', 'folder without its slash at ' . $at);
    $eq(Url::route($folder . '/web-stories/tag/viral-photos', $folder), 'web-stories/tag/viral-photos', 'Web Stories tag at ' . $at);
    $eq(Url::route($folder . '/tag/a%20b/', $folder), 'tag/a b/', 'percent-encoded route at ' . $at);
}
$eq(Url::route('/cmsx/tag/x', '/cms'), 'cmsx/tag/x', 'a folder name that only starts like the installation folder is not cut');

echo "\n" . ($fail === 0 ? "ALL $pass CHECKS PASSED\n" : "$fail FAILED, $pass passed\n");
exit($fail === 0 ? 0 : 1);
