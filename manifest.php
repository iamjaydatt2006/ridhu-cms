<?php

declare(strict_types=1);

/**
 * Web app manifest built from the current site identity and website icon (App\SiteIcon::manifest()); the same
 * data is written to site.webmanifest inside each generated icon set.
 */
require __DIR__ . '/includes/bootstrap.php';

header('Content-Type: application/manifest+json; charset=utf-8');
header('Cache-Control: public, max-age=3600');

echo json_encode(App\SiteIcon::manifest(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
