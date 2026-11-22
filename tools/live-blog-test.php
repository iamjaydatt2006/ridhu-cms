<?php

declare(strict_types=1);

/**
 * Live blog module tests: editorial teams (load, select, save, edit, several, inactive, missing, management page,
 * permissions), the admin list (0 / 1 / 10 / 20 / 100+ records, pages, page sizes, search, filters, dates, sorting,
 * invalid pages), public routes (/live/, /live/{slug}, the old /article/ address, ordinary articles, invalid slugs,
 * canonical and structured data, sitemap), updates (create, edit, publish, draft, scheduled, delete, important,
 * completed coverage), scheduling (start time, auto start off) and settings validation.
 * Creates its own accounts, teams and live blogs and removes them. Disposable copy only:
 *
 *   php tools/live-blog-test.php --yes --base=http://127.0.0.1:8188 --user=admin --pass=… [--any-db]
 */
if (PHP_SAPI !== 'cli') { exit(2); }
$o = getopt('', ['yes', 'base:', 'user:', 'pass:', 'any-db']);
require dirname(__DIR__) . '/includes/bootstrap.php';

use App\Articles;
use App\Database;
use App\EditorialTeams;
use App\LiveBlogs;
use App\Settings;
use App\Users;

$db = (string) config('db.name', '');
$base = rtrim((string) ($o['base'] ?? ''), '/');
if (!isset($o['yes']) || $base === '' || !isset($o['user'], $o['pass']) || (!str_contains(strtolower($db), 'test') && !isset($o['any-db']))) {
    fwrite(STDERR, "Disposable copy only: php tools/live-blog-test.php --yes --base=URL --user=ADMIN --pass=PASSWORD (database \"$db\")\n");
    exit(2);
}
$pass = $fail = 0;
$check = static function (bool $ok, string $what, string $detail = '') use (&$pass, &$fail): bool {
    $ok ? $pass++ : $fail++;
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . ($detail !== '' ? ' — ' . $detail : '') . "\n";
    return $ok;
};
$section = static function (string $t): void { echo "\n[$t]\n"; };
$http = static function (string $method, string $path, $body = null, array $headers = [], ?string $jar = null) use ($base): array {
    $c = curl_init(preg_match('#^https?://#', $path) ? $path : $base . $path);
    curl_setopt_array($c, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => $headers]
        + ($jar !== null ? [CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar] : []) + ($body !== null ? [CURLOPT_POSTFIELDS => $body] : []));
    $b = (string) curl_exec($c);
    $r = ['code' => (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE), 'type' => (string) curl_getinfo($c, CURLINFO_CONTENT_TYPE), 'body' => $b, 'loc' => (string) curl_getinfo($c, CURLINFO_REDIRECT_URL)];
    curl_close($c);
    return $r;
};
$tmp = sys_get_temp_dir() . '/lbtest-' . bin2hex(random_bytes(4));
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
Database::execute('DELETE FROM login_attempts');
$adminJar = $tmp . '/admin';
$csrf = $login((string) $o['user'], (string) $o['pass'], $adminJar);
if ($csrf === '') { fwrite(STDERR, "Could not sign in.\n"); exit(2); }
$me = (int) Database::scalar('SELECT id FROM users WHERE username = :u OR email = :u2', [':u' => $o['user'], ':u2' => $o['user']]);
$sx = bin2hex(random_bytes(3));
$made = ['users' => [], 'teams' => [], 'articles' => []];
$savedSettings = [];
foreach (array_keys(LiveBlogs::settings()) as $k) { $savedSettings['live_' . $k] = Settings::raw('live_' . $k); }

