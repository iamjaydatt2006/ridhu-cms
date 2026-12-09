<?php

declare(strict_types=1);

use App\Database;

/**
 * HTTP half of tools/reliability-test.php (included by it with $base, $o, $check, $section, $pass, $fail in scope).
 * Needs a running copy of the site and an administrator account.
 */
$adminUser = (string) ($o['admin'] ?? 'admin');
$adminPass = (string) ($o['pass'] ?? '');
if ($adminPass === '') { fwrite(STDERR, "--pass is required with --base\n"); exit(2); }

/** One request. @return array{code:int,headers:string,body:string,time:float} */
$http = static function (string $method, string $url, array $opt = []): array {
    $ch = curl_init($url);
    $h = $opt['headers'] ?? [];
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30,
        CURLOPT_USERAGENT => $opt['ua'] ?? 'Mozilla/5.0 (X11; Linux) ReliabilityTest', CURLOPT_HTTPHEADER => $h]
        + (strtoupper($method) === 'HEAD' ? [CURLOPT_NOBODY => true] : [CURLOPT_CUSTOMREQUEST => $method]));
    if (isset($opt['jar'])) { curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $opt['jar'], CURLOPT_COOKIEFILE => $opt['jar']]); }
    if (isset($opt['post'])) { curl_setopt($ch, CURLOPT_POSTFIELDS, $opt['post']); }
    $raw = (string) curl_exec($ch);
    $hs = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $r = ['code' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), 'headers' => substr($raw, 0, $hs), 'body' => substr($raw, $hs), 'time' => (float) curl_getinfo($ch, CURLINFO_TOTAL_TIME)];
    curl_close($ch);
    return $r;
};
/** Many requests at once. @param list<array{0:string,1:string,2?:array}> $reqs @return list<array{code:int,headers:string,body:string,time:float}> */
$multi = static function (array $reqs): array {
    $mh = curl_multi_init(); $hs = [];
    foreach ($reqs as $i => $r) {
        $ch = curl_init($r[1]); $opt = $r[2] ?? [];
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 40,
            CURLOPT_USERAGENT => $opt['ua'] ?? 'Mozilla/5.0 (X11; Linux) ReliabilityTest', CURLOPT_HTTPHEADER => $opt['headers'] ?? []]
            + (strtoupper((string) $r[0]) === 'HEAD' ? [CURLOPT_NOBODY => true] : [CURLOPT_CUSTOMREQUEST => $r[0]]));
        if (isset($opt['jar'])) { curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $opt['jar'], CURLOPT_COOKIEFILE => $opt['jar']]); }
        if (isset($opt['post'])) { curl_setopt($ch, CURLOPT_POSTFIELDS, $opt['post']); }
        curl_multi_add_handle($mh, $ch); $hs[$i] = $ch;
    }
    do { curl_multi_exec($mh, $run); if ($run) { curl_multi_select($mh, 0.2); } } while ($run > 0);
    $out = [];
    foreach ($hs as $i => $ch) {
        $raw = (string) curl_multi_getcontent($ch); $hl = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $out[$i] = ['code' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), 'headers' => substr($raw, 0, $hl), 'body' => substr($raw, $hl), 'time' => (float) curl_getinfo($ch, CURLINFO_TOTAL_TIME)];
        curl_multi_remove_handle($mh, $ch); curl_close($ch);
    }
    curl_multi_close($mh);
    return $out;
};
$allOk = static fn (array $rs, int $code = 200): bool => count(array_filter($rs, static fn ($r) => $r['code'] !== $code)) === 0;
$slug = (string) Database::scalar("SELECT slug FROM articles WHERE status = 'published' ORDER BY id LIMIT 1");
$catSlug = (string) Database::scalar('SELECT slug FROM categories ORDER BY id LIMIT 1');
$ipClear = static function (): void { Database::execute('DELETE FROM login_attempts'); };
$ipClear();
$msg = static function (string $html): string { return preg_match('#id="signin-error"[^>]*>.*?<p>(.*?)</p>#s', $html, $m) ? html_entity_decode(strip_tags($m[1])) : ''; };
$csrfOf = static function (string $html): string { return preg_match('#name="_csrf" value="([a-f0-9]+)"#', $html, $m) ? $m[1] : ''; };
$login = static function (string $jar, string $user, string $pw) use ($http, $csrfOf, $base): array {
    $page = $http('GET', $base . '/admin/login.php', ['jar' => $jar]);
    return $http('POST', $base . '/admin/login.php', ['jar' => $jar, 'post' => http_build_query(['_csrf' => $csrfOf($page['body']), 'identifier' => $user, 'password' => $pw])]);
};

$section('HTTP: public pages under repeated and concurrent requests');
$times = []; $bad = 0;
for ($i = 0; $i < 60; $i++) { $r = $http('GET', $base . '/'); $times[] = $r['time']; $bad += $r['code'] === 200 ? 0 : 1; }
$check($bad === 0, '60 repeated homepage requests: all 200', "$bad failed");
$check(max($times) < 3.0, 'none of them was slow', 'max ' . round(max($times), 2) . ' s');
$r = $http('GET', $base . '/article/' . $slug);
$check($r['code'] === 200 && $http('GET', $base . '/article/' . $slug)['code'] === 200, 'repeated article requests: 200');
$reqs = [];
for ($i = 0; $i < 48; $i++) { $reqs[] = ['GET', $base . [ '/', '/article/' . $slug, '/category/' . $catSlug, '/search?q=story'][$i % 4]]; }
$rs = $multi($reqs);
$check($allOk($rs), '48 concurrent public requests (home, article, category, search): all 200', implode(',', array_unique(array_column($rs, 'code'))));
$rs = $multi(array_fill(0, 24, ['GET', $base . '/sitemap.xml']));
$check($allOk($rs), '24 concurrent sitemap requests: all 200');
$rs = $multi(array_fill(0, 16, ['GET', $base . '/feed.php']));
$check($allOk($rs), '16 concurrent feed requests: all 200');
$r = $http('GET', $base . '/', ['ua' => 'Mozilla/5.0 (compatible; Googlebot/2.1)']);
$check(!preg_match('/^Set-Cookie:/mi', $r['headers']), 'a search-engine robot gets no session cookie (no session file per robot request)');
$r = $http('GET', $base . '/');
$check(preg_match('/^Set-Cookie: topsid=/mi', $r['headers']) === 1, 'a browser still gets its session');
$r = $http('GET', $base . '/', ['headers' => ['X-Request-Id: abcdef1234567890']]);
$check(preg_match('/^X-Request-Id: abcdef1234567890/mi', $r['headers']) === 1, 'the request id is returned (and an incoming one is kept)');
$r = $http('GET', $base . '/no-such-page-' . bin2hex(random_bytes(3)));
$check($r['code'] === 404, 'an unknown page answers 404, not 500');

$section('HTTP: sign-in outcomes');
$jar = sys_get_temp_dir() . '/rt-jar-' . getmypid() . '-a';
@unlink($jar);
$r = $login($jar, $adminUser, 'wrong-password-1');
$check($r['code'] === 200 && str_contains($msg($r['body']), 'incorrect'), 'wrong password: "incorrect" message');
$r = $http('POST', $base . '/admin/login.php', ['post' => http_build_query(['_csrf' => 'deadbeef', 'identifier' => $adminUser, 'password' => 'x'])]);
$check(str_contains($msg($r['body']), 'session expired') && !str_contains($msg($r['body']), 'incorrect'), 'no session cookie: "session expired" message, not "wrong password"');
$r = $http('POST', $base . '/admin/login.php', ['jar' => $jar, 'post' => http_build_query(['_csrf' => 'deadbeef', 'identifier' => $adminUser, 'password' => 'x'])]);
$check(str_contains($msg($r['body']), 'form expired'), 'stale form token: "form expired" message');
$ipClear();
$r = $login($jar, $adminUser, $adminPass);
$check($r['code'] === 302 && str_contains($r['headers'], 'index.php'), 'valid credentials sign in');
$cnt = (int) Database::scalar('SELECT COUNT(*) FROM login_attempts');
$check($cnt === 0, 'a successful sign-in leaves no failed-attempt counters behind');

