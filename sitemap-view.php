<?php

declare(strict_types=1);

/**
 * /sitemap/ and /sitemap/?file=post-sitemap.xml: an HTML view of the XML sitemaps for people.
 * It reads the same generated files the crawlers get (App\Sitemap::file), so it can never show
 * different data. Needed because Chrome 158+ no longer applies the XSL stylesheet.
 */
define('NO_SESSION', true);
require __DIR__ . '/includes/bootstrap.php';

use App\Seo;
use App\Sitemap;

$file = strtolower((string) ($_GET['file'] ?? 'sitemap.xml'));
if (!preg_match('/^[a-z0-9-]{1,60}\.xml$/', $file) || ($file !== 'sitemap.xml' && Sitemap::find($file) === null)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
        echo "Sitemap not found\n";
    }
    exit;
}
try {
    $path = Sitemap::file($file);
} catch (Throwable $e) {
    error_log('[sitemap-view] ' . App\AppErrors::redact($e->getMessage()));
    $code = App\Database::isTransient($e) ? 503 : 500;
    http_response_code($code);
    header('Content-Type: text/plain; charset=UTF-8');
    if ($code === 503) {
        header('Retry-After: 60');
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
        echo "Sitemap temporarily unavailable\n";
    }
    exit;
}

$per   = 500;
$page  = max(1, (int) ($_GET['page'] ?? 1));
$rows  = [];
$total = 0;
$isIndex = $file === 'sitemap.xml';
$counts  = [];
$generated = '';

// Stream the file: only the rows of the requested page are kept in memory.
$r = new XMLReader();
$r->open((string) $path, 'UTF-8', LIBXML_NONET);
$ok = $r->read();
while ($ok) {
    if ($r->nodeType === XMLReader::PI && $r->name === 'ridhu-generated') {
        $generated = trim($r->value);
    }
    if ($r->nodeType !== XMLReader::ELEMENT || ($r->localName !== 'url' && $r->localName !== 'sitemap')) {
        $ok = $r->read();
        continue;
    }
    $total++;
    if ($total > ($page - 1) * $per && $total <= $page * $per && ($dom = $r->expand()) instanceof DOMElement) {
        $get = static function (DOMElement $el, string $ns, string $name): string {
            $n = $el->getElementsByTagNameNS($ns, $name)->item(0);
            return $n !== null ? trim($n->textContent) : '';
        };
        $sm  = 'http://www.sitemaps.org/schemas/sitemap/0.9';
        $row = ['loc' => $get($dom, $sm, 'loc'), 'lastmod' => $get($dom, $sm, 'lastmod'),
            'title' => $get($dom, 'http://www.google.com/schemas/sitemap-news/0.9', 'title') ?: $get($dom, 'http://www.google.com/schemas/sitemap-video/1.1', 'title'),
            'published' => $get($dom, 'http://www.google.com/schemas/sitemap-news/0.9', 'publication_date'),
            'images' => []];
        foreach ($dom->getElementsByTagNameNS('http://www.google.com/schemas/sitemap-image/1.1', 'loc') as $img) {
            $row['images'][] = trim($img->textContent);
        }
        foreach ($dom->childNodes as $c) {
            if ($c instanceof DOMProcessingInstruction && $c->target === 'ridhu-count') {
                $row['count'] = (int) $c->data;
            }
        }
        $rows[] = $row;
    }
    $ok = $r->next();   // skip the element's subtree
}
$r->close();
$pages = max(1, (int) ceil($total / $per));

$label = static function (string $f): string {
    foreach (Sitemap::SECTIONS as $sec) {
        if (str_starts_with($f, $sec[1])) {
            return $sec[0];
        }
    }
    return 'Sitemap index';
};
$date = static fn (string $d): string => $d === '' ? '—' : e(substr($d, 0, 10) . ' ' . substr($d, 11, 5)) . (strlen($d) > 19 ? ' <span class="tz">' . e(substr($d, 19)) . '</span>' : '');
$site  = Seo::siteName();
$title = $label($file) . ($isIndex ? '' : ' sitemap');
$xmlUrl = Seo::origin() . '/' . $file;

