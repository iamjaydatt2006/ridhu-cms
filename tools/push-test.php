<?php

declare(strict_types=1);

/**
 * Push notification system tests (App\Push\*, App\WebPush, api/v1/push/*).
 *
 *   php tools/push-test.php --yes [--base=http://127.0.0.1:8099] [--python]
 *
 * A local fake push service (php -S 127.0.0.1:8096) answers like the browser vendors do: 201, 404/410 (expired),
 * 400/403 (rejected), 429 with Retry-After, 500. Every message it receives is decrypted with the test subscriber's
 * own private key (RFC 8291) and its VAPID token is verified (RFC 8292, ES256). With --python the encrypted
 * messages are also decrypted by the independent http_ece library (needs `uv`; downloads it into a temporary
 * environment). DESTRUCTIVE for test data only: it creates subscriptions on 127.0.0.1, notifications, templates,
 * groups and two stories, and deletes all of them at the end. It refuses to run when the database has real
 * (non-test) active subscribers, so nobody receives a test message.
 */

if (PHP_SAPI !== 'cli' || !in_array('--yes', $argv, true)) {
    fwrite(STDERR, "Run with --yes (creates and deletes test data).\n");
    exit(2);
}
$opt = [];
foreach ($argv as $a) {
    if (preg_match('/^--([a-z]+)(?:=(.*))?$/', $a, $m)) { $opt[$m[1]] = $m[2] ?? '1'; }
}
require dirname(__DIR__) . '/includes/bootstrap.php';

use App\Database;
use App\Push\Config;
use App\Push\Notifications;
use App\Push\Payload;
use App\Push\Schema;
use App\Push\Sender;
use App\Push\Subscribers;
use App\Push\Templates;
use App\Settings;
use App\WebPush;

$pass = 0;
$fail = 0;
$check = static function (bool $ok, string $what, string $detail = '') use (&$pass, &$fail): void {
    if ($ok) { $pass++; echo "PASS $what\n"; } else { $fail++; echo "FAIL $what" . ($detail !== '' ? " — $detail" : '') . "\n"; }
};
Schema::ensure();
$real = (int) Database::scalar("SELECT COUNT(*) FROM push_subscriptions WHERE status = 'active' AND is_test = 0 AND endpoint NOT LIKE 'http://127.0.0.1:8096/%'");
if ($real > 0) {
    fwrite(STDERR, "This database has $real real active subscriber(s). Run the test on a copy.\n");
    exit(2);
}

// ---------------------------------------------------------------- settings to restore, a fake push service
$keep = [];
foreach (['push_enabled', 'push_mode', 'push_auto', 'push_require_approval', 'push_rate_per_minute', 'push_concurrency', 'push_article_image'] as $k) {
    $keep[$k] = Settings::raw($k);
}
Settings::set('push_enabled', '1');
Settings::set('push_rate_per_minute', '1200');
Settings::set('push_concurrency', '5');
WebPush::$anyEndpoint = true;

$dir = sys_get_temp_dir() . '/ridhu-push-test-' . getmypid();
@mkdir($dir);
$log = $dir . '/requests.log';
file_put_contents($dir . '/router.php', '<?php
$path = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);
$h = function_exists("getallheaders") ? getallheaders() : [];
file_put_contents(' . var_export($log, true) . ', json_encode(["path" => $path, "headers" => $h, "body" => base64_encode(file_get_contents("php://input"))]) . "\n", FILE_APPEND | LOCK_EX);
$state = ' . var_export($dir, true) . ' . "/state-" . md5($path);
if (str_starts_with($path, "/busy")) { $n = (int) @file_get_contents($state); file_put_contents($state, (string) ($n + 1)); if ($n === 0) { header("Retry-After: 1"); http_response_code(429); echo "slow down"; exit; } }
$code = match (true) { str_starts_with($path, "/gone") => 410, str_starts_with($path, "/nf") => 404, str_starts_with($path, "/bad") => 400, str_starts_with($path, "/forbid") => 403, str_starts_with($path, "/err") => 500, default => 201 };
http_response_code($code); echo $code >= 300 ? "error $code" : "";
');
$srv = proc_open(['php', '-S', '127.0.0.1:8096', $dir . '/router.php'], [1 => ['file', $dir . '/srv.out', 'a'], 2 => ['file', $dir . '/srv.out', 'a']], $pipes);
for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', 8096) === false; $i++) { usleep(100000); }
$requests = static function () use ($log): array {
    return is_file($log) ? array_map(static fn ($l) => json_decode($l, true), array_filter(explode("\n", (string) file_get_contents($log)))) : [];
};
$clearLog = static fn () => @unlink($log);