$section('HTTP: concurrent admin requests and several tabs');
$pages = ['/admin/index.php', '/admin/articles.php', '/admin/media.php', '/admin/categories.php', '/admin/system.php', '/admin/reliability.php', '/admin/seo-audit.php', '/admin/settings.php'];
$reqs = [];
for ($i = 0; $i < 32; $i++) { $reqs[] = ['GET', $base . $pages[$i % count($pages)], ['jar' => $jar]]; }
$rs = $multi($reqs);
$check($allOk($rs), '32 concurrent admin requests in one session (8 pages x 4 tabs): all 200, none sent back to sign-in', implode(',', array_unique(array_column($rs, 'code'))));
$jar2 = sys_get_temp_dir() . '/rt-jar-' . getmypid() . '-b';
@unlink($jar2);
$r = $login($jar2, $adminUser, $adminPass);
$ra = $http('GET', $base . '/admin/index.php', ['jar' => $jar]);
$rb = $http('GET', $base . '/admin/index.php', ['jar' => $jar2]);
$check($r['code'] === 302 && $ra['code'] === 200 && $rb['code'] === 200, 'signing in again in another browser does not end the first session');
$rep = $http('GET', $base . '/admin/reliability.php', ['jar' => $jar]);
$check($rep['code'] === 200 && str_contains($rep['body'], 'Cron execution') && str_contains($rep['body'], 'Background jobs'), 'the Reliability page renders every component');
$r = $http('POST', $base . '/admin/reliability.php', ['jar' => $jar, 'post' => 'action=live']);
$check(in_array($r['code'], [419, 403], true), 'its actions need the CSRF token');

$section('HTTP: media upload while the site is busy');
$tok = preg_match('#name="admin-csrf" content="([a-f0-9]+)"#', $ra['body'], $m) ? $m[1] : '';
$png = sys_get_temp_dir() . '/rt-upload-' . getmypid() . '.png';
$im = imagecreatetruecolor(320, 200); imagefilledrectangle($im, 0, 0, 320, 200, imagecolorallocate($im, random_int(0, 255), random_int(0, 255), 200)); imagepng($im, $png); imagedestroy($im);
$reqs = [['POST', $base . '/admin/media-upload.php', ['jar' => $jar, 'headers' => ['X-CSRF: ' . $tok], 'post' => ['file' => new CURLFile($png, 'image/png', 'reliability-' . bin2hex(random_bytes(3)) . '.png'), 'alt' => 'test']]]];
for ($i = 0; $i < 12; $i++) { $reqs[] = ['GET', $base . ($i % 2 ? '/' : '/article/' . $slug)]; }
$rs = $multi($reqs);
$up = json_decode($rs[0]['body'], true);
$check($rs[0]['code'] === 200 && !empty($up['url']), 'the upload succeeds while 12 public requests run', $rs[0]['body']);
$check($allOk(array_slice($rs, 1)), 'and the public requests all succeed');
if (!empty($up['url'])) {
    $check($http('GET', $base . $up['url'])['code'] === 200, 'the uploaded file is served');
    // the test's own upload (and only it) is removed again: the library row and the files it created
    $row = Database::selectOne('SELECT id, url FROM media WHERE url = :u OR url = :u2', [':u' => $up['url'], ':u2' => ltrim((string) $up['url'], '/')]);
    if ($row !== null && str_starts_with((string) ($rs[0]['body'] ?? ''), '{')) {
        $stem = APP_ROOT . '/' . preg_replace('#\.[a-z0-9]+$#i', '', ltrim((string) parse_url((string) $row['url'], PHP_URL_PATH), '/'));
        foreach (glob($stem . '*') ?: [] as $f) {
            if (str_contains(basename($f), 'reliability-')) { @unlink($f); }        // converted copies and the fallback of this one upload
        }
        Database::execute('DELETE FROM media WHERE id = :i OR parent_id = :p', [':i' => $row['id'], ':p' => $row['id']]);
    }
}
@unlink($png);

$section('HTTP: sign-in throttling stays on');
$ipClear();
$jar3 = sys_get_temp_dir() . '/rt-jar-' . getmypid() . '-c'; @unlink($jar3);
for ($i = 0; $i < 6; $i++) { $login($jar3, $adminUser, 'nope' . $i); }
$r = $login($jar3, $adminUser, $adminPass);
$check($r['code'] === 429 && str_contains($msg($r['body']), 'Too many'), 'after six failures even the right password is refused for a while (429, own message)');
$check(preg_match('/^Retry-After: \d+/mi', $r['headers']) === 1, 'with a Retry-After');
$ipClear();
$r = $login($jar3, $adminUser, $adminPass);
$check($r['code'] === 302, 'and works again when the window is over');


