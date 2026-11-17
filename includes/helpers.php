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
 * Interface icon set — one outline style for the whole site (24px grid, 1.75 stroke,
 * round caps, drawn in currentColor). Size comes from CSS (.icon = 1em; modifiers
 * .icon-sm/-md/-lg). Brand logos (Facebook, X, WhatsApp, YouTube…) are not part of
 * this set: they keep their official filled glyphs (see follow_icons / share_buttons).
 *
 * Decorative by default (aria-hidden). Pass $label for a standalone meaningful icon.
 */
function icon(string $name, string $class = '', string $label = ''): string
{
    static $paths = [
        'search'        => '<circle cx="11" cy="11" r="7"/><path d="M20 20l-3.6-3.6"/>',
        'menu'          => '<path d="M4 6h16M4 12h16M4 18h16"/>',
        'close'         => '<path d="M6 6l12 12M18 6L6 18"/>',
        'chevron-right' => '<path d="M9 6l6 6-6 6"/>',
        'chevron-left'  => '<path d="M15 6l-6 6 6 6"/>',
        'chevron-down'  => '<path d="M6 9l6 6 6-6"/>',
        'arrow-right'   => '<path d="M5 12h14M13 6l6 6-6 6"/>',
        'arrow-left'    => '<path d="M19 12H5M11 6l-6 6 6 6"/>',
        'arrow-up'      => '<path d="M12 19V5M6 11l6-6 6 6"/>',
        'home'          => '<path d="M4 10.5L12 4l8 6.5V20h-5v-6H9v6H4z"/>',
        'info'          => '<circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 8h.01"/>',
        'stories'       => '<rect x="6" y="3" width="12" height="18"/><path d="M10.5 9.5v5l4-2.5z"/>',
        'phone'         => '<path d="M5 4h4l2 5-2.5 1.5a11 11 0 005 5L15 13l5 2v4a1 1 0 01-1 1A16 16 0 014 5a1 1 0 011-1z"/>',
        'mail'          => '<rect x="3" y="5" width="18" height="14"/><path d="M3 7l9 6 9-6"/>',
        'copy'          => '<rect x="9" y="9" width="11" height="11"/><path d="M5 15H4V4h11v1"/>',
        'share'         => '<circle cx="18" cy="5" r="2.5"/><circle cx="6" cy="12" r="2.5"/><circle cx="18" cy="19" r="2.5"/><path d="M8.2 10.8l7.6-4.4M8.2 13.2l7.6 4.4"/>',
        'heart'         => '<path d="M12 20s-7.5-4.6-9.2-9A4.8 4.8 0 0112 7a4.8 4.8 0 019.2 4c-1.7 4.4-9.2 9-9.2 9z"/>',
        'comment'       => '<path d="M4 5h16v11H10l-6 4z"/>',
        'eye'           => '<path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>',
        'play'          => '<path d="M8 5.5v13l10.5-6.5z"/>',
        'bell'          => '<path d="M6 9a6 6 0 0112 0c0 6 2.5 8 2.5 8h-17S6 15 6 9zM10 20.5a2.2 2.2 0 004 0"/>',
        'check'         => '<path d="M5 12.5l4.5 4.5L19 7.5"/>',
        'external'      => '<path d="M14 4h6v6M20 4l-9 9M18 14v6H4V6h6"/>',
        'clock'         => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
    ];
    if (!isset($paths[$name])) {
        return '';
    }
    $a11y = $label !== '' ? ' role="img" aria-label="' . e($label) . '"' : ' aria-hidden="true"';
    return '<svg class="icon icon-' . $name . ($class !== '' ? ' ' . e($class) : '') . '" viewBox="0 0 24 24" focusable="false"' . $a11y . '>' . $paths[$name] . '</svg>';
}

/**
 * Numbered pager (category, tag, search, author and admin lists).
 * $url maps a page number to its href (page 1 should be the clean URL).
 */
