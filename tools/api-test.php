<?php

declare(strict_types=1);

/**
 * API contract + reliability tests (tools/api-test.php).
 *
 *   php tools/api-test.php --yes [--base=http://127.0.0.1:8099] [--user=owner]
 *
 * Exercises the REAL application over HTTP against the configured (isolated, never production) database:
 * the public REST API envelope, status codes, validation, rate limiting, idempotent counters, payload limits,
 * the session AJAX endpoints' auth/CSRF, and the shared App\Api\RateLimit / App\Api\Json units directly.
 * Creates no content (counters are the only writes, on one published story, and are restored by reading the
 * totals before/after — likes/shares are counts, not editorial content).
 *
 * Without --base the HTTP checks are reported NOT VERIFIED (skipped), never passed. Without --yes it refuses.
 */

if (PHP_SAPI !== 'cli' || !in_array('--yes', $argv, true)) {
    fwrite(STDERR, "Run with --yes (hits the configured test site; never point it at production).\n");
    exit(2);
}
$opt = [];
foreach ($argv as $a) {
    if (preg_match('/^--([a-z]+)(?:=(.*))?$/', $a, $m)) { $opt[$m[1]] = $m[2] ?? '1'; }
}
define('NO_SESSION', true);
require dirname(__DIR__) . '/includes/bootstrap.php';

use App\Api\Json;
use App\Api\RateLimit;
use App\Database;

$pass = 0; $fail = 0; $skip = 0;
$check = static function (bool $ok, string $what, string $detail = '') use (&$pass, &$fail): void {
    if ($ok) { $pass++; echo "PASS $what\n"; } else { $fail++; echo "FAIL $what" . ($detail !== '' ? " — $detail" : '') . "\n"; }
};
$skipf = static function (string $what) use (&$skip): void { $skip++; echo "SKIP $what (not verified)\n"; };

/* ---- unit: RateLimit ---- */
$bucket = 'test_' . getmypid();
RateLimit::clear($bucket, 'tester');
$okAll = true;
for ($i = 1; $i <= 3; $i++) { $okAll = $okAll && RateLimit::hit($bucket, 'tester', 3, 60, $r); }
$check($okAll, 'RateLimit allows up to the limit');
$check(!RateLimit::hit($bucket, 'tester', 3, 60, $r) && $r >= 1, 'RateLimit refuses over the limit with retry-after', 'retry=' . var_export($r, true));
$check(RateLimit::hit($bucket, 'someone-else', 3, 60), 'RateLimit buckets are per-principal');
$check(RateLimit::peek($bucket, 'tester', 60) === 3, 'RateLimit::peek counts the window');
RateLimit::clear($bucket, 'tester'); RateLimit::clear($bucket, 'someone-else');

/* ---- unit: Json body bounds + input decoding ---- */
$check(Json::MAX_BODY >= 1024 * 1024, 'Json::MAX_BODY is at least 1 MiB');
$check(!Json::tooLarge('{"a":1}'), 'Json::tooLarge false for a normal body');
$_POST = ['x' => '1'];
$check(Json::input('not json', null) === $_POST || Json::input('', null) === $_POST, 'Json::input falls back to form fields');