$section('HTTP: probes, missing pages, redirects and the error log');
Database::execute('DELETE FROM error_log_entries');
App\Security\Probes::clear();
$jarP = sys_get_temp_dir() . '/rt-jar-' . getmypid() . '-p'; @unlink($jarP);
$r = $http('GET', $base . '/wp-admin/install.php?step=1', ['jar' => $jarP]);
$check(in_array($r['code'], [403, 404], true) && strlen($r['body']) < 50 && !preg_match('/^Set-Cookie:/mi', $r['headers']), 'a WordPress installer probe gets a short 404 with no session and no page', $r['code'] . ' ' . strlen($r['body']) . ' bytes');
$rs = $multi(array_map(static fn ($p) => ['GET', $base . $p], ['/wp-login.php', '/xmlrpc.php', '/.env', '/phpmyadmin/', '/backup.sql', '/wp-content/plugins/x/shell.php', '/.git/config', '/wp-admin/install.php', '/vendor/phpunit/phpunit/src/Util/PHP/eval-stdin.php', '/administrator/index.php']));
$check($allOk($rs, 404) || count(array_filter($rs, static fn ($x) => in_array($x['code'], [403, 404], true))) === count($rs), 'ten different probes at once: all 403/404, none a 500 or 200', implode(',', array_column($rs, 'code')));
$check((int) Database::scalar('SELECT COUNT(*) FROM error_log_entries') === 0, 'none of them created an error-log row or a database write');
$sum = App\Security\Probes::summary();
$check(($sum['families']['wordpress']['count'] ?? 0) >= 4 && ($sum['families']['dotfiles']['count'] ?? 0) >= 1, 'they are counted as security events, by kind');
$t0 = microtime(true);
$rs = $multi(array_fill(0, 40, ['GET', $base . '/wp-login.php']));
$check($allOk($rs, 404) && microtime(true) - $t0 < 6, '40 simultaneous probes are answered quickly without loading the application', round(microtime(true) - $t0, 2) . ' s');
$r = $http('GET', $base . '/.well-known/traffic-advice');
$r2 = $http('GET', $base . '/.well-known/assetlinks.json');
$check($r['code'] === 404 && $r2['code'] === 404 && (int) Database::scalar('SELECT COUNT(*) FROM error_log_entries') === 0, '/.well-known/traffic-advice and other unserved .well-known paths are a plain 404, not logged as errors');
$wk = APP_ROOT . '/.well-known'; $madeWk = !is_dir($wk);
if ($madeWk) { mkdir($wk, 0755); }
file_put_contents($wk . '/security.txt', "Contact: mailto:security@example.test\n");
$r = $http('GET', $base . '/.well-known/security.txt');
$check($r['code'] === 200 && str_contains($r['body'], 'Contact:'), 'a real .well-known file (security.txt, ACME challenges) is still served');
@unlink($wk . '/security.txt'); if ($madeWk) { @rmdir($wk); }
$name = '/no-such-page-' . bin2hex(random_bytes(3));
$r = $http('GET', $base . $name);
$check($r['code'] === 404 && str_contains($r['body'], '<html') && (int) Database::scalar('SELECT COUNT(*) FROM error_log_entries WHERE url = :u', [':u' => $name]) === 1, 'a random missing URL: the themed 404 page and one aggregated log row');
$r = $http('GET', $base . $name);
$check((int) Database::scalar('SELECT occurrences FROM error_log_entries WHERE url = :u', [':u' => $name]) === 2 && (int) Database::scalar('SELECT COUNT(*) FROM error_log_entries WHERE url = :u', [':u' => $name]) === 1, 'repeats are counted in the same row (first / last seen, occurrences)');
$name2 = '/no-such-page-' . bin2hex(random_bytes(3));
$r = $http('GET', $base . $name2, ['ua' => 'RidhuSiteCrawl/1.0']);
$check($r['code'] === 404 && (int) Database::scalar('SELECT COUNT(*) FROM error_log_entries WHERE url = :u', [':u' => $name2]) === 0, 'the site\'s own crawler checking that missing pages answer 404 does not fill the log');
$r = $http('GET', $base . '/article/this-story-never-existed-1700000000');
$check($r['code'] === 404 && $http('GET', $base . '/category/no-such-category-' . bin2hex(random_bytes(2)))['code'] === 404 && $http('GET', $base . '/tag/no-such-tag-' . bin2hex(random_bytes(2)))['code'] === 404, 'unknown articles, categories and tags answer 404 (never 200, never 500)');
$row = Database::selectOne('SELECT code, severity, category, request_id FROM error_log_entries WHERE url = :u', [':u' => $name]);
$check($row !== null && $row['severity'] === 'info' && $row['category'] === 'not_found' && preg_match('/^[a-f0-9]{16}$/', (string) $row['request_id']) === 1, 'the log row keeps severity, category and the request id');

// a story whose address changed: the old address answers 301 to the new one, one hop
$cat = (int) Database::scalar('SELECT id FROM categories ORDER BY id LIMIT 1'); $usr = (int) Database::scalar("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1");
$newSlug = 'rt-moved-' . bin2hex(random_bytes(3)) . '-1795578028'; $oldSlug = 'rt-moved-old-' . bin2hex(random_bytes(3)) . '-1795578028';
Database::execute("INSERT INTO articles (title, slug, content, category_id, author_id, type, status, published_at, modified_at, created_at) VALUES ('Moved story', :s, '<p>x</p>', :c, :u, 'article', 'published', NOW() - INTERVAL 1 DAY, NOW() - INTERVAL 1 DAY, NOW() - INTERVAL 1 DAY)", [':s' => $newSlug, ':c' => $cat, ':u' => $usr]);
$mid = Database::lastInsertId();
Database::execute('INSERT INTO article_redirects (old_slug, article_id, created_at) VALUES (:o, :a, NOW())', [':o' => $oldSlug, ':a' => $mid]);
$r = $http('GET', $base . '/article/' . $oldSlug);
$check($r['code'] === 301 && str_contains($r['headers'], '/article/' . $newSlug), 'a changed story address redirects 301 to the current one');
$check($http('GET', $base . '/article/' . $newSlug)['code'] === 200, 'and the current address answers 200');
Database::execute('DELETE FROM article_redirects WHERE article_id = :a', [':a' => $mid]); Database::execute('DELETE FROM articles WHERE id = :a', [':a' => $mid]); App\Cache::forgetHome();

// the log's retention and clear actions from the admin page
$old = 0;
for ($i = 0; $i < 30; $i++) { Database::execute("INSERT INTO error_log_entries (code, method, url, url_hash, category, occurrences, first_seen, last_seen) VALUES (404, 'GET', :u, :h, 'not_found', 1, NOW() - INTERVAL 90 DAY, NOW() - INTERVAL 60 DAY)", [':u' => "/rt-old-$i", ':h' => sha1("rtold$i")]); }
$recent = (int) Database::scalar("SELECT COUNT(*) FROM error_log_entries WHERE last_seen > NOW() - INTERVAL 1 DAY");
$pg = $http('GET', $base . '/admin/error-pages.php?tab=log', ['jar' => $jar]);
$tok = $csrfOf($pg['body']);
$check($pg['code'] === 200 && $tok !== '' && str_contains($pg['body'], 'data-confirm="Delete the whole error log?"'), 'the Error log tab loads and "Clear log" asks for confirmation');
$r = $http('POST', $base . '/admin/error-pages.php', ['jar' => $jar, 'post' => http_build_query(['_csrf' => $tok, 'tab' => 'log', 'action' => 'prune'])]);
$check(in_array($r['code'], [302, 303], true) && (int) Database::scalar("SELECT COUNT(*) FROM error_log_entries WHERE url LIKE '/rt-old-%'") === 0 && (int) Database::scalar("SELECT COUNT(*) FROM error_log_entries WHERE last_seen > NOW() - INTERVAL 1 DAY") === $recent, '"Remove entries older than 30 days" removes the old rows and keeps every recent one');
$r = $http('POST', $base . '/admin/error-pages.php', ['jar' => $jar, 'post' => http_build_query(['tab' => 'log', 'action' => 'clear_log'])]);
$check(in_array($r['code'], [419, 403], true) && (int) Database::scalar('SELECT COUNT(*) FROM error_log_entries') > 0, 'clearing the log without the CSRF token does nothing');
$r = $http('POST', $base . '/admin/error-pages.php', ['jar' => $jar, 'post' => http_build_query(['_csrf' => $tok, 'tab' => 'log', 'action' => 'clear_log'])]);
$check((int) Database::scalar('SELECT COUNT(*) FROM error_log_entries') === 0, '"Clear log" with the token empties the log');
$r = $http('GET', $base . '/admin/error-pages.php?tab=security', ['jar' => $jar]);
$check($r['code'] === 200 && str_contains($r['body'], 'Security events') && str_contains($r['body'], 'wordpress'), 'the Security events tab lists the probes by kind');
$r = $http('GET', $base . '/admin/error-pages.php?tab=app', ['jar' => $jar]);
$check($r['code'] === 200, 'Application errors still opens');
$r = $http('GET', $base . '/storage/logs/security-events.json');
$r2 = $http('GET', $base . '/storage/logs/app-errors.log');
$check(in_array($r['code'], [403, 404], true) && in_array($r2['code'], [403, 404], true) && !str_contains($r['body'], '"families"'), 'the security and application logs are not served over the web');
App\Security\Probes::clear(); @unlink($jarP);

