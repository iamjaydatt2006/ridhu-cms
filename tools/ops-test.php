<?php

declare(strict_types=1);

/**
 * Regression tests for 1.6.0's operational fixes, run inside an installed disposable copy that is served over HTTP:
 *
 *   php tools/ops-test.php --yes --base=http://127.0.0.1:8099 --user=ADMIN --pass=PASSWORD [--any-db]
 *
 *  - web cron: no token / malformed / wrong / valid token (403 from the CMS itself, before the application starts;
 *    a valid token runs the jobs); the X-Ridhu-Cron marker the hosting check relies on
 *  - application errors: an uncaught exception is recorded with a reference, secrets redacted; administrators see the
 *    reason on the 500 page and in Error Pages → Application errors; visitors see only the reference
 *  - settings values above 64 KB are saved (MEDIUMTEXT migration); release notes are cut to a bounded size
 *  - the main menu: a drop-down indicator for every item with sub-items, and only for those
 *  - the home page's top band carries its hidden spares and never repeats a story
 *
 * The database name must contain "test" (or --any-db). What it adds is removed. Exit 1 on the first failure.
 */
if (PHP_SAPI !== 'cli') { exit(2); }
$o = getopt('', ['yes', 'base:', 'user:', 'pass:', 'any-db']);
require dirname(__DIR__) . '/includes/bootstrap.php';

use App\AppErrors;
use App\Database;
use App\Settings;

if (!isset($o['yes'], $o['base'], $o['user'], $o['pass'])) { fwrite(STDERR, "usage: php tools/ops-test.php --yes --base=URL --user=ADMIN --pass=PASSWORD\n"); exit(2); }
if (!isset($o['any-db']) && !str_contains((string) config('db.name', ''), 'test')) { fwrite(STDERR, "The database name must contain \"test\" (or --any-db).\n"); exit(2); }
$base = rtrim((string) $o['base'], '/');

$pass = 0;
function ok(bool $c, string $what, string $detail = ''): void
{
    global $pass;
    if (!$c) { fwrite(STDERR, "FAIL: $what" . ($detail !== '' ? "\n      " . substr(preg_replace('/\s+/', ' ', $detail), 0, 600) : '') . "\n"); exit(1); }
    $pass++;
    echo "ok   $what\n";
}
/** @return array{code:int,body:string,headers:array<string,string>} */
function http(string $url, ?array $post = null, array $headers = [], ?string $jar = null): array
{
    $c = curl_init($url);
    $h = [];
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120, CURLOPT_HTTPHEADER => $headers,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $l) use (&$h): int { if (str_contains($l, ':')) { [$k, $v] = explode(':', $l, 2); $h[strtolower(trim($k))] = trim($v); } return strlen($l); }]);
    if ($jar !== null) { curl_setopt_array($c, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]); }
    if ($post !== null) { curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post)); }
    $b = (string) curl_exec($c);
    return ['code' => (int) curl_getinfo($c, CURLINFO_HTTP_CODE), 'body' => $b, 'headers' => $h];
}

// ---------------------------------------------------------------- web cron
$r = http($base . '/cron.php');
ok($r['code'] === 403 && ($r['headers']['x-ridhu-cron'] ?? '') === '1' && str_contains($r['body'], 'token required'), 'cron.php without a token: 403 from the CMS (X-Ridhu-Cron), nothing runs', $r['code'] . ' ' . $r['body']);
$r = http($base . '/cron.php?token=../../etc/passwd');
ok($r['code'] === 403 && str_contains($r['body'], 'wrong token'), 'a malformed token: 403');
$tok = App\Hosting::cronToken();
$wrong = str_repeat('0', 48) === $tok ? str_repeat('1', 48) : str_repeat('0', 48);
$r = http($base . '/cron.php?token=' . $wrong);
ok($r['code'] === 403 && str_contains($r['body'], 'wrong token'), 'a well-formed wrong token: 403 (compared in constant time)');
$r = http($base . '/cron.php', null, ['X-Cron-Token: ' . $wrong]);
ok($r['code'] === 403, 'a wrong token in the X-Cron-Token header: 403');
@unlink(APP_ROOT . '/storage/cache/cron-web.tick');
$r = http($base . '/cron.php?wait=1&token=' . $tok);
$j = json_decode($r['body'], true);
ok($r['code'] === 200 && is_array($j) && $j['ok'] === true && (($j['ran'] ?? false) === true || ($j['locked'] ?? false) === true), 'the valid token runs the scheduled jobs (or reports the run that holds the lock)', $r['body']);
$r = http($base . '/cron.php?token=' . $tok);
$j = json_decode($r['body'], true);
ok($r['code'] === 200 && ($j['ran'] ?? null) === false, 'a second start within 30 seconds does not run the jobs again', $r['body']);
$r = http($base . '/cron.php', ['token' => $tok]);
ok($r['code'] === 200 && (json_decode($r['body'], true)['ok'] ?? false) === true, 'POST with the token is accepted', $r['code'] . ' ' . $r['body']);
$c = curl_init($base . '/cron.php'); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => 'DELETE']); curl_exec($c);
ok((int) curl_getinfo($c, CURLINFO_HTTP_CODE) === 405, 'other methods: 405');
$cli = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(APP_ROOT . '/tools/cron.php') . ' --quiet; echo "exit=$?"');
ok(str_contains((string) $cli, 'exit=0'), 'the command-line cron runs without a token', (string) $cli);

