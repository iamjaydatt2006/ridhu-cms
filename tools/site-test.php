<?php

declare(strict_types=1);

/**
 * Site tests over HTTP and through the services: author identity and profile pictures, bylines and the primary
 * author, sitemap.xml and robots.txt, routing and status codes, the article life cycle, media upload, user editing and
 * permissions. It creates test accounts, stories, a category, tags and pictures and removes them afterwards.
 * Run it only in a disposable copy (the database name must contain "test", or add --any-db):
 *
 *   php tools/site-test.php --yes --base=http://127.0.0.1:8188 --user=admin --pass=…
 */
if (PHP_SAPI !== 'cli') { exit(2); }
$o = getopt('', ['yes', 'base:', 'user:', 'pass:', 'any-db']);
require dirname(__DIR__) . '/includes/bootstrap.php';

use App\Articles;
use App\Collab\Credits;
use App\Database;
use App\Settings;
use App\Sitemap;
use App\SitemapStore;
use App\Users;

$db = (string) config('db.name', '');
$base = rtrim((string) ($o['base'] ?? ''), '/');
if (!isset($o['yes']) || $base === '' || !isset($o['user'], $o['pass']) || (!str_contains(strtolower($db), 'test') && !isset($o['any-db']))) {
    fwrite(STDERR, "Run in a disposable copy: php tools/site-test.php --yes --base=URL --user=ADMIN --pass=PASSWORD (database \"$db\")\n");
    exit(2);
}
$pass = 0;
$fail = 0;
$check = static function (bool $ok, string $what, string $detail = '') use (&$pass, &$fail): bool {
    $ok ? $pass++ : $fail++;
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . ($detail !== '' ? ' — ' . $detail : '') . "\n";
    return $ok;
};
$section = static function (string $t): void { echo "\n[$t]\n"; };
$http = static function (string $method, string $path, $body = null, array $headers = [], ?string $jar = null) use ($base): array {
    $c = curl_init(preg_match('#^https?://#', $path) ? $path : $base . $path);
    $h = [];
    curl_setopt_array($c, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => $headers,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $l) use (&$h): int { if (str_contains($l, ':')) { [$k, $v] = explode(':', $l, 2); $h[strtolower(trim($k))] = trim($v); } return strlen($l); }]
        + ($jar !== null ? [CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar] : []) + ($body !== null ? [CURLOPT_POSTFIELDS => $body] : []));
    $b = (string) curl_exec($c);
    $r = ['code' => (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE), 'type' => (string) curl_getinfo($c, CURLINFO_CONTENT_TYPE), 'body' => $b, 'headers' => $h, 'loc' => (string) curl_getinfo($c, CURLINFO_REDIRECT_URL)];
    return $r;
};
/** public profile address of an account (App\Authors: /author/{slug}/; the map is reloaded because accounts are created here) */
$pubUrl = static function (string $username): string { App\Authors::flush(); return author_url($username); };
$tmp = sys_get_temp_dir() . '/sitetest-' . bin2hex(random_bytes(4));
mkdir($tmp, 0700);
$login = static function (string $user, string $pw, string $jar) use ($http): string {
    @unlink($jar);
    $p = $http('GET', '/admin/login.php', null, [], $jar);
    preg_match('/name="_csrf" value="([^"]+)"/', $p['body'], $m);
    $http('POST', '/admin/login.php', http_build_query(['_csrf' => $m[1] ?? '', 'identifier' => $user, 'password' => $pw]), [], $jar);
    $d = $http('GET', '/admin/index.php', null, [], $jar);
    preg_match('/name="admin-csrf" content="([^"]+)"/', $d['body'], $m2);
    return $d['code'] === 200 ? ($m2[1] ?? 'x') : '';
};
Database::execute("DELETE FROM login_attempts");
$adminJar = $tmp . '/admin';
$csrf = $login((string) $o['user'], (string) $o['pass'], $adminJar);
if ($csrf === '') { fwrite(STDERR, "Could not sign in as {$o['user']}.\n"); exit(2); }
$me = (int) Database::scalar('SELECT id FROM users WHERE username = :u OR email = :u2', [':u' => $o['user'], ':u2' => $o['user']]);

