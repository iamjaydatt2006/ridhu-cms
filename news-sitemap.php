<?php

declare(strict_types=1);

/**
 * Google News sitemap (/news-sitemap.xml): posts published in the last 48 hours,
 * as Google News requires (the newest 5 when there are none, so the file is never empty).
 * Submit it once in Google Search Console.
 */
require __DIR__ . '/includes/bootstrap.php';

use App\Database;

header('Content-Type: application/xml; charset=utf-8');

$articles = Database::select(
    "SELECT slug, title, published_at, meta_keywords
       FROM articles
      WHERE status = 'published' AND published_at <= NOW() AND published_at >= NOW() - INTERVAL 2 DAY
      ORDER BY published_at DESC
      LIMIT 1000"
);
// Search Console rejects a news sitemap without a single <url> ("Missing XML tag: url"). When nothing was
// published in the last 48 hours, list the newest stories instead; Google News simply skips the old ones.
if ($articles === []) {
    $articles = Database::select(
        "SELECT slug, title, published_at, meta_keywords
           FROM articles
          WHERE status = 'published' AND published_at <= NOW()
          ORDER BY published_at DESC
          LIMIT 5"
    );
}
$site = (string) setting('site_name', 'Blue Tick News');

echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:news="http://www.google.com/schemas/sitemap-news/0.9">' . "\n";
foreach ($articles as $a) {
    echo "  <url>\n";
    echo '    <loc>' . e(article_url($a['slug'])) . "</loc>\n";
    echo "    <news:news>\n";
    echo "      <news:publication><news:name>" . e($site) . "</news:name><news:language>hi</news:language></news:publication>\n";
    echo '      <news:publication_date>' . date('c', (int) strtotime((string) $a['published_at'])) . "</news:publication_date>\n";
    echo '      <news:title>' . e((string) $a['title']) . "</news:title>\n";
    echo "    </news:news>\n";
    echo "  </url>\n";
}
echo '</urlset>';
