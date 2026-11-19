<?php

declare(strict_types=1);

/**
 * Application bootstrap. Every entry point (index.php, article.php, admin/*)
 * requires this file first. It loads config, the autoloader, helpers, the DB
 * connection and a hardened session.
 */

define('APP_ROOT', dirname(__DIR__));

/* ---- 1. Configuration --------------------------------------------------- */
$localConfig  = APP_ROOT . '/config/config.local.php'; // optional, local testing only (git-ignored)
$realConfig   = APP_ROOT . '/config/config.php';
$sampleConfig = APP_ROOT . '/config/config.sample.php';
/** @var array<string,mixed> $config */
$config = is_file($localConfig) ? require $localConfig : (is_file($realConfig) ? require $realConfig : require $sampleConfig);
$GLOBALS['app_config'] = $config;

/* ---- 2. Error handling -------------------------------------------------- */
// debug stays on only for local hosts, even if config leaves it true — never leak
// stack traces / absolute paths to visitors in production.
$bareHost = explode(':', strtolower((string) ($_SERVER['HTTP_HOST'] ?? ($_SERVER['SERVER_NAME'] ?? ''))))[0];
$isLocal  = $bareHost === '' || $bareHost === 'localhost' || $bareHost === '::1'
    || str_starts_with($bareHost, '127.') || str_starts_with($bareHost, '192.168.')
    || str_ends_with($bareHost, '.local') || str_ends_with($bareHost, '.test');
$debug = ((bool) ($config['app']['debug'] ?? false)) && $isLocal;
error_reporting(E_ALL);
ini_set('display_errors', $debug ? '1' : '0');
ini_set('log_errors', '1');
date_default_timezone_set((string) ($config['app']['timezone'] ?? 'UTC'));

// In production (debug off), render a friendly 500 page instead of a raw stack trace.
if (!$debug) {
    // App\ErrorPages logs the details privately and shows a page without internals.
    set_exception_handler(static function (\Throwable $e): void {
        if (class_exists(App\ErrorPages::class)) {
            App\ErrorPages::fatal($e);
        } else {
            error_log('[TOP] Uncaught ' . get_class($e) . ': ' . $e->getMessage());
            http_response_code(500);
            require APP_ROOT . '/500.php';
        }
        exit;
    });
    register_shutdown_function(static function (): void {
        $e = error_get_last();
        if ($e !== null && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
            if (class_exists(App\ErrorPages::class)) {
                App\ErrorPages::fatal($e);
            } else {
                http_response_code(500);
                require APP_ROOT . '/500.php';
            }
        }
    });
}

/* ---- 3. PSR-4 autoloader (App\ => src/) --------------------------------- */
spl_autoload_register(static function (string $class): void {
    $prefix = 'App\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    $file = APP_ROOT . '/src/' . $relative . '.php';
    if (is_file($file)) {
        require $file;
    }
});

/* ---- 4. Helpers --------------------------------------------------------- */
require APP_ROOT . '/includes/helpers.php';

/* ---- 5. Database -------------------------------------------------------- */
App\Database::connect($config['db']);
/* Backup & Restore maintenance window: while a restore swaps the database and files (or a crashed restore still has
   to be rolled back) the site answers 503. Only the backup page, its API and the restore's own check get through. */
if (is_file(APP_ROOT . '/storage/backups/lock.json') && App\Backup\Lock::maintenance()) {
    if (!App\Backup\Lock::active()) {
        try { App\Backup\Restore::recover(); } catch (Throwable $e) { error_log('[backup] recovery: ' . $e->getMessage()); }
    }
    $bkPath = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
    $bkToken = (string) ($_SERVER['HTTP_X_RIDHU_RESTORE_CHECK'] ?? '');
    if (PHP_SAPI !== 'cli' && App\Backup\Lock::maintenance()
        && !preg_match('#/admin/(backups|backups-api|login)\.php$#', $bkPath)
        && !($bkToken !== '' && hash_equals(App\Backup\Lock::token(), $bkToken))) {
        http_response_code(503);
        header('Retry-After: 120');
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        if (is_file(APP_ROOT . '/errors/503.html')) {
            readfile(APP_ROOT . '/errors/503.html');
        } else {
            echo '<!doctype html><meta charset="utf-8"><title>Maintenance</title><p>The site is briefly unavailable for maintenance. Please try again in a few minutes.</p>';
        }
        exit;
    }
}
if (!App\Backup\Lock::maintenance()) {        // never write to the database while a restore swaps it
    App\Upgrade::run();
    App\Workflow::tick();   // publish scheduled stories that are due (at most once a minute)
}
App\SeoConfig::enforce();   // optional 301 to the canonical host / https (Admin → SEO → Canonical URL settings)

/* ---- 6. Hardened session ------------------------------------------------ */
if (session_status() !== PHP_SESSION_ACTIVE && !defined('NO_SESSION')) {   // the app API (api/index.php) is stateless
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['SERVER_PORT'] ?? null) == 443);

    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'secure'   => $https,
        'samesite' => 'Lax',
    ]);
    session_name('topsid');
    session_start();
}

/* ---- 6b. Requests the site can never serve (unknown method, huge URL, bad encoding, oversized POST) ---- */
if (PHP_SAPI !== 'cli') {
    App\ErrorPages::guardRequest();
}

/* ---- 7. Baseline security headers --------------------------------------- */
if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: geolocation=(), microphone=(), camera=()');
    header('Cross-Origin-Opener-Policy: same-origin');
    header('X-XSS-Protection: 0'); // modern guidance: rely on CSP, disable the legacy auditor
    header(
        "Content-Security-Policy: "
        . "default-src 'self'; "
        . "script-src 'self' 'unsafe-inline' https://cdn.ampproject.org https://static.cloudflareinsights.com https://www.googletagmanager.com https://www.googleadservices.com https://googleads.g.doubleclick.net https://platform.twitter.com https://www.instagram.com https://www.tiktok.com https://connect.facebook.net https://embed.redditmedia.com https://telegram.org; "
        . "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com https://cdn.ampproject.org; "
        . "font-src 'self' https://fonts.gstatic.com data:; "
        . "img-src 'self' data: blob: https:; "
        // article embeds (must mirror App\Html's provider allow-list)
        . "frame-src 'self' https://www.youtube-nocookie.com https://www.youtube.com https://td.doubleclick.net https://player.vimeo.com https://www.dailymotion.com https://geo.dailymotion.com https://platform.twitter.com https://www.instagram.com https://www.facebook.com https://open.spotify.com https://www.tiktok.com https://embed.redditmedia.com; "
        . "connect-src 'self' https://cdn.ampproject.org https://cloudflareinsights.com https://ad.doubleclick.net https://www.googletagmanager.com https://www.google-analytics.com https://*.google-analytics.com https://*.analytics.google.com https://www.googleadservices.com https://googleads.g.doubleclick.net https://stats.g.doubleclick.net https://www.google.com https://cdn.syndication.twimg.com; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'"
    );
    // HSTS only over HTTPS (ignored on plain-HTTP dev, enforced in production).
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
}

/* ---- Admin → Appearance live preview (?ap_preview=1, needs the session) ---- */
$GLOBALS['apPreview'] = App\Appearance::bootPreview();
