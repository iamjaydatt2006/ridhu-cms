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
    echo "# Development host: not for indexing. The production robots.txt is in Admin -> SEO -> Robots.txt.\nUser-agent: *\nDisallow: /\n";
    exit;
}
$body = RobotsTxt::render();
header('ETag: "' . substr(sha1($body), 0, 16) . '"');
echo $body;
