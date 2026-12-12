<?php

declare(strict_types=1);

/**
 * Advertisements on every page type, over HTTP, with an advertisement switched on for every placement:
 *
 *   php tools/ads-test.php --yes --base=http://127.0.0.1:8099 [--any-db]
 *
 * For the home page, a story with and one without a photo, a category, a tag, an author, search, the archives and the
 * directories, live blogs, web stories and plain pages:
 *  - every page answers 200;
 *  - a placement is shown at most once (in-article units between paragraphs are the one placement repeated on purpose);
 *  - two banners never follow each other with nothing between them (a placement "above web stories" without web stories,
 *    "between sections" after the last section, "below the photo" without a photo, two banners at the top of a sidebar);
 *  - no advertisement box and no layout wrapper is left empty.
 * And App\Integrations\Render::ad() itself: a placement asked for twice on one page answers the second time with nothing,
 * except a repeat asked for on purpose.
 *
 * Needs a disposable database (its name contains "test", or --any-db). Existing advertisements are not changed; the
 * fixtures it adds are removed. Exit 1 on failure.
 */
if (PHP_SAPI !== 'cli') { exit(2); }
$o = getopt('', ['yes', 'base:', 'any-db']);
require dirname(__DIR__) . '/includes/bootstrap.php';

use App\Database;

if (!isset($o['yes'], $o['base'])) { fwrite(STDERR, "usage: php tools/ads-test.php --yes --base=URL [--any-db]\n"); exit(2); }
if (!isset($o['any-db']) && !str_contains((string) config('db.name', ''), 'test')) { fwrite(STDERR, "The database name must contain \"test\" (or --any-db).\n"); exit(2); }
$base = rtrim((string) $o['base'], '/');

$pass = 0;
$fail = 0;
$check = static function (bool $ok, string $what, string $detail = '') use (&$pass, &$fail): void {
    $ok ? $pass++ : $fail++;
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . ($detail !== '' && !$ok ? "\n         " . mb_substr((string) preg_replace('/\s+/', ' ', $detail), 0, 400) : '') . "\n";
};
$get = static function (string $url): array {
    $c = curl_init($url);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 60]);
    $b = (string) curl_exec($c);
    return ['code' => (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE), 'body' => $b];
};

// ---------------------------------------------------------------- fixture: one image advertisement in every placement
$tag = 'adt' . bin2hex(random_bytes(3));
$made = ['ads' => [], 'articles' => []];
register_shutdown_function(static function () use (&$made): void {
    foreach ($made['ads'] as $id) { Database::execute('DELETE FROM advertisements WHERE id = :i', [':i' => $id]); }
    foreach ($made['articles'] as $id) { Database::execute('DELETE FROM articles WHERE id = :i', [':i' => $id]); }
    App\PageCache::flush('ads-test');
});
$img = '/assets/uploads/ads/ad-leaderboard-v1.jpg';
foreach (array_keys(App\Ads::PLACEMENTS) as $p) {
    Database::execute("INSERT INTO advertisements (title, placement, image, target_url, is_active, ad_type, devices, priority, created_at)
                       VALUES (:t, :p, :i, 'https://example.com/ad', 1, 'image', 'all', 50, NOW())", [':t' => "$tag $p", ':p' => $p, ':i' => $img]);
    $made['ads'][] = Database::lastInsertId();
}
// a published story without a photo (the "below the photo" placement has nothing to stand under)
$cat = (int) Database::scalar('SELECT id FROM categories WHERE is_active = 1 AND parent_id IS NULL ORDER BY id LIMIT 1');
$usr = (int) Database::scalar("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1");
Database::execute("INSERT INTO articles (title, slug, subtitle, content, category_id, author_id, type, status, published_at, modified_at, created_at, featured_image)
                   VALUES (:t, :s, '', :c, :cat, :u, 'article', 'published', NOW() - INTERVAL 1 HOUR, NOW() - INTERVAL 1 HOUR, NOW(), NULL)",
    [':t' => "Story without a photo $tag", ':s' => "$tag-no-photo", ':c' => str_repeat('<p>A paragraph of the story, long enough to count as a paragraph of text.</p>', 8), ':cat' => $cat, ':u' => $usr]);
$made['articles'][] = $noPhoto = Database::lastInsertId();
App\Collab\Credits::ensurePrimary($noPhoto, $usr);
App\PageCache::flush('ads-test');
App\Cache::forgetHome();

$one = static fn (string $sql): string => (string) (Database::scalar($sql) ?: '');
$withPhoto = $one("SELECT slug FROM articles WHERE status = 'published' AND published_at <= NOW() AND featured_image IS NOT NULL AND featured_image <> '' ORDER BY published_at DESC LIMIT 1");
$catSlug = $one("SELECT c.slug FROM categories c WHERE c.is_active = 1 AND EXISTS (SELECT 1 FROM articles a WHERE a.category_id = c.id AND a.status = 'published') ORDER BY c.id LIMIT 1");
$tagSlug = $one("SELECT t.slug FROM tags t JOIN article_tag x ON x.tag_id = t.id JOIN articles a ON a.id = x.article_id AND a.status = 'published' AND a.published_at <= NOW() LIMIT 1");
$auSlug = (string) (App\Authors::directory('', 1, 0)['items'][0]['author_slug'] ?? '');   // an author with a public page
$pages = array_filter([
    'home' => '/',
    'story with a photo' => $withPhoto !== '' ? '/article/' . rawurlencode($withPhoto) : '',
    'story without a photo' => '/article/' . rawurlencode("$tag-no-photo"),
    'category' => $catSlug !== '' ? '/category/' . rawurlencode($catSlug) : '',
    'tag' => $tagSlug !== '' ? '/tag/' . rawurlencode($tagSlug) : '',
    'author' => $auSlug !== '' ? '/author/' . rawurlencode($auSlug) . '/' : '',
    'search' => '/search?q=story', 'all articles' => '/article/', 'categories' => '/category/', 'tags' => '/tag/',
    'authors' => '/author/', 'live blogs' => '/live/', 'web stories' => '/web-stories/', 'contact' => '/contact-us.php', 'about' => '/about-us.php',
]);

/**
 * The advertisements of a page in order. @return list<array{place:string,id:string,pos:int,end:int}>
 * One unit is the element <div class="ad-unit … ad-p-PLACEMENT" data-ad="ID"> and its box (the aside / div around it).
 */
$units = static function (string $h): array {
    preg_match_all('#<div class="ad-unit[^"]*ad-p-([a-z0-9_]+)[^"]*" data-ad="(\d+)"#', $h, $m, PREG_OFFSET_CAPTURE);
    $out = [];
    foreach ($m[0] as $i => $x) {
        // the end of the unit: its own closing </div>, counting the <div>s nested inside it (sliders, consent gates)
        $depth = 0;
        $end = $x[1];
        if (preg_match_all('#<div\b|</div>#', $h, $t, PREG_OFFSET_CAPTURE, $x[1])) {
            foreach ($t[0] as [$tok, $at]) {
                $depth += $tok === '</div>' ? -1 : 1;
                if ($depth === 0) { $end = $at + 6; break; }
            }
        }
        $out[] = ['place' => $m[1][$i][0], 'id' => $m[2][$i][0], 'pos' => $x[1], 'end' => $end];
    }
    return $out;
};
/** What a reader sees between two advertisements: text, pictures, headings, links… (advertisement boxes and labels removed). */
$contentBetween = static function (string $html): bool {
    $html = (string) preg_replace('#<!--.*?-->#s', '', $html);
    $html = (string) preg_replace('#<(span|div|p)[^>]*class="(?:lbl|ad-tag|ad-label)"[^>]*>[^<]*</\1>#', '', $html);
    $html = (string) preg_replace('#<(script|style|template|noscript)\b.*?</\1>#s', '', $html);
    $text = trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html))));
    return mb_strlen($text) >= 3 || preg_match('#<(img|picture|video|iframe|svg|input|button)\b#i', $html) === 1;
};