header('Content-Type: text/html; charset=UTF-8');
header('X-Robots-Tag: noindex, follow');
header('Cache-Control: public, max-age=300');
?>
<!DOCTYPE html>
<html lang="<?= e(Seo::lang()) ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, follow">
<title><?= e($title) ?> — <?= e($site) ?></title>
<meta name="description" content="<?= e($isIndex ? 'Every sitemap of ' . Seo::siteName() . ' with its number of addresses and last update.' : 'Addresses listed in the ' . $title . ' of ' . Seo::siteName() . '.') ?>">
<link rel="canonical" href="<?= e(Seo::origin() . '/sitemap/' . ($isIndex ? '' : '?file=' . rawurlencode($file))) ?>">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="<?= e(sitemap_font_href()) ?>">
<style><?= sitemap_css() /* shared with the XSL stylesheet (includes/helpers.php) */ ?></style>
</head>
<body>
<a class="skip" href="#main">Skip to main content</a>
<header class="hd"><div class="wrap"><?= sitemap_brand() /* logo when configured, otherwise the name: never both */ ?></div></header>
<main class="wrap" id="main" tabindex="-1">
  <section class="intro">
  <h1 class="ttl"><?= e($title) ?></h1>
  <p>Human-readable view of the XML sitemap <a href="<?= e($xmlUrl) ?>"><?= e($xmlUrl) ?></a>. Search engines read the XML file.</p>
  <dl class="meta">
    <div><dt>Website</dt><dd><a href="<?= e(Seo::origin()) ?>/"><?= e((string) preg_replace('#^https?://#', '', Seo::origin())) ?></a></dd></div>
    <div><dt>Sitemap type</dt><dd><?= e($label($file)) ?></dd></div>
    <div><dt>Generated</dt><dd><?= $date($generated) ?></dd></div>
    <?php if ($isIndex): ?>
    <div><dt>Sitemap files</dt><dd><?= number_format($total) ?></dd></div>
    <div><dt>Listed URLs</dt><dd><?= number_format(array_sum(array_column($rows, 'count'))) ?></dd></div>
    <?php else: ?>
    <div><dt>URLs in this file</dt><dd><?= number_format($total) ?></dd></div>
    <?php endif; ?>
  </dl>
  <?php if (!$isIndex): ?><a class="back" href="<?= e(Seo::origin()) ?>/sitemap/">&larr; All sitemaps</a><?php endif; ?>
  </section>
  <div class="tbl" role="region" aria-label="<?= $isIndex ? 'Sitemap files' : 'URLs in this sitemap' ?>" tabindex="0">
  <table>
    <caption><?= number_format($total) ?> <?= $isIndex ? ($total === 1 ? 'sitemap file' : 'sitemap files') : ($total === 1 ? 'URL' : 'URLs') ?><?= $pages > 1 ? ' · page ' . $page . ' of ' . $pages : '' ?></caption>
    <thead><tr><th scope="col" class="n">#</th><th scope="col" class="u"><?= $isIndex ? 'Sitemap' : 'URL' ?></th><th scope="col" class="d">Last modified</th><?php if ($isIndex): ?><th scope="col" class="c">URLs / description</th><?php elseif ($file === 'news-sitemap.xml'): ?><th scope="col" class="d">Published</th><?php elseif (str_starts_with($file, 'image')): ?><th scope="col" class="c">Images</th><?php endif; ?></tr></thead>
    <tbody>
    <?php foreach ($rows as $i => $row): $n = ($page - 1) * $per + $i + 1; $f = basename((string) parse_url($row['loc'], PHP_URL_PATH)); ?>
      <tr>
        <td class="n"><?= $n ?></td>
        <td class="u"><a href="<?= e($isIndex ? Seo::origin() . '/sitemap/?file=' . rawurlencode($f) : $row['loc']) ?>"><?= e($row['loc']) ?></a><?php if ($row['title'] !== ''): ?><span class="sub"><?= e($row['title']) ?></span><?php endif; ?></td>
        <td class="d"><?= $date($row['lastmod']) ?></td>
        <?php if ($isIndex): ?><td class="c"><b><?= number_format((int) ($row['count'] ?? 0)) ?></b> URL<?= (int) ($row['count'] ?? 0) === 1 ? '' : 's' ?> · <?= e($label($f)) ?></td>
        <?php elseif ($file === 'news-sitemap.xml'): ?><td class="d"><?= $date($row['published']) ?></td>
        <?php elseif (str_starts_with($file, 'image')): ?><td class="c"><?= count($row['images']) ?><ul class="imgs"><?php foreach (array_slice($row['images'], 0, 6) as $img): ?><li><a href="<?= e($img) ?>" aria-label="<?= e(basename((string) parse_url($img, PHP_URL_PATH) ?: $img)) ?>"><img src="<?= e($img) ?>" alt="" loading="lazy" width="72" height="48"></a></li><?php endforeach; ?></ul></td><?php endif; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php if ($pages > 1): ?>
  <nav class="pager" aria-label="Pages"><?php for ($p = 1; $p <= $pages; $p++): ?><?= $p === $page ? '<span aria-current="page">' . $p . '</span>' : '<a href="?file=' . rawurlencode($file) . '&amp;page=' . $p . '">' . $p . '</a>' ?><?php endfor; ?></nav>
  <?php endif; ?>
</main>
<footer class="ft"><div class="wrap">XML sitemaps follow the <a href="https://www.sitemaps.org/protocol.html" rel="noopener">sitemaps.org protocol</a>.</div></footer>
</body>
</html>
