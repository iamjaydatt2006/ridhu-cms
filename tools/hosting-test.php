<?php

declare(strict_types=1);

/**
 * Hosting compatibility end to end (Admin → Hosting & Server, cron.php, tools/cron.php, password recovery, SMTP).
 * Disposable copies only (the database name must contain "test", or add --any-db). Needs the fake SMTP server:
 *
 *   php tools/fake-smtp.php --port=2526 --dir=/tmp/smtp-out --auth=desk@test.local:smtp-pass &
 *   php tools/hosting-test.php --yes --base=http://127.0.0.1:8099 --user=ADMIN --pass=… --smtp-port=2526 --smtp-dir=/tmp/smtp-out
 *
 * Checks: the diagnostics page (admin only, every group, no secret in the page); SMTP settings saved to
 * config/mail.php (validation, file mode, password kept and never shown) and a test email through SMTP; the web cron
 * (403 without / with a wrong token, a run with the token, at most once in 30 s, never overlapping a running job,
 * turned off again); the command-line cron; password recovery (the same answer for unknown and known accounts, the
 * link by email, only a hash stored, weak password refused, the link works once, signing in with the new password,
 * the confirmation email, the per-account limit); the web server checks (rewriting, private paths, no scripts in uploads).
 * Everything the test creates is removed afterwards; config/mail.php is put back as it was.
 */
if (PHP_SAPI !== 'cli') { exit(2); }
$o = getopt('', ['yes', 'base:', 'user:', 'pass:', 'any-db', 'smtp-port:', 'smtp-dir:']);
require dirname(__DIR__) . '/includes/bootstrap.php';

use App\Database;
use App\Settings;

$db = (string) config('db.name', '');
$base = rtrim((string) ($o['base'] ?? ''), '/');
$smtpPort = (int) ($o['smtp-port'] ?? 0);
$smtpDir = rtrim((string) ($o['smtp-dir'] ?? ''), '/');
if (!isset($o['yes']) || $base === '' || !isset($o['user'], $o['pass']) || $smtpPort <= 0 || $smtpDir === '' || (!str_contains(strtolower($db), 'test') && !isset($o['any-db']))) {
    fwrite(STDERR, "Run in a disposable copy: php tools/hosting-test.php --yes --base=URL --user=ADMIN --pass=PASSWORD --smtp-port=2526 --smtp-dir=/tmp/smtp-out (database \"$db\")\n");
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
$http = static function (string $method, string $path, $body = null, ?string $jar = null, array $headers = []) use ($base): array {
    $c = curl_init(preg_match('#^https?://#', $path) ? $path : $base . $path);
    curl_setopt_array($c, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 120, CURLOPT_HTTPHEADER => $headers]
        + ($jar !== null ? [CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar] : []) + ($body !== null ? [CURLOPT_POSTFIELDS => $body] : []));
    $b = (string) curl_exec($c);
    $r = ['code' => (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE), 'body' => $b, 'loc' => (string) curl_getinfo($c, CURLINFO_REDIRECT_URL)];
    return $r;
};
$csrf = static fn (string $html): string => preg_match('/name="_csrf" value="([^"]+)"/', $html, $m) ? html_entity_decode($m[1]) : '';
$setting = static fn (string $k): string => (string) (Database::scalar('SELECT setting_value FROM settings WHERE setting_key = :k', [':k' => $k]) ?: '');
$mails = static function () use ($smtpDir): array {
    $out = [];
    foreach (glob($smtpDir . '/*.eml') ?: [] as $f) {
        $raw = (string) file_get_contents($f);
        [$head, $body] = array_pad(explode("\r\n\r\n", $raw, 2), 2, '');
        $out[$f] = ['to' => preg_match('/^X-Fake-To: (.*)$/mi', $head, $m) ? trim($m[1]) : '', 'head' => $head,
                    'text' => (string) base64_decode(str_replace(["\r", "\n"], '', $body), true) ?: $body];
    }
    return $out;
};
$newMail = static function (array $before, string $to, int $wait = 8) use ($mails): ?array {
    for ($i = 0; $i < $wait * 4; $i++) {
        foreach ($mails() as $f => $m) {
            if (!isset($before[$f]) && str_contains($m['to'], $to)) {
                return $m;
            }
        }
        usleep(250000);
    }
    return null;
};
$login = static function (string $user, string $pw, string $jar) use ($http, $csrf): bool {
    $p = $http('GET', '/admin/login.php', null, $jar);
    Database::execute('DELETE FROM login_attempts');
    $r = $http('POST', '/admin/login.php', http_build_query(['_csrf' => $csrf($p['body']), 'identifier' => $user, 'password' => $pw]), $jar);
    return $r['code'] === 302 && str_contains($r['loc'], 'admin/index.php');
};

