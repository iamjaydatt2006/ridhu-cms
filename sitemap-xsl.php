<?php

declare(strict_types=1);

/**
 * /sitemap.xsl: presentation for every sitemap file (index, URL sets, image, video and Google News
 * extensions). It only formats what is in the XML; crawlers ignore it. Browsers without XSLT
 * (Chrome 158 and later) show the plain XML, whose header comment links to the HTML view at /sitemap/.
 */
define('NO_SESSION', true);
require __DIR__ . '/includes/bootstrap.php';

use App\Seo;

$x      = static fn (string $s): string => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
$site   = $x(Seo::siteName());
$origin = $x(Seo::origin());
$view   = $x(Seo::origin() . '/sitemap/');

header('Content-Type: application/xslt+xml; charset=UTF-8');
header('Cache-Control: public, max-age=3600');
header('X-Robots-Tag: ' . App\SitemapFast::ROBOTS);
require __DIR__ . '/includes/partials/sitemap-xsl.php';