function pager(int $page, int $pages, callable $url): string
{
    if ($pages <= 1) {
        return '';
    }
    $h = '<nav class="dyn-pager" aria-label="Pagination">';
    $h .= $page > 1
        ? '<a class="pg-step" href="' . e($url($page - 1)) . '" rel="prev">' . icon('chevron-left') . '<span>Previous</span></a>'
        : '<span class="pg-step disabled" aria-disabled="true">' . icon('chevron-left') . '<span>Previous</span></span>';
    for ($p = 1; $p <= $pages; $p++) {
        $h .= $p === $page
            ? '<span class="cur" aria-current="page">' . $p . '</span>'
            : '<a href="' . e($url($p)) . '" aria-label="Page ' . $p . '">' . $p . '</a>';
    }
    $h .= $page < $pages
        ? '<a class="pg-step" href="' . e($url($page + 1)) . '" rel="next"><span>Next</span>' . icon('chevron-right') . '</a>'
        : '<span class="pg-step disabled" aria-disabled="true"><span>Next</span>' . icon('chevron-right') . '</span>';
    return $h . '</nav>';
}

/** Render a numbered admin list pager (reuses the .dyn-pager styling). $base e.g. 'reporters.php'. */
function admin_pager(int $page, int $pages, string $base): string
{
    $sep = str_contains($base, '?') ? '&' : '?';
    return pager($page, $pages, static fn (int $p): string => $base . $sep . 'page=' . $p);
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
    if (!preg_match('#^/?assets/uploads/(up_[A-Za-z0-9]+)\.webp$#', $url, $m)) {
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
        ['fl-yt', setting('social_youtube', '#'),   'YouTube',   '<path fill="#fff" fill-rule="evenodd" d="M21.6 7.2a2.5 2.5 0 00-1.76-1.77C18.27 5 12 5 12 5s-6.27 0-7.84.43A2.5 2.5 0 002.4 7.2C2 8.78 2 12 2 12s0 3.22.4 4.8a2.5 2.5 0 001.76 1.77C5.73 19 12 19 12 19s6.27 0 7.84-.43a2.5 2.5 0 001.76-1.77c.4-1.58.4-4.8.4-4.8s0-3.22-.4-4.8zM10 15V9l5.2 3z"/>'],
        ['fl-fb', setting('social_facebook', '#'),   'Facebook',  '<path fill="#fff" d="M13.4 22v-8.2h2.76l.41-3.2h-3.17V8.55c0-.93.26-1.56 1.6-1.56h1.7V4.13c-.3-.04-1.3-.13-2.46-.13-2.43 0-4.1 1.48-4.1 4.21v2.35H7.3v3.2h2.84V22z"/>'],
        ['fl-x',  setting('social_x', '#'),          'X',         '<path fill="#fff" d="M18.9 3h2.9l-6.34 7.25L23 21h-5.86l-4.6-6.02L7.27 21H4.36l6.78-7.75L3.2 3h6.02l4.16 5.5zM17.86 19.3h1.6L8.2 4.6H6.48z"/>'],
        ['fl-ig', setting('social_instagram', '#'),  'Instagram', '<g fill="none" stroke="#fff" stroke-width="1.8"><rect x="4.6" y="4.6" width="14.8" height="14.8" rx="4.4"/><circle cx="12" cy="12" r="3.6"/></g><circle cx="16.6" cy="7.4" r="1.1" fill="#fff"/>'],
        ['fl-wa', setting('social_whatsapp', '#'),   'WhatsApp',  '<path fill="#fff" d="M17.5 14.4c-.3-.15-1.76-.87-2.03-.97-.27-.1-.47-.15-.67.15-.2.3-.77.96-.94 1.16-.17.2-.35.22-.64.07-.3-.15-1.26-.46-2.39-1.48-.88-.79-1.48-1.76-1.65-2.06-.17-.3-.02-.46.13-.6.13-.14.3-.35.45-.52.15-.17.2-.3.3-.5.1-.2.05-.37-.02-.52-.08-.15-.67-1.61-.92-2.21-.24-.58-.49-.5-.67-.51h-.57c-.2 0-.52.07-.8.37-.27.3-1.04 1.02-1.04 2.48 0 1.46 1.07 2.88 1.22 3.07.15.2 2.1 3.2 5.08 4.49.71.3 1.26.49 1.69.62.71.23 1.36.2 1.87.12.57-.08 1.76-.72 2-1.41.25-.7.25-1.29.18-1.41-.07-.12-.27-.2-.57-.35z"/>'],
    ];
    $out = '<span class="dyn-follow' . ($cls !== '' ? ' ' . $cls : '') . '">';
    foreach ($links as [$c, $url, $label, $glyph]) {
        if ($c === 'fl-wa' && (trim((string) $url) === '' || trim((string) $url) === '#')) {   // no WhatsApp link set → chat with the newsroom number
            $first  = phone_list((string) setting('contact_phone', ''))[0][1] ?? '';
            $digits = ltrim($first, '+');
            $url = $digits !== '' ? 'https://wa.me/' . $digits : '#';
        }
        if (trim((string) $url) === '' || trim((string) $url) === '#') {   // no link set for this platform → hide the icon
            continue;
        }
        $out .= '<a class="fl ' . $c . '" target="_blank" rel="noopener" href="' . e($url) . '" aria-label="Follow on ' . $label . '" title="' . $label . '">'
              . '<svg viewBox="0 0 24 24" aria-hidden="true">' . $glyph . '</svg></a>';
    }
    return $out . '</span>';
}

