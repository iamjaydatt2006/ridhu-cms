<?php

declare(strict_types=1);

/**
 * Ridhu CMS SEO validator — crawls a running site and checks the HTML <head>, the JSON-LD graph and the
 * sitemaps that the SEO engine produced. No dependencies; uses the site's own sitemaps to find pages.
 *
 *   php tools/seo-validate.php http://127.0.0.1:8099
 *   php tools/seo-validate.php http://127.0.0.1:8099 --host=blueticknews.com    # simulate the production host
 *   php tools/seo-validate.php https://blueticknews.com --max=200
 *
 * Exit code 0 = no errors (warnings allowed), 1 = errors found.
 * This complements — it does not replace — Google's Rich Results Test and Search Console.
 */

$base = rtrim((string) ($argv[1] ?? ''), '/');
if ($base === '' || !preg_match('#^https?://#', $base)) {
    fwrite(STDERR, "Usage: php tools/seo-validate.php <base-url> [--host=example.com] [--max=60]\n");
    exit(2);
}
$opts = [];
foreach (array_slice($argv, 2) as $a) {
    if (preg_match('/^--(\w+)=(.*)$/', $a, $m)) { $opts[$m[1]] = $m[2]; }
}
$host = $opts['host'] ?? '';
$max  = (int) ($opts['max'] ?? 60);
$production = $host !== '' || !preg_match('#//(localhost|127\.|192\.168\.|\[::1\])#', $base);
$expectHost = $host !== '' ? $host : (string) parse_url($base, PHP_URL_HOST);

$errors = 0; $warnings = 0; $checked = 0;
$report = static function (string $level, string $where, string $msg) use (&$errors, &$warnings): void {
    $level === 'ERROR' ? $errors++ : $warnings++;
    echo str_pad($level, 6) . ' ' . $where . ' — ' . $msg . "\n";
};

/** GET a URL of the site (optionally with a Host override). @return array{0:int,1:string,2:array} */
$get = static function (string $url) use ($base, $host): array {
    if ($host !== '') {            // map https://<host>/path back onto the server under test
        $url = preg_replace('#^https?://' . preg_quote($host, '#') . '#', $base, $url);
    }
    $ctx = stream_context_create(['http' => ['ignore_errors' => true, 'follow_location' => 0, 'timeout' => 20,
        'header' => ($host !== '' ? "Host: $host\r\n" : '') . "User-Agent: RidhuSEOValidator/1.0 (bot)\r\n"]]);
    $body = @file_get_contents($url, false, $ctx);
    $hdrs = $http_response_header ?? [];
    $code = preg_match('#HTTP/\S+\s+(\d{3})#', $hdrs[0] ?? '', $m) ? (int) $m[1] : 0;
    return [$code, (string) $body, $hdrs];
};
$isoOk = static fn (string $d): bool => (bool) preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}([+-]\d{2}:\d{2}|Z)$/', $d);
$absOk = static function (string $u) use ($production, $expectHost): bool {
    if (!preg_match('#^https?://#', $u)) { return false; }
    if ($production) {
        $h = (string) parse_url($u, PHP_URL_HOST);
        return !preg_match('/^(localhost|127\.|192\.168\.|10\.)/', $h);
    }
    return true;
};