$section('HTTP: final status in the error log, resolution, recheck, scanners, branding, trusted proxies');
Database::execute('DELETE FROM error_log_entries');
App\PageCache::flush();
$human = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0 Safari/537.36 RT-final';
$okPage = $http('GET', $base . '/article/' . $slug, ['ua' => $human]);
$check($okPage['code'] === 200 && (int) Database::scalar('SELECT COUNT(*) FROM error_log_entries') === 0, 'a page that answers 200 is never an error-log entry', (string) $okPage['code']);
$tagSlug = 'rt-final-tag-' . bin2hex(random_bytes(3));
$t1 = $http('GET', $base . '/tag/' . $tagSlug, ['ua' => $human]);
App\PageCache::flush();   // force a second miss to verify error-log occurrence counting (cached 404s are verified below)
$http('GET', $base . '/tag/' . $tagSlug, ['ua' => $human]);
$row = Database::selectOne('SELECT * FROM error_log_entries WHERE url = :u', [':u' => '/tag/' . $tagSlug]);
$check($t1['code'] === 404 && $row !== null && (int) $row['occurrences'] === 2 && $row['kind'] === 'content' && (int) $row['current_code'] === 404 && $row['resolved_at'] === null, 'a genuine 404 (a tag that does not exist) is one entry with the status really sent, kind and count', json_encode($row));
$sc = $multi(array_map(static fn ($p) => ['GET', $base . $p, ['ua' => $human]], ['/secrets.json', '/config.js', '/credentials.yml', '/id_rsa']));
$check($allOk($sc, 404) && (int) Database::scalar("SELECT COUNT(*) FROM error_log_entries WHERE kind = 'scanner' OR url IN ('/secrets.json', '/config.js')") === 0 && !str_contains($sc[0]['body'], '<html'),
    'scanners asking for /secrets.json, /config.js, credentials and keys get a short 404 (never a redirect, never a page) and no entry', implode(',', array_column($sc, 'code')));
$uni = $http('GET', $base . '/article/' . rawurlencode('हिंदी-खबर-rt') . '-1700000001', ['ua' => $human]);
$check($uni['code'] === 404 && (int) Database::scalar('SELECT COUNT(*) FROM error_log_entries WHERE url = :u', [':u' => '/article/हिंदी-खबर-rt-1700000001']) === 1, 'a missing Hindi address is logged readable, not with its letters stripped');
// the tag gets a published story: the same address now answers 200, and its entry is marked resolved (history kept)
Database::execute('INSERT INTO tags (name, slug) VALUES (:n, :s)', [':n' => 'RT final', ':s' => $tagSlug]);
$tagId = Database::lastInsertId();
$artId = (int) Database::scalar('SELECT id FROM articles WHERE slug = :s', [':s' => $slug]);
Database::execute('INSERT INTO article_tag (article_id, tag_id) VALUES (:a, :t)', [':a' => $artId, ':t' => $tagId]);
$t2 = $http('GET', $base . '/tag/' . $tagSlug, ['ua' => $human]);
$applied = App\ErrorPages::applyResolved();
$row = Database::selectOne('SELECT * FROM error_log_entries WHERE url = :u', [':u' => '/tag/' . $tagSlug]);
$check($t2['code'] === 200 && $applied >= 1 && $row['resolved_at'] !== null && (int) $row['current_code'] === 200 && (int) $row['occurrences'] === 2 && (int) $row['code'] === 404,
    'once the tag has a published story it answers 200; the old 404 entry is marked resolved, not deleted and not rewritten', json_encode([$t2['code'], $applied, $row['current_code'] ?? null, $row['resolved_at'] ?? null]));
$pg = $http('GET', $base . '/admin/error-pages.php?tab=log&state=resolved', ['jar' => $jar]);
$pgOpen = $http('GET', $base . '/admin/error-pages.php?tab=log&state=open', ['jar' => $jar]);
$check($pg['code'] === 200 && str_contains($pg['body'], '/tag/' . $tagSlug) && str_contains($pg['body'], 'Resolved') && !str_contains($pgOpen['body'], '/tag/' . $tagSlug) && str_contains($pgOpen['body'], 'Open addresses'),
    'the Error log tab separates open and resolved entries; the summary counts open ones');
// "Check selected again": asks the site what each address answers now (the check itself is not logged)
Database::execute('DELETE FROM article_tag WHERE tag_id = :t', [':t' => $tagId]);
App\PageCache::flush();
$ids = array_map('intval', array_column(Database::select('SELECT id FROM error_log_entries'), 'id'));
$before = (int) Database::scalar('SELECT SUM(occurrences) FROM error_log_entries');
$r = $http('POST', $base . '/admin/error-pages.php', ['jar' => $jar, 'post' => http_build_query(['_csrf' => $csrfOf($pg['body']), 'tab' => 'log', 'action' => 'recheck_entries', 'ids' => $ids])]);
$row = Database::selectOne('SELECT * FROM error_log_entries WHERE url = :u', [':u' => '/tag/' . $tagSlug]);
$check(in_array($r['code'], [302, 303], true) && (int) $row['current_code'] === 404 && $row['resolved_at'] === null && $row['checked_at'] !== null && (int) Database::scalar('SELECT SUM(occurrences) FROM error_log_entries') === $before,
    'checking again records what the address answers now (404 again: open again) and the check requests are not counted as visits', json_encode([$r['code'], $row['current_code'] ?? null]));
$r = $http('POST', $base . '/admin/error-pages.php', ['jar' => $jar, 'post' => http_build_query(['tab' => 'log', 'action' => 'recheck_entries', 'ids' => $ids])]);
$check(in_array($r['code'], [403, 419], true), 'the recheck action needs the CSRF token');
Database::execute('DELETE FROM tags WHERE id = :t', [':t' => $tagId]);
Database::execute('DELETE FROM error_log_entries');

