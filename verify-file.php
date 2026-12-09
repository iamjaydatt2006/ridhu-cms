<?php

declare(strict_types=1);

/**
 * Site-ownership files saved in Settings → Integrations & Monetization → Verification (google….html,
 * BingSiteAuth.xml, pinterest-….html, yandex_….html). Any other name, or one not saved, is a 404.
 */
define('NO_SESSION', true);
require __DIR__ . '/includes/bootstrap.php';

$name  = (string) ($_GET['f'] ?? '');
$files = App\Integrations\Config::verificationFiles();
if (!App\Integrations\Config::verificationFileName($name) || !isset($files[$name])) {
    http_response_code(404);
    require __DIR__ . '/404.php';
    exit;
}
header('Content-Type: ' . (str_ends_with($name, '.xml') ? 'application/xml' : 'text/html') . '; charset=UTF-8');
header('Cache-Control: public, max-age=3600');
header('X-Robots-Tag: noindex');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') {
    header('Content-Length: ' . strlen($files[$name]));
    exit;
}
echo $files[$name];