// ---------------------------------------------------------------- application errors
$appErrors = static fn (): array => array_values(array_filter(array_map(static fn (string $l): mixed => json_decode($l, true), (array) @file(AppErrors::file(), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)), 'is_array'));   // records in storage/logs/app-errors.log
$find = static fn (string $ref): ?array => array_values(array_filter($appErrors(), static fn (array $r): bool => ($r['ref'] ?? '') === $ref))[0] ?? null;
$before = count($appErrors());
$secretDb = (string) config('db.pass', '');
$make = static fn (string $m): RuntimeException => new RuntimeException($m);   // created inside a function: the record has a call stack
$rec = AppErrors::record($make('ops-test failure; password=hunter2' . ($secretDb !== '' ? ' and ' . $secretDb : '')));
ok(preg_match('/^[0-9A-F]{8}$/', $rec['ref']) === 1 && count($appErrors()) === $before + 1, 'an error is recorded with an 8-character reference (' . $rec['ref'] . ')');
$stored = $find($rec['ref']);
ok($stored !== null && !str_contains(json_encode($stored), 'hunter2') && (strlen($secretDb) < 4 || !str_contains(json_encode($stored), $secretDb)), 'the stored record has the password and the database password redacted');
ok(str_starts_with($stored['where'], 'tools/ops-test.php:') && $stored['trace'] !== [], 'the record names the file and line (relative to the site) and the call stack');
$f = AppErrors::file();
ok(is_file($f) && (fileperms($f) & 0007) === 0, 'storage/logs/app-errors.log is not world-readable');
$r = http($base . '/storage/logs/app-errors.log');
ok(in_array($r['code'], [403, 404], true) && !str_contains($r['body'], $rec['ref']), 'the error log is not served over the web (HTTP ' . $r['code'] . ')');

// sign in; the admin has no screen that lists application errors any more
$jar = (string) tempnam(sys_get_temp_dir(), 'ops');
$l = http($base . '/admin/login.php', null, [], $jar);
preg_match('/name="_csrf" value="([^"]+)"/', $l['body'], $m);
http($base . '/admin/login.php', ['_csrf' => html_entity_decode($m[1] ?? ''), 'identifier' => $o['user'], 'password' => $o['pass']], [], $jar);
$r = http($base . '/admin/error-pages.php?tab=app&ref=' . $rec['ref'], null, [], $jar);
ok($r['code'] === 200 && !str_contains($r['body'], $rec['ref']) && !str_contains($r['body'], 'ops-test failure'), 'Error Pages does not list application errors (the tab is gone; the record stays in the private file)');
$anon = http($base . '/admin/error-pages.php');
ok(in_array($anon['code'], [302, 303, 401, 403], true), 'Error Pages needs an administrator (HTTP ' . $anon['code'] . ')');

// a real uncaught exception through the 500 handler: a visitor gets only the reference, an administrator the reason
$probe = APP_ROOT . '/ops-test-boom-' . bin2hex(random_bytes(4)) . '.php';
file_put_contents($probe, "<?php\nrequire __DIR__ . '/includes/bootstrap.php';\nthrow new LogicException('ops-test boom ' . 'secret=abc123');\n");
try {
    $v = http($base . '/' . basename($probe));
    $ref = $v['headers']['x-error-ref'] ?? '';
    ok($v['code'] === 500 && preg_match('/^[0-9A-F]{8}$/', $ref) === 1 && str_contains($v['body'], $ref) && !str_contains($v['body'], 'ops-test boom') && !str_contains($v['body'], basename($probe)), 'a visitor gets HTTP 500 with only the error reference, no message or path');
    // an admin page (the case seen in production: admin/article-edit.php): the admin session is open there
    $aprobe = APP_ROOT . '/admin/ops-test-boom-' . bin2hex(random_bytes(4)) . '.php';
    file_put_contents($aprobe, "<?php\nrequire __DIR__ . '/includes/guard.php';\nthrow new LogicException('ops-test admin boom ' . 'secret=abc123');\n");
    try {
        $a = http($base . '/admin/' . basename($aprobe), null, [], $jar);
        $refA = $a['headers']['x-error-ref'] ?? '';
        ok($a['code'] === 500 && str_contains($a['body'], 'ops-test admin boom') && $refA !== '' && str_contains($a['body'], $refA) && !str_contains($a['body'], 'abc123') && str_contains($a['body'], basename($aprobe)),
            'an administrator gets the reason, the file and line, and the reference (secret redacted)', substr(strip_tags($a['body']), 0, 300));
        $n = http($base . '/admin/' . basename($aprobe));
        ok(in_array($n['code'], [302, 303], true), 'the same admin page sends a visitor to the sign-in page (HTTP ' . $n['code'] . ')');
    } finally {
        @unlink($aprobe);
    }
    $j = http($base . '/' . basename($probe), null, ['Accept: application/json']);
    $jj = json_decode($j['body'], true);
    ok($j['code'] === 500 && is_array($jj) && preg_match('/^[0-9A-F]{8}$/', (string) ($jj['error']['ref'] ?? '')) === 1 && !isset($jj['error']['detail']), 'JSON clients get the reference, and no detail without a session');
    $ref2 = $find($ref);
    ok($ref2 !== null && $ref2['class'] === 'LogicException' && $ref2['method'] === 'GET', 'the visitor\'s error is in the record with its request');
} finally {
    @unlink($probe);
}

