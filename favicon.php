<?php

declare(strict_types=1);

/**
 * /favicon.ico — the generated website icon (Settings → Branding → Website icon), else the bundled one.
 * Browsers and crawlers ask for this address directly, without reading the page's <link rel="icon">.
 * Routed here by .htaccess (Apache), router.php (PHP built-in server) and the nginx rule in INSTALL.md.
 */
define('NO_SESSION', true);
require __DIR__ . '/includes/bootstrap.php';

$dir = App\SiteIcon::dir();
$file = $dir !== '' ? APP_ROOT . '/assets/' . $dir . '/favicon.ico' : APP_ROOT . '/favicon.ico';
if (!is_file($file)) {
    http_response_code(404);
    exit;
}
$etag = '"' . substr(sha1($file . filemtime($file) . filesize($file)), 0, 16) . '"';
header('Content-Type: image/x-icon');
header('Cache-Control: public, max-age=86400');      // a day: a replaced icon reaches returning visitors quickly
header('ETag: ' . $etag);
if (http_etag_matches($etag)) {
    http_response_code(304);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') {
    header('Content-Length: ' . filesize($file));
    exit;
}
readfile($file);
