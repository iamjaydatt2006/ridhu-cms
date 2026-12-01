<?php

declare(strict_types=1);

/**
 * Target of Apache's ErrorDocument (see .htaccess). Apache passes the original status in
 * REDIRECT_STATUS; this page answers with that same code. Opened directly, it is simply a 404,
 * so nobody can make the site serve or log a fake 500.
 * Admins can preview any template with ?preview=CODE (noindex, not logged).
 */
require __DIR__ . '/src/Security/Probes.php';
App\Security\Probes::handle((int) ($_SERVER['REDIRECT_STATUS'] ?? 404));   // probes: a short answer before the application starts
require __DIR__ . '/includes/bootstrap.php';

use App\ErrorPages;

$preview = (int) ($_GET['preview'] ?? 0);
if ($preview > 0 && ErrorPages::known($preview) && App\Auth::check() && App\Auth::isAdmin()) {
    ErrorPages::send($preview, ['log' => false]);
}
$code = (int) ($_SERVER['REDIRECT_STATUS'] ?? 0);
ErrorPages::send(ErrorPages::known($code) && $code !== 200 ? $code : 404);
