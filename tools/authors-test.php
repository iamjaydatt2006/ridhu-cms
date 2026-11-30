<?php

declare(strict_types=1);

/**
 * Author archive and Visual Stories, over HTTP and through the services (App\Authors, App\WebStories).
 * Creates test accounts, stories and web stories and removes them afterwards. Disposable copies only (the database
 * name must contain "test", or add --any-db):
 *
 *   php tools/authors-test.php --yes --base=http://127.0.0.1:8188 --user=ADMIN --pass=…
 *
 * Visual Stories: only published web stories (never articles), drafts / scheduled / archived left out, cover and
 * address of each story, section hidden without stories. Authors: /author/ lists public authors only, search,
 * pagination, no private data; /author/{slug}/ profile with the credited stories (multiple authors, internal roles
 * excluded), zero-article and missing-photo authors, private / suspended / unknown → 404, old addresses → 301, slug
 * validation and renaming in the admin, bylines linking to profiles, structured data (Person, ProfilePage, ItemList,
 * NewsArticle author), Open Graph, sitemaps, feeds.
 */
if (PHP_SAPI !== 'cli') { exit(2); }
$o = getopt('', ['yes', 'base:', 'user:', 'pass:', 'any-db']);
require dirname(__DIR__) . '/includes/bootstrap.php';

use App\Authors;
use App\Database;
use App\SitemapStore;

$db = (string) config('db.name', '');
$base = rtrim((string) ($o['base'] ?? ''), '/');
if (!isset($o['yes']) || $base === '' || !isset($o['user'], $o['pass']) || (!str_contains(strtolower($db), 'test') && !isset($o['any-db']))) {
    fwrite(STDERR, "Run in a disposable copy: php tools/authors-test.php --yes --base=URL --user=ADMIN --pass=PASSWORD (database \"$db\")\n");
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
$http = static function (string $method, string $path, $body = null, ?string $jar = null) use ($base): array {
    $c = curl_init(preg_match('#^https?://#', $path) ? $path : $base . $path);
    curl_setopt_array($c, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 60]
        + ($jar !== null ? [CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar] : []) + ($body !== null ? [CURLOPT_POSTFIELDS => $body] : []));
    $b = (string) curl_exec($c);
    $r = ['code' => (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE), 'body' => $b, 'loc' => (string) curl_getinfo($c, CURLINFO_REDIRECT_URL)];
    return $r;
};
/** every JSON-LD node of a page (valid JSON required) */
$ld = static function (string $html) use ($check): array {
    $nodes = [];
    preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $m);
    foreach ($m[1] as $j) {
        $d = json_decode($j, true);
        if (!is_array($d)) { $check(false, 'JSON-LD is valid JSON', substr($j, 0, 80)); continue; }
        foreach ($d['@graph'] ?? [$d] as $n) { $nodes[] = $n; }
    }
    return $nodes;
};
$type = static fn (array $nodes, string $t): array => array_values(array_filter($nodes, static fn (array $n): bool => ($n['@type'] ?? '') === $t || (is_array($n['@type'] ?? null) && in_array($t, $n['@type'], true))));
/** the titles in a profile's own article list (the page also shows site-wide headlines) */
$listed = static fn (string $html): array => preg_match_all('#<a class="author-row"[^>]*>.*?<h3>(.*?)</h3>#s', $html, $hm) ? array_map(static fn ($x) => html_entity_decode($x, ENT_QUOTES), $hm[1]) : [];
$meta = static function (string $html, string $prop): string {
    return preg_match('#<meta (?:property|name)="' . preg_quote($prop, '#') . '" content="([^"]*)"#', $html, $m) ? html_entity_decode($m[1], ENT_QUOTES) : '';
};
$tmp = sys_get_temp_dir() . '/authorstest-' . bin2hex(random_bytes(4));
mkdir($tmp, 0700);
$jar = $tmp . '/admin';
$p = $http('GET', '/admin/login.php', null, $jar);
preg_match('/name="_csrf" value="([^"]+)"/', $p['body'], $m);
Database::execute('DELETE FROM login_attempts');
$http('POST', '/admin/login.php', http_build_query(['_csrf' => $m[1] ?? '', 'identifier' => $o['user'], 'password' => $o['pass']]), $jar);
if ($http('GET', '/admin/index.php', null, $jar)['code'] !== 200) { fwrite(STDERR, "Could not sign in.\n"); exit(2); }

