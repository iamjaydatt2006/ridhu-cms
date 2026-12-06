<?php

declare(strict_types=1);

/**
 * Web app manifest built from the current site identity and website icon (App\SiteIcon::manifest()); the same
 * data is written to site.webmanifest inside each generated icon set.
 */
define('NO_SESSION', true);
require __DIR__ . '/includes/bootstrap.php';

$body = (string) json_encode(App\SiteIcon::manifest(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
$etag = '"' . substr(sha1($body), 0, 16) . '"';
header('Content-Type: application/manifest+json; charset=utf-8');
header('Cache-Control: public, max-age=3600');
header('ETag: ' . $etag);
if (http_etag_matches($etag)) {
    http_response_code(304);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') {
    header('Content-Length: ' . strlen($body));
    exit;
}
echo $body;
