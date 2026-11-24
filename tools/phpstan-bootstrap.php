<?php

declare(strict_types=1);

/*
 * PHPStan only (phpstan.neon.dist): the constants includes/bootstrap.php defines, without its database connection,
 * session or error handlers. Classes are found from the analysed paths; HTML Purifier from lib/vendor.
 */
define('APP_ROOT', dirname(__DIR__));
