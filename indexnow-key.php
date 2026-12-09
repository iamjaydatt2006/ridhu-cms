<?php

declare(strict_types=1);

/**
 * IndexNow key file. Apache rewrites /{key}.txt here (see .htaccess); the PHP dev server does the same
 * through router.php. Answers the key as plain text only when IndexNow is on and the key matches.
 */
define('NO_SESSION', true);
require __DIR__ . '/includes/bootstrap.php';

$k = (string) ($_GET['k'] ?? '');
if ($k !== '' && App\IndexNow::enabled() && hash_equals(App\IndexNow::key(), $k)) {
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: public, max-age=3600');
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') {
        header('Content-Length: ' . strlen($k));
        exit;
    }
    echo $k;
    exit;
}
http_response_code(404);
require __DIR__ . '/404.php';
