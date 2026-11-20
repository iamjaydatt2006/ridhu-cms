<?php

declare(strict_types=1);

/**
 * Integrations & Monetization tests (App\Integrations\*, App\Ads, /ads.txt, verification files, admin access).
 *
 *   php tools/integrations-test.php --yes --base=http://127.0.0.1:8099
 *
 * Changes the integration settings, adds custom code, ads, a test editor account and two stories, checks the real
 * pages over HTTP, and puts every setting back and deletes everything it added at the end (also on failure).
 */

if (PHP_SAPI !== 'cli' || !in_array('--yes', $argv, true)) {
    fwrite(STDERR, "Run with --yes --base=URL (changes settings temporarily, creates and deletes test data).\n");
    exit(2);
}
$opt = [];
foreach ($argv as $a) {
    if (preg_match('/^--([a-z]+)(?:=(.*))?$/', $a, $m)) { $opt[$m[1]] = $m[2] ?? '1'; }
}
$base = rtrim((string) ($opt['base'] ?? ''), '/');
if ($base === '') {
    fwrite(STDERR, "--base is required (a running copy of this site on the same database).\n");
    exit(2);
}
define('NO_SESSION', true);
require dirname(__DIR__) . '/includes/bootstrap.php';

use App\Ads;
use App\Database;
use App\Integrations\AdsTxt;
use App\Integrations\Config;
use App\Integrations\Log;
use App\Integrations\Render;
use App\Integrations\Snippets;
use App\Settings;

$pass = 0;
$fail = 0;
$check = static function (bool $ok, string $what, string $detail = '') use (&$pass, &$fail): void {
    if ($ok) { $pass++; echo "PASS $what\n"; } else { $fail++; echo "FAIL $what" . ($detail !== '' ? " — $detail" : '') . "\n"; }
};
$admin = (int) Database::scalar("SELECT id FROM users WHERE role = 'admin' AND status = 'active' ORDER BY id LIMIT 1");
$cat = (int) Database::scalar('SELECT id FROM categories ORDER BY id LIMIT 1');
$cat2 = (int) Database::scalar('SELECT id FROM categories WHERE id <> :c ORDER BY id LIMIT 1', [':c' => $cat]);
$_SESSION = ['auth_user_id' => $admin];

// ------------------------------------------------------------ remember everything we touch
$keys = [];
foreach (Config::AREAS as $defs) { $keys = array_merge($keys, array_keys($defs)); }
$saved = [];
foreach ($keys as $k) { $saved[$k] = Settings::raw($k); }
$logStart = (int) Database::scalar('SELECT COALESCE(MAX(id), 0) FROM integration_log');
$adStart = (int) Database::scalar('SELECT COALESCE(MAX(id), 0) FROM advertisements');
$snipStart = (int) Database::scalar('SELECT COALESCE(MAX(id), 0) FROM integration_snippets');
$adsActive = array_column(Database::select('SELECT id FROM advertisements WHERE is_active = 1'), 'id');
$snipActive = array_column(Database::select('SELECT id FROM integration_snippets WHERE is_active = 1'), 'id');
$made = [];
$editorId = 0;
$tag = 'it' . getmypid();

$set = static function (string $area, array $vals) use ($admin): array {
    $in = Config::area($area, false);
    foreach ($vals as $k => $v) { $in[$k] = $v; }
    foreach (Config::AREAS[$area] as $k => [, $t]) { if ($t === 'bool' && ($in[$k] ?? '') !== '1') { unset($in[$k]); } }
    return Config::save($area, $in, $admin);
};
$http = static function (string $url, array $o = []): array {
    $c = curl_init($url);
    $h = [];
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 60,   // Test configuration fetches the site itself
        CURLOPT_HEADERFUNCTION => static function ($ch, $l) use (&$h) { if (str_contains($l, ':')) { [$k, $v] = explode(':', $l, 2); $h[strtolower(trim($k))] = trim($v); } return strlen($l); }]
        + (isset($o['cookie']) ? [CURLOPT_COOKIEFILE => $o['cookie'], CURLOPT_COOKIEJAR => $o['cookie']] : [])
        + (isset($o['post']) ? [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($o['post'])] : []));
    $b = (string) curl_exec($c);
    $code = (int) curl_getinfo($c, CURLINFO_HTTP_CODE);
    curl_close($c);
    return [$code, $b, $h];
};
$page = static function (string $path) use ($http, $base): string { return $http($base . $path)[1]; };
$headOf = static fn (string $html): string => preg_match('#<head\b[^>]*>(.*?)</head>#is', $html, $m) ? $m[1] : '';
$mkArticle = static function (string $title, string $content, int $catId, int $adsOff = 0) use ($admin, $tag, &$made): array {
    $slug = $tag . '-' . count($made);
    Database::execute(
        "INSERT INTO articles (title, slug, subtitle, content, category_id, author_id, type, status, published_at, modified_at, created_at, ads_off)
         VALUES (:t, :s, 'Test.', :c, :cat, :u, 'article', 'published', NOW() - INTERVAL 1 HOUR, NOW() - INTERVAL 1 HOUR, NOW(), :o)",
        [':t' => $title, ':s' => $slug, ':c' => $content, ':cat' => $catId, ':u' => $admin, ':o' => $adsOff]
    );
    $id = Database::lastInsertId();
    Database::execute('INSERT IGNORE INTO article_category (article_id, category_id) VALUES (:a, :c)', [':a' => $id, ':c' => $catId]);
    $made[] = $id;
    return ['id' => $id, 'slug' => $slug, 'path' => '/article/' . $slug];
};