// Branding & Credits through Admin → Settings (the whole form is sent back, as the browser does)
$formOf = static function (string $html): array {
    $d = new DOMDocument(); @$d->loadHTML('<?xml encoding="utf-8"?>' . $html);
    $xp = new DOMXPath($d); $f = [];
    foreach ($xp->query('//form[contains(@class,"set-form")]//input[@name] | //form[contains(@class,"set-form")]//textarea[@name] | //form[contains(@class,"set-form")]//select[@name]') as $el) {
        /** @var DOMElement $el */
        $n = $el->getAttribute('name'); $type = strtolower($el->getAttribute('type'));
        if ($el->tagName === 'textarea') { $f[$n] = $el->textContent; }
        elseif ($el->tagName === 'select') { $sel = $xp->query('.//option[@selected]', $el)->item(0) ?? $xp->query('.//option', $el)->item(0); $f[$n] = $sel ? ($sel->hasAttribute('value') ? $sel->getAttribute('value') : $sel->textContent) : ''; }
        elseif (in_array($type, ['checkbox', 'radio'], true)) { if ($el->hasAttribute('checked')) { $f[$n] = $el->getAttribute('value') ?: '1'; } }
        elseif (!in_array($type, ['file', 'submit', 'button'], true)) { $f[$n] = $el->getAttribute('value'); }
    }
    return $f;
};
$brBefore = [];
foreach (['credit_text', 'credit_name', 'credit_cms_name'] as $k) { $brBefore[$k] = App\Settings::raw($k); }
$sp = $http('GET', $base . '/admin/settings.php', ['jar' => $jar]);
$form = $formOf($sp['body']);
$siteNameBefore = (string) App\Settings::raw('site_name');
$check($sp['code'] === 200 && str_contains($sp['body'], 'Branding &amp; Credits') && array_key_exists('credit_text', $form) && array_key_exists('credit_name', $form) && array_key_exists('credit_cms_name', $form), 'Admin → Settings has a Branding & Credits section with the three fields');
$r = $http('POST', $base . '/admin/settings.php', ['jar' => $jar, 'post' => http_build_query(['credit_name' => '<script>alert(1)</script>Evil'] + $form)]);
App\Settings::flush();
$check((string) App\Settings::raw('credit_name') === (string) ($brBefore['credit_name'] ?? '') && (string) App\Settings::raw('site_name') === $siteNameBefore, 'markup in a credit field is refused (the saved value is kept) and the other settings are untouched');
$r = $http('POST', $base . '/admin/settings.php', ['jar' => $jar, 'post' => http_build_query(['credit_text' => 'Built by', 'credit_name' => 'Dev & "Co"', 'credit_cms_name' => str_repeat('x', 81)] + $form)]);
App\Settings::flush();
$check((string) App\Settings::raw('credit_name') === 'Dev & "Co"' && (string) App\Settings::raw('credit_text') === 'Built by' && (string) App\Settings::raw('credit_cms_name') === (string) ($brBefore['credit_cms_name'] ?? ''), 'plain text is saved; more than 80 characters is refused', (string) App\Settings::raw('credit_cms_name'));
$home = $http('GET', $base . '/', ['ua' => $human]);
$check(str_contains($home['body'], '<p class="ft-credit">Built by <strong>Dev &amp; &quot;Co&quot;</strong> · ' . htmlspecialchars(cms_name(), ENT_QUOTES) . '</p>'), 'the footer shows the saved credit, escaped, straight after saving (the cached page was replaced)', preg_match('#<p class="ft-credit">.*?</p>#', $home['body'], $m) ? $m[0] : 'no credit line');
$r = $http('POST', $base . '/admin/settings.php', ['jar' => $jar, 'post' => http_build_query(['credit_text' => '', 'credit_name' => '', 'credit_cms_name' => ''] + $form)]);
$home = $http('GET', $base . '/', ['ua' => $human]);
$check(str_contains($home['body'], '<p class="ft-credit">Developed by <strong>Jaydatt Khodave</strong> · ' . htmlspecialchars((string) (config('cms.name', '') ?: 'Ridhu CMS'), ENT_QUOTES) . '</p>'), 'empty fields show the defaults: "Developed by Jaydatt Khodave · Ridhu CMS"', preg_match('#<p class="ft-credit">.*?</p>#', $home['body'], $m) ? $m[0] : 'no credit line');
foreach ($brBefore as $k => $v) { $v === null ? Database::execute('DELETE FROM settings WHERE setting_key = :k', [':k' => $k]) : App\Settings::set($k, $v); }

// Trusted proxies through Admin → Hosting & Server
$tpFile = APP_ROOT . App\TrustedProxies::FILE;
$tpBefore = is_file($tpFile) ? (string) file_get_contents($tpFile) : null;
$hp = $http('GET', $base . '/admin/hosting.php', ['jar' => $jar]);
$check($hp['code'] === 200 && str_contains($hp['body'], 'id="proxies"') && str_contains($hp['body'], 'Do not add your own address'), 'Hosting & Server has a Trusted proxies section with the evidence and the warning');
$r = $http('POST', $base . '/admin/hosting.php', ['jar' => $jar, 'post' => http_build_query(['_csrf' => $csrfOf($hp['body']), 'action' => 'proxy_save', 'ranges' => "0.0.0.0/0\n103.21.244.0/22"])]);
$check($r['code'] === 200 && str_contains($r['body'], 'too wide') && ($tpBefore !== null || !is_file($tpFile)), '"0.0.0.0/0" is refused with the reason and nothing is saved');
$r = $http('POST', $base . '/admin/hosting.php', ['jar' => $jar, 'post' => http_build_query(['action' => 'proxy_save', 'ranges' => '203.0.113.0/24'])]);
$check(in_array($r['code'], [403, 419], true) && ($tpBefore !== null || !is_file($tpFile)), 'saving trusted proxies needs the CSRF token');
$r = $http('POST', $base . '/admin/hosting.php', ['jar' => $jar, 'post' => http_build_query(['_csrf' => $csrfOf($hp['body']), 'action' => 'proxy_save', 'ranges' => "203.0.113.0/24\n2001:db8::/32"])]);
App\TrustedProxies::reset();
$check(in_array($r['code'], [302, 303], true) && App\TrustedProxies::saved() === ['203.0.113.0/24', '2001:db8::/32'], 'valid ranges are saved');
$hp = $http('GET', $base . '/admin/hosting.php', ['jar' => $jar]);
$r = $http('POST', $base . '/admin/hosting.php', ['jar' => $jar, 'post' => http_build_query(['_csrf' => $csrfOf($hp['body']), 'action' => 'proxy_clear'])]);
$http('GET', $base . '/admin/hosting.php', ['jar' => $jar]);   // follow the redirect: the confirmation is shown (and consumed) there
App\TrustedProxies::reset();
$check(App\TrustedProxies::saved() === [], '"Clear" trusts no proxy again');
$tpBefore === null ? @unlink($tpFile) : file_put_contents($tpFile, $tpBefore);
App\TrustedProxies::reset();

