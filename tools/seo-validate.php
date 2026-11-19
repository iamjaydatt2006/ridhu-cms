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

require dirname(__DIR__) . '/src/PageAudit.php';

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

$titles = []; $descs = [];

foreach ($sample as $url) {
    [$code, $html, $hdrs] = $get($url);
    $path = (string) parse_url($url, PHP_URL_PATH) . (parse_url($url, PHP_URL_QUERY) ? '?' . parse_url($url, PHP_URL_QUERY) : '');
    $is404 = str_contains($path, 'no-such-page');
    if ($is404 ? $code !== 404 : $code !== 200) { $report('ERROR', $path, "HTTP $code"); continue; }
    $checked++;
    // every per-page check lives in App\PageAudit (shared with Admin → SEO → Structured Data and SEO Audit)
    $res = App\PageAudit::inspect($html, $path, $production, $is404);
    foreach ($res['findings'] as [$lvl, $msg]) { $report($lvl, $path, $msg); }
    if (!$res['noindex'] && !$is404) {
        $titles[$res['title']][] = $path;
        if ($res['description'] !== '') { $descs[$res['description']][] = $path; }
    }
}
foreach ($titles as $t => $paths) { if (count($paths) > 1) { $report('WARN', implode(', ', array_slice($paths, 0, 3)), "same <title> on " . count($paths) . " pages: $t"); } }
foreach ($descs as $d => $paths) { if (count($paths) > 1) { $report('WARN', implode(', ', array_slice($paths, 0, 3)), 'same description on ' . count($paths) . ' pages'); } }

echo "\nChecked " . count(array_unique($urls)) . " sitemap URLs, $checked pages in detail. Errors: $errors, warnings: $warnings\n";
exit($errors > 0 ? 1 : 0);
