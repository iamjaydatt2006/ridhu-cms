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

/** A value from config/brand.php - the one place that defines the portal's identity. */
function brand(string $key, string $default = ''): string
{
    return App\Settings::brand($key, $default);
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
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host   = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
        // Only trust the Host header if it's a known host — a forged Host must not poison
        // generated links / canonicals (Host-header injection).
        $allowed = array_map('strtolower', (array) config('app.allowed_hosts', ['localhost', '127.0.0.1', brand('domain', 'blueticknews.com'), 'www.' . brand('domain', 'blueticknews.com')]));
        $bare    = strtolower(explode(':', $host)[0]);
        if (!in_array($bare, $allowed, true) && !str_starts_with($bare, '192.168.')) {
            $host = (string) config('app.canonical_host', brand('domain', 'blueticknews.com'));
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
            'img/logo.webp' => 'logo', 'img/logo.png' => 'logo_png', 'img/logo-light.webp' => 'logo_light',
            'img/favicon-192.png' => 'favicon', 'img/apple-touch-icon.png' => 'apple_touch', 'img/og-cover.jpg' => 'og_image',
        ];
        $b = isset($map[$fallbackAsset]) ? brand($map[$fallbackAsset]) : '';
        $path = $b !== '' ? $b : $fallbackAsset;
        // ?v= changes whenever the file is replaced, so browsers and the CDN drop the old logo
        $mtime = @filemtime(APP_ROOT . '/assets/' . $path);
        return asset($path) . ($mtime ? '?v=' . $mtime : '');
    }
    if (preg_match('#^(https?:)?//#i', $v) || $v[0] === '/') {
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

function article_url(string $slug): string
{
    return base_url('article/' . rawurlencode($slug));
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

/** Public page of a tag, e.g. /tag/barish (the slug is made from the tag name). */
function tag_url(string $name): string
{
    return base_url('tag/' . rawurlencode(slugify($name)));
}

function author_url(string $username): string
{
    return base_url('author/' . rawurlencode($username));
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
    return '<p class="pg-summary" aria-live="polite">Showing ' . number_format($pg['from']) . '&ndash;' . number_format($pg['to'])
        . ' of ' . number_format($pg['total']) . ' ' . e($noun) . '</p>';
}

/**
 * Load More button for public lists: progressive enhancement over the numbered pager.
 * JS fetches $nextUrl with partial=1 and appends the returned cards to [data-feed].
 */
function load_more(int $page, int $pages, callable $url): string
{
    if ($page >= $pages) {
        return '';
    }
    return '<div class="load-more" data-load-more hidden><button type="button" class="btn-more" data-next="' . e($url($page + 1)) . '" data-page="' . $page . '" data-pages="' . $pages . '">'
        . '<span class="lm-tx">Load more stories</span></button><p class="lm-status sr-only" role="status" aria-live="polite"></p></div>';
}

/** Darken (factor<1) or lighten (factor>1) a #hex colour; returns #rrggbb. */
function shade(string $hex, float $factor): string
{
    $hex = ltrim(trim($hex), '#');
    if (strlen($hex) === 3) {
        $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
    }
    if (!preg_match('/^[0-9a-fA-F]{6}$/', $hex)) {
        return '#e5050a';
    }
    $r = (int) max(0, min(255, round(hexdec(substr($hex, 0, 2)) * $factor)));
    $g = (int) max(0, min(255, round(hexdec(substr($hex, 2, 2)) * $factor)));
    $b = (int) max(0, min(255, round(hexdec(substr($hex, 4, 2)) * $factor)));
    return sprintf('#%02x%02x%02x', $r, $g, $b);
}

/** Mix a #hex colour toward a target hex by $ratio (0..1); e.g. toward #fff for a soft tint. */
function tint(string $hex, string $target, float $ratio): string
{
    $parse = static function (string $h): ?array {
        $h = ltrim(trim($h), '#');
        if (strlen($h) === 3) { $h = $h[0] . $h[0] . $h[1] . $h[1] . $h[2] . $h[2]; }
        return preg_match('/^[0-9a-fA-F]{6}$/', $h)
            ? [hexdec(substr($h, 0, 2)), hexdec(substr($h, 2, 2)), hexdec(substr($h, 4, 2))]
            : null;
    };
    $a = $parse($hex);
    $b = $parse($target);
    if ($a === null || $b === null) {
        return '#e5050a';
    }
    $ratio = max(0.0, min(1.0, $ratio));
    $mix = static fn (int $x, int $y): int => (int) round($x + ($y - $x) * $ratio);
    return sprintf('#%02x%02x%02x', $mix($a[0], $b[0]), $mix($a[1], $b[1]), $mix($a[2], $b[2]));
}

/**
 * Admin-managed colour theme as a <style> block — the single source of truth for
 * the PUBLIC site AND the ADMIN panel. Reads the Branding settings (Primary
 * brand / Button / Icon colours), derives dark + soft shades, and overrides the
 * shared CSS custom properties (--brand, --btn, --icon, …). Button & Icon fall
 * back to the brand colour when their own value is blank. Returns '' when no
 * colour is configured (both keep their bundled default palette).
 */
function brand_theme_css(): string
{
    $vhex = static fn ($c): string => (is_string($c) && preg_match('/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', trim($c)))
        ? strtolower(trim($c)) : '';
    $brandCol = $vhex(setting('brand_color', ''));
    $btnCol   = $vhex(setting('button_color', '')) ?: $brandCol;
    $iconCol  = $vhex(setting('icon_color', '')) ?: $brandCol;
    $menuCol  = $vhex(setting('menu_bar_color', ''));
    $footCol  = $vhex(setting('footer_color', ''));
    $headCol  = $vhex(setting('heading_color', ''));
    if ($brandCol === '' && $btnCol === '' && $iconCol === '' && $menuCol === '' && $footCol === '' && $headCol === '') {
        return '';
    }
    $d = [];
    if ($brandCol !== '') {
        $d[] = '--brand:' . $brandCol;
        $d[] = '--brand-dark:' . shade($brandCol, 0.82);
        $d[] = '--brand-soft:' . tint($brandCol, '#ffffff', 0.88);
    }
    if ($btnCol !== '') {
        $bd = shade($btnCol, 0.82);
        $d[] = '--btn:' . $btnCol;   $d[] = '--btn-dark:' . $bd;
        $d[] = '--livetv:' . $btnCol; $d[] = '--livetv-dark:' . $bd;
    }
    if ($iconCol !== '') {
        $d[] = '--icon:' . $iconCol;
    }
    if ($menuCol !== '') {
        $d[] = '--menu-bg:' . $menuCol;
    }
    if ($footCol !== '') {
        $d[] = '--footer-bg:' . $footCol;
    }
    $css = '<style>:root{' . implode(';', $d) . ';}';
    // Heading text colour applies to the light theme only — dark mode keeps its light headings.
    if ($headCol !== '') {
        $css .= ':root:not([data-theme="dark"]){--heading:' . $headCol . ';}';
    }
    if ($brandCol !== '') {
        $css .= ':root[data-theme="dark"]{--brand-soft:' . tint($brandCol, '#16181d', 0.80) . ';}';
    }
    return $css . '</style>';
}

/** Per-session CSRF token (created lazily). */
function csrf_token(): string
{
    if (empty($_SESSION['_csrf'])) {
        $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['_csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

/** Constant-time CSRF token comparison. */
function csrf_verify(?string $token): bool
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

#[\JetBrains\PhpStorm\NoReturn]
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
    return (string) setting('site_name', 'Blue Tick News');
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
    $map = [
        '{{site_name}}'             => e((string) setting('site_name', (string) config('app.name', ''))),
        '{{site_url}}'              => e(base_url()),
        '{{year}}'                  => date('Y'),
        '{{contact_email}}'         => e((string) setting('contact_email', '')),
        '{{contact_ads_email}}'     => e((string) setting('contact_ads_email', '')),
        '{{contact_general_email}}' => e((string) setting('contact_general_email', '')),
        '{{contact_phone}}'         => e((string) setting('contact_phone', '')),
        '{{contact_address}}'       => e((string) setting('contact_address', '')),
    ];
    $html = strtr($html, $map);
    // Generic {{setting:key}} — pull any site setting.
    return preg_replace_callback(
        '/\{\{\s*setting:([a-z0-9_]+)\s*\}\}/i',
        static fn (array $m): string => e((string) setting($m[1], '')),
        $html
    ) ?? $html;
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
        '{{site_name}}'             => (string) setting('site_name', (string) config('app.name', '')),
        '{{site_url}}'              => base_url(),
        '{{year}}'                  => date('Y'),
        '{{contact_email}}'         => (string) setting('contact_email', ''),
        '{{contact_ads_email}}'     => (string) setting('contact_ads_email', ''),
        '{{contact_general_email}}' => (string) setting('contact_general_email', ''),
        '{{contact_phone}}'         => (string) setting('contact_phone', ''),
        '{{contact_address}}'       => (string) setting('contact_address', ''),
    ];
    $s = strtr($s, $map);
    return preg_replace_callback(
        '/\{\{\s*setting:([a-z0-9_]+)\s*\}\}/i',
        static fn (array $m): string => (string) setting($m[1], ''),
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
 * ` srcset="…" sizes="…"` for a locally uploaded WebP image, so phones download the 480 / 800 px copy instead of
 * the full one. Returns '' for any other image (external, SVG placeholder, old upload without variants).
 * Missing variants of an existing upload are created on first use (at most 4 per request).
 *
 * @param array<string,mixed>|string $src an article row or an image URL
 */
function img_srcset(array|string $src, string $sizes = '100vw'): string
{
    static $made = 0;
    static $tried = [];
    $url = is_array($src) ? trim((string) ($src['featured_image'] ?? '')) : trim($src);
    if (!preg_match('#^/?assets/uploads/([A-Za-z0-9_-]+)\.webp$#', $url, $m) || preg_match('/-(?:' . implode('|', App\Media::VARIANT_WIDTHS) . ')$/', $m[1])) {
        return '';
    }
    $dir  = APP_ROOT . '/assets/uploads/';
    $orig = $dir . $m[1] . '.webp';
    if (!is_file($orig)) {
        return '';
    }
    if (!isset($tried[$m[1]])) {
        $tried[$m[1]] = true;
        $missing = false;
        foreach (App\Media::VARIANT_WIDTHS as $vw) {
            $missing = $missing || !is_file($dir . $m[1] . '-' . $vw . '.webp');
        }
        if ($missing && $made < 4) {
            $made++;
            App\Media::makeVariants($orig);
        }
    }
    $w = (int) (@getimagesize($orig)[0] ?? 0);
    if ($w <= 0) {
        return '';
    }
    $parts = [];
    foreach (App\Media::VARIANT_WIDTHS as $vw) {
        if (is_file($dir . $m[1] . '-' . $vw . '.webp')) {
            $parts[] = '/assets/uploads/' . $m[1] . '-' . $vw . '.webp ' . $vw . 'w';
        }
    }
    if ($parts === []) {
        return '';
    }
    $parts[] = '/assets/uploads/' . $m[1] . '.webp ' . $w . 'w';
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
    $label = $label ?? (string) setting('site_name', 'Blue Tick News');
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
    $site = (string) setting('site_name', 'Blue Tick News');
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
    $out = '<span class="card-share" data-id="' . (int) ($a['id'] ?? 0) . '" aria-label="Share">';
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
    $img = '<img loading="lazy" src="' . e(local_asset_version($src)) . '" alt="' . e($alt)
         . '" title="' . e($alt) . '" style="max-width:100%;display:block;margin:0 auto">';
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
    $slides = [];
    foreach (App\Ads::allForPlacement($placement) as $ad) {
        if (!empty($ad['html_code'])) { $slides[] = (string) $ad['html_code']; continue; }
        $url = (string) ($ad['target_url'] ?? '');
        $alt = (string) ($ad['title'] ?? 'Advertisement');
        foreach (ad_images($ad) as $src) { $slides[] = ad_img_link($src, $url, $alt); }
    }
    return ad_build_slider($slides); // '' when there are no active ads for this placement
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
    $html = (string) preg_replace_callback('#<h2(\s[^>]*)?>(.*?)</h2>#is', static function (array $m) use (&$toc, &$used): string {
        $text = App\Seo::plain($m[2]);
        if ($text === '') {
            return $m[0];
        }
        $attrs = $m[1] ?? '';
        if (preg_match('/\bid\s*=\s*"([^"]+)"/i', $attrs, $idm)) {
            $id = $idm[1];
        } else {
            $id = slugify($text) ?: 'section';
            $base = $id;
            $n = 2;
            while (isset($used[$id])) { $id = $base . '-' . $n++; }
            $attrs .= ' id="' . e($id) . '"';
        }
        $used[$id] = true;
        $toc[] = ['id' => $id, 'text' => $text];
        return '<h2' . $attrs . '>' . $m[2] . '</h2>';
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