/* ---------------------------------------------------------------- sitemaps */
$siteUrl = $host !== '' ? 'https://' . $host : $base;
$urls = [$siteUrl . '/'];
[$code, $xml] = $get($siteUrl . '/sitemap.xml');
$parseXml = static function (string $xml, string $where) use ($report): ?DOMDocument {
    $d = new DOMDocument();
    if ($xml === '' || !@$d->loadXML($xml)) { $report('ERROR', $where, 'not well-formed XML'); return null; }
    return $d;
};
if ($code !== 200) {
    $report('ERROR', '/sitemap.xml', "HTTP $code");
} elseif ($idx = $parseXml($xml, '/sitemap.xml')) {
    if ($idx->documentElement->namespaceURI !== 'http://www.sitemaps.org/schemas/sitemap/0.9') { $report('ERROR', '/sitemap.xml', 'wrong namespace'); }
    foreach ($idx->getElementsByTagName('loc') as $loc) {
        $part = trim($loc->textContent);
        if (!$absOk($part)) { $report('ERROR', '/sitemap.xml', "non-public sitemap URL $part"); }
        [$pc, $px] = $get($part);
        $pd = $pc === 200 ? $parseXml($px, $part) : null;
        if ($pc !== 200) { $report('ERROR', $part, "HTTP $pc"); continue; }
        if (!$pd) { continue; }
        $seen = [];
        foreach ($pd->getElementsByTagName('url') as $u) {
            $l = trim((string) $u->getElementsByTagName('loc')->item(0)?->textContent);
            if (isset($seen[$l])) { $report('ERROR', $part, "duplicate URL $l"); }
            $seen[$l] = true;
            if (!$absOk($l)) { $report('ERROR', $part, "non-public URL $l"); }
            $lm = $u->getElementsByTagName('lastmod')->item(0)?->textContent;
            if ($lm !== null && !$isoOk(trim($lm))) { $report('ERROR', $part, "bad lastmod '$lm' for $l"); }
            $urls[] = $l;
        }
        if (count($seen) > 50000) { $report('ERROR', $part, 'more than 50,000 URLs'); }
    }
}
[$code, $xml] = $get($siteUrl . '/news-sitemap.xml');
if ($code !== 200) {
    $report('ERROR', '/news-sitemap.xml', "HTTP $code");
} elseif ($nd = $parseXml($xml, '/news-sitemap.xml')) {
    $n = $nd->getElementsByTagNameNS('http://www.google.com/schemas/sitemap-news/0.9', 'news');
    if ($n->length > 1000) { $report('ERROR', '/news-sitemap.xml', 'more than 1,000 news URLs'); }
    foreach ($n as $item) {
        foreach (['name', 'language', 'publication_date', 'title'] as $tag) {
            if ($item->getElementsByTagNameNS('http://www.google.com/schemas/sitemap-news/0.9', $tag)->length !== 1) {
                $report('ERROR', '/news-sitemap.xml', "news entry without <news:$tag>");
            }
        }
    }
}
[$code, $robots] = $get($siteUrl . '/robots.txt');
if ($code !== 200) { $report('ERROR', '/robots.txt', "HTTP $code"); }
elseif ($production && !str_contains($robots, 'Sitemap: https://' . $expectHost . '/sitemap.xml')) { $report('ERROR', '/robots.txt', 'missing Sitemap line for the production domain'); }

/* -------------------------------------------------------------- page sample */
$fixed = ['/search?q=news', '/search', '/no-such-page-xyz'];
$byType = [];
foreach (array_unique($urls) as $u) {
    $path = (string) parse_url($u, PHP_URL_PATH);
    $t = preg_match('#^/(article|category|tag|author|web-story)/#', $path, $m) ? $m[1] : ($path === '/' ? 'home' : 'page');
    $byType[$t][] = $u;
}
$sample = [];
foreach ($byType as $t => $list) {              // a spread of every page type, capped
    foreach (array_slice($list, 0, max(3, (int) ($max / max(1, count($byType))))) as $u) { $sample[] = $u; }
}
foreach ($fixed as $f) { $sample[] = $siteUrl . $f; }
$sample = array_slice(array_values(array_unique($sample)), 0, $max + count($fixed));

$KNOWN = ['NewsMediaOrganization', 'Organization', 'WebSite', 'WebPage', 'CollectionPage', 'ProfilePage', 'AboutPage', 'ContactPage',
          'SearchResultsPage', 'BreadcrumbList', 'NewsArticle', 'Article', 'Person', 'ImageObject', 'VideoObject', 'ItemList'];
$titles = []; $descs = [];