$mkUser = static function (string $name, string $role) use (&$made, $sx): array {
    $u = ['name' => "$name $sx", 'email' => strtolower($name) . ".$sx@example.test", 'username' => strtolower($name) . "-$sx", 'role' => $role, 'designation' => '', 'status' => 'active',
          'bio' => '', 'avatar' => '', 'social_twitter' => '', 'social_fb' => '', 'password' => 'Live-Test-Pass-1!'];
    $id = Users::create($u);
    Users::update($id, ['password' => ''] + $u);
    $made['users'][] = $id;
    return ['id' => $id] + $u;
};
$R1 = $mkUser('Rina', 'reporter');      // a member of team Alpha
$R2 = $mkUser('Ravi', 'reporter');      // on no team
$cat = (int) Database::scalar('SELECT id FROM categories WHERE is_active = 1 ORDER BY id LIMIT 1');
/** A live blog through the services (story + coverage), $status published|draft, $state upcoming|live|paused|ended. */
$mkLive = static function (string $title, string $status = 'published', string $state = 'live', array $extra = []) use (&$made, $cat, $me, $sx): int {
    $id = Articles::create(['title' => $title, 'slug' => slugify($title) . "-$sx", 'subtitle' => 'Summary of ' . $title, 'content' => '<p>Coverage summary of ' . $title . '.</p>',
        'category_id' => $cat, 'author_id' => $extra['author'] ?? $me, 'type' => 'live_blog', 'status' => $status, 'meta_keywords' => '',
        'published_at' => $status === 'published' ? date('Y-m-d H:i:s', time() - 3600) : '']);
    LiveBlogs::saveMeta($id, ['state' => $state, 'title' => 'Live: ' . $title, 'description' => 'Coverage of ' . $title,
        // upcoming coverage starts tomorrow: with a start time in the past, the automatic start (once a minute, on any
        // request) could switch it to live in the middle of the test
        'coverage_start' => $extra['start'] ?? date('Y-m-d\TH:i', $state === 'upcoming' ? time() + 86400 : time() - 3600), 'show_badge' => '1', 'auto_publish' => '1']);
    $made['articles'][] = $id;
    return $id;
};
$slug = static fn (int $id): string => (string) Database::scalar('SELECT slug FROM articles WHERE id = :a', [':a' => $id]);

// ================================================================ editorial teams
$section('Editorial teams');
$active = (int) Database::scalar("SELECT COUNT(*) FROM editorial_teams WHERE status = 'active'");
$check(count(EditorialTeams::all(true)) === $active && $active > 0, "all $active active teams load from the database (migrated from the desk accounts)");
$page = $http('GET', '/admin/editorial-teams.php', null, [], $adminJar);
preg_match('/name="_csrf" value="([^"]+)"/', $page['body'], $m);
$tok = $m[1] ?? '';
$post = static fn (array $f) => $http('POST', '/admin/editorial-teams.php', http_build_query(['_csrf' => $tok] + $f), [], $adminJar);
$r = $post(['action' => 'save', 'id' => '0', 'name' => "Alpha Desk $sx", 'description' => 'Test team', 'status' => 'active', 'members' => [$R1['id']]]);
$alpha = (int) Database::scalar('SELECT id FROM editorial_teams WHERE name = :n', [':n' => "Alpha Desk $sx"]);
if ($alpha) { $made['teams'][] = $alpha; }
$check($r['code'] === 302 && $alpha > 0 && EditorialTeams::members($alpha) === [(int) $R1['id']], 'create a team with a member through the management page');
$post(['action' => 'save', 'id' => '0', 'name' => "Beta Desk $sx", 'status' => 'active', 'members' => []]);
$beta = (int) Database::scalar('SELECT id FROM editorial_teams WHERE name = :n', [':n' => "Beta Desk $sx"]);
$post(['action' => 'save', 'id' => '0', 'name' => "Gamma Desk $sx", 'status' => 'active']);
$gamma = (int) Database::scalar('SELECT id FROM editorial_teams WHERE name = :n', [':n' => "Gamma Desk $sx"]);
array_push($made['teams'], $beta, $gamma);
$dup = $post(['action' => 'save', 'id' => '0', 'name' => "Alpha Desk $sx", 'status' => 'active']);
$check($dup['code'] === 200 && str_contains($dup['body'], 'already called'), 'a second team with the same name is refused');
$check(str_contains($post(['action' => 'save', 'id' => '0', 'name' => '   '])['body'], 'Give the team a name'), 'an empty name is refused');
$check(str_contains($post(['action' => 'save', 'id' => '0', 'name' => "Delta $sx", 'members' => ['999999999']])['body'], 'not a staff account'), 'a member that is not a staff account is refused');
$post(['action' => 'save', 'id' => (string) $beta, 'name' => "Beta Desk renamed $sx", 'status' => 'active', 'members' => [$R2['id']]]);
$check((string) EditorialTeams::find($beta)['name'] === "Beta Desk renamed $sx" && EditorialTeams::members($beta) === [(int) $R2['id']], 'edit a team: new name and members');
$noTok = $http('POST', '/admin/editorial-teams.php', http_build_query(['action' => 'deactivate', 'id' => $gamma]), [], $adminJar);
$check($noTok['code'] >= 400 && EditorialTeams::find($gamma)['status'] === 'active', 'a change without the CSRF token is refused');

// the live blog form lists teams (not user accounts)
$form = $http('GET', '/admin/article-edit.php?type=live_blog', null, [], $adminJar)['body'];
preg_match('#<select id="lv-team"[^>]*>(.*?)</select>#s', $form, $sel);
$opts = preg_match_all('#<option value="(\d+)"#', $sel[1] ?? '', $mm) ? array_map('intval', $mm[1]) : [];
sort($opts);
$wantIds = array_column(EditorialTeams::all(true), 'id');
sort($wantIds);
$check($opts === $wantIds && str_contains($form, 'data-multiselect') && !str_contains($sel[1] ?? '', 'Design QA'), 'the Editorial teams field lists every active team from the database, and no user accounts (' . count($opts) . ' options)');