try {
    // everything off first, ads already on the site switched off (put back at the end)
    Database::execute('UPDATE advertisements SET is_active = 0');
    Database::execute('UPDATE integration_snippets SET is_active = 0');
    foreach (['adsense' => ['int_adsense_on' => '0'], 'analytics' => ['int_ga_on' => '0', 'google_ads_id' => ''], 'gtm' => ['int_gtm_on' => '0'], 'consent' => ['int_consent_on' => '0'],
              'advanced' => ['int_kill' => '0'], 'ads' => ['int_ads_on' => '1', 'int_ads_exclude_cats' => '', 'int_ads_inarticle_on' => '1', 'int_ads_inarticle_after' => '2', 'int_ads_inarticle_every' => '0', 'int_ads_inarticle_max' => '1', 'int_ads_inarticle_words' => '0']] as $ar => $vals) {
        $set($ar, $vals);
    }

    // ------------------------------------------------------------ validation
    $check($set('adsense', ['int_adsense_client' => 'ca-pub-123', 'int_adsense_on' => '1'])[0] !== [], 'AdSense: invalid Publisher ID refused');
    $check($set('adsense', ['int_adsense_client' => '', 'int_adsense_on' => '1'])[0] !== [], 'AdSense: turning on without an ID refused');
    $check($set('adsense', ['int_adsense_client' => 'pub-1234567890123456', 'int_adsense_on' => '0'])[0] === [] && Config::get('int_adsense_client') === 'ca-pub-1234567890123456', 'AdSense: pub-… accepted and stored as ca-pub-…');
    $check($set('analytics', ['ga_measurement_id' => 'UA-12345-1', 'int_ga_on' => '1'])[0] !== [], 'Analytics: UA- ID refused');
    $check($set('analytics', ['ga_measurement_id' => 'g-abc', 'int_ga_on' => '1'])[0] !== [], 'Analytics: malformed ID refused');
    $check($set('gtm', ['int_gtm_id' => 'GTM-12', 'int_gtm_on' => '1'])[0] !== [], 'Tag Manager: invalid container refused');
    $check($set('gtm', ['int_gtm_id' => 'GTM-ABC1234', 'int_gtm_datalayer' => '[1,2]'])[0] !== [], 'Tag Manager: dataLayer must be a JSON object');
    $check($set('verification', ['google_site_verification' => '<meta name="google-site-verification" content="AbC_def-123456789">'])[0] === [] && Config::get('google_site_verification') === 'AbC_def-123456789', 'Verification: the whole <meta> tag is reduced to its code');
    $check($set('verification', ['int_verify_files' => 'evil.php | <?php'])[0] !== [], 'Verification: only known file names are allowed');
    $check($set('advanced', ['int_csp_script' => "javascript:alert(1)"])[0] !== [] && $set('advanced', ['int_csp_script' => "'unsafe-eval'"])[0] !== [], 'CSP: only https:// hosts accepted');
    $check($set('consent', ['int_consent_policy' => 'javascript:x'])[0] !== [], 'Consent: policy URL must be / or https://');

    // ------------------------------------------------------------ nothing on: page unchanged
    $home = $page('/');
    foreach (['adsbygoogle', 'googletagmanager', 'rt-consent', 'integrations.js', 'data-rt-run'] as $needle) {
        $check(!str_contains($home, $needle), 'all off: no “' . $needle . '” on the homepage');
    }
    $check(str_contains($headOf($home), 'name="google-site-verification" content="AbC_def-123456789"'), 'verification meta tag in <head>');

    // ------------------------------------------------------------ AdSense
    $check($set('adsense', ['int_adsense_on' => '1', 'int_adsense_auto' => '1', 'int_adsense_meta' => '1'])[0] === [], 'AdSense on');
    [$c, $home, $hd] = $http($base . '/');
    $h = $headOf($home);
    $check(substr_count($home, 'adsbygoogle.js?client=ca-pub-1234567890123456') === 1 && str_contains($h, 'adsbygoogle.js?client=ca-pub-1234567890123456'), 'AdSense loader once, in <head>');
    $check(str_contains($h, 'name="google-adsense-account" content="ca-pub-1234567890123456"'), 'AdSense account meta tag');
    $check(str_contains((string) ($hd['content-security-policy'] ?? ''), 'https://pagead2.googlesyndication.com'), 'public CSP allows AdSense');
    $acsp = (string) ($http($base . '/admin/login.php')[2]['content-security-policy'] ?? '');
    $check($acsp !== '' && !str_contains($acsp, 'googlesyndication'), 'admin CSP unchanged (no AdSense hosts)');
    $check(!str_contains($http($base . '/admin/login.php')[1], 'adsbygoogle'), 'no AdSense on the sign-in page');
    // duplicates: the same loader pasted in custom code and in an ad unit
    $dupSnip = Snippets::save(Snippets::clean(['name' => 'Dup loader', 'code' => '<script async src="https://pagead2.googlesyndication.com/pagead/js/adsbygoogle.js?client=ca-pub-1234567890123456" crossorigin="anonymous"></script>', 'placement' => 'head', 'is_active' => 1])[0], $admin);
    $dupAd = Ads::create(['title' => 'Dup ad', 'ad_type' => 'html', 'placement' => 'below_nav', 'html_code' => '<script async src="https://pagead2.googlesyndication.com/pagead/js/adsbygoogle.js?client=ca-pub-1234567890123456" crossorigin="anonymous"></script><ins class="adsbygoogle" style="display:block" data-ad-client="ca-pub-1234567890123456" data-ad-slot="111"></ins><script>(adsbygoogle = window.adsbygoogle || []).push({});</script>', 'is_active' => 1], $admin);
    $home = $page('/');
    $check(substr_count($home, 'pagead/js/adsbygoogle.js') === 1, 'loader pasted in custom code and in ad code still loads once', (string) substr_count($home, 'pagead/js/adsbygoogle.js'));
    $check(str_contains($home, 'data-ad-slot="111"'), 'the ad unit itself is kept');
    [, $w] = Snippets::analyse('<script async src="x.js?client=ca-pub-1234567890123456"></script>', 'head');
    $check(count(array_filter($w, static fn ($x) => str_contains($x, 'AdSense'))) > 0, 'duplicate AdSense ID warned in the editor');
    Snippets::delete($dupSnip, $admin);
    Ads::delete($dupAd, $admin);
    // units only (Auto ads off): loader only where a unit is
    $set('adsense', ['int_adsense_auto' => '0']);
    $unit = Ads::create(['title' => 'Unit', 'ad_type' => 'adsense', 'ad_slot' => '2222222222', 'ad_format' => 'auto', 'placement' => 'footer', 'min_height' => 90, 'is_active' => 1], $admin);
    $home = $page('/');
    $check(substr_count($home, 'pagead/js/adsbygoogle.js') === 1 && !str_contains($headOf($home), 'pagead/js/adsbygoogle.js'), 'Auto ads off: loader once, at the end, because a unit is on the page');
    $check(str_contains($home, 'data-ad-slot="2222222222"') && str_contains($home, 'data-full-width-responsive="true"') && str_contains($home, 'min-height:90px'), 'AdSense unit built from slot and format, height reserved');
    // ads off for a story
    $off = $mkArticle('IT no ads', '<p>One.</p><p>Two.</p><p>Three.</p>', $cat, 1);
    $set('adsense', ['int_adsense_auto' => '1']);
    $p = $page($off['path']);
    $check(!str_contains($p, 'adsbygoogle') && !str_contains($p, 'data-ad='), 'story with “No ads”: no ads and no AdSense code (not even Auto ads)');
    Ads::delete($unit, $admin);
    $set('adsense', ['int_adsense_on' => '0']);
    $check(!str_contains($page('/'), 'adsbygoogle'), 'AdSense off: nothing loaded');

    // ------------------------------------------------------------ Analytics and Tag Manager
    $set('analytics', ['int_ga_on' => '1', 'ga_measurement_id' => 'G-TEST12345', 'google_ads_id' => 'AW-123456789']);
    $home = $page('/');
    $check(substr_count($home, 'googletagmanager.com/gtag/js') === 1, 'Google tag library once (GA4 + Google Ads share it)');
    $check(substr_count($home, "gtag('config','G-TEST12345')") === 1 && substr_count($home, "gtag('config','AW-123456789')") === 1, 'each ID configured once (one page view per load)');
    [$e, $w] = $set('gtm', ['int_gtm_on' => '1', 'int_gtm_id' => 'GTM-ABC1234', 'int_gtm_noscript' => '1', 'int_gtm_datalayer' => '{"site":"test"}', 'int_gtm_consent' => 'advanced']);
    $check($e === [] && $w !== [], 'Tag Manager with GA4 on: saved with a duplicate page-view warning');
    $home = $page('/');
    $h = $headOf($home);
    $check(substr_count($home, "'GTM-ABC1234')") === 1 && str_contains($h, "'GTM-ABC1234')"), 'GTM container once, inside <head>');
    $check((bool) preg_match('#<body\b[^>]*>\s*<!-- Google Tag Manager \(noscript\) --><noscript><iframe src="https://www.googletagmanager.com/ns.html\?id=GTM-ABC1234"#', $home), 'GTM noscript right after <body>');
    $check(str_contains($h, 'window.dataLayer=window.dataLayer||[];window.dataLayer.push({"site":"test"})'), 'dataLayer values added without replacing the dataLayer');
    $check(!str_contains($home, 'dataLayer = []') && !str_contains($home, 'dataLayer=[]'), 'no dataLayer reset anywhere');
    $check(strpos($h, 'GTM-ABC1234') < strpos($h, 'gtag/js'), 'GTM before the Google tag in <head>');
    $check(!str_contains($http($base . '/admin/login.php')[1], 'GTM-ABC1234'), 'no Tag Manager on the sign-in page');
    $live = App\Integrations\Checker::inspect($home);
    $check(array_filter($live, static fn ($c) => $c[0] === 'error') === [], 'checker finds no error on the homepage', json_encode(array_filter($live, static fn ($c) => $c[0] === 'error')));

    // ------------------------------------------------------------ consent
    $set('consent', ['int_consent_on' => '1', 'int_consent_text' => 'Test banner text.', 'int_consent_policy' => '/privacy-policy.php']);
    $set('analytics', ['int_ga_consent' => 'basic']);
    $set('gtm', ['int_gtm_consent' => 'basic']);
    $home = $page('/');
    $h = $headOf($home);
    $check(str_contains($h, "gtag('consent','default',{ad_storage:'denied'") && strpos($h, "gtag('consent','default'") < strpos($h, 'data-rt-run'), 'Consent Mode defaults (denied) come before any Google tag');
    $check((bool) preg_match('#<template data-rt-run data-consent="analytics">[^<]*<!-- Google tag \(gtag\.js\): Analytics#', $h), 'GA4 (basic) waits for analytics consent');
    $check((bool) preg_match('#<template data-rt-run data-consent="advertising">[^<]*<!-- Google tag \(gtag\.js\): Google Ads#', $h), 'Google Ads tag waits for advertising consent');
    $check((bool) preg_match('#<template data-rt-run data-consent="analytics"><!-- Google Tag Manager -->#', $h) && !str_contains($home, 'ns.html?id='), 'GTM (basic) waits for consent, and has no noscript then');
    $check(!preg_match('#googletagmanager\.com/gtag/js#', (string) preg_replace('#<template.*?</template>#s', '', $home)), 'nothing from Google runs before consent');
    $check(str_contains($home, 'id="rt-consent"') && str_contains($home, 'Test banner text.') && str_contains($home, 'integrations.js') && str_contains($home, 'data-rtc-open'), 'banner, script and “Cookie preferences” link on the page');
    $set('analytics', ['int_ga_consent' => 'advanced']);
    $check(!preg_match('#<template[^>]*>[^<]*<!-- Google tag \(gtag\.js\): Analytics#', $page('/')), 'GA4 advanced: loads at once (Consent Mode denied until consent)');
    foreach (['consent' => ['int_consent_on' => '0'], 'analytics' => ['int_ga_on' => '0', 'google_ads_id' => ''], 'gtm' => ['int_gtm_on' => '0', 'int_gtm_datalayer' => '']] as $ar => $vals) { $set($ar, $vals); }

    // ------------------------------------------------------------ custom code: placements, targeting, devices
    [$bad] = Snippets::analyse('<div>hi</div>', 'head');
    $check($bad !== [], 'head code: a <div> is refused (it would end <head> early)');
    $check(Snippets::analyse('<noscript><iframe src="https://x.example"></iframe></noscript>', 'head')[0] !== [], 'head code: GTM-style noscript iframe refused in <head>');
    $check(Snippets::analyse('<script>alert(1)', 'body_close')[0] !== [], 'unbalanced <script> refused');
    $check(Snippets::analyse('<script type="application/ld+json">{bad}</script>', 'head')[0] !== [], 'invalid JSON-LD refused');
    $check(Snippets::analyse('<html><head></head></html>', 'head')[0] !== [], '<html>/<head> tags refused');
    $check(Snippets::analyse('<?php echo 1; ?>', 'head')[0] !== [], 'PHP refused');
    $art = $mkArticle('IT targeting', '<p>Alpha paragraph one.</p><p>Beta paragraph two.</p><blockquote><p>Quoted A.</p><p>Quoted B.</p></blockquote><p>Gamma three.</p><ul><li><p>Item</p></li></ul><p>Delta four.</p><p>Epsilon five.</p>', $cat2);
    $s1 = Snippets::save(Snippets::clean(['name' => 'Head meta', 'code' => '<meta name="it-head" content="1"><style>.it-x{color:red}</style><script type="application/ld+json">{"@context":"https://schema.org","@type":"Thing","name":"it"}</script>', 'placement' => 'head', 'is_active' => 1, 'priority' => 5])[0], $admin);
    $s2 = Snippets::save(Snippets::clean(['name' => 'Body open', 'code' => '<div id="it-body-open"></div>', 'placement' => 'body_open', 'is_active' => 1])[0], $admin);
    $s3 = Snippets::save(Snippets::clean(['name' => 'Footer js', 'code' => '<script>window.itFooter=1;</script>', 'placement' => 'body_close', 'is_active' => 1])[0], $admin);
    $s4 = Snippets::save(Snippets::clean(['name' => 'Articles only', 'code' => '<meta name="it-article" content="1">', 'placement' => 'head', 'pages' => ['article'], 'is_active' => 1])[0], $admin);
    $s5 = Snippets::save(Snippets::clean(['name' => 'Category only', 'code' => '<meta name="it-cat" content="1">', 'placement' => 'head', 'category_ids' => (string) $cat2, 'is_active' => 1])[0], $admin);
    $s6 = Snippets::save(Snippets::clean(['name' => 'Mobile only', 'code' => '<script>window.itMobile=1;</script>', 'placement' => 'body_close', 'devices' => ['mobile'], 'is_active' => 1])[0], $admin);
    $s7 = Snippets::save(Snippets::clean(['name' => 'Off', 'code' => '<meta name="it-off" content="1">', 'placement' => 'head', 'is_active' => 0])[0], $admin);
    $s8 = Snippets::save(Snippets::clean(['name' => 'Deferred', 'code' => '<script src="https://cdn.example.org/x.js"></script>', 'placement' => 'body_close', 'loading' => 'defer', 'is_active' => 1])[0], $admin);
    $home = $page('/');
    $ap = $page($art['path']);
    $hh = $headOf($home);
    $check(str_contains($hh, '<meta name="it-head" content="1">') && str_contains($hh, '.it-x{color:red}') && str_contains($hh, '"@type":"Thing"'), 'head code (meta, CSS, JSON-LD) inside <head>');
    $check((bool) preg_match('#<body\b[^>]*>\s*(?:<!--.*?-->\s*)*<div id="it-body-open"></div>#s', $home), '“after <body>” code right after <body>');
    $check((bool) preg_match('#window\.itFooter=1;</script>\s*(?:<!--[^>]*-->\s*)?(?:<template[^>]*>.*?</template>\s*)?(?:<!--[^>]*-->\s*)?<script src="https://cdn\.example\.org/x\.js" defer>.*</body>#s', $home), '“before </body>” code at the end of <body>, async/defer only where chosen');
    $check(!str_contains($home, 'it-article') && str_contains($headOf($ap), 'it-article'), 'page targeting: article pages only');
    $check(!str_contains($home, 'it-cat') && str_contains($ap, 'it-cat') && str_contains($page('/category/' . Database::scalar('SELECT slug FROM categories WHERE id = :c', [':c' => $cat2])), 'it-cat'), 'category targeting: its category page and its stories');
    $check(str_contains($home, '<template data-rt-run data-media="(max-width: 767.98px)">'), 'device targeting through a media query (no user-agent sniffing)');
    $check(!str_contains($home, 'it-off'), 'switched-off code is not printed');
    $check(str_contains((string) ($http($base . '/')[2]['content-security-policy'] ?? ''), 'https://cdn.example.org'), 'CSP allows the script host of active custom code');
    $check(substr_count($home, '"@type":"Thing"') === 1 && str_contains($headOf($ap), '"@type":"NewsArticle"') && str_contains($headOf($ap), 'BreadcrumbList') && str_contains($headOf($ap), 'rel="canonical"'), 'SEO kept: canonical, NewsArticle and BreadcrumbList still in <head>');
    $check(!str_contains($http($base . '/admin/login.php')[1], 'it-head') && !str_contains($http($base . '/api/v1/config')[1], 'it-head'), 'custom code never on sign-in or API');
    Snippets::setActive($s1, false, $admin);
    $check(!str_contains($page('/'), 'it-head'), 'turning code off removes it at once');

    // ------------------------------------------------------------ in-article ads
    $img = Ads::create(['title' => 'IT image', 'ad_type' => 'image', 'placement' => 'in_article', 'image' => '/assets/img/og-cover.jpg', 'target_url' => 'https://example.com/', 'devices' => 'mobile', 'min_height' => 100, 'is_active' => 1], $admin);
    $ap = $page($art['path']);
    $body = preg_match('#data-article-body>(.*?)</div>\s*<#s', $ap, $mm) ? $mm[1] : '';
    // paragraph 2 is followed by a quote, so the first gap between two paragraphs after it is after paragraph 4
    $check((bool) preg_match('#<p>Delta four\.</p><aside class="ad-slot ad-inline[ "]#', $body) && substr_count($body, 'ad-inline') === 1, 'in-article ad at the first gap between two paragraphs after paragraph 2', mb_substr($body, 0, 400));
    $check(!preg_match('#<blockquote>(?:(?!</blockquote>).)*ad-inline#s', $body) && !preg_match('#<li>(?:(?!</li>).)*ad-inline#s', $body), 'never inside a quote or a list');
    $check(str_contains($ap, 'rt-dev rt-dev-m') && str_contains($ap, 'min-height:100px'), 'device classes and reserved height on the unit');
    $breaks = Render::paragraphBreaks('<p>a</p><p>b</p><blockquote><p>c</p><p>d</p></blockquote><p>e</p><h2>x</h2><p>f</p><p>g</p>');
    $check(array_keys($breaks) === [1, 4], 'only top-level paragraph pairs count', json_encode(array_keys($breaks)));
    $set('ads', ['int_ads_inarticle_every' => '2', 'int_ads_inarticle_max' => '3', 'int_ads_inarticle_after' => '1']);
    $check(substr_count($page($art['path']), 'class="ad-slot ad-inline') === 2, 'repeat rule: after paragraph 1, then the next gap 2 or more paragraphs later (2 ads)');
    $set('ads', ['int_ads_inarticle_words' => '500']);
    $check(!str_contains($page($art['path']), 'ad-inline'), 'short story (under the word minimum): no in-article ad');
    $set('ads', ['int_ads_inarticle_words' => '0']);
    $set('ads', ['int_ads_exclude_cats' => (string) $cat2]);
    $check(!str_contains($page($art['path']), 'ad-inline') && !str_contains($page($art['path']), 'data-ad='), 'category excluded: no ads in its stories');
    $set('ads', ['int_ads_exclude_cats' => '', 'int_ads_on' => '0']);
    $check(!str_contains($page($art['path']), 'data-ad='), 'ads switched off globally');
    $set('ads', ['int_ads_on' => '1', 'int_ads_inarticle_every' => '0', 'int_ads_inarticle_max' => '1', 'int_ads_inarticle_after' => '3']);

    // ------------------------------------------------------------ kill switch
    $set('advanced', ['int_kill' => '1']);
    $home = $page('/');
    $check(!str_contains($home, 'it-body-open') && !str_contains($home, 'itFooter') && !str_contains($home, 'data-ad='), 'emergency switch stops custom code and ads');
    $check(str_contains($headOf($home), 'google-site-verification'), 'verification tags stay with the emergency switch on');
    $set('advanced', ['int_kill' => '0']);

    // ------------------------------------------------------------ ads.txt and verification files
    $set('adstxt', ['int_ads_txt' => '']);
    $check($http($base . '/ads.txt')[0] === 404, 'no ads.txt saved: /ads.txt is 404');
    $v = AdsTxt::validate("google.com, pub-1234567890123456, DIRECT, f08c47fec0942fa0\nbad line\ngoogle.com, ca-pub-1, DIRECT\nexample.com, 1, MAYBE\ngoogle.com, pub-1234567890123456, DIRECT, f08c47fec0942fa0\ncontact=ads@example.com");
    $check(count($v['errors']) >= 3 && count($v['warnings']) >= 1 && $v['records'] >= 2, 'ads.txt validation: field count, Google ID form, relationship, duplicate', json_encode($v));
    $check(Config::save('adstxt', ['int_ads_txt' => "bad line"], $admin)[0] !== [], 'invalid ads.txt is not published');
    $existing = "# partner\nappnexus.com, 1234, RESELLER";
    $set('adstxt', ['int_ads_txt' => $existing]);
    $withG = AdsTxt::withGoogleLine($existing);
    $check(str_starts_with($withG, $existing) && str_contains($withG, 'google.com, pub-1234567890123456, DIRECT, f08c47fec0942fa0') && AdsTxt::withGoogleLine($withG) === $withG, 'adding the AdSense line keeps every other line, and only once');
    $set('adstxt', ['int_ads_txt' => $withG]);
    [$c, $b, $hd] = $http($base . '/ads.txt');
    $check($c === 200 && str_starts_with((string) ($hd['content-type'] ?? ''), 'text/plain') && str_contains($b, 'appnexus.com, 1234, RESELLER') && AdsTxt::hasGoogleLine($b), '/ads.txt served as text/plain with the saved records');
    $set('verification', ['int_verify_files' => 'google0123456789abcdef.html | google-site-verification: google0123456789abcdef.html']);
    [$c, $b] = $http($base . '/google0123456789abcdef.html');
    $check($c === 200 && trim($b) === 'google-site-verification: google0123456789abcdef.html', 'verification file served with its content');
    $check($http($base . '/googlefffffffffffffffff.html')[0] === 404, 'unknown verification file is 404');

    // ------------------------------------------------------------ log, secrets, restore
    $set('analytics', ['ga_api_secret' => 'SuperSecret123']);
    $raw = implode(' ', array_map(static fn ($r) => implode(' ', array_map('strval', $r)), Database::select('SELECT before_json, after_json, summary FROM integration_log WHERE id > :s', [':s' => $logStart])));
    $check(!str_contains($raw, 'SuperSecret123') && str_contains($raw, 'secret set, not logged'), 'secrets never reach the activity log');
    $check((int) Database::scalar("SELECT COUNT(*) FROM integration_log WHERE id > :s AND area = 'adsense' AND action IN ('enabled','disabled')", [':s' => $logStart]) >= 2, 'enable / disable logged');
    $check((int) Database::scalar("SELECT COUNT(*) FROM integration_log WHERE id > :s AND area = 'ad' AND action = 'created'", [':s' => $logStart]) >= 2, 'ad changes logged');
    $before = Snippets::find($s3);
    Snippets::save(['code' => '<script>window.itFooter=2;</script>'] + Snippets::clean(array_merge($before, ['is_active' => 1]), $s3)[0], $admin);
    $check((int) Snippets::find($s3)['version'] === 2, 'editing raises the version');
    $entry = (int) Database::scalar("SELECT id FROM integration_log WHERE area = 'snippet' AND ref_id = :r AND action = 'created'", [':r' => $s3]);
    $check(Log::restore($entry, $admin) === '' && str_contains((string) Snippets::find($s3)['code'], 'itFooter=1') && (int) Snippets::find($s3)['is_active'] === 0, 'restore puts version 1 back, switched off');
    Snippets::delete($s2, $admin);
    $del = (int) Database::scalar("SELECT id FROM integration_log WHERE area = 'snippet' AND ref_id = :r AND action = 'deleted'", [':r' => $s2]);
    $check(Log::restore($del, $admin) === '' && Snippets::find($s2) !== null && str_contains((string) Snippets::find($s2)['code'], 'it-body-open'), 'a deleted entry can be restored');
    $set('ads', ['int_ads_label' => 'Sponsored']);
    $lab = (int) Database::scalar("SELECT id FROM integration_log WHERE area = 'ads' AND id > :s ORDER BY id DESC LIMIT 1", [':s' => $logStart]);
    $prev = json_decode((string) Log::find($lab)['before_json'], true);
    $check(is_array($prev) && Config::restore('ads', $prev, $admin, $lab) === '' && Config::get('int_ads_label') === (string) $prev['int_ads_label'], 'settings restore to an earlier version');
    Ads::delete($img, $admin);
    $adDel = (int) Database::scalar("SELECT id FROM integration_log WHERE area = 'ad' AND ref_id = :r AND action = 'deleted'", [':r' => $img]);
    $check(Log::restore($adDel, $admin) === '' && Ads::find($img) !== null && (int) Ads::find($img)['is_active'] === 0, 'a deleted ad can be restored (switched off)');

    // ------------------------------------------------------------ access control over HTTP
    $pw = 'It-Editor-' . bin2hex(random_bytes(4)) . '!A1';
    Database::execute("INSERT INTO users (name, email, username, password_hash, role, status, created_at) VALUES ('IT Editor', :e, :u, :h, 'editor', 'active', NOW())",
        [':e' => $tag . '@test.invalid', ':u' => $tag . 'ed', ':h' => password_hash($pw, PASSWORD_DEFAULT)]);
    $editorId = Database::lastInsertId();
    $jar = tempnam(sys_get_temp_dir(), 'itjar');
    [, $lp] = $http($base . '/admin/login.php', ['cookie' => $jar]);
    preg_match('/name="_csrf" value="([^"]+)"/', $lp, $tm);
    $http($base . '/admin/login.php', ['cookie' => $jar, 'post' => ['_csrf' => $tm[1] ?? '', 'identifier' => $tag . 'ed', 'password' => $pw]]);
    [$c] = $http($base . '/admin/integrations.php', ['cookie' => $jar]);
    $check($c === 403, 'an editor cannot open Integrations (HTTP ' . $c . ')');
    [$c] = $http($base . '/admin/integrations.php', ['cookie' => $jar, 'post' => ['op' => 'save', 'area' => 'advanced', 'int_kill' => '1']]);
    $check($c === 403 && !Config::on('int_kill'), 'an editor cannot save integration settings');
    [, $adsPage] = $http($base . '/admin/ads.php', ['cookie' => $jar]);
    preg_match('/name="_csrf" value="([^"]+)"/', $adsPage, $tm2);
    $before = (int) Database::scalar('SELECT COUNT(*) FROM advertisements');
    $http($base . '/admin/ads.php', ['cookie' => $jar, 'post' => ['_csrf' => $tm2[1] ?? '', 'action' => 'save', 'title' => 'Editor code', 'ad_type' => 'script', 'placement' => 'footer', 'html_code' => '<script>alert(1)</script>', 'is_active' => '1']]);
    $check((int) Database::scalar('SELECT COUNT(*) FROM advertisements') === $before, 'an editor cannot create a script ad');
    $check(!str_contains($adsPage, 'value="script"'), 'code ad types are not offered to editors');
    @unlink($jar);
    // admin without the form token
    $jar = tempnam(sys_get_temp_dir(), 'itjar');
    $apw = 'It-Admin-' . bin2hex(random_bytes(4)) . '!A1';
    Database::execute("INSERT INTO users (name, email, username, password_hash, role, status, created_at) VALUES ('IT Admin', :e, :u, :h, 'admin', 'active', NOW())",
        [':e' => $tag . 'a@test.invalid', ':u' => $tag . 'ad', ':h' => password_hash($apw, PASSWORD_DEFAULT)]);
    $tmpAdmin = Database::lastInsertId();
    [, $lp] = $http($base . '/admin/login.php', ['cookie' => $jar]);
    preg_match('/name="_csrf" value="([^"]+)"/', $lp, $tm);
    $http($base . '/admin/login.php', ['cookie' => $jar, 'post' => ['_csrf' => $tm[1] ?? '', 'identifier' => $tag . 'ad', 'password' => $apw]]);
    [$c, $ip] = $http($base . '/admin/integrations.php', ['cookie' => $jar]);
    $check($c === 200 && str_contains($ip, 'Integrations &amp; Monetization'), 'an admin opens Integrations');
    [$c] = $http($base . '/admin/integrations.php', ['cookie' => $jar, 'post' => ['op' => 'save', 'area' => 'advanced', 'int_kill' => '1']]);
    $check($c === 419 && !Config::on('int_kill'), 'a save without the CSRF token is refused (HTTP ' . $c . ')');
    preg_match('/name="_csrf" value="([^"]+)"/', $ip, $tm);
    $http($base . '/admin/integrations.php?tab=head', ['cookie' => $jar, 'post' => ['_csrf' => $tm[1] ?? '', 'op' => 'snippet_save', 'name' => 'Needs trust', 'code' => '<script>window.t=1</script>', 'placement' => 'head', 'is_active' => '1']]);
    $check((int) Database::scalar("SELECT COUNT(*) FROM integration_snippets WHERE name = 'Needs trust'") === 0, 'active script code is refused without “I trust this code”');
    $http($base . '/admin/integrations.php?tab=head', ['cookie' => $jar, 'post' => ['_csrf' => $tm[1] ?? '', 'op' => 'snippet_save', 'name' => 'Needs trust', 'code' => '<script>window.t=1</script>', 'placement' => 'head', 'is_active' => '1', 'confirm_exec' => '1']]);
    $check((int) Database::scalar("SELECT COUNT(*) FROM integration_snippets WHERE name = 'Needs trust' AND is_active = 1 AND created_by = :u", [':u' => $tmpAdmin]) === 1, 'saved with the confirmation, and recorded who created it');
    foreach (['overview', 'adsense', 'analytics', 'gtm', 'verification', 'ads', 'head', 'body', 'footer', 'meta', 'consent', 'advanced', 'logs'] as $t) {
        [$c, $b] = $http($base . '/admin/integrations.php?tab=' . $t, ['cookie' => $jar]);
        $check($c === 200 && !preg_match('/(Warning|Fatal error|Notice): /', $b), "tab $t loads");
    }
    [$c, $b] = $http($base . '/admin/integrations.php?tab=overview&test=1', ['cookie' => $jar]);
    $check($c === 200 && str_contains($b, 'Live website (fetched just now)') && str_contains($b, 'only in its own products'), 'Test configuration runs and states what it cannot know');
    @unlink($jar);
    Database::execute('DELETE FROM users WHERE id = :u', [':u' => $tmpAdmin]);
} catch (Throwable $e) {
    $check(false, 'unexpected error', $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    // put everything back
    foreach ($saved as $k => $v) {
        $v === null ? Database::execute('DELETE FROM settings WHERE setting_key = :k', [':k' => $k]) : Settings::set($k, $v);
    }
    Database::execute('DELETE FROM advertisements WHERE id > :i', [':i' => $adStart]);
    Database::execute('DELETE FROM integration_snippets WHERE id > :i', [':i' => $snipStart]);
    if ($adsActive !== []) { Database::execute('UPDATE advertisements SET is_active = 1 WHERE id IN (' . implode(',', array_map('intval', $adsActive)) . ')'); }
    if ($snipActive !== []) { Database::execute('UPDATE integration_snippets SET is_active = 1 WHERE id IN (' . implode(',', array_map('intval', $snipActive)) . ')'); }
    Database::execute('DELETE FROM integration_log WHERE id > :i', [':i' => $logStart]);
    foreach ($made as $id) {
        Database::execute('DELETE FROM article_category WHERE article_id = :a', [':a' => $id]);
        Database::execute('DELETE FROM articles WHERE id = :a', [':a' => $id]);
    }
    Database::execute("DELETE FROM users WHERE username IN (:a, :b)", [':a' => $tag . 'ed', ':b' => $tag . 'ad']);
    Database::execute("DELETE FROM login_attempts WHERE ip = '127.0.0.1'");
    App\Cache::forget('integrations_csp');
    Settings::flush();
    echo "Settings restored, test data removed.\n";
}
echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
