<?php

declare(strict_types=1);

/**
 * Admin panel routes, navigation and removed features, over HTTP:
 *
 *   php tools/admin-routes-test.php --yes --base=http://127.0.0.1:8099 --user=ADMIN --pass=PASSWORD [--any-db]
 *
 *  - authentication: every admin page sends a visitor to the sign-in page
 *  - every page the sidebar links to opens for an administrator (no 4xx, no 5xx, no PHP error text), the sidebar has
 *    no duplicate link, no empty group and none of the removed features
 *  - the removed features answer 404: Appearance, SEO Analyzer, SEO Audit, the footer newsletter endpoint; the tabs
 *    that are gone (error log, application errors, status checks, activity logs, SEO activity logs) do not render
 *  - authorization: a reporter cannot open administrator pages or the menus editor
 *  - the "appearance" permission is rewritten to "menus" by its migration, once and only where it was granted
 *
 * Needs a disposable database (the name contains "test", or --any-db). It adds one user and removes it. Exit 1 on failure.
 */
if (PHP_SAPI !== 'cli') { exit(2); }
$o = getopt('', ['yes', 'base:', 'user:', 'pass:', 'any-db']);
require dirname(__DIR__) . '/includes/bootstrap.php';

use App\Database;

if (!isset($o['yes'], $o['base'], $o['user'], $o['pass'])) { fwrite(STDERR, "usage: php tools/admin-routes-test.php --yes --base=URL --user=ADMIN --pass=PASSWORD [--any-db]\n"); exit(2); }
if (!isset($o['any-db']) && !str_contains((string) config('db.name', ''), 'test')) { fwrite(STDERR, "The database name must contain \"test\" (or --any-db).\n"); exit(2); }
$base = rtrim((string) $o['base'], '/');

$pass = 0;
function ok(bool $c, string $what, string $detail = ''): void
{
    global $pass;
    if (!$c) { fwrite(STDERR, "FAIL: $what" . ($detail !== '' ? "\n      " . substr((string) preg_replace('/\s+/', ' ', $detail), 0, 600) : '') . "\n"); exit(1); }
    $pass++;
    echo "ok   $what\n";
}
/** @return array{code:int,body:string,location:string} */
function http(string $url, ?array $post = null, ?string $jar = null): array
{
    $c = curl_init($url);
    $loc = '';
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $l) use (&$loc): int { if (stripos($l, 'location:') === 0) { $loc = trim(substr($l, 9)); } return strlen($l); }]);
    if ($jar !== null) { curl_setopt_array($c, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]); }
    if ($post !== null) { curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post)); }
    $b = (string) curl_exec($c);
    return ['code' => (int) curl_getinfo($c, CURLINFO_HTTP_CODE), 'body' => $b, 'location' => $loc];
}
function signIn(string $base, string $who, string $pw): string
{
    $jar = (string) tempnam(sys_get_temp_dir(), 'adm');
    $l = http($base . '/admin/login.php', null, $jar);
    preg_match('/name="_csrf" value="([^"]+)"/', $l['body'], $m);
    http($base . '/admin/login.php', ['_csrf' => html_entity_decode($m[1] ?? ''), 'identifier' => $who, 'password' => $pw], $jar);
    return $jar;
}

// ---------------------------------------------------------------- authentication
$pages = ['index.php', 'articles.php', 'categories.php', 'settings.php', 'navigation.php', 'seo.php', 'system.php', 'error-pages.php', 'backups.php', 'updates.php'];
$bad = [];
foreach ($pages as $p) {
    $r = http($base . '/admin/' . $p);
    if (!in_array($r['code'], [302, 303], true) || !str_contains($r['location'], 'login.php')) { $bad[] = "$p: HTTP {$r['code']}"; }
}
ok($bad === [], 'without a session every admin page sends the visitor to the sign-in page', implode('; ', $bad));