// ---------------------------------------------------------------- settings size and release notes
$type = strtolower((string) Database::scalar("SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'settings' AND COLUMN_NAME = 'setting_value'"));
ok($type === 'mediumtext', 'settings.setting_value is MEDIUMTEXT (' . $type . ')');
$big = str_repeat('é😀x', 30000);
Settings::set('ops_test_big', $big);
Settings::flush();
ok(Settings::raw('ops_test_big') === $big, 'a setting of ' . strlen($big) . ' bytes is saved and read back exactly');
Database::execute("DELETE FROM settings WHERE setting_key = 'ops_test_big'");
$long = str_repeat("A paragraph of release notes.\n\n", 1000);
$cut = App\Update\Releases::notes($long, 'https://example.test/r');
ok(mb_strlen($cut) <= App\Update\Releases::NOTES_MAX + 120 && str_contains($cut, 'https://example.test/r'), 'long release notes are cut to about ' . App\Update\Releases::NOTES_MAX . ' characters with a link to the full text');
ok(App\Update\Releases::notes('short', '') === 'short', 'short release notes are kept as they are');

// ---------------------------------------------------------------- navigation indicators follow the data
$home = http($base . '/');
$d = new DOMDocument();
@$d->loadHTML('<?xml encoding="utf-8"?>' . $home['body']);
$x = new DOMXPath($d);
$items = $x->query('//ul[@id="tpMenu"]/li[contains(concat(" ", normalize-space(@class), " "), " mi ")]');
ok($items->length > 0, 'the main menu has items (' . $items->length . ')');
$bad = [];
$withKids = 0;
foreach ($items as $li) {
    $kids = $x->query('./div[contains(@class,"drop")]//a', $li)->length;
    $btn = $x->query('./button[contains(@class,"mi-tg")]', $li)->item(0);
    if ($kids > 0) {
        $withKids++;
        $ctl = $btn instanceof DOMElement ? $btn->getAttribute('aria-controls') : '';
        $drop = $x->query('./div[@id="' . $ctl . '"]', $li)->length;
        if (!$btn || $btn->getAttribute('aria-expanded') !== 'false' || $drop !== 1) { $bad[] = trim($li->textContent); }
    } elseif ($btn) {
        $bad[] = 'indicator without sub-items: ' . trim($li->textContent);
    }
}
ok($bad === [], 'every menu item with sub-items has its indicator button (aria-expanded, aria-controls), items without have none' . ($withKids === 0 ? ' (no item with sub-items in this menu)' : " ($withKids with sub-items)"), implode(' | ', $bad));

// ---------------------------------------------------------------- home top band
$top = $x->query('//section[contains(@class,"hm-top")]')->item(0);
if ($top) {
    $spares = $x->query('.//*[@data-spare]', $top);
    $allHidden = true;
    foreach ($spares as $s) { if (!$s->hasAttribute('hidden')) { $allHidden = false; } }
    ok($allHidden, 'the top band\'s spare stories are sent hidden (' . $spares->length . ')');
    $hrefs = [];
    foreach ($x->query('//main//*[contains(@class,"hm-top") or contains(@class,"hm-sec") or contains(@class,"widget")]//h2/a | //main//h3/a | //main//*[contains(@class,"timeline")]//li/a') as $a) {
        $hrefs[] = $a->getAttribute('href');
    }
    $story = array_values(array_filter($hrefs, static fn (string $h): bool => str_contains($h, '/article/')));
    $dups = array_diff_assoc($story, array_unique($story));
    ok($dups === [], 'no story headline appears twice on the home page (spares included)', implode(', ', array_slice(array_unique($dups), 0, 5)));
} else {
    echo "skip home top band: not shown on this site\n";
}

echo "\n$pass checks passed\n";
