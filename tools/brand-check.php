<?php

declare(strict_types=1);

/**
 * Brand-independence check: crawl a running site (public pages, feeds, sitemaps, manifest, API, error pages, and every
 * admin page after signing in) and report any trace of the bundled demo identity (Blue Tick News and the older demo
 * brands). Run it against a CLEAN install (installed without demo content); CI does this after a fresh web install.
 *
 *   php tools/brand-check.php http://127.0.0.1:8099 ADMIN_USER ADMIN_PASSWORD
 *
 * Exit 1 when a trace or a server error is found.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if ($argc < 4) {
    fwrite(STDERR, "usage: php tools/brand-check.php BASE_URL ADMIN_USER ADMIN_PASSWORD\n");
    exit(2);
}
[, $base, $user, $pass] = $argv;
$base = rtrim($base, '/');
$needles = '/blue ?tick|bluetick|blueticknewslive|9837484584|bharat ?vistaar|maheka|gaurkiaavaj|\/assets\/demo\/|\bagra\b|oshiwara|andheri/i';
$jar = tempnam(sys_get_temp_dir(), 'cj');
$get = static function (string $url, ?array $post = null) use ($jar): array {
    $c = curl_init($url);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_TIMEOUT => 30, CURLOPT_FOLLOWLOCATION => false, CURLOPT_HEADER => false]);
    if ($post !== null) { curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post)); }
    $b = (string) curl_exec($c); $code = curl_getinfo($c, CURLINFO_RESPONSE_CODE); $ct = (string) curl_getinfo($c, CURLINFO_CONTENT_TYPE);
    return [$code, $b, $ct, (string) curl_getinfo($c, CURLINFO_REDIRECT_URL)];
};
$host = parse_url($base, PHP_URL_HOST) . ':' . parse_url($base, PHP_URL_PORT);
$seen = []; $queue = ['/', '/robots.txt', '/sitemap.xml', '/feed.xml', '/feed.json', '/atom.xml', '/manifest.php', '/api/v1/site', '/api/v1/home', '/sitemap/', '/search?q=a', '/page-does-not-exist', '/sw.js',
    '/about-us.php', '/contact-us.php', '/privacy-policy.php', '/terms-of-use.php', '/cookie-policy.php', '/disclaimer.php', '/advertise.php', '/web-stories/', '/article/', '/category/', '/tag/', '/errors/500.html', '/sitemap.xsl',
    '/news-sitemap.xml', '/page-sitemap.xml', '/category-sitemap.xml', '/image-sitemap.xml', '/feed/breaking.xml'];
$hits = []; $pages = 0; $bad = [];
$scan = static function (string $u, string $body) use ($needles, &$hits): void {
    if (preg_match_all($needles, $body, $m, PREG_OFFSET_CAPTURE)) {
        foreach (array_slice($m[0], 0, 2) as [$w, $off]) { $hits[] = $u . ' → "' . $w . '" … ' . trim(preg_replace('/\s+/', ' ', substr($body, max(0, $off - 60), 140))); }
    }
};
while ($queue && $pages < 400) {
    $u = array_shift($queue);
    if (isset($seen[$u])) continue;
    $seen[$u] = 1;
    [$code, $body, $ct] = $get($base . $u);
    $pages++;
    if ($code >= 500) { $bad[] = "$u → HTTP $code"; }
    $scan($u, $body);
    if (str_contains($ct, 'html') || str_contains($ct, 'xml')) {
        preg_match_all('~(?:href|src)="(?:https?://' . preg_quote($host, '~') . ')?(/[^"#]*)"~', $body, $mm);
        foreach ($mm[1] as $l) {
            $l = html_entity_decode($l);
            if (str_starts_with($l, '/admin') || isset($seen[$l]) || preg_match('~\.(png|jpe?g|webp|gif|svg|ico|woff2?)(\?|$)~', $l)) continue;
            if (str_starts_with($l, '/assets/') && !preg_match('~\.(css|js)(\?|$)~', $l)) continue;
            $queue[] = $l;
        }
    }
}
$pub = $pages;
// admin: log in, then every admin page
[, $login] = $get($base . '/admin/login.php');
preg_match('/name="_csrf" value="([^"]+)"/', $login, $t);
$scan('/admin/login.php', $login);
$get($base . '/admin/login.php', ['_csrf' => $t[1] ?? '', 'identifier' => $user, 'password' => $pass]);
[$dashCode, $dash] = $get($base . '/admin/index.php');
if ($dashCode !== 200 || str_contains($dash, 'name="identifier"')) {
    echo "could not sign in as $user\n";
    exit(1);
}
$adm = ['index.php', 'articles.php', 'article-edit.php', 'verify-news.php', 'categories.php', 'tags.php', 'web-stories.php', 'web-story-edit.php', 'live-blogs.php', 'live-tv.php', 'comments.php', 'messages.php', 'push.php',
    'media.php', 'media-trash.php', 'media-galleries.php', 'media-settings.php', 'ads.php', 'reporters.php', 'reporter-edit.php', 'permissions.php', 'pages.php', 'pages.php?edit=about-us', 'profile.php', 'settings.php',
    'appearance.php', 'appearance.php?tab=home', 'appearance.php?tab=nav', 'appearance.php?tab=footer', 'error-pages.php', 'seo.php', 'seo.php?tab=sitemaps', 'seo.php?tab=robots', 'seo.php?tab=feeds', 'seo.php?tab=canonical',
    'seo.php?tab=validation', 'seo.php?tab=logs', 'seo-audit.php', 'seo-redirects.php', 'seo-schema.php?url=%2F', 'seo-analyzer.php', 'system.php', 'system.php?tab=cache', 'help-google-analytics.php', 'help-youtube-api.php',
    'admin.css', 'admin.js', 'editor.js', 'seo-analyzer.js', 'media.js', 'story-editor.js', 'appearance.js', 'seo.js'];
$na = 0;
foreach ($adm as $p) {
    [$code, $body, , $to] = $get($base . '/admin/' . $p);
    // an old address that the admin forwards to its current one (pages.php?edit=about-us → ?edit=1): the page it
    // leads to is checked; a forward to the sign-in page is still an error
    $toPath = (string) parse_url($to, PHP_URL_PATH);
    if (in_array($code, [301, 302, 303], true) && str_starts_with($toPath, '/admin/') && !str_ends_with($toPath, '/login.php')) {
        [$code, $body] = $get($to);
    }
    $na++;
    if ($code !== 200) { $bad[] = "/admin/$p → HTTP $code"; }
    $scan('/admin/' . $p, $body);
}
echo "public URLs fetched: $pub, admin pages: $na\n";
echo $bad ? "ERRORS:\n  " . implode("\n  ", $bad) . "\n" : "no 5xx / admin errors\n";
echo $hits ? count($hits) . " demo-brand traces:\n  " . implode("\n  ", array_slice(array_unique($hits), 0, 40)) . "\n" : "no demo-brand traces\n";
if (!str_contains($login, 'name="identifier"')) {
    echo "the admin sign-in page was not found\n";
    exit(1);
}
exit($hits === [] && $bad === [] ? 0 : 1);
