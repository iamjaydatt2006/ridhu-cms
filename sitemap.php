<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

use App\Database;
use App\Categories;

header('Content-Type: application/xml; charset=utf-8');

$articles = Database::select(
    "SELECT slug, featured_image, COALESCE(updated_at, published_at) AS lastmod
       FROM articles
      WHERE status = 'published' AND published_at <= NOW()
      ORDER BY published_at DESC
      LIMIT 5000"
);
$categories = Categories::all();
$stories = Database::select(
    "SELECT slug, COALESCE(updated_at, published_at) AS lastmod FROM web_stories
      WHERE status = 'published' ORDER BY published_at DESC LIMIT 1000"
);
$tags = Database::select(
    "SELECT t.slug, MAX(a.published_at) AS lastmod
       FROM tags t JOIN article_tag at ON at.tag_id = t.id
       JOIN articles a ON a.id = at.article_id AND a.status = 'published' AND a.published_at <= NOW()
      GROUP BY t.id, t.slug HAVING COUNT(*) >= 2 ORDER BY lastmod DESC LIMIT 2000"
);

$w = static function (string $loc, ?string $lastmod, string $freq, string $priority, string $image = ''): void {
    echo "  <url>\n";
    echo '    <loc>' . e($loc) . "</loc>\n";
    if ($lastmod) {
        $ts = strtotime($lastmod);
        if ($ts) {
            echo '    <lastmod>' . date('c', $ts) . "</lastmod>\n";
        }
    }
    echo '    <changefreq>' . $freq . "</changefreq>\n";
    echo '    <priority>' . $priority . "</priority>\n";
    if ($image !== '') {
        $img = preg_match('#^https?://#i', $image) ? $image : base_url(ltrim($image, '/'));
        echo '    <image:image><image:loc>' . e($img) . "</image:loc></image:image>\n";
    }
    echo "  </url>\n";
};

echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">' . "\n";

$w(base_url() . '/', date('c'), 'hourly', '1.0');

foreach ($categories as $c) {
    $w(category_url($c['slug']), null, 'hourly', '0.8');
}
foreach (['about-us', 'contact-us', 'advertise', 'privacy-policy', 'terms-of-use', 'cookie-policy', 'disclaimer'] as $p) {
    $w(base_url($p . '.php'), null, 'monthly', '0.4');
}
foreach ($articles as $a) {
    $w(article_url($a['slug']), $a['lastmod'], 'weekly', '0.7', (string) ($a['featured_image'] ?? ''));
}
$w(base_url('web-story'), null, 'daily', '0.6');
foreach ($stories as $st) {
    $w(base_url('web-story/' . rawurlencode((string) $st['slug'])), $st['lastmod'], 'monthly', '0.5');
}
foreach ($tags as $t) {
    $w(base_url('tag/' . rawurlencode((string) $t['slug'])), $t['lastmod'], 'daily', '0.5');
}

echo '</urlset>';