// ---------------------------------------------------------------- fixtures
$made = ['users' => [], 'articles' => [], 'files' => [], 'tags' => [], 'cats' => [], 'media' => []];
$png = static function (string $name, array $rgb) use (&$made): string {
    $im = imagecreatetruecolor(64, 64);
    imagefill($im, 0, 0, imagecolorallocate($im, ...$rgb));
    $rel = 'assets/uploads/' . $name;
    imagepng($im, APP_ROOT . '/' . $rel);
    unset($im);
    $made['files'][] = APP_ROOT . '/' . $rel;
    return '/' . $rel;
};
$suffix = bin2hex(random_bytes(3));
$avA = $png("st-avatar-a-$suffix.png", [200, 30, 30]);
$avB = $png("st-avatar-b-$suffix.png", [30, 30, 200]);
$avA2 = $png("st-avatar-a2-$suffix.png", [30, 160, 30]);
$mkUser = static function (string $name, string $role, string $avatar) use (&$made, $suffix): array {
    $u = ['name' => $name, 'email' => strtolower(str_replace(' ', '.', $name)) . ".$suffix@example.test", 'username' => strtolower(str_replace(' ', '-', $name)) . "-$suffix",
          'role' => $role, 'designation' => "$name desk", 'status' => 'active', 'bio' => "Biography of $name.", 'avatar' => $avatar, 'social_twitter' => 'https://x.com/' . strtolower(str_replace(' ', '', $name)), 'social_fb' => '',
          'password' => 'Site-Test-Pass-1!'];
    $id = Users::create($u);
    Users::update($id, ['password' => ''] + $u);
    $made['users'][] = $id;
    return ['id' => $id] + $u;
};
$A = $mkUser('Asha Reporter', 'reporter', $avA);
$B = $mkUser('Bilal Writer', 'author', $avB);
$C = $mkUser('Chitra Noavatar', 'author', '');
Database::execute("INSERT INTO categories (name, slug) VALUES (:n, :s)", [':n' => "Site test $suffix", ':s' => "site-test-$suffix"]);
$cat = Database::lastInsertId();
$made['cats'][] = $cat;
$mkArticle = static function (string $title, int $author, string $status, string $tags = '') use (&$made, $cat, $suffix): int {
    $id = Articles::create(['title' => $title, 'slug' => slugify($title) . "-$suffix", 'subtitle' => 'Summary of ' . $title, 'content' => '<p>Body of ' . $title . '.</p>',
        'category_id' => $cat, 'author_id' => $author, 'type' => 'article', 'status' => $status, 'meta_keywords' => $tags,
        'published_at' => $status === 'published' ? date('Y-m-d H:i:s', time() - 600) : '']);
    $made['articles'][] = $id;
    return $id;
};

// ================================================================ authors and profile pictures
$section('Author identity and profile pictures');
foreach ([$A, $B, ['id' => $me] + (array) Users::find($me)] as $p) {
    $r = $http('GET', '/admin/author-view.php?id=' . $p['id'], null, [], $adminJar);
    preg_match('#<div class="panel-body pad av-card">(.*?)</div>\s*</div>\s*<div class="av-main">#s', $r['body'], $card);
    $card = $card[1] ?? '';
    $others = array_filter([$A, $B], static fn ($x) => (int) $x['id'] !== (int) $p['id']);
    $leak = array_filter($others, static fn ($x) => str_contains($card, (string) $x['email']) || str_contains($card, '@' . $x['username']));
    $viewerLeak = (int) $p['id'] !== $me && str_contains($card, (string) Users::find($me)['email']);
    $check($r['code'] === 200 && str_contains($card, e((string) $p['name'])) && str_contains($card, '@' . e((string) $p['username'])) && str_contains($card, e((string) $p['email'])) && $leak === [] && !$viewerLeak,
        "author-view.php?id={$p['id']} shows {$p['name']} (@{$p['username']}), not the signed-in administrator or anyone else");
    if (!empty($p['avatar'])) {
        $check(str_contains($card, basename((string) $p['avatar'])) && !array_filter($others, static fn ($x) => $x['avatar'] !== '' && str_contains($card, basename((string) $x['avatar']))),
            "…and {$p['name']}'s own profile picture (" . basename((string) $p['avatar']) . ')');
    }
}
$r = $http('GET', '/admin/author-view.php?id=' . $A['id'], null, [], $adminJar);
$check(str_contains($r['body'], 'Reporter') && str_contains($r['body'], 'Active') && str_contains($r['body'], 'Biography of Asha Reporter') && str_contains($r['body'], 'x.com/asha'), 'role, status, biography and social links are the person\'s');
foreach (['999999999' => 404, 'abc' => 400, '' => 400, '-5' => 400] as $q => $code) {
    $check($http('GET', '/admin/author-view.php?id=' . $q, null, [], $adminJar)['code'] === $code, "author-view.php?id=$q → $code");
}
$list = $http('GET', '/admin/reporters.php?q=' . $suffix, null, [], $adminJar)['body'];
$rowOf = static function (string $html, array $p): string { return preg_match('#<tr>(?:(?!</tr>).)*?author-view\.php\?id=' . $p['id'] . '"(?:(?!</tr>).)*</tr>#s', $html, $m) ? $m[0] : ''; };
$check(str_contains($rowOf($list, $A), basename($avA)) && !str_contains($rowOf($list, $A), basename($avB)) && str_contains($rowOf($list, $B), basename($avB)) && str_contains($rowOf($list, $C), 'u-av') && !str_contains($rowOf($list, $C), '<img'),
    'People & Reporters: each row has its own picture; no picture → the initial (never someone else\'s)');