$tmp = sys_get_temp_dir() . '/hostingtest-' . bin2hex(random_bytes(4));
mkdir($tmp, 0700);
$jar = $tmp . '/admin';
if (!$login((string) $o['user'], (string) $o['pass'], $jar)) { fwrite(STDERR, "Could not sign in.\n"); exit(2); }

// ---------------------------------------------------------------- fixtures and cleanup
$mailFile = APP_ROOT . '/config/mail.php';
$mailBefore = is_file($mailFile) ? (string) file_get_contents($mailFile) : null;
$keep = ['cron_token' => Settings::raw('cron_token'), 'mail_test_last' => Settings::raw('mail_test_last'), 'hosting_http_checks' => Settings::raw('hosting_http_checks')];
$made = [];
$pwHash = password_hash('Editor-Pass-2026!', PASSWORD_BCRYPT);
foreach (['ht_editor' => 'editor', 'ht_reporter' => 'reporter'] as $u => $role) {
    Database::execute('DELETE FROM users WHERE username = :u', [':u' => $u]);
    Database::execute("INSERT INTO users (name, email, username, password_hash, role, status, created_at) VALUES (:n, :e, :u, :h, :r, 'active', NOW())",
        [':n' => 'Hosting Test ' . $role, ':e' => $u . '@test.local', ':u' => $u, ':h' => $pwHash, ':r' => $role]);
    $made[$u] = Database::lastInsertId();
}
register_shutdown_function(static function () use (&$made, $mailFile, $mailBefore, $keep, $tmp): void {
    foreach ($made as $id) {
        Database::execute('DELETE FROM password_resets WHERE user_id = :u', [':u' => $id]);
        Database::execute('DELETE FROM users WHERE id = :u', [':u' => $id]);
    }
    if ($mailBefore === null) { @unlink($mailFile); } else { file_put_contents($mailFile, $mailBefore); }
    foreach ($keep as $k => $v) {
        $v === null ? Database::execute('DELETE FROM settings WHERE setting_key = :k', [':k' => $k]) : Settings::set($k, $v);
    }
    foreach (glob(APP_ROOT . '/storage/cache/pwreset_*.cache') ?: [] as $f) { @unlink($f); }
    @unlink(APP_ROOT . '/storage/cache/cron-web.tick');
    foreach (glob($tmp . '/*') ?: [] as $f) { @unlink($f); }
    @rmdir($tmp);
});
foreach (glob(APP_ROOT . '/storage/cache/pwreset_*.cache') ?: [] as $f) { @unlink($f); }