echo "\n[every page type, an advertisement in every placement]\n";
$seen = [];
foreach ($pages as $name => $path) {
    $r = $get($base . $path);
    $h = $r['body'];
    $u = $units($h);
    $check($r['code'] === 200, "$name ($path) answers 200", (string) $r['code']);
    $counts = array_count_values(array_column(array_filter($u, static fn ($x) => $x['place'] !== 'in_article'), 'place'));
    $twice = array_keys(array_filter($counts, static fn (int $c): bool => $c > 1));
    $check($twice === [], "$name: no placement is shown twice", implode(', ', $twice));
    $adjacent = [];
    for ($i = 1; $i < count($u); $i++) {
        if (!$contentBetween(substr($h, $u[$i - 1]['end'], $u[$i]['pos'] - $u[$i - 1]['end']))) {
            $adjacent[] = $u[$i - 1]['place'] . ' → ' . $u[$i]['place'];
        }
    }
    $check($adjacent === [], "$name: two banners never follow each other with nothing between them", implode('; ', $adjacent));
    $empty = preg_match_all('#<(aside|div)[^>]*class="[^"]*(?:tp-ad|ad-slot|ad-box)[^"]*"[^>]*>\s*(?:<(?:div|span)[^>]*class="(?:lbl|ad-tag|ad-label)"[^>]*>[^<]*</(?:div|span)>)?\s*</\1>#', $h);
    $emptyWrap = preg_match_all('#<div class="wrap">\s*</div>#', $h);
    $check($empty === 0 && $emptyWrap === 0, "$name: no empty advertisement box or wrapper", "empty ad boxes: $empty, empty wrappers: $emptyWrap");
    foreach ($u as $x) { $seen[$x['place']] = true; }
}
$check(count($seen) >= 8, 'the fixture really shows advertisements across the site (' . count($seen) . ' placements seen)', implode(',', array_keys($seen)));

echo "\n[one placement, one advertisement per page]\n";
App\Integrations\Render::reset();
App\Integrations\Render::context('other');
$first = App\Integrations\Render::ad('header_leaderboard');
$again = App\Integrations\Render::ad('header_leaderboard');
$check($first !== '' && $again === '', 'asking for the same placement again on one page gives nothing the second time', 'first: ' . strlen($first) . ' bytes, second: ' . strlen($again));
$check(App\Integrations\Render::shown('header_leaderboard') && !App\Integrations\Render::shown('footer'), 'Render::shown() tells which placements are already on the page');
$r1 = App\Integrations\Render::ad('footer');
$r2 = App\Integrations\Render::ad('footer', true);
$check($r1 !== '' && $r2 !== '', 'a repeat asked for on purpose (in-article units) is still shown');
App\Integrations\Render::reset();
$check(App\Integrations\Render::ad('header_leaderboard') !== '', 'after reset() (the next page) the placement is shown again');

echo "\n" . ($fail === 0 ? "ALL $pass CHECKS PASSED" : "$fail FAILED, $pass passed") . "\n";
exit($fail === 0 ? 0 : 1);
