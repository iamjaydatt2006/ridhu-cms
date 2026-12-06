<?php

declare(strict_types=1);

/**
 * Feeds: RSS 2.0, Atom and JSON Feed for the latest stories or one category, author or tag.
 * Routes in router.php / .htaccess; content from App\Feed (cached by App\SitemapStore).
 */
define('NO_SESSION', true);
require __DIR__ . '/includes/bootstrap.php';

use App\Feed;

$plain = static function (int $code, string $msg): never {
    http_response_code($code);
    header('Content-Type: text/plain; charset=UTF-8');
    header('Cache-Control: no-store');
    if ($code === 503) {
        header('Retry-After: 60');
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
        echo $msg . "\n";
    }
    exit;
};

// Old /feed/{category} address: permanent redirect to the category feed.
if (isset($_GET['legacy']) || isset($_GET['category'])) {
    $slug = (string) preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($_GET['legacy'] ?? $_GET['category']));
    if (Feed::source('category', $slug) === null) {
        $plain(404, 'Feed not found');
    }
    header('Location: ' . Feed::url('rss', 'category', $slug), true, 301);
    exit;
}

$format = (string) ($_GET['format'] ?? (['xml' => 'rss', 'atom' => 'atom', 'json' => 'json'][(string) ($_GET['ext'] ?? 'xml')] ?? ''));   // ext: nginx rules
$type   = (string) ($_GET['type'] ?? '');
if (!isset(Feed::FORMATS[$format]) || !in_array($type, ['', 'category', 'author', 'tag', 'web-stories', 'breaking'], true)) {
    $plain(404, 'Feed not found');
}
$src = Feed::source($type, (string) ($_GET['key'] ?? ''));
if ($src === null) {
    $plain(404, 'Feed not found');
}

try {
    $path = Feed::file($format, $src);
} catch (Throwable $e) {
    error_log('[feed] ' . $format . ' ' . $type . ': ' . App\AppErrors::redact($e->getMessage()));
    $plain(App\Database::isTransient($e) ? 503 : 500, 'Feed temporarily unavailable');
}

$mtime = (int) filemtime($path);
$etag  = '"' . substr(sha1($path . $mtime . filesize($path)), 0, 16) . '"';
header('Content-Type: ' . Feed::FORMATS[$format][0] . '; charset=UTF-8');
header('Cache-Control: public, max-age=300');
header('X-Robots-Tag: noindex, follow');
header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
header('ETag: ' . $etag);
header('Access-Control-Allow-Origin: *');                      // feed readers in the browser
if (http_etag_matches($etag)
    || (!isset($_SERVER['HTTP_IF_NONE_MATCH']) && strtotime((string) ($_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? '')) >= $mtime)) {
    http_response_code(304);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') {
    header('Content-Length: ' . filesize($path));
    exit;
}
readfile($path);