// save, edit, several, duplicates, missing, inactive
$lb = $mkLive("Team test $sx");
[$ids, $err] = EditorialTeams::setForBlog($lb, [(string) $alpha, (string) $beta]);
$check($err === [] && array_column(EditorialTeams::forBlog($lb), 'id') === [$alpha, $beta], 'several teams are saved, in order');
EditorialTeams::setForBlog($lb, [(string) $beta, (string) $beta, (string) $alpha]);
$check(array_column(EditorialTeams::forBlog($lb), 'id') === [$beta, $alpha], 'duplicates are dropped; the order follows the selection');
[, $err] = EditorialTeams::setForBlog($lb, [(string) $alpha, '999999999']);
$check($err !== [] && array_column(EditorialTeams::forBlog($lb), 'id') === [$beta, $alpha], 'a team that does not exist is refused and nothing changes', $err[0] ?? '');
EditorialTeams::setStatus($gamma, 'inactive');
[, $err] = EditorialTeams::setForBlog($lb, [(string) $alpha, (string) $gamma]);
$check($err !== [] && str_contains($err[0], 'inactive'), 'an inactive team cannot be added', $err[0] ?? '');
EditorialTeams::setStatus($gamma, 'active');
EditorialTeams::setForBlog($lb, [(string) $alpha, (string) $gamma]);
EditorialTeams::setStatus($gamma, 'inactive');
[, $err] = EditorialTeams::setForBlog($lb, [(string) $alpha, (string) $gamma]);
$check($err === [] && in_array($gamma, array_column(EditorialTeams::forBlog($lb), 'id'), true), 'a team deactivated later stays on the live blogs that have it');
$ed = $http('GET', '/admin/article-edit.php?id=' . $lb, null, [], $adminJar)['body'];
$check(preg_match('#<option value="' . $alpha . '" selected>#', $ed) === 1 && preg_match('#<option value="' . $gamma . '" selected data-inactive="1">[^<]*\(inactive\)#', $ed) === 1 && preg_match('#<option value="' . $beta . '"(?! selected)#', $ed) === 1,
    'editing shows the saved teams selected, the inactive one marked');
// through the real editor form
preg_match('/name="_csrf" value="([^"]+)"/', $ed, $tm);
preg_match('/name="orig_live" value="([^"]*)"/', $ed, $ol);
$a = Articles::adminFind($lb);
$editorPost = ['_csrf' => $tm[1] ?? '', 'wf_action' => 'save', 'title' => $a['title'], 'content' => $a['content'], 'category_id' => $cat, 'categories' => [$cat], 'author_id' => $me, 'slug' => $a['slug'],
    'subtitle' => $a['subtitle'], 'type' => 'live_blog', 'orig_live' => $ol[1] ?? '', 'live' => ['state' => 'live', 'title' => 'Live: test', 'default_order' => 'newest', 'teams' => ['', (string) $beta, (string) $gamma]]];
$http('POST', '/admin/article-edit.php?id=' . $lb, http_build_query($editorPost), [], $adminJar);
$check(array_column(EditorialTeams::forBlog($lb), 'id') === [$beta, $gamma], 'saving the live blog form stores the chosen teams', json_encode(array_column(EditorialTeams::forBlog($lb), 'id')));
$editorPost['live']['teams'] = [''];
$ed2 = $http('GET', '/admin/article-edit.php?id=' . $lb, null, [], $adminJar)['body'];
preg_match('/name="orig_live" value="([^"]*)"/', $ed2, $ol2);
preg_match('/name="_csrf" value="([^"]+)"/', $ed2, $tm2);
$editorPost['orig_live'] = $ol2[1] ?? '';
$editorPost['_csrf'] = $tm2[1] ?? '';
$http('POST', '/admin/article-edit.php?id=' . $lb, http_build_query($editorPost), [], $adminJar);
$check(EditorialTeams::forBlog($lb) === [] && (string) LiveBlogs::meta($lb)['team'] === '', 'removing every team saves an empty selection; the legacy column is untouched');

