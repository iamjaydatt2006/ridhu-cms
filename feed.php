<?php

declare(strict_types=1);

/**
 * RSS 2.0 feed of the latest news.  /feed  ·  /rss.xml  ·  /feed/<category-slug>
 * Lets readers, news aggregators and search engines discover new stories as soon as they are published.
 */
require __DIR__ . '/includes/bootstrap.php';

use App\Articles;
use App\Categories;

$siteName = (string) setting('site_name', 'Blue Tick News');
$slug     = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($_GET['category'] ?? ''));
$cat      = $slug !== '' ? Categories::findBySlug($slug) : null;
if ($slug !== '' && $cat === null) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Feed not found');
}

$items = $cat !== null ? Articles::byCategory((int) $cat['id'], 30) : Articles::latest(30);

$selfUrl = $cat !== null ? base_url('feed/' . rawurlencode((string) $cat['slug'])) : base_url('feed');
$title   = $siteName . ($cat !== null ? ' — ' . $cat['name'] : ' — Latest News');
$desc    = (string) setting('default_meta_desc', 'Latest news from ' . $siteName);
$abs     = static function (string $u): string {
    if ($u === '') {
        return '';
    }
    return preg_match('#^https?://#i', $u) ? $u : base_url(ltrim($u, '/'));
};
$x = static fn (string $s): string => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');

$latest = $items !== [] ? (int) strtotime((string) $items[0]['published_at']) : time();
header('Content-Type: application/rss+xml; charset=utf-8');
header('Cache-Control: public, max-age=300');
header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $latest) . ' GMT');

echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
?>
<rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:media="http://search.yahoo.com/mrss/">
<channel>
  <title><?= $x($title) ?></title>
  <link><?= $x(base_url()) ?>/</link>
  <description><?= $x($desc) ?></description>
  <language>en-IN</language>
  <lastBuildDate><?= gmdate('D, d M Y H:i:s', $latest) ?> +0000</lastBuildDate>
  <atom:link href="<?= $x($selfUrl) ?>" rel="self" type="application/rss+xml" />
<?php foreach ($items as $a):
    $url  = article_url((string) $a['slug']);
    $img  = $abs((string) ($a['featured_image'] ?? ''));
    $body = (string) ($a['content'] ?? '');
    $sum  = trim((string) ($a['subtitle'] ?? '')) !== '' ? (string) $a['subtitle'] : excerpt($body, 40);
?>
  <item>
    <title><?= $x((string) $a['title']) ?></title>
    <link><?= $x($url) ?></link>
    <guid isPermaLink="true"><?= $x($url) ?></guid>
    <pubDate><?= gmdate('D, d M Y H:i:s', (int) strtotime((string) $a['published_at'])) ?> +0000</pubDate>
    <dc:creator><?= $x((string) ($a['author_name'] ?? $siteName)) ?></dc:creator>
<?php if (!empty($a['category_name'])): ?>
    <category><?= $x((string) $a['category_name']) ?></category>
<?php endif; ?>
    <description><?= $x($sum) ?></description>
    <content:encoded><![CDATA[<?= str_replace(']]>', ']]]]><![CDATA[>', ($img !== '' ? '<p><img src="' . $x($img) . '" alt="' . $x((string) $a['title']) . '"></p>' : '') . $body) ?>]]></content:encoded>
<?php if ($img !== ''): ?>
    <media:content url="<?= $x($img) ?>" medium="image" />
<?php endif; ?>
  </item>
<?php endforeach; ?>
</channel>
</rss>
