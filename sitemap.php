<?php

declare(strict_types=1);

/**
 * Every XML sitemap URL: /sitemap.xml (index), /{section}-sitemap[-n].xml and /news-sitemap.xml.
 * Files come from App\Sitemap and are cached by App\SitemapStore. Apache: .htaccess; dev server: router.php.
 */
define('NO_SESSION', true);
require __DIR__ . '/includes/bootstrap.php';

use App\Sitemap;

$name = strtolower((string) ($_GET['file'] ?? 'sitemap.xml'));

$plain = static function (int $code, string $msg): never {
    http_response_code($code);
    header('Content-Type: text/plain; charset=UTF-8');
    header('X-Robots-Tag: ' . App\SitemapFast::ROBOTS);
    header('Cache-Control: no-store');
    if ($code === 503) {
        header('Retry-After: 60');
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
        echo $msg . "\n";
    }
    exit;
};
$to = static function (string $file): never {
    header('Location: ' . App\Seo::origin() . '/' . $file, true, 301);
    exit;
};

// the PHP file itself is not a public address: /sitemap.php → /sitemap.xml (one URL per sitemap for crawlers)
if (preg_match('#/sitemap\.php$#i', (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH))) {
    $to(preg_match('/^[a-z0-9-]{1,60}\.xml$/', $name) ? $name : 'sitemap.xml');
}
if (!preg_match('/^[a-z0-9-]{1,60}\.xml$/', $name)) {
    $plain(404, 'Sitemap not found');
}

// Older addresses (already submitted to search engines) keep working. (There is no tag sitemap anymore:
// tag archives are noindex, so the old tags address points at the index like other retired files.)
$legacy = ['sitemap-index.xml' => 'sitemap.xml', 'sitemap-pages.xml' => 'page-sitemap.xml', 'sitemap-categories.xml' => 'category-sitemap.xml',
    'sitemap-authors.xml' => 'author-sitemap.xml', 'sitemap-tags.xml' => 'sitemap.xml', 'sitemap-stories.xml' => 'story-sitemap.xml'];
if (isset($legacy[$name])) {
    $to($legacy[$name]);
}
if (preg_match('/^sitemap-articles-\d+\.xml$/', $name)) {
    $to('sitemap.xml');                                    // files are cut differently now; the index lists the new ones
}

try {
    if ($name !== 'sitemap.xml' && Sitemap::find($name) === null) {
        // post-sitemap.xml <-> post-sitemap-1.xml when the number of files changed
        if (preg_match('/^([a-z]+)-sitemap(?:-(\d+))?\.xml$/', $name, $m) && isset(Sitemap::SECTIONS[$m[1]])) {
            foreach (Sitemap::plan() as $f) {
                // post-sitemap.xml -> its first file; image-sitemap-1.xml -> image-sitemap.xml when there is one file
                if ($f['section'] === $m[1] && (!isset($m[2]) || $f['n'] === (int) $m[2])) {
                    $to($f['name']);
                }
            }
        }
        $plain(404, 'Sitemap not found');
    }
    $path = Sitemap::file($name);
} catch (Throwable $e) {
    error_log('[sitemap] ' . $name . ': ' . App\AppErrors::redact($e->getMessage()));
    $plain(App\Database::isTransient($e) ? 503 : 500, 'Sitemap temporarily unavailable');
}
if ($path === null || !is_file($path)) {
    $plain(404, 'Sitemap not found');
}

// Which origin folder answers this scheme and host (the canonical origin comes from settings): App\SitemapFast uses it to
// send the next requests straight from the file. Tied to the page-cache generation, which any settings change moves.
try {
    $mapFile = APP_ROOT . '/storage/cache/seo/hosts.json';
    $mapKey = (is_https_request() ? 's' : 'p') . '|' . strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    $map = json_decode((string) @file_get_contents($mapFile), true);
    $map = is_array($map) ? $map : [];
    $want = ['dir' => basename(dirname($path)), 'gen' => App\PageCache::currentGeneration()];
    if (($map[$mapKey] ?? null) !== $want && strlen($mapKey) < 200) {
        $map = array_slice([$mapKey => $want] + $map, 0, 20, true);
        $tmp = $mapFile . '.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, (string) json_encode($map), LOCK_EX) !== false) {
            @rename($tmp, $mapFile) || @unlink($tmp);
        }
    }
} catch (Throwable) {
}

$mtime = (int) filemtime($path);
$etag  = '"' . substr(sha1($name . $mtime . filesize($path)), 0, 16) . '"';
header('Content-Type: application/xml; charset=UTF-8');
header('X-Robots-Tag: ' . App\SitemapFast::ROBOTS);
header('X-Ridhu-Sitemap: generated');                     // answered by the CMS (the diagnostics tell it from a static copy)
header('Cache-Control: public, max-age=300');
header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
header('ETag: ' . $etag);
if (http_etag_matches($etag)
    || (!isset($_SERVER['HTTP_IF_NONE_MATCH']) && strtotime((string) ($_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? '')) >= $mtime)) {
    http_response_code(304);
    exit;
}
header('Content-Length: ' . filesize($path));
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
    readfile($path);
}
