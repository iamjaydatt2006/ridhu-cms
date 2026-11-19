<?php

declare(strict_types=1);

/**
 * Dynamic PWA manifest — reflects the admin Branding settings (site name,
 * brand colour, uploaded favicon) instead of a static file.
 */
require __DIR__ . '/includes/bootstrap.php';

header('Content-Type: application/manifest+json; charset=utf-8');
header('Cache-Control: public, max-age=3600');

$name  = site_name();
$theme = trim((string) setting('brand_color', ''));
if (!preg_match('/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $theme)) {
    $theme = '#e00000';
}

$icons = [];
$fav = trim((string) setting('brand_favicon', ''));
if ($fav !== '') {
    $icons[] = [
        'src'   => brand_asset('brand_favicon', 'img/favicon-192.png'),
        'sizes' => 'any',
        'type'  => str_ends_with(strtolower($fav), '.svg') ? 'image/svg+xml' : 'image/png',
    ];
}
// Bundled PNG sizes as installable fallbacks.
$icons[] = ['src' => brand_asset('brand_favicon', 'img/favicon-512.png'),     'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any maskable'];
$icons[] = ['src' => brand_asset('brand_favicon', 'img/apple-touch-icon.png'), 'sizes' => '180x180', 'type' => 'image/png'];
$icons[] = ['src' => brand_asset('brand_favicon', 'img/favicon-32.png'),      'sizes' => '32x32',   'type' => 'image/png'];

echo json_encode([
    'name'             => $name,
    'short_name'       => (string) (brand('site_short_name') ?: (mb_strlen($name) > 12 ? rtrim(mb_substr($name, 0, 12)) : $name)),
    'description'      => (string) setting('default_meta_desc', ''),
    'start_url'        => '/',
    'display'          => 'standalone',
    'background_color' => '#ffffff',
    'theme_color'      => $theme,
    'lang'             => (string) (setting('site_lang', 'en') ?: 'en'),
    'dir'              => 'ltr',
    'icons'            => $icons,
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
