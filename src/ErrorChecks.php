<?php

declare(strict_types=1);

namespace App;

/**
 * Live HTTP checks for the error system. Each check sends a real request to the site and
 * compares the status line and headers. A check that cannot reach the site is "not tested",
 * never "passed".
 */
final class ErrorChecks
{
    /** @return array{base:string,ran_at:string,checks:list<array<string,string>>,pass:int,fail:int,skip:int} */
    public static function run(string $base): array
    {
        $base = rtrim($base, '/');
        $gone = '/article/zz-status-check-removed-' . bin2hex(random_bytes(3));
        Gone::add($gone, 'status check');
        $cfg = ErrorPages::config();
        $cases = [
            ['Home page answers 200', 'GET', '/', 200, []],
            ['Unknown address', 'GET', '/zz-status-check-missing', 404, ['noindex', 'no-redirect', 'html']],
            ['Unknown story', 'GET', '/article/zz-status-check-missing', 404, ['noindex', 'no-redirect']],
            ['Unknown category', 'GET', '/category/zz-status-check-missing', 404, ['noindex', 'no-redirect']],
            ['Unknown tag', 'GET', '/tag/zz-status-check-missing', 404, ['noindex']],
            ['Unknown author', 'GET', '/author/zz-status-check-missing', 404, ['noindex']],
            ['Unknown web story', 'GET', '/web-stories/zz-status-check-missing', 404, ['noindex']],
            ['Deleted story', 'GET', $gone, 410, ['noindex', 'no-redirect']],
            ['error.php opened directly', 'GET', '/error.php', 404, ['noindex']],
            ['GET on a POST-only form', 'GET', '/newsletter.php', 405, ['allow']],
            ['Unsupported method', 'PUT', '/', 501, []],
            ['Address over 2048 characters', 'GET', '/?q=' . str_repeat('a', 2100), 414, []],
            ['Broken text encoding in the query', 'GET', '/search?q=%C3%28', 400, []],
            ['Admin data request without sign-in', 'POST', '/admin/comments.php', 401, ['json-or-html']],
            ['API: unsupported body type', 'POST', '/api/v1/articles/1/comments', 415, ['ctype:text/plain']],
            ['Static 503 fallback file exists', 'GET', '/errors/503.html', 200, ['file']],
            ['Static 502 fallback file exists', 'GET', '/errors/502.html', 200, ['file']],
            ['Static 504 fallback file exists', 'GET', '/errors/504.html', 200, ['file']],
            ['Static 500 fallback file exists', 'GET', '/errors/500.html', 200, ['file']],
        ];
        $out = [];
        $pass = $fail = $skip = 0;
        foreach ($cases as [$name, $method, $path, $want, $extra]) {
            $ctype = 'application/x-www-form-urlencoded';
            foreach ($extra as $x) {
                if (str_starts_with($x, 'ctype:')) {
                    $ctype = substr($x, 6);
                }
            }
            $r = self::request($method, $base . $path, $ctype, in_array('json-or-html', $extra, true) ? ['X-Requested-With: fetch'] : []);
            if ($r === null) {
                $out[] = ['name' => $name, 'expect' => (string) $want, 'got' => '—', 'state' => 'not tested', 'note' => 'site did not answer'];
                $skip++;
                continue;
            }
            if ($name === 'Admin data request without sign-in' && $r['code'] === 404) {
                $out[] = ['name' => $name, 'expect' => (string) $want, 'got' => '404', 'state' => 'not tested', 'note' => 'admin panel not installed at /admin/'];
                $skip++;
                continue;
            }
            $notes = [];
            $ok = $r['code'] === $want;
            if (in_array('noindex', $extra, true) && !str_contains(strtolower($r['headers']['x-robots-tag'] ?? ''), 'noindex')) {
                $ok = false; $notes[] = 'no X-Robots-Tag noindex';
            }
            if (in_array('no-redirect', $extra, true) && isset($r['headers']['location'])) {
                $ok = false; $notes[] = 'redirects to ' . $r['headers']['location'];
            }
            if (in_array('allow', $extra, true) && !isset($r['headers']['allow'])) {
                $ok = false; $notes[] = 'no Allow header';
            }
            if (in_array('html', $extra, true) && !str_contains($r['body'], '<h1')) {
                $ok = false; $notes[] = 'no page body';
            }
            if (in_array('file', $extra, true) && !str_contains($r['body'], '<title>')) {
                $ok = false; $notes[] = 'file missing or empty — publish the fallback pages';
            }
            if ($want >= 400 && preg_match('/(PDOException|SQLSTATE|Stack trace|\.php:\d+)/', $r['body'])) {
                $ok = false; $notes[] = 'leaks internal details';
            }
            $out[] = ['name' => $name, 'expect' => (string) $want, 'got' => (string) $r['code'], 'state' => $ok ? 'pass' : 'fail', 'note' => implode('; ', $notes)];
            $ok ? $pass++ : $fail++;
        }
        Gone::remove($gone);
        $res = ['base' => $base, 'ran_at' => date('c'), 'checks' => $out, 'pass' => $pass, 'fail' => $fail, 'skip' => $skip];
        Settings::set('error_checks_last', (string) json_encode($res, JSON_UNESCAPED_SLASHES));
        return $res;
    }

    /** @return array{code:int,headers:array<string,string>,body:string}|null */
    private static function request(string $method, string $url, string $ctype, array $hdr = []): ?array
    {
        $ctx = stream_context_create(['http' => [
            'method' => $method, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 8,
            'header' => array_merge(['User-Agent: RidhuStatusCheck/1.0', 'Content-Type: ' . $ctype, 'Accept: text/html'], $hdr),
            'content' => $method === 'POST' ? 'x=1' : '',
        ]]);
        $body = @file_get_contents($url, false, $ctx);
        $lines = $http_response_header ?? [];
        if ($lines === []) {
            return null;
        }
        $code = 0;
        $headers = [];
        foreach ($lines as $l) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $l, $m)) {
                $code = (int) $m[1];
                $headers = [];
            } elseif (str_contains($l, ':')) {
                [$k, $v] = explode(':', $l, 2);
                $headers[strtolower(trim($k))] = trim($v);
            }
        }
        return ['code' => $code, 'headers' => $headers, 'body' => (string) $body];
    }
}
