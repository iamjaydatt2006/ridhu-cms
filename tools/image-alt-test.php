<?php

declare(strict_types=1);

/**
 * Alt text of every image in the server-rendered HTML (what search engines and site audits read): home, lists, story
 * pages, categories, tags, authors, search, live blogs, Web Stories (the AMP slides too), static pages. Pages are found
 * through the site's own links and sitemaps. Every <img> and <amp-img> must have an alt attribute that is not empty
 * and is not a file name or an address; the only intentionally empty ones are decorative illustrations (.err-img).
 *
 *   php tools/image-alt-test.php --base=http://127.0.0.1:8099 [--max=4]
 *
 * Read-only (GET requests). Exit 1 on any failure.
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
$o = getopt('', ['base:', 'max::']);
$base = rtrim((string) ($o['base'] ?? ''), '/');
if (!preg_match('#^https?://[^/]+(/[A-Za-z0-9._~/-]*)?$#', $base)) {
    fwrite(STDERR, "Usage: php tools/image-alt-test.php --base=http://host[:port][/folder] [--max=4]\n");
    exit(2);
}
$max = max(1, (int) ($o['max'] ?? 4));
$get = static function (string $u): string {
    $c = curl_init($u);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 60, CURLOPT_SSL_VERIFYPEER => false]);
    return (string) curl_exec($c);
};
$folder = rtrim((string) parse_url($base, PHP_URL_PATH), '/');
$host = (string) parse_url($base, PHP_URL_HOST);

// ---- pages of every kind
$paths = ['/', '/article/', '/category/', '/tag/', '/author/', '/live/', '/web-stories/', '/search?q=a', '/about-us.php', '/contact-us.php', '/no-such-page-alt-test'];
$kinds = [];
$collect = static function (string $html) use (&$kinds, $folder, $host, $max): void {
    preg_match_all('#(?:href|<loc>)\s*=?\s*"?(https?://[^"<\s]+)#i', $html, $m);
    foreach ($m[1] as $u) {
        $u = html_entity_decode($u);
        if (strtolower((string) parse_url($u, PHP_URL_HOST)) !== strtolower($host) && !str_contains($html, '<urlset')) {
            continue;
        }
        $p = (string) parse_url($u, PHP_URL_PATH);
        if ($folder !== '' && str_starts_with($p, $folder . '/')) {
            $p = substr($p, strlen($folder));
        }
        $k = match (true) {
            (bool) preg_match('#^/web-stories/(category|tag)/[^/]+$#', $p, $x) => 'web-stories/' . $x[1],
            (bool) preg_match('#^/(article|category|tag|live|gallery|page|web-stories)/[^/]+$#', $p, $x) => $x[1],
            (bool) preg_match('#^/author/[^/]+/$#', $p) => 'author',
            default => null,
        };
        if ($k !== null && count($kinds[$k] ?? []) < $max) {
            $kinds[$k][$p] = true;
        }
    }
};
foreach (['/', '/web-stories/', '/live/', '/author/', '/tag/', '/category/'] as $p) {
    $collect($get($base . $p));
}
preg_match_all('#<loc>([^<]+)</loc>#', $get($base . '/sitemap.xml'), $sx);
foreach (array_slice($sx[1], 0, 12) as $f) {
    $collect($get($base . (string) preg_replace('#^https?://[^/]+' . preg_quote($folder, '#') . '#', '', html_entity_decode($f))));
}
foreach ($kinds as $list) {
    foreach (array_keys($list) as $p) {
        $paths[] = $p;
    }
}
$paths = array_values(array_unique($paths));

// ---- every image of every page
$pass = 0;
$fail = 0;
$seen = 0;
$bad = static fn (string $alt): bool => (bool) preg_match('#\.(jpe?g|png|webp|gif|avif|svg)$|^https?://|^/|^(image|photo|img|picture|untitled|thumbnail|dsc|screenshot)[\s_-]*\d*$#i', trim($alt));
echo "Image alt text on $base (" . count($paths) . ' pages; kinds: ' . implode(', ', array_map(static fn ($k) => $k . ' ' . count($kinds[$k]), array_keys($kinds))) . ")\n";
foreach ($paths as $p) {
    $h = $get($base . $p);
    preg_match_all('#<(img|amp-img)\b[^>]*>#i', $h, $mm);
    $problems = [];
    foreach ($mm[0] as $tag) {
        $seen++;
        $src = preg_match('#\bsrc\s*=\s*"([^"]*)"#i', $tag, $s) ? basename((string) parse_url(html_entity_decode($s[1]), PHP_URL_PATH)) : '?';
        $decor = (bool) preg_match('#\bclass\s*=\s*"[^"]*\berr-img\b#i', $tag);
        if (!preg_match('#\balt\s*=\s*("([^"]*)"|\'([^\']*)\')#i', $tag, $a)) {
            $problems[] = 'no alt attribute: ' . $src;
            continue;
        }
        $alt = html_entity_decode(($a[2] ?? '') . ($a[3] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (trim($alt) === '' && !$decor) {
            $problems[] = 'empty alt: ' . $src;
        } elseif ($bad($alt) || ($src !== '?' && strcasecmp(trim($alt), $src) === 0)) {
            $problems[] = 'a file name or address as alt ("' . $alt . '"): ' . $src;
        }
    }
    if ($problems === []) {
        $pass++;
        echo '  ok   ' . $p . ' (' . count($mm[0]) . " images)\n";
    } else {
        $fail++;
        echo '  FAIL ' . $p . ': ' . implode('; ', array_slice($problems, 0, 5)) . (count($problems) > 5 ? '; … ' . (count($problems) - 5) . ' more' : '') . "\n";
    }
}
$fail += $seen === 0 ? 1 : 0;
echo "\n" . ($fail === 0 ? "ALL $pass PAGES PASSED ($seen images)\n" : "$fail FAILED, $pass passed ($seen images)\n");
exit($fail === 0 ? 0 : 1);