$pub = $http('GET', $pubUrl($A['username']));
$pubC = $http('GET', $pubUrl($C['username']));
$check($pub['code'] === 200 && str_contains($pub['body'], basename($avA)) && str_contains($pub['body'], 'Asha Reporter') && !str_contains($pub['body'], basename($avB)), 'public author page: name and own picture');
$check($pubC['code'] === 200 && !preg_match('#<div class="author-av">\s*<img#', $pubC['body']), 'public author page without a picture: the initial');

// edit through the form
$edit = static function (array $p, array $changes) use ($http, $adminJar): array {
    $page = $http('GET', '/admin/reporter-edit.php?id=' . $p['id'], null, [], $adminJar)['body'];
    preg_match('/name="_csrf" value="([^"]+)"/', $page, $m);
    $f = ['_csrf' => $m[1] ?? '', 'id' => $p['id'], 'name' => $p['name'], 'email' => $p['email'], 'username' => $p['username'], 'role' => $p['role'], 'designation' => $p['designation'],
          'status' => 'active', 'password' => '', 'bio' => $p['bio'], 'avatar' => $p['avatar'], 'social_twitter' => $p['social_twitter']] + $changes;
    foreach ($changes as $k => $v) { $f[$k] = $v; }
    return $http('POST', '/admin/reporter-edit.php?id=' . $p['id'], http_build_query($f), [], $adminJar);
};
$r = $edit($A, ['bio' => 'Updated biography.', 'avatar' => $avA2]);
$u = Users::find((int) $A['id']);
$check($r['code'] === 302 && $u['bio'] === 'Updated biography.' && $u['avatar'] === $avA2, 'edit author: biography and profile picture saved');
$check(str_contains($http('GET', $pubUrl($A['username']))['body'], basename($avA2)), 'the new picture shows on the public page');
foreach (['/assets/uploads/../../config/config.php' => 'a path outside the uploads', '/assets/uploads/st-nope-' . $suffix . '.png' => 'a missing file', '/assets/uploads/shell.php' => 'a PHP file', 'javascript:alert(1)' => 'a script address'] as $bad => $what) {
    $r = $edit($A, ['avatar' => $bad]);
    $check($r['code'] === 200 && str_contains($r['body'], 'The profile photo must be') && Users::find((int) $A['id'])['avatar'] === $avA2, "an invalid profile picture is refused ($what)");
}
$A['avatar'] = $avA2;
$check(Users::normaliseAvatar(rtrim(base_url(), '/') . $avB) === $avB && Users::normaliseAvatar(ltrim($avB, '/')) === $avB, 'stored form is one: /assets/uploads/… (absolute and relative inputs normalised)');