// ---------------------------------------------------------------- the diagnostics page
$section('Admin → Hosting & Server');
$page = $http('GET', '/admin/hosting.php', null, $jar);
$check($page['code'] === 200 && str_contains($page['body'], '<h1>Hosting &amp; Server</h1>'), 'the page opens for an administrator', 'HTTP ' . $page['code']);
foreach (['Server', 'PHP extensions', 'PHP limits', 'Files and folders', 'Scheduled tasks (cron)', 'Email', 'Images', 'Backups and updates', 'Security', 'Web server', 'Cron jobs', 'Email (SMTP)'] as $g) {
    if (!str_contains($page['body'], '>' . htmlspecialchars($g, ENT_QUOTES) . '<')) { $check(false, 'group shown: ' . $g); }
}
$check(preg_match_all('/class="pill p-(pub|pend|rej|draft)"/', $page['body']) > 30, 'every check has a Pass / Warning / Fail / Info result', (string) preg_match_all('/class="pill p-/', $page['body']));
$check(str_contains($page['body'], 'tools/cron.php') && str_contains($page['body'], 'data-copy-text'), 'the cron command is shown with a copy button');
$dbPass = (string) config('db.pass', '');
// a very short password (the CI database's is "ci") occurs in any page by chance; only a real one can be searched for
$check(strlen($dbPass) < 8 || !str_contains($page['body'], $dbPass), 'the database password is not in the page' . (strlen($dbPass) < 8 ? ' (too short to search for here)' : ''));
$ej = $tmp . '/editor';
$check($login('ht_editor', 'Editor-Pass-2026!', $ej), 'an editor can sign in');
$ep = $http('GET', '/admin/hosting.php', null, $ej);
$check($ep['code'] !== 200 || !str_contains($ep['body'], 'Hosting &amp; Server</h1>'), 'an editor cannot open it', 'HTTP ' . $ep['code']);
$ec = $http('POST', '/admin/hosting.php', http_build_query(['_csrf' => $csrf($http('GET', '/admin/index.php', null, $ej)['body']), 'action' => 'cron_on']), $ej);
$check($setting('cron_token') === (string) ($keep['cron_token'] ?? ''), 'an editor cannot turn the web cron on', 'HTTP ' . $ec['code']);
$nc = $http('POST', '/admin/hosting.php', http_build_query(['action' => 'cron_on']), $jar);
$check($nc['code'] >= 400 && $setting('cron_token') === (string) ($keep['cron_token'] ?? ''), 'an administrator form without the CSRF token is refused', 'HTTP ' . $nc['code']);

// ---------------------------------------------------------------- SMTP settings and test email
$section('Email (SMTP) settings and test');
$post = static function (array $f) use ($http, $jar, $csrf): array {
    $t = $csrf($http('GET', '/admin/hosting.php', null, $jar)['body']);
    return $http('POST', '/admin/hosting.php', http_build_query($f + ['_csrf' => $t]), $jar);
};
@unlink($mailFile);
$r = $post(['action' => 'mail_save', 'host' => 'https://smtp.example.com', 'port' => '465', 'encryption' => 'ssl', 'username' => 'x', 'password' => 'y']);
$check($r['code'] === 200 && str_contains($r['body'], 'Enter the SMTP server name only') && !is_file($mailFile), 'an invalid server name is refused (nothing saved)');
$r = $post(['action' => 'mail_save', 'host' => '127.0.0.1', 'port' => (string) $smtpPort, 'encryption' => 'none', 'username' => 'desk@test.local', 'password' => 'smtp-pass', 'from_email' => 'desk@test.local', 'from_name' => 'Hosting Test Desk']);
$check($r['code'] === 302 && is_file($mailFile), 'valid settings are saved to config/mail.php', 'HTTP ' . $r['code']);
clearstatcache();
$check(is_file($mailFile) && (fileperms($mailFile) & 0777) === 0640, 'config/mail.php is readable only by the account (0640)', is_file($mailFile) ? sprintf('%04o', fileperms($mailFile) & 0777) : 'missing');
$page = $http('GET', '/admin/hosting.php', null, $jar);
$check(!str_contains($page['body'], 'smtp-pass') && str_contains($page['body'], 'Leave empty to keep the saved password'), 'the saved password is never shown again');
$r = $post(['action' => 'mail_save', 'host' => '127.0.0.1', 'port' => (string) $smtpPort, 'encryption' => 'none', 'username' => 'desk@test.local', 'password' => '', 'keep_password' => '1', 'from_email' => 'desk@test.local', 'from_name' => 'Hosting Test Desk 2']);
$saved = (static fn (string $f) => include $f)($mailFile);
$check(is_array($saved) && $saved['password'] === 'smtp-pass' && $saved['from_name'] === 'Hosting Test Desk 2', 'saving with an empty password keeps the saved one');
$check($http('GET', '/config/mail.php')['code'] !== 200 || trim($http('GET', '/config/mail.php')['body']) === '', 'config/mail.php cannot be read over the web');
$before = $mails();
$r = $post(['action' => 'mail_test', 'to' => 'inbox@test.local']);
$m = $newMail($before, 'inbox@test.local');
$check($m !== null && str_contains($m['text'], 'outgoing email works'), 'the test email is delivered through SMTP', $m === null ? 'no message at the fake server' : '');
$check($m !== null && str_contains($m['head'], 'Hosting Test Desk 2') && str_contains($m['head'], 'desk@test.local'), 'it uses the saved sender name and address');
$t = json_decode($setting('mail_test_last'), true);
$check(is_array($t) && !empty($t['ok']), 'the result is recorded for the diagnostics page');
$r = $post(['action' => 'mail_save', 'host' => '127.0.0.1', 'port' => (string) $smtpPort, 'encryption' => 'none', 'username' => 'desk@test.local', 'password' => 'wrong-pass', 'from_email' => 'desk@test.local', 'from_name' => 'x']);
$r = $post(['action' => 'mail_test', 'to' => 'inbox@test.local']);
$t = json_decode($setting('mail_test_last'), true);
$check(is_array($t) && empty($t['ok']) && str_contains((string) $t['error'], '535'), 'a wrong SMTP password is reported as a failure', (string) ($t['error'] ?? ''));
$post(['action' => 'mail_save', 'host' => '127.0.0.1', 'port' => (string) $smtpPort, 'encryption' => 'none', 'username' => 'desk@test.local', 'password' => 'smtp-pass', 'from_email' => 'desk@test.local', 'from_name' => 'Hosting Test Desk']);

