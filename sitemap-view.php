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
    exit("Sitemap not found\n");
}
try {
    $path = Sitemap::file($file);
} catch (Throwable $e) {
    error_log('[sitemap-view] ' . $e->getMessage());
    http_response_code(500);
    header('Content-Type: text/plain; charset=UTF-8');
    exit("Sitemap temporarily unavailable\n");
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
<style>
*{box-sizing:border-box}
body{margin:0;background:#fff;color:#1f1f1f;font:15px/1.55 system-ui,-apple-system,"Segoe UI",Roboto,"Noto Sans",Arial,sans-serif;overflow-wrap:anywhere}
a{color:#1a3e8c;text-decoration:underline;text-underline-offset:.2em;text-decoration-thickness:1px}a:hover,a:focus-visible{text-decoration-thickness:2px}
a:focus-visible{outline:2px solid #1a3e8c;outline-offset:2px}
.wrap{max-width:1200px;margin:0 auto;padding:0 16px}
.hd{border-bottom:1px solid #e5e5e5}.hd .wrap{display:flex;align-items:center;gap:12px;padding:20px 16px}
.hd img{height:30px;width:auto;max-width:200px}
h1{margin:20px 0 4px;font-size:24px;line-height:1.25}
.intro{color:#555;max-width:72ch;margin:6px 0 0}
dl{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));margin:20px 0 0;border:1px solid #e5e5e5}
dl div{padding:10px 14px;border-right:1px solid #e5e5e5;border-bottom:1px solid #e5e5e5;margin:0 -1px -1px 0}
dt{font-size:11px;font-weight:600;letter-spacing:.06em;text-transform:uppercase;color:#595959}dd{margin:2px 0 0;font-weight:600}
table{width:100%;margin:20px 0 24px;border-collapse:collapse;font-size:14px}
th{padding:10px 12px;border-bottom:2px solid #1f1f1f;text-align:left;font-size:12px;font-weight:600;letter-spacing:.04em;text-transform:uppercase;color:#444;white-space:nowrap}
td{padding:10px 12px;border-bottom:1px solid #e5e5e5;vertical-align:top}
td.n{width:1%;color:#636363}td.d{white-space:nowrap}.tz{color:#636363}.sub{display:block;margin-top:4px;font-size:13px;color:#555}
.imgs{display:flex;flex-wrap:wrap;gap:6px;margin:6px 0 0;padding:0;list-style:none}.imgs img{display:block;width:72px;height:48px;object-fit:cover;border:1px solid #e5e5e5;background:#f5f5f5}
.pager{display:flex;flex-wrap:wrap;gap:4px;margin:0 0 32px}.pager a,.pager span{display:inline-flex;align-items:center;justify-content:center;min-width:32px;height:32px;padding:0 8px;border:1px solid #cfcfcf;font-size:14px}
.pager span{background:#1f1f1f;border-color:#1f1f1f;color:#fff}
td a,dd a{text-decoration:none}td a:hover,dd a:hover,td a:focus-visible{text-decoration:underline}
.skip{position:absolute;left:8px;top:-60px;padding:8px 12px;background:#1f1f1f;color:#fff}.skip:focus{top:8px}
.ft{border-top:1px solid #e5e5e5;padding:16px 0 32px;font-size:13px;color:#595959}
@media (max-width:767px){thead{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0)}table,tbody,tr,td,caption{display:block;width:100%}tr{padding:10px 0;border-bottom:1px solid #e5e5e5}td{padding:2px 0;border:0}td.n{display:none}td[data-label]::before{content:attr(data-label) ": ";font-size:12px;font-weight:600;color:#595959}h1{font-size:20px}}
</style>
</head>
<body>
<a class="skip" href="#main">Skip to main content</a>
<header class="hd"><div class="wrap"><a href="<?= e(Seo::origin()) ?>/"><?= site_logo() !== '' ? '<img src="' . e(Seo::abs(site_logo())) . '" alt="' . e($site) . '" height="30">' : '<b>' . e($site) . '</b>' ?></a></div></header>
<main class="wrap" id="main" tabindex="-1">
  <h1><?= e($title) ?></h1>
  <p class="intro">Human-readable view of the XML sitemap <a href="<?= e($xmlUrl) ?>"><?= e($xmlUrl) ?></a>. Search engines read the XML file.<?php if (!$isIndex): ?> <a href="<?= e(Seo::origin()) ?>/sitemap/">&larr; All sitemaps</a><?php endif; ?></p>
  <dl>
    <div><dt>Website</dt><dd><a href="<?= e(Seo::origin()) ?>/"><?= e((string) parse_url(Seo::origin(), PHP_URL_HOST)) ?></a></dd></div>
    <div><dt>Sitemap type</dt><dd><?= e($label($file)) ?></dd></div>
    <div><dt>Generated</dt><dd><?= $date($generated) ?></dd></div>
    <?php if ($isIndex): ?>
    <div><dt>Sitemap files</dt><dd><?= number_format($total) ?></dd></div>
    <div><dt>Listed URLs</dt><dd><?= number_format(array_sum(array_column($rows, 'count'))) ?></dd></div>
    <?php else: ?>
    <div><dt>URLs in this file</dt><dd><?= number_format($total) ?></dd></div>
    <?php endif; ?>
  </dl>
  <table>
    <caption class="sr-only"><?= e($title) ?> — <?= number_format($total) ?> entries</caption>
    <thead><tr><th scope="col">#</th><th scope="col"><?= $isIndex ? 'Sitemap' : 'URL' ?></th><th scope="col">Last modified</th><?php if ($isIndex): ?><th scope="col">URLs / description</th><?php elseif ($file === 'news-sitemap.xml'): ?><th scope="col">Published</th><?php elseif (str_starts_with($file, 'image')): ?><th scope="col">Images</th><?php endif; ?></tr></thead>
    <tbody>
    <?php foreach ($rows as $i => $row): $n = ($page - 1) * $per + $i + 1; $f = basename((string) parse_url($row['loc'], PHP_URL_PATH)); ?>
      <tr>
        <td class="n"><?= $n ?></td>
        <td><a href="<?= e($isIndex ? Seo::origin() . '/sitemap/?file=' . rawurlencode($f) : $row['loc']) ?>"><?= e($row['loc']) ?></a><?php if ($row['title'] !== ''): ?><span class="sub"><?= e($row['title']) ?></span><?php endif; ?></td>
        <td class="d" data-label="Last modified"><?= $date($row['lastmod']) ?></td>
        <?php if ($isIndex): ?><td data-label="Contents"><b><?= number_format((int) ($row['count'] ?? 0)) ?></b> URL<?= (int) ($row['count'] ?? 0) === 1 ? '' : 's' ?> · <?= e($label($f)) ?></td>
        <?php elseif ($file === 'news-sitemap.xml'): ?><td class="d" data-label="Published"><?= $date($row['published']) ?></td>
        <?php elseif (str_starts_with($file, 'image')): ?><td data-label="Images"><?= count($row['images']) ?><ul class="imgs"><?php foreach (array_slice($row['images'], 0, 6) as $img): ?><li><a href="<?= e($img) ?>" aria-label="<?= e(basename((string) parse_url($img, PHP_URL_PATH) ?: $img)) ?>"><img src="<?= e($img) ?>" alt="" loading="lazy" width="72" height="48"></a></li><?php endforeach; ?></ul></td><?php endif; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php if ($pages > 1): ?>
  <nav class="pager" aria-label="Pages"><?php for ($p = 1; $p <= $pages; $p++): ?><?= $p === $page ? '<span aria-current="page">' . $p . '</span>' : '<a href="?file=' . rawurlencode($file) . '&amp;page=' . $p . '">' . $p . '</a>' ?><?php endfor; ?></nav>
  <?php endif; ?>
</main>
<footer class="ft"><div class="wrap">XML sitemaps follow the <a href="https://www.sitemaps.org/protocol.html" rel="noopener">sitemaps.org protocol</a>.</div></footer>
</body>
</html>