// permissions: team members write, others are refused
EditorialTeams::setForBlog($lb, [(string) $alpha]);
$j1 = $tmp . '/r1';
$j2 = $tmp . '/r2';
$t1 = $login($R1['username'], 'Live-Test-Pass-1!', $j1);
$t2 = $login($R2['username'], 'Live-Test-Pass-1!', $j2);
$check($http('GET', '/admin/live-updates.php?id=' . $lb, null, [], $j1)['code'] === 200, 'a member of the live blog\'s team opens its updates');
$check($http('GET', '/admin/live-updates.php?id=' . $lb, null, [], $j2)['code'] === 403, 'a reporter on another team gets 403');
$api = static fn (string $jar, string $t, array $d) => $http('POST', '/admin/live-api.php', json_encode($d), ['Content-Type: application/json', 'X-CSRF: ' . $t], $jar);
$r = $api($j2, $t2, ['action' => 'save', 'article_id' => $lb, 'op' => 'draft', 'heading' => 'Not allowed', 'body' => 'x', 'type' => 'update']);
$check($r['code'] === 403 && (int) Database::scalar("SELECT COUNT(*) FROM live_updates WHERE article_id = :a AND heading = 'Not allowed'", [':a' => $lb]) === 0, 'and cannot add an update through the API (403)');
$r = $api($j1, $t1, ['action' => 'save', 'article_id' => $lb, 'op' => 'draft', 'heading' => 'Team member draft', 'body' => 'x', 'type' => 'update']);
$check($r['code'] === 200 && (int) Database::scalar("SELECT COUNT(*) FROM live_updates WHERE article_id = :a AND heading = 'Team member draft'", [':a' => $lb]) === 1, 'the team member saves an update');
$listR2 = $http('GET', '/admin/live-blogs.php?q=' . urlencode("Team test $sx"), null, [], $j2)['body'];
$listR1 = $http('GET', '/admin/live-blogs.php?q=' . urlencode("Team test $sx"), null, [], $j1)['body'];
$check(!str_contains($listR2, '<strong>Team test ' . $sx . '</strong>') && str_contains($listR1, '<strong>Team test ' . $sx . '</strong>'), 'the list shows the live blog to the team member, not to the other reporter');
$check($http('GET', '/admin/live-updates.php', null, [], $j2)['body'] !== '' && !str_contains($http('GET', '/admin/live-updates.php', null, [], $j2)['body'], "Team test $sx"), '…nor in the “choose a live blog” list');
$check($http('GET', '/admin/editorial-teams.php', null, [], $j1)['code'] === 403, 'reporters cannot manage teams');
$r = $post(['action' => 'deactivate', 'id' => (string) $alpha]);
$check(EditorialTeams::find($alpha)['status'] === 'inactive' && EditorialTeams::forBlog($lb) !== [], 'deactivate a team from the management page (it stays on its live blogs)');
$post(['action' => 'activate', 'id' => (string) $alpha]);