// ================================================================ bylines, primary author, counts
$section('Bylines, primary author and article counts');
$a1 = $mkArticle("Site test one $suffix", (int) $A['id'], 'published', 'sitetest' . $suffix);
$a2 = $mkArticle("Site test two $suffix", (int) $A['id'], 'published');
$a3 = $mkArticle("Site test shared $suffix", (int) $B['id'], 'published');
$draft = $mkArticle("Site test draft $suffix", (int) $A['id'], 'draft');
/** The byline as the article editor saves it: validate the picker (Credits::fromPost), store the primary author, then the credits. */
$byline = static function (int $id, array $authors, int $primary) use ($me): array {
    [$list, $prim, $err] = Credits::fromPost(['authors' => $authors, 'primary_author' => (string) $primary], Credits::forArticle($id));
    if ($err === []) {
        Database::execute('UPDATE articles SET author_id = :p WHERE id = :a', [':p' => $prim, ':a' => $id]);
        Credits::save($id, $list, $prim, $me);
    }
    return [$list, $prim, $err];
};
$byline($a3, [$B['id'] . ':lead', $A['id'] . ':co_author', $C['id'] . ':photographer'], (int) $B['id']);
$countOn = static function (string $html): int { return preg_match('#<strong>(\d+)</strong> Articles#', $html, $m) ? (int) $m[1] : -1; };
$check(Articles::countByAuthor((int) $A['id']) === 3 && $countOn($http('GET', $pubUrl($A['username']))['body']) === 3, 'A: 2 stories as primary author + 1 as co-author = 3 published (the draft is not counted)');
$av = $http('GET', '/admin/author-view.php?id=' . $A['id'], null, [], $adminJar)['body'];
$check(str_contains($av, 'Published articles (3)') && str_contains($av, '2 as primary author, 1 credited') && str_contains($av, 'Co-author'), 'author details: the same count, split into primary and credited, with the credit role');
$rows = $http('GET', '/admin/reporters.php?q=' . $suffix, null, [], $adminJar)['body'];
$check(preg_match('#author-view\.php\?id=' . $A['id'] . '".*?</td>\s*<td><span class="pill">[^<]*</span></td>\s*<td>3</td>#s', $rows) === 1, 'People & Reporters list: the same number (3)');
$art = $http('GET', '/article/' . Database::scalar('SELECT slug FROM articles WHERE id = :a', [':a' => $a3]));
preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $art['body'], $ld);
$authors = [];
$nodes = [];
foreach ($ld[1] as $j) {
    $d = json_decode($j, true);
    foreach ((array) ($d['@graph'] ?? [$d]) as $node) { if (isset($node['@id'])) { $nodes[$node['@id']] = $node; } $nodes[] = $node; }
}
foreach ($nodes as $node) {
    if (in_array($node['@type'] ?? '', ['NewsArticle', 'Article', 'BlogPosting', 'ReportageNewsArticle'], true)) {
        $au = $node['author'] ?? [];
        foreach (isset($au['@id']) || isset($au['name']) ? [$au] : (array) $au as $x) {
            $authors[] = (string) ($x['name'] ?? ($nodes[$x['@id'] ?? '']['name'] ?? ''));
        }
    }
}
$authors = array_values(array_unique(array_filter($authors)));
$posB = strpos($art['body'], 'Bilal Writer');
$posA = strpos($art['body'], 'Asha Reporter');
$check($art['code'] === 200 && $posB !== false && $posA !== false && $posB < $posA, 'public byline: the lead author first, then the co-author');
$check(in_array('Bilal Writer', $authors, true) && in_array('Asha Reporter', $authors, true) && !in_array('Chitra Noavatar', $authors, true), 'structured data: both authors; the photographer (not a public role) is not an author', implode(', ', $authors));
$check(str_contains($art['body'], basename($avB)) && str_contains($art['body'], basename($avA2)), 'byline pictures are each person\'s own');
// change the primary author (the star in the byline picker)
$byline($a3, [$A['id'] . ':lead', $B['id'] . ':co_author'], (int) $A['id']);
$check((int) Database::scalar('SELECT author_id FROM articles WHERE id = :a', [':a' => $a3]) === (int) $A['id'] && (int) Credits::forArticle($a3)[0]['user_id'] === (int) $A['id'], 'the primary author is the story\'s author and is listed first');
$check(Articles::countByAuthor((int) $B['id']) === 1 && str_contains($http('GET', $pubUrl($B['username']))['body'], "Site test shared $suffix"), 'the former lead keeps the story as co-author on their profile');
[$l, , ] = $byline($a3, [$A['id'] . ':lead', $A['id'] . ':co_author', '999999999:co_author', $B['id'] . ':reporter'], (int) $A['id']);
$check(count(Credits::forArticle($a3)) === 2 && count(array_unique(array_column(Credits::forArticle($a3), 'user_id'))) === 2 && Credits::forArticle($a3)[1]['role'] === 'reporter', 'a person listed twice or an account that does not exist is not credited; roles change');
[, , $err] = $byline($a3, [$C['id'] . ':photographer'], (int) $C['id']);
$check($err !== [] && (int) Database::scalar('SELECT author_id FROM articles WHERE id = :a', [':a' => $a3]) === (int) $A['id'], 'the primary author must have a public role (a photographer cannot be the byline): refused, nothing changed');