// ---------------------------------------------------------------- fixtures
$made = ['users' => [], 'articles' => [], 'stories' => []];
$avatarFile = '';
// clean up even when a check crashes: every story, web story, account and file this test made
register_shutdown_function(static function () use (&$made, &$avatarFile, $tmp): void {
    foreach ($made['articles'] as $id) {
        foreach (['article_authors', 'article_category', 'article_tag', 'article_revisions'] as $t) { try { Database::execute("DELETE FROM $t WHERE article_id = :a", [':a' => $id]); } catch (\Throwable) {} }
        Database::execute('DELETE FROM articles WHERE id = :a', [':a' => $id]);
    }
    foreach ($made['stories'] as $id) { Database::execute('DELETE FROM web_stories WHERE id = :i', [':i' => $id]); }
    foreach ($made['users'] as $id) { Database::execute('DELETE FROM users WHERE id = :i', [':i' => $id]); }
    SitemapStore::dirtyAll();
    if ($avatarFile !== '') { @unlink(APP_ROOT . '/' . $avatarFile); }
    array_map('unlink', glob($tmp . '/*') ?: []);
    @rmdir($tmp);
});
$cat = (int) Database::scalar("SELECT id FROM categories WHERE is_active = 1 ORDER BY id LIMIT 1");
$mkUser = static function (string $name, string $role, array $extra = []) use (&$made): int {
    $u = 'authtest-' . bin2hex(random_bytes(3));
    $id = App\Users::create(['name' => $name, 'email' => $u . '@test.invalid', 'username' => $u, 'password' => bin2hex(random_bytes(12)) . 'Aa1!', 'role' => $role,
        'designation' => $extra['designation'] ?? '', 'bio' => $extra['bio'] ?? '', 'avatar' => $extra['avatar'] ?? '']);
    foreach (['website', 'social_linkedin', 'expertise'] as $k) { if (isset($extra[$k])) { Database::execute("UPDATE users SET $k = :v WHERE id = :id", [':v' => $extra[$k], ':id' => $id]); } }
    $made['users'][] = $id;
    return $id;
};
$mkStory = static function (string $title, int $author, array $credits = [], string $status = 'published') use (&$made, $cat): int {
    $slug = 'authors-test-' . bin2hex(random_bytes(4));
    Database::execute("INSERT INTO articles (title, slug, subtitle, content, category_id, author_id, type, status, published_at, modified_at, created_at)
        VALUES (:t, :s, 'Short description of the test story.', '<p>Body of the test story.</p>', :c, :a, 'article', :st, NOW() - INTERVAL 1 HOUR, NOW() - INTERVAL 1 HOUR, NOW())",
        [':t' => $title, ':s' => $slug, ':c' => $cat, ':a' => $author, ':st' => $status]);
    $id = Database::lastInsertId();
    $pos = 0;
    $list = [[$author, 'lead']];
    foreach ($credits as $uid => $role) { $list[] = [$uid, $role]; }
    foreach ($list as $cr) {
        Database::execute('INSERT IGNORE INTO article_authors (article_id, user_id, role, position, added_by, added_at) VALUES (:a, :u, :r, :p, NULL, NOW())', [':a' => $id, ':u' => (int) $cr[0], ':r' => $cr[1], ':p' => $pos++]);
    }
    $made['articles'][] = $id;
    return $id;
};
$mkWeb = static function (string $title, string $status, string $when = 'NOW() - INTERVAL 1 HOUR', ?int $author = null, bool $pages = true) use (&$made): array {
    $slug = 'authors-test-ws-' . bin2hex(random_bytes(4));
    $poster = '/assets/demo/og-cover.jpg?ws=' . $slug;
    $slides = $pages ? json_encode([['id' => 'cover', 'layout' => 'bottom', 'bg_type' => 'color', 'bg_color' => '#1a3e8c', 'heading' => $title, 'body' => 'One page.']]) : '[]';
    Database::execute("INSERT INTO web_stories (title, slug, slides, status, published_at, poster_portrait, author_id, created_at) VALUES (:t, :s, :sl, :st, $when, :p, :a, NOW())",
        [':t' => $title, ':s' => $slug, ':sl' => $slides, ':st' => $status, ':p' => $poster, ':a' => $author]);
    $made['stories'][] = Database::lastInsertId();
    return ['slug' => $slug, 'poster' => $poster];
};
$slugOf = static fn (int $id): string => (string) Database::scalar('SELECT author_slug FROM users WHERE id = :id', [':id' => $id]);