// ================================================================ admin list: pagination, search, filters, sorting
$section('Admin list: pagination, search, filters, sorting');
$tag = "Pg$sx";
$states = ['live', 'paused', 'upcoming', 'ended'];
for ($i = 1; $i <= 105; $i++) {
    $id = $mkLive(sprintf('%s item %03d', $tag, $i), $i <= 100 ? 'published' : 'draft', $states[$i % 4]);
}
Database::execute("UPDATE articles SET created_at = '2025-01-15 10:00:00' WHERE title LIKE :t AND title LIKE '%item 00%'", [':t' => $tag . '%']);   // items 001-009
$list = static function (array $q) use ($http, $adminJar): array {
    $b = $http('GET', '/admin/live-blogs.php?' . http_build_query($q), null, [], $adminJar)['body'];
    preg_match_all('#<td class="wrap cell-main"><a href="live-updates\.php\?id=\d+"><strong>([^<]+)</strong>#', $b, $m);
    preg_match('#<p class="pg-summary"[^>]*>(.*?)</p>#s', $b, $sm);
    return ['titles' => array_map('html_entity_decode', $m[1]), 'summary' => strip_tags(html_entity_decode($sm[1] ?? '')), 'body' => $b];
};
$r = $list(['q' => 'no-such-live-blog-' . $sx]);
$check($r['titles'] === [] && str_contains($r['body'], 'No live blogs match these filters') && $r['summary'] === '', '0 records: the empty state, no pager');
$r = $list(['q' => "$tag item 042"]);
$check(count($r['titles']) === 1 && str_contains($r['summary'], 'Showing 1–1 of 1'), '1 record');
$r = $list(['q' => $tag, 'status' => 'live', 'per_page' => 10]);
$check(count($r['titles']) === 10 && str_contains($r['summary'], 'of 25 live blogs') && str_contains($r['summary'], 'page 1 of 3'), '10 per page with a status filter: 25 live, 3 pages', $r['summary']);
$r = $list(['q' => $tag]);
$check(count($r['titles']) === 20 && str_contains($r['summary'], 'Showing 1–20 of 105') && str_contains($r['summary'], 'page 1 of 6'), '105 records: 20 per page by default, 6 pages', $r['summary']);
$r6 = $list(['q' => $tag, 'page' => 6]);
$check(count($r6['titles']) === 5 && str_contains($r6['summary'], 'Showing 101–105 of 105'), 'the last page has the last 5');
foreach ([['999', 'beyond the last page shows the last page'], ['abc', 'a page that is not a number shows page 1'], ['-3', 'a negative page shows page 1'], ['0', 'page 0 shows page 1']] as [$p, $what]) {
    $x = $list(['q' => $tag, 'page' => $p]);
    $check(str_contains($x['summary'], $p === '999' ? 'Showing 101–105' : 'Showing 1–20'), $what, $x['summary']);
}
$check(count($list(['q' => $tag, 'per_page' => 100])['titles']) === 100 && count($list(['q' => $tag, 'per_page' => 50])['titles']) === 50, 'page sizes 50 and 100');
$check(count($list(['q' => $tag, 'per_page' => 7])['titles']) === 20 && count($list(['q' => $tag, 'per_page' => 'x;DROP'])['titles']) === 20, 'a page size that is not offered falls back to 20');
$p2 = $list(['q' => $tag, 'status' => 'completed', 'sort' => 'title', 'dir' => 'asc', 'page' => 2, 'per_page' => 10]);
$all = Database::select("SELECT a.title FROM articles a LEFT JOIN live_blogs l ON l.article_id = a.id WHERE a.title LIKE :t AND a.status <> 'trash' AND (" . LiveBlogs::LIST_STATUS_SQL . ") = 'completed' ORDER BY a.title ASC, a.id DESC", [':t' => $tag . '%']);
$check($p2['titles'] === array_slice(array_column($all, 'title'), 10, 10), 'sorting by title (A–Z) continues on page 2 with the filter', count($all) . ' completed');
preg_match_all('#href="(live-blogs\.php\?[^"]+page=3[^"]*)"#', $p2['body'], $links);
$l3 = html_entity_decode($links[1][0] ?? '');
$check($l3 !== '' && str_contains($l3, 'q=' . urlencode($tag)) && str_contains($l3, 'status=completed') && str_contains($l3, 'sort=title') && str_contains($l3, 'dir=asc') && str_contains($l3, 'per_page=10'), 'page links keep the search, filter, sort and page size', $l3);
$desc = $list(['q' => $tag, 'sort' => 'title', 'dir' => 'desc']);
$check($desc['titles'][0] === "$tag item 105" || $desc['titles'][0] === "$tag item 100", 'sorting Z–A', $desc['titles'][0] ?? '');
$check($list(['q' => $tag, 'status' => 'draft'])['titles'] !== [] && count($list(['q' => $tag, 'status' => 'draft'])['titles']) === 5, 'the Draft filter: the 5 unpublished live blogs');
$d = $list(['q' => $tag, 'from' => '2025-01-01', 'to' => '2025-01-31']);
$check(count($d['titles']) === 9, 'Created from / to: the 9 live blogs created in January 2025', $d['summary']);
$byId = $list(['q' => (string) $lb]);
$check(in_array("Team test $sx", $byId['titles'], true), 'search by live blog ID');
foreach (['updates', 'last', 'created', 'author', 'status'] as $sort) {
    $x = $list(['q' => $tag, 'sort' => $sort, 'dir' => 'asc']);
    $check(count($x['titles']) === 20, "sort by $sort");
}
$check(count($list(['q' => $tag, 'sort' => 'a.id;DROP TABLE articles'])['titles']) === 20 && (int) Database::scalar('SELECT COUNT(*) FROM articles') > 0, 'an unknown sort column is ignored (allowlist)');