// ================================================================ sitemap and robots.txt
$section('sitemap.xml and robots.txt');
SitemapStore::dirtyAll();
$sm = $http('GET', '/sitemap.xml');
libxml_use_internal_errors(true);
$x = simplexml_load_string($sm['body'], SimpleXMLElement::class, LIBXML_NONET);
$check($sm['code'] === 200 && str_starts_with($sm['type'], 'application/xml') && $x !== false && $x->getName() === 'sitemapindex' && str_starts_with($sm['body'], '<?xml'), '/sitemap.xml: HTTP 200, application/xml, a valid sitemap index', $sm['type']);
$locs = [];
$filesOk = true;
foreach ($x->sitemap as $s) {
    $u = (string) $s->loc;
    $f = $http('GET', $u);
    $fx = simplexml_load_string($f['body'], SimpleXMLElement::class, LIBXML_NONET);
    if ($f['code'] !== 200 || $fx === false || !str_starts_with($f['type'], 'application/xml')) { $filesOk = false; echo "    $u: {$f['code']} {$f['type']}\n"; continue; }
    if (preg_match('#/(image|video|news)-sitemap#', $u)) { continue; }
    foreach ($fx->url as $e) { $locs[] = (string) $e->loc; }
}
$check($filesOk && $locs !== [], 'every file in the index answers 200 with valid XML (' . count($x->sitemap) . ' files, ' . count($locs) . ' URLs)');
$check(count($locs) === count(array_unique($locs)), 'no duplicate URLs');
$slug = static fn (int $id): string => (string) Database::scalar('SELECT slug FROM articles WHERE id = :a', [':a' => $id]);
$check(in_array(article_url($slug($a1)), $locs, true) && in_array(article_url($slug($a3)), $locs, true), 'published test stories are listed');
$check(!in_array(article_url($slug($draft)), $locs, true), 'the draft is not listed');
$check(in_array($pubUrl((string) $A['username']), $locs, true) && in_array(category_url("site-test-$suffix"), $locs, true), 'the author profile and the category are listed');
$check(!array_filter($locs, static fn ($l) => (bool) preg_match('#^https?://[^/]+/(admin/|login|install\.php)#', $l)), 'no admin, sign-in or installer pages');
$host = site_domain() ?: 'example.com';
$rendered = App\RobotsTxt::render();
$rb = $http('GET', '/robots.txt', null, ['Host: ' . $host]);
$check(str_contains($rendered, 'Sitemap: ' . App\Seo::origin() . '/sitemap.xml') && ($rb['code'] === 200 && (str_contains($rb['body'], 'Sitemap: https://' . $host . '/sitemap.xml') || site_domain() === '')),
    'robots.txt declares Sitemap: <this site>/sitemap.xml' . (site_domain() !== '' ? " (as $host: https://$host/sitemap.xml)" : ''));