/**
 * Social-link icons for a team member card. Renders only the links that are set,
 * each opening in a new tab (email becomes a mailto: link). Returns '' if none.
 */
function team_social_icons(array $m): string
{
    $glyphs = [
        'social_twitter'   => ['X / Twitter', 'tw',   '<path d="M18.9 3h2.9l-6.34 7.25L23 21h-5.86l-4.6-6.02L7.27 21H4.36l6.78-7.75L3.2 3h6.02l4.16 5.5zM17.86 19.3h1.6L8.2 4.6H6.48z"/>'],
        'social_facebook'  => ['Facebook',   'fb',    '<path d="M13.4 22v-8.2h2.76l.41-3.2h-3.17V8.55c0-.93.26-1.56 1.6-1.56h1.7V4.13c-.3-.04-1.3-.13-2.46-.13-2.43 0-4.1 1.48-4.1 4.21v2.35H7.3v3.2h2.84V22z"/>'],
        'social_instagram' => ['Instagram',  'ig',    '<g fill="none" stroke="currentColor" stroke-width="1.8"><rect x="4.6" y="4.6" width="14.8" height="14.8" rx="4.4"/><circle cx="12" cy="12" r="3.6"/></g><circle cx="16.7" cy="7.3" r="1.1"/>'],
        'social_linkedin'  => ['LinkedIn',   'in',    '<path d="M6.94 8.5H4V20h2.94V8.5zM5.47 3.6a1.71 1.71 0 100 3.42 1.71 1.71 0 000-3.42zM20 20v-6.3c0-3.37-1.8-4.94-4.2-4.94-1.94 0-2.8 1.07-3.28 1.82V8.5H9.6V20h2.93v-6.05c0-1.6.3-3.15 2.29-3.15 1.95 0 1.98 1.83 1.98 3.25V20H20z"/>'],
        'social_youtube'   => ['YouTube',    'yt',    '<path d="M23 12s0-2.9-.37-4.29a2.74 2.74 0 00-1.93-1.94C18.32 5.4 12 5.4 12 5.4s-6.32 0-8.7.37A2.74 2.74 0 001.37 7.71C1 9.1 1 12 1 12s0 2.9.37 4.29c.2.76.82 1.36 1.93 1.94 2.38.37 8.7.37 8.7.37s6.32 0 8.7-.37a2.74 2.74 0 001.93-1.94C23 14.9 23 12 23 12zM9.9 15.5v-7l6.1 3.5z"/>'],
        'social_website'   => ['Website',    'web',   '<path fill="none" stroke="currentColor" stroke-width="1.7" d="M12 3a9 9 0 100 18 9 9 0 000-18zM3 12h18M12 3c2.6 2.7 2.6 15.3 0 18M12 3c-2.6 2.7-2.6 15.3 0 18"/>'],
        'email'            => ['Email',       'mail',  '<path d="M4 4h16a1 1 0 011 1v14a1 1 0 01-1 1H4a1 1 0 01-1-1V5a1 1 0 011-1zm0 4l8 5 8-5V6l-8 5-8-5v2z"/>'],
    ];

    $out = '';
    foreach ($glyphs as $key => [$label, $cls, $glyph]) {
        $val = trim((string) ($m[$key] ?? ''));
        if ($val === '') {
            continue;
        }
        $href = $key === 'email' ? 'mailto:' . $val : $val;
        $tab  = $key === 'email' ? '' : ' target="_blank" rel="noopener"';
        $out .= '<a class="ts ts-' . $cls . '" href="' . e($href) . '"' . $tab
              . ' aria-label="' . $label . '" title="' . $label . '"><svg viewBox="0 0 24 24" aria-hidden="true">' . $glyph . '</svg></a>';
    }

    return $out === '' ? '' : '<div class="team-social">' . $out . '</div>';
}