$section('HTTP: page cache, connections per request, database refusing connections');
$hdr = static fn (array $r, string $name): string => preg_match('/^' . preg_quote($name, '/') . ':\s*(.*)$/mi', $r['headers'], $m) ? trim($m[1]) : '';
$story = Database::selectOne("SELECT id, slug, title FROM articles WHERE status = 'published' AND published_at <= NOW() AND type = 'article' ORDER BY id LIMIT 1");
$sUrl = $base . '/article/' . $story['slug'];
$human = 'Mozilla/5.0 (X11; Linux x86_64) CacheTest';
App\PageCache::flush();
$jarA = sys_get_temp_dir() . '/rt-jar-' . getmypid() . '-ca'; $jarB = sys_get_temp_dir() . '/rt-jar-' . getmypid() . '-cb'; @unlink($jarA); @unlink($jarB);
$r1 = $http('GET', $sUrl, ['jar' => $jarA, 'ua' => $human]);
$r2 = $http('GET', $sUrl, ['jar' => $jarA, 'ua' => $human]);
$check($r1['code'] === 200 && $hdr($r1, 'X-Ridhu-Cache') === 'MISS' && $r2['code'] === 200 && $hdr($r2, 'X-Ridhu-Cache') === 'HIT', 'a story page: first request renders and stores it (MISS), the second is answered from the cache (HIT)', $hdr($r1, 'X-Ridhu-Cache') . ' / ' . $hdr($r2, 'X-Ridhu-Cache'));
// unknown addresses: the 404 is stored too (a crawler asking again costs no connection) and stays a 404
foreach (['/tag/rt-no-such-tag-xyz' => 'a tag that does not exist', '/tag/rt.no.such' => 'a tag address no route serves', '/category/rt-no-such-category' => 'a category that does not exist', '/article/rt-no-such-story' => 'a story that does not exist'] as $path => $what) {
    $n1 = $http('GET', $base . $path, ['ua' => $human]);
    $n2 = $http('GET', $base . $path, ['ua' => $human]);
    $check($n1['code'] === 404 && $n2['code'] === 404 && $hdr($n2, 'X-Ridhu-Cache') === 'HIT', "$what: 404 both times, the second answered from the cache (never turned into a 200)", $n1['code'] . ' ' . $n2['code'] . ' ' . $hdr($n2, 'X-Ridhu-Cache'));
}
$tok = static fn (string $html): string => preg_match('#<meta name="csrf-token" content="([a-f0-9]{64})">#', $html, $m) ? $m[1] : '';
$rb = $http('GET', $sUrl, ['jar' => $jarB, 'ua' => $human]);
$check($hdr($rb, 'X-Ridhu-Cache') === 'HIT' && $tok($r2['body']) !== '' && $tok($rb['body']) !== '' && $tok($r2['body']) !== $tok($rb['body']) && !str_contains($rb['body'], 'RIDHU-CSRF-PLACEHOLDER'), 'two visitors get the same cached page with their OWN form tokens (no placeholder, no shared token)');
$check($tok($r1['body']) === $tok($r2['body']), 'a visitor keeps the same token on the missed and the cached view of the page');
$strip = static fn (string $html): string => preg_replace(['#content="[a-f0-9]{64}"#', '#value="[a-f0-9]{64}"#', '#data-csrf="[a-f0-9]{64}"#'], '', $html);
$check($strip($r1['body']) === $strip($r2['body']), 'the cached page is byte for byte the rendered page (apart from the visitor\'s token)');
$ok = $http('POST', $base . '/newsletter.php', ['jar' => $jarB, 'ua' => $human, 'post' => http_build_query(['_csrf' => $tok($rb['body']), 'email' => 'not-an-email'])]);
$bad = $http('POST', $base . '/newsletter.php', ['jar' => $jarB, 'ua' => $human, 'post' => http_build_query(['_csrf' => $tok($r2['body']), 'email' => 'not-an-email'])]);
$check(in_array($ok['code'], [302, 303], true) && $bad['code'] === 419, 'the token in a cached page works for its visitor and not for anyone else (CSRF protection intact)', $ok['code'] . ' / ' . $bad['code']);
$robot = $http('GET', $sUrl, ['ua' => 'Mozilla/5.0 (compatible; Googlebot/2.1)']);
$check($robot['code'] === 200 && $hdr($robot, 'X-Ridhu-Cache') === 'HIT' && !preg_match('/^Set-Cookie:/mi', $robot['headers']) && !str_contains($robot['body'], 'RIDHU-CSRF'), 'a robot is answered from the cache without a session or cookie');
foreach (['/' => 'home', '/category/' . (string) Database::scalar('SELECT slug FROM categories ORDER BY id LIMIT 1') => 'category', '/robots.txt' => 'robots'] as $path => $what) {
    $http('GET', $base . $path, ['ua' => $human]);
    $x = $http('GET', $base . $path, ['ua' => $human]);
    $check($x['code'] === 200 && $hdr($x, 'X-Ridhu-Cache') === 'HIT', "$what is answered from the cache on the second request", $x['code'] . ' ' . $hdr($x, 'X-Ridhu-Cache'));
}
$ct = $http('GET', $base . '/robots.txt', ['ua' => $human]);
$fresh = $http('GET', $base . '/robots.txt', ['ua' => $human, 'headers' => ['X-Test: ' . mt_rand()]]);
$check(str_contains($hdr($ct, 'Content-Type'), 'text/plain') && str_contains($ct['body'], 'User-agent') && $ct['body'] === $fresh['body'], 'robots.txt keeps its type and its exact text from the cache');
// the burst: many readers, almost no connections
$before = App\DbStats::summary(1);
$rs = $multi(array_map(static fn ($i) => ['GET', $sUrl, ['ua' => $human . $i]], range(1, 80)));
usleep(300000);
$after = App\DbStats::summary(1);
$conn = $after['connections'] - $before['connections'];
$hits = count(array_filter($rs, static fn ($x) => $hdr($x, 'X-Ridhu-Cache') === 'HIT'));
$check($allOk($rs) && $hits === 80, '80 simultaneous readers of one story: all 200, all from the cache', "hits $hits");
$check($conn <= 1, 'and they opened ' . $conn . ' database connections (a request that renders opens one; before the cache: 80)', "connections $conn");
$check($after['requests'] - $before['requests'] >= 80, 'every request is counted in the statistics');
// one connection per rendered page
$p0 = App\DbStats::summary(1);
App\PageCache::flush();
$x = $http('GET', $sUrl, ['ua' => $human . 'x']);
usleep(200000);
$p1 = App\DbStats::summary(1);
$check($hdr($x, 'X-Ridhu-Cache') === 'MISS' && $p1['connections'] - $p0['connections'] === 1, 'a page that has to be rendered opens exactly one connection', $hdr($x, 'X-Ridhu-Cache') . ' ' . ($p1['connections'] - $p0['connections']));
// invalidation
$new = $story['title'] . ' (cache test)';
$http('GET', $sUrl, ['ua' => $human]);
Database::execute('UPDATE articles SET title = :t WHERE id = :i', [':t' => $new, ':i' => $story['id']]);
$after = $http('GET', $sUrl, ['ua' => $human]);
$check(str_contains($after['body'], htmlspecialchars($new, ENT_QUOTES)) && $hdr($after, 'X-Ridhu-Cache') === 'MISS', 'editing a story shows on the page at once (the cache is dropped, then rebuilt)');
Database::execute('UPDATE articles SET title = :t WHERE id = :i', [':t' => $story['title'], ':i' => $story['id']]);
$back = $http('GET', $sUrl, ['ua' => $human]);
$check(!str_contains($back['body'], '(cache test)'), 'and the change back shows too');
// links from social networks and newsletters: ?fbclid=…, ?utm_…
$http('GET', $sUrl, ['ua' => $human]);
$fb = $http('GET', $sUrl . '?fbclid=IwAR' . bin2hex(random_bytes(8)) . '&utm_source=facebook', ['ua' => $human]);
$check($fb['code'] === 200 && $hdr($fb, 'X-Ridhu-Cache') === 'HIT' && !str_contains($fb['body'], 'fbclid') && !str_contains($fb['body'], 'utm_source'), 'a visitor from a shared link (?fbclid=…&utm_source=…) gets the cached page, and the click identifier is in no cached page', $hdr($fb, 'X-Ridhu-Cache'));
$catSlug2 = (string) Database::scalar('SELECT slug FROM categories ORDER BY id LIMIT 1');
$http('GET', $base . '/category/' . $catSlug2, ['ua' => $human]);
$cu = $http('GET', $base . '/category/' . $catSlug2 . '?utm_campaign=x&utm_medium=email', ['ua' => $human]);
$check($hdr($cu, 'X-Ridhu-Cache') === 'HIT', 'a newsletter link to a category (?utm_campaign=…) is answered from the cache too', $cu['code'] . ' ' . $hdr($cu, 'X-Ridhu-Cache'));
$odd = $http('GET', $sUrl . '?fbclid=1&sort=old', ['ua' => $human]);
$check($hdr($odd, 'X-Ridhu-Cache') === '', 'any other parameter still bypasses the cache');
// small files every crawler and browser asks for
$f1 = $http('GET', $base . '/favicon.ico'); $f2 = $http('GET', $base . '/favicon.ico');
$check($f2['code'] === $f1['code'] && ($f1['code'] !== 200 || ($hdr($f2, 'X-Ridhu-Cache') === 'HIT' && $f2['body'] === $f1['body'] && str_contains($hdr($f2, 'Content-Type'), 'image/'))), '/favicon.ico is answered from the cache on the second request, same bytes and type', $f1['code'] . ' ' . $hdr($f2, 'X-Ridhu-Cache'));
$a1 = $http('GET', $base . '/ads.txt'); $a2 = $http('GET', $base . '/ads.txt');
$check($a2['code'] === $a1['code'] && $hdr($a2, 'X-Ridhu-Cache') === 'HIT' && $a2['body'] === $a1['body'], '/ads.txt (also when it answers 404) is answered from the cache on the second request', $a1['code'] . ' ' . $hdr($a2, 'X-Ridhu-Cache'));
// a redirect hit is counted without emptying the cache
Database::execute("INSERT INTO redirects (from_path, to_url, code, is_active, hits, created_at) VALUES ('/rt-old-address', '/', 301, 1, 0, NOW())");
App\PageCache::reset(); $gr0 = App\PageCache::currentGeneration();
$rr1 = $http('GET', $base . '/rt-old-address'); $rr2 = $http('GET', $base . '/rt-old-address');
App\PageCache::reset(); $gr1 = App\PageCache::currentGeneration();
$check($rr1['code'] === 301 && $rr2['code'] === 301 && (int) Database::scalar("SELECT hits FROM redirects WHERE from_path = '/rt-old-address'") === 2, 'an old address still redirects and its hits are counted');
$check($gr1 === $gr0, 'counting a redirect hit no longer empties the whole page cache (1.8.0 did, on every hit of an old address)', "$gr0 → $gr1");
Database::execute("DELETE FROM redirects WHERE from_path = '/rt-old-address'");
// the live-blog refresh that every open live page sends every 30 seconds
$lid = (int) Database::scalar("SELECT id FROM articles WHERE type = 'live_blog' AND status = 'published' AND published_at <= NOW() ORDER BY id DESC LIMIT 1");
$madeLive = false;
if ($lid === 0) {
    $catL = (int) Database::scalar('SELECT id FROM categories ORDER BY id LIMIT 1'); $usrL = (int) Database::scalar("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1");
    Database::execute("INSERT INTO articles (title, slug, content, category_id, author_id, type, status, published_at, modified_at, created_at) VALUES ('RT live', :s, '<p>x</p>', :c, :u, 'live_blog', 'published', NOW() - INTERVAL 1 HOUR, NOW(), NOW())", [':s' => 'rt-live-' . bin2hex(random_bytes(3)), ':c' => $catL, ':u' => $usrL]);
    $lid = Database::lastInsertId(); $madeLive = true;
    App\LiveBlogs::saveMeta($lid, ['state' => 'live', 'coverage_start' => date('Y-m-d\TH:i', time() - 3600), 'coverage_end_expected' => date('Y-m-d\TH:i', time() + 3600), 'location' => 'Delhi']);
}
$rev = (int) App\LiveBlogs::changes($lid, 0)['rev'];
$lf = $base . '/live-feed.php?id=' . $lid . '&rev=' . $rev;
$l1 = $http('GET', $lf); $l2 = $http('GET', $lf);
$check($l1['code'] === 200 && $hdr($l2, 'X-Ridhu-Cache') === 'HIT' && $l2['body'] === $l1['body'] && str_contains($hdr($l2, 'Content-Type'), 'json'), 'the live-blog refresh is answered from the cache for every reader on the same revision', $l1['code'] . ' ' . $hdr($l2, 'X-Ridhu-Cache'));
$usrL = (int) Database::scalar("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1");
$up = App\LiveBlogs::saveUpdate($lid, 0, ['heading' => 'RT cache update', 'body' => '<p>New fact for the cache test.</p>', 'type' => 'latest'], 'publish', $usrL, true);
$l3 = $http('GET', $lf);
$check(!empty($up['ok']) && $hdr($l3, 'X-Ridhu-Cache') === 'MISS' && str_contains($l3['body'], 'RT cache update'), 'a new live update reaches the next refresh at once (the cache is dropped by the write)', $hdr($l3, 'X-Ridhu-Cache'));
if ($madeLive) { Database::execute('DELETE FROM live_updates WHERE article_id = :a', [':a' => $lid]); Database::execute('DELETE FROM live_blogs WHERE article_id = :a', [':a' => $lid]); Database::execute('DELETE FROM articles WHERE id = :a', [':a' => $lid]); }
else { Database::execute("DELETE FROM live_updates WHERE article_id = :a AND heading = 'RT cache update'", [':a' => $lid]); }
// the administrator's "Clear page and data cache" empties the cached pages (after an edit made outside the CMS, e.g. phpMyAdmin)
$http('GET', $sUrl, ['ua' => $human]);
$pre = $http('GET', $sUrl, ['ua' => $human]);
$sysPage = $http('GET', $base . '/admin/system.php?tab=cache', ['jar' => $jar]);
$clr = $http('POST', $base . '/admin/system.php', ['jar' => $jar, 'post' => http_build_query(['_csrf' => $csrfOf($sysPage['body']), 'action' => 'clear_data'])]);
$post = $http('GET', $sUrl, ['ua' => $human]);
$check($hdr($pre, 'X-Ridhu-Cache') === 'HIT' && in_array($clr['code'], [302, 303], true) && $hdr($post, 'X-Ridhu-Cache') === 'MISS', 'System → Cache Management → "Clear page and data cache" empties the cached pages too', $hdr($pre, 'X-Ridhu-Cache') . ' ' . $clr['code'] . ' ' . $hdr($post, 'X-Ridhu-Cache'));
// why the cache was emptied is recorded
$fs = App\PageCache::flushSummary(1);
$check(($fs['by_cause']['write:articles'] ?? 0) >= 1, 'every emptying of the cache is recorded with its cause (here: write:articles from the edit above)', implode(', ', array_keys($fs['by_cause'])));
$relp = $http('GET', $base . '/admin/reliability.php', ['jar' => $jar]);
$check($relp['code'] === 200 && str_contains($relp['body'], "This account's open sessions") && str_contains($relp['body'], 'Whole database server (every account on it)') && str_contains($relp['body'], 'Connectivity') && str_contains($relp['body'], 'Failed attempts'), 'the diagnostics show this account\'s sessions separately from the whole server, and attempts, successes and failures separately');
$hr = App\Health::report(true)['components']['database']['detail'] ?? '';
$check(str_contains($hr, 'this account: ') && !preg_match('/\d+ of \d+ connections in use/', $hr), 'Health no longer compares the server-wide session count with this account\'s limit', $hr);

