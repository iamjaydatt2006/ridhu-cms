<?php

declare(strict_types=1);

/**
 * Internal link and asset crawler.
 *
 *   php tools/site-crawl.php http://127.0.0.1:8099 [--max=3000] [--json=report.json]
 *
 * Starts at the home page, the archive directories, robots.txt, the sitemaps and feeds, follows every
 * internal <a href> (header, footer, mobile drawer, cards, breadcrumbs, pagination), and checks every
 * internal image, stylesheet and script it finds. Reports non-200 pages, redirect chains and loops,
 * broken assets, pages whose canonical points elsewhere or is missing, and which page linked to each problem.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$opts = [];
$base = 'http://127.0.0.1:8099';
foreach (array_slice($argv, 1) as $a) {          // options may come before or after the base URL
    if (preg_match('/^--(max|json)=(.+)$/', $a, $m)) { $opts[$m[1]] = $m[2]; } else { $base = $a; }
}
$base = rtrim($base, '/');
$max = (int) ($opts['max'] ?? 3000);
$host = (string) parse_url($base, PHP_URL_HOST);

$get = static function (string $url, bool $body = true): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30, CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
        CURLOPT_NOBODY => !$body, CURLOPT_HEADER => false, CURLOPT_USERAGENT => 'RidhuSiteCrawl/1.0', CURLOPT_ENCODING => '']);
    $html = (string) curl_exec($ch);
    $info = curl_getinfo($ch);
    curl_close($ch);
    return [(int) $info['http_code'], (string) ($info['redirect_url'] ?? ''), $html, (string) ($info['content_type'] ?? '')];
};
$norm = static function (string $href, string $from) use ($base, $host): ?string {
    $href = html_entity_decode(trim($href), ENT_QUOTES | ENT_HTML5);
    if ($href === '' || preg_match('#^(mailto:|tel:|javascript:|data:|\#|whatsapp:|sms:)#i', $href)) {
        return null;
    }
    if (str_starts_with($href, '//')) {
        $href = 'http:' . $href;
    } elseif (str_starts_with($href, '/')) {
        $href = $base . $href;
    } elseif (!preg_match('#^https?://#i', $href)) {
        $dir = preg_replace('#[^/]*$#', '', (string) parse_url($from, PHP_URL_PATH));
        $href = $base . $dir . $href;
    }
    $p = parse_url($href);
    if (($p['host'] ?? '') !== $host) {
        return null;
    }
    $u = $base . ($p['path'] ?? '/') . (isset($p['query']) ? '?' . $p['query'] : '');
    return preg_match('#^' . preg_quote($base, '#') . '/(admin|api)(/|$)#', $u) ? null : $u;   // the admin and API need a login
};

$queue = [$base . '/', $base . '/article/', $base . '/category/', $base . '/tag/', $base . '/robots.txt', $base . '/sitemap/', $base . '/search?q=news', $base . '/web-stories/'];
foreach (['sitemap.xml'] as $sm) {
    [$c, , $xml] = $get($base . '/' . $sm);
    if ($c === 200) {
        preg_match_all('#<loc>([^<]+)</loc>#', $xml, $m);
        foreach ($m[1] as $child) {
            [$cc, , $cx] = $get(str_replace(['https://blueticknews.com', 'http://blueticknews.com'], $base, $child));
            preg_match_all('#<loc>([^<]+)</loc>#', $cx, $mm);
            foreach ($mm[1] as $u) {
                $queue[] = str_replace(['https://blueticknews.com', 'http://blueticknews.com'], $base, html_entity_decode($u));
            }
        }
    }
}
$seen = [];
$pages = [];
$assets = [];
$from = [];
$problems = [];
$external = [];
while ($queue !== [] && count($pages) < $max) {
    $url = array_shift($queue);
    if (isset($seen[$url])) {
        continue;
    }
    $seen[$url] = true;
    [$code, $loc, $html, $type] = $get($url);
    $chain = [];
    $hop = $url;
    while (in_array($code, [301, 302, 307, 308], true) && count($chain) < 6) {
        $chain[] = $code . ' ' . $hop;
        $next = $norm($loc, $hop);
        if ($next === null) { break; }
        if (in_array($next, array_map(static fn ($c) => substr($c, 4), $chain), true)) { $problems[] = ['loop', $url, implode(' → ', $chain)]; break; }
        $hop = $next;
        [$code, $loc, $html, $type] = $get($hop);
    }
    if (count($chain) > 1) {
        $problems[] = ['redirect-chain', $url, implode(' → ', $chain) . ' → ' . $code . ' ' . $hop];
    }
    $pages[$url] = $code;
    if ($code !== 200) {
        $problems[] = ['status-' . $code, $url, 'linked from ' . implode(', ', array_slice(array_keys($from[$url] ?? []), 0, 3))];
        continue;
    }
    if (!str_contains($type, 'html')) {
        continue;
    }
    if (preg_match('#<link rel="canonical" href="([^"]+)"#', $html, $cm)) {
        $canon = str_replace(['https://blueticknews.com', 'http://blueticknews.com'], $base, html_entity_decode($cm[1]));
        $isNoindex = (bool) preg_match('#<meta name="robots" content="noindex#', $html);
        if (rtrim($canon, '/') !== rtrim($hop, '/') && !$isNoindex) {
            $problems[] = ['canonical-differs', $hop, $canon];
        }
    } elseif (!preg_match('#robots\.txt|/feed|\.xml|sitemap#', $hop)) {
        $problems[] = ['canonical-missing', $hop, ''];
    }
    preg_match_all('#<a\s[^>]*href="([^"]+)"#i', $html, $am);
    foreach ($am[1] as $h) {
        $u = $norm($h, $hop);
        if ($u !== null) {
            $from[$u][$hop] = true;
            if (!isset($seen[$u])) { $queue[] = $u; }
        }
    }
    preg_match_all('#<(img|script|source|link)\s([^>]*)>#i', $html, $tm, PREG_SET_ORDER);
    foreach ($tm as $t) {
        $attrs = $t[2];
        $list = [];
        if (strtolower($t[1]) === 'link') {
            if (!preg_match('#rel="(stylesheet|icon|preload|apple-touch-icon|manifest|modulepreload)"#i', $attrs) || !preg_match('#href="([^"]+)"#', $attrs, $hm)) { continue; }
            $list[] = $hm[1];
        } else {
            if (preg_match('#\ssrc="([^"]+)"#', ' ' . $attrs, $hm)) { $list[] = $hm[1]; }
            if (preg_match('#srcset="([^"]+)"#', $attrs, $ss)) {
                foreach (explode(',', $ss[1]) as $x) { $list[] = preg_split('/\s+/', trim($x))[0]; }
            }
        }
        foreach ($list as $a) {
            $u = $norm($a, $hop);
            if ($u !== null) { $assets[$u][$hop] = true; }
            elseif (preg_match('#^https?://#i', $a)) { $external[$a][$hop] = true; }
        }
    }
}
// external images: a HEAD request each (a broken remote picture is as visible to readers as a local one)
foreach ($external ?? [] as $u => $refs) {
    $ch = curl_init($u);
    curl_setopt_array($ch, [CURLOPT_NOBODY => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 15, CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4, CURLOPT_USERAGENT => 'Mozilla/5.0 RidhuSiteCrawl/1.0']);
    curl_exec($ch);
    $c = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    for ($try = 0; $c === 429 && $try < 3; $try++) {   // rate-limited, not broken: wait and ask again
        sleep(2 + $try * 2);
        curl_exec($ch);
        $c = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    }
    curl_close($ch);
    usleep(300000);
    if ($c !== 200) {
        $problems[] = ['external-' . $c, $u, 'used on ' . implode(', ', array_slice(array_keys($refs), 0, 2))];
    }
}
$badAssets = 0;
foreach ($assets as $u => $refs) {
    [$code] = $get($u, false);
    if ($code !== 200) {
        $badAssets++;
        $problems[] = ['asset-' . $code, $u, 'used on ' . implode(', ', array_slice(array_keys($refs), 0, 3))];
    }
}
$codes = array_count_values($pages);
ksort($codes);
echo 'Pages crawled: ' . count($pages) . ' (' . implode(', ', array_map(static fn ($c, $n) => "$c: $n", array_keys($codes), $codes)) . ")\n";
echo 'Assets checked: ' . count($assets) . ", broken: $badAssets; external images checked: " . count($external) . "\n";
echo 'Problems: ' . count($problems) . "\n";
foreach ($problems as [$k, $u, $d]) {
    echo str_pad($k, 18) . ' ' . $u . ($d !== '' ? '  — ' . $d : '') . "\n";
}
if (!empty($opts['json'])) {
    file_put_contents((string) $opts['json'], json_encode(['pages' => $pages, 'problems' => $problems], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}
exit($problems === [] ? 0 : 1);
