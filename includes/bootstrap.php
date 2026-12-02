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
// Not installed yet (no configuration): a web request opens the installer instead of trying the sample database
// (a fresh upload to shared hosting must lead to install.php, not to a database error). The command line keeps the
// sample, for tools and tests.
if (!is_file($localConfig) && !is_file($realConfig) && PHP_SAPI !== 'cli') {
    $docRoot = realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? '')) ?: '';
    $appReal = realpath(APP_ROOT) ?: APP_ROOT;
    $prefix = $docRoot !== '' && str_starts_with($appReal, $docRoot) ? str_replace('\\', '/', substr($appReal, strlen($docRoot))) : '';
    $prefix = '/' . trim($prefix, '/');
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex, nofollow');
    }
    if (is_file(APP_ROOT . '/install.php')) {
        header('Location: ' . rtrim($prefix, '/') . '/install.php', true, 302);
        exit;
    }
    http_response_code(503);
    header('Retry-After: 3600');
    echo '<!DOCTYPE html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Not configured</title>'
        . '<body style="font:16px/1.6 system-ui,sans-serif;max-width:40rem;margin:4rem auto;padding:0 1rem"><h1>This website is not configured yet</h1>'
        . '<p>The configuration file config/config.php is missing, and so is install.php. Upload install.php from the Ridhu CMS package and open it, '
        . 'or restore config/config.php from your backup.</p></body>';
    exit;
}
/** @var array<string,mixed> $config */
$config = is_file($localConfig) ? require $localConfig : (is_file($realConfig) ? require $realConfig : require $sampleConfig);
$GLOBALS['app_config'] = $config;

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

/* ---- 2. Error handling -------------------------------------------------- */
// debug stays on only for local hosts, even if config leaves it true — never leak
// stack traces / absolute paths to visitors in production.
$bareHost = explode(':', strtolower((string) ($_SERVER['HTTP_HOST'] ?? ($_SERVER['SERVER_NAME'] ?? ''))))[0];
// The Host header is chosen by the client, so a local host name alone is not enough: the request must also come
// from this machine or the local network (or be the command line).
$remoteIp = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
$fromLocal = PHP_SAPI === 'cli' || $remoteIp === '::1' || str_starts_with($remoteIp, '127.')
    || (filter_var($remoteIp, FILTER_VALIDATE_IP) && !filter_var($remoteIp, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE));
$isLocal  = $fromLocal && ($bareHost === '' || $bareHost === 'localhost' || $bareHost === '::1'
    || str_starts_with($bareHost, '127.') || str_starts_with($bareHost, '192.168.')
    || str_ends_with($bareHost, '.local') || str_ends_with($bareHost, '.test'));
$debug = ((bool) ($config['app']['debug'] ?? false)) && $isLocal;
error_reporting(E_ALL);
ini_set('display_errors', $debug ? '1' : '0');
ini_set('log_errors', '1');
date_default_timezone_set((string) ($config['app']['timezone'] ?? 'UTC'));

// One id per request, sent to the browser and written into every log line of this request, so a reported error, a
// page and the log can be matched (class AppErrors is loaded below; the id is created on first use).
$GLOBALS['request_started'] = microtime(true);
if (PHP_SAPI !== 'cli' && !headers_sent()) {
    header('X-Request-Id: ' . App\AppErrors::requestId());
}
// Slow requests are the early warning for worker exhaustion on shared hosting (every slow request holds one of the few
// PHP workers). Written once per request, after the response, to the application log: app.slow_request_ms (default
// 3000; 0 turns it off). Admin → System → Reliability counts them.
if (PHP_SAPI !== 'cli' && ($slowMs = (int) ($config['app']['slow_request_ms'] ?? 3000)) > 0) {
    register_shutdown_function(static function () use ($slowMs): void {
        $ms = (int) round((microtime(true) - (float) ($GLOBALS['request_started'] ?? microtime(true))) * 1000);
        if ($ms >= $slowMs && !defined('RIDHU_LONG_REQUEST')) {
            App\AppErrors::event('slow', 'warning', 'Slow request: ' . $ms . ' ms', ['ms' => $ms, 'mem_mb' => round(memory_get_peak_usage(true) / 1048576, 1)]);
        }
    });
}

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