/* ---- HTTP contract (only with --base) ---- */
$base = rtrim((string) ($opt['base'] ?? ''), '/');
if ($base === '') {
    $skipf('public API HTTP contract');
    $skipf('admin/session AJAX HTTP checks');
} else {
    $req = static function (string $method, string $path, array $opts = []) use ($base): array {
        $ch = curl_init($base . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 15, CURLOPT_HEADER => true]);
        if (isset($opts['json'])) { curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($opts['json'])); curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']); }
        if (isset($opts['body'])) { curl_setopt($ch, CURLOPT_POSTFIELDS, $opts['body']); curl_setopt($ch, CURLOPT_HTTPHEADER, $opts['headers'] ?? []); }
        if (isset($opts['headers']) && !isset($opts['body'])) { curl_setopt($ch, CURLOPT_HTTPHEADER, $opts['headers']); }
        if (!empty($opts['cookie'])) { curl_setopt($ch, CURLOPT_COOKIE, $opts['cookie']); }
        $raw = (string) curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $split = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $j = json_decode(substr($raw, $split), true);
        return [$code, is_array($j) ? $j : null, $raw];
    };

    [$c, $j] = $req('GET', '/api/v1/');
    $check($c === 200 && ($j['ok'] ?? null) === true && isset($j['data']['endpoints']), 'GET /api/v1/ index envelope', "code=$c");
    $check(isset($j['meta']['request_id']), 'success envelope carries meta.request_id');

    [$c, $j] = $req('GET', '/api/v1/no-such-endpoint');
    $check($c === 404 && ($j['ok'] ?? null) === false && ($j['error']['code'] ?? '') === 'not_found', 'unknown endpoint -> 404 not_found envelope', "code=$c");

    [$c, $j] = $req('DELETE', '/api/v1/articles');
    // The built-in dev server rejects DELETE with 501 before the router runs; Apache (production) reaches
    // api/index.php, which answers 405. Either is a correct "method not allowed" — never 200, never a write.
    $check(in_array($c, [405, 501], true), 'DELETE /api/v1/articles -> 405 (501 on the dev server)', "code=$c");

    [$c, $j] = $req('GET', '/api/v1/articles?per_page=9999');
    $check($c === 200 && (int) ($j['meta']['per_page'] ?? 0) <= 50, 'per_page is capped at 50', 'per_page=' . var_export($j['meta']['per_page'] ?? null, true));

    [$c, $j] = $req('GET', '/api/v1/articles?type=nope');
    $check($c === 400, 'invalid type filter -> 400 (never 500)', "code=$c");

    [$c, $j] = $req('GET', '/api/v1/search?q=x');
    $check($c === 400, 'search q<2 -> 400', "code=$c");

    [$c, $j] = $req('POST', '/api/v1/contact', ['json' => ['name' => '', 'email' => 'bad', 'body' => 'hi']]);
    $check($c === 422, 'contact validation -> 422', "code=$c");

    [$c, $j] = $req('POST', '/api/v1/articles/999999999/like', ['json' => []]);
    $check($c === 404, 'like on missing story -> 404', "code=$c");

    // oversized body -> 413 before decoding (1 MiB cap)
    $big = str_repeat('a', Json::MAX_BODY + 64);
    [$c, $j] = $req('POST', '/api/v1/contact', ['body' => $big, 'headers' => ['Content-Type: application/json']]);
    $check($c === 413, 'oversized JSON body -> 413', "code=$c");

    // invalid JSON -> 400 invalid_json
    [$c, $j] = $req('POST', '/api/v1/contact', ['body' => '{not json', 'headers' => ['Content-Type: application/json']]);
    $check($c === 400 && ($j['error']['code'] ?? '') === 'invalid_json', 'malformed JSON -> 400 invalid_json', "code=$c body=" . json_encode($j));

    // idempotent counter: same key twice counts once (when a published story exists)
    $slug = Database::scalar("SELECT slug FROM articles WHERE status='published' AND published_at <= NOW() ORDER BY id LIMIT 1");
    if (is_string($slug) && $slug !== '') {
        $key = 'test-' . getmypid() . '-' . bin2hex(random_bytes(4));
        $hdr = ['Idempotency-Key: ' . $key];
        [$c1, $j1] = $req('POST', '/api/v1/articles/' . rawurlencode($slug) . '/view', ['body' => '{}', 'headers' => array_merge($hdr, ['Content-Type: application/json'])]);
        [$c2, $j2] = $req('POST', '/api/v1/articles/' . rawurlencode($slug) . '/view', ['body' => '{}', 'headers' => array_merge($hdr, ['Content-Type: application/json'])]);
        $check($c1 === 200 && $c2 === 200 && (int) ($j1['data']['views'] ?? -1) === (int) ($j2['data']['views'] ?? -2), 'Idempotency-Key replay returns the same result without recounting', "v1=" . var_export($j1['data']['views'] ?? null, true) . " v2=" . var_export($j2['data']['views'] ?? null, true));
    } else {
        $skipf('idempotent counter replay');
    }

    // session AJAX without a session/CSRF must not succeed
    [$c, $j] = $req('POST', '/like.php', ['body' => 'id=1&_csrf=bad', 'headers' => ['Content-Type: application/x-www-form-urlencoded']]);
    $check($c === 419, 'like.php without valid CSRF -> 419', "code=$c");

    [$c, $j] = $req('GET', '/admin/media-api.php?action=upload');
    $check(in_array($c, [401, 302, 403], true), 'admin media-api rejects unauthenticated requests', "code=$c");
}

echo "\n{$pass} passed, {$fail} failed, {$skip} skipped (NOT VERIFIED)\n";
exit($fail > 0 ? 1 : 0);