// ---------------------------------------------------------------- subscriber keys and decryption (RFC 8291)
$subs = [];
$mkKey = static function (): array {
    $k = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    $d = openssl_pkey_get_details($k);
    $pub = "\x04" . str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT);
    openssl_pkey_export($k, $pem);
    return ['key' => $k, 'pem' => $pem, 'pub' => $pub, 'auth' => random_bytes(16)];
};
$pointPem = static fn (string $p): string => "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode(hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $p), 64, "\n") . "-----END PUBLIC KEY-----\n";
$decrypt = static function (string $body, array $k) use ($pointPem): ?string {
    $salt = substr($body, 0, 16);
    $idlen = ord($body[20]);
    $asPub = substr($body, 21, $idlen);
    $ct = substr($body, 21 + $idlen);
    $ecdh = openssl_pkey_derive($pointPem($asPub), $k['key'], 32);
    $ikm = hash_hkdf('sha256', $ecdh, 32, "WebPush: info\0" . $k['pub'] . $asPub, $k['auth']);
    $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
    $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
    $pt = openssl_decrypt(substr($ct, 0, -16), 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, substr($ct, -16));
    return $pt === false ? null : rtrim(substr($pt, 0, (int) strrpos($pt, "\x02")), "\0");
};
$verifyVapid = static function (string $auth, string $endpoint) use ($pointPem): array {
    if (!preg_match('/^vapid t=([^,]+), k=(\S+)$/', $auth, $m)) { return [false, 'no vapid header']; }
    [$h, $b, $s] = explode('.', $m[1]);
    $raw = WebPush::unb64u($s);
    $int = static function (string $x): string { $x = ltrim($x, "\0"); if (ord($x[0]) & 0x80) { $x = "\0" . $x; } return "\x02" . chr(strlen($x)) . $x; };
    $seq = $int(substr($raw, 0, 32)) . $int(substr($raw, 32));
    $der = "\x30" . chr(strlen($seq)) . $seq;
    $ok = openssl_verify($h . '.' . $b, $der, $pointPem(WebPush::unb64u($m[2])), OPENSSL_ALGO_SHA256) === 1;
    $claims = json_decode(WebPush::unb64u($b), true);
    $p = parse_url($endpoint);
    $aud = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
    return [$ok && $claims['aud'] === $aud && $claims['exp'] > time() && $claims['exp'] <= time() + 86400 && preg_match('#^(mailto:|https?://)#', $claims['sub']) === 1 && $m[2] === WebPush::keys()['public'], json_encode($claims)];
};
$addSub = static function (string $path, string $ua) use (&$subs, $mkKey): int {
    $k = $mkKey();
    $ep = 'http://127.0.0.1:8096/' . $path . '/' . bin2hex(random_bytes(6));
    WebPush::subscribe($ep, WebPush::b64u($k['pub']), WebPush::b64u($k['auth']), $ua, ['lang' => 'en']);
    $id = (int) Database::scalar('SELECT id FROM push_subscriptions WHERE endpoint_hash = :h', [':h' => hash('sha256', $ep)]);
    Database::execute('UPDATE push_subscriptions SET is_test = 1 WHERE id = :i', [':i' => $id]);
    $subs[$id] = $k + ['endpoint' => $ep];
    return $id;
};
$UA = [
    'chrome-win' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
    'edge' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0',
    'firefox' => 'Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0',
    'android' => 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36',
    'ff-android' => 'Mozilla/5.0 (Android 14; Mobile; rv:133.0) Gecko/133.0 Firefox/133.0',
    'iphone' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1',
    'tablet' => 'Mozilla/5.0 (Linux; Android 14; SM-X710) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
];
$created = ['notifications' => [], 'templates' => [], 'groups' => [], 'articles' => []];