$avatarFile = 'assets/uploads/authors-test-' . bin2hex(random_bytes(3)) . '.png';   // a profile photo where the CMS keeps uploads
copy(APP_ROOT . '/assets/demo/favicon-512.png', APP_ROOT . '/' . $avatarFile);
$rep    = $mkUser('Asha Test Reporter', 'reporter', ['designation' => 'Senior Correspondent', 'bio' => 'Covers courts and civic affairs for the test desk.', 'avatar' => '/' . $avatarFile,
    'website' => 'https://example.com/asha', 'social_linkedin' => 'https://www.linkedin.com/in/asha-test', 'expertise' => 'Courts, Civic affairs']);
$co     = $mkUser('Ravi Test Coauthor', 'author');
$photo  = $mkUser('Pia Test Photographer', 'reporter');
$zero   = $mkUser('Zed Test Nowriter', 'reporter');                    // public, no stories, no photo
$priv   = $mkUser('Paula Test Private', 'reporter');
$susp   = $mkUser('Sam Test Suspended', 'reporter');
$hindi  = $mkUser('राहुल परीक्षण', 'author');
Authors::setVisibility($priv, false, true);
Database::execute("UPDATE users SET status = 'suspended' WHERE id = :id", [':id' => $susp]);
Authors::flush();
$s1 = $mkStory('Authors test: shared story', $rep, [$co => 'co_author', $photo => 'photographer']);
$s2 = $mkStory('Authors test: solo story', $rep);
$mkStory('Authors test: draft story', $rep, [], 'draft');
$s4 = $mkStory('Authors test: private author story', $priv);
$wsPub = $mkWeb('Authors test visual story published', 'published', 'NOW() - INTERVAL 1 HOUR', $rep);
$wsDraft = $mkWeb('Authors test visual story draft', 'draft');
$wsSched = $mkWeb('Authors test visual story scheduled', 'scheduled', 'NOW() + INTERVAL 2 DAY');
$wsArch = $mkWeb('Authors test visual story archived', 'archived');
$wsEmpty = $mkWeb('Authors test visual story without pages', 'published', 'NOW() - INTERVAL 10 MINUTE', null, false);

// ---------------------------------------------------------------- Visual Stories
$section('Visual Stories on the homepage');
// the strip appears from Appearance → Homepage → "shown from" stories (default 4): the content checks run with 1,
// then the threshold itself is checked, and the site's own value is put back
$minWas = Database::scalar("SELECT setting_value FROM settings WHERE setting_key = 'ap_home_stories_min'");
$setMin = static fn (?string $v) => $v === null
    ? Database::execute("DELETE FROM settings WHERE setting_key = 'ap_home_stories_min'")
    : Database::execute("INSERT INTO settings (setting_key, setting_value) VALUES ('ap_home_stories_min', :v) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)", [':v' => $v]);
