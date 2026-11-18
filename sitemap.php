<?php

declare(strict_types=1);

/**
 * XML sitemaps. /sitemap.xml is the index; /sitemap-{part}[-{n}].xml are the parts (see App\Sitemap).
 * Apache: .htaccess rewrites; PHP dev server: router.php.
 */
require __DIR__ . '/includes/bootstrap.php';

use App\Sitemap;

$part = preg_replace('/[^a-z]/', '', (string) ($_GET['part'] ?? ''));
$n    = max(1, (int) ($_GET['n'] ?? 1));

$known = ['pages', 'categories', 'articles', 'authors', 'tags', 'stories'];
if ($part !== '' && (!in_array($part, $known, true) || ($part === 'articles' && $n > max(1, (int) ceil(Sitemap::articleCount() / Sitemap::PER_FILE))))) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Not found');
}

$xml = App\Cache::remember('sitemap_' . ($part ?: 'index') . '_' . $n, 300, static fn (): string =>
    $part === '' ? Sitemap::renderIndex() : Sitemap::renderUrls(Sitemap::part($part, $n)));

header('Content-Type: application/xml; charset=utf-8');
header('X-Robots-Tag: noindex');
echo $xml;
