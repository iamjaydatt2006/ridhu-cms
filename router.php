<?php

declare(strict_types=1);

/**
 * Router for PHP's built-in dev server ONLY (it ignores .htaccess).
 * Run locally with:  php -S 127.0.0.1:8099 router.php
 *
 * In production (Apache), the bundled .htaccess handles these clean URLs,
 * so this file is not used there.
 */

// The path is taken from the raw request line: parse_url() reads "//article//" as a host name.
$uri = rawurldecode((string) strtok((string) ($_SERVER['REQUEST_URI'] ?? '/'), '?'));

// Defence in depth: never serve source/data/config/dotfiles — even via ../ traversal.
// (Production Apache denies these via .htaccess; this dev router ignores .htaccess.)
$path  = __DIR__ . $uri;
$real  = realpath($path);
$root  = realpath(__DIR__);
$canon = ($real !== false && $root !== false && str_starts_with($real, $root))
    ? str_replace('\\', '/', substr($real, strlen($root)))   // canonical path, e.g. /database/schema.sql
    : $uri;
$blocked = preg_match('#^/(src|includes|database|config|vendor|node_modules|storage|lib|tools|docs|reference|dist)(/|$)#i', $canon)
    || preg_match('#^/admin/includes(/|$)#i', $canon)          // admin page fragments (admin/includes/.htaccess)
    || preg_match('#^/assets/uploads/.*\.(php|phtml|php[0-9]|phps|pht|phar|cgi|pl|py|sh|shtml|asp|aspx|jsp)$#i', $canon)   // never run scripts from uploads (assets/uploads/.htaccess)
    || preg_match('#\.(sql|md|lock|dist|log|ini|sample|sh|bak|env)$#i', $canon)
    || preg_match('#^/(_diag\.php|ok\.txt|lcj|composer\.json|release\.json)$#i', $canon)      // local-only helper/debug files (same list as .htaccess)
    || preg_match('#(^|/)\.(?!well-known(/|$))[^/]+(/|$)#', $canon)   // any dotfile or dot folder (.htaccess, .env, .git/, .restore-*/ …) except /.well-known/ (as .htaccess)
    || ($real !== false && $root !== false && !str_starts_with($real, $root)); // escaped docroot
if ($blocked) {
    http_response_code(404);
    require __DIR__ . '/404.php';
    return true;
}

if (str_contains($uri, '//')) {             // collapse duplicate slashes before anything else answers
    $qs0 = (string) ($_SERVER['QUERY_STRING'] ?? '');
    header('Location: ' . preg_replace('#/{2,}#', '/', $uri) . ($qs0 !== '' ? '?' . $qs0 : ''), true, 301);
    return true;
}

if ($uri === '/favicon.ico') {            // the generated website icon (favicon.php), not the bundled file
    require __DIR__ . '/favicon.php';
    return true;
}

// Let the built-in server serve the remaining real files (assets, admin/*.php, etc.) directly. Sitemaps, their
// stylesheet and robots.txt are always generated (as Apache's rewrite rules do), even when a static copy
// (App\SitemapStatic) exists in the folder.
if ($uri !== '/' && is_file($path) && !preg_match('#^/((?:[a-z]+-)?sitemap(?:-[a-z0-9-]+)?\.xml|sitemap\.xsl|robots\.txt)$#', $uri)) {
    return false;
}

// Folder URLs such as /admin/ open that folder's index.php (Apache does this in production).
if ($uri !== '/' && is_dir($path) && is_file(rtrim($path, '/\\') . '/index.php')) {
    if (!str_ends_with($uri, '/')) {
        header('Location: ' . $uri . '/', true, 301);
        return true;
    }
    $_SERVER['SCRIPT_NAME'] = $uri . 'index.php';
    chdir($path);
    require $path . 'index.php';
    return true;
}