$setMin('1');
$home = $http('GET', '/')['body'];
$vs = preg_match('#<section class="hm-sec vstories ws-strip" aria-labelledby="sec-web-stories">(.*?)</section>#s', $home, $mm) ? $mm[1] : '';
preg_match_all('#<a class="vs-card" href="([^"]+)"#', $vs, $links);
$check($vs !== '' && str_contains($vs, 'Visual Stories'), 'the homepage has a "Visual Stories" section');
$check($links[1] !== [] && array_filter($links[1], static fn (string $u): bool => !str_contains($u, '/web-stories/')) === [], 'every card links to a web story (/web-stories/{slug}), none to an article', implode(' ', array_slice($links[1], 0, 3)));
$check(str_contains($vs, '/web-stories/' . $wsPub['slug']) && str_contains($vs, e($wsPub['poster'])), 'a published web story is shown with its own cover image and address');
$check(!str_contains($vs, $wsDraft['slug']) && !str_contains($vs, $wsSched['slug']) && !str_contains($vs, $wsArch['slug']), 'draft, scheduled and archived web stories are not shown');
$check(!str_contains($vs, $wsEmpty['slug']) && $http('GET', '/web-stories/' . $wsEmpty['slug'])['code'] === 404, 'a published story that cannot be opened (no visible page) is not shown: no dead link');
$expect = count(App\WebStories::viewable(60));
$check(count($links[1]) === min(12, $expect), 'the section shows the published stories (up to 12)', count($links[1]) . ' of ' . $expect);
$check($http('GET', '/web-stories/' . $wsPub['slug'])['code'] === 200 && $http('GET', '/web-stories/' . $wsDraft['slug'])['code'] === 404, 'the published story opens; the draft answers 404');
Database::execute("UPDATE web_stories SET status = 'published', published_at = NOW() - INTERVAL 30 MINUTE WHERE slug = :s", [':s' => $wsDraft['slug']]);
$home2 = $http('GET', '/')['body'];
$check(str_contains($home2, '/web-stories/' . $wsDraft['slug']), 'publishing a draft story puts it in Visual Stories');
// fewer published stories than the minimum: no strip (a row of one or two posters), /web-stories/ still lists them
$setMin((string) (count(App\WebStories::viewable(60)) + 1));
$homeMin = $http('GET', '/')['body'];
$check(!str_contains($homeMin, 'id="sec-web-stories"') && $http('GET', '/web-stories/')['code'] === 200, 'with fewer published stories than "shown from" the strip is not shown; /web-stories/ still answers');
$setMin('1');
// no published story at all: the section is gone, and no article takes its place
Database::execute("CREATE TEMPORARY TABLE IF NOT EXISTS ws_keep AS SELECT id, status FROM web_stories");
Database::pdo()->exec("UPDATE web_stories SET status = 'archived' WHERE status = 'published'");
$home3 = $http('GET', '/')['body'];
$check(!str_contains($home3, 'id="sec-web-stories"') && !str_contains($home3, 'class="hm-sec vstories'), 'with no published web story the section is not shown (no news articles instead)');
Database::pdo()->exec('UPDATE web_stories w JOIN ws_keep k ON k.id = w.id SET w.status = k.status');
$setMin($minWas === false || $minWas === null ? null : (string) $minWas);

// ---------------------------------------------------------------- directory
$section('/author/ directory');
$dir = $http('GET', '/author/');
$check($dir['code'] === 200, '/author/ answers 200');
$eligible = (int) Database::scalar('SELECT COUNT(*) FROM users u WHERE ' . Authors::eligibleSql());
$check(str_contains($dir['body'], number_format($eligible) . ' author'), 'the directory counts every public author', (string) $eligible);
$check(str_contains($dir['body'], 'Asha Test Reporter') && str_contains($dir['body'], 'Senior Correspondent') && str_contains($dir['body'], 'Covers courts') && str_contains($dir['body'], 'Courts · Civic affairs'),
    'a card shows name, designation, short bio and topics');