// who is not served from the cache
$adm = $http('GET', $base . '/', ['jar' => $jar, 'ua' => $human]);
$check($adm['code'] === 200 && $hdr($adm, 'X-Ridhu-Cache') !== 'HIT', 'a signed-in administrator never gets a cached page');
$srch = $http('GET', $base . '/search?q=story', ['ua' => $human]);
$check($srch['code'] === 200 && $hdr($srch, 'X-Ridhu-Cache') === '', 'search results are not cached');
$prev = $http('GET', $sUrl . '?preview=1', ['ua' => $human]);
$check($hdr($prev, 'X-Ridhu-Cache') === '', 'a request with other parameters is not cached');
// the sitemap
$s1 = $http('GET', $base . '/sitemap.xml', ['ua' => $human]);
App\DbStats::summary(1);
$sm0 = App\DbStats::summary(1);
$s2 = $http('GET', $base . '/sitemap.xml', ['ua' => $human]);
$rs = $multi(array_fill(0, 30, ['GET', $base . '/sitemap.xml']));
usleep(300000);
$sm1 = App\DbStats::summary(1);
$check($s1['code'] === 200 && $s2['code'] === 200 && $hdr($s2, 'X-Ridhu-Cache') === 'SITEMAP' && str_contains($s2['body'], '<sitemapindex'), 'the sitemap index is answered from its file (SITEMAP) with valid XML');
$check($allOk($rs) && $sm1['connections'] === $sm0['connections'], '32 sitemap requests opened no database connection', (string) ($sm1['connections'] - $sm0['connections']));
$etag = $hdr($s2, 'ETag');
$c304 = $http('GET', $base . '/sitemap.xml', ['headers' => ['If-None-Match: ' . $etag]]);
$check($c304['code'] === 304 && $etag !== '', 'a conditional request gets 304');
$post = $http('GET', $base . '/post-sitemap-1.xml');
$check($post['code'] === 200 && str_contains($post['body'], '<urlset'), 'a section sitemap is valid XML');
preg_match_all('#<loc>([^<]+)</loc>#', $post['body'], $locs);
$check(count($locs[1]) === count(array_unique($locs[1])), 'no URL is listed twice in the story sitemap', count($locs[1]) . ' urls');
App\SitemapStore::dirtyAll();
$s3 = $http('GET', $base . '/sitemap.xml');
$s4 = $http('GET', $base . '/sitemap.xml');
$check($s3['code'] === 200 && $hdr($s3, 'X-Ridhu-Cache') !== 'SITEMAP' && str_contains($s3['body'], '<sitemapindex') && $hdr($s4, 'X-Ridhu-Cache') === 'SITEMAP', 'after a content change the sitemap is regenerated once, then served from the file again');
$check($http('GET', $base . '/sitemap.php')['code'] === 301, 'sitemap.php itself still redirects to the public URL');
// the database refuses connections
$cfgFile = APP_ROOT . '/config/config.local.php';
$cool = APP_ROOT . '/storage/cache/db-cooldown.json';
if (!is_file($cfgFile)) {
    $http('GET', $sUrl, ['ua' => $human]); $http('GET', $base . '/', ['ua' => $human]);
    App\PageCache::expireAll();
    $cfgAll = require APP_ROOT . '/config/config.php';
    $cfgAll['db']['port'] = 1;                         // nothing listens: connections are refused, like the plan's limit
    file_put_contents($cfgFile, '<?php return ' . var_export($cfgAll, true) . ';');
    @unlink($cool);
    try {
        $a0 = App\DbStats::summary(1);
        $st = $http('GET', $sUrl, ['ua' => $human . 'down']);
        $check($st['code'] === 200 && $hdr($st, 'X-Ridhu-Cache') === 'STALE' && str_contains($st['body'], htmlspecialchars((string) $story['title'], ENT_QUOTES)), 'database refusing connections: an expired cached page is still shown (STALE), not a 503', $st['code'] . ' ' . $hdr($st, 'X-Ridhu-Cache'));
        $res = [];
        for ($i = 0; $i < 10; $i++) { $res[] = $http('GET', $base . '/author/no-such-author-' . $i, ['ua' => $human]); }
        $codes = array_unique(array_column($res, 'code'));
        $check($codes === [503], 'a page that is not cached answers 503 (not 500, not a blank page)', implode(',', $codes));
        $check(preg_match('/^Retry-After: \d+/mi', $res[0]['headers']) === 1 && (int) $hdr($res[0], 'Retry-After') >= 5 && str_contains($res[0]['body'], 'Error reference') && !str_contains($res[0]['body'], 'SQLSTATE') && !str_contains($res[0]['body'], APP_ROOT), '503 has Retry-After, a reference and no SQL, credentials or file paths');
        $a1 = App\DbStats::summary(1);
        $tries = $a1['attempts'] - $a0['attempts'];
        $check($tries <= 9, '10 requests during the outage made ' . $tries . ' connection attempts, not 30: the cooldown stops a burst from hammering the database', (string) $tries);
        $check(is_file($cool), 'the cooldown is recorded');
        $pr = $http('GET', $base . '/wp-admin/install.php');
        $check($pr['code'] === 404, 'probes are still answered without the database');
        $login = $http('POST', $base . '/admin/login.php', ['post' => 'identifier=x&password=y&_csrf=z']);
        $check($login['code'] === 503 && !str_contains($login['body'], 'incorrect'), 'sign-in during the outage says unavailable, never "incorrect password"');
    } finally {
        @unlink($cfgFile);
        @unlink($cool);
    }
    $rec = $http('GET', $base . '/author/', ['ua' => $human]);
    $check($rec['code'] === 200, 'the site is back as soon as the database accepts connections again (cooldown removed)', (string) $rec['code']);
} else {
    echo "  skip database-outage checks: config/config.local.php exists\n";
}
foreach ([$jarA, $jarB] as $j) { @unlink($j); }
App\PageCache::flush();

