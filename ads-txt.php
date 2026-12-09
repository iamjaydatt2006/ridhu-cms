<?php

declare(strict_types=1);

/**
 * /ads.txt from Settings → Integrations & Monetization → Google AdSense (App\Integrations\AdsTxt).
 * A physical ads.txt file in the website folder is served by the web server before this script runs.
 */
define('NO_SESSION', true);
require __DIR__ . '/includes/bootstrap.php';

$body = App\Integrations\AdsTxt::body();
header('Content-Type: text/plain; charset=UTF-8');
header('X-Robots-Tag: noindex');
if ($body === '') {
    http_response_code(404);
    header('Cache-Control: no-store');
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
        echo "# No ads.txt has been published for this website.\n";
    }
    exit;
}
header('Cache-Control: public, max-age=3600');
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
