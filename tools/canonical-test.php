<?php

declare(strict_types=1);

/**
 * Canonical addresses and redirects over HTTP, for an installation at a domain root or in a subfolder.
 *
 *   php tools/canonical-test.php --base=http://127.0.0.1:8099            (PHP development server, router.php)
 *   php tools/canonical-test.php --base=http://127.0.0.1:8080/sub        (Apache / LiteSpeed, .htaccess, a subfolder)
 *   [--require-content]  fail when the site links to no stories or categories (a site with demo content)
 *
 * Pages of every route type are found through the site's own links (home, lists, Web Stories, authors, live, the
 * sitemaps). For each one:
 *  - it answers 200 with exactly one <link rel="canonical">, absolute, on the installation's address and folder,
 *    pointing to itself in its preferred form (App\Url::preferred), and og:url equals it;
 *  - the other trailing-slash form answers one 301 straight to the preferred address with the query string unchanged
 *    (tracking and unknown parameters included), and that address answers 200: no chains, no loops;
 * plus: /index.php and duplicate slashes, sitemap addresses in their preferred form, and a forged Host header never
 * reaching a canonical. Read-only (GET requests only). Exit 1 on any failure.
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
$o = getopt('', ['base:', 'max::', 'require-content']);
$base = rtrim((string) ($o['base'] ?? ''), '/');
if (!preg_match('#^https?://[^/]+(/[A-Za-z0-9._~/-]*)?$#', $base)) {
    fwrite(STDERR, "Usage: php tools/canonical-test.php --base=http://host[:port][/folder] [--max=6]\n");
    exit(2);
}
require dirname(__DIR__) . '/src/Url.php';

use App\Url;

$folder = rtrim((string) parse_url($base, PHP_URL_PATH), '/');
$max = max(1, (int) ($o['max'] ?? 6));        // pages per route type
$pass = 0;
$fail = 0;
$check = static function (bool $ok, string $what, string $detail = '') use (&$pass, &$fail): void {
    $ok ? $pass++ : $fail++;
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . ($detail !== '' && !$ok ? "  [$detail]" : '') . "\n";
};
/** @return array{code:int,location:string,body:string} */
$get = static function (string $url, array $headers = []): array {
    $c = curl_init($url);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => $headers,
        CURLOPT_SSL_VERIFYPEER => false, CURLOPT_HEADER => true]);
    $raw = (string) curl_exec($c);
    $hs = (int) curl_getinfo($c, CURLINFO_HEADER_SIZE);
    $code = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    $head = substr($raw, 0, $hs);
    $loc = preg_match('/^Location:\s*(\S+)/mi', $head, $m) ? trim($m[1]) : '';
    if ($loc !== '' && !preg_match('#^https?://#i', $loc)) {   // a relative Location, resolved against the request
        $p = parse_url($url);
        $loc = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '') . (str_starts_with($loc, '/') ? $loc : '/' . $loc);
    }
    return ['code' => $code, 'location' => $loc, 'body' => substr($raw, $hs)];
};
/** @return array{canonicals:list<string>,og:string} */
$seo = static function (string $html): array {
    preg_match_all('#<link\b(?=[^>]*\brel\s*=\s*["\']?canonical\b)[^>]*>#i', $html, $m);
    $c = [];
    foreach ($m[0] as $tag) {
        $c[] = preg_match('#\bhref\s*=\s*["\']([^"\']*)["\']#i', $tag, $h) ? html_entity_decode($h[1]) : '';
    }
    $og = preg_match('#<meta\s+property="og:url"\s+content="([^"]*)"#i', $html, $g) ? html_entity_decode($g[1]) : '';
    return ['canonicals' => $c, 'og' => $og];
};
/** Routes (relative to the folder) linked from $html on this installation. @return list<string> */
$links = static function (string $html) use ($base, $folder): array {
    preg_match_all('#\bhref\s*=\s*["\']([^"\'\#]+)["\']#i', $html, $m);
    $origin = substr($base, 0, strlen($base) - strlen($folder));
    $out = [];
    foreach ($m[1] as $h) {
        $h = html_entity_decode($h);
        if (str_starts_with($h, '/') && !str_starts_with($h, '//')) {
            $h = $origin . $h;
        }
        if (!str_starts_with($h, $base . '/')) {
            continue;
        }
        $path = (string) parse_url($h, PHP_URL_PATH);
        $out[] = Url::route($path, $folder);
    }
    return array_values(array_unique($out));
};
$type = static function (string $route): ?string {
    return match (true) {
        (bool) preg_match('#^web-stories/(category|tag)/[^/]+$#', $route, $m) => 'web-stories/' . $m[1],
        (bool) preg_match('#^(article|category|tag|live|gallery|page|web-stories)/[^/]+$#', $route, $m) => $m[1],
        (bool) preg_match('#^author/[^/]+/$#', $route) => 'author',
        default => null,
    };
};
$toggle = static fn (string $route): string => str_ends_with($route, '/') ? rtrim($route, '/') : $route . '/';