/**
 * Just the brand share buttons (Facebook, X, WhatsApp, Copy link, Share).
 * Share links carry the article URL, so platforms pull its og:image.
 */
function share_buttons(array $a): string
{
    $url  = article_url((string) $a['slug']);
    $eu   = rawurlencode($url);
    $etxt = rawurlencode((string) ($a['title'] ?? ''));

    $fb = 'https://www.facebook.com/sharer/sharer.php?u=' . $eu;
    $x  = 'https://twitter.com/intent/tweet?url=' . $eu . '&text=' . $etxt;
    $wa = 'https://api.whatsapp.com/send?text=' . $etxt . '%20' . $eu;

    $icFb = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M24 12.07C24 5.4 18.63 0 12 0S0 5.4 0 12.07c0 6 4.39 10.95 10.13 11.85v-8.38H7.08v-3.47h3.05V9.41c0-3.01 1.79-4.67 4.53-4.67 1.31 0 2.69.24 2.69.24v2.95h-1.52c-1.49 0-1.96.93-1.96 1.88v2.25h3.33l-.53 3.47h-2.8v8.38C19.61 23.02 24 18.06 24 12.07z"/></svg>';
    $icX  = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18.9 1.15h3.68l-8.04 9.19L24 22.85h-7.41l-5.8-7.58-6.64 7.58H.47l8.6-9.83L0 1.15h7.59l5.24 6.93 6.07-6.93zM17.6 20.64h2.04L6.49 3.24H4.3L17.6 20.64z"/></svg>';
    $icWa = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12.04 2C6.58 2 2.13 6.45 2.13 11.91c0 1.75.46 3.45 1.32 4.95L2 22l5.25-1.38c1.45.79 3.08 1.21 4.79 1.21h.01c5.46 0 9.91-4.45 9.91-9.91 0-2.65-1.03-5.14-2.9-7.01A9.82 9.82 0 0012.04 2zm0 18.15h-.01a8.2 8.2 0 01-4.18-1.15l-.3-.18-3.1.81.83-3.02-.2-.31a8.18 8.18 0 01-1.26-4.39c0-4.54 3.7-8.23 8.24-8.23 2.2 0 4.27.86 5.82 2.42a8.18 8.18 0 012.41 5.82c0 4.54-3.7 8.23-8.25 8.23zm4.52-6.16c-.25-.12-1.47-.72-1.69-.81-.23-.08-.39-.12-.56.13-.17.25-.64.8-.79.97-.14.17-.29.19-.54.06-.25-.12-1.05-.39-1.99-1.23-.74-.66-1.23-1.48-1.38-1.72-.14-.25-.01-.38.11-.51.11-.11.25-.29.37-.43.12-.14.17-.25.25-.41.08-.17.04-.31-.02-.43-.06-.12-.56-1.35-.77-1.85-.2-.48-.41-.42-.56-.42-.14-.01-.31-.01-.48-.01-.17 0-.43.06-.66.31-.23.25-.86.85-.86 2.07 0 1.22.89 2.4 1.01 2.56.12.17 1.75 2.67 4.23 3.74.59.26 1.05.41 1.41.52.59.19 1.13.16 1.56.1.48-.07 1.47-.6 1.68-1.18.21-.58.21-1.08.14-1.18-.06-.1-.22-.16-.47-.28z"/></svg>';
    $icCp = icon('copy');
    $icSh = icon('share');

    return '<span class="card-share" data-id="' . (int) ($a['id'] ?? 0) . '" aria-label="Share">'
        . '<a class="cs cs-fb" target="_blank" rel="noopener nofollow" href="' . $fb . '" title="Share on Facebook" aria-label="Share on Facebook">' . $icFb . '</a>'
        . '<a class="cs cs-x" target="_blank" rel="noopener nofollow" href="' . $x . '" title="Share on X" aria-label="Share on X">' . $icX . '</a>'
        . '<a class="cs cs-wa" target="_blank" rel="noopener nofollow" href="' . $wa . '" title="Share on WhatsApp" aria-label="Share on WhatsApp">' . $icWa . '</a>'
        . '<button type="button" class="cs cs-cp" data-share-url="' . e($url) . '" title="Copy link" aria-label="Copy link">' . $icCp . '</button>'
        . '<button type="button" class="cs cs-sh" data-share-url="' . e($url) . '" data-share-title="' . e((string) ($a['title'] ?? '')) . '" title="Share" aria-label="Share">' . $icSh . '</button>'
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
 * Merge a page's $meta with site SEO defaults.
 *
 * Recognised keys: title, description, keywords, canonical, robots,
 * og_type, og_image, site_name, jsonld (array of schema blocks), active.
 *
 * @param array<string,mixed> $meta
 * @return array<string,mixed>
 */
function seo_defaults(array $meta): array
{
    $siteName = setting('site_name', (string) config('app.name', 'Blue Tick News'));
    $path     = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

    $defaults = [
        'title'       => $siteName,
        'description' => (string) setting('default_meta_desc', ''),
        'keywords'    => '',
        'canonical'   => base_url(ltrim($path, '/')),
        'robots'      => 'index, follow, max-image-preview:large',
        'og_type'     => 'website',
        'og_image'    => (string) setting('og_default_image', '') ?: asset('img/og-cover.jpg'),
        'site_name'   => $siteName,
        'jsonld'      => [],
        'active'      => '',
    ];

    foreach ($meta as $k => $v) {
        if ($v !== null) {
            $defaults[$k] = $v;
        }
    }
    // Let {{placeholders}} in page titles/descriptions follow live settings too.
    $defaults['title']       = page_text((string) $defaults['title']);
    $defaults['description'] = page_text((string) $defaults['description']);
    // Every page title carries the site name (brand searches), e.g. "हमारे बारे में — Blue Tick News".
    if ($siteName !== '' && mb_stripos($defaults['title'], (string) $siteName) === false) {
        $defaults['title'] .= ' — ' . $siteName;
    }
    // Never ship an empty description or share image.
    if (trim($defaults['description']) === '') {
        $defaults['description'] = page_text((string) setting('default_meta_desc', ''));
    }
    if ((string) $defaults['og_image'] === '') {
        $defaults['og_image'] = asset('img/og-cover.jpg');
    }
    return $defaults;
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
