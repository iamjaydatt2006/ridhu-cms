<?php

declare(strict_types=1);

/**
 * Global helper functions: output escaping, CSRF, URLs, formatting, SEO.
 * Loaded by includes/bootstrap.php.
 */

/** Escape a value for safe HTML output (UTF-8, quotes included). */
function e(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * The visitor's IP address, for rate limits and logs. REMOTE_ADDR, unless the request came through a proxy listed in
 * config 'app.trusted_proxies' (IP addresses or CIDR ranges, e.g. Cloudflare's published ranges): then the address
 * the proxy reports (CF-Connecting-IP, else the last untrusted address in X-Forwarded-For). Headers from anyone
 * else are ignored, so a visitor cannot choose their own address.
 */
/**
 * True for search-engine, social-preview and monitoring robots, command-line HTTP clients and requests without a
 * User-Agent (used to skip sessions and view counting; nothing is hidden from them).
 */
function is_crawler_request(): bool
{
    $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
    return $ua === '' || preg_match('/bot|crawl|spider|slurp|bingpreview|facebookexternalhit|embedly|feedfetcher|monitor|scan|curl|wget|python-requests|go-http-client|headlesschrome|lighthouse|uptime|pingdom/i', $ua) === 1;
}

/**
 * Weak-safe ETag comparison for HTTP_IF_NONE_MATCH: handles W/"…" prefixes added by CDNs (Cloudflare)
 * when compressing responses, comma-separated tag lists, and "*".
 */
function http_etag_matches(string $etag): bool
{
    $raw = trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
    if ($raw === '' || $etag === '') {
        return false;
    }
    $norm = str_starts_with($etag, 'W/') ? substr($etag, 2) : $etag;
    foreach (explode(',', $raw) as $candidate) {
        $candidate = trim($candidate);
        if (str_starts_with($candidate, 'W/')) {
            $candidate = substr($candidate, 2);
        }
        if ($candidate === $norm || $candidate === '*') {
            return true;
        }
    }
    return false;
}

/**
 * Release the session lock for the rest of the request. Call it in read-only endpoints (status polling, progress
 * checks, heavy exports) right after the sign-in and CSRF checks: while a PHP session is open, every other request of
 * the same browser waits for this one, and on shared hosting those waiting requests each occupy a PHP worker.
 */
function session_release(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
}

function client_ip(): string
{
    return App\TrustedProxies::clientIp();   // the one implementation: trusted proxies only, see src/TrustedProxies.php
}

/** @param list<string> $ranges IP addresses or CIDR ranges (IPv4 and IPv6) */
function ip_in_ranges(string $ip, array $ranges): bool
{
    $bin = @inet_pton($ip);
    if ($bin === false) {
        return false;
    }
    foreach ($ranges as $r) {
        [$net, $bits] = array_pad(explode('/', trim((string) $r), 2), 2, null);
        $nb = @inet_pton((string) $net);
        if ($nb === false || strlen($nb) !== strlen($bin)) {
            continue;
        }
        $bits = $bits === null ? strlen($bin) * 8 : max(0, min(strlen($bin) * 8, (int) $bits));
        $bytes = intdiv($bits, 8);
        $rest = $bits % 8;
        if (substr($bin, 0, $bytes) !== substr($nb, 0, $bytes)) {
            continue;
        }
        if ($rest === 0 || ((ord($bin[$bytes]) ^ ord($nb[$bytes])) & (0xFF << (8 - $rest)) & 0xFF) === 0) {
            return true;
        }
    }
    return false;
}

/** Read a config value using dot notation, e.g. config('app.base_url'). */
function config(string $key, mixed $default = null): mixed
{
    $cfg = $GLOBALS['app_config'] ?? [];
    foreach (explode('.', $key) as $segment) {
        if (is_array($cfg) && array_key_exists($segment, $cfg)) {
            $cfg = $cfg[$segment];
        } else {
            return $default;
        }
    }
    return $cfg;
}

/** A default website-identity value (config/brand.php, plus the demo identity on demo installs); see App\Settings::brandAll(). */
function brand(string $key, string $default = ''): string
{
    return App\Settings::brand($key, $default);
}

/** The managed website's name (Admin → Settings), never the CMS product name. */
function site_name(): string
{
    return (string) (setting('site_name', '') ?: brand('site_name', 'My Website'));
}

/** The CMS product name shown in the admin, on the login page and in the footer credit (white-label). */
function cms_name(): string
{
    return credits()['cms'];
}

/**
 * Admin → Settings → Branding & Credits, with the defaults for empty fields. The CMS name falls back to config cms.name
 * (the older white-label setting), then "Ridhu CMS". Plain text: escape it when printing (e()).
 * @return array{text:string,name:string,cms:string}
 */
function credits(): array
{
    $get = static function (string $key, string $default): string {
        try {
            $v = trim((string) (App\Settings::raw($key) ?? ''));
        } catch (\Throwable) {
            $v = '';                                // no database yet (installer, an outage page): the defaults
        }
        return $v !== '' ? $v : $default;
    };
    return [
        'text' => $get('credit_text', App\Cms::CREDIT_DEFAULTS['credit_text']),
        'name' => $get('credit_name', App\Cms::CREDIT_DEFAULTS['credit_name']),
        'cms'  => $get('credit_cms_name', (string) (config('cms.name', '') ?: App\Cms::CREDIT_DEFAULTS['credit_cms_name'])),
    ];
}

/** The website's own host name without www: the configured domain, else the host of app.base_url. */
function site_domain(): string
{
    $d = strtolower(trim(brand('domain', '')));
    if ($d === '') {
        $d = strtolower((string) parse_url((string) config('app.base_url', ''), PHP_URL_HOST));
    }
    return (string) preg_replace('/^www\./', '', $d);
}

/**
 * URL of the site logo ('' when none is configured, so callers show the site name as a text wordmark).
 * $light: the version for dark backgrounds (footer), falling back to the normal logo.
 */
function site_logo(bool $light = false): string
{
    foreach ($light ? [['brand_logo_light', 'logo_light'], ['brand_logo', 'logo']] : [['brand_logo', 'logo']] as [$setting, $key]) {
        if (trim((string) (App\Settings::raw($setting) ?? '')) !== '') {
            return brand_asset($setting, '');
        }
        $file = brand($key);
        if ($file !== '' && is_file(APP_ROOT . '/assets/' . ltrim($file, '/'))) {
            return brand_asset($setting, $file);
        }
    }
    return '';
}

/**
 * The logo as an <img> (with its real size), or the site name as a text wordmark when there is no logo.
 * @param array<string,string> $attrs extra attributes for the <img>
 */
function site_logo_html(string $class = '', bool $light = false, array $attrs = []): string
{
    $url = site_logo($light);
    $name = site_name();
    if ($url === '') {
        return '<span class="wordmark' . ($class !== '' ? ' ' . e($class) : '') . '">' . e($name) . '</span>';
    }
    $dims = seo_img_dims((string) preg_replace('/\?.*$/', '', $url));
    $html = '<img' . ($class !== '' ? ' class="' . e($class) . '"' : '') . ' src="' . e($url) . '"'
        . ($dims ? ' width="' . $dims[0] . '" height="' . $dims[1] . '"' : '') . ' alt="' . e($name) . '"';
    foreach ($attrs as $k => $v) { $html .= ' ' . e($k) . '="' . e($v) . '"'; }
    return $html . '>';
}

/** "98XXXXXXXX, 97XXXXXXXX" → [['98XXXXXXXX', '+9198XXXXXXXX'], …]: label + tel: number (10-digit numbers get +91). */
function phone_list(string $raw): array
{
    $out = [];
    foreach (preg_split('/[,;\/]+/', $raw) ?: [] as $p) {
        $p = trim($p);
        $d = preg_replace('/\D+/', '', $p);
        if ($d !== '') {
            $out[] = [$p, '+' . (strlen($d) === 10 ? '91' . $d : $d)];
        }
    }
    return $out;
}

/** Phone numbers as linked text, e.g. <a href="tel:+91…">98XXXXXXXX</a> (already escaped). */
function phone_links(string $raw): string
{
    return implode(', ', array_map(
        static fn (array $n): string => '<a href="tel:' . e($n[1]) . '">' . e($n[0]) . '</a>',
        phone_list($raw)
    ));
}

/**
 * Was this request made over HTTPS? Directly (HTTPS / port 443), or through a TLS-terminating proxy or CDN that
 * forwards the scheme (X-Forwarded-Proto, X-Forwarded-SSL, Cloudflare's CF-Visitor; Hostinger's CDN and LiteSpeed
 * set these). Used for generated links when no site address is configured, the session cookie and HSTS; trusting
 * the header can only make those stricter, never weaker.
 */
function is_https_request(): bool
{
    $s = $_SERVER;
    return (!empty($s['HTTPS']) && strtolower((string) $s['HTTPS']) !== 'off')
        || (string) ($s['SERVER_PORT'] ?? '') === '443'
        || strtolower((string) ($s['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
        || strtolower((string) ($s['HTTP_X_FORWARDED_SSL'] ?? '')) === 'on'
        || str_contains(strtolower((string) ($s['HTTP_CF_VISITOR'] ?? '')), '"https"')
        || strtolower((string) ($s['REQUEST_SCHEME'] ?? '')) === 'https';
}

/** Absolute site base URL (no trailing slash); auto-detects host if not configured. */
function base_url(string $path = ''): string
{
    // Admin-editable site URL (DB) wins, then config, then host auto-detection.
    // Guarded: on the error path the DB may not be connected yet, so fall through.
    $base = '';
    try {
        $base = (string) (App\Settings::get('site_url', '') ?? '');
    } catch (\Throwable $e) {
        $base = '';
    }
    // Ignore a malformed site_url (e.g. a stray value typed into admin Settings) —
    // a non-http(s) value would otherwise poison every asset/link URL site-wide.
    if ($base !== '' && !preg_match('#^https?://#i', $base)) {
        $base = '';
    }
    if ($base === '') {
        $base = (string) config('app.base_url', '');
    }
    if ($base === '') {
        $scheme = is_https_request() ? 'https' : 'http';
        $host   = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
        // Only trust the Host header if it's a known host — a forged Host must not poison
        // generated links / canonicals (Host-header injection).
        $domain  = site_domain();   // the site's own domain (Settings / brand.php, else app.base_url); '' = not known
        $allowed = array_map('strtolower', (array) config('app.allowed_hosts', array_filter(['localhost', '127.0.0.1', $domain, $domain !== '' ? 'www.' . $domain : ''])));
        $bare    = strtolower(explode(':', $host)[0]);
        $canon   = (string) config('app.canonical_host', $domain);
        // a LAN address (testing from a phone on the same network) is only taken from a request on that network
        $lan = str_starts_with($bare, '192.168.') && filter_var((string) ($_SERVER['REMOTE_ADDR'] ?? ''), FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
        if ($canon !== '' && !in_array($bare, $allowed, true) && !$lan) {
            $host = $canon;   // an unknown Host header never ends up in generated links
        }
        $base = $scheme . '://' . $host;
    }
    $base = rtrim($base, '/');
    return $path === '' ? $base : $base . '/' . ltrim($path, '/');
}

function asset(string $path): string
{
    return base_url('assets/' . ltrim($path, '/'));
}

/**
 * Resolve a brand-image setting (logo / favicon / share image) to a usable URL,
 * falling back to a bundled asset when the setting is empty. Uploaded values are
 * root-relative ("/assets/uploads/…"); absolute or root-relative URLs pass through.
 */
function brand_asset(string $settingKey, string $fallbackAsset): string
{
    $v = trim((string) (App\Settings::raw($settingKey) ?? ''));
    if ($v === '') {
        // Bundled default - the path comes from config/brand.php when it defines one.
        static $map = [
            'img/logo.webp' => 'logo', 'img/logo.png' => 'logo_png', 'img/logo-light.webp' => 'logo_light', 'img/logo-light.png' => 'logo_light',
            'img/favicon-192.png' => 'favicon', 'img/favicon-32.png' => 'favicon_32', 'img/favicon-512.png' => 'favicon_512',
            'img/apple-touch-icon.png' => 'apple_touch', 'img/og-cover.jpg' => 'og_image',
        ];
        $b = isset($map[$fallbackAsset]) ? brand($map[$fallbackAsset]) : '';
        $path = $b !== '' ? $b : $fallbackAsset;
        // ?v= changes whenever the file is replaced, so browsers and the CDN drop the old logo
        $mtime = @filemtime(APP_ROOT . '/assets/' . $path);
        return asset($path) . ($mtime ? '?v=' . $mtime : '');
    }
    if (preg_match('#^(https?:)?//#i', $v)) {
        return $v;
    }
    if (str_starts_with($v, '/assets/')) {                       // an upload: below the installation folder (subfolder installs)
        return rtrim((string) parse_url(base_url(), PHP_URL_PATH), '/') . $v;
    }
    if ($v[0] === '/') {
        return $v;
    }
    return asset($v);
}

/**
 * Absolute URL for a brand image setting — for JSON-LD / Open Graph, where a
 * root-relative path (e.g. an uploaded /assets/uploads/logo.png) isn't accepted.
 */
function brand_asset_abs(string $settingKey, string $fallbackAsset): string
{
    $u = brand_asset($settingKey, $fallbackAsset);
    if (preg_match('#^(https?:)?//#i', $u)) {
        return $u; // already absolute or protocol-relative
    }
    return base_url(ltrim($u, '/')); // root-relative → prefix site base URL
}

/**
 * Public address of a story: /article/{slug}, or /live/{slug} for a live blog. Pass $type when the row is at hand;
 * without it the live blog slugs are looked up once per request (live_slugs()).
 */
/**
 * Alt text of a story thumbnail on a card, next to the story's headline link. The headline already names the link,
 * so repeating it as alt text only made screen readers and text extraction read every headline twice: the alt is
 * empty (decorative), unless the editor described the picture (Image alt text) with something the headline does
 * not already say.
 */
function card_image_alt(array $a): string
{
    $alt = trim((string) ($a['image_alt'] ?? ''));
    $title = trim((string) ($a['title'] ?? ''));
    return $alt !== '' && mb_strtolower($alt) !== mb_strtolower($title) ? $alt : '';
}

function article_url(string $slug, ?string $type = null): string
{
    $live = $type !== null ? $type === 'live_blog' : isset(live_slugs()[$slug]);
    return base_url(($live ? 'live/' : 'article/') . rawurlencode($slug));
}

/** /live/ (the Live Updates page) or /live/{slug}. */
function live_url(string $slug = ''): string
{
    return base_url('live/' . ($slug !== '' ? rawurlencode($slug) : ''));
}

/**
 * slug => true for every live blog (any status, so previews and admin links point to /live/ too). Cached for the
 * request; $reset after a story's type or slug changed. Slugs are unique across all stories, so /live/ and /article/
 * can never name two different stories.
 * @return array<string,true>
 */
function live_slugs(bool $reset = false): array
{
    static $slugs = null;
    if ($reset) {
        $slugs = null;
        return [];
    }
    if ($slugs === null) {
        try {
            $slugs = array_fill_keys(array_map('strval', array_column(App\Database::select("SELECT slug FROM articles WHERE type = 'live_blog'"), 'slug')), true);
        } catch (\Throwable) {
            $slugs = [];                                      // no database (error pages, installer)
        }
    }
    return $slugs;
}

function category_url(string $slug): string
{
    return base_url('category/' . rawurlencode($slug));
}

/** The URL if it is a plain http(s) link, else '' — for user-entered profile/social links. */
function safe_http_url(string $url): string
{
    $url = trim($url);
    return preg_match('#^https?://[^\s"\'<>]+$#i', $url) ? $url : '';
}

/**
 * The one way a profile picture becomes a URL (admin lists, author pages, bylines, author box, comments, structured
 * data). Accepts what the CMS stores: "/assets/uploads/…", "assets/uploads/…", this site's own absolute URL, or an
 * external https/http image URL. A local file must exist and be an image (jpg, jpeg, png, webp, gif, avif); anything else
 * — empty, missing, deleted, a script, a path outside the uploads — gives '', so the caller shows the person's default
 * avatar (their initial). It never falls back to another person's picture.
 */
function avatar_url(?string $stored): string
{
    $v = trim((string) $stored);
    if ($v === '') {
        return '';
    }
    $own = rtrim(base_url(), '/');
    if (stripos($v, $own . '/') === 0) {
        $v = substr($v, strlen($own));                          // this site's absolute URL → its path
    }
    if (preg_match('#^https?://#i', $v)) {
        return safe_http_url($v);                               // an external picture (e.g. an imported profile)
    }
    $path = ltrim((string) strtok($v, '?#'), '/');
    if (!str_starts_with($path, 'assets/uploads/') || str_contains($path, '..') || str_contains($path, "\0")
        || !preg_match('/\.(jpe?g|png|webp|gif|avif)$/i', $path)) {
        return '';
    }
    $file = APP_ROOT . '/' . $path;
    if (!is_file($file)) {
        return '';                                              // deleted or never uploaded: the default avatar
    }
    return base_url(implode('/', array_map('rawurlencode', explode('/', $path)))) . '?v=' . (int) @filemtime($file);
}

/**
 * A profile picture, or the default avatar: the person's initial on the brand colour. $size is the rendered size in px.
 * The alt text is empty by default (the name is next to it); pass $alt when the picture stands alone.
 */
function avatar_html(?string $stored, string $name, int $size = 40, string $class = 'avatar', string $alt = ''): string
{
    $url = avatar_url($stored);
    $s = max(16, $size);
    if ($url !== '') {
        return '<img class="' . e($class) . '" src="' . e($url) . '" alt="' . e($alt) . '" width="' . $s . '" height="' . $s . '" loading="lazy" decoding="async">';
    }
    $initial = mb_strtoupper(mb_substr(trim($name), 0, 1)) ?: '?';
    return '<span class="' . e($class) . ' avatar-initial" aria-hidden="' . ($alt === '' ? 'true' : 'false') . '"' . ($alt !== '' ? ' role="img" aria-label="' . e($alt) . '"' : '') . '>' . e($initial) . '</span>';
}

/** Public page of a tag, e.g. /tag/barish (the slug is made from the tag name). */
function tag_url(string $name): string
{
    return base_url('tag/' . rawurlencode(slugify($name)));
}

/**
 * Public address of an author from the account's login name (the key byline queries carry): /author/{slug}/.
 * '' when the account has no public profile (private, inactive, removed): show the name without a link.
 * One query per request for all accounts (App\Authors::info), so bylines cost nothing.
 */
function author_url(string $username): string
{
    $i = $username !== '' ? App\Authors::info($username) : null;
    return $i !== null && $i['public'] && $i['slug'] !== '' ? App\Authors::url($i['slug']) : '';
}

/**
 * Site icon set = Font Awesome Free 6 (solid + brands), rendered as inline SVG so the
 * public site needs no icon font download. Paths are copied from
 * @fortawesome/fontawesome-free 6.7.2 (icons CC BY 4.0, see assets/vendor/fontawesome/LICENSE.txt);
 * the admin panel uses the same library as a self-hosted webfont, so both share one icon family.
 * Size comes from CSS (.icon = 1em; .icon-sm/-md/-lg), colour from currentColor.
 *
 * Decorative by default (aria-hidden). Pass $label for a standalone meaningful icon.
 */
function icon(string $name, string $class = '', string $label = ''): string
{
    static $set = [
        'search' => ['0 0 512 512', 'M416 208c0 45.9-14.9 88.3-40 122.7L502.6 457.4c12.5 12.5 12.5 32.8 0 45.3s-32.8 12.5-45.3 0L330.7 376c-34.4 25.2-76.8 40-122.7 40C93.1 416 0 322.9 0 208S93.1 0 208 0S416 93.1 416 208zM208 352a144 144 0 1 0 0-288 144 144 0 1 0 0 288z'],
        'menu' => ['0 0 448 512', 'M0 96C0 78.3 14.3 64 32 64l384 0c17.7 0 32 14.3 32 32s-14.3 32-32 32L32 128C14.3 128 0 113.7 0 96zM0 256c0-17.7 14.3-32 32-32l384 0c17.7 0 32 14.3 32 32s-14.3 32-32 32L32 288c-17.7 0-32-14.3-32-32zM448 416c0 17.7-14.3 32-32 32L32 448c-17.7 0-32-14.3-32-32s14.3-32 32-32l384 0c17.7 0 32 14.3 32 32z'],
        'close' => ['0 0 384 512', 'M342.6 150.6c12.5-12.5 12.5-32.8 0-45.3s-32.8-12.5-45.3 0L192 210.7 86.6 105.4c-12.5-12.5-32.8-12.5-45.3 0s-12.5 32.8 0 45.3L146.7 256 41.4 361.4c-12.5 12.5-12.5 32.8 0 45.3s32.8 12.5 45.3 0L192 301.3 297.4 406.6c12.5 12.5 32.8 12.5 45.3 0s12.5-32.8 0-45.3L237.3 256 342.6 150.6z'],
        'chevron-right' => ['0 0 320 512', 'M310.6 233.4c12.5 12.5 12.5 32.8 0 45.3l-192 192c-12.5 12.5-32.8 12.5-45.3 0s-12.5-32.8 0-45.3L242.7 256 73.4 86.6c-12.5-12.5-12.5-32.8 0-45.3s32.8-12.5 45.3 0l192 192z'],
        'chevron-left' => ['0 0 320 512', 'M9.4 233.4c-12.5 12.5-12.5 32.8 0 45.3l192 192c12.5 12.5 32.8 12.5 45.3 0s12.5-32.8 0-45.3L77.3 256 246.6 86.6c12.5-12.5 12.5-32.8 0-45.3s-32.8-12.5-45.3 0l-192 192z'],
        'angles-left' => ['0 0 512 512', 'M41.4 233.4c-12.5 12.5-12.5 32.8 0 45.3l160 160c12.5 12.5 32.8 12.5 45.3 0s12.5-32.8 0-45.3L109.3 256 246.6 118.6c12.5-12.5 12.5-32.8 0-45.3s-32.8-12.5-45.3 0l-160 160zm352-160l-160 160c-12.5 12.5-12.5 32.8 0 45.3l160 160c12.5 12.5 32.8 12.5 45.3 0s12.5-32.8 0-45.3L301.3 256 438.6 118.6c12.5-12.5 12.5-32.8 0-45.3s-32.8-12.5-45.3 0z'],
        'angles-right' => ['0 0 512 512', 'M470.6 278.6c12.5-12.5 12.5-32.8 0-45.3l-160-160c-12.5-12.5-32.8-12.5-45.3 0s-12.5 32.8 0 45.3L402.7 256 265.4 393.4c-12.5 12.5-12.5 32.8 0 45.3s32.8 12.5 45.3 0l160-160zm-352 160l160-160c12.5-12.5 12.5-32.8 0-45.3l-160-160c-12.5-12.5-32.8-12.5-45.3 0s-12.5 32.8 0 45.3L210.7 256 73.4 393.4c-12.5 12.5-12.5 32.8 0 45.3s32.8 12.5 45.3 0z'],
        'user-pen' => ['0 0 640 512', 'M224 256A128 128 0 1 0 224 0a128 128 0 1 0 0 256zm-45.7 48C79.8 304 0 383.8 0 482.3C0 498.7 13.3 512 29.7 512l293.1 0c-3.1-8.8-3.7-18.4-1.4-27.8l15-60.1c2.8-11.3 8.6-21.5 16.8-29.7l40.3-40.3c-32.1-31-75.7-50.1-123.9-50.1l-91.4 0zm435.5-68.3c-15.6-15.6-40.9-15.6-56.6 0l-29.4 29.4 71 71 29.4-29.4c15.6-15.6 15.6-40.9 0-56.6l-14.4-14.4zM375.9 417c-4.1 4.1-7 9.2-8.4 14.9l-15 60.1c-1.4 5.5 .2 11.2 4.2 15.2s9.7 5.6 15.2 4.2l60.1-15c5.6-1.4 10.8-4.3 14.9-8.4L576.1 358.7l-71-71L375.9 417z'],
        'calendar-check' => ['0 0 448 512', 'M128 0c17.7 0 32 14.3 32 32l0 32 128 0 0-32c0-17.7 14.3-32 32-32s32 14.3 32 32l0 32 48 0c26.5 0 48 21.5 48 48l0 48L0 160l0-48C0 85.5 21.5 64 48 64l48 0 0-32c0-17.7 14.3-32 32-32zM0 192l448 0 0 272c0 26.5-21.5 48-48 48L48 512c-26.5 0-48-21.5-48-48L0 192zM329 305c9.4-9.4 9.4-24.6 0-33.9s-24.6-9.4-33.9 0l-95 95-47-47c-9.4-9.4-24.6-9.4-33.9 0s-9.4 24.6 0 33.9l64 64c9.4 9.4 24.6 9.4 33.9 0L329 305z'],
        'pen-to-square' => ['0 0 512 512', 'M471.6 21.7c-21.9-21.9-57.3-21.9-79.2 0L362.3 51.7l97.9 97.9 30.1-30.1c21.9-21.9 21.9-57.3 0-79.2L471.6 21.7zm-299.2 220c-6.1 6.1-10.8 13.6-13.5 21.9l-29.6 88.8c-2.9 8.6-.6 18.1 5.8 24.6s15.9 8.7 24.6 5.8l88.8-29.6c8.2-2.7 15.7-7.4 21.9-13.5L437.7 172.3 339.7 74.3 172.4 241.7zM96 64C43 64 0 107 0 160L0 416c0 53 43 96 96 96l256 0c53 0 96-43 96-96l0-96c0-17.7-14.3-32-32-32s-32 14.3-32 32l0 96c0 17.7-14.3 32-32 32L96 448c-17.7 0-32-14.3-32-32l0-256c0-17.7 14.3-32 32-32l96 0c17.7 0 32-14.3 32-32s-14.3-32-32-32L96 64z'],
        'location-dot' => ['0 0 384 512', 'M215.7 499.2C267 435 384 279.4 384 192C384 86 298 0 192 0S0 86 0 192c0 87.4 117 243 168.3 307.2c12.3 15.3 35.1 15.3 47.4 0zM192 128a64 64 0 1 1 0 128 64 64 0 1 1 0-128z'],
        'map-location-dot' => ['0 0 576 512', 'M408 120c0 54.6-73.1 151.9-105.2 192c-7.7 9.6-22 9.6-29.6 0C241.1 271.9 168 174.6 168 120C168 53.7 221.7 0 288 0s120 53.7 120 120zm8 80.4c3.5-6.9 6.7-13.8 9.6-20.6c.5-1.2 1-2.5 1.5-3.7l116-46.4C558.9 123.4 576 135 576 152l0 270.8c0 9.8-6 18.6-15.1 22.3L416 503l0-302.6zM137.6 138.3c2.4 14.1 7.2 28.3 12.8 41.5c2.9 6.8 6.1 13.7 9.6 20.6l0 251.4L32.9 502.7C17.1 509 0 497.4 0 480.4L0 209.6c0-9.8 6-18.6 15.1-22.3l122.6-49zM327.8 332c13.9-17.4 35.7-45.7 56.2-77l0 249.3L192 449.4 192 255c20.5 31.3 42.3 59.6 56.2 77c20.5 25.6 59.1 25.6 79.6 0zM288 152a40 40 0 1 0 0-80 40 40 0 1 0 0 80z'],
        'envelope' => ['0 0 512 512', 'M48 64C21.5 64 0 85.5 0 112c0 15.1 7.1 29.3 19.2 38.4L236.8 313.6c11.4 8.5 27 8.5 38.4 0L492.8 150.4c12.1-9.1 19.2-23.3 19.2-38.4c0-26.5-21.5-48-48-48L48 64zM0 176L0 384c0 35.3 28.7 64 64 64l384 0c35.3 0 64-28.7 64-64l0-208L294.4 339.2c-22.8 17.1-54 17.1-76.8 0L0 176z'],
        'arrow-up-right-from-square' => ['0 0 512 512', 'M320 0c-17.7 0-32 14.3-32 32s14.3 32 32 32l82.7 0L201.4 265.4c-12.5 12.5-12.5 32.8 0 45.3s32.8 12.5 45.3 0L448 109.3l0 82.7c0 17.7 14.3 32 32 32s32-14.3 32-32l0-160c0-17.7-14.3-32-32-32L320 0zM80 32C35.8 32 0 67.8 0 112L0 432c0 44.2 35.8 80 80 80l320 0c44.2 0 80-35.8 80-80l0-112c0-17.7-14.3-32-32-32s-32 14.3-32 32l0 112c0 8.8-7.2 16-16 16L80 448c-8.8 0-16-7.2-16-16l0-320c0-8.8 7.2-16 16-16l112 0c17.7 0 32-14.3 32-32s-14.3-32-32-32L80 32z'],
        'id-card' => ['0 0 576 512', 'M0 96l576 0c0-35.3-28.7-64-64-64L64 32C28.7 32 0 60.7 0 96zm0 32L0 416c0 35.3 28.7 64 64 64l448 0c35.3 0 64-28.7 64-64l0-288L0 128zM64 405.3c0-29.5 23.9-53.3 53.3-53.3l117.3 0c29.5 0 53.3 23.9 53.3 53.3c0 5.9-4.8 10.7-10.7 10.7L74.7 416c-5.9 0-10.7-4.8-10.7-10.7zM176 192a64 64 0 1 1 0 128 64 64 0 1 1 0-128zm176 16c0-8.8 7.2-16 16-16l128 0c8.8 0 16 7.2 16 16s-7.2 16-16 16l-128 0c-8.8 0-16-7.2-16-16zm0 64c0-8.8 7.2-16 16-16l128 0c8.8 0 16 7.2 16 16s-7.2 16-16 16l-128 0c-8.8 0-16-7.2-16-16zm0 64c0-8.8 7.2-16 16-16l128 0c8.8 0 16 7.2 16 16s-7.2 16-16 16l-128 0c-8.8 0-16-7.2-16-16z'],
        'heart-o' => ['0 0 512 512', 'M225.8 468.2l-2.5-2.3L48.1 303.2C17.4 274.7 0 234.7 0 192.8l0-3.3c0-70.4 50-130.8 119.2-144C158.6 37.9 198.9 47 231 69.6c9 6.4 17.4 13.8 25 22.3c4.2-4.8 8.7-9.2 13.5-13.3c3.7-3.2 7.5-6.2 11.5-9c0 0 0 0 0 0C313.1 47 353.4 37.9 392.8 45.4C462 58.6 512 119.1 512 189.5l0 3.3c0 41.9-17.4 81.9-48.1 110.4L288.7 465.9l-2.5 2.3c-8.2 7.6-19 11.9-30.2 11.9s-22-4.2-30.2-11.9zM239.1 145c-.4-.3-.7-.7-1-1.1l-17.8-20-.1-.1s0 0 0 0c-23.1-25.9-58-37.7-92-31.2C81.6 101.5 48 142.1 48 189.5l0 3.3c0 28.5 11.9 55.8 32.8 75.2L256 430.7 431.2 268c20.9-19.4 32.8-46.7 32.8-75.2l0-3.3c0-47.3-33.6-88-80.1-96.9c-34-6.5-69 5.4-92 31.2c0 0 0 0-.1 .1s0 0-.1 .1l-17.8 20c-.3 .4-.7 .7-1 1.1c-4.5 4.5-10.6 7-16.9 7s-12.4-2.5-16.9-7z'],
        'reply' => ['0 0 512 512', 'M205 34.8c11.5 5.1 19 16.6 19 29.2l0 64 112 0c97.2 0 176 78.8 176 176c0 113.3-81.5 163.9-100.2 174.1c-2.5 1.4-5.3 1.9-8.1 1.9c-10.9 0-19.7-8.9-19.7-19.7c0-7.5 4.3-14.4 9.8-19.5c9.4-8.8 22.2-26.4 22.2-56.7c0-53-43-96-96-96l-96 0 0 64c0 12.6-7.4 24.1-19 29.2s-25 3-34.4-5.4l-160-144C3.9 225.7 0 217.1 0 208s3.9-17.7 10.6-23.8l160-144c9.4-8.5 22.9-10.6 34.4-5.4z'],
        'flag' => ['0 0 448 512', 'M64 32C64 14.3 49.7 0 32 0S0 14.3 0 32L0 64 0 368 0 480c0 17.7 14.3 32 32 32s32-14.3 32-32l0-128 64.3-16.1c41.1-10.3 84.6-5.5 122.5 13.4c44.2 22.1 95.5 24.8 141.7 7.4l34.7-13c12.5-4.7 20.8-16.6 20.8-30l0-247.7c0-23-24.2-38-44.8-27.7l-9.6 4.8c-46.3 23.2-100.8 23.2-147.1 0c-35.1-17.6-75.4-22-113.5-12.5L64 48l0-16z'],
        'ellipsis' => ['0 0 448 512', 'M8 256a56 56 0 1 1 112 0A56 56 0 1 1 8 256zm160 0a56 56 0 1 1 112 0 56 56 0 1 1 -112 0zm216-56a56 56 0 1 1 0 112 56 56 0 1 1 0-112z'],
        'pen' => ['0 0 512 512', 'M362.7 19.3L314.3 67.7 444.3 197.7l48.4-48.4c25-25 25-65.5 0-90.5L453.3 19.3c-25-25-65.5-25-90.5 0zm-71 71L58.6 323.5c-10.4 10.4-18 23.3-22.2 37.4L1 481.2C-1.5 489.7 .8 498.8 7 505s15.3 8.5 23.7 6.1l120.3-35.4c14.1-4.2 27-11.8 37.4-22.2L421.7 220.3 291.7 90.3z'],
        'trash' => ['0 0 448 512', 'M135.2 17.7L128 32 32 32C14.3 32 0 46.3 0 64S14.3 96 32 96l384 0c17.7 0 32-14.3 32-32s-14.3-32-32-32l-96 0-7.2-14.3C307.4 6.8 296.3 0 284.2 0L163.8 0c-12.1 0-23.2 6.8-28.6 17.7zM416 128L32 128 53.2 467c1.6 25.3 22.6 45 47.9 45l245.8 0c25.3 0 46.3-19.7 47.9-45L416 128z'],
        'paper-plane' => ['0 0 512 512', 'M498.1 5.6c10.1 7 15.4 19.1 13.5 31.2l-64 416c-1.5 9.7-7.4 18.2-16 23s-18.9 5.4-28 1.6L284 427.7l-68.5 74.1c-8.9 9.7-22.9 12.9-35.2 8.1S160 493.2 160 480l0-83.6c0-4 1.5-7.8 4.2-10.8L331.8 202.8c5.8-6.3 5.6-16-.4-22s-15.7-6.4-22-.7L106 360.8 17.7 316.6C7.1 311.3 .3 300.7 0 288.9s5.9-22.8 16.1-28.7l448-256c10.7-6.1 23.9-5.5 34 1.4z'],
        'link' => ['0 0 640 512', 'M579.8 267.7c56.5-56.5 56.5-148 0-204.5c-50-50-128.8-56.5-186.3-15.4l-1.6 1.1c-14.4 10.3-17.7 30.3-7.4 44.6s30.3 17.7 44.6 7.4l1.6-1.1c32.1-22.9 76-19.3 103.8 8.6c31.5 31.5 31.5 82.5 0 114L422.3 334.8c-31.5 31.5-82.5 31.5-114 0c-27.9-27.9-31.5-71.8-8.6-103.8l1.1-1.6c10.3-14.4 6.9-34.4-7.4-44.6s-34.4-6.9-44.6 7.4l-1.1 1.6C206.5 251.2 213 330 263 380c56.5 56.5 148 56.5 204.5 0L579.8 267.7zM60.2 244.3c-56.5 56.5-56.5 148 0 204.5c50 50 128.8 56.5 186.3 15.4l1.6-1.1c14.4-10.3 17.7-30.3 7.4-44.6s-30.3-17.7-44.6-7.4l-1.6 1.1c-32.1 22.9-76 19.3-103.8-8.6C74 372 74 321 105.5 289.5L217.7 177.2c31.5-31.5 82.5-31.5 114 0c27.9 27.9 31.5 71.8 8.6 103.9l-1.1 1.6c-10.3 14.4-6.9 34.4 7.4 44.6s34.4 6.9 44.6-7.4l1.1-1.6C433.5 260.8 427 182 377 132c-56.5-56.5-148-56.5-204.5 0L60.2 244.3z'],
        'spinner' => ['0 0 512 512', 'M222.7 32.1c5 16.9-4.6 34.8-21.5 39.8C121.8 95.6 64 169.1 64 256c0 106 86 192 192 192s192-86 192-192c0-86.9-57.8-160.4-137.1-184.1c-16.9-5-26.6-22.9-21.5-39.8s22.9-26.6 39.8-21.5C434.9 42.1 512 140 512 256c0 141.4-114.6 256-256 256S0 397.4 0 256C0 140 77.1 42.1 182.9 10.6c16.9-5 34.8 4.6 39.8 21.5z'],
        'comments' => ['0 0 640 512', 'M208 352c114.9 0 208-78.8 208-176S322.9 0 208 0S0 78.8 0 176c0 38.6 14.7 74.3 39.6 103.4c-3.5 9.4-8.7 17.7-14.2 24.7c-4.8 6.2-9.7 11-13.3 14.3c-1.8 1.6-3.3 2.9-4.3 3.7c-.5 .4-.9 .7-1.1 .8l-.2 .2s0 0 0 0s0 0 0 0C1 327.2-1.4 334.4 .8 340.9S9.1 352 16 352c21.8 0 43.8-5.6 62.1-12.5c9.2-3.5 17.8-7.4 25.2-11.4C134.1 343.3 169.8 352 208 352zM448 176c0 112.3-99.1 196.9-216.5 207C255.8 457.4 336.4 512 432 512c38.2 0 73.9-8.7 104.7-23.9c7.5 4 16 7.9 25.2 11.4c18.3 6.9 40.3 12.5 62.1 12.5c6.9 0 13.1-4.5 15.2-11.1c2.1-6.6-.2-13.8-5.8-17.9c0 0 0 0 0 0s0 0 0 0l-.2-.2c-.2-.2-.6-.4-1.1-.8c-1-.8-2.5-2-4.3-3.7c-3.6-3.3-8.5-8.1-13.3-14.3c-5.5-7-10.7-15.4-14.2-24.7c24.9-29 39.6-64.7 39.6-103.4c0-92.8-84.9-168.9-192.6-175.5c.4 5.1 .6 10.3 .6 15.5z'],
        'heart-solid' => ['0 0 512 512', 'M47.6 300.4L228.3 469.1c7.5 7 17.4 10.9 27.7 10.9s20.2-3.9 27.7-10.9L464.4 300.4c30.4-28.3 47.6-68 47.6-109.5v-5.8c0-69.9-50.5-129.5-119.4-141C347 36.5 300.6 51.4 268 84L256 96 244 84c-32.6-32.6-79-47.5-124.6-39.9C50.5 55.6 0 115.2 0 185.1v5.8c0 41.5 17.2 81.2 47.6 109.5z'],
        'triangle-exclamation' => ['0 0 512 512', 'M256 32c14.2 0 27.3 7.5 34.5 19.8l216 368c7.3 12.4 7.3 27.7 .2 40.1S486.3 480 472 480L40 480c-14.3 0-27.6-7.7-34.7-20.1s-7-27.8 .2-40.1l216-368C228.7 39.5 241.8 32 256 32zm0 128c-13.3 0-24 10.7-24 24l0 112c0 13.3 10.7 24 24 24s24-10.7 24-24l0-112c0-13.3-10.7-24-24-24zm32 224a32 32 0 1 0 -64 0 32 32 0 1 0 64 0z'],
        'lock' => ['0 0 448 512', 'M144 144l0 48 160 0 0-48c0-44.2-35.8-80-80-80s-80 35.8-80 80zM80 192l0-48C80 64.5 144.5 0 224 0s144 64.5 144 144l0 48 16 0c35.3 0 64 28.7 64 64l0 192c0 35.3-28.7 64-64 64L64 512c-35.3 0-64-28.7-64-64L0 256c0-35.3 28.7-64 64-64l16 0z'],
        'ban' => ['0 0 512 512', 'M367.2 412.5L99.5 144.8C77.1 176.1 64 214.5 64 256c0 106 86 192 192 192c41.5 0 79.9-13.1 111.2-35.5zm45.3-45.3C434.9 335.9 448 297.5 448 256c0-106-86-192-192-192c-41.5 0-79.9 13.1-111.2 35.5L412.5 367.2zM0 256a256 256 0 1 1 512 0A256 256 0 1 1 0 256z'],
        'file-circle-question' => ['0 0 576 512', 'M0 64C0 28.7 28.7 0 64 0L224 0l0 128c0 17.7 14.3 32 32 32l128 0 0 38.6C310.1 219.5 256 287.4 256 368c0 59.1 29.1 111.3 73.7 143.3c-3.2 .5-6.4 .7-9.7 .7L64 512c-35.3 0-64-28.7-64-64L0 64zm384 64l-128 0L256 0 384 128zm48 96a144 144 0 1 1 0 288 144 144 0 1 1 0-288zm0 240a24 24 0 1 0 0-48 24 24 0 1 0 0 48zM368 321.6l0 6.4c0 8.8 7.2 16 16 16s16-7.2 16-16l0-6.4c0-5.3 4.3-9.6 9.6-9.6l40.5 0c7.7 0 13.9 6.2 13.9 13.9c0 5.2-2.9 9.9-7.4 12.3l-32 16.8c-5.3 2.8-8.6 8.2-8.6 14.2l0 14.8c0 8.8 7.2 16 16 16s16-7.2 16-16l0-5.1 23.5-12.3c15.1-7.9 24.5-23.6 24.5-40.6c0-25.4-20.6-45.9-45.9-45.9l-40.5 0c-23 0-41.6 18.6-41.6 41.6z'],
        'hand' => ['0 0 512 512', 'M288 32c0-17.7-14.3-32-32-32s-32 14.3-32 32l0 208c0 8.8-7.2 16-16 16s-16-7.2-16-16l0-176c0-17.7-14.3-32-32-32s-32 14.3-32 32l0 272c0 1.5 0 3.1 .1 4.6L67.6 283c-16-15.2-41.3-14.6-56.6 1.4s-14.6 41.3 1.4 56.6L124.8 448c43.1 41.1 100.4 64 160 64l19.2 0c97.2 0 176-78.8 176-176l0-208c0-17.7-14.3-32-32-32s-32 14.3-32 32l0 112c0 8.8-7.2 16-16 16s-16-7.2-16-16l0-176c0-17.7-14.3-32-32-32s-32 14.3-32 32l0 176c0 8.8-7.2 16-16 16s-16-7.2-16-16l0-208z'],
        'hourglass-half' => ['0 0 384 512', 'M32 0C14.3 0 0 14.3 0 32S14.3 64 32 64l0 11c0 42.4 16.9 83.1 46.9 113.1L146.7 256 78.9 323.9C48.9 353.9 32 394.6 32 437l0 11c-17.7 0-32 14.3-32 32s14.3 32 32 32l32 0 256 0 32 0c17.7 0 32-14.3 32-32s-14.3-32-32-32l0-11c0-42.4-16.9-83.1-46.9-113.1L237.3 256l67.9-67.9c30-30 46.9-70.7 46.9-113.1l0-11c17.7 0 32-14.3 32-32s-14.3-32-32-32L320 0 64 0 32 0zM96 75l0-11 192 0 0 11c0 19-5.6 37.4-16 53L112 128c-10.3-15.6-16-34-16-53zm16 309c3.5-5.3 7.6-10.3 12.1-14.9L192 301.3l67.9 67.9c4.6 4.6 8.6 9.6 12.1 14.9L112 384z'],
        'box-archive' => ['0 0 512 512', 'M32 32l448 0c17.7 0 32 14.3 32 32l0 32c0 17.7-14.3 32-32 32L32 128C14.3 128 0 113.7 0 96L0 64C0 46.3 14.3 32 32 32zm0 128l448 0 0 256c0 35.3-28.7 64-64 64L96 480c-35.3 0-64-28.7-64-64l0-256zm128 80c0 8.8 7.2 16 16 16l160 0c8.8 0 16-7.2 16-16s-7.2-16-16-16l-160 0c-8.8 0-16 7.2-16 16z'],
        'weight-hanging' => ['0 0 512 512', 'M224 96a32 32 0 1 1 64 0 32 32 0 1 1 -64 0zm122.5 32c3.5-10 5.5-20.8 5.5-32c0-53-43-96-96-96s-96 43-96 96c0 11.2 1.9 22 5.5 32L120 128c-22 0-41.2 15-46.6 36.4l-72 288c-3.6 14.3-.4 29.5 8.7 41.2S33.2 512 48 512l416 0c14.8 0 28.7-6.8 37.8-18.5s12.3-26.8 8.7-41.2l-72-288C433.2 143 414 128 392 128l-45.5 0z'],
        'link-slash' => ['0 0 640 512', 'M38.8 5.1C28.4-3.1 13.3-1.2 5.1 9.2S-1.2 34.7 9.2 42.9l592 464c10.4 8.2 25.5 6.3 33.7-4.1s6.3-25.5-4.1-33.7L489.3 358.2l90.5-90.5c56.5-56.5 56.5-148 0-204.5c-50-50-128.8-56.5-186.3-15.4l-1.6 1.1c-14.4 10.3-17.7 30.3-7.4 44.6s30.3 17.7 44.6 7.4l1.6-1.1c32.1-22.9 76-19.3 103.8 8.6c31.5 31.5 31.5 82.5 0 114l-96 96-31.9-25C430.9 239.6 420.1 175.1 377 132c-52.2-52.3-134.5-56.2-191.3-11.7L38.8 5.1zM239 162c30.1-14.9 67.7-9.9 92.8 15.3c20 20 27.5 48.3 21.7 74.5L239 162zM406.6 416.4L220.9 270c-2.1 39.8 12.2 80.1 42.2 110c38.9 38.9 94.4 51 143.6 36.3zm-290-228.5L60.2 244.3c-56.5 56.5-56.5 148 0 204.5c50 50 128.8 56.5 186.3 15.4l1.6-1.1c14.4-10.3 17.7-30.3 7.4-44.6s-30.3-17.7-44.6-7.4l-1.6 1.1c-32.1 22.9-76 19.3-103.8-8.6C74 372 74 321 105.5 289.5l61.8-61.8-50.6-39.9z'],
        'file-circle-xmark' => ['0 0 576 512', 'M0 64C0 28.7 28.7 0 64 0L224 0l0 128c0 17.7 14.3 32 32 32l128 0 0 38.6C310.1 219.5 256 287.4 256 368c0 59.1 29.1 111.3 73.7 143.3c-3.2 .5-6.4 .7-9.7 .7L64 512c-35.3 0-64-28.7-64-64L0 64zm384 64l-128 0L256 0 384 128zm48 96a144 144 0 1 1 0 288 144 144 0 1 1 0-288zm59.3 107.3c6.2-6.2 6.2-16.4 0-22.6s-16.4-6.2-22.6 0L432 345.4l-36.7-36.7c-6.2-6.2-16.4-6.2-22.6 0s-6.2 16.4 0 22.6L409.4 368l-36.7 36.7c-6.2 6.2-6.2 16.4 0 22.6s16.4 6.2 22.6 0L432 390.6l36.7 36.7c6.2 6.2 16.4 6.2 22.6 0s6.2-16.4 0-22.6L454.6 368l36.7-36.7z'],
        'circle-exclamation' => ['0 0 512 512', 'M256 512A256 256 0 1 0 256 0a256 256 0 1 0 0 512zm0-384c13.3 0 24 10.7 24 24l0 112c0 13.3-10.7 24-24 24s-24-10.7-24-24l0-112c0-13.3 10.7-24 24-24zM224 352a32 32 0 1 1 64 0 32 32 0 1 1 -64 0z'],
        'gauge-high' => ['0 0 512 512', 'M0 256a256 256 0 1 1 512 0A256 256 0 1 1 0 256zM288 96a32 32 0 1 0 -64 0 32 32 0 1 0 64 0zM256 416c35.3 0 64-28.7 64-64c0-17.4-6.9-33.1-18.1-44.6L366 161.7c5.3-12.1-.2-26.3-12.3-31.6s-26.3 .2-31.6 12.3L257.9 288c-.6 0-1.3 0-1.9 0c-35.3 0-64 28.7-64 64s28.7 64 64 64zM176 144a32 32 0 1 0 -64 0 32 32 0 1 0 64 0zM96 288a32 32 0 1 0 0-64 32 32 0 1 0 0 64zm352-32a32 32 0 1 0 -64 0 32 32 0 1 0 64 0z'],
        'server' => ['0 0 512 512', 'M64 32C28.7 32 0 60.7 0 96l0 64c0 35.3 28.7 64 64 64l384 0c35.3 0 64-28.7 64-64l0-64c0-35.3-28.7-64-64-64L64 32zm280 72a24 24 0 1 1 0 48 24 24 0 1 1 0-48zm48 24a24 24 0 1 1 48 0 24 24 0 1 1 -48 0zM64 288c-35.3 0-64 28.7-64 64l0 64c0 35.3 28.7 64 64 64l384 0c35.3 0 64-28.7 64-64l0-64c0-35.3-28.7-64-64-64L64 288zm280 72a24 24 0 1 1 0 48 24 24 0 1 1 0-48zm56 24a24 24 0 1 1 48 0 24 24 0 1 1 -48 0z'],
        'wrench' => ['0 0 512 512', 'M352 320c88.4 0 160-71.6 160-160c0-15.3-2.2-30.1-6.2-44.2c-3.1-10.8-16.4-13.2-24.3-5.3l-76.8 76.8c-3 3-7.1 4.7-11.3 4.7L336 192c-8.8 0-16-7.2-16-16l0-57.4c0-4.2 1.7-8.3 4.7-11.3l76.8-76.8c7.9-7.9 5.4-21.2-5.3-24.3C382.1 2.2 367.3 0 352 0C263.6 0 192 71.6 192 160c0 19.1 3.4 37.5 9.5 54.5L19.9 396.1C7.2 408.8 0 426.1 0 444.1C0 481.6 30.4 512 67.9 512c18 0 35.3-7.2 48-19.9L297.5 310.5c17 6.2 35.4 9.5 54.5 9.5zM80 408a24 24 0 1 1 0 48 24 24 0 1 1 0-48z'],
        'plug-circle-xmark' => ['0 0 576 512', 'M96 0C78.3 0 64 14.3 64 32l0 96 64 0 0-96c0-17.7-14.3-32-32-32zM288 0c-17.7 0-32 14.3-32 32l0 96 64 0 0-96c0-17.7-14.3-32-32-32zM32 160c-17.7 0-32 14.3-32 32s14.3 32 32 32l0 32c0 77.4 55 142 128 156.8l0 67.2c0 17.7 14.3 32 32 32s32-14.3 32-32l0-67.2c12.3-2.5 24.1-6.4 35.1-11.5c-2.1-10.8-3.1-21.9-3.1-33.3c0-80.3 53.8-148 127.3-169.2c.5-2.2 .7-4.5 .7-6.8c0-17.7-14.3-32-32-32L32 160zM432 512a144 144 0 1 0 0-288 144 144 0 1 0 0 288zm59.3-180.7L454.6 368l36.7 36.7c6.2 6.2 6.2 16.4 0 22.6s-16.4 6.2-22.6 0L432 390.6l-36.7 36.7c-6.2 6.2-16.4 6.2-22.6 0s-6.2-16.4 0-22.6L409.4 368l-36.7-36.7c-6.2-6.2-6.2-16.4 0-22.6s16.4-6.2 22.6 0L432 345.4l36.7-36.7c6.2-6.2 16.4-6.2 22.6 0s6.2 16.4 0 22.6z'],
        'screwdriver-wrench' => ['0 0 512 512', 'M78.6 5C69.1-2.4 55.6-1.5 47 7L7 47c-8.5 8.5-9.4 22-2.1 31.6l80 104c4.5 5.9 11.6 9.4 19 9.4l54.1 0 109 109c-14.7 29-10 65.4 14.3 89.6l112 112c12.5 12.5 32.8 12.5 45.3 0l64-64c12.5-12.5 12.5-32.8 0-45.3l-112-112c-24.2-24.2-60.6-29-89.6-14.3l-109-109 0-54.1c0-7.5-3.5-14.5-9.4-19L78.6 5zM19.9 396.1C7.2 408.8 0 426.1 0 444.1C0 481.6 30.4 512 67.9 512c18 0 35.3-7.2 48-19.9L233.7 374.3c-7.8-20.9-9-43.6-3.6-65.1l-61.7-61.7L19.9 396.1zM512 144c0-10.5-1.1-20.7-3.2-30.5c-2.4-11.2-16.1-14.1-24.2-6l-63.9 63.9c-3 3-7.1 4.7-11.3 4.7L352 176c-8.8 0-16-7.2-16-16l0-57.4c0-4.2 1.7-8.3 4.7-11.3l63.9-63.9c8.1-8.1 5.2-21.8-6-24.2C388.7 1.1 378.5 0 368 0C288.5 0 224 64.5 224 144l0 .8 85.3 85.3c36-9.1 75.8 .5 104 28.7L429 274.5c49-23 83-72.8 83-130.5zM56 432a24 24 0 1 1 48 0 24 24 0 1 1 -48 0z'],
        'hourglass-end' => ['0 0 384 512', 'M32 0C14.3 0 0 14.3 0 32S14.3 64 32 64l0 11c0 42.4 16.9 83.1 46.9 113.1L146.7 256 78.9 323.9C48.9 353.9 32 394.6 32 437l0 11c-17.7 0-32 14.3-32 32s14.3 32 32 32l32 0 256 0 32 0c17.7 0 32-14.3 32-32s-14.3-32-32-32l0-11c0-42.4-16.9-83.1-46.9-113.1L237.3 256l67.9-67.9c30-30 46.9-70.7 46.9-113.1l0-11c17.7 0 32-14.3 32-32s-14.3-32-32-32L320 0 64 0 32 0zM96 75l0-11 192 0 0 11c0 25.5-10.1 49.9-28.1 67.9L192 210.7l-67.9-67.9C106.1 124.9 96 100.4 96 75z'],
        'tower-broadcast' => ['0 0 576 512', 'M80.3 44C69.8 69.9 64 98.2 64 128s5.8 58.1 16.3 84c6.6 16.4-1.3 35-17.7 41.7s-35-1.3-41.7-17.7C7.4 202.6 0 166.1 0 128S7.4 53.4 20.9 20C27.6 3.6 46.2-4.3 62.6 2.3S86.9 27.6 80.3 44zM555.1 20C568.6 53.4 576 89.9 576 128s-7.4 74.6-20.9 108c-6.6 16.4-25.3 24.3-41.7 17.7S489.1 228.4 495.7 212c10.5-25.9 16.3-54.2 16.3-84s-5.8-58.1-16.3-84C489.1 27.6 497 9 513.4 2.3s35 1.3 41.7 17.7zM352 128c0 23.7-12.9 44.4-32 55.4L320 480c0 17.7-14.3 32-32 32s-32-14.3-32-32l0-296.6c-19.1-11.1-32-31.7-32-55.4c0-35.3 28.7-64 64-64s64 28.7 64 64zM170.6 76.8C163.8 92.4 160 109.7 160 128s3.8 35.6 10.6 51.2c7.1 16.2-.3 35.1-16.5 42.1s-35.1-.3-42.1-16.5c-10.3-23.6-16-49.6-16-76.8s5.7-53.2 16-76.8c7.1-16.2 25.9-23.6 42.1-16.5s23.6 25.9 16.5 42.1zM464 51.2c10.3 23.6 16 49.6 16 76.8s-5.7 53.2-16 76.8c-7.1 16.2-25.9 23.6-42.1 16.5s-23.6-25.9-16.5-42.1c6.8-15.6 10.6-32.9 10.6-51.2s-3.8-35.6-10.6-51.2c-7.1-16.2 .3-35.1 16.5-42.1s35.1 .3 42.1 16.5z'],
        'circle' => ['0 0 512 512', 'M256 512A256 256 0 1 0 256 0a256 256 0 1 0 0 512z'],
        'thumbtack' => ['0 0 384 512', 'M32 32C32 14.3 46.3 0 64 0L320 0c17.7 0 32 14.3 32 32s-14.3 32-32 32l-29.5 0 11.4 148.2c36.7 19.9 65.7 53.2 79.5 94.7l1 3c3.3 9.8 1.6 20.5-4.4 28.8s-15.7 13.3-26 13.3L32 352c-10.3 0-19.9-4.9-26-13.3s-7.7-19.1-4.4-28.8l1-3c13.8-41.5 42.8-74.8 79.5-94.7L93.5 64 64 64C46.3 64 32 49.7 32 32zM160 384l64 0 0 96c0 17.7-14.3 32-32 32s-32-14.3-32-32l0-96z'],
        'bolt' => ['0 0 448 512', 'M349.4 44.6c5.9-13.7 1.5-29.7-10.6-38.5s-28.6-8-39.9 1.8l-256 224c-10 8.8-13.6 22.9-8.9 35.3S50.7 288 64 288l111.5 0L98.6 467.4c-5.9 13.7-1.5 29.7 10.6 38.5s28.6 8 39.9-1.8l256-224c10-8.8 13.6-22.9 8.9-35.3s-16.6-20.7-30-20.7l-111.5 0L349.4 44.6z'],
        'chevron-down' => ['0 0 512 512', 'M233.4 406.6c12.5 12.5 32.8 12.5 45.3 0l192-192c12.5-12.5 12.5-32.8 0-45.3s-32.8-12.5-45.3 0L256 338.7 86.6 169.4c-12.5-12.5-32.8-12.5-45.3 0s-12.5 32.8 0 45.3l192 192z'],
        'chevron-up' => ['0 0 512 512', 'M233.4 105.4c12.5-12.5 32.8-12.5 45.3 0l192 192c12.5 12.5 12.5 32.8 0 45.3s-32.8 12.5-45.3 0L256 173.3 86.6 342.6c-12.5 12.5-32.8 12.5-45.3 0s-12.5-32.8 0-45.3l192-192z'],
        'arrow-right' => ['0 0 448 512', 'M438.6 278.6c12.5-12.5 12.5-32.8 0-45.3l-160-160c-12.5-12.5-32.8-12.5-45.3 0s-12.5 32.8 0 45.3L338.8 224 32 224c-17.7 0-32 14.3-32 32s14.3 32 32 32l306.7 0L233.4 393.4c-12.5 12.5-12.5 32.8 0 45.3s32.8 12.5 45.3 0l160-160z'],
        'arrow-left' => ['0 0 448 512', 'M9.4 233.4c-12.5 12.5-12.5 32.8 0 45.3l160 160c12.5 12.5 32.8 12.5 45.3 0s12.5-32.8 0-45.3L109.2 288 416 288c17.7 0 32-14.3 32-32s-14.3-32-32-32l-306.7 0L214.6 118.6c12.5-12.5 12.5-32.8 0-45.3s-32.8-12.5-45.3 0l-160 160z'],
        'arrow-up' => ['0 0 384 512', 'M214.6 41.4c-12.5-12.5-32.8-12.5-45.3 0l-160 160c-12.5 12.5-12.5 32.8 0 45.3s32.8 12.5 45.3 0L160 141.2 160 448c0 17.7 14.3 32 32 32s32-14.3 32-32l0-306.7L329.4 246.6c12.5 12.5 32.8 12.5 45.3 0s12.5-32.8 0-45.3l-160-160z'],
        'home' => ['0 0 576 512', 'M575.8 255.5c0 18-15 32.1-32 32.1l-32 0 .7 160.2c0 2.7-.2 5.4-.5 8.1l0 16.2c0 22.1-17.9 40-40 40l-16 0c-1.1 0-2.2 0-3.3-.1c-1.4 .1-2.8 .1-4.2 .1L416 512l-24 0c-22.1 0-40-17.9-40-40l0-24 0-64c0-17.7-14.3-32-32-32l-64 0c-17.7 0-32 14.3-32 32l0 64 0 24c0 22.1-17.9 40-40 40l-24 0-31.9 0c-1.5 0-3-.1-4.5-.2c-1.2 .1-2.4 .2-3.6 .2l-16 0c-22.1 0-40-17.9-40-40l0-112c0-.9 0-1.9 .1-2.8l0-69.7-32 0c-18 0-32-14-32-32.1c0-9 3-17 10-24L266.4 8c7-7 15-8 22-8s15 2 21 7L564.8 231.5c8 7 12 15 11 24z'],
        'info' => ['0 0 512 512', 'M256 512A256 256 0 1 0 256 0a256 256 0 1 0 0 512zM216 336l24 0 0-64-24 0c-13.3 0-24-10.7-24-24s10.7-24 24-24l48 0c13.3 0 24 10.7 24 24l0 88 8 0c13.3 0 24 10.7 24 24s-10.7 24-24 24l-80 0c-13.3 0-24-10.7-24-24s10.7-24 24-24zm40-208a32 32 0 1 1 0 64 32 32 0 1 1 0-64z'],
        'stories' => ['0 0 384 512', 'M16 64C16 28.7 44.7 0 80 0L304 0c35.3 0 64 28.7 64 64l0 384c0 35.3-28.7 64-64 64L80 512c-35.3 0-64-28.7-64-64L16 64zM144 448c0 8.8 7.2 16 16 16l64 0c8.8 0 16-7.2 16-16s-7.2-16-16-16l-64 0c-8.8 0-16 7.2-16 16zM304 64L80 64l0 320 224 0 0-320z'],
        'phone' => ['0 0 512 512', 'M164.9 24.6c-7.7-18.6-28-28.5-47.4-23.2l-88 24C12.1 30.2 0 46 0 64C0 311.4 200.6 512 448 512c18 0 33.8-12.1 38.6-29.5l24-88c5.3-19.4-4.6-39.7-23.2-47.4l-96-40c-16.3-6.8-35.2-2.1-46.3 11.6L304.7 368C234.3 334.7 177.3 277.7 144 207.3L193.3 167c13.7-11.2 18.4-30 11.6-46.3l-40-96z'],
        'mail' => ['0 0 512 512', 'M48 64C21.5 64 0 85.5 0 112c0 15.1 7.1 29.3 19.2 38.4L236.8 313.6c11.4 8.5 27 8.5 38.4 0L492.8 150.4c12.1-9.1 19.2-23.3 19.2-38.4c0-26.5-21.5-48-48-48L48 64zM0 176L0 384c0 35.3 28.7 64 64 64l384 0c35.3 0 64-28.7 64-64l0-208L294.4 339.2c-22.8 17.1-54 17.1-76.8 0L0 176z'],
        'copy' => ['0 0 448 512', 'M208 0L332.1 0c12.7 0 24.9 5.1 33.9 14.1l67.9 67.9c9 9 14.1 21.2 14.1 33.9L448 336c0 26.5-21.5 48-48 48l-192 0c-26.5 0-48-21.5-48-48l0-288c0-26.5 21.5-48 48-48zM48 128l80 0 0 64-64 0 0 256 192 0 0-32 64 0 0 48c0 26.5-21.5 48-48 48L48 512c-26.5 0-48-21.5-48-48L0 176c0-26.5 21.5-48 48-48z'],
        'share' => ['0 0 448 512', 'M352 224c53 0 96-43 96-96s-43-96-96-96s-96 43-96 96c0 4 .2 8 .7 11.9l-94.1 47C145.4 170.2 121.9 160 96 160c-53 0-96 43-96 96s43 96 96 96c25.9 0 49.4-10.2 66.6-26.9l94.1 47c-.5 3.9-.7 7.8-.7 11.9c0 53 43 96 96 96s96-43 96-96s-43-96-96-96c-25.9 0-49.4 10.2-66.6 26.9l-94.1-47c.5-3.9 .7-7.8 .7-11.9s-.2-8-.7-11.9l94.1-47C302.6 213.8 326.1 224 352 224z'],
        'heart' => ['0 0 512 512', 'M47.6 300.4L228.3 469.1c7.5 7 17.4 10.9 27.7 10.9s20.2-3.9 27.7-10.9L464.4 300.4c30.4-28.3 47.6-68 47.6-109.5v-5.8c0-69.9-50.5-129.5-119.4-141C347 36.5 300.6 51.4 268 84L256 96 244 84c-32.6-32.6-79-47.5-124.6-39.9C50.5 55.6 0 115.2 0 185.1v5.8c0 41.5 17.2 81.2 47.6 109.5z'],
        'comment' => ['0 0 512 512', 'M512 240c0 114.9-114.6 208-256 208c-37.1 0-72.3-6.4-104.1-17.9c-11.9 8.7-31.3 20.6-54.3 30.6C73.6 471.1 44.7 480 16 480c-6.5 0-12.3-3.9-14.8-9.9c-2.5-6-1.1-12.8 3.4-17.4c0 0 0 0 0 0s0 0 0 0s0 0 0 0c0 0 0 0 0 0l.3-.3c.3-.3 .7-.7 1.3-1.4c1.1-1.2 2.8-3.1 4.9-5.7c4.1-5 9.6-12.4 15.2-21.6c10-16.6 19.5-38.4 21.4-62.9C17.7 326.8 0 285.1 0 240C0 125.1 114.6 32 256 32s256 93.1 256 208z'],
        'eye' => ['0 0 576 512', 'M288 32c-80.8 0-145.5 36.8-192.6 80.6C48.6 156 17.3 208 2.5 243.7c-3.3 7.9-3.3 16.7 0 24.6C17.3 304 48.6 356 95.4 399.4C142.5 443.2 207.2 480 288 480s145.5-36.8 192.6-80.6c46.8-43.5 78.1-95.4 93-131.1c3.3-7.9 3.3-16.7 0-24.6c-14.9-35.7-46.2-87.7-93-131.1C433.5 68.8 368.8 32 288 32zM144 256a144 144 0 1 1 288 0 144 144 0 1 1 -288 0zm144-64c0 35.3-28.7 64-64 64c-7.1 0-13.9-1.2-20.3-3.3c-5.5-1.8-11.9 1.6-11.7 7.4c.3 6.9 1.3 13.8 3.2 20.7c13.7 51.2 66.4 81.6 117.6 67.9s81.6-66.4 67.9-117.6c-11.1-41.5-47.8-69.4-88.6-71.1c-5.8-.2-9.2 6.1-7.4 11.7c2.1 6.4 3.3 13.2 3.3 20.3z'],
        'pause' => ['0 0 320 512', 'M48 64C21.5 64 0 85.5 0 112L0 400c0 26.5 21.5 48 48 48l32 0c26.5 0 48-21.5 48-48l0-288c0-26.5-21.5-48-48-48L48 64zm192 0c-26.5 0-48 21.5-48 48l0 288c0 26.5 21.5 48 48 48l32 0c26.5 0 48-21.5 48-48l0-288c0-26.5-21.5-48-48-48l-32 0z'],
        'stop' => ['0 0 384 512', 'M0 128C0 92.7 28.7 64 64 64l256 0c35.3 0 64 28.7 64 64l0 256c0 35.3-28.7 64-64 64L64 448c-35.3 0-64-28.7-64-64L0 128z'],
        'headphones' => ['0 0 512 512', 'M256 80C149.9 80 62.4 159.4 49.6 262c9.4-3.8 19.6-6 30.4-6c26.5 0 48 21.5 48 48l0 128c0 26.5-21.5 48-48 48c-44.2 0-80-35.8-80-80l0-16 0-48 0-48C0 146.6 114.6 32 256 32s256 114.6 256 256l0 48 0 48 0 16c0 44.2-35.8 80-80 80c-26.5 0-48-21.5-48-48l0-128c0-26.5 21.5-48 48-48c10.8 0 21 2.1 30.4 6C449.6 159.4 362.1 80 256 80z'],
        'play' => ['0 0 384 512', 'M73 39c-14.8-9.1-33.4-9.4-48.5-.9S0 62.6 0 80L0 432c0 17.4 9.4 33.4 24.5 41.9s33.7 8.1 48.5-.9L361 297c14.3-8.7 23-24.2 23-41s-8.7-32.2-23-41L73 39z'],
        'bell' => ['0 0 448 512', 'M224 0c-17.7 0-32 14.3-32 32l0 19.2C119 66 64 130.6 64 208l0 18.8c0 47-17.3 92.4-48.5 127.6l-7.4 8.3c-8.4 9.4-10.4 22.9-5.3 34.4S19.4 416 32 416l384 0c12.6 0 24-7.4 29.2-18.9s3.1-25-5.3-34.4l-7.4-8.3C401.3 319.2 384 273.9 384 226.8l0-18.8c0-77.4-55-142-128-156.8L256 32c0-17.7-14.3-32-32-32zm45.3 493.3c12-12 18.7-28.3 18.7-45.3l-64 0-64 0c0 17 6.7 33.3 18.7 45.3s28.3 18.7 45.3 18.7s33.3-6.7 45.3-18.7z'],
        'check' => ['0 0 448 512', 'M438.6 105.4c12.5 12.5 12.5 32.8 0 45.3l-256 256c-12.5 12.5-32.8 12.5-45.3 0l-128-128c-12.5-12.5-12.5-32.8 0-45.3s32.8-12.5 45.3 0L160 338.7 393.4 105.4c12.5-12.5 32.8-12.5 45.3 0z'],
        'external' => ['0 0 512 512', 'M320 0c-17.7 0-32 14.3-32 32s14.3 32 32 32l82.7 0L201.4 265.4c-12.5 12.5-12.5 32.8 0 45.3s32.8 12.5 45.3 0L448 109.3l0 82.7c0 17.7 14.3 32 32 32s32-14.3 32-32l0-160c0-17.7-14.3-32-32-32L320 0zM80 32C35.8 32 0 67.8 0 112L0 432c0 44.2 35.8 80 80 80l320 0c44.2 0 80-35.8 80-80l0-112c0-17.7-14.3-32-32-32s-32 14.3-32 32l0 112c0 8.8-7.2 16-16 16L80 448c-8.8 0-16-7.2-16-16l0-320c0-8.8 7.2-16 16-16l112 0c17.7 0 32-14.3 32-32s-14.3-32-32-32L80 32z'],
        'clock' => ['0 0 512 512', 'M256 0a256 256 0 1 1 0 512A256 256 0 1 1 256 0zM232 120l0 136c0 8 4 15.5 10.7 20l96 64c11 7.4 25.9 4.4 33.3-6.7s4.4-25.9-6.7-33.3L280 243.2 280 120c0-13.3-10.7-24-24-24s-24 10.7-24 24z'],
        'globe' => ['0 0 512 512', 'M352 256c0 22.2-1.2 43.6-3.3 64l-185.3 0c-2.2-20.4-3.3-41.8-3.3-64s1.2-43.6 3.3-64l185.3 0c2.2 20.4 3.3 41.8 3.3 64zm28.8-64l123.1 0c5.3 20.5 8.1 41.9 8.1 64s-2.8 43.5-8.1 64l-123.1 0c2.1-20.6 3.2-42 3.2-64s-1.1-43.4-3.2-64zm112.6-32l-116.7 0c-10-63.9-29.8-117.4-55.3-151.6c78.3 20.7 142 77.5 171.9 151.6zm-149.1 0l-176.6 0c6.1-36.4 15.5-68.6 27-94.7c10.5-23.6 22.2-40.7 33.5-51.5C239.4 3.2 248.7 0 256 0s16.6 3.2 27.8 13.8c11.3 10.8 23 27.9 33.5 51.5c11.6 26 20.9 58.2 27 94.7zm-209 0L18.6 160C48.6 85.9 112.2 29.1 190.6 8.4C165.1 42.6 145.3 96.1 135.3 160zM8.1 192l123.1 0c-2.1 20.6-3.2 42-3.2 64s1.1 43.4 3.2 64L8.1 320C2.8 299.5 0 278.1 0 256s2.8-43.5 8.1-64zM194.7 446.6c-11.6-26-20.9-58.2-27-94.6l176.6 0c-6.1 36.4-15.5 68.6-27 94.6c-10.5 23.6-22.2 40.7-33.5 51.5C272.6 508.8 263.3 512 256 512s-16.6-3.2-27.8-13.8c-11.3-10.8-23-27.9-33.5-51.5zM135.3 352c10 63.9 29.8 117.4 55.3 151.6C112.2 482.9 48.6 426.1 18.6 352l116.7 0zm358.1 0c-30 74.1-93.6 130.9-171.9 151.6c25.5-34.2 45.2-87.7 55.3-151.6l116.7 0z'],
        'user' => ['0 0 448 512', 'M224 256A128 128 0 1 0 224 0a128 128 0 1 0 0 256zm-45.7 48C79.8 304 0 383.8 0 482.3C0 498.7 13.3 512 29.7 512l388.6 0c16.4 0 29.7-13.3 29.7-29.7C448 383.8 368.2 304 269.7 304l-91.4 0z'],
        'newspaper' => ['0 0 512 512', 'M96 96c0-35.3 28.7-64 64-64l288 0c35.3 0 64 28.7 64 64l0 320c0 35.3-28.7 64-64 64L80 480c-44.2 0-80-35.8-80-80L0 128c0-17.7 14.3-32 32-32s32 14.3 32 32l0 272c0 8.8 7.2 16 16 16s16-7.2 16-16L96 96zm64 24l0 80c0 13.3 10.7 24 24 24l112 0c13.3 0 24-10.7 24-24l0-80c0-13.3-10.7-24-24-24L184 96c-13.3 0-24 10.7-24 24zm208-8c0 8.8 7.2 16 16 16l48 0c8.8 0 16-7.2 16-16s-7.2-16-16-16l-48 0c-8.8 0-16 7.2-16 16zm0 96c0 8.8 7.2 16 16 16l48 0c8.8 0 16-7.2 16-16s-7.2-16-16-16l-48 0c-8.8 0-16 7.2-16 16zM160 304c0 8.8 7.2 16 16 16l256 0c8.8 0 16-7.2 16-16s-7.2-16-16-16l-256 0c-8.8 0-16 7.2-16 16zm0 96c0 8.8 7.2 16 16 16l256 0c8.8 0 16-7.2 16-16s-7.2-16-16-16l-256 0c-8.8 0-16 7.2-16 16z'],
        'rss' => ['0 0 448 512', 'M0 64C0 46.3 14.3 32 32 32c229.8 0 416 186.2 416 416c0 17.7-14.3 32-32 32s-32-14.3-32-32C384 253.6 226.4 96 32 96C14.3 96 0 81.7 0 64zM0 416a64 64 0 1 1 128 0A64 64 0 1 1 0 416zM32 160c159.1 0 288 128.9 288 288c0 17.7-14.3 32-32 32s-32-14.3-32-32c0-123.7-100.3-224-224-224c-17.7 0-32-14.3-32-32s14.3-32 32-32z'],
        'facebook' => ['0 0 320 512', 'M80 299.3V512H196V299.3h86.5l18-97.8H196V166.9c0-51.7 20.3-71.5 72.7-71.5c16.3 0 29.4 .4 37 1.2V7.9C291.4 4 256.4 0 236.2 0C129.3 0 80 50.5 80 159.4v42.1H14v97.8H80z'],
        'x' => ['0 0 512 512', 'M389.2 48h70.6L305.6 224.2 487 464H345L233.7 318.6 106.5 464H35.8L200.7 275.5 26.8 48H172.4L272.9 180.9 389.2 48zM364.4 421.8h39.1L151.1 88h-42L364.4 421.8z'],
        'instagram' => ['0 0 448 512', 'M224.1 141c-63.6 0-114.9 51.3-114.9 114.9s51.3 114.9 114.9 114.9S339 319.5 339 255.9 287.7 141 224.1 141zm0 189.6c-41.1 0-74.7-33.5-74.7-74.7s33.5-74.7 74.7-74.7 74.7 33.5 74.7 74.7-33.6 74.7-74.7 74.7zm146.4-194.3c0 14.9-12 26.8-26.8 26.8-14.9 0-26.8-12-26.8-26.8s12-26.8 26.8-26.8 26.8 12 26.8 26.8zm76.1 27.2c-1.7-35.9-9.9-67.7-36.2-93.9-26.2-26.2-58-34.4-93.9-36.2-37-2.1-147.9-2.1-184.9 0-35.8 1.7-67.6 9.9-93.9 36.1s-34.4 58-36.2 93.9c-2.1 37-2.1 147.9 0 184.9 1.7 35.9 9.9 67.7 36.2 93.9s58 34.4 93.9 36.2c37 2.1 147.9 2.1 184.9 0 35.9-1.7 67.7-9.9 93.9-36.2 26.2-26.2 34.4-58 36.2-93.9 2.1-37 2.1-147.8 0-184.8zM398.8 388c-7.8 19.6-22.9 34.7-42.6 42.6-29.5 11.7-99.5 9-132.1 9s-102.7 2.6-132.1-9c-19.6-7.8-34.7-22.9-42.6-42.6-11.7-29.5-9-99.5-9-132.1s-2.6-102.7 9-132.1c7.8-19.6 22.9-34.7 42.6-42.6 29.5-11.7 99.5-9 132.1-9s102.7-2.6 132.1 9c19.6 7.8 34.7 22.9 42.6 42.6 11.7 29.5 9 99.5 9 132.1s2.7 102.7-9 132.1z'],
        'whatsapp' => ['0 0 448 512', 'M380.9 97.1C339 55.1 283.2 32 223.9 32c-122.4 0-222 99.6-222 222 0 39.1 10.2 77.3 29.6 111L0 480l117.7-30.9c32.4 17.7 68.9 27 106.1 27h.1c122.3 0 224.1-99.6 224.1-222 0-59.3-25.2-115-67.1-157zm-157 341.6c-33.2 0-65.7-8.9-94-25.7l-6.7-4-69.8 18.3L72 359.2l-4.4-7c-18.5-29.4-28.2-63.3-28.2-98.2 0-101.7 82.8-184.5 184.6-184.5 49.3 0 95.6 19.2 130.4 54.1 34.8 34.9 56.2 81.2 56.1 130.5 0 101.8-84.9 184.6-186.6 184.6zm101.2-138.2c-5.5-2.8-32.8-16.2-37.9-18-5.1-1.9-8.8-2.8-12.5 2.8-3.7 5.6-14.3 18-17.6 21.8-3.2 3.7-6.5 4.2-12 1.4-32.6-16.3-54-29.1-75.5-66-5.7-9.8 5.7-9.1 16.3-30.3 1.8-3.7.9-6.9-.5-9.7-1.4-2.8-12.5-30.1-17.1-41.2-4.5-10.8-9.1-9.3-12.5-9.5-3.2-.2-6.9-.2-10.6-.2-3.7 0-9.7 1.4-14.8 6.9-5.1 5.6-19.4 19-19.4 46.3 0 27.3 19.9 53.7 22.6 57.4 2.8 3.7 39.1 59.7 94.8 83.8 35.2 15.2 49 16.5 66.6 13.9 10.7-1.6 32.8-13.4 37.4-26.4 4.6-13 4.6-24.1 3.2-26.4-1.3-2.5-5-3.9-10.5-6.6z'],
        'youtube' => ['0 0 576 512', 'M549.655 124.083c-6.281-23.65-24.787-42.276-48.284-48.597C458.781 64 288 64 288 64S117.22 64 74.629 75.486c-23.497 6.322-42.003 24.947-48.284 48.597-11.412 42.867-11.412 132.305-11.412 132.305s0 89.438 11.412 132.305c6.281 23.65 24.787 41.5 48.284 47.821C117.22 448 288 448 288 448s170.78 0 213.371-11.486c23.497-6.321 42.003-24.171 48.284-47.821 11.412-42.867 11.412-132.305 11.412-132.305s0-89.438-11.412-132.305zm-317.51 213.508V175.185l142.739 81.205-142.739 81.201z'],
        'telegram' => ['0 0 496 512', 'M248,8C111.033,8,0,119.033,0,256S111.033,504,248,504,496,392.967,496,256,384.967,8,248,8ZM362.952,176.66c-3.732,39.215-19.881,134.378-28.1,178.3-3.476,18.584-10.322,24.816-16.948,25.425-14.4,1.326-25.338-9.517-39.287-18.661-21.827-14.308-34.158-23.215-55.346-37.177-24.485-16.135-8.612-25,5.342-39.5,3.652-3.793,67.107-61.51,68.335-66.746.153-.655.3-3.1-1.154-4.384s-3.59-.849-5.135-.5q-3.283.746-104.608,69.142-14.845,10.194-26.894,9.934c-8.855-.191-25.888-5.006-38.551-9.123-15.531-5.048-27.875-7.717-26.8-16.291q.84-6.7,18.45-13.7,108.446-47.248,144.628-62.3c68.872-28.647,83.183-33.623,92.511-33.789,2.052-.034,6.639.474,9.61,2.885a10.452,10.452,0,0,1,3.53,6.716A43.765,43.765,0,0,1,362.952,176.66Z'],
        'linkedin' => ['0 0 448 512', 'M100.28 448H7.4V148.9h92.88zM53.79 108.1C24.09 108.1 0 83.5 0 53.8a53.79 53.79 0 0 1 107.58 0c0 29.7-24.1 54.3-53.79 54.3zM447.9 448h-92.68V302.4c0-34.7-.7-79.2-48.29-79.2-48.29 0-55.69 37.7-55.69 76.7V448h-92.78V148.9h89.08v40.8h1.3c12.4-23.5 42.69-48.3 87.88-48.3 94 0 111.28 61.9 111.28 142.3V448z'],
        'folder' => ['0 0 512 512', 'M64 448l384 0c35.3 0 64-28.7 64-64l0-240c0-35.3-28.7-64-64-64L298.7 80c-6.9 0-13.7-2.2-19.2-6.4L241.1 44.8C230 36.5 216.5 32 202.7 32L64 32C28.7 32 0 60.7 0 96L0 384c0 35.3 28.7 64 64 64z'],
        'tag' => ['0 0 512 512', 'M32.5 96l0 149.5c0 17 6.7 33.3 18.7 45.3l192 192c25 25 65.5 25 90.5 0L483.2 333.3c25-25 25-65.5 0-90.5l-192-192C279.2 38.7 263 32 246 32L96.5 32c-35.3 0-64 28.7-64 64zm112 16a32 32 0 1 1 0 64 32 32 0 1 1 0-64z'],
        'tags' => ['0 0 576 512', 'M401.2 39.1L549.4 189.4c27.7 28.1 27.7 73.1 0 101.2L393 448.9c-9.3 9.4-24.5 9.5-33.9 .2s-9.5-24.5-.2-33.9L515.3 256.8c9.2-9.3 9.2-24.4 0-33.7L367 72.9c-9.3-9.4-9.2-24.6 .2-33.9s24.6-9.2 33.9 .2zM32.1 229.5L32.1 96c0-35.3 28.7-64 64-64l133.5 0c17 0 33.3 6.7 45.3 18.7l144 144c25 25 25 65.5 0 90.5L285.4 418.7c-25 25-65.5 25-90.5 0l-144-144c-12-12-18.7-28.3-18.7-45.3zm144-85.5a32 32 0 1 0 -64 0 32 32 0 1 0 64 0z'],
        'filter' => ['0 0 512 512', 'M32 64C19.1 64 7.4 71.8 2.4 83.8S.2 109.5 9.4 118.6L192 301.3 192 416c0 8.5 3.4 16.6 9.4 22.6l64 64c9.2 9.2 22.9 11.9 34.9 6.9S320 492.9 320 480l0-178.7 182.6-182.6c9.2-9.2 11.9-22.9 6.9-34.9S492.9 64 480 64L32 64z'],
        'layer-group' => ['0 0 512 512', 'M232.5 5.2c14.9-6.9 32.1-6.9 47 0l218.6 101c8.5 3.9 13.9 12.4 13.9 21.8s-5.4 17.9-13.9 21.8l-218.6 101c-14.9 6.9-32.1 6.9-47 0L13.9 149.8C5.4 145.8 0 137.3 0 128s5.4-17.9 13.9-21.8L232.5 5.2zM48.1 218.4l164.3 75.9c27.7 12.8 59.6 12.8 87.3 0l164.3-75.9 34.1 15.8c8.5 3.9 13.9 12.4 13.9 21.8s-5.4 17.9-13.9 21.8l-218.6 101c-14.9 6.9-32.1 6.9-47 0L13.9 277.8C5.4 273.8 0 265.3 0 256s5.4-17.9 13.9-21.8l34.1-15.8zM13.9 362.2l34.1-15.8 164.3 75.9c27.7 12.8 59.6 12.8 87.3 0l164.3-75.9 34.1 15.8c8.5 3.9 13.9 12.4 13.9 21.8s-5.4 17.9-13.9 21.8l-218.6 101c-14.9 6.9-32.1 6.9-47 0L13.9 405.8C5.4 401.8 0 393.3 0 384s5.4-17.9 13.9-21.8z'],
        'rotate' => ['0 0 512 512', 'M480.1 192l7.9 0c13.3 0 24-10.7 24-24l0-144c0-9.7-5.8-18.5-14.8-22.2S477.9 .2 471 7L419.3 58.8C375 22.1 318 0 256 0 127 0 20.3 95.4 2.6 219.5 .1 237 12.2 253.2 29.7 255.7s33.7-9.7 36.2-27.1C79.2 135.5 159.3 64 256 64 300.4 64 341.2 79 373.7 104.3L327 151c-6.9 6.9-8.9 17.2-5.2 26.2S334.3 192 344 192l136.1 0zm29.4 100.5c2.5-17.5-9.7-33.7-27.1-36.2s-33.7 9.7-36.2 27.1c-13.3 93-93.4 164.5-190.1 164.5-44.4 0-85.2-15-117.7-40.3L185 361c6.9-6.9 8.9-17.2 5.2-26.2S177.7 320 168 320L24 320c-13.3 0-24 10.7-24 24L0 488c0 9.7 5.8 18.5 14.8 22.2S34.1 511.8 41 505l51.8-51.8C137 489.9 194 512 256 512 385 512 491.7 416.6 509.4 292.5z'],
        'sliders' => ['0 0 512 512', 'M32 64C14.3 64 0 78.3 0 96s14.3 32 32 32l86.7 0c12.3 28.3 40.5 48 73.3 48s61-19.7 73.3-48L480 128c17.7 0 32-14.3 32-32s-14.3-32-32-32L265.3 64C253 35.7 224.8 16 192 16s-61 19.7-73.3 48L32 64zm0 160c-17.7 0-32 14.3-32 32s14.3 32 32 32l246.7 0c12.3 28.3 40.5 48 73.3 48s61-19.7 73.3-48l54.7 0c17.7 0 32-14.3 32-32s-14.3-32-32-32l-54.7 0c-12.3-28.3-40.5-48-73.3-48s-61 19.7-73.3 48L32 224zm0 160c-17.7 0-32 14.3-32 32s14.3 32 32 32l54.7 0c12.3 28.3 40.5 48 73.3 48s61-19.7 73.3-48L480 448c17.7 0 32-14.3 32-32s-14.3-32-32-32l-246.7 0c-12.3-28.3-40.5-48-73.3-48s-61 19.7-73.3 48L32 384z'],
        'arrow-down-a-z' => ['0 0 512 512', 'M230.6 390.6l-80 80c-12.5 12.5-32.8 12.5-45.3 0l-80-80c-12.5-12.5-12.5-32.8 0-45.3s32.8-12.5 45.3 0L96 370.7 96 64c0-17.7 14.3-32 32-32s32 14.3 32 32l0 306.7 25.4-25.4c12.5-12.5 32.8-12.5 45.3 0s12.5 32.8 0 45.3zm182-340.9c50.7 101.3 77.3 154.7 80 160 7.9 15.8 1.5 35-14.3 42.9s-35 1.5-42.9-14.3l-7.2-14.3-88.4 0-7.2 14.3c-7.9 15.8-27.1 22.2-42.9 14.3s-22.2-27.1-14.3-42.9c2.7-5.3 29.3-58.7 80-160 5.4-10.8 16.5-17.7 28.6-17.7s23.2 6.8 28.6 17.7zM384 135.6l-20.2 40.4 40.4 0-20.2-40.4zM288 320c0-17.7 14.3-32 32-32l128 0c12.9 0 24.6 7.8 29.6 19.8s2.2 25.7-6.9 34.9L397.3 416 448 416c17.7 0 32 14.3 32 32s-14.3 32-32 32l-128 0c-12.9 0-24.6-7.8-29.6-19.8s-2.2-25.7 6.9-34.9l73.4-73.4-50.7 0c-17.7 0-32-14.3-32-32z'],
    ];
    if (!isset($set[$name])) {
        return '';
    }
    [$vb, $d] = $set[$name];
    $a11y = $label !== '' ? ' role="img" aria-label="' . e($label) . '"' : ' aria-hidden="true"';
    return '<svg class="icon icon-' . $name . ($class !== '' ? ' ' . e($class) : '') . '" viewBox="' . $vb . '" focusable="false"' . $a11y . '><path d="' . $d . '"/></svg>';
}

/**
 * Numbered pager (category, tag, search, author and admin lists).
 * $url maps a page number to its href (page 1 should be the clean URL).
 */
function pager(int $page, int $pages, callable $url, string $label = 'Pagination'): string
{
    if ($pages <= 1) {
        return '';
    }
    $page = max(1, min($page, $pages));
    $btn  = static function (int $p, string $cls, string $inner, string $aria, bool $on, string $rel = '') use ($url): string {
        if (!$on) {
            return '<span class="pg-btn ' . $cls . ' is-disabled" aria-disabled="true">' . $inner . '</span>';
        }
        return '<a class="pg-btn ' . $cls . '" href="' . e($url($p)) . '" aria-label="' . e($aria) . '"'
            . ($rel !== '' ? ' rel="' . $rel . '"' : '') . '>' . $inner . '</a>';
    };
    $h  = '<nav class="dyn-pager" aria-label="' . e($label) . '">';
    $h .= $btn(1, 'pg-edge', icon('angles-left'), 'First page', $page > 1);
    $h .= $btn($page - 1, 'pg-step', icon('chevron-left') . '<span class="pg-tx">Previous</span>', 'Previous page', $page > 1, 'prev');

    // Window: first, last, current ±1 (±2 near the ends), with ellipsis gaps.
    $show = [1, $pages];
    for ($p = $page - 1; $p <= $page + 1; $p++) {
        $show[] = $p;
    }
    if ($page <= 3) { $show = array_merge($show, [2, 3, 4]); }
    if ($page >= $pages - 2) { $show = array_merge($show, [$pages - 3, $pages - 2, $pages - 1]); }
    $show = array_values(array_unique(array_filter($show, static fn (int $p): bool => $p >= 1 && $p <= $pages)));
    sort($show);
    $prev = 0;
    foreach ($show as $p) {
        if ($prev && $p - $prev > 1) {
            $h .= $p - $prev === 2
                ? '<a class="pg-btn pg-num" href="' . e($url($prev + 1)) . '" aria-label="Page ' . ($prev + 1) . '">' . ($prev + 1) . '</a>'
                : '<span class="pg-gap" aria-hidden="true">&hellip;</span>';
        }
        $h .= $p === $page
            ? '<span class="pg-btn pg-num is-current" aria-current="page"><span class="sr-only">Page </span>' . $p . '</span>'
            : '<a class="pg-btn pg-num" href="' . e($url($p)) . '" aria-label="Page ' . $p . '">' . $p . '</a>';
        $prev = $p;
    }

    $h .= $btn($page + 1, 'pg-step', '<span class="pg-tx">Next</span>' . icon('chevron-right'), 'Next page', $page < $pages, 'next');
    $h .= $btn($pages, 'pg-edge', icon('angles-right'), 'Last page', $page < $pages);
    return $h . '</nav>';
}

/**
 * Validate paging input and compute the window for a server-side list.
 * $perPage is taken from ?per_page only when it is one of $allowed.
 * @param list<int> $allowed
 * @return array{page:int,pages:int,per_page:int,offset:int,total:int,from:int,to:int}
 */
function paginate(int $total, int $perPage, array $allowed = [], string $param = 'page'): array
{
    $req = filter_var($_GET['per_page'] ?? null, FILTER_VALIDATE_INT);
    if ($allowed !== [] && $req !== false && in_array($req, $allowed, true)) {
        $perPage = (int) $req;
    }
    $perPage = max(1, min($perPage, 200));
    $pages   = max(1, (int) ceil(max(0, $total) / $perPage));
    $page    = filter_var($_GET[$param] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $page    = min($page === false ? 1 : (int) $page, $pages);
    $offset  = ($page - 1) * $perPage;
    return [
        'page' => $page, 'pages' => $pages, 'per_page' => $perPage, 'offset' => $offset, 'total' => max(0, $total),
        'from' => $total > 0 ? $offset + 1 : 0, 'to' => min($total, $offset + $perPage),
    ];
}

/**
 * Build a URL that keeps the current query string (search, filters, sort) and
 * applies $changes; null values are removed. Page 1 is dropped for a clean URL.
 * @param array<string, scalar|null> $changes
 */
function query_url(string $base, array $changes = []): string
{
    $q = $_GET;
    unset($q['partial']);
    foreach ($changes as $k => $v) {
        if ($v === null || $v === '') { unset($q[$k]); } else { $q[$k] = $v; }
    }
    if (isset($q['page']) && (int) $q['page'] <= 1) {
        unset($q['page']);
    }
    $q = array_filter($q, static fn ($v): bool => is_scalar($v) && $v !== '');
    return $base . ($q !== [] ? (str_contains($base, '?') ? '&' : '?') . http_build_query($q) : '');
}

/** Numbered admin pager that keeps the current filters. $base e.g. 'reporters.php'. */
function admin_pager(int $page, int $pages, string $base): string
{
    return pager($page, $pages, static fn (int $p): string => query_url($base, ['page' => $p]));
}

/**
 * Admin list footer: summary, page-size selector and numbered pager. Filters,
 * search and sort in the current query string are preserved.
 * @param list<int> $sizes
 */
function admin_pager_bar(array $pg, string $base, string $noun = 'items', array $sizes = [10, 20, 50, 100]): string
{
    if ($pg['total'] === 0) {
        return '';
    }
    $hidden = '';
    foreach ($_GET as $k => $v) {
        if (in_array($k, ['page', 'per_page', 'partial'], true) || !is_scalar($v) || $v === '') { continue; }
        $hidden .= '<input type="hidden" name="' . e((string) $k) . '" value="' . e((string) $v) . '">';
    }
    $opts = '';
    foreach ($sizes as $n) {
        $opts .= '<option value="' . $n . '"' . ($n === $pg['per_page'] ? ' selected' : '') . '>' . $n . '</option>';
    }
    $form = '<form method="get" action="' . e($base) . '" class="pg-size" data-autosubmit>' . $hidden
        . '<label for="pgSize">Rows</label><select id="pgSize" name="per_page">' . $opts . '</select>'
        . '<noscript><button type="submit" class="btn sm ghost">Apply</button></noscript></form>';
    return '<div class="pg-bar">' . pager_summary($pg, $noun) . $form . admin_pager($pg['page'], $pg['pages'], $base) . '</div>';
}

/**
 * Answer a Load More request (?partial=1) with just the list items and stop.
 * Normal page loads fall through. The partial is never indexed or shared-cached.
 */
function feed_partial(int $page, int $pages, callable $render): void
{
    if (($_GET['partial'] ?? '') !== '1') {
        return;
    }
    header('Content-Type: text/html; charset=utf-8');
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: private, max-age=60');
    header('Vary: X-Requested-With');
    header('X-Page: ' . $page);
    header('X-Pages: ' . $pages);
    $render();
    exit;
}

/** "Showing 21–40 of 312" summary for a paginate() result. */
function pager_summary(array $pg, string $noun = 'items'): string
{
    if ($pg['total'] === 0) {
        return '';
    }
    $pages = (int) ($pg['pages'] ?? 0);
    return '<p class="pg-summary" aria-live="polite">Showing ' . number_format($pg['from']) . '&ndash;' . number_format($pg['to'])
        . ' of ' . number_format($pg['total']) . ' ' . e($noun) . ($pages > 1 ? ' · page ' . number_format((int) $pg['page']) . ' of ' . number_format($pages) : '') . '</p>';
}

/**
 * Load More button for public lists: progressive enhancement over the numbered pager.
 * JS fetches $nextUrl with partial=1 and appends the returned items to [data-feed] (items carry
 * data-key, so a row is never added twice). $noun names the items ("stories", "categories", "tags");
 * $total and $perPage let the button say how many are left.
 */
function load_more(int $page, int $pages, callable $url, string $noun = 'stories', int $total = 0, int $perPage = 0): string
{
    if ($page >= $pages) {
        return '';
    }
    return '<div class="load-more" data-load-more hidden><button type="button" class="btn-more" data-next="' . e($url($page + 1)) . '" data-page="' . $page . '" data-pages="' . $pages . '"'
        . ' data-noun="' . e($noun) . '"' . ($total > 0 ? ' data-total="' . $total . '"' : '') . ($perPage > 0 ? ' data-per="' . $perPage . '"' : '') . '>'
        . '<span class="lm-tx">Load more ' . e($noun) . '</span></button><p class="lm-status sr-only" role="status" aria-live="polite"></p></div>';
}

/** Public page of a tag by its stored slug (the slug in the tags table is the source of truth). */
function tag_slug_url(string $slug): string
{
    return base_url('tag/' . rawurlencode($slug));
}

/** Central URLs of the three archive directories (always with the trailing slash). */
function articles_archive_url(array $query = []): string
{
    return base_url('article/') . ($query !== [] ? '?' . http_build_query($query) : '');
}

function categories_url(array $query = []): string
{
    return base_url('category/') . ($query !== [] ? '?' . http_build_query($query) : '');
}

function tags_url(array $query = []): string
{
    return base_url('tag/') . ($query !== [] ? '?' . http_build_query($query) : '');
}

/** Archive page URL keeping the given filters; page 1 is the clean URL. */
function archive_page_url(string $base, array $query, int $page): string
{
    $q = array_filter($query, static fn ($v): bool => $v !== '' && $v !== null);
    if ($page > 1) {
        $q['page'] = $page;
    }
    return $base . ($q !== [] ? '?' . http_build_query($q) : '');
}

/** Article card for the archive grids (image on top, category, headline, standfirst, byline, dates). */
function archive_card(array $a, bool $eager = false, string $variant = ''): void
{
    include APP_ROOT . '/includes/partials/archive-card.php';
}

/**
 * Website colour theme (Admin → Settings → Branding) as a <style> block: --color-primary, --color-button,
 * --color-icon, --color-footer, --color-heading and their derived shades (see App\Theme).
 */
function brand_theme_css(): string
{
    // Admin → Settings → Branding: five independent colours as CSS variables (App\Theme). The admin and login
    // pages use the same call for their accent colour (--brand).
    try {
        return App\Theme::css();
    } catch (Throwable) {
        return '';
    }
}

/** Per-session CSRF token (created lazily). */
function csrf_token(): string
{
    if (empty($_SESSION['_csrf'])) {
        $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    }
    // A page that is being stored in the page cache gets a placeholder; each visitor receives their own token in its place.
    if (class_exists(App\PageCache::class, false) && App\PageCache::capturing()) {
        return App\PageCache::token((string) $_SESSION['_csrf']);
    }
    return $_SESSION['_csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

/** Constant-time CSRF token comparison. */
function csrf_verify(mixed $token): bool   // mixed: a posted _csrf[] array is a failed check (419), not a TypeError (500)
{
    return is_string($token)
        && !empty($_SESSION['_csrf'])
        && hash_equals($_SESSION['_csrf'], $token);
}

/** Abort the request if a POST arrives without a valid CSRF token. */
function csrf_check(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && !csrf_verify($_POST['_csrf'] ?? null)) {
        http_response_code(419);
        exit('Your session has expired or the form token was invalid. Please go back and try again.');
    }
}

function redirect(string $url, int $status = 302): never
{
    header('Location: ' . $url, true, $status);
    exit;
}

/** ASCII, URL-safe slug from any title. */
/**
 * Devanagari (Hindi) → readable Roman letters for URLs, e.g. "कैबिनेट का बड़ा फैसला" →
 * "kaibinet ka bada faisala". Latin text passes through unchanged. Drops the inherent
 * "a" at the end of a word (राजस्थान → rajasthan, not rajasthana).
 */
function hindi_to_roman(string $text): string
{
    static $cons = [
        'क' => 'k', 'ख' => 'kh', 'ग' => 'g', 'घ' => 'gh', 'ङ' => 'n', 'च' => 'ch', 'छ' => 'chh', 'ज' => 'j',
        'झ' => 'jh', 'ञ' => 'n', 'ट' => 't', 'ठ' => 'th', 'ड' => 'd', 'ढ' => 'dh', 'ण' => 'n', 'त' => 't',
        'थ' => 'th', 'द' => 'd', 'ध' => 'dh', 'न' => 'n', 'प' => 'p', 'फ' => 'f', 'ब' => 'b', 'भ' => 'bh',
        'म' => 'm', 'य' => 'y', 'र' => 'r', 'ल' => 'l', 'व' => 'v', 'श' => 'sh', 'ष' => 'sh', 'स' => 's',
        'ह' => 'h', 'ळ' => 'l', 'क़' => 'q', 'ख़' => 'kh', 'ग़' => 'g', 'ज़' => 'z', 'ड़' => 'd', 'ढ़' => 'rh',
        'फ़' => 'f', 'य़' => 'y',
    ];
    static $nukta = ['क' => 'q', 'ख' => 'kh', 'ग' => 'g', 'ज' => 'z', 'ड' => 'd', 'ढ' => 'rh', 'फ' => 'f', 'य' => 'y'];
    static $vowels = [
        'अ' => 'a', 'आ' => 'a', 'इ' => 'i', 'ई' => 'i', 'उ' => 'u', 'ऊ' => 'u', 'ऋ' => 'ri', 'ए' => 'e',
        'ऐ' => 'ai', 'ओ' => 'o', 'औ' => 'au', 'ऑ' => 'o', 'ॐ' => 'om',
    ];
    static $matras = [
        'ा' => 'a', 'ि' => 'i', 'ी' => 'i', 'ु' => 'u', 'ू' => 'u', 'ृ' => 'ri', 'े' => 'e', 'ै' => 'ai',
        'ो' => 'o', 'ौ' => 'au', 'ॉ' => 'o', 'ॅ' => 'e',
    ];
    static $signs = ['ं' => 'n', 'ँ' => 'n', 'ः' => 'h', '।' => ' ', '॥' => ' '];

    $text  = str_replace('ज्ञ', 'ग्य', $text); // ज्ञ is pronounced "gy" (ज्ञान → gyan)
    $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $out   = '';
    $n     = count($chars);
    for ($i = 0; $i < $n; $i++) {
        $c = $chars[$i];
        if (isset($cons[$c])) {
            $r = $cons[$c];
            if (($chars[$i + 1] ?? '') === '़') {          // decomposed nukta (क + ़)
                $r = $nukta[$c] ?? $r;
                $i++;
            }
            $next = $chars[$i + 1] ?? '';
            if (isset($matras[$next])) {
                $out .= $r . $matras[$next];
                $i++;
            } elseif ($next === '्') {                       // virama: no vowel
                $out .= $r;
                $i++;
            } else {
                // Inherent "a" — dropped at the end of a word (schwa deletion).
                $endOfWord = $next === '' || !preg_match('/[\x{0900}-\x{097F}]/u', $next) || isset($signs[$next]) && $signs[$next] === ' ';
                $out .= $r . ($endOfWord && mb_strlen($out) > 0 && !preg_match('/(^|[^a-z])$/', $out) ? '' : 'a');
            }
        } elseif (isset($vowels[$c])) {
            $out .= $vowels[$c];
        } elseif (isset($matras[$c])) {
            $out .= $matras[$c];
        } elseif (isset($signs[$c])) {
            $out .= $signs[$c];
        } elseif ($c >= '०' && $c <= '९' && mb_strlen($c) === 1 && preg_match('/[\x{0966}-\x{096F}]/u', $c)) {
            $out .= (string) (mb_ord($c) - 0x0966);
        } elseif (preg_match('/[\x{0900}-\x{097F}]/u', $c)) {
            continue;                                        // other Devanagari marks
        } else {
            $out .= $c;
        }
    }
    return $out;
}

/** Word count that works for Hindi too (str_word_count only sees ASCII words). */
function text_word_count(string $html): int
{
    $plain = trim((string) preg_replace('/\s+/u', ' ', strip_tags($html)));
    return $plain === '' ? 0 : count(preg_split('/\s+/u', $plain) ?: []);
}

/** Shorten plain text to at most $max characters on a word boundary, adding "…". */
function text_trim_words(string $text, int $max): string
{
    $text = trim((string) preg_replace('/\s+/u', ' ', $text));
    if (mb_strlen($text) <= $max) {
        return $text;
    }
    $cut = mb_substr($text, 0, $max - 1);
    $sp  = mb_strrpos($cut, ' ');
    return rtrim($sp !== false && $sp > $max * 0.6 ? mb_substr($cut, 0, $sp) : $cut, " ,;:-–—") . '…';
}

/**
 * SEO keywords for a post: its category plus the meaningful words of the title
 * (Hindi and English), skipping common filler words like का/की/के/में/the/and.
 */
function seo_keywords(string $title, string $category = '', int $limit = 8): string
{
    static $stop = [
        'का', 'की', 'के', 'को', 'में', 'मे', 'से', 'पर', 'और', 'है', 'हैं', 'था', 'थी', 'थे', 'ने', 'एक', 'यह', 'वह',
        'ये', 'वो', 'इस', 'उस', 'इन', 'उन', 'भी', 'तो', 'लिए', 'लेकर', 'कर', 'करें', 'करने', 'किया', 'किए', 'की', 'गया',
        'गई', 'गए', 'हुआ', 'हुई', 'हुए', 'होगा', 'होगी', 'होंगे', 'नहीं', 'अब', 'जब', 'तक', 'साथ', 'बाद', 'बीच', 'ही',
        'या', 'व', 'एवं', 'द्वारा', 'सभी', 'सब', 'कुछ', 'रहेंगे', 'रहेगा', 'रहेगी', 'होने', 'होना', 'करना', 'जाएगा', 'जाएगी', 'जाएंगे', 'वाले', 'वाली', 'वाला', 'अपने', 'अपनी', 'अपना', 'आज', 'कहा', 'क्या', 'कैसे', 'क्यों', 'रहा', 'रही', 'रहे',
        'the', 'and', 'for', 'with', 'from', 'that', 'this', 'are', 'was', 'will', 'has', 'have', 'been', 'into',
        'over', 'after', 'about', 'its', 'his', 'her', 'their', 'who', 'what', 'how', 'why', 'new', 'not',
    ];
    $words = preg_split('/[^\p{L}\p{M}\p{N}]+/u', mb_strtolower($title), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $keep  = [];
    foreach ($words as $w) {
        if (mb_strlen($w) < 2 || in_array($w, $stop, true) || ctype_digit($w) || in_array($w, $keep, true)) {
            continue;
        }
        $keep[] = $w;
    }
    $all = array_merge($category !== '' ? [$category] : [], array_slice($keep, 0, $limit));
    return implode(', ', array_values(array_unique($all)));
}

/**
 * Dateline for a story: the first known city named in the title (else the content),
 * e.g. "जोधपुर". Falls back to the site name when no city is mentioned.
 */
function auto_dateline(string $title, string $content = ''): string
{
    static $cities = [
        'जोधपुर', 'जयपुर', 'उदयपुर', 'बीकानेर', 'अजमेर', 'कोटा', 'जैसलमेर', 'बाड़मेर', 'पाली', 'नागौर', 'भीलवाड़ा',
        'अलवर', 'सीकर', 'चित्तौड़गढ़', 'श्रीगंगानगर', 'हनुमानगढ़', 'झुंझुनूं', 'चूरू', 'भरतपुर', 'धौलपुर', 'टोंक',
        'सिरोही', 'जालोर', 'बांसवाड़ा', 'डूंगरपुर', 'राजसमंद', 'बूंदी', 'झालावाड़', 'बारां', 'दौसा', 'करौली',
        'सवाई माधोपुर', 'प्रतापगढ़', 'फलोदी', 'माउंट आबू', 'नई दिल्ली', 'दिल्ली', 'मुंबई', 'कोलकाता', 'चेन्नई',
        'बेंगलुरु', 'हैदराबाद', 'अहमदाबाद', 'पुणे', 'लखनऊ', 'पटना', 'भोपाल', 'इंदौर', 'चंडीगढ़', 'वाराणसी',
        'प्रयागराज', 'आगरा', 'कानपुर', 'गुरुग्राम', 'नोएडा', 'रांची', 'रायपुर', 'देहरादून', 'शिमला', 'श्रीनगर',
        'जम्मू', 'अमृतसर', 'सूरत', 'वडोदरा', 'नागपुर', 'गुवाहाटी', 'भुवनेश्वर', 'तिरुवनंतपुरम', 'वॉशिंगटन',
        'लंदन', 'मॉस्को', 'बीजिंग', 'दुबई', 'इस्लामाबाद', 'ढाका', 'काठमांडू',
        'सुल्तानपुर', 'अयोध्या', 'अमेठी', 'रायबरेली', 'गोरखपुर', 'मेरठ', 'बरेली', 'मथुरा', 'झांसी', 'हरिद्वार', 'नैनीताल', 'ग्वालियर', 'गांधीनगर',
    ];
    foreach ([$title, mb_substr(strip_tags($content), 0, 600)] as $text) {
        $best = null;
        $pos  = PHP_INT_MAX;
        foreach ($cities as $c) {
            $p = mb_strpos($text, $c);
            if ($p !== false && $p < $pos) {
                [$best, $pos] = [$c, $p];
            }
        }
        if ($best !== null) {
            return $best === 'दिल्ली' ? 'नई दिल्ली' : $best;
        }
    }
    return site_name();
}

function slugify(string $text): string
{
    $text = hindi_to_roman(trim($text));
    if (function_exists('iconv')) {
        $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
        if ($converted !== false) {
            $text = $converted;
        }
    }
    $text = strtolower($text);
    $text = trim(preg_replace('/[^a-z0-9]+/', '-', $text) ?? '', '-');
    // Keep URLs short for search results: at most ~80 chars, cut on a word boundary.
    if (strlen($text) > 80) {
        $text = rtrim(substr($text, 0, (int) (strrpos(substr($text, 0, 81), '-') ?: 80)), '-');
    }
    return $text ?: 'item';
}

/** Plain-text excerpt of N words from (possibly HTML) content. */
/**
 * Short standfirst for story lists: the article's subtitle, or else the opening
 * words of its body text. Plain text (escape on output).
 */
function story_dek(array $a, int $words = 26): string
{
    $sub = trim((string) ($a['subtitle'] ?? ''));
    return excerpt($sub !== '' ? $sub : (string) ($a['content'] ?? ''), $words);
}

function excerpt(string $html, int $words = 28): string
{
    // Add a space before every tag so block text (e.g. </p><p>) doesn't run together.
    $text  = trim((string) preg_replace('/\s+/', ' ', strip_tags(str_replace('<', ' <', $html))));
    $parts = $text === '' ? [] : explode(' ', $text);
    if (count($parts) <= $words) {
        return $text;
    }
    return implode(' ', array_slice($parts, 0, $words)) . '…';
}

/** Human "x मिनट पहले" (Hindi relative time) from a datetime string. */
function time_ago(?string $datetime): string
{
    if (!$datetime) {
        return '';
    }
    $ts = strtotime($datetime);
    if ($ts === false) {
        return '';
    }
    $diff = time() - $ts;
    if ($diff < 60) {
        return 'just now';
    }
    if ($diff < 3600) {
        $m = (int) floor($diff / 60);
        return $m . ' minute' . ($m === 1 ? '' : 's') . ' ago';
    }
    if ($diff < 86400) {
        $h = (int) floor($diff / 3600);
        return $h . ' hour' . ($h === 1 ? '' : 's') . ' ago';
    }
    if ($diff < 604800) {
        $d = (int) floor($diff / 86400);
        return $d . ' day' . ($d === 1 ? '' : 's') . ' ago';
    }
    return date('M j, Y', $ts);
}

/**
 * date() with Hindi month / weekday names (digits stay Western).
 * English-order formats like 'M j, Y' are rewritten to Hindi order: "16 सितंबर 2026".
 */
function hindi_date(string $format, int $ts): string
{
    $format = strtr($format, [
        'F j, Y' => 'j F Y',
        'M j, Y' => 'j M Y',
        'F jS, Y' => 'j F Y',
        'M jS, Y' => 'j M Y',
    ]);
    $out = date($format, $ts);
    static $names = [
        'January' => 'जनवरी', 'February' => 'फ़रवरी', 'March' => 'मार्च', 'April' => 'अप्रैल',
        'May' => 'मई', 'June' => 'जून', 'July' => 'जुलाई', 'August' => 'अगस्त',
        'September' => 'सितंबर', 'October' => 'अक्टूबर', 'November' => 'नवंबर', 'December' => 'दिसंबर',
        'Jan' => 'जनवरी', 'Feb' => 'फ़रवरी', 'Mar' => 'मार्च', 'Apr' => 'अप्रैल',
        'Jun' => 'जून', 'Jul' => 'जुलाई', 'Aug' => 'अगस्त', 'Sep' => 'सितंबर',
        'Oct' => 'अक्टूबर', 'Nov' => 'नवंबर', 'Dec' => 'दिसंबर',
        'Monday' => 'सोमवार', 'Tuesday' => 'मंगलवार', 'Wednesday' => 'बुधवार', 'Thursday' => 'गुरुवार',
        'Friday' => 'शुक्रवार', 'Saturday' => 'शनिवार', 'Sunday' => 'रविवार',
        'Mon' => 'सोम', 'Tue' => 'मंगल', 'Wed' => 'बुध', 'Thu' => 'गुरु',
        'Fri' => 'शुक्र', 'Sat' => 'शनि', 'Sun' => 'रवि',
    ];
    return strtr($out, $names);
}

function fmt_date(?string $datetime, string $format = 'M j, Y'): string
{
    if (!$datetime) {
        return '';
    }
    $ts = strtotime($datetime);
    return $ts === false ? '' : date($format, $ts);
}

function setting(string $key, ?string $default = null): ?string
{
    return App\Settings::get($key, $default);
}

/**
 * Render an editable page body: substitute {{placeholders}} with live values so
 * static pages (Contact, About, policies) stay in sync with admin Settings.
 *
 * Supported tokens: {{site_name}}, {{site_url}}, {{year}}, {{contact_email}},
 * {{contact_ads_email}}, {{contact_general_email}}, {{contact_phone}}, {{contact_address}}, and the
 * generic {{setting:any_key}}. Injected values are HTML-escaped.
 */
function page_body(?string $html): string
{
    // Page text is editable by editors, so it is cleaned like article content (no scripts/handlers).
    $html = App\Html::clean((string) ($html ?? ''));
    if ($html === '' || !str_contains($html, '{{')) {
        return $html;
    }
    if (str_contains($html, '{{newsroom_team}}')) {
        // the newsroom list (Editorial Team page): built from the staff accounts, so it is never out of date
        $team = newsroom_team_html();
        $html = str_replace(['<p>{{newsroom_team}}</p>', '{{newsroom_team}}'], [$team, $team], $html);
    }
    $map = [
        '{{site_name}}'             => e(site_name()),
        '{{site_url}}'              => e(base_url()),
        '{{year}}'                  => date('Y'),
        '{{contact_email}}'         => e((string) setting('contact_email', '')),
        '{{contact_ads_email}}'     => e((string) setting('contact_ads_email', '')),
        '{{contact_general_email}}' => e((string) setting('contact_general_email', '')),
        '{{contact_phone}}'         => e((string) setting('contact_phone', '')),
        '{{contact_address}}'       => e(App\Organization::displayAddress()),
    ];
    $html = strtr($html, $map);
    // Generic {{setting:key}} — pull any site setting.
    return preg_replace_callback(
        '/\{\{\s*setting:([a-z0-9_]+)\s*\}\}/i',
        static fn (array $m): string => public_setting_key($m[1]) ? e((string) setting($m[1], '')) : '',
        $html
    ) ?? $html;
}

/**
 * {{newsroom_team}} in a page (the Editorial Team page): the Editor-in-Chief (Site Settings → Editor-in-Chief) and
 * the public authors who have published stories, each with their designation and story count, linked to their author
 * page. Only accounts and facts the newsroom entered are shown; nothing is listed when there is nothing to show.
 */
function newsroom_team_html(): string
{
    static $html = null;
    if ($html !== null) {
        return $html;
    }
    try {
        $people = App\Authors::directory('', 200, 0)['items'];
    } catch (\Throwable $e) {
        error_log('[newsroom_team] ' . $e->getMessage());
        $people = [];
    }
    $ed = trim((string) setting('editor_name', ''));
    $person = static function (array $u, string $role): string {
        $name = (string) $u['name'];
        $av = avatar_url((string) ($u['avatar'] ?? ''));
        $n = (int) ($u['stories'] ?? 0);
        $desig = trim((string) ($u['designation'] ?? ''));
        $sub = array_filter([$role !== '' && strcasecmp($role, $desig) !== 0 ? $role : '', $desig, $n > 0 ? number_format($n) . ' ' . ($n === 1 ? 'story' : 'stories') : '']);
        return '<li class="nt-p">' . ($av !== '' ? '<img src="' . e($av) . '" alt="" width="56" height="56" loading="lazy" decoding="async">' : '<span class="nt-i" aria-hidden="true">' . e(mb_strtoupper(mb_substr($name, 0, 1))) . '</span>')
            . '<span class="nt-tx"><a href="' . e(App\Authors::url((string) $u['author_slug'])) . '">' . e($name) . '</a>'
            . ($sub !== [] ? '<small>' . e(implode(' · ', $sub)) . '</small>' : '') . '</span></li>';
    };
    $lead = '';
    $rest = '';
    foreach ($people as $u) {
        if ($ed !== '' && $lead === '' && mb_strtolower(trim((string) $u['name'])) === mb_strtolower($ed)) {
            $lead = $person($u, 'Editor-in-Chief');
        } elseif ((int) ($u['stories'] ?? 0) > 0) {
            $rest .= $person($u, '');
        }
    }
    if ($lead === '' && $ed !== '') {
        $lead = '<li class="nt-p"><span class="nt-i" aria-hidden="true">' . e(mb_strtoupper(mb_substr($ed, 0, 1))) . '</span><span class="nt-tx"><strong>' . e($ed) . '</strong><small>Editor-in-Chief</small></span></li>';
    }
    $html = ($lead !== '' ? '<h2>Editor-in-Chief</h2><ul class="nt-list">' . $lead . '</ul>' : '')
        . ($rest !== '' ? '<h2>Reporters and writers</h2><ul class="nt-list">' . $rest . '</ul>' : '');
    return $html = $html !== '' ? '<div class="nt">' . $html . '</div>' : '';
}

/**
 * May {{setting:key}} in a page show this setting? Page bodies are written by editors (permission "pages"), who must
 * not be able to print secrets (VAPID private key, API keys, backup secrets, permissions) on a public page. Only
 * values that are public anyway: the site identity, contact details, social links, logos, editorial addresses.
 */
function public_setting_key(string $key): bool
{
    $key = strtolower($key);
    if (preg_match(App\Backup\Catalog::SECRET_PATTERN, $key) || preg_match('/(_private|_secret|_token|_key|_hash|_salt)$/', $key)) {
        return false;
    }
    return (bool) preg_match('/^(site_|contact_|social_|brand_|editorial_|newsroom_|footer_|copyright_|publisher_)/', $key)
        || in_array($key, ['default_meta_desc', 'default_og_image', 'og_default_image'], true);
}

/**
 * Like page_body() but for plain-text / attribute contexts (page titles, meta
 * descriptions) where the caller escapes the result. Same tokens, values NOT
 * HTML-escaped here to avoid double-escaping.
 */
function page_text(?string $s): string
{
    $s = (string) ($s ?? '');
    if ($s === '' || !str_contains($s, '{{')) {
        return $s;
    }
    $map = [
        '{{site_name}}'             => site_name(),
        '{{site_url}}'              => base_url(),
        '{{year}}'                  => date('Y'),
        '{{contact_email}}'         => (string) setting('contact_email', ''),
        '{{contact_ads_email}}'     => (string) setting('contact_ads_email', ''),
        '{{contact_general_email}}' => (string) setting('contact_general_email', ''),
        '{{contact_phone}}'         => (string) setting('contact_phone', ''),
        '{{contact_address}}'       => App\Organization::displayAddress(),
    ];
    $s = strtr($s, $map);
    return preg_replace_callback(
        '/\{\{\s*setting:([a-z0-9_]+)\s*\}\}/i',
        static fn (array $m): string => public_setting_key($m[1]) ? (string) setting($m[1], '') : '',
        $s
    ) ?? $s;
}

function current_user(): ?array
{
    return App\Auth::user();
}

function is_logged_in(): bool
{
    return App\Auth::check();
}

/**
 * srcset/sizes attributes for a library image: the responsive sizes recorded for it in the media
 * library (media_derivatives), else the legacy name-480/-800.webp copies next to pre-v2 uploads.
 * Returns '' when there are no smaller copies (the plain src is then the only candidate).
 */
function img_srcset(array|string $src, string $sizes = '100vw'): string
{
    static $memo = [];
    $url  = is_array($src) ? trim((string) ($src['featured_image'] ?? '')) : trim($src);
    $path = ltrim((string) parse_url($url, PHP_URL_PATH), '/');
    if (!str_starts_with($path, 'assets/uploads/') || str_contains($path, '..')) {
        return '';
    }
    if (!array_key_exists($path, $memo)) {
        $memo[$path] = '';
        $rows = [];
        try {
            $rows = App\Database::select(
                "SELECT d.url, d.width, d.kind, m.width AS full_w FROM media m JOIN media_derivatives d ON d.media_id = m.id
                  WHERE m.url = :u AND m.status = 'active' AND m.visibility = 'public' AND d.kind NOT IN ('avif', 'fallback') ORDER BY d.width",
                [':u' => $path]
            );
        } catch (Throwable) {
            $rows = [];
        }
        $parts = [];
        $full = 0;
        foreach ($rows as $r) {
            $full = (int) $r['full_w'];
            if ($r['kind'] !== 'optimized' && (int) $r['width'] < $full && is_file(APP_ROOT . '/' . $r['url'])) {
                $parts[(int) $r['width']] = '/' . $r['url'] . ' ' . (int) $r['width'] . 'w';
            }
        }
        if ($parts !== [] && $full > 0) {
            $parts[$full] = '/' . $path . ' ' . $full . 'w';
            ksort($parts);
            $memo[$path] = ' srcset="' . e(implode(', ', $parts)) . '"';
        } elseif ($rows === [] && preg_match('#^assets/uploads/([A-Za-z0-9_-]+)\.webp$#', $path, $m) && !preg_match('/-(?:' . implode('|', App\Media::VARIANT_WIDTHS) . ')$/', $m[1])) {
            $memo[$path] = (string) preg_replace('/ sizes="[^"]*"$/', '', legacy_srcset($m[1], $sizes));
        }
    }
    return $memo[$path] !== '' ? $memo[$path] . ' sizes="' . e($sizes) . '"' : '';
}

/** srcset for a pre-v2 upload in /assets/uploads with name-480/-800.webp copies (made on first use when possible). */
function legacy_srcset(string $stem, string $sizes): string
{
    static $made = 0;
    $dir  = APP_ROOT . '/assets/uploads/';
    $orig = $dir . $stem . '.webp';
    if (!is_file($orig)) {
        return '';
    }
    $missing = false;
    foreach (App\Media::VARIANT_WIDTHS as $vw) {
        $missing = $missing || !is_file($dir . $stem . '-' . $vw . '.webp');
    }
    if ($missing && $made < 4) {
        $made++;
        App\Media::makeVariants($orig);
    }
    $w = (int) (@getimagesize($orig)[0] ?? 0);
    if ($w <= 0) {
        return '';
    }
    $parts = [];
    foreach (App\Media::VARIANT_WIDTHS as $vw) {
        if (is_file($dir . $stem . '-' . $vw . '.webp')) {
            $parts[] = '/assets/uploads/' . $stem . '-' . $vw . '.webp ' . $vw . 'w';
        }
    }
    if ($parts === []) {
        return '';
    }
    $parts[] = '/assets/uploads/' . $stem . '.webp ' . $w . 'w';
    return ' srcset="' . e(implode(', ', $parts)) . '" sizes="' . e($sizes) . '"';
}

/** Featured image URL for an article, or a local SVG placeholder. */
function article_image(array $a, string $size = '600/400'): string
{
    $img = trim((string) ($a['featured_image'] ?? ''));
    if ($img !== '') {
        // make local relative paths root-relative so they work on /article/* & /category/* routes
        if ($img[0] !== '/' && !preg_match('#^(https?:)?//#i', $img)) {
            $img = '/' . ltrim($img, '/');
        }
        return $img;
    }
    return placeholder_img();
}

/** Inline SVG placeholder (renders without any network request). */
function placeholder_img(?string $label = null): string
{
    $label = $label ?? site_name();
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="660" height="420" viewBox="0 0 660 420">'
         . '<rect width="660" height="420" fill="#16181d"/><rect width="660" height="6" fill="#e5050a"/>'
         . '<text x="330" y="216" font-family="Arial,Helvetica,sans-serif" font-size="30" font-weight="bold" fill="#ffffff" text-anchor="middle">' . e($label) . '</text></svg>';
    return 'data:image/svg+xml,' . rawurlencode($svg);
}

/** Render a news card (used in grids). $variant: '' | 'compact'. */
function card(array $a, string $variant = ''): void
{
    include APP_ROOT . '/includes/partials/_card.php';
}

/** Compact number, e.g. 1234 → 1.2k, 1500000 → 1.5M. */
function num_short(int $n): string
{
    if ($n >= 999950) { // below this, the /1000 form would round up to a malformed "1,000k"
        return rtrim(rtrim(number_format($n / 1000000, 1, '.', ''), '0'), '.') . 'M';
    }
    if ($n >= 1000) {
        return rtrim(rtrim(number_format($n / 1000, 1, '.', ''), '0'), '.') . 'k';
    }
    return (string) $n;
}

/**
 * "Follow Us" app-icon links (YouTube, Facebook, X, Instagram, WhatsApp).
 * Each opens the platform page in a new tab. URLs come from site settings.
 * Pass 'sm' for the compact (header) size.
 */
function follow_icons(string $cls = ''): string
{
    $links = [
        ['fl-yt', setting('social_youtube', ''),   'YouTube',   'youtube'],
        ['fl-fb', setting('social_facebook', ''),  'Facebook',  'facebook'],
        ['fl-x',  setting('social_x', ''),         'X',         'x'],
        ['fl-ig', setting('social_instagram', ''), 'Instagram', 'instagram'],
        ['fl-wa', setting('social_whatsapp', ''),  'WhatsApp',  'whatsapp'],
        ['fl-tg', setting('social_telegram', ''),  'Telegram',  'telegram'],
        ['fl-in', setting('social_linkedin', ''),  'LinkedIn',  'linkedin'],
    ];
    $site = site_name();
    $out = '<span class="dyn-follow' . ($cls !== '' ? ' ' . $cls : '') . '">';
    foreach ($links as [$c, $url, $label, $ic]) {
        $url = safe_http_url((string) $url);
        if ($c === 'fl-wa' && $url === '') {   // no WhatsApp link set → chat with the newsroom number
            $digits = ltrim(phone_list((string) setting('contact_phone', ''))[0][1] ?? '', '+');
            $url = $digits !== '' ? 'https://wa.me/' . $digits : '';
        }
        if ($url === '') {                     // no (valid) link for this platform → no icon
            continue;
        }
        $out .= '<a class="fl ' . $c . '" target="_blank" rel="noopener me" href="' . e($url) . '" aria-label="' . e($site) . ' on ' . $label . ' (opens in a new tab)" title="' . $label . '">'
              . icon($ic) . '</a>';
    }
    return $out . '</span>';
}

/**
 * Social-link icons for a team member card. Renders only the links that are set,
 * each opening in a new tab (email becomes a mailto: link). Returns '' if none.
 */
function team_social_icons(array $m): string
{
    $map = [
        'social_twitter'   => ['X / Twitter', 'tw',   'x'],
        'social_facebook'  => ['Facebook',    'fb',   'facebook'],
        'social_instagram' => ['Instagram',   'ig',   'instagram'],
        'social_linkedin'  => ['LinkedIn',    'in',   'linkedin'],
        'social_youtube'   => ['YouTube',     'yt',   'youtube'],
        'social_website'   => ['Website',     'web',  'globe'],
        'email'            => ['Email',       'mail', 'mail'],
    ];
    $out = '';
    foreach ($map as $key => [$label, $cls, $ic]) {
        $val = trim((string) ($m[$key] ?? ''));
        if ($val === '') {
            continue;
        }
        $href = $key === 'email' ? 'mailto:' . $val : $val;
        $tab  = $key === 'email' ? '' : ' target="_blank" rel="noopener"';
        $out .= '<a class="ts ts-' . $cls . '" href="' . e($href) . '"' . $tab
              . ' aria-label="' . $label . '" title="' . $label . '">' . icon($ic) . '</a>';
    }
    return $out === '' ? '' : '<div class="team-social">' . $out . '</div>';
}

/**
 * Just the brand share buttons (Facebook, X, WhatsApp, Copy link, Share).
 * Share links carry the article URL, so platforms pull its og:image.
 */
function share_buttons(array $a): string
{
    // The article's canonical URL: platforms fetch it and read its og:title / og:description / og:image.
    $url  = App\Seo::canonical(article_url((string) $a['slug']));
    $eu   = rawurlencode($url);
    $etxt = rawurlencode(App\Seo::plain((string) ($a['title'] ?? '')));
    $links = [
        ['cs-fb', 'https://www.facebook.com/sharer/sharer.php?u=' . $eu, 'Facebook', 'facebook'],
        ['cs-x',  'https://twitter.com/intent/tweet?url=' . $eu . '&text=' . $etxt, 'X', 'x'],
        ['cs-wa', 'https://api.whatsapp.com/send?text=' . $etxt . '%20' . $eu, 'WhatsApp', 'whatsapp'],
        ['cs-tg', 'https://t.me/share/url?url=' . $eu . '&text=' . $etxt, 'Telegram', 'telegram'],
        ['cs-in', 'https://www.linkedin.com/sharing/share-offsite/?url=' . $eu, 'LinkedIn', 'linkedin'],
    ];
    $out = '<span class="card-share" data-id="' . (int) ($a['id'] ?? 0) . '" role="group" aria-label="Share">';
    foreach ($links as [$cls, $href, $label, $ic]) {
        $out .= '<a class="cs ' . $cls . '" target="_blank" rel="noopener nofollow" href="' . e($href) . '" title="Share on ' . $label . '" aria-label="Share on ' . $label . ' (opens in a new tab)">' . icon($ic) . '</a>';
    }
    return $out
        . '<button type="button" class="cs cs-cp" data-share-url="' . e($url) . '" title="Copy link" aria-label="Copy link">' . icon('copy') . '</button>'
        . '<button type="button" class="cs cs-sh" data-share-url="' . e($url) . '" data-share-title="' . e((string) ($a['title'] ?? '')) . '" title="Share" aria-label="Share">' . icon('share') . '</button>'
        . '</span>';
}

/** Just the view/like/comment stat icons (the inner span; no share buttons). */
function stat_icons(array $a, bool $showViews = false): string
{
    $icEye   = icon('eye');
    $icHeart = icon('heart');
    $icCmt   = icon('comment');

    $id     = (int) ($a['id'] ?? 0);
    $liked  = $id > 0 && in_array($id, $_SESSION['liked'] ?? [], true);
    $cmtUrl = article_url((string) ($a['slug'] ?? '')) . '#comments';

    $viewsHtml = $showViews
        ? '<span title="' . e(number_format((int) ($a['views'] ?? 0)) . ' views') . '">' . $icEye . '<i class="n">' . e(num_short((int) ($a['views'] ?? 0))) . '</i></span>'
        : '';

    return '<span class="card-stats">'
        . $viewsHtml
        . '<button type="button" class="cs-like' . ($liked ? ' liked' : '') . '" data-id="' . $id . '" title="' . e(number_format((int) ($a['likes'] ?? 0)) . ' likes') . '" aria-label="Like this story">' . $icHeart . '<i class="n">' . e(num_short((int) ($a['likes'] ?? 0))) . '</i></button>'
        . '<a class="cs-cmt" href="' . e($cmtUrl) . '" title="' . e(number_format((int) ($a['comment_count'] ?? 0)) . ' comments') . '" aria-label="Read comments">' . $icCmt . '<i class="n">' . e(num_short((int) ($a['comment_count'] ?? 0))) . '</i></a>'
        . '</span>';
}

/** Card footer with the stat icons only (no share buttons). */
function stat_row(array $a): string
{
    return '<div class="card-foot card-foot--stats">' . stat_icons($a) . '</div>';
}

/**
 * Render an advertisement for a placement, served from the DB.
 * Falls back to a sized placeholder when no active ad exists.
 */
/** Split an ad's image field (one URL per line) into a clean list of URLs. */
function ad_images(array $ad): array
{
    return array_values(array_filter(array_map('trim', preg_split('/[\r\n]+/', (string) ($ad['image'] ?? '')) ?: [])));
}

/** One ad <img>, optionally wrapped in the ad's target link. */
function ad_img_link(string $src, string $url, string $alt): string
{
    $dims = seo_img_dims($src);   // real size of local files, so the slot keeps its space while loading (no layout shift)
    $img = '<img loading="lazy" decoding="async" src="' . e(local_asset_version($src)) . '"'
         . ($dims ? ' width="' . $dims[0] . '" height="' . $dims[1] . '"' : '') . ' alt="' . e($alt)
         . '" title="' . e($alt) . '" style="max-width:100%;height:auto;display:block;margin:0 auto">';
    return $url !== ''
        ? '<a href="' . e($url) . '" target="_blank" rel="noopener sponsored">' . $img . '</a>'
        : $img;
}

/**
 * Append "?v=<file mtime>" to a root-relative local asset path so the browser drops any
 * cached copy the moment the file on disk is replaced (an admin re-uploading an ad image,
 * for instance). External/absolute URLs are returned unchanged.
 */
function local_asset_version(string $path): string
{
    if ($path === '' || preg_match('#^(https?:)?//#i', $path)) {
        return $path;
    }
    $mtime = @filemtime(APP_ROOT . '/' . ltrim($path, '/'));
    return $mtime ? $path . (str_contains($path, '?') ? '&' : '?') . 'v=' . $mtime : $path;
}

/** Wrap pre-rendered slide HTML in a fading slider (or return as-is when single). */
function ad_build_slider(array $slides): string
{
    if ($slides === []) { return ''; }
    if (count($slides) === 1) { return $slides[0]; }
    $html = '';
    foreach ($slides as $i => $s) {
        $html .= '<div class="ad-slide' . ($i === 0 ? ' active' : '') . '">' . $s . '</div>';
    }
    return '<div class="ad-slider">' . $html . '</div>';
}

/** Render a single ad — raw html_code, one image, or a SLIDER of its multiple images. */
function ad_render(array $ad): string
{
    if (!empty($ad['html_code'])) {
        return (string) $ad['html_code']; // raw admin-entered ad code (trusted)
    }
    $url = (string) ($ad['target_url'] ?? '');
    $alt = (string) ($ad['title'] ?? 'Advertisement');
    $slides = array_map(static fn (string $src): string => ad_img_link($src, $url, $alt), ad_images($ad));
    return $slides === [] ? ad_img_link('', $url, $alt) : ad_build_slider($slides);
}

/**
 * Render the ads for a placement. Every image across the active ads (one ad can carry
 * several) rotates together as a single fading slider. Falls back to a placeholder.
 */
function ad_slot(string $placement, string $fallbackSize = '970x90'): string
{
    // Settings → Integrations & Monetization → Advertising decides (global switch, story / category exclusions,
    // devices, priority, AdSense units); '' when nothing is shown here
    return App\Integrations\Render::ad($placement);
}

/**
 * A labelled advertisement block for a placement ('' when nothing is shown there). $class: "ad-slot ad-inline"
 * inside a story column, "dyn-widget ad-slot" in a sidebar, "wrap tp-ad" full width.
 */
function ad_block(string $placement, string $ariaLabel, string $class = 'ad-slot ad-inline'): string
{
    $html = ad_slot($placement);
    if ($html === '') {
        return '';
    }
    $label = mb_substr(trim(strip_tags(App\Integrations\Config::get('int_ads_label'))), 0, 40);
    return '<aside class="' . e($class) . '" aria-label="' . e($ariaLabel) . '">' . ($label !== '' ? '<span class="ad-tag" aria-hidden="true">' . e($label) . '</span>' : '') . $html . '</aside>';
}

/** Card footer: view / like / comment counts on the left, share buttons on the right. */
function share_row(array $a): string
{
    return '<div class="card-foot card-foot--share-only">' . share_buttons($a) . '</div>';
}

/**
 * Visible breadcrumb from the SAME array the SEO engine turns into BreadcrumbList JSON-LD
 * ($meta['breadcrumbs'] = [[name, url], …]), so the two can never disagree. Last item = current page.
 */
function breadcrumb_html(array $crumbs, string $class = 'dyn-breadcrumb'): string
{
    if (count($crumbs) < 2) {
        return '';
    }
    $last = count($crumbs) - 1;
    $out  = '<nav class="' . e($class) . '" aria-label="Breadcrumb"><ol>';
    foreach (array_values($crumbs) as $i => [$name, $url]) {
        $out .= '<li>' . ($i < $last
            ? '<a href="' . e((string) $url) . '">' . e((string) $name) . '</a>'
            : '<span aria-current="page">' . e(App\Seo::trim((string) $name, 70)) . '</span>') . '</li>';
    }
    return $out . '</ol></nav>';
}

/**
 * Table of contents for long articles: gives each <h2> a stable id and returns the list.
 * Only built when the story has at least $minHeadings H2 sections and $minWords words.
 * @return array{html:string,toc:list<array{id:string,text:string}>}
 */
function article_toc(string $html, int $minHeadings = 3, int $minWords = 600): array
{
    if (substr_count(strtolower($html), '<h2') < $minHeadings || text_word_count($html) < $minWords) {
        return ['html' => $html, 'toc' => []];
    }
    $toc  = [];
    $used = [];
    // H2 sections with their H3 sub-sections; every heading gets a unique id (existing ids are kept)
    $html = (string) preg_replace_callback('#<h([23])(\s[^>]*)?>(.*?)</h\1>#is', static function (array $m) use (&$toc, &$used): string {
        $text = App\Seo::plain($m[3]);
        if ($text === '') {
            return $m[0];
        }
        $attrs = $m[2] ?? '';
        if (preg_match('/\bid\s*=\s*"([^"]+)"/i', $attrs, $idm) && !isset($used[$idm[1]])) {
            $id = $idm[1];
        } else {
            $attrs = (string) preg_replace('/\s\bid\s*=\s*"[^"]*"/i', '', $attrs);
            $id = slugify($text) ?: 'section';
            $base = $id;
            $n = 2;
            while (isset($used[$id])) { $id = $base . '-' . $n++; }
            $attrs .= ' id="' . e($id) . '"';
        }
        $used[$id] = true;
        if ($m[1] === '2') {
            $toc[] = ['id' => $id, 'text' => $text, 'sub' => []];
        } elseif ($toc !== []) {
            $toc[count($toc) - 1]['sub'][] = ['id' => $id, 'text' => $text];
        }
        return '<h' . $m[1] . $attrs . '>' . $m[3] . '</h' . $m[1] . '>';
    }, $html);
    return ['html' => $html, 'toc' => count($toc) >= $minHeadings ? $toc : []];
}

/**
 * Pixel size of a local picture (cached in storage/cache/img_dims.json). Returns [w, h] or null for
 * pictures that are not files of this site (other hosts, data: URIs, SVG ...).
 *
 * @return array{0:int,1:int}|null
 */
function seo_img_dims(string $src): ?array
{
    static $cache = null, $dirty = false;
    $file = APP_ROOT . '/storage/cache/img_dims.json';
    if ($cache === null) {
        $raw   = is_file($file) ? @file_get_contents($file) : '';
        $cache = ($raw !== '' && $raw !== false && is_array($j = json_decode($raw, true))) ? $j : [];
    }
    if ($src === '') {                      // flush request (end of page): save new sizes once
        if ($dirty) {
            @file_put_contents($file, json_encode($cache), LOCK_EX);
            $dirty = false;
        }
        return null;
    }
    // Same-site absolute URL → root-relative path; anything else is not ours.
    $path = $src;
    if (preg_match('#^(?:https?:)?//([^/]+)(/.*)$#i', $src, $m)) {
        $host = (string) parse_url(base_url(), PHP_URL_HOST);
        if (strcasecmp($m[1], $host) !== 0) {
            return null;
        }
        $path = $m[2];
    }
    $path = (string) parse_url($path, PHP_URL_PATH);
    if ($path === '' || $path[0] !== '/' || str_contains($path, '..') || !preg_match('#\.(jpe?g|png|webp|gif)$#i', $path)) {
        return null;
    }
    $abs = APP_ROOT . $path;
    $mt  = (int) @filemtime($abs);
    if ($mt === 0) {
        return null;
    }
    $hit = $cache[$path] ?? null;
    if (is_array($hit) && ($hit[2] ?? 0) === $mt) {
        return [(int) $hit[0], (int) $hit[1]];
    }
    $d = @getimagesize($abs);
    if (!$d || $d[0] < 1 || $d[1] < 1) {
        return null;
    }
    $cache[$path] = [(int) $d[0], (int) $d[1], $mt];
    $dirty = true;
    return [(int) $d[0], (int) $d[1]];
}

/**
 * Page post-processing for speed (Core Web Vitals), used as an output-buffer callback by the shared header:
 *  - the first lazy <img> is on screen at once, so it loads eagerly with high priority (LCP);
 *  - every local <img> without a size gets width/height, so the page does not jump while pictures load (CLS).
 */
function seo_eager_first_image(string $html): string
{
    if (stripos($html, '<img') === false) {
        return $html;
    }
    $out = preg_replace('/<img\s+loading="lazy"(\s+decoding="async")?/i', '<img fetchpriority="high"', $html, 1);
    $html = $out ?? $html;
    $sized = preg_replace_callback(
        '/<img\b([^>]*)>/i',
        static function (array $m): string {
            $attrs = $m[1];
            if (preg_match('/\b(?:width|height)\s*=/i', $attrs) || !preg_match('/\bsrc\s*=\s*"([^"]+)"/i', $attrs, $s)) {
                return $m[0];
            }
            $dims = seo_img_dims(html_entity_decode($s[1], ENT_QUOTES));
            return $dims ? '<img width="' . $dims[0] . '" height="' . $dims[1] . '"' . $attrs . '>' : $m[0];
        },
        $html
    );
    seo_img_dims('');
    return $sized ?? $html;
}

/**
 * The Google tag (gtag.js) for pages that do not use the shared header (e.g. the web-story viewer).
 * Analytics (ga_measurement_id) and Ads (google_ads_id) share one script; each ID is configured once in
 * Admin > Site Settings > Tracking & Analytics. Returns '' when no ID is set.
 */
function google_tag_html(): string
{
    if (!App\Integrations\Config::gaOn() && App\Integrations\Config::adsId() === '') {
        return '';                                     // Analytics turned off in Integrations & Monetization
    }
    $ids = [];
    foreach (['ga_measurement_id', 'google_ads_id'] as $k) {
        $v = preg_replace('/[^A-Za-z0-9\-]/', '', (string) setting($k, ''));
        if ($v !== '' && !in_array($v, $ids, true)) {
            $ids[] = $v;
        }
    }
    if ($ids === []) {
        return '';
    }
    $out = '<!-- Google tag (gtag.js) -->' . "
"
         . '<script async src="https://www.googletagmanager.com/gtag/js?id=' . $ids[0] . '"></script>' . "
"
         . "<script>
  window.dataLayer = window.dataLayer || [];
  function gtag(){dataLayer.push(arguments);}
  gtag('js', new Date());
";
    foreach ($ids as $id) {
        $out .= "  gtag('config', '" . $id . "');
";
    }
    return $out . "</script>
";
}

/**
 * Review queue actions (All News + Verify News): approve, approve & publish, reject with a note.
 * Returns the flash message. All checks happen in App\Workflow::apply().
 */
function admin_review_action(int $id, string $action, string $note = ''): string
{
    if ($id <= 0) {
        return 'Story not found.';
    }
    try {
        switch ($action) {
            case 'approve':
                App\Workflow::apply($id, 'approve');
                return 'Approved. Schedule or publish it from the editor.';
            case 'approve_publish':
                App\Workflow::apply($id, 'approve');
                App\Workflow::apply($id, 'publish');
                return 'Approved and published.';
            case 'reject':
                App\Workflow::apply($id, 'reject', ['note' => $note]);
                return 'Returned to the writer with your note.';
        }
    } catch (RuntimeException $e) {
        return $e->getMessage();
    }
    return 'Unknown action.';
}

/** Approve / approve & publish / reject (asks for a reason) buttons for one pending story. */
function review_buttons(int $id, string $field = 'action'): string
{
    $f = static fn (string $value, string $cls, string $icon, string $label, string $extra = ''): string =>
        '<form method="post" style="display:inline">' . csrf_field() . '<input type="hidden" name="id" value="' . $id . '">'
        . ($value === 'reject' ? '<input type="hidden" name="note" value="">' : '')
        . '<button type="submit" name="' . e($field) . '" value="' . $value . '" class="' . $cls . '" title="' . e($label) . '" aria-label="' . e($label) . '"' . $extra . '>'
        . '<i class="fa-solid ' . $icon . '" aria-hidden="true"></i></button></form>';
    $out = $f('approve', 'ok', 'fa-check', 'Approve');
    if (App\Auth::can('publish')) {
        $out .= $f('approve_publish', 'ok', 'fa-globe', 'Approve and publish now', ' data-confirm="Approve and publish this story now?"');
    }
    return $out . $f('reject', 'del', 'fa-xmark', 'Reject with a reason', ' data-prompt="Why are you rejecting this story? The writer will see this note." data-prompt-field="note"');
}

/**
 * Shared presentation of the XML sitemaps: the CSS and the brand header used by both the XSL stylesheet
 * (/sitemap.xsl, applied to every sitemap file) and the HTML view (/sitemap/). Plain CSS without "<" or "&",
 * so it can sit inside the XSL document as is.
 */
/** Stylesheet URL of the interface font for the sitemap pages (tables and labels only, so no editorial font). */
function sitemap_font_href(): string
{
    return 'https://fonts.googleapis.com/css2?family=Montserrat:wght@400..700&display=swap';
}

function sitemap_css(): string
{
    $c = (string) setting('brand_color', '');
    $c = preg_match('/^#[0-9a-fA-F]{3}([0-9a-fA-F]{3})?$/', $c) ? $c : '#1f4b99';
    return '*{box-sizing:border-box}html{-webkit-text-size-adjust:100%}'
        . 'body{margin:0;background:#fff;color:#1f1f1f;font:15px/1.55 "Montserrat",system-ui,-apple-system,"Segoe UI",Roboto,"Noto Sans","Helvetica Neue",Arial,sans-serif}'
        . 'a{color:' . $c . ';text-decoration:underline;text-underline-offset:.2em;text-decoration-thickness:1px}'
        . 'a:hover,a:focus-visible{text-decoration-thickness:2px}a:focus-visible{outline:2px solid ' . $c . ';outline-offset:2px}'
        . 'td a,dd a{text-decoration:none}td a:hover,td a:focus-visible,dd a:hover{text-decoration:underline}'
        // touch screens: links at least 24 px tall (inline vertical padding enlarges the target, the text stays put)
        . '@media (pointer:coarse){td a,dd a,footer a{padding-block:4px}}'
        . '.sr-only{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}'
        . '.skip{position:absolute;left:8px;top:-60px;padding:8px 12px;background:#1f1f1f;color:#fff}.skip:focus{top:8px}'
        . '.wrap{max-width:1200px;margin:0 auto;padding:0 20px}'
        . '.hd{border-bottom:1px solid #e5e5e5}.hd .wrap{display:flex;align-items:center;min-height:72px}'
        . '.brand{display:inline-flex;align-items:center;min-height:44px;color:#1f1f1f;text-decoration:none;font-size:18px;font-weight:700;letter-spacing:-.01em}'
        . '.brand:hover{text-decoration:none}.brand img{display:block;width:auto;height:32px;max-width:min(240px,70vw)}'
        . '.intro{padding:24px 0 0}.ttl{margin:0;font-size:24px;line-height:1.25;font-weight:700;letter-spacing:-.01em}'
        . '.intro p{margin:8px 0 0;max-width:72ch;color:#555}.intro p a{overflow-wrap:anywhere}'
        . 'dl.meta{display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));margin:20px 0 0;border:1px solid #e5e5e5}'
        . 'dl.meta div{min-width:0;margin:0 -1px -1px 0;padding:12px 16px;border-right:1px solid #e5e5e5;border-bottom:1px solid #e5e5e5}'
        . 'dl.meta dt{font-size:12px;font-weight:600;letter-spacing:.06em;text-transform:uppercase;color:#595959}'
        . 'dl.meta dd{margin:2px 0 0;font-weight:600;overflow-wrap:anywhere}'
        . '.back{display:inline-flex;align-items:center;min-height:44px;margin-top:8px;font-size:14px}'
        // the table: a real table at every width, scrolling inside its own box on narrow screens
        // scroll shadows: a soft edge on the side with more columns, gone at the end (background-attachment: local
        // covers it there); no script
        . '.tbl{margin:24px 0 32px;overflow-x:auto;-webkit-overflow-scrolling:touch;'
        . 'background:linear-gradient(to right,#fff 30%,rgba(255,255,255,0)) 0 0/40px 100% no-repeat local,'
        . 'linear-gradient(to left,#fff 30%,rgba(255,255,255,0)) 100% 0/40px 100% no-repeat local,'
        . 'radial-gradient(farthest-side at 0 50%,rgba(0,0,0,.16),rgba(0,0,0,0)) 0 0/14px 100% no-repeat scroll,'
        . 'radial-gradient(farthest-side at 100% 50%,rgba(0,0,0,.16),rgba(0,0,0,0)) 100% 0/14px 100% no-repeat scroll}'
        . '.tbl tbody tr:hover td{background:rgba(0,0,0,.025)}'
        . '.tbl:focus-visible{outline:2px solid ' . $c . ';outline-offset:2px}'
        . 'table{width:100%;min-width:640px;border-collapse:collapse;font-size:14px;font-variant-numeric:tabular-nums}'
        . 'caption{padding:0 0 8px;text-align:left;font-size:13px;color:#555}'
        . 'th,td{padding:10px 12px;text-align:left;vertical-align:top}'
        . 'th{border-bottom:2px solid #1f1f1f;font-size:12px;font-weight:600;letter-spacing:.04em;text-transform:uppercase;color:#444;white-space:nowrap}'
        . 'td{border-bottom:1px solid #e5e5e5}tbody tr:hover td{background:#fafafa}'
        . '.n{width:1%;padding-right:16px;text-align:right;white-space:nowrap;color:#636363}'   // never wraps: 10, 100, 10,000
        . '.u{min-width:18em;overflow-wrap:anywhere}'                                                // only URLs may break anywhere
        . '.d{width:1%;white-space:nowrap}.c{min-width:10em}.tz,.na{color:#636363}'
        . '.sub{display:block;margin-top:4px;font-size:13px;color:#555;overflow-wrap:anywhere}'
        . '.imgs{display:flex;flex-wrap:wrap;gap:6px;margin:6px 0 0;padding:0;list-style:none}'
        . '.imgs a{display:block;width:72px;height:48px;border:1px solid #e5e5e5;background:#f5f5f5}.imgs img{display:block;width:100%;height:100%;object-fit:cover}'
        . '.pill{display:inline-block;padding:0 6px;border:1px solid #cfcfcf;font-size:12px;color:#444}'
        . '.pager{display:flex;flex-wrap:wrap;gap:4px;margin:0 0 32px}'
        . '.pager a,.pager span{display:inline-flex;align-items:center;justify-content:center;min-width:40px;height:40px;padding:0 10px;border:1px solid #cfcfcf;font-size:14px;text-decoration:none}'
        . '.pager span{background:#1f1f1f;border-color:#1f1f1f;color:#fff}'
        . '.ft{border-top:1px solid #e5e5e5;padding:16px 0 32px;font-size:13px;color:#595959}.ft p{margin:4px 0}'
        . '@media (max-width:767px){.wrap{padding:0 16px}.hd .wrap{min-height:60px}.ttl{font-size:20px}.brand img{height:28px}'
        // phones: the URL column gets the width; a date may break between day and time (the day itself stays whole)
        . 'table{min-width:0}th,td{padding:9px 8px}.n{padding-right:10px}.u{min-width:9em}.d{white-space:normal;min-width:5.6em}.d time{display:inline}.c{min-width:6em}'
        . 'th.d{white-space:nowrap}}';
}

/**
 * The sitemap header brand: the site logo when one is configured (its alt text is the site name), otherwise the
 * site name as text, never both. $xml = true for the XSL stylesheet (self-closing tags).
 */
function sitemap_brand(bool $xml = false): string
{
    $name = site_name();
    $logo = site_logo();
    $href = App\Seo::origin() . '/';
    $esc = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ($xml ? ENT_XML1 : ENT_HTML5), 'UTF-8');
    $inner = $logo !== ''
        ? '<img src="' . $esc(App\Seo::abs($logo)) . '" alt="' . $esc($name) . '" height="32"' . ($xml ? '/>' : '>')
        : $esc($name);
    return '<a class="brand" href="' . $esc($href) . '">' . $inner . '</a>';
}