$check(preg_match('#href="[^"]*/author/' . preg_quote($slugOf($rep), '#') . '/"[^>]*>.*?2 articles#s', $dir['body']) === 1, 'a card shows the published article count and links to the profile');
$check(!str_contains($dir['body'], 'Paula Test Private') && !str_contains($dir['body'], 'Sam Test Suspended'), 'private and suspended accounts are not listed');
$leak = [];
foreach (Database::select('SELECT email, username, author_slug FROM users') as $u) {
    if (str_contains($dir['body'], (string) $u['email'])) { $leak[] = $u['email']; }
    if ($u['username'] !== $u['author_slug'] && str_contains($dir['body'], '/author/' . $u['username'] . '/')) { $leak[] = $u['username']; }   // a login name used as an address
}
$check($leak === [], 'no email address or login name appears on the directory', implode(', ', array_slice($leak, 0, 3)));
$q = $http('GET', '/author/?q=' . rawurlencode('Test Reporter'));
$check(str_contains($q['body'], 'Asha Test Reporter') && !str_contains($q['body'], 'Ravi Test Coauthor') && str_contains($q['body'], 'matching'), 'search by name filters the list');
$none = $http('GET', '/author/?q=' . rawurlencode('zzqq-nobody'));
$check($none['code'] === 200 && str_contains($none['body'], 'No author matches'), 'a search without results shows the empty state');
$check(str_contains($http('GET', '/author/?q=%25')['body'], 'No author matches'), 'a % in the search is a literal, not a wildcard that lists everyone');
$check($meta($q['body'], 'robots') !== '' && str_contains($meta($q['body'], 'robots'), 'noindex'), 'searched views are noindex');
$nodes = $ld($dir['body']);
$coll = $type($nodes, 'CollectionPage');
$list = $type($nodes, 'ItemList');
$check($coll !== [] && $list !== [] && count($list[0]['itemListElement'] ?? []) > 0, 'directory structured data: CollectionPage with an ItemList of profiles');
$check(preg_match('#<link rel="canonical" href="' . preg_quote($base . '/author/', '#') . '"#', $dir['body']) === 1 && str_contains($meta($dir['body'], 'robots'), 'index'), 'directory: canonical /author/ and indexable');
$check(str_contains($dir['body'], '<title>Authors'), 'directory: its own title');
// pagination: enough extra authors for a second page
$extra = [];
for ($i = 0; $i < 25; $i++) { $extra[] = $mkUser('Bulk Test Author ' . $i, 'author'); }
Authors::flush();
$p2 = $http('GET', '/author/?page=2');
$check($p2['code'] === 200 && preg_match_all('#class="au-card"#', $p2['body']) > 0, 'a second directory page exists with more authors');
$check($http('GET', '/author/?page=1')['code'] === 301 && $http('GET', '/author/?page=999')['code'] === 404, '?page=1 → 301 to /author/, past the end → 404');
$check($http('GET', '/author')['code'] === 301, '/author → 301 to /author/');

// ---------------------------------------------------------------- profile
$section('/author/{slug}/ profile');
$repSlug = $slugOf($rep);
$pr = $http('GET', '/author/' . $repSlug . '/');
$check($pr['code'] === 200, 'the profile answers 200', $repSlug);
$check(str_contains($pr['body'], 'Asha Test Reporter') && str_contains($pr['body'], 'Senior Correspondent') && str_contains($pr['body'], 'Covers courts') && str_contains($pr['body'], 'https://example.com/asha') && str_contains($pr['body'], 'linkedin.com/in/asha-test'),
    'profile: name, designation, bio, website and social profile');