foreach ($sample as $url) {
    [$code, $html, $hdrs] = $get($url);
    $path = (string) parse_url($url, PHP_URL_PATH) . (parse_url($url, PHP_URL_QUERY) ? '?' . parse_url($url, PHP_URL_QUERY) : '');
    $is404 = str_contains($path, 'no-such-page');
    if ($is404 ? $code !== 404 : $code !== 200) { $report('ERROR', $path, "HTTP $code"); continue; }
    $checked++;
    $doc = new DOMDocument();
    @$doc->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
    $xp = new DOMXPath($doc);
    $one = static fn (string $q): array => iterator_to_array($xp->query($q));
    $meta = static function (string $attr, string $name) use ($xp): array {
        $out = [];
        foreach ($xp->query("//head/meta[@$attr='$name']") as $n) { $out[] = (string) $n->getAttribute('content'); }
        return $out;
    };

    // ---- head: single-valued tags
    $t = $one('//head/title');
    if (count($t) !== 1) { $report('ERROR', $path, count($t) . ' <title> tags'); }
    $title = trim((string) ($t[0]->textContent ?? ''));
    foreach ([['name', 'description'], ['name', 'robots'], ['property', 'og:title'], ['property', 'og:type'], ['property', 'og:description'],
              ['name', 'twitter:card'], ['name', 'twitter:title']] as [$a, $n]) {
        $c = count($meta($a, $n));
        if ($c !== 1) { $report('ERROR', $path, "$c × $n"); }
    }
    foreach ([['property', 'og:url'], ['property', 'og:image'], ['name', 'twitter:image'], ['property', 'article:published_time'], ['property', 'article:modified_time']] as [$a, $n]) {
        if (count($meta($a, $n)) > 1) { $report('ERROR', $path, "duplicate $n"); }
    }
    $desc   = $meta('name', 'description')[0] ?? '';
    $robots = $meta('name', 'robots')[0] ?? '';
    $canon  = $one("//head/link[@rel='canonical']");
    if (count($canon) > 1) { $report('ERROR', $path, count($canon) . ' canonical links'); }
    $canonUrl = isset($canon[0]) ? $canon[0]->getAttribute('href') : '';
    $noindex = str_contains($robots, 'noindex');
    if (!$noindex && !$is404 && $canonUrl === '') { $report('ERROR', $path, 'indexable page without canonical'); }
    if ($canonUrl !== '' && !$absOk($canonUrl)) { $report('ERROR', $path, "canonical not public/absolute: $canonUrl"); }
    if ($canonUrl !== '' && $production && !str_starts_with($canonUrl, 'https://')) { $report('ERROR', $path, 'canonical is not https'); }
    if (preg_match('/[?&](utm_|fbclid|gclid)/', $canonUrl)) { $report('ERROR', $path, 'tracking parameter in canonical'); }
    $ogUrl = $meta('property', 'og:url')[0] ?? '';
    if ($ogUrl !== '' && $canonUrl !== '' && $ogUrl !== $canonUrl) { $report('ERROR', $path, 'og:url differs from canonical'); }
    foreach (array_merge($meta('property', 'og:image'), $meta('name', 'twitter:image')) as $img) {
        if (!$absOk($img)) { $report('ERROR', $path, "image URL not absolute/public: $img"); }
    }
    if (str_starts_with($path, '/search') && !$noindex) { $report('ERROR', $path, 'internal search page is indexable'); }
    if ($is404 && !$noindex) { $report('ERROR', $path, '404 page is indexable'); }
    if (count($one('//h1')) !== 1 && !(str_starts_with($path, '/web-stories/') && $path !== '/web-stories/' && !str_starts_with($path, '/web-stories/category/') && !str_starts_with($path, '/web-stories/tag/'))) { $report('WARN', $path, count($one('//h1')) . ' <h1> elements'); }
    if (!$noindex && !$is404) {
        $titles[$title][] = $path;
        if ($desc !== '') { $descs[$desc][] = $path; }
    }
    foreach ($one('//img[not(@alt)]') as $img) { $report('WARN', $path, 'img without alt: ' . substr((string) $img->getAttribute('src'), 0, 60)); }

    // ---- JSON-LD
    $ld = $one("//script[@type='application/ld+json']");
    if (count($ld) !== 1) { $report('ERROR', $path, count($ld) . ' JSON-LD blocks (expected one @graph)'); }
    if ($ld === []) { continue; }
    $data = json_decode((string) $ld[0]->textContent, true);
    if (!is_array($data) || !isset($data['@graph'])) { $report('ERROR', $path, 'JSON-LD invalid or without @graph: ' . json_last_error_msg()); continue; }
    if (($data['@context'] ?? '') !== 'https://schema.org') { $report('ERROR', $path, '@context is not https://schema.org'); }
    $nodes = []; $types = [];
    foreach ($data['@graph'] as $n) {
        $id = $n['@id'] ?? null;
        if ($id !== null && isset($nodes[$id])) { $report('ERROR', $path, "duplicate entity $id"); }
        if ($id !== null) { $nodes[$id] = $n; }
        $ty = (string) ($n['@type'] ?? '');
        if (!in_array($ty, $KNOWN, true)) { $report('ERROR', $path, "unexpected @type '$ty'"); }
        $types[$ty] = ($types[$ty] ?? 0) + 1;
    }
    foreach (['NewsArticle', 'BreadcrumbList', 'WebSite', 'NewsMediaOrganization'] as $single) {
        if (($types[$single] ?? 0) > 1) { $report('ERROR', $path, "$single appears {$types[$single]} times"); }
    }
    array_walk_recursive($data, static function ($v, $k) use ($path, $report, $isoOk): void {
        if (in_array($k, ['datePublished', 'dateModified', 'uploadDate'], true) && !$isoOk((string) $v)) { $report('ERROR', $path, "$k '$v' is not ISO 8601"); }
    });
    $refs = [];
    $walk = static function ($v) use (&$walk, &$refs): void {
        if (!is_array($v)) { return; }
        if (count($v) === 1 && isset($v['@id'])) { $refs[] = $v['@id']; return; }
        foreach ($v as $x) { $walk($x); }
    };
    foreach ($data['@graph'] as $n) { foreach ($n as $k => $v) { if ($k !== '@id') { $walk($v); } } }
    $defs = [];                                     // nested definitions ({"@id": …, other props}) are valid too
    $collect = static function ($v) use (&$collect, &$defs): void {
        if (!is_array($v)) { return; }
        if (isset($v['@id']) && count($v) > 1) { $defs[$v['@id']] = true; }
        foreach ($v as $x) { $collect($x); }
    };
    $collect($data['@graph']);
    foreach (array_unique($refs) as $r) { if (!isset($nodes[$r]) && !isset($defs[$r])) { $report('ERROR', $path, "dangling @id reference $r"); } }
    foreach ($nodes as $id => $n) { if (!$absOk((string) $id)) { $report('ERROR', $path, "entity @id not public/absolute: $id"); } }

    if (isset($types['NewsArticle'])) {
        $art = array_values(array_filter($data['@graph'], static fn ($n): bool => ($n['@type'] ?? '') === 'NewsArticle'))[0];
        foreach (['headline', 'datePublished', 'dateModified', 'author', 'publisher', 'image', 'mainEntityOfPage'] as $req) {
            if (empty($art[$req])) { $report($req === 'image' ? 'WARN' : 'ERROR', $path, "NewsArticle without $req"); }
        }
        if (mb_strlen((string) ($art['headline'] ?? '')) > 110) { $report('ERROR', $path, 'headline longer than 110 characters'); }
        if (!empty($art['datePublished']) && !empty($art['dateModified']) && strtotime($art['dateModified']) < strtotime($art['datePublished'])) {
            $report('ERROR', $path, 'dateModified is before datePublished');
        }
        if (($meta('property', 'article:published_time')[0] ?? '') !== ($art['datePublished'] ?? '')) { $report('ERROR', $path, 'article:published_time ≠ datePublished'); }
        if (($meta('property', 'article:modified_time')[0] ?? '') !== ($art['dateModified'] ?? '')) { $report('ERROR', $path, 'article:modified_time ≠ dateModified'); }
        if (($meta('property', 'og:type')[0] ?? '') !== 'article') { $report('ERROR', $path, 'og:type is not article'); }
        foreach ((array) ($art['author'] ?? []) as $au) {
            $an = $nodes[$au['@id'] ?? ''] ?? null;
            if (!$an || empty($an['name'])) { $report('ERROR', $path, 'author reference has no named entity'); }
        }
        $pub = $nodes[$art['publisher']['@id'] ?? ''] ?? null;
        if (!$pub || empty($pub['logo'])) { $report('ERROR', $path, 'publisher without logo'); }
        $vis = array_map(static fn ($t) => trim($t), $meta('property', 'og:title'));
        if ($vis === []) { $report('ERROR', $path, 'no og:title'); }
    }
    // ---- visible breadcrumb ↔ BreadcrumbList
    $bl = array_values(array_filter($data['@graph'], static fn ($n): bool => ($n['@type'] ?? '') === 'BreadcrumbList'))[0] ?? null;
    $vis = array_map(static fn ($li) => trim((string) $li->textContent), $one("//nav[@aria-label='Breadcrumb']//li"));
    if ($bl !== null) {
        $names = array_column($bl['itemListElement'], 'name');
        foreach ($bl['itemListElement'] as $i => $it) {
            if (($it['position'] ?? 0) !== $i + 1) { $report('ERROR', $path, 'breadcrumb positions not sequential'); break; }
            if (!$absOk((string) ($it['item'] ?? ''))) { $report('ERROR', $path, 'breadcrumb item URL not absolute'); }
        }
        if ($vis === []) {
            $report('ERROR', $path, 'BreadcrumbList without a visible breadcrumb');
        } elseif (count($vis) !== count($names) || array_slice($vis, 0, -1) !== array_slice($names, 0, -1)) {
            $report('ERROR', $path, 'visible breadcrumb (' . implode(' > ', $vis) . ') ≠ BreadcrumbList (' . implode(' > ', $names) . ')');
        }
    }
}
foreach ($titles as $t => $paths) { if (count($paths) > 1) { $report('WARN', implode(', ', array_slice($paths, 0, 3)), "same <title> on " . count($paths) . " pages: $t"); } }
foreach ($descs as $d => $paths) { if (count($paths) > 1) { $report('WARN', implode(', ', array_slice($paths, 0, 3)), 'same description on ' . count($paths) . ' pages'); } }

echo "\nChecked " . count(array_unique($urls)) . " sitemap URLs, $checked pages in detail. Errors: $errors, warnings: $warnings\n";
exit($errors > 0 ? 1 : 0);
