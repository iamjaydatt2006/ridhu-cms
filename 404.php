<?php

declare(strict_types=1);

/** Not found (or gone). Pages that cannot find what was asked for require this file. */
// Probes (WordPress installers, .env, phpMyAdmin …) and /.well-known/ paths nobody serves end here, cheaply, before the
// application starts: no database connection, no themed page, no error-log row. See App\Security\Probes.
if (!defined('APP_ROOT')) {
    // The web server used this page as its ErrorDocument for an address the CMS serves (a front server that answers .xml /
    // .txt / .json itself): answer it as the rewrite rule would have. See App\FallbackRoute.
    require __DIR__ . '/src/FallbackRoute.php';
    App\FallbackRoute::route();
    require __DIR__ . '/src/Security/Probes.php';
    if ((int) http_response_code() !== 410) {
        App\Security\Probes::handle(404);
    }
    require __DIR__ . '/includes/bootstrap.php';
}
$code = http_response_code();
if ($code !== 410) {
    App\Redirects::dispatch();   // an admin-defined redirect for this old address wins over the 404
}
if ($code !== 410) {
    App\PageCache::depend('missing:url');   // a stored 404 for an address no route serves (PageCache negative entry)
}
App\ErrorPages::send($code === 410 ? 410 : 404);