// ---------------------------------------------------------------- web cron
$section('Web cron (cron.php)');
Settings::set('cron_token', '');
@unlink(APP_ROOT . '/storage/cache/cron-web.tick');
$r = $http('GET', '/cron.php');
$check($r['code'] === 403 && str_contains($r['body'], 'token required'), 'a request without a token answers 403 before the application starts', 'HTTP ' . $r['code']);
$r = $http('GET', '/cron.php?token=' . str_repeat('a', 48));
$check($r['code'] === 403 && str_contains($r['body'], 'not set up'), 'without a token set up, a token answers 403 "not set up"', 'HTTP ' . $r['code']);
$post(['action' => 'cron_on']);
Settings::flush();
$tok = $setting('cron_token');
$check((bool) preg_match('/^[a-f0-9]{48}$/', $tok), 'turning it on creates a 192-bit secret');
$check($http('GET', '/cron.php?token=' . str_repeat('0', 48))['code'] === 403, 'a wrong token answers 403');
$check($http('GET', '/cron.php')['code'] === 403, 'no token answers 403');
$r = $http('GET', '/cron.php?token=' . $tok . '&wait=1');
$j = json_decode($r['body'], true);
$check($r['code'] === 200 && is_array($j) && $j['ran'] === true, 'with the token the scheduled tasks run', substr($r['body'], 0, 160));
$last = json_decode($setting('cron_last'), true);
$check(is_array($last) && ($last['source'] ?? '') === 'web', 'the run is recorded as a web cron run');
$r = $http('GET', '/cron.php?token=' . $tok . '&wait=1');
$j = json_decode($r['body'], true);
$check(is_array($j) && $j['ran'] === false, 'a second call within 30 seconds does not start another run');
$r = $http('POST', '/cron.php?wait=1', '', null, ['X-Cron-Token: ' . $tok]);
$check($r['code'] === 200, 'the token is also accepted in the X-Cron-Token header', 'HTTP ' . $r['code']);
@unlink(APP_ROOT . '/storage/cache/cron-web.tick');
$h = fopen(APP_ROOT . '/storage/cache/cron.lock', 'c');
flock($h, LOCK_EX);
$r = $http('GET', '/cron.php?token=' . $tok . '&wait=1');
flock($h, LOCK_UN);
fclose($h);
$j = json_decode($r['body'], true);
$check(is_array($j) && $j['ran'] === false && $j['locked'] === true, 'a run never overlaps a run that is still working', substr($r['body'], 0, 120));
@unlink(APP_ROOT . '/storage/cache/cron-web.tick');
$t0 = microtime(true);
$r = $http('GET', '/cron.php?token=' . $tok);
$check($r['code'] === 200 && str_contains($r['body'], '"accepted":true'), 'without wait=1 it answers at once (cron services with short timeouts)', round(microtime(true) - $t0, 2) . ' s');
sleep(2);
$post(['action' => 'cron_off']);
Settings::flush();
$check($http('GET', '/cron.php?token=' . $tok)['code'] === 403, 'turned off, the old address answers 403');