// ================================================================ public routes
$section('Public routes: /live/ and /live/{slug}');
$pub = $mkLive("Public live $sx", 'published', 'live');
$draft = $mkLive("Draft live $sx", 'draft', 'live');
$normal = (string) Database::scalar("SELECT slug FROM articles WHERE type = 'article' AND status = 'published' AND published_at <= NOW() ORDER BY id LIMIT 1");
$u = $http('GET', '/live/' . $slug($pub));
$check($u['code'] === 200 && str_contains($u['body'], "Public live $sx"), '/live/{slug} answers 200');
$check(str_contains($u['body'], '<link rel="canonical" href="' . App\Seo::canonical(live_url($slug($pub))) . '"'), 'canonical URL is /live/{slug}');
$check(str_contains($u['body'], 'property="og:url" content="' . App\Seo::canonical(live_url($slug($pub))) . '"') && str_contains($u['body'], 'LiveBlogPosting'), 'Open Graph URL and LiveBlogPosting structured data');
$check(preg_match('#"@type":"BreadcrumbList".*?"name":"' . preg_quote(LiveBlogs::settings()['index_title'], '#') . '"#s', $u['body']) === 1, 'breadcrumbs: Home › Live Updates › headline');
$check($http('GET', '/live/' . $slug($pub))['code'] === 200, 'refreshing the page (a second request) answers the same');
$old = $http('GET', '/article/' . $slug($pub) . '?order=oldest');
$check($old['code'] === 301 && $old['loc'] === live_url($slug($pub)) . '?order=oldest', 'the old /article/ address of a live blog redirects to /live/ (query kept)', $old['code'] . ' ' . $old['loc']);
$check($http('GET', '/live/' . $normal)['code'] === 404, '/live/{slug} of an ordinary article answers 404 (never resolved)');
$check($http('GET', '/article/' . $normal)['code'] === 200, 'ordinary articles stay at /article/{slug}');
$check($http('GET', '/live/no-such-live-blog-' . $sx)['code'] === 404 && $http('GET', '/live/bad..slug')['code'] === 404 && $http('GET', '/live/%3Cscript%3E')['code'] === 404, 'unknown or invalid slugs answer 404');
$check($http('GET', '/live/' . $slug($draft))['code'] === 404, 'a draft live blog is not public (404)');
$check($http('GET', '/live/' . $slug($draft) . '?preview=1', null, [], $adminJar)['code'] === 200, '…but an editor can preview it');
$check($http('GET', '/live')['code'] === 301 && $http('GET', '/live/' . $slug($pub) . '/')['code'] === 301, '/live and a trailing slash redirect to the one address');
$check(str_contains(App\Seo::canonical(article_url($slug($pub))), '/live/') && str_contains(article_url($normal), '/article/'), 'links everywhere follow the type (article_url)');

// landing page
$ix = $http('GET', '/live/');
$check($ix['code'] === 200 && str_contains($ix['body'], '<h1>' . e(LiveBlogs::settings()['index_title']) . '</h1>') && str_contains($ix['body'], 'Currently live') && str_contains($ix['body'], 'All live blogs'), '/live/ answers 200 with Live Updates, Currently live and All live blogs');
$check(str_contains($ix['body'], "Public live $sx") && !str_contains($ix['body'], "Draft live $sx") && !str_contains($ix['body'], "$tag item 101"), 'public live blogs are listed, drafts never');
$counts = LiveBlogs::publicCounts();
$check($counts['all'] === LiveBlogs::publicCount() && LiveBlogs::publicCount() >= 101, 'the landing page counts every eligible live blog (' . $counts['all'] . '), not only the live ones');
$sch = $http('GET', '/live/?status=scheduled&q=' . urlencode($tag));
preg_match_all('#<article class="lv-card lv-([a-z]+)"#', $sch['body'], $st);
$check($st[1] !== [] && array_unique($st[1]) === ['upcoming'] && str_contains($sch['body'], 'Starts'), 'status filter Scheduled: only upcoming coverage, with its start time');
$done = $http('GET', '/live/?status=completed&q=' . urlencode($tag));
$check(str_contains($done['body'], 'Read all updates') && str_contains($done['body'], 'Completed'), 'completed coverage: Completed badge and “Read all updates”');
$p1 = $http('GET', '/live/?q=' . urlencode($tag));
$p2 = $http('GET', '/live/?q=' . urlencode($tag) . '&page=2');
preg_match_all('#data-key="(\d+)"#', $p1['body'], $k1);
preg_match_all('#data-key="(\d+)"#', $p2['body'], $k2);
$check($p2['code'] === 200 && $k1[1] !== [] && array_intersect($k1[1], $k2[1]) === [], 'numbered pages on /live/ with a search (no card twice)');
$check($http('GET', '/live/?page=999')['code'] === 404 && $http('GET', '/live/?page=1')['code'] === 301, 'a page beyond the last answers 404; page=1 redirects to /live/');
$ttl = $http('GET', '/live/?sort=title&q=' . urlencode($tag));
preg_match_all('#<h3 class="lv-title"><a href="[^"]+">([^<]+)</a>#', $ttl['body'], $tt);
$sorted = $tt[1];
sort($sorted, SORT_NATURAL | SORT_FLAG_CASE);
$check($tt[1] !== [] && $tt[1] === $sorted, 'sorting by title on /live/');
$check(str_contains($http('GET', '/live/?q=zzzz-nothing-' . $sx)['body'], 'No live blogs match'), 'an empty result shows the empty state');
// sitemap
App\SitemapStore::dirtyAll();
$post = '';
foreach (App\Sitemap::plan() as $f) { if ($f['section'] === 'post') { $post .= $http('GET', '/' . $f['name'])['body']; } }
$pages = $http('GET', '/page-sitemap.xml')['body'];
$check(str_contains($post, '<loc>' . App\Seo::canonical(live_url($slug($pub))) . '</loc>') && !str_contains($post, '/article/' . $slug($pub) . '<'), 'the sitemap lists the live blog at /live/{slug}, not /article/');
$check(!str_contains($post, $slug($draft)) && str_contains($pages, '<loc>' . App\Seo::canonical(live_url()) . '</loc>'), 'drafts are not in the sitemap; /live/ is in the page sitemap');