try {
    // ============================================================ subscriptions
    $c = Subscribers::classify($UA['edge'], 'https://wns2-par02p.notify.windows.com/w/?token=x');
    $check($c === ['browser' => 'edge', 'device' => 'desktop', 'os' => 'windows', 'service' => 'windows'], 'classify Edge on Windows (WNS)', json_encode($c));
    $c = Subscribers::classify($UA['android'], 'https://fcm.googleapis.com/fcm/send/x');
    $check($c['browser'] === 'chrome' && $c['device'] === 'mobile' && $c['os'] === 'android' && $c['service'] === 'fcm', 'classify Chrome Android (FCM)');
    $check(Subscribers::classify($UA['iphone'], 'https://web.push.apple.com/x')['browser'] === 'safari' && Subscribers::classify($UA['tablet'])['device'] === 'tablet', 'classify Safari iPhone and an Android tablet');
    $check(Subscribers::classify($UA['ff-android'])['browser'] === 'firefox' && Subscribers::classify($UA['ff-android'])['device'] === 'mobile', 'classify Firefox Android');

    $ok1 = $addSub('ok', $UA['chrome-win']);
    $check($ok1 > 0 && Database::selectOne('SELECT status, browser, device, lang FROM push_subscriptions WHERE id = :i', [':i' => $ok1]) == ['status' => 'active', 'browser' => 'chrome', 'device' => 'desktop', 'lang' => 'en'], 'subscription created and classified');
    $before = (int) Database::scalar('SELECT COUNT(*) FROM push_subscriptions');
    WebPush::subscribe($subs[$ok1]['endpoint'], WebPush::b64u($subs[$ok1]['pub']), WebPush::b64u($subs[$ok1]['auth']), $UA['chrome-win']);
    $check((int) Database::scalar('SELECT COUNT(*) FROM push_subscriptions') === $before, 'subscribing again updates the same record (no duplicate)');
    $check(!WebPush::subscribe('http://127.0.0.1:8096/x', 'bad', 'bad'), 'invalid keys are refused');
    WebPush::$anyEndpoint = false;
    $check(!WebPush::subscribe('https://evil.example.com/push/1', WebPush::b64u($subs[$ok1]['pub']), WebPush::b64u($subs[$ok1]['auth'])), 'endpoints outside the known push services are refused');
    $check(WebPush::endpointAllowed('https://fcm.googleapis.com/fcm/send/abc') && WebPush::endpointAllowed('https://updates.push.services.mozilla.com/wpush/v2/x') && WebPush::endpointAllowed('https://web.push.apple.com/x'), 'FCM, Mozilla and Apple endpoints are allowed');
    WebPush::$anyEndpoint = true;
    $tmp = $addSub('ok', $UA['firefox']);
    WebPush::unsubscribe($subs[$tmp]['endpoint']);
    $check(Database::selectOne('SELECT status, unsubscribed_at FROM push_subscriptions WHERE id = :i', [':i' => $tmp])['status'] === 'unsubscribed', 'unsubscribing keeps the record as unsubscribed');
    WebPush::subscribe($subs[$tmp]['endpoint'], WebPush::b64u($subs[$tmp]['pub']), WebPush::b64u($subs[$tmp]['auth']), $UA['firefox']);
    $check(Database::scalar('SELECT status FROM push_subscriptions WHERE id = :i', [':i' => $tmp]) === 'active', 'subscribing again re-activates it');
    WebPush::unsubscribe($subs[$tmp]['endpoint']);

    // the API (over HTTP): key, invalid subscribe, unsubscribe
    $base = rtrim((string) ($opt['base'] ?? 'http://127.0.0.1:8099'), '/');
    $http = static function (string $method, string $path, ?array $json = null) use ($base): array {
        $ch = curl_init($base . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => ['Content-Type: application/json']]);
        if ($json !== null) { curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json)); }
        $b = (string) curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return [$code, json_decode($b, true) ?? $b];
    };
    [$code, $r] = $http('GET', '/api/v1/push/key');
    $check($code === 200 && ($r['data']['key'] ?? '') === WebPush::keys()['public'] && !str_contains(json_encode($r), 'PRIVATE'), 'API: public key only');
    [$code] = $http('POST', '/api/v1/push/subscribe', ['endpoint' => 'https://evil.example.com/x', 'keys' => ['p256dh' => 'x', 'auth' => 'y']]);
    $check($code === 422, 'API: a forged subscription is refused (422)');
    [$code, $r] = $http('POST', '/api/v1/push/subscribe', ['endpoint' => 'https://fcm.googleapis.com/fcm/send/ridhu-test-' . bin2hex(random_bytes(4)), 'keys' => ['p256dh' => WebPush::b64u($subs[$ok1]['pub']), 'auth' => WebPush::b64u($subs[$ok1]['auth'])], 'lang' => 'hi', 'expirationTime' => null]);
    $apiSub = (int) Database::scalar("SELECT id FROM push_subscriptions WHERE endpoint LIKE 'https://fcm.googleapis.com/fcm/send/ridhu-test-%' ORDER BY id DESC LIMIT 1");
    $check($code === 200 && $apiSub > 0 && Database::scalar('SELECT lang FROM push_subscriptions WHERE id = :i', [':i' => $apiSub]) === 'hi', 'API: a valid subscription is stored with its language');
    [$code] = $http('POST', '/api/v1/push/unsubscribe', ['endpoint' => (string) Database::scalar('SELECT endpoint FROM push_subscriptions WHERE id = :i', [':i' => $apiSub])]);
    $check($code === 200 && Database::scalar('SELECT status FROM push_subscriptions WHERE id = :i', [':i' => $apiSub]) === 'unsubscribed', 'API: unsubscribe');
    Database::execute('DELETE FROM push_subscriptions WHERE id = :i', [':i' => $apiSub]);

    // ============================================================ content validation and placeholders
    [, $e] = Payload::clean(['title' => '']);
    $check(isset($e['title']), 'a title is required');
    [, $e] = Payload::clean(['title' => str_repeat('x', 121)]);
    $check(isset($e['title']), 'titles over 120 characters are refused');
    [, $e] = Payload::clean(['title' => 'x', 'url' => 'javascript:alert(1)', 'icon' => 'ftp://x/y.png']);
    $check(isset($e['url'], $e['icon']), 'unsafe URLs are refused');
    [, $e] = Payload::clean(['title' => '{article_title}']);
    $check(isset($e['title']), 'article placeholders need a story');
    [$s, $e] = Payload::clean(['title' => '<b>Hi</b> {site_name}', 'actions' => [['title' => 'Read', 'url' => '/a'], ['title' => '', 'url' => ''], ['title' => 'Third', 'url' => '/c']],
        'options' => ['meta' => "campaign=x\nbad key=1", 'tag' => 'ok-tag', 'renotify' => '1', 'urgency' => 'high']]);
    $check(isset($e['meta']) && $s['title'] === 'Hi {site_name}' && count($s['actions']) === 1 && $s['options']['urgency'] === 'high', 'HTML stripped, empty buttons dropped, max two buttons, metadata validated', json_encode([$s['title'], $s['actions'], $e]));
    [, $e] = Payload::clean(['title' => str_repeat('क', 120), 'body' => str_repeat('ख', 300), 'options' => ['meta' => implode("\n", array_map(static fn ($i) => "k$i=" . str_repeat('v', 199), range(1, 10)))]]);
    $check(isset($e['body']), 'an oversized message (over the push size limit) is refused');
    $art = ['title' => 'Test headline', 'slug' => 'test-headline', 'featured_image' => '/assets/img/og-cover.jpg', 'category_name' => 'Nation', 'author_name' => 'Asha', 'published_at' => '2026-01-02 10:00:00', 'subtitle' => 'Short summary.'];
    $r = Payload::render(['title' => '{category_name}: {article_title}', 'body' => 'By {author_name} · {publish_date} · {excerpt} {unknown}', 'icon' => '', 'badge' => '', 'image' => '{article_image}', 'url' => '{article_url}', 'actions' => [], 'options' => ['tag' => '']], Payload::articleContext($art));
    $check($r['title'] === 'Nation: Test headline' && str_contains($r['body'], 'Asha') && str_contains($r['body'], 'Short summary.') && !str_contains($r['body'], '{') && str_ends_with($r['image'], '/assets/img/og-cover.jpg') && str_contains($r['url'], 'test-headline'), 'placeholders are filled; unknown ones disappear', json_encode($r));

    // ============================================================ templates
    $check(count(array_unique(array_column(Templates::all(), 'kind'))) === 6, 'the six template types exist');
    $t = Templates::save(0, ['name' => 'Test tpl', 'kind' => 'announcement', 'title' => '{site_name} notice', 'body' => 'Hello', 'is_default' => '1']);
    $created['templates'][] = $t['id'] ?? 0;
    $check($t['ok'] && Templates::forKind('announcement')['id'] === $t['id'], 'a template is saved and becomes the default of its type');
    $dup = Templates::duplicate($t['id']);
    $created['templates'][] = $dup;
    $check($dup > 0 && Templates::find($dup)['name'] === 'Copy of Test tpl' && Templates::find($dup)['is_default'] === 0, 'templates can be duplicated (the copy is not the default)');
    $check(!Templates::save(0, ['name' => '', 'title' => ''])['ok'], 'a template without name and title is refused');

    // ============================================================ delivery
    $clearLog();
    $ok2 = $addSub('ok', $UA['android']);
    $ok3 = $addSub('ok', $UA['edge']);
    $gone = $addSub('gone', $UA['firefox']);
    $bad = $addSub('bad', $UA['chrome-win']);
    $busy = $addSub('busy', $UA['iphone']);
    $broken = $addSub('ok', $UA['chrome-win']);
    Database::execute("UPDATE push_subscriptions SET p256dh = :k WHERE id = :i", [':k' => WebPush::b64u("\x04" . str_repeat("\x01", 64)), ':i' => $broken]);   // not a point on the curve
    $all = Notifications::audience(['test' => true]);
    [$spec] = Payload::clean(['title' => 'Delivery test', 'body' => 'Body text', 'url' => '/article/test', 'image' => '/assets/img/og-cover.jpg', 'icon' => '/assets/img/favicon-192.png',
        'actions' => [['title' => 'Read', 'url' => '/article/test'], ['title' => 'Home', 'url' => '/']], 'options' => ['tag' => 'delivery-test', 'urgency' => 'high', 'ttl' => 3600, 'require_interaction' => '1', 'meta' => ['campaign' => 't1']]]);
    $nid = Notifications::create($spec, $all, 'now', null, ['source' => 'test', 'created_by' => null]);
    $created['notifications'][] = $nid;
    $check(Notifications::audienceCount($all) === 7, 'the audience counts every active test subscription', (string) Notifications::audienceCount($all));
    $r = Sender::run(30.0, $nid);
    $n = Notifications::find($nid);
    $check($n['status'] === 'sending' && $n['delivered'] === 3 && $n['expired'] === 1 && $n['failed'] === 2, 'first run: 3 accepted, 1 expired (410), 2 rejected (400, broken keys), 1 waiting to retry (429)', json_encode([$n['status'], $n['delivered'], $n['expired'], $n['failed'], $r]));
    $st = static fn (int $id): string => (string) Database::scalar('SELECT status FROM push_subscriptions WHERE id = :i', [':i' => $id]);
    $check($st($gone) === 'expired' && $st($bad) === 'invalid' && $st($broken) === 'invalid' && $st($busy) === 'active', 'expired and invalid subscriptions are marked; the busy one stays active');
    $retry = Database::selectOne('SELECT status, attempts, http_code, next_attempt_at FROM push_deliveries WHERE notification_id = :n AND subscription_id = :s', [':n' => $nid, ':s' => $busy]);
    $check($retry['status'] === 'pending' && (int) $retry['attempts'] === 1 && (int) $retry['http_code'] === 429 && strtotime((string) $retry['next_attempt_at']) >= time() + 50, '429 is retried later (back-off, Retry-After respected)', json_encode($retry));
    Sender::run(10.0, $nid);
    $check(Notifications::find($nid)['delivered'] === 3, 'nothing is retried before its time');
    Database::execute('UPDATE push_deliveries SET next_attempt_at = NOW() - INTERVAL 1 SECOND WHERE notification_id = :n AND status = \'pending\'', [':n' => $nid]);
    Sender::run(10.0, $nid);
    $n = Notifications::find($nid);
    $check($n['status'] === 'partial' && $n['delivered'] === 4 && $n['total'] === 7 && $n['sent_at'] !== null, 'the retry succeeds; the notification ends as partly sent', json_encode([$n['status'], $n['delivered'], $n['total']]));
    $reqs = $requests();
    $byPath = [];
    foreach ($reqs as $q) { $byPath[$q['path']][] = $q; }
    $check(count($reqs) === 7, 'seven requests to the push service: one per subscription, one retry, none for the broken keys, no duplicates', (string) count($reqs));
    $okReq = $byPath[parse_url($subs[$ok2]['endpoint'], PHP_URL_PATH)][0];
    $h = array_change_key_case($okReq['headers']);
    [$vOk, $claims] = $verifyVapid((string) $h['authorization'], $subs[$ok2]['endpoint']);
    $check($vOk, 'VAPID token: valid ES256 signature, audience, expiry, subject and public key', $claims);
    $check(($h['content-encoding'] ?? '') === 'aes128gcm' && ($h['ttl'] ?? '') === '3600' && ($h['urgency'] ?? '') === 'high' && ($h['topic'] ?? '') === 'delivery-test', 'headers: aes128gcm, TTL, Urgency and Topic', json_encode($h));
    $plain = $decrypt(base64_decode($okReq['body']), $subs[$ok2]);
    $msg = json_decode((string) $plain, true);
    $check(is_array($msg) && $msg['title'] === 'Delivery test' && $msg['tag'] === 'delivery-test' && $msg['ri'] === true && count($msg['actions']) === 2 && str_ends_with($msg['image'], '/assets/img/og-cover.jpg')
        && str_starts_with($msg['url'], 'http') && $msg['meta']['campaign'] === 't1' && $msg['id'] === $nid && $msg['lang'] !== '', 'the message decrypts (RFC 8291) and carries every option', (string) $plain);
    $did = (int) $msg['d'];
    $check($did > 0 && Payload::checkToken($did, (string) $msg['k']) && !Payload::checkToken($did + 1, (string) $msg['k']), 'each delivery has its own receipt token');
    $other = $byPath[parse_url($subs[$ok3]['endpoint'], PHP_URL_PATH)][0];
    $check($decrypt(base64_decode($other['body']), $subs[$ok2]) === null, 'a message can only be decrypted by its own subscriber');
    file_put_contents($dir . '/py.json', json_encode(['body' => $okReq['body'], 'pem' => $subs[$ok2]['pem'], 'auth' => base64_encode($subs[$ok2]['auth']), 'expect' => $plain]));
    if (isset($opt['python'])) {
        file_put_contents($dir . '/check.py', "import json,base64,sys,http_ece\nfrom cryptography.hazmat.primitives import serialization\nd=json.load(open(sys.argv[1]))\nk=serialization.load_pem_private_key(d['pem'].encode(),None)\npt=http_ece.decrypt(base64.b64decode(d['body']),private_key=k,auth_secret=base64.b64decode(d['auth']),version='aes128gcm')\nprint('OK' if pt.decode()==d['expect'] else 'MISMATCH')\n");
        $py = trim((string) shell_exec('uv run --quiet --with http-ece --with cryptography python ' . escapeshellarg($dir . '/check.py') . ' ' . escapeshellarg($dir . '/py.json') . ' 2>&1'));
        $check($py === 'OK', 'independent check: the http_ece library (Python) decrypts the same message', $py);
    }

    // receipts over HTTP
    [$code, $r] = $http('POST', '/api/v1/push/event', ['d' => $did, 'k' => $msg['k'], 'type' => 'click']);
    [, $r2] = $http('POST', '/api/v1/push/event', ['d' => $did, 'k' => $msg['k'], 'type' => 'click']);
    [$code3] = $http('POST', '/api/v1/push/event', ['d' => $did, 'k' => 'forged-token-forged-tk', 'type' => 'click']);
    $n = Notifications::find($nid);
    $check($code === 200 && ($r['data']['recorded'] ?? null) === true && ($r2['data']['recorded'] ?? null) === false && $code3 === 422 && $n['clicks'] === 1 && $n['shown'] === 1, 'click receipt counted once (and as shown); a forged token is refused', json_encode([$code, $r, $r2, $code3, $n['clicks'], $n['shown']]));

    // retry failed + max attempts
    $clearLog();
    $e500 = $addSub('err', $UA['chrome-win']);
    $nid2 = Notifications::create($spec, Notifications::audience(['test' => true, 'browsers' => ['chrome']]), 'now', null, ['source' => 'test']);
    $created['notifications'][] = $nid2;
    for ($i = 0; $i < 6; $i++) {
        Sender::run(10.0, $nid2);
        Database::execute("UPDATE push_deliveries SET next_attempt_at = NOW() - INTERVAL 1 SECOND WHERE notification_id = :n AND status = 'pending'", [':n' => $nid2]);
    }
    $d500 = Database::selectOne('SELECT status, attempts FROM push_deliveries WHERE notification_id = :n AND subscription_id = :s', [':n' => $nid2, ':s' => $e500]);
    $check($d500['status'] === 'failed' && (int) $d500['attempts'] === Sender::MAX_ATTEMPTS && count(array_filter($requests(), static fn ($q) => str_starts_with($q['path'], '/err'))) === Sender::MAX_ATTEMPTS, 'a 500 is tried ' . Sender::MAX_ATTEMPTS . ' times, then failed', json_encode($d500));
    $check(Notifications::find($nid2)['audience']['browsers'] === ['chrome'] && Notifications::find($nid2)['total'] === 3, 'browser targeting: only the three active Chrome test subscriptions (desktop and Android)', (string) Notifications::find($nid2)['total']);
    Database::execute("UPDATE push_subscriptions SET status = 'active' WHERE id = :i", [':i' => $e500]);
    $check(Notifications::retryFailed($nid2) === 1 && Notifications::find($nid2)['status'] === 'sending', '"Retry failed" re-queues the failed delivery');
    Notifications::cancel($nid2);
    $check(Notifications::find($nid2)['status'] === 'cancelled' && (int) Database::scalar("SELECT COUNT(*) FROM push_deliveries WHERE notification_id = :n AND status = 'pending'", [':n' => $nid2]) === 0, 'cancelling stops pending deliveries');

    // ============================================================ audience: devices and groups
    $g = Subscribers::saveGroup(0, 'Push test group');
    $created['groups'][] = $g['id'];
    $check($g['ok'] && !Subscribers::saveGroup(0, 'Push test group')['ok'], 'groups have unique names');
    $check(Subscribers::addToGroup($g['id'], [$ok1, $ok2, $ok2]) === 2, 'adding to a group never duplicates a member');
    $check(Notifications::audienceCount(['groups' => [$g['id']], 'test' => true]) === 2 && Notifications::audienceCount(['devices' => ['mobile'], 'test' => true]) === 2
        && Notifications::audienceCount(['devices' => ['mobile'], 'groups' => [$g['id']], 'test' => true]) === 1, 'device and group targeting combine', json_encode([Notifications::audienceCount(['groups' => [$g['id']], 'test' => true]), Notifications::audienceCount(['devices' => ['mobile'], 'test' => true])]));

    // ============================================================ scheduling
    $clearLog();
    $future = date('Y-m-d H:i:s', time() + 3600);
    $sid = Notifications::create($spec, Notifications::audience(['groups' => [$g['id']], 'test' => true]), 'schedule', $future, ['source' => 'test']);
    $created['notifications'][] = $sid;
    Sender::run(5.0);
    $check(Notifications::find($sid)['status'] === 'scheduled' && $requests() === [], 'a scheduled notification waits for its time');
    $edited = $spec; $edited['title'] = 'Edited scheduled';
    $check(Notifications::update($sid, $edited, Notifications::find($sid)['audience'], 'schedule', $future) && Notifications::find($sid)['title'] === 'Edited scheduled', 'a scheduled notification can be edited');
    Database::execute('UPDATE push_notifications SET scheduled_at = NOW() - INTERVAL 5 SECOND WHERE id = :i', [':i' => $sid]);
    Sender::run(10.0);
    $check(Notifications::find($sid)['status'] === 'sent' && count($requests()) === 2, 'when the time comes the cron run sends it (once)', json_encode([Notifications::find($sid)['status'], count($requests())]));
    $check(!Notifications::update($sid, $spec, [], 'draft'), 'a sent notification can no longer be edited');
    Sender::run(5.0);
    $check(count($requests()) === 2, 'running the queue again sends nothing twice');
    $cid = Notifications::create($spec, Notifications::audience(['test' => true]), 'schedule', date('Y-m-d H:i:s', time() + 3600), ['source' => 'test']);
    $created['notifications'][] = $cid;
    Notifications::cancel($cid);
    Database::execute('UPDATE push_notifications SET scheduled_at = NOW() - INTERVAL 5 SECOND WHERE id = :i', [':i' => $cid]);
    Sender::run(5.0);
    $check(Notifications::find($cid)['status'] === 'cancelled' && count($requests()) === 2, 'a cancelled scheduled notification is never sent');

    // ============================================================ automatic article notifications
    $admin = (int) Database::scalar("SELECT id FROM users WHERE role = 'admin' AND status = 'active' ORDER BY id LIMIT 1");
    $_SESSION['auth_user_id'] = $admin;
    $cat = (int) Database::scalar('SELECT id FROM categories ORDER BY id LIMIT 1');
    $mkArt = static function (string $title, string $status, int $breaking = 0) use ($admin, $cat, &$created): int {
        Database::execute("INSERT INTO articles (title, slug, subtitle, content, featured_image, category_id, author_id, status, is_breaking, published_at, created_at) VALUES (:t, :s, 'Push test summary.', '<p>Body.</p>', '/assets/img/og-cover.jpg', :c, :a, :st, :b, NULL, NOW())",
            [':t' => $title, ':s' => 'push-test-' . bin2hex(random_bytes(5)), ':c' => $cat, ':a' => $admin, ':st' => $status, ':b' => $breaking]);
        $id = Database::lastInsertId();
        $created['articles'][] = $id;
        return $id;
    };
    $notesOf = static fn (int $a): int => (int) Database::scalar('SELECT COUNT(*) FROM push_notifications WHERE article_id = :a', [':a' => $a]);
    Settings::set('push_mode', 'all');
    Settings::set('push_require_approval', '0');
    Settings::set('push_article_image', '1');
    $a1 = $mkArt('Push test story one', 'draft');
    try { App\Workflow::apply($a1, 'save_draft'); } catch (RuntimeException) { }
    $check($notesOf($a1) === 0, 'saving a draft sends nothing');
    $clearLog();
    App\Workflow::apply($a1, 'publish');
    $n1 = Notifications::ofArticle($a1);
    $created['notifications'][] = $n1['id'] ?? 0;
    $check($n1 !== null && $n1['source'] === 'article' && $n1['title'] !== '' && str_contains($n1['body'], 'Push test story one') && str_contains($n1['url'], '/push-test-') && str_ends_with($n1['image'], '/assets/img/og-cover.jpg') && $n1['options']['tag'] === 'story-' . $a1,
        'publishing creates the article notification from the template (headline, URL, featured image, tag)', json_encode($n1 ? [$n1['title'], $n1['body'], $n1['url'], $n1['image'], $n1['options']['tag']] : null));
    Sender::run(10.0);
    App\Workflow::apply($a1, 'unpublish');
    App\Workflow::apply($a1, 'publish');
    App\WebPush::maybeNotifyArticle($a1);
    $check($notesOf($a1) === 1, 'updating, unpublishing and republishing never notify twice');
    $a2 = $mkArt('Push test story two', 'draft');
    Database::execute("UPDATE articles SET push_option = 'skip' WHERE id = :i", [':i' => $a2]);
    App\Workflow::apply($a2, 'publish');
    $check($notesOf($a2) === 0, 'a story set to "Do not send" is not announced');
    Settings::set('push_mode', 'breaking');
    $a3 = $mkArt('Push test story three', 'draft');
    App\Workflow::apply($a3, 'publish');
    $a4 = $mkArt('Push test breaking four', 'draft', 1);
    Settings::set('push_require_approval', '1');
    Database::execute("UPDATE articles SET push_title = 'Custom {category_name}', push_body = 'Custom: {article_title}' WHERE id = :i", [':i' => $a4]);
    App\Workflow::apply($a4, 'publish');
    $n4 = Notifications::ofArticle($a4);
    $created['notifications'][] = $n4['id'] ?? 0;
    $check($notesOf($a3) === 0 && $n4 !== null && $n4['status'] === 'pending_approval' && str_starts_with($n4['title'], 'Custom ') && $n4['body'] === 'Custom: Push test breaking four' && $n4['options']['require_interaction'] === true,
        '"Breaking only": a normal story is skipped; a Breaking one uses the Breaking template, the custom text, and waits for approval', json_encode($n4 ? [$n4['status'], $n4['title'], $n4['body']] : null));
    $check(Notifications::approve($n4['id']) && Notifications::find($n4['id'])['status'] === 'queued', 'approving queues it');
    Notifications::cancel($n4['id']);
    Settings::set('push_mode', 'all');
    Settings::set('push_require_approval', '0');
    $a5 = $mkArt('Push test scheduled five', 'draft');
    App\Workflow::apply($a5, 'schedule', ['published_at' => date('Y-m-d\TH:i', time() + 7200)]);
    $check($notesOf($a5) === 0, 'scheduling a story sends nothing yet');
    Database::execute('UPDATE articles SET published_at = NOW() - INTERVAL 10 SECOND WHERE id = :i', [':i' => $a5]);
    App\Workflow::publishDue();
    $n5 = Notifications::ofArticle($a5);
    $created['notifications'][] = $n5['id'] ?? 0;
    $check($n5 !== null && (int) $n5['template_id'] === (int) Templates::forKind('scheduled')['id'], 'when it goes live on schedule, the "Scheduled article" template is used');

    // ============================================================ retention cleanup
    Database::execute("UPDATE push_subscriptions SET unsubscribed_at = NOW() - INTERVAL 400 DAY WHERE id = :i", [':i' => $gone]);
    $c = Notifications::cleanup();
    $check((int) Database::scalar('SELECT COUNT(*) FROM push_subscriptions WHERE id = :i', [':i' => $gone]) === 0 && (int) Database::scalar('SELECT COUNT(*) FROM push_subscriptions WHERE id = :i', [':i' => $ok1]) === 1, 'retention removes old expired subscriptions and keeps active ones', json_encode($c));
} catch (Throwable $e) {
    $check(false, 'unexpected ' . get_class($e), $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    // ---------------------------------------------------------------- clean up everything this test created
    foreach (array_filter($created['notifications']) as $id) { Database::execute('DELETE FROM push_notifications WHERE id = :i', [':i' => $id]); }
    Database::execute("DELETE n FROM push_notifications n WHERE n.source = 'test' AND n.title IN ('Delivery test', 'Edited scheduled')");
    foreach ($created['articles'] as $id) {
        Database::execute('DELETE FROM push_notifications WHERE article_id = :a', [':a' => $id]);
        Database::execute('DELETE FROM article_events WHERE article_id = :a', [':a' => $id]);
        App\Articles::delete((int) $id);
    }
    foreach (array_filter($created['templates']) as $id) { Templates::delete((int) $id); }
    Database::execute("UPDATE push_templates SET is_default = 1 WHERE kind = 'announcement' AND id = (SELECT id FROM (SELECT MIN(id) id FROM push_templates WHERE kind = 'announcement') t)");
    foreach (array_filter($created['groups']) as $id) { Subscribers::deleteGroup((int) $id); }
    Database::execute("DELETE d FROM push_deliveries d JOIN push_subscriptions s ON s.id = d.subscription_id WHERE s.endpoint LIKE 'http://127.0.0.1:8096/%'");
    Database::execute("DELETE FROM push_subscriptions WHERE endpoint LIKE 'http://127.0.0.1:8096/%'");
    foreach ($keep as $k => $v) {
        if ($v === null) { Database::execute('DELETE FROM settings WHERE setting_key = :k', [':k' => $k]); } else { Settings::set($k, $v); }
    }
    proc_terminate($srv);
    proc_close($srv);
    array_map('unlink', glob($dir . '/*') ?: []);
    @rmdir($dir);
}
echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