$sp = $http('GET', '/sitemap.php');
$check($sp['code'] === 301 && str_ends_with($sp['loc'], '/sitemap.xml'), '/sitemap.php redirects to /sitemap.xml');
// a second installation on another domain: the address comes from its own settings, nothing from this one
$oldUrl = (string) (Settings::raw('site_url') ?? '');
Settings::set('site_url', 'https://second-news.example');
SitemapStore::dirtyAll();
$second = $http('GET', '/sitemap.xml');
$post = $http('GET', '/post-sitemap-1.xml');
$check(str_contains($second['body'], '<loc>https://second-news.example/') && str_contains($post['body'], 'https://second-news.example/article/') && !preg_match('#<loc>https?://(?!second-news\.example)#', $second['body'] . $post['body']),
    'with another site address every sitemap URL uses it, none the old one');
$rb2 = $http('GET', '/robots.txt', null, ['Host: second-news.example']);   // a new request (the address is read per request)
$check(str_contains($rb2['body'], 'Sitemap: https://second-news.example/sitemap.xml'), 'robots.txt follows it too');
$forged = $http('GET', '/sitemap.xml', null, ['Host: evil.example']);
$check(!str_contains($forged['body'], 'evil.example'), 'a forged Host header never appears in the sitemap');
Settings::set('site_url', $oldUrl);
SitemapStore::dirtyAll();

// ================================================================ routing and status codes
$section('Routing and status codes');
foreach ([
    ['/article/' . $slug($a1), 200], ['/article/no-such-story-' . $suffix, 404], [(string) parse_url($pubUrl($A['username']), PHP_URL_PATH), 200], ['/author/' . $A['username'] . '/', 404], ['/author/no-such-person-' . $suffix . '/', 404],
    ['/category/site-test-' . $suffix, 200], ['/category/no-such-category-' . $suffix, 404], ['/tag/sitetest' . $suffix, 200], ['/tag/no-such-tag-' . $suffix, 404],
    ['/assets/css/no-such-file.css', 404], ['/no/such/page/' . $suffix, 404], ['/admin/', 302], ['/admin/no-such-page.php', 404], ['/api/v1/articles', 200], ['/api/v1/no-such-route', 404],
    // private paths: refused, as 404 (PHP's server through router.php) or 403 (Apache / LiteSpeed through .htaccess)
    ['/config/config.php', [403, 404]], ['/storage/backups/', [403, 404]], ['/.git/HEAD', [403, 404]],
] as [$path, $want]) {
    $r = $http('GET', $path);
    $ok = is_array($want) ? in_array($r['code'], $want, true) : $r['code'] === $want;
    $check($ok, "$path → " . (is_array($want) ? implode(' or ', $want) : $want), !$ok ? 'got ' . $r['code'] : '');
}
$nf = $http('GET', '/article/no-such-story-' . $suffix);
$check(str_contains($nf['body'], '<header') && str_contains($nf['body'], '<footer') && str_contains($nf['body'], 'name="q"') && str_contains($nf['body'], 'noindex'), 'the 404 page has the site header and footer, a search form and noindex');
$check(str_contains($http('GET', '/api/v1/no-such-route')['type'], 'json'), 'an unknown API route answers JSON, not an HTML page');