echo "Canonical addresses and redirects on $base\n";

// ------------------------------------------------------------------ discover pages of every route type
$routes = ['' => 'home', 'article/' => 'list', 'category/' => 'list', 'tag/' => 'list', 'live/' => 'list', 'author/' => 'list', 'web-stories/' => 'list', 'sitemap/' => 'list'];
$perType = [];
foreach (array_keys($routes) as $r) {
    $page = $get($base . '/' . $r);
    if ($page['code'] !== 200) {
        continue;
    }
    foreach ($links($page['body']) as $l) {
        if (($t = $type($l)) !== null && Url::preferred($l) === $l && count($perType[$t] ?? []) < $max) {
            $perType[$t][$l] = true;
        }
    }
}
// and through the sitemaps, which list every published page by type
preg_match_all('#<loc>([^<]+)</loc>#', $get($base . '/sitemap.xml')['body'], $sx);
foreach (array_slice($sx[1], 0, 12) as $file) {
    $body = $get($base . '/' . Url::route((string) parse_url(html_entity_decode($file), PHP_URL_PATH), $folder))['body'];
    preg_match_all('#<loc>([^<]+)</loc>#', $body, $lx);
    foreach ($lx[1] as $loc) {
        $l = Url::route((string) parse_url(html_entity_decode($loc), PHP_URL_PATH), $folder);
        if (($t = $type($l)) !== null && Url::preferred($l) === $l && count($perType[$t] ?? []) < $max) {
            $perType[$t][$l] = true;
        }
    }
}
foreach ($perType as $t => $list) {
    foreach (array_keys($list) as $l) {
        $routes[$l] = $t;
    }
}
echo '  found: ' . implode(', ', array_map(static fn (string $t): string => $t . ' ' . count($perType[$t]), array_keys($perType))) . "\n";
if (isset($o['require-content'])) {
    $check(isset($perType['article'], $perType['category']), 'the site links to stories and categories (the test has pages to check)', implode(', ', array_keys($perType)));
}
// the site's own hosts: the one tested and the canonical host the site is configured for (Settings → SEO)
$home = $seo($get($base . '/')['body'])['canonicals'][0] ?? '';
$hosts = array_values(array_unique(array_filter([strtolower((string) parse_url($base, PHP_URL_HOST)), strtolower((string) parse_url($home, PHP_URL_HOST))])));
$ours = static fn (string $u): bool => in_array(strtolower((string) parse_url($u, PHP_URL_HOST)), $hosts, true)
    && str_starts_with((string) parse_url($u, PHP_URL_PATH), $folder . '/');
echo '  site hosts: ' . implode(', ', $hosts) . "\n";

// ------------------------------------------------------------------ every page: one self-referencing canonical
$seen = [];
foreach ($routes as $route => $t) {
    $url = $base . '/' . $route;
    $r = $get($url);
    if ($t === 'list' && $r['code'] === 404) {
        continue;                                     // an empty optional list (no live blogs, no public authors)
    }
    $s = $seo($r['body']);
    $label = '/' . $route . ' (' . $t . ')';
    $check($r['code'] === 200, $label . ' answers 200', 'HTTP ' . $r['code'] . ($r['location'] !== '' ? ' → ' . $r['location'] : ''));
    if ($r['code'] !== 200) {
        continue;
    }
    $check(count($s['canonicals']) === 1, $label . ' has exactly one canonical', count($s['canonicals']) . ': ' . implode(' | ', $s['canonicals']));
    $canon = $s['canonicals'][0] ?? '';
    $cpath = (string) parse_url($canon, PHP_URL_PATH);
    $own = preg_match('#^https?://#', $canon) === 1 && str_starts_with($cpath, $folder . '/') && Url::route($cpath, $folder) === $route;
    $external = $canon !== '' && !$ours($canon);
    if ($t === 'article' && $external) {
        $check(true, $label . ' names a custom canonical set by the editor');
    } else {
        $check($own, $label . ' canonical is its own absolute address in its preferred form', $canon);
    }
    $check($s['og'] === '' || $s['og'] === $canon, $label . ' og:url equals the canonical', $s['og']);
    if ($canon !== '' && !$external) {
        $check(!isset($seen[$canon]), $label . ' shares its canonical with no other page', $seen[$canon] ?? '');
        $seen[$canon] = $label;
    }
    // the other form: one 301 to this page, the query string as it was
    if ($route === '') {
        continue;
    }
    $q = '?utm_source=canonical-test&b=2&a=1&a=3';
    $alt = $get($base . '/' . $toggle($route) . $q);
    $check($alt['code'] === 301 && $alt['location'] === $url . $q, '/' . $toggle($route) . ' answers one 301 to the preferred address, query unchanged',
        'HTTP ' . $alt['code'] . ' → ' . $alt['location']);
    // without a query (lists normalise their own parameters, which stays as it was), the 301 leads straight to a 200
    $plain = $get($base . '/' . $toggle($route));
    $next = $plain['code'] === 301 ? $get($plain['location']) : ['code' => 0, 'location' => ''];
    $check($plain['location'] === $url && $next['code'] === 200, '  … and that address answers 200 (no redirect chain or loop)', 'HTTP ' . $next['code'] . ' → ' . $next['location']);
}