// ================================================================ updates
$section('Live updates: create, edit, publish, draft, scheduled, delete, completed');
$res = LiveBlogs::saveUpdate($pub, 0, ['type' => 'update', 'heading' => "First update $sx", 'body' => '<p>Polling stations open.</p>', 'is_important' => 0], 'publish', $me, true);
$up1 = (int) ($res['id'] ?? 0);
$before = (string) Database::scalar('SELECT modified_at FROM articles WHERE id = :a', [':a' => $pub]);
$check($res['ok'] && str_contains($http('GET', '/live/' . $slug($pub))['body'], "First update $sx"), 'a published update appears on the public page');
$res2 = LiveBlogs::saveUpdate($pub, 0, ['type' => 'update', 'heading' => "Draft update $sx", 'body' => '<p>Not yet.</p>'], 'draft', $me, true);
$feed = $http('GET', '/live-feed.php?id=' . $pub . '&rev=0');
$check($res2['ok'] && !str_contains($http('GET', '/live/' . $slug($pub))['body'], "Draft update $sx") && !str_contains($feed['body'], "Draft update $sx"), 'a draft update is not on the page or in the live feed');
$res3 = LiveBlogs::saveUpdate($pub, 0, ['type' => 'update', 'heading' => "Important update $sx", 'body' => '<p>Big news.</p>', 'is_important' => 1], 'publish', $me, true);
$check($res3['ok'] && preg_match('#class="lb-up[^"]*is-important[^"]*"[^>]*>.*?Important update ' . $sx . '#s', $http('GET', '/live/' . $slug($pub))['body']) === 1, 'an important update is marked');
$res4 = LiveBlogs::saveUpdate($pub, $up1, ['type' => 'update', 'heading' => "First update edited $sx", 'body' => '<p>Polling stations open at 7.</p>'], 'publish', $me, true);
$pg = $http('GET', '/live/' . $slug($pub))['body'];
$check($res4['ok'] && str_contains($pg, "First update edited $sx") && !str_contains($pg, ">First update $sx<"), 'an edited update shows its new text');
$check(strpos($pg, "Important update $sx") < strpos($pg, "First update edited $sx"), 'newest first by default');
$check(LiveBlogs::countPublished($pub) === 2 && (string) Database::scalar('SELECT modified_at FROM articles WHERE id = :a', [':a' => $pub]) >= $before, 'the published count and the live blog\'s last update follow');
$sched = LiveBlogs::saveUpdate($pub, 0, ['type' => 'update', 'heading' => "Scheduled update $sx", 'body' => '<p>Later.</p>', 'scheduled_for' => date('Y-m-d\TH:i', time() + 3600)], 'schedule', $me, true);
$check($sched['ok'] && $sched['status'] === 'scheduled' && !str_contains($http('GET', '/live/' . $slug($pub))['body'], "Scheduled update $sx"), 'a scheduled update is hidden until its time');
Database::execute('UPDATE live_updates SET scheduled_for = NOW() - INTERVAL 1 MINUTE WHERE id = :i', [':i' => (int) $sched['id']]);
LiveBlogs::publishDue();
$check(str_contains($http('GET', '/live/' . $slug($pub))['body'], "Scheduled update $sx"), 'at its time it is published (cron / any request)');
LiveBlogs::act((int) $res3['id'], 'delete', $me, true);
$check(!str_contains($http('GET', '/live/' . $slug($pub))['body'], "Important update $sx") && LiveBlogs::countPublished($pub) === 2, 'a deleted update disappears from the page');
LiveBlogs::setState($pub, 'ended', $me);
$m = LiveBlogs::meta($pub);
$pg = $http('GET', '/live/' . $slug($pub))['body'];
$check($m['state'] === 'ended' && !empty($m['coverage_end']) && str_contains($pg, "First update edited $sx") && str_contains($pg, "Scheduled update $sx"), 'completed coverage records its end time and keeps every update');
$check(str_contains($pg, 'Coverage ended') || str_contains($pg, 'Ended'), 'the page says coverage has ended');

