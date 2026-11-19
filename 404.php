<?php

declare(strict_types=1);

/** Not found (or gone). Pages that cannot find what was asked for require this file. */
if (!defined('APP_ROOT')) {
    require __DIR__ . '/includes/bootstrap.php';
}
$code = http_response_code();
if ($code !== 410) {
    App\Redirects::dispatch();   // an admin-defined redirect for this old address wins over the 404
}
App\ErrorPages::send($code === 410 ? 410 : 404);