// ---------------------------------------------------------------- command-line cron
$section('Command-line cron (tools/cron.php)');
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(APP_ROOT . '/tools/cron.php') . ' 2>&1', $out, $code);
$check($code === 0 && str_contains(implode("\n", $out), 'sitemaps checked'), 'it runs every job', 'exit ' . $code . ': ' . substr(implode(' | ', $out), 0, 200));
$last = json_decode($setting('cron_last'), true);
$check(is_array($last) && ($last['source'] ?? '') === 'cli', 'the run is recorded as a command-line run');
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(APP_ROOT . '/tools/cron.php') . ' --quiet 2>&1', $out2, $code2);
$check($code2 === 0 && $out2 === [], '--quiet prints nothing (hPanel / cPanel keep cron output)');
$wh = $http('GET', '/tools/cron.php');
$check($wh['code'] !== 200 || $wh['body'] === '', 'tools/cron.php is not reachable over the web', 'HTTP ' . $wh['code']);

// ---------------------------------------------------------------- password recovery
$section('Password recovery');
$fp = $http('GET', '/admin/forgot-password.php');
$check($fp['code'] === 200 && str_contains($fp['body'], 'Forgot your password?'), 'the page opens without signing in');
$check(str_contains($http('GET', '/admin/login.php')['body'], 'forgot-password.php'), 'the sign-in page links to it');
$ask = static function (string $who) use ($http, $csrf): array {
    $jarF = sys_get_temp_dir() . '/ht-f-' . bin2hex(random_bytes(3));
    $p = $http('GET', '/admin/forgot-password.php', null, $jarF);
    $r = $http('POST', '/admin/forgot-password.php', http_build_query(['_csrf' => $csrf($p['body']), 'identifier' => $who]), $jarF);
    @unlink($jarF);
    return $r;
};
$text = static fn (array $r): string => preg_match('#<div class="notice notice--ok"[^>]*>(.*?)</div>#s', $r['body'], $m) ? trim(strip_tags($m[1])) : '';
$before = $mails();
$a = $ask('nobody-' . bin2hex(random_bytes(3)) . '@test.local');
$b = $ask('ht_reporter');
$check($a['code'] === 200 && $text($a) !== '' && $text($a) === $text($b), 'unknown and existing accounts get the same answer');
$m = $newMail($before, 'ht_reporter@test.local');
$check($m !== null, 'the account receives the email (through SMTP)');
$link = $m !== null && preg_match('#(https?://\S+/admin/reset-password\.php\?token=([a-f0-9]{64}))#', $m['text'], $lm) ? $lm : null;
$check($link !== null, 'the email holds a reset link');
$token = $link[2] ?? '';
$stored = (string) Database::scalar('SELECT token_hash FROM password_resets WHERE user_id = :u ORDER BY id DESC LIMIT 1', [':u' => $made['ht_reporter']]);
$check($stored !== '' && $stored !== $token && hash_equals($stored, hash('sha256', $token)), 'only the SHA-256 of the token is stored');
$check($http('GET', '/admin/reset-password.php?token=' . str_repeat('a', 64))['body'] !== '' && str_contains($http('GET', '/admin/reset-password.php?token=' . str_repeat('a', 64))['body'], 'expired or was already used'), 'an unknown token is refused');
$rj = $tmp . '/reset';
$rp = $http('GET', '/admin/reset-password.php?token=' . $token, null, $rj);
$check($rp['code'] === 200 && str_contains($rp['body'], 'ht_reporter') && str_contains($rp['body'], 'name="password"'), 'the link opens the new-password form');
$check(str_contains($rp['body'], 'no-referrer'), 'the page sends no Referer (the token stays private)');
$weak = $http('POST', '/admin/reset-password.php', http_build_query(['_csrf' => $csrf($rp['body']), 'token' => $token, 'password' => 'short', 'confirm' => 'short']), $rj);
$check(str_contains($weak['body'], 'notice--err') && (string) Database::scalar('SELECT password_hash FROM users WHERE id = :u', [':u' => $made['ht_reporter']]) === $pwHash, 'a weak password is refused (nothing changed)');
$before = $mails();
$new = 'Fresh-Reset-Pass-2026!';
$ok = $http('POST', '/admin/reset-password.php', http_build_query(['_csrf' => $csrf($weak['body']), 'token' => $token, 'password' => $new, 'confirm' => $new]), $rj);
$check(str_contains($ok['body'], 'Your password has been changed'), 'a strong password is saved');
$check($login('ht_reporter', $new, $tmp . '/rep'), 'signing in with the new password works');
$check(!$login('ht_reporter', 'Editor-Pass-2026!', $tmp . '/rep2'), 'the old password no longer works');
$check($newMail($before, 'ht_reporter@test.local') !== null, 'a confirmation email is sent');
$again = $http('GET', '/admin/reset-password.php?token=' . $token);
$check(str_contains($again['body'], 'expired or was already used'), 'the link works only once');
Database::execute('DELETE FROM password_resets WHERE user_id = :u', [':u' => $made['ht_reporter']]);
foreach (glob(APP_ROOT . '/storage/cache/pwreset_*.cache') ?: [] as $f) { @unlink($f); }
$before = $mails();
for ($i = 0; $i < 4; $i++) { $ask('ht_editor@test.local'); }
sleep(2);
$sent = count(array_filter(array_diff_key($mails(), $before), static fn ($x) => str_contains($x['to'], 'ht_editor@test.local')));
$check($sent === 3, 'at most 3 links an hour per account', $sent . ' sent');
foreach (glob(APP_ROOT . '/storage/cache/pwreset_*.cache') ?: [] as $f) { @unlink($f); }
for ($i = 0; $i < 6; $i++) { $ask('nobody' . $i . '@test.local'); }
$before = $mails();
Database::execute('DELETE FROM password_resets WHERE user_id = :u', [':u' => $made['ht_editor']]);
$ask('ht_editor');
sleep(2);
$check(count(array_filter(array_diff_key($mails(), $before), static fn ($x) => str_contains($x['to'], 'ht_editor@test.local'))) === 0, 'more than 5 requests an hour from one address are ignored');