// ------------------------------------------------------------------ the home page, duplicate slashes, loops
$r = $get($base . '/index.php?x=1');
$check($r['code'] === 301 && $r['location'] === $base . '/?x=1', '/index.php answers one 301 to the home page with its query', 'HTTP ' . $r['code'] . ' → ' . $r['location']);
$follow = static function (string $url) use ($get): array {
    $hops = [];
    for ($i = 0; $i < 6; $i++) {
        $r = $get($url);
        if ($r['code'] < 300 || $r['code'] >= 400 || $r['location'] === '') {
            return [$r['code'], $hops];
        }
        if (in_array($r['location'], $hops, true)) {
            return [-1, $hops];                       // a loop
        }
        $hops[] = $url = $r['location'];
    }
    return [-2, $hops];
};
foreach (['article', 'tag', 'web-stories/tag', 'author'] as $t) {
    $first = array_key_first($perType[$t] ?? []);
    if ($first === null) { continue; }
    [$code, $hops] = $follow($base . '//' . str_replace('/', '//', $toggle($first)));
    $check($code === 200 && count($hops) <= 2 && end($hops) === $base . '/' . $first, 'duplicate slashes and the wrong trailing slash end on the page in at most two 301s, no loop',
        $code . ' via ' . implode(' → ', $hops));
}

// ------------------------------------------------------------------ sitemaps use the preferred addresses
$index = $get($base . '/sitemap.xml');
$check($index['code'] === 200, 'the sitemap index answers 200', 'HTTP ' . $index['code']);
preg_match_all('#<loc>([^<]+)</loc>#', $index['body'], $sm);
$bad = [];
$n = 0;
foreach (array_slice($sm[1], 0, 12) as $file) {
    $file = html_entity_decode($file);
    $x = $get($base . '/' . Url::route((string) parse_url($file, PHP_URL_PATH), $folder));   // fetched here, whatever host it names
    preg_match_all('#<loc>([^<]+)</loc>#', $x['body'], $lm);
    foreach (array_slice($lm[1], 0, 200) as $loc) {
        $loc = html_entity_decode($loc);
        $n++;
        $p = (string) parse_url($loc, PHP_URL_PATH);
        $route = Url::route($p, $folder);
        if (!$ours($loc) || (($want = Url::preferred($route)) !== null && $want !== $route)) {
            $bad[] = $loc;
        }
    }
}
$check($n > 0 && $bad === [], $n . ' sitemap addresses are on this installation in their preferred form', implode(', ', array_slice($bad, 0, 5)));

// ------------------------------------------------------------------ a forged Host header never reaches a canonical
$p = parse_url($base);
// (a redirect may keep the host the client asked for, e.g. the http → https rule; it must not lead anywhere else)
$evil = 'evil.example.com' . (isset($p['port']) ? ':' . $p['port'] : '');
$forged = $get($base . '/', ['Host: ' . $evil]);
$c = $seo($forged['body'])['canonicals'];
$check(!str_contains(implode(' ', $c), 'evil.example.com'), 'a forged Host header does not appear in the canonical', implode(' ', $c));
$lh = strtolower((string) parse_url($forged['location'], PHP_URL_HOST));
$check($forged['location'] === '' || $lh === 'evil.example.com' || in_array($lh, $hosts, true), 'a redirect for a forged Host goes to that host or to the site, never elsewhere', $forged['location']);

echo "\n" . ($fail === 0 ? "ALL $pass CHECKS PASSED\n" : "$fail FAILED, $pass passed\n");
exit($fail === 0 ? 0 : 1);
