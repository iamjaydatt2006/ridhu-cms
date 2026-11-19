<?php

declare(strict_types=1);

namespace App;

/** Small HTTP client for checks (status codes, page bodies). Never follows redirects silently; short timeouts. */
final class Http
{
    /** @return array{code:int,headers:array<string,string>,body:string}|null null when nothing answered */
    public static function get(string $url, string $method = 'GET', int $timeout = 8): ?array
    {
        if (!preg_match('#^https?://#i', $url)) {
            return null;
        }
        if (function_exists('curl_init')) {
            return self::curl($url, $method, $timeout);
        }
        $ctx = stream_context_create([
            'http' => ['method' => $method, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => $timeout, 'header' => "User-Agent: RidhuCheck/1.0\r\nAccept: */*\r\n"],
            'ssl'  => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $body = @file_get_contents($url, false, $ctx, 0, 4 * 1024 * 1024);
        $lines = $http_response_header ?? [];
        if ($lines === []) {
            return null;
        }
        $code = 0;
        $h = [];
        foreach ($lines as $l) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $l, $m)) { $code = (int) $m[1]; $h = []; }
            elseif (str_contains($l, ':')) { [$k, $v] = explode(':', $l, 2); $h[strtolower(trim($k))] = trim($v); }
        }
        return ['code' => $code, 'headers' => $h, 'body' => (string) $body];
    }

    /** cURL with IPv4: some networks advertise IPv6 that does not work, and PHP's stream wrapper then fails. */
    private static function curl(string $url, string $method, int $timeout): ?array
    {
        $h = [];
        $c = curl_init($url);
        curl_setopt_array($c, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_NOBODY => $method === 'HEAD', CURLOPT_CUSTOMREQUEST => $method, CURLOPT_USERAGENT => 'RidhuCheck/1.0 (+' . Seo::origin() . ')',
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_MAXFILESIZE => 4 * 1024 * 1024,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$h): int {
                if (str_contains($line, ':')) { [$k, $v] = explode(':', $line, 2); $h[strtolower(trim($k))] = trim($v); }
                return strlen($line);
            },
        ]);
        $body = curl_exec($c);
        $code = (int) curl_getinfo($c, CURLINFO_HTTP_CODE);
        curl_close($c);
        return $code === 0 ? null : ['code' => $code, 'headers' => $h, 'body' => is_string($body) ? $body : ''];
    }

    /** Final status of a URL after at most 3 redirects, 0 when unreachable. HEAD first, GET when HEAD is refused. */
    public static function status(string $url): int
    {
        for ($i = 0; $i < 4; $i++) {
            $r = self::get($url, 'HEAD', 6);
            if ($r !== null && in_array($r['code'], [403, 405, 501], true)) {
                $r = self::get($url, 'GET', 6);
            }
            if ($r === null) {
                return 0;
            }
            if ($r['code'] >= 300 && $r['code'] < 400 && !empty($r['headers']['location'])) {
                $loc = $r['headers']['location'];
                $url = preg_match('#^https?://#', $loc) ? $loc : (string) preg_replace('#^(https?://[^/]+).*$#', '$1', $url) . '/' . ltrim($loc, '/');
                continue;
            }
            return $r['code'];
        }
        return 0;
    }
}