// ---------------------------------------------------------------- the sidebar of an administrator
$jar = signIn($base, (string) $o['user'], (string) $o['pass']);
$home = http($base . '/admin/index.php', null, $jar);
ok($home['code'] === 200, 'an administrator signs in and the dashboard opens', (string) $home['code']);
preg_match('#<aside class="sidebar".*?</aside>#s', $home['body'], $sb);
$side = $sb[0] ?? '';
preg_match_all('#<nav class="sb-nav" id="sb-([a-z]+)"[^>]*>(.*?)</nav>#s', $side, $groups, PREG_SET_ORDER);
$links = [];
$empty = [];
foreach ($groups as $g) {
    preg_match_all('#<a href="([^"]+)"#', $g[2], $hs);
    if ($hs[1] === []) { $empty[] = $g[1]; }
    foreach ($hs[1] as $h) { $links[] = html_entity_decode($h); }
}
ok($groups !== [] && $empty === [], 'the sidebar has navigation groups and none is empty', implode(',', $empty));
ok(count($links) === count(array_unique($links)), 'no sidebar link is listed twice', implode(', ', array_diff_assoc($links, array_unique($links))));
ok(!preg_match('/Appearance|SEO Analyzer|SEO Audit|Activity Logs|Cache Management/', $side), 'the sidebar names no removed feature');
$failed = [];
foreach ($links as $h) {
    $r = http($base . '/admin/' . $h, null, $jar);
    if ($r['code'] !== 200 || preg_match('/(Fatal error|Uncaught|Parse error)/', $r['body']) === 1) { $failed[] = "$h: HTTP {$r['code']}"; }
}
ok($failed === [], 'every sidebar link (' . count($links) . ') opens with HTTP 200 and no PHP error', implode('; ', $failed));

// tabs of pages that are linked once from the sidebar
$tabPages = ['seo.php?tab=sitemaps', 'seo.php?tab=robots', 'seo.php?tab=feeds', 'seo.php?tab=canonical', 'seo.php?tab=indexing', 'seo.php?tab=validation', 'system.php?tab=cache',
    'media-galleries.php', 'media-trash.php', 'media-settings.php', 'error-pages.php?tab=options', 'error-pages.php?tab=security', 'profile.php'];
$failed = [];
foreach ($tabPages as $h) {
    $r = http($base . '/admin/' . $h, null, $jar);
    if ($r['code'] !== 200 || preg_match('/(Fatal error|Uncaught|Parse error)/', $r['body']) === 1) { $failed[] = "$h: HTTP {$r['code']}"; }
}
ok($failed === [], 'the tabs of SEO, System, Media and Error Pages open', implode('; ', $failed));

// ---------------------------------------------------------------- removed features
$gone = ['appearance.php', 'appearance.js', 'seo-analyzer.php', 'seo-analyzer-api.php', 'seo-analyzer.js', 'seo-audit.php'];
$bad = [];
foreach ($gone as $f) {
    $r = http($base . '/admin/' . $f, null, $jar);
    if (!in_array($r['code'], [404, 410], true)) { $bad[] = "$f: HTTP {$r['code']}"; }
}
ok($bad === [], 'Appearance, SEO Analyzer and SEO Audit answer 404', implode('; ', $bad));
$r = http($base . '/newsletter.php');
ok(in_array($r['code'], [404, 410], true), 'the footer newsletter endpoint is gone (HTTP ' . $r['code'] . ')');
$r = http($base . '/', null, $jar);
ok($r['code'] === 200 && !str_contains($r['body'], 'ap-css') && !str_contains($r['body'], 'ap-preview-bar') && !str_contains($r['body'], 'id="newsletter"'), 'the public home page renders without Appearance output or a newsletter form');
foreach ([['error-pages.php?tab=log', 'Error log'], ['error-pages.php?tab=app', 'Application errors'], ['error-pages.php?tab=checks', 'HTTP status checks'],
          ['system.php?tab=logs', 'Activity Logs'], ['seo.php?tab=logs', 'SEO Activity Logs']] as [$u, $text]) {
    $r = http($base . '/admin/' . $u, null, $jar);
    ok($r['code'] === 200 && !str_contains($r['body'], $text), "{$u} no longer shows “{$text}”", (string) $r['code']);
}