// ================================================================ article life cycle, media, users, permissions
$section('Articles, media, users and permissions');
$check(str_contains($http('GET', '/category/site-test-' . $suffix)['body'], "Site test one $suffix") && str_contains($http('GET', '/tag/sitetest' . $suffix)['body'], "Site test one $suffix"), 'a published story appears on its category and tag pages');
$check($http('GET', '/article/' . $slug($draft))['code'] === 404, 'a draft is not public');
Articles::setStatus($draft, 'published');
Database::execute('UPDATE articles SET published_at = NOW() - INTERVAL 1 MINUTE WHERE id = :a', [':a' => $draft]);
$check($http('GET', '/article/' . $slug($draft))['code'] === 200, 'after publishing it is public');
Articles::update($a2, ['title' => "Site test two edited $suffix"] + (array) Database::selectOne('SELECT slug, subtitle, content, featured_image, image_caption, category_id, author_id, type, status, published_at FROM articles WHERE id = :a', [':a' => $a2]));
$check(str_contains($http('GET', '/article/' . $slug($a2))['body'], "Site test two edited $suffix"), 'an edited headline is shown');
$s2 = $slug($a2);
Articles::delete($a2);
SitemapStore::dirtyAll();
$gone = $http('GET', '/article/' . $s2);
$inMap = str_contains($http('GET', '/post-sitemap-1.xml')['body'], '/' . $s2 . '<');
$check($gone['code'] === 410 && !$inMap, 'a deleted story answers 410 Gone (it was public) and leaves the sitemap', 'HTTP ' . $gone['code'] . ($inMap ? ', still in the sitemap' : ''));
// media upload through the admin endpoint (CSRF), then the file exists
$up = $http('POST', '/admin/media-upload.php', ['file' => new CURLFile(APP_ROOT . $avB, 'image/png', "st-upload-$suffix.png"), 'hint' => 'site test'], ['X-CSRF: ' . $csrf], $adminJar);
$uj = json_decode($up['body'], true);
$upFile = is_array($uj) && isset($uj['url']) ? APP_ROOT . '/' . ltrim((string) strtok((string) $uj['url'], '?'), '/') : '';
$check($up['code'] === 200 && $upFile !== '' && is_file($upFile), 'upload an image to the media library', is_array($uj) ? (string) ($uj['url'] ?? json_encode($uj)) : $up['body']);
$mid = (int) Database::scalar('SELECT id FROM media WHERE url LIKE :u ORDER BY id DESC LIMIT 1', [':u' => '%' . basename((string) strtok((string) ($uj['url'] ?? ''), '?'))]);
if ($mid > 0) { $made['media'][] = $mid; }
$fake = $tmp . '/fake.png';
file_put_contents($fake, "<?php echo 'x';");
$bad = $http('POST', '/admin/media-upload.php', ['file' => new CURLFile($fake, 'image/png', 'fake.png')], ['X-CSRF: ' . $csrf], $adminJar);
$check($bad['code'] >= 400 && !glob(APP_ROOT . '/assets/uploads/**/fake*.php'), 'a PHP file named .png is refused', (string) $bad['code']);
$noCsrf = $http('POST', '/admin/media-upload.php', ['file' => new CURLFile(APP_ROOT . $avB, 'image/png', 'x.png')], [], $adminJar);
$check($noCsrf['code'] === 403 || $noCsrf['code'] === 419 || $noCsrf['code'] === 400, 'an upload without the CSRF token is refused', (string) $noCsrf['code']);
// permissions: a reporter signs in; administrator pages are refused
$repJar = $tmp . '/rep';
$ok = $login($A['username'], 'Site-Test-Pass-1!', $repJar) !== '';
$check($ok, 'the reporter signs in with the password set at creation');
foreach (['reporters.php', 'author-view.php?id=' . $B['id'], 'system.php', 'backups.php', 'settings.php'] as $page) {
    $r = $http('GET', '/admin/' . $page, null, [], $repJar);
    $check($r['code'] === 403 || ($r['code'] === 302 && !str_contains($r['loc'], $page)), "a reporter cannot open $page", (string) $r['code']);
}
$check($http('GET', '/admin/reporters.php')['code'] === 302, 'without a session the admin redirects to sign-in');

// ---------------------------------------------------------------- clean up
foreach ($made['articles'] as $id) { if (Database::scalar('SELECT id FROM articles WHERE id = :a', [':a' => $id])) { Articles::delete($id); } }
foreach ($made['media'] as $id) { $m = App\Media::find($id); Database::execute('DELETE FROM media WHERE id = :i', [':i' => $id]); if ($m && !empty($m['url'])) { @unlink(APP_ROOT . '/' . ltrim((string) $m['url'], '/')); } }
if ($upFile !== '') { @unlink($upFile); }
Database::execute("DELETE FROM tags WHERE slug LIKE :s", [':s' => 'sitetest' . $suffix . '%']);
foreach ($made['users'] as $id) { Database::execute('DELETE FROM article_authors WHERE user_id = :u', [':u' => $id]); Database::execute('DELETE FROM users WHERE id = :u', [':u' => $id]); }
foreach ($made['cats'] as $id) { Database::execute('DELETE FROM categories WHERE id = :c', [':c' => $id]); }
foreach ($made['files'] as $f) { @unlink($f); }
array_map('unlink', glob($tmp . '/*') ?: []);
@rmdir($tmp);
SitemapStore::dirtyAll();
Database::execute("DELETE FROM login_attempts");
echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