// ---- new reliability, canonical, HEAD, weak ETag, API & CSRF hardening checks
$section('HTTP: canonical /index.php, HEAD, weak ETags, API & CSRF hardening');
$idxR = $http('GET', $base . '/index.php?utm_source=test');
$check($idxR['code'] === 301 && str_ends_with($hdr($idxR, 'Location'), '/?utm_source=test'), '/index.php answers 301 to / keeping query string', $idxR['code'] . ' ' . $hdr($idxR, 'Location'));
$d500 = $http('GET', $base . '/500.php');
$check($d500['code'] === 404, '/500.php opened directly answers 404, not 500', (string) $d500['code']);
$apiH = $http('HEAD', $base . '/api/v1/articles');
$check($apiH['code'] === 200 && $apiH['body'] === '' && str_contains($hdr($apiH, 'Content-Type'), 'application/json') && $hdr($apiH, 'ETag') !== '', 'HEAD /api/v1/articles answers 200 JSON with ETag and empty body', $apiH['code'] . ' len=' . strlen($apiH['body']));
$api405 = $http('POST', $base . '/api/v1/articles', ['headers' => ['Content-Type: application/json'], 'post' => '{}']);
$check($api405['code'] === 405 && str_contains($hdr($api405, 'Allow'), 'GET'), 'POST to a GET-only API route answers 405 with Allow header', (string) $api405['code']);
$api400 = $http('POST', $base . '/api/v1/contact', ['headers' => ['Content-Type: application/json'], 'post' => '{bad json']);
$check($api400['code'] === 400 && str_contains($api400['body'], 'invalid_json'), 'malformed JSON body to API answers 400 invalid_json', $api400['code'] . ' ' . $api400['body']);
$smHead = $http('HEAD', $base . '/sitemap.xml');
$smWeak = $http('GET', $base . '/sitemap.xml', ['headers' => ['If-None-Match: W/' . $hdr($smHead, 'ETag')]]);
$check($smHead['code'] === 200 && $smHead['body'] === '' && $smWeak['code'] === 304, 'HEAD /sitemap.xml has no body and weak W/ ETag matches for 304', $smHead['code'] . '/' . $smWeak['code']);
$feedHead = $http('HEAD', $base . '/feed.xml');
$feedWeak = $http('GET', $base . '/feed.xml', ['headers' => ['If-None-Match: W/' . $hdr($feedHead, 'ETag')]]);
$check($feedHead['code'] === 200 && $feedHead['body'] === '' && $feedWeak['code'] === 304, 'HEAD /feed.xml has no body and weak W/ ETag matches for 304', $feedHead['code'] . '/' . $feedWeak['code']);
$man1 = $http('GET', $base . '/manifest.php');
$man2 = $http('GET', $base . '/manifest.php');
$check($man1['code'] === 200 && !preg_match('/^Set-Cookie:/mi', $man1['headers']) && $hdr($man2, 'X-Ridhu-Cache') === 'HIT', '/manifest.php sets no session cookie and is cached', $man1['code'] . ' ' . $hdr($man2, 'X-Ridhu-Cache'));
$csArr = $http('POST', $base . '/comment-action.php', ['post' => '_csrf[]=bad&a=post']);
$check($csArr['code'] === 419 && !str_contains($csArr['body'], 'Array to string'), 'array _csrf[] to comment-action.php fails cleanly with 419 and no PHP warning', $csArr['code'] . ' ' . $csArr['body']);

$ipClear();
foreach ([$jar, $jar2, $jar3] as $j) { @unlink($j); }