// ---------------------------------------------------------------- authorization
$tag = bin2hex(random_bytes(3));
$pw = 'Rt-' . bin2hex(random_bytes(8)) . '!9';
Database::execute("INSERT INTO users (name, username, email, password_hash, role, status, created_at) VALUES (:n, :u, :e, :h, 'reporter', 'active', NOW())",
    [':n' => 'Routes Test ' . $tag, ':u' => 'routes-' . $tag, ':e' => 'routes-' . $tag . '@test.invalid', ':h' => password_hash($pw, PASSWORD_DEFAULT)]);
$uid = Database::lastInsertId();
$savedPerms = Database::scalar("SELECT setting_value FROM settings WHERE setting_key = 'role_permissions'");
try {
    $rj = signIn($base, 'routes-' . $tag, $pw);
    $r = http($base . '/admin/index.php', null, $rj);
    ok($r['code'] === 200, 'a reporter signs in');
    $bad = [];
    foreach (['settings.php', 'system.php', 'error-pages.php', 'navigation.php', 'backups.php', 'updates.php', 'permissions.php', 'hosting.php', 'seo.php'] as $p) {
        $r = http($base . '/admin/' . $p, null, $rj);
        if ($r['code'] === 200 && !str_contains($r['body'], 'name="identifier"')) { $bad[] = "$p: HTTP 200"; }
    }
    ok($bad === [], 'a reporter cannot open administrator pages, the menus editor or SEO management', implode('; ', $bad));
    preg_match('#<aside class="sidebar".*?</aside>#s', http($base . '/admin/index.php', null, $rj)['body'], $rs);
    ok(!preg_match('/Site Settings|Menus|Backup &amp; Restore|System Health|Permissions/', $rs[0] ?? ''), 'and the reporter\'s sidebar does not list them');

    // the permission "menus" opens the menus editor, and only that
    $perms = ['editor' => ['publish'], 'reporter' => ['menus'], 'author' => []];
    Database::execute("INSERT INTO settings (setting_key, setting_value) VALUES ('role_permissions', :v) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)", [':v' => json_encode($perms)]);
    App\Cache::forget('settings');
    $r = http($base . '/admin/navigation.php', null, $rj);
    ok($r['code'] === 200 && str_contains($r['body'], 'navApp'), 'a role granted "menus" opens the menus editor');
    $r = http($base . '/admin/settings.php', null, $rj);
    ok(!($r['code'] === 200 && !str_contains($r['body'], 'name="identifier"')), 'and still not Site Settings');

    // ---------------------------------------------------------------- the migration "appearance" → "menus"
    $migration = require dirname(__DIR__) . '/database/migrations/202612120001_menus_permission.php';
    $set = static fn (array $p) => Database::execute("INSERT INTO settings (setting_key, setting_value) VALUES ('role_permissions', :v) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)", [':v' => json_encode($p)]);
    $get = static fn (): array => json_decode((string) Database::scalar("SELECT setting_value FROM settings WHERE setting_key = 'role_permissions'"), true);
    $set(['editor' => ['publish', 'appearance'], 'reporter' => ['live'], 'author' => ['appearance', 'menus']]);
    $migration['up']();
    $after = $get();
    ok($after['editor'] === ['publish', 'menus'] && $after['reporter'] === ['live'] && $after['author'] === ['menus'], 'the migration turns "appearance" into "menus" where it was granted, once, and touches nothing else', json_encode($after));
    $migration['up']();
    ok($get() === $after, 'running it again changes nothing (idempotent)');
} finally {
    if ($savedPerms === false || $savedPerms === null) {
        Database::execute("DELETE FROM settings WHERE setting_key = 'role_permissions'");
    } else {
        Database::execute("UPDATE settings SET setting_value = :v WHERE setting_key = 'role_permissions'", [':v' => $savedPerms]);
    }
    Database::execute('DELETE FROM users WHERE id = :i', [':i' => $uid]);
}
echo "\nALL $pass CHECKS PASSED\n";