// One address per page: collapse duplicate slashes, give the archive directories their trailing
// slash, and drop the trailing slash from detail pages (same rules as .htaccess).
$qs = (string) ($_SERVER['QUERY_STRING'] ?? '');
$moved = static function (string $to) use ($qs): bool {
    header('Location: ' . $to . ($qs !== '' ? '?' . $qs : ''), true, 301);
    return true;
};
if (preg_match('#^/(article|category|tag)$#', $uri)) {
    return $moved($uri . '/');
}
if ($uri === '/live') {
    return $moved('/live/');
}
if (preg_match('#^/(article|category|tag|live)/([A-Za-z0-9][A-Za-z0-9_.-]*)/$#', $uri, $m)) {
    return $moved('/' . $m[1] . '/' . $m[2]);
}
if (!preg_match('#^/web-stories/(?:category|tag)(/|$)#', $uri) && preg_match('#^/web-stories/([A-Za-z0-9][A-Za-z0-9_-]*)/$#', $uri, $m)) {
    return $moved('/web-stories/' . $m[1]);
}
if ($uri === '/index.php' && in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    return $moved('/');
}

if ($uri === '/live/') {
    require __DIR__ . '/live.php';
} elseif (preg_match('#^/live/([A-Za-z0-9][A-Za-z0-9_-]*)$#', $uri, $m)) {   // live blogs only (article.php checks the type)
    $_GET['slug'] = $_REQUEST['slug'] = $m[1];
    $_GET['live'] = $_REQUEST['live'] = '1';
    require __DIR__ . '/article.php';
} elseif ($uri === '/article/') {
    require __DIR__ . '/article-archive.php';
} elseif ($uri === '/category/') {
    require __DIR__ . '/category-archive.php';
} elseif ($uri === '/tag/') {
    require __DIR__ . '/tag-archive.php';
} elseif (preg_match('#^/api/v1(?:/(.*))?$#', $uri, $m)) {
    $_GET['route'] = $_REQUEST['route'] = $m[1] ?? '';
    require __DIR__ . '/api/index.php';
} elseif (preg_match('#^/article/([A-Za-z0-9][A-Za-z0-9_-]*)/?$#', $uri, $m)) {
    $_GET['slug'] = $_REQUEST['slug'] = $m[1];
    require __DIR__ . '/article.php';
} elseif (preg_match('#^/web-story/([A-Za-z0-9][A-Za-z0-9_-]*)/?$#', $uri, $m)) {
    $_GET['slug'] = $_REQUEST['slug'] = $m[1];
    require __DIR__ . '/web-story.php';
} elseif (preg_match('#^/web-story/?$#', $uri) || $uri === '/web-stories') {
    header('Location: /web-stories/', true, 301);
    exit;
} elseif ($uri === '/web-stories/') {
    require __DIR__ . '/web-stories.php';
} elseif (preg_match('#^/web-stories/category/([A-Za-z0-9][A-Za-z0-9_-]*)/?$#', $uri, $m)) {
    $_GET['category'] = $_REQUEST['category'] = $m[1];
    require __DIR__ . '/web-stories.php';
} elseif (preg_match('#^/web-stories/tag/([A-Za-z0-9][A-Za-z0-9_-]*)/?$#', $uri, $m)) {
    $_GET['tag'] = $_REQUEST['tag'] = $m[1];
    require __DIR__ . '/web-stories.php';
} elseif (preg_match('#^/web-stories/([A-Za-z0-9][A-Za-z0-9_-]*)/?$#', $uri, $m)) {
    $_GET['slug'] = $_REQUEST['slug'] = $m[1];
    $_GET['canonical'] = '1';
    require __DIR__ . '/web-story.php';
} elseif (preg_match('#^/feed/breaking\.(xml|atom|json)$#', $uri, $m)) {
    $_GET += ['type' => 'breaking', 'key' => 'all', 'ext' => $m[1]];
    require __DIR__ . '/feed.php';
} elseif (preg_match('#^/feed/web-stories\.(xml|atom|json)$#', $uri, $m)) {
    $_GET += ['type' => 'web-stories', 'key' => 'all', 'ext' => $m[1]];
    require __DIR__ . '/feed.php';
} elseif (preg_match('#^/feed/web-stories/([A-Za-z0-9][A-Za-z0-9_-]*)\.(xml|atom|json)$#', $uri, $m)) {
    $_GET += ['type' => 'web-stories', 'key' => $m[1], 'ext' => $m[2]];
    require __DIR__ . '/feed.php';
} elseif (preg_match('#^/page/([A-Za-z0-9][A-Za-z0-9_-]*)/?$#', $uri, $m)) {   // content pages (Admin → Pages)
    $_GET['slug'] = $m[1];
    require __DIR__ . '/page.php';
} elseif (preg_match('#^/gallery/([A-Za-z0-9][A-Za-z0-9_-]*)/?$#', $uri, $m)) {
    $_GET['slug'] = $m[1];
    require __DIR__ . '/gallery.php';
} elseif (preg_match('#^/tag/([A-Za-z0-9][A-Za-z0-9_-]*)/?$#', $uri, $m)) {
    $_GET['slug'] = $_REQUEST['slug'] = $m[1];
    require __DIR__ . '/tag.php';
} elseif (preg_match('#^/category/([A-Za-z0-9][A-Za-z0-9_-]*)/?$#', $uri, $m)) {
    $_GET['slug'] = $_REQUEST['slug'] = $m[1];
    require __DIR__ . '/category.php';
} elseif ($uri === '/author') {
    header('Location: /author/' . (($_SERVER['QUERY_STRING'] ?? '') !== '' ? '?' . $_SERVER['QUERY_STRING'] : ''), true, 301);
    exit;
} elseif ($uri === '/author/') {
    require __DIR__ . '/authors.php';
} elseif (preg_match('#^/author/([A-Za-z0-9][A-Za-z0-9_.-]*)/?$#', $uri, $m)) {
    $_GET['author'] = $_REQUEST['author'] = $m[1];
    require __DIR__ . '/author.php';
} elseif (preg_match('#^/search/?$#', $uri)) {
    require __DIR__ . '/search.php';
} elseif (preg_match('#^/team(\.php)?/?$#', $uri)) {
    header('Location: /about-us.php', true, 301);
    return true;
} elseif ($uri === '/ads.txt') {                                                // Integrations → ads.txt
    require __DIR__ . '/ads-txt.php';
} elseif (preg_match('#^/(google[0-9a-f]{16}\.html|BingSiteAuth\.xml|pinterest-[0-9a-f]{5,40}\.html|yandex_[0-9a-f]{16}\.html)$#', $uri, $m)) {
    $_GET['f'] = $_REQUEST['f'] = $m[1];
    require __DIR__ . '/verify-file.php';
} elseif (preg_match('#^/([A-Za-z0-9\-]{8,128})\.txt$#', $uri, $m)) {   // IndexNow key file
    $_GET['k'] = $_REQUEST['k'] = $m[1];
    require __DIR__ . '/indexnow-key.php';
} elseif (preg_match('#^/((?:[a-z]+-)?sitemap(?:-[a-z0-9-]+)?\.xml)$#', $uri, $m)) {   // every XML sitemap (App\Sitemap)
    $_GET['file'] = $m[1];
    require __DIR__ . '/sitemap.php';
} elseif ($uri === '/sitemap.xsl') {
    require __DIR__ . '/sitemap-xsl.php';
} elseif (preg_match('#^/sitemap/?$#', $uri)) {
    require __DIR__ . '/sitemap-view.php';
} elseif ($uri === '/robots.txt') {
    require __DIR__ . '/robots.php';
} elseif (preg_match('#^/(?:feed|rss)(?:/rss)?(?:\.xml)?/?$#', $uri)) {          // /feed /feed.xml /rss.xml /feed/rss.xml
    $_GET['format'] = 'rss';
    require __DIR__ . '/feed.php';
} elseif (preg_match('#^/(?:feed/)?atom\.xml$#', $uri)) {
    $_GET['format'] = 'atom';
    require __DIR__ . '/feed.php';
} elseif (preg_match('#^/feed(?:/feed)?\.json$#', $uri)) {
    $_GET['format'] = 'json';
    require __DIR__ . '/feed.php';
} elseif (preg_match('#^/feed/(category|author|tag)/([A-Za-z0-9][A-Za-z0-9_.-]*?)\.(xml|atom|json)$#', $uri, $m)) {
    $_GET['type'] = $m[1];
    $_GET['key'] = $m[2];
    $_GET['format'] = ['xml' => 'rss', 'atom' => 'atom', 'json' => 'json'][$m[3]];
    require __DIR__ . '/feed.php';
} elseif (preg_match('#^/feed/([A-Za-z0-9][A-Za-z0-9_-]*)/?$#', $uri, $m)) {          // old category feed address
    $_GET['legacy'] = $m[1];
    require __DIR__ . '/feed.php';
} elseif ($uri === '/' || $uri === '/index.php') {
    require __DIR__ . '/index.php';
} else {
    http_response_code(404);
    require __DIR__ . '/404.php';
}