/* ---- 4. Helpers --------------------------------------------------------- */
require APP_ROOT . '/includes/helpers.php';

/**
 * Start the hardened session (idempotent). Called from the page cache before the database is opened (the session needs no
 * database) and from step 6 below for everything else.
 */
function ridhu_boot_session(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    $config = $GLOBALS['app_config'];
    // Search-engine and monitoring robots (and the site's own crawler) get no session on public pages: they never keep the
    // cookie, so each of their requests would create a session file on disk, send Set-Cookie and mark the page uncacheable.
    // Thousands of those files per day cost shared-hosting inode and I/O quota. Admin pages and POSTs always get a session.
    $wantsSession = !defined('NO_SESSION');
    if ($wantsSession && PHP_SAPI !== 'cli' && in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true) && !isset($_COOKIE['topsid'])
        && !preg_match('#/admin(/|$)#', (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH))
        && is_crawler_request()) {
        $wantsSession = false;
        $_SESSION = [];
    }
    if (session_status() !== PHP_SESSION_ACTIVE && $wantsSession) {   // the app API (api/index.php) is stateless
        // behind a TLS-terminating proxy (Cloudflare, a load balancer) the origin sees plain HTTP: the forwarded scheme
        // still marks the cookie Secure (trusting it can only make the cookie stricter)
        $https = is_https_request();
        ini_set('session.use_strict_mode', '1');      // never adopt a session id the server did not create (fixation)
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        // Sessions are stored where PHP is configured to keep them (hPanel / cPanel manage that). When that folder is
        // missing or not writable (some shared hosts, open_basedir), use storage/sessions inside the site instead of
        // failing every sign-in. The folder is denied to the web like the rest of storage/.
        if (session_module_name() === 'files') {
            $sp = (string) session_save_path();
            $spDir = $sp === '' ? sys_get_temp_dir() : (str_contains($sp, ';') ? substr($sp, strrpos($sp, ';') + 1) : $sp);
            if (!@is_dir($spDir) || !@is_writable($spDir)) {
                $own = APP_ROOT . '/storage/sessions';
                if (!is_dir($own)) {
                    @mkdir($own, 0700, true);
                    @file_put_contents($own . '/.htaccess', "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n");
                }
                if (is_dir($own) && is_writable($own)) {
                    session_save_path($own);
                }
            }
        }
    
        // The server forgets an idle session after session.gc_maxlifetime: PHP's default of 24 minutes ends the session of an
        // editor who writes a long story without saving. app.session_idle_seconds (default 8 hours) replaces it.
        $idle = max(1440, (int) ($config['app']['session_idle_seconds'] ?? 28800));
        if ((int) ini_get('session.gc_maxlifetime') < $idle) {
            ini_set('session.gc_maxlifetime', (string) $idle);
        }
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
}


/* ---- 4a. The final HTTP status of every web request: the error log is written from it (ErrorPages::recordFinal), after
   every other end-of-request handler, so what is logged is what the visitor really received ---- */
if (PHP_SAPI !== 'cli') {
    register_shutdown_function(static function (): void {
        register_shutdown_function([App\ErrorPages::class, 'recordFinal']);   // queued last: after the fatal-error page has set its 500
    });
}

/* ---- 4b. Temporarily blocked probe sources (before the database is opened) ---- */
if (PHP_SAPI !== 'cli') {
    App\Security\Probes::enforce();
}