// ================================================================ scheduling
$section('Scheduling');
$soon = $mkLive("Starts soon $sx", 'published', 'upcoming', ['start' => date('Y-m-d\TH:i', time() - 60)]);
$later = $mkLive("Starts later $sx", 'published', 'upcoming', ['start' => date('Y-m-d\TH:i', time() + 86400)]);
$draftDue = $mkLive("Draft due $sx", 'draft', 'upcoming', ['start' => date('Y-m-d\TH:i', time() - 60)]);
Settings::set('live_auto_start', '0');
Settings::flush();
LiveBlogs::startDue();
$check(LiveBlogs::meta($soon)['state'] === 'upcoming', 'with automatic start off, scheduled coverage waits for an editor');
Settings::set('live_auto_start', '1');
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(APP_ROOT . '/tools/cron.php') . ' 2>&1', $co, $cc);
$check(LiveBlogs::meta($soon)['state'] === 'live' && LiveBlogs::meta($later)['state'] === 'upcoming' && LiveBlogs::meta($draftDue)['state'] === 'upcoming', 'cron (nobody signed in): due coverage goes live; future coverage and drafts do not', 'cron exit ' . $cc);
$check(empty(LiveBlogs::meta($soon)['coverage_end']), 'an expected end time never ends coverage by itself');

// ================================================================ settings
$section('Settings');
$sp = $http('GET', '/admin/live-blogs.php?tab=settings', null, [], $adminJar)['body'];
preg_match('/name="_csrf" value="([^"]+)"/', $sp, $sm);
$good = ['_csrf' => $sm[1] ?? '', 'refresh' => '45', 'page_size' => '25', 'schema_max' => '40', 'index_per_page' => '18', 'default_order' => 'oldest', 'completed_order' => 'oldest', 'time_display' => 'reader',
    'badge_style' => 'brand', 'completed_display' => 'show', 'polling' => '1', 'show_author' => '1', 'auto_start' => '1', 'badge_default' => '1', 'index_title' => "Live coverage $sx", 'index_description' => 'All live coverage.'];
$bad = $http('POST', '/admin/live-blogs.php?tab=settings', http_build_query(['refresh' => '5', 'index_title' => ''] + $good), [], $adminJar);
$check($bad['code'] === 200 && str_contains($bad['body'], 'from 10 to 600') && str_contains($bad['body'], 'needs 1 to 70') && LiveBlogs::settings()['refresh'] !== 5, 'invalid settings are refused with messages; nothing is saved');
$ok = $http('POST', '/admin/live-blogs.php?tab=settings', http_build_query($good), [], $adminJar);
Settings::flush();                                        // saved by the web server: re-read
$s = LiveBlogs::settings();
$check($ok['code'] === 302 && $s['refresh'] === 45 && $s['index_per_page'] === 18 && $s['time_display'] === 'reader' && $s['badge_style'] === 'brand' && $s['index_title'] === "Live coverage $sx", 'valid settings are saved');
$check(str_contains($http('GET', '/live/')['body'], "Live coverage $sx") && str_contains($http('GET', '/live/' . $slug($pub))['body'], 'data-tz=""'), 'the landing page title and the reader time zone are used');
$newLb = LiveBlogs::meta(0);
$check($newLb['default_order'] === 'oldest' && (int) $newLb['show_badge'] === 1, 'new live blogs start with the default order and badge setting');

// ---------------------------------------------------------------- clean up
foreach ($savedSettings as $k => $v) { $v === null ? Database::execute('DELETE FROM settings WHERE setting_key = :k', [':k' => $k]) : Settings::set($k, (string) $v); }
foreach ($made['articles'] as $id) { Database::execute('DELETE FROM live_updates WHERE article_id = :a', [':a' => $id]); if (Database::scalar('SELECT id FROM articles WHERE id = :a', [':a' => $id])) { Articles::delete($id); } }
Database::execute("DELETE FROM gone_urls WHERE path LIKE :p", [':p' => '%' . $sx . '%']);
foreach (array_filter($made['teams']) as $id) { Database::execute('DELETE FROM editorial_teams WHERE id = :i', [':i' => $id]); }
Database::execute('DELETE FROM editorial_teams WHERE name LIKE :n', [':n' => '%' . $sx]);
foreach ($made['users'] as $id) { Database::execute('DELETE FROM article_authors WHERE user_id = :u', [':u' => $id]); Database::execute('DELETE FROM users WHERE id = :u', [':u' => $id]); }
array_map('unlink', glob($tmp . '/*') ?: []);
@rmdir($tmp);
App\SitemapStore::dirtyAll();
Database::execute('DELETE FROM login_attempts');
echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