// ---------------------------------------------------------------- web server checks
$section('Web server checks');
$r = $post(['action' => 'http_checks']);
$hc = json_decode($setting('hosting_http_checks'), true);
$by = [];
foreach ((array) ($hc['checks'] ?? []) as $c) { $by[$c[0]] = $c; }
$check(isset($by['URL rewriting (.htaccess)']) && $by['URL rewriting (.htaccess)'][1] === 'pass', 'URL rewriting works', $by['URL rewriting (.htaccess)'][2] ?? '');
$check(isset($by['Private folders and files']) && $by['Private folders and files'][1] === 'pass', 'no private path can be read', $by['Private folders and files'][2] ?? '');
$check(isset($by['Scripts in uploads']) && $by['Scripts in uploads'][1] === 'pass', 'PHP files in uploads are not executed', $by['Scripts in uploads'][2] ?? '');
$check(isset($by['Web cron without token']) && $by['Web cron without token'][1] === 'pass', 'cron.php refuses calls without the token');
$check(glob(APP_ROOT . '/assets/uploads/ridhu-exec-probe-*') === [], 'the probe file is removed');
$check(!empty($hc['loopback']), 'the site reaches its own address (updates need it)');

echo "\n" . ($fail === 0 ? 'OK' : 'FAILED') . ": $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
