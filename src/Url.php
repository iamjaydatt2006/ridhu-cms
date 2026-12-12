<?php

declare(strict_types=1);

namespace App;

/**
 * The one place that knows where the site lives and what form each route's address has.
 *
 *  - base():  the absolute address of the installation (scheme, host and folder, no trailing slash) from validated
 *             configuration: the Site URL (Settings), else app.base_url, else the host of the request when it is one of
 *             the site's own hosts, with the folder the CMS is installed in taken from the server's document root,
 *             never from request headers. Forwarded scheme headers count only from a trusted proxy.
 *  - path():  the folder part of base() ("" at the domain root, "/cms" in a subfolder).
 *  - route(): the request path relative to that folder, without the leading slash ("tag/x", "" for the home page).
 *  - preferred(): the one address form of a route. Listing folders end with a slash (/article/, /tag/, /web-stories/,
 *             /author/, /sitemap/); single pages do not (/article/x, /tag/x, /web-stories/x, /web-stories/tag/x,
 *             /gallery/x, /page/x, /search); author profiles keep theirs (/author/x/), as they were published. Any
 *             other address is left as it is. .htaccess applies the same table on Apache and LiteSpeed (one 301,
 *             together with the https / host redirect), router.php on the PHP development server, and every canonical
 *             is built in this form, so a page and its canonical never differ by a slash.
 */
final class Url
{
    private const SLUG = '[A-Za-z0-9][A-Za-z0-9_.-]*';

    /** Absolute base address of the installation, without a trailing slash. */
    public static function base(): string
    {
        return rtrim(base_url(), '/');
    }

    /** The installation folder ("" at the domain root, "/cms" in a subfolder; no trailing slash). */
    public static function path(): string
    {
        return rtrim((string) parse_url(self::base(), PHP_URL_PATH), '/');
    }

    /**
     * The folder the CMS is installed in below the web server's document root ("" or "/cms"), from the server's own
     * paths (DOCUMENT_ROOT and the application folder); "" when it cannot be told.
     */
    public static function installPath(): string
    {
        $doc = realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''));
        $app = realpath(APP_ROOT);
        if ($doc === false || $app === false || $doc === '' || !str_starts_with($app . '/', rtrim($doc, '/') . '/')) {
            return '';
        }
        $rel = trim(str_replace('\\', '/', substr($app, strlen(rtrim($doc, '/')))), '/');
        return $rel === '' || !preg_match('#^[A-Za-z0-9._~\-/]+$#', $rel) ? '' : '/' . $rel;
    }

    /** HTTPS for this request: the server's own view, or a forwarded scheme from a trusted proxy only. */
    public static function requestIsHttps(): bool
    {
        $s = $_SERVER;
        if ((!empty($s['HTTPS']) && strtolower((string) $s['HTTPS']) !== 'off') || (string) ($s['SERVER_PORT'] ?? '') === '443'
            || strtolower((string) ($s['REQUEST_SCHEME'] ?? '')) === 'https') {
            return true;
        }
        $remote = (string) ($s['REMOTE_ADDR'] ?? '');
        if ($remote === '' || !TrustedProxies::contains($remote, TrustedProxies::ranges())) {
            return false;
        }
        return strtolower((string) ($s['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
            || str_contains(strtolower((string) ($s['HTTP_CF_VISITOR'] ?? '')), '"https"');
    }

    /** The request path relative to the installation folder, without the leading slash ("" = the home page). */
    public static function route(?string $requestPath = null, ?string $basePath = null): string
    {
        $p = $requestPath ?? (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        $p = '/' . ltrim(rawurldecode($p), '/');
        $base = $basePath ?? self::path();
        if ($base !== '' && ($p === $base || str_starts_with($p, $base . '/'))) {
            $p = substr($p, strlen($base));
        }
        return ltrim($p, '/');
    }

    /**
     * $htaccess with its ErrorDocument paths inside the installation folder $folder ("/cms"): Apache takes them from
     * the domain root, so a site in a subfolder would show another site's error page (or none). Paths already in the
     * folder stay as they are; at the domain root ($folder "") nothing changes.
     */
    public static function errorDocuments(string $htaccess, string $folder): string
    {
        $folder = rtrim($folder, '/');
        if ($folder === '') {
            return $htaccess;
        }
        return (string) preg_replace('#^([ \t]*ErrorDocument[ \t]+\d{3}[ \t]+)/(?!' . preg_quote(ltrim($folder, '/'), '#') . '/)#m', '$1' . $folder . '/', $htaccess);
    }

    /** The preferred form of $route (relative, see route()), or null when the route has no rule (left as it is). */
    public static function preferred(string $route): ?string
    {
        $s = self::SLUG;
        return match (true) {
            (bool) preg_match('#^(article|category|tag|live|author|web-stories|sitemap)/?$#', $route, $m) => $m[1] . '/',
            (bool) preg_match('#^web-stories/(category|tag)/(' . $s . ')/?$#', $route, $m) => 'web-stories/' . $m[1] . '/' . $m[2],
            (bool) preg_match('#^web-stories/(category|tag)/?$#', $route) => null,
            (bool) preg_match('#^(article|category|tag|live|gallery|page|web-stories)/(' . $s . ')/?$#', $route, $m) => $m[1] . '/' . $m[2],
            (bool) preg_match('#^author/(' . $s . ')/?$#', $route, $m) => 'author/' . $m[1] . '/',
            (bool) preg_match('#^search/?$#', $route) => 'search',
            default => null,
        };
    }
}