$check($listed($pr['body']) === ['Authors test: solo story', 'Authors test: shared story'] || $listed($pr['body']) === ['Authors test: shared story', 'Authors test: solo story'], 'profile lists the published stories, not drafts', implode(' | ', $listed($pr['body'])));
Database::execute('UPDATE articles SET published_at = NOW() - INTERVAL 3 HOUR WHERE id = :i', [':i' => $s1]);   // shared story older than the solo one
$pr = $http('GET', '/author/' . $repSlug . '/');
$check($listed($pr['body']) === ['Authors test: solo story', 'Authors test: shared story'], 'stories are newest first', implode(' | ', $listed($pr['body'])));
$coP = $http('GET', '/author/' . $slugOf($co) . '/');
$check($listed($coP['body']) === ['Authors test: shared story'], 'a co-author\'s profile lists the shared story (multiple authors)', $coP['code'] . ' ' . implode(' | ', array_map(static fn ($x) => html_entity_decode(strip_tags($x)), (preg_match_all('#<h3>(.*?)</h3>#', $coP['body'], $hm) ? $hm[1] : []))));
$phP = $http('GET', '/author/' . $slugOf($photo) . '/');
$check($phP['code'] === 200 && $listed($phP['body']) === [], 'an internal credit (photographer) does not count as public authorship', $phP['code'] . ' ' . implode(' | ', (preg_match_all('#<h3>(.*?)</h3>#', $phP['body'], $hm2) ? $hm2[1] : [])));
$check(str_contains($pr['body'], 'Ravi Test Coauthor') && str_contains($pr['body'], 'Writes with'), 'related authors: people credited on the same stories');
$check(str_contains($pr['body'], 'Web Stories by Asha Test Reporter') && str_contains($pr['body'], $wsPub['slug']), 'the author\'s published web stories are shown');
$zp = $http('GET', '/author/' . $slugOf($zero) . '/');
$check($zp['code'] === 200 && str_contains($zp['body'], 'hasn\'t published any articles yet') && str_contains($meta($zp['body'], 'robots'), 'noindex'), 'an author with no stories: empty state, noindex');
$check(preg_match('#<div class="author-av">\s*<span aria-hidden="true">Z</span>#', $zp['body']) === 1, 'no photo: the initial is shown');
foreach (['private' => $priv, 'suspended' => $susp] as $what => $uid) {
    $check($http('GET', '/author/' . $slugOf($uid) . '/')['code'] === 404, "a $what account's profile answers 404");
}
$check($http('GET', '/author/no-such-author-' . bin2hex(random_bytes(3)) . '/')['code'] === 404, 'an unknown address answers 404');
$check($http('GET', '/author/' . $repSlug . '/?page=2')['code'] === 404 && $http('GET', '/author/' . $repSlug . '/?page=1')['code'] === 301, 'profile pagination: past the end 404, ?page=1 → 301');
$hSlug = $slugOf($hindi);
$check(preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $hSlug) === 1 && $http('GET', '/author/' . $hSlug . '/')['code'] === 200, 'a name in Devanagari gets a readable Latin address', $hSlug);
// structured data and social metadata
$nodes = $ld($pr['body']);
$person = array_values(array_filter($type($nodes, 'Person'), static fn (array $n): bool => ($n['name'] ?? '') === 'Asha Test Reporter'))[0] ?? [];
$profile = $type($nodes, 'ProfilePage')[0] ?? [];
$canon = $base . '/author/' . $repSlug . '/';
$check(($person['url'] ?? '') === $canon && !empty($person['image']['url']) && ($person['jobTitle'] ?? '') === 'Senior Correspondent' && str_contains((string) ($person['description'] ?? ''), 'Covers courts')
    && in_array('https://example.com/asha', (array) ($person['sameAs'] ?? []), true), 'Person: name, url, image, jobTitle, description, sameAs', json_encode(array_intersect_key($person, array_flip(['url', 'jobTitle']))));
$check(($profile['mainEntity']['@id'] ?? '') === ($person['@id'] ?? 'x'), 'ProfilePage whose mainEntity is the Person');
$check(preg_match('#<link rel="canonical" href="' . preg_quote($canon, '#') . '"#', $pr['body']) === 1 && $meta($pr['body'], 'og:type') === 'profile' && $meta($pr['body'], 'og:image') !== '' && str_contains($meta($pr['body'], 'og:title'), 'Asha Test Reporter'),
    'profile: canonical /author/{slug}/, og:type profile, og:image (the photo), og:title');
$check(str_contains($meta($pr['body'], 'description'), 'Covers courts'), 'profile: meta description from the bio');
$check(!str_contains($pr['body'], '@test.invalid') && !preg_match('#[/"]authtest-[0-9a-f]{6}[/"]#', $pr['body']), 'no email or login name on the profile');