/* ---- 4c. Answer from the page cache, or limit a burst, before any database connection ---- */
App\DbStats::register();
if (PHP_SAPI !== 'cli') {
    App\SitemapFast::serve();                     // a fresh sitemap file ends the request here
    App\PageCache::serve();                       // a cached page ends the request here: no connection to the database
    $rlPath = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    if (in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true) && !preg_match('#^/(admin|api)(/|$)|^/cron\.php$#', $rlPath)) {
        App\Security\RateLimit::guard('page', App\Security\RateLimit::cfg()['page_rate']);
        if (preg_match('#^/search(\.php)?/?$#', $rlPath) && isset($_GET['q'])) {
            App\Security\RateLimit::guard('search', App\Security\RateLimit::cfg()['search_rate']);   // a search is the most expensive public request
        }
    }
}

/* ---- 5. Database -------------------------------------------------------- */
// Web requests open the connection when the first statement needs it (a request that needs none opens none); the command
// line opens it now, so a tool fails at once when the database is unreachable.
if (PHP_SAPI === 'cli') {
    App\Database::connect($config['db']);
} else {
    App\Database::configure($config['db']);
}
/* Backup & Restore maintenance window: while a restore swaps the database and files (or a crashed restore still has
   to be rolled back) the site answers 503. Only the backup page, its API and the restore's own check get through. */
if (is_file(APP_ROOT . '/storage/backups/lock.json') && App\Backup\Lock::maintenance()) {
    if (!App\Backup\Lock::active()) {
        try { App\Backup\Restore::recover(); } catch (Throwable $e) { error_log('[backup] recovery: ' . $e->getMessage()); }
    }
    $bkPath = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
    $bkToken = (string) ($_SERVER['HTTP_X_RIDHU_RESTORE_CHECK'] ?? '');
    if (PHP_SAPI !== 'cli' && App\Backup\Lock::maintenance()
        && !preg_match('#/admin/(backups|backups-api|updates|updates-api|login)\.php$#', $bkPath)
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
    // A failure here (a migration, a scheduled publication, a notification) is recorded and the page is served
    // anyway: housekeeping must never take the website down.
    try {
        App\Upgrade::run();
    } catch (Throwable $e) {
        App\AppErrors::event('database', 'error', 'Upgrade step failed: ' . get_class($e) . ': ' . $e->getMessage(), ['at' => basename($e->getFile()) . ':' . $e->getLine()]);
    }
    try {
        App\Workflow::tick();   // publish scheduled stories that are due (at most once a minute)
    } catch (Throwable $e) {
        App\AppErrors::event('cron', 'error', 'Request-driven scheduler failed: ' . get_class($e) . ': ' . $e->getMessage(), ['at' => basename($e->getFile()) . ':' . $e->getLine()]);
    }
}
App\SeoConfig::enforce();   // optional 301 to the canonical host / https (Admin → SEO → Canonical URL settings)

/* ---- 6. Hardened session ------------------------------------------------ */
ridhu_boot_session();

/* ---- 6b. Requests the site can never serve (unknown method, huge URL, bad encoding, oversized POST) ---- */
if (PHP_SAPI !== 'cli') {
    App\ErrorPages::guardRequest();
}

/* ---- 7. Baseline security headers --------------------------------------- */
if (!headers_sent()) {
    header_remove('X-Powered-By');                    // the exact PHP version is nobody's business (expose_php)
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: geolocation=(), microphone=(), camera=()');
    header('Cross-Origin-Opener-Policy: same-origin');
    header('X-XSS-Protection: 0'); // modern guidance: rely on CSP, disable the legacy auditor
    // base policy + the hosts of enabled integrations on public pages (Settings → Integrations & Monetization → Advanced)
    $cspPath = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    header('Content-Security-Policy: ' . App\Integrations\Csp::header(!preg_match('#/admin(/|$)#', $cspPath)));
    // HSTS only over HTTPS (also behind a TLS proxy / CDN; ignored on plain-HTTP dev, enforced in production).
    if (is_https_request()) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
}

/* ---- Admin → Appearance live preview (?ap_preview=1, needs the session) ---- */
$GLOBALS['apPreview'] = App\Appearance::bootPreview();
