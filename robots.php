<?php

declare(strict_types=1);

/**
 * /robots.txt from App\RobotsTxt: the version saved in Admin → SEO → Robots.txt, or the generated
 * default. Sitemap URLs always follow the production domain. Development hosts are fully disallowed.
 */
define('NO_SESSION', true);
require __DIR__ . '/includes/bootstrap.php';

use App\RobotsTxt;
use App\Seo;

header('Content-Type: text/plain; charset=UTF-8');
header('Cache-Control: public, max-age=3600');
header('X-Ridhu-Sitemap: generated');

if (Seo::isLocalHost()) {
    $body = "# Development host: not for indexing. The production robots.txt is in Admin -> SEO -> Robots.txt.\nUser-agent: *\nDisallow: /\n";
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') {
        header('Content-Length: ' . strlen($body));
        exit;
    }
    echo $body;
    exit;
}
$body = RobotsTxt::render();
$etag = '"' . substr(sha1($body), 0, 16) . '"';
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