// ---------------------------------------------------------------- bylines and NewsArticle
$section('bylines, NewsArticle author, schema switch');
$art = $http('GET', '/article/' . Database::scalar('SELECT slug FROM articles WHERE id = :i', [':i' => $s1]));
$check(str_contains($art['body'], 'href="' . $canon . '"') && str_contains($art['body'], 'href="' . $base . '/author/' . $slugOf($co) . '/"'), 'the article byline links each credited author to their profile');
$na = $type($ld($art['body']), 'NewsArticle')[0] ?? ($type($ld($art['body']), 'Article')[0] ?? []);
$ids = array_map(static fn ($a): string => (string) ($a['@id'] ?? ''), isset($na['author'][0]) ? $na['author'] : [$na['author'] ?? []]);
$check(in_array($person['@id'] ?? 'x', $ids, true) && count($ids) >= 2, 'NewsArticle author references the same Person entities as the profiles (both authors)', implode(' ', $ids));
$pa = $http('GET', '/article/' . Database::scalar('SELECT slug FROM articles WHERE id = :i', [':i' => $s4]));
$check($pa['code'] === 200 && str_contains($pa['body'], 'Paula Test Private') && !str_contains($pa['body'], '/author/' . $slugOf($priv)), 'a private author is named on the article without a link');
Authors::setVisibility($rep, true, false);
$art2 = $http('GET', '/article/' . Database::scalar('SELECT slug FROM articles WHERE id = :i', [':i' => $s2]));
$min = array_values(array_filter($type($ld($art2['body']), 'Person'), static fn (array $n): bool => ($n['name'] ?? '') === 'Asha Test Reporter'))[0] ?? [];
$check($min !== [] && !isset($min['url']) && !isset($min['image']) && !isset($min['sameAs']) && !isset($min['jobTitle']), 'author schema switched off: the Person has the name only');
Authors::setVisibility($rep, true, true);

// ---------------------------------------------------------------- addresses
$section('profile address: validation, renaming, old addresses');
$edit = $http('GET', '/admin/reporter-edit.php?id=' . $rep, null, $jar)['body'];
preg_match('/name="_csrf" value="([^"]+)"/', $edit, $cm);
$post = static function (array $over) use ($http, $jar, $rep, $cm): array {
    $u = Database::selectOne('SELECT * FROM users WHERE id = :id', [':id' => $rep]);
    $f = ['_csrf' => $cm[1] ?? '', 'id' => $rep, 'name' => $u['name'], 'email' => $u['email'], 'username' => $u['username'], 'role' => $u['role'], 'designation' => $u['designation'],
        'status' => 'active', 'bio' => $u['bio'], 'avatar' => $u['avatar'], 'website' => $u['website'], 'social_linkedin' => $u['social_linkedin'], 'expertise' => $u['expertise'],
        'author_slug' => $u['author_slug'], 'author_public' => '1', 'author_schema' => '1', 'author_fields' => '1'];
    return $http('POST', '/admin/reporter-edit.php', http_build_query(array_merge($f, $over)), $jar);
};
$check(str_contains($edit, 'name="author_slug"') && str_contains($edit, 'name="author_public"') && str_contains($edit, 'name="author_schema"'), 'Users → edit has the profile address and both visibility switches');
$bad = $post(['author_slug' => 'Bad Slug!']);
$check($bad['code'] === 200 && str_contains($bad['body'], 'Profile address: Use lowercase letters') && $slugOf($rep) === $repSlug, 'an invalid address is refused with a message (nothing changes)');
$dup = $post(['author_slug' => $slugOf($co)]);
$check(str_contains($dup['body'], 'Another profile already uses this address') && $slugOf($rep) === $repSlug, 'an address taken by someone else is refused');
$new = 'asha-renamed-' . bin2hex(random_bytes(2));
$ok = $post(['author_slug' => $new]);
Authors::flush();
$check($ok['code'] === 302 && $slugOf($rep) === $new, 'a new address is saved', $ok['code'] . ' ' . $slugOf($rep));
$old = $http('GET', '/author/' . $repSlug . '/?page=1');
$check($http('GET', '/author/' . $repSlug . '/')['code'] === 301 && str_ends_with($http('GET', '/author/' . $repSlug . '/')['loc'], '/author/' . $new . '/'), 'the old address answers 301 to the new one');
$check($http('GET', '/author/' . $new . '/')['code'] === 200, 'the new address answers 200');
$check(str_contains($http('GET', '/article/' . Database::scalar('SELECT slug FROM articles WHERE id = :i', [':i' => $s2]))['body'], 'href="' . $base . '/author/' . $new . '/"'), 'bylines follow the new address');
$post(['author_slug' => $repSlug]);
Authors::flush();
$check($slugOf($rep) === $repSlug && $http('GET', '/author/' . $repSlug . '/')['code'] === 200 && (int) Database::scalar('SELECT COUNT(*) FROM author_slug_redirects WHERE old_slug = :s', [':s' => $repSlug]) === 0, 'taking the old address back removes its redirect (no loop)');
$prof = $http('GET', '/admin/profile.php', null, $jar)['body'];
$check(str_contains($prof, 'name="author_slug"') && !str_contains($prof, 'name="author_public"'), 'My Profile: the address can be edited; visibility is for administrators');
// a form post without the profile fields (an older form, a script) changes neither the address nor the visibility
$http('POST', '/admin/reporter-edit.php', http_build_query(['_csrf' => $cm[1] ?? '', 'id' => $rep, 'name' => 'Asha Test Reporter', 'email' => (string) Database::scalar('SELECT email FROM users WHERE id = :i', [':i' => $rep]),
    'username' => (string) Database::scalar('SELECT username FROM users WHERE id = :i', [':i' => $rep]), 'role' => 'reporter', 'designation' => 'Senior Correspondent', 'status' => 'active', 'avatar' => '/' . $avatarFile]), $jar);
$check((int) Database::scalar('SELECT author_public FROM users WHERE id = :i', [':i' => $rep]) === 1 && $slugOf($rep) === $repSlug, 'saving a user without the profile fields keeps the profile public and its address');

// ---------------------------------------------------------------- sitemaps and feeds
$section('sitemaps and feeds');
SitemapStore::dirtyAll();
$idx = $http('GET', '/sitemap.xml')['body'];
$authorMaps = []; preg_match_all('#<loc>([^<]*author-sitemap[^<]*)</loc>#', $idx, $am);
$amBody = implode('', array_map(static fn (string $u): string => $http('GET', html_entity_decode($u))['body'], $am[1]));
$check($am[1] !== [] && str_contains($amBody, '/author/' . $repSlug . '/') && !str_contains($amBody, '/author/' . $slugOf($priv) . '/') && !str_contains($amBody, '/author/' . $slugOf($zero) . '/') && !str_contains($amBody, '/author/' . $slugOf($susp) . '/'),
    'author sitemap: public authors with stories at /author/{slug}/; private, suspended and story-less ones left out');
preg_match_all('#<loc>([^<]*page-sitemap[^<]*)</loc>#', $idx, $pm);
$pmBody = implode('', array_map(static fn (string $u): string => $http('GET', html_entity_decode($u))['body'], $pm[1]));
$check(str_contains($pmBody, '<loc>' . $base . '/author/</loc>'), 'page sitemap lists the /author/ directory');
preg_match_all('#<loc>([^<]*story-sitemap[^<]*)</loc>#', $idx, $sm);
$smBody = implode('', array_map(static fn (string $u): string => $http('GET', html_entity_decode($u))['body'], $sm[1]));
$check(str_contains($smBody, '/web-stories/' . $wsPub['slug']) && !str_contains($smBody, $wsSched['slug']) && !str_contains($smBody, $wsArch['slug']), 'story sitemap: published web stories only');
$check($http('GET', '/feed/author/' . $repSlug . '.xml')['code'] === 200 && $http('GET', '/feed/author/' . $slugOf($priv) . '.xml')['code'] === 404, 'author feed by address; none for a private author');

echo "\nTest data removed (on exit).\n\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
