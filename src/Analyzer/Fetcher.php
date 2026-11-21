<?php

declare(strict_types=1);

namespace App\Analyzer;

/**
 * Fetches a page for analysis without becoming an SSRF proxy.
 *
 *  - http/https only, no credentials in the URL, ports 80/443 (and the site's own port).
 *  - Pages of this site are fetched from the site's own configured address (the "internal" path,
 *    available only to signed-in users with the SEO permission, see seo-analyzer-api.php).
 *  - Any other host is resolved first; every address must be public (no loopback, private, link-local,
 *    carrier-grade NAT, multicast or reserved ranges, IPv4 or IPv6), and the connection is pinned to the
 *    checked address (CURLOPT_RESOLVE), so DNS rebinding cannot swap it afterwards.
 *  - Redirects are followed by hand (max 5), each hop is checked again, loops are detected.
 *  - 10 s timeout, 3 MiB response limit (larger responses are cut and reported).
 */
final class Fetcher
{
    public const MAX_BYTES = 3 * 1024 * 1024;
    public const TIMEOUT = 10;
    /** Request timeout in seconds (lowered by tools/analyzer-test.php to test timeouts). */
    public static int $timeout = self::TIMEOUT;
    public const MAX_REDIRECTS = 5;

    /** @return array{ok:bool,error:string,status:int,final:string,html:string,chain:list<array{0:int,1:string}>,truncated:bool,ms:int,type:string} */
    public static function fetch(string $url): array
    {
        $res = ['ok' => false, 'error' => '', 'status' => 0, 'final' => $url, 'html' => '', 'chain' => [], 'truncated' => false, 'ms' => 0, 'type' => ''];
        $start = microtime(true);
        $seen = [];
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $check = self::check($url);
            if ($check['error'] !== '') {
                $res['error'] = $check['error'];
                return $res;
            }
            if (isset($seen[$url])) {
                $res['error'] = 'Redirect loop: ' . implode(' → ', array_map(static fn ($c) => $c[1], $res['chain'])) . ' → ' . $url;
                return $res;
            }
            $seen[$url] = true;
            $r = self::request($check['url'], $check['resolve']);
            $res['ms'] = (int) round((microtime(true) - $start) * 1000);
            if ($r['error'] !== '') {
                $res['error'] = $r['error'];
                return $res;
            }
            $res['chain'][] = [$r['status'], $url];
            if ($r['status'] >= 300 && $r['status'] < 400 && $r['location'] !== '') {
                $url = self::resolveRelative($r['location'], $url);
                continue;
            }
            $res['status'] = $r['status'];
            $res['final'] = $url;
            $res['html'] = $r['body'];
            $res['truncated'] = $r['truncated'];
            $res['type'] = $r['type'];
            $res['ok'] = $r['status'] >= 200 && $r['status'] < 300;
            if (!$res['ok']) {
                $res['error'] = 'The page answered HTTP ' . $r['status'] . '.';
            } elseif ($r['type'] !== '' && !preg_match('#text/html|application/xhtml#i', $r['type'])) {
                $res['ok'] = false;
                $res['error'] = 'Not an HTML page (' . $r['type'] . ').';
            }
            return $res;
        }
        $res['error'] = 'More than ' . self::MAX_REDIRECTS . ' redirects.';
        return $res;
    }

    /** A small text resource (robots.txt) through the same guard; null when unavailable. */
    public static function fetchText(string $url): ?string
    {
        $chk = self::check($url);
        if ($chk['error'] !== '') {
            return null;
        }
        $r = self::request($chk['url'], $chk['resolve']);
        return $r['error'] === '' && $r['status'] === 200 ? mb_substr($r['body'], 0, 512 * 1024) : ($r['status'] === 404 ? '' : null);
    }

    /** Is this URL one of this site's own pages? */
    public static function isOwn(string $url): bool
    {
        $h = strtolower((string) parse_url($url, PHP_URL_HOST));
        $own = array_unique(array_filter([strtolower((string) parse_url(base_url(), PHP_URL_HOST)), strtolower((string) parse_url(\App\Seo::origin(), PHP_URL_HOST))]));
        return $h !== '' && in_array($h, $own, true);
    }

    /**
     * Validate a URL and decide how to connect.
     * @return array{error:string,url:string,resolve:?string} resolve = "host:port:ip" pin, null for the own site
     */
    public static function check(string $url): array
    {
        $fail = static fn (string $e): array => ['error' => $e, 'url' => $url, 'resolve' => null];
        if (strlen($url) > 2048 || !preg_match('#^https?://#i', $url) || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return $fail('Enter a full http:// or https:// address.');
        }
        $p = parse_url($url);
        if (!is_array($p) || empty($p['host'])) {
            return $fail('The address has no host name.');
        }
        if (isset($p['user']) || isset($p['pass'])) {
            return $fail('Addresses with a user name or password are not fetched.');
        }
        $host = strtolower(trim((string) $p['host'], '[]'));
        $port = (int) ($p['port'] ?? (strtolower($p['scheme']) === 'https' ? 443 : 80));
        if (self::isOwn($url)) {
            // own site: fetched from the configured site address (the dev/staging server may be on a private IP)
            $base = rtrim(base_url(), '/');
            $path = ($p['path'] ?? '/') . (isset($p['query']) ? '?' . $p['query'] : '');
            if (preg_match('#^/(admin|api)(/|$)#', (string) ($p['path'] ?? '/'))) {
                return $fail('Admin and API addresses are not analysed.');
            }
            return ['error' => '', 'url' => $base . $path, 'resolve' => null];
        }
        if (!in_array($port, [80, 443], true)) {
            return $fail('Only the standard web ports (80 and 443) are allowed for other sites.');
        }
        if (in_array($host, ['localhost', 'localhost.localdomain'], true) || str_ends_with($host, '.localhost') || str_ends_with($host, '.internal') || str_ends_with($host, '.local')) {
            return $fail('Local and internal host names are not allowed.');
        }
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : self::resolve($host);
        if ($ips === []) {
            return $fail('The host name could not be resolved.');
        }
        foreach ($ips as $ip) {
            if (!self::publicIp($ip)) {
                return $fail('The address points to a private or reserved network (' . $ip . '); it is not fetched.');
            }
        }
        $pin = $host . ':' . $port . ':' . (str_contains($ips[0], ':') ? '[' . $ips[0] . ']' : $ips[0]);
        return ['error' => '', 'url' => $url, 'resolve' => $pin];
    }

    /** @return list<string> */
    private static function resolve(string $host): array
    {
        $ips = [];
        foreach ((array) @dns_get_record($host, DNS_A | DNS_AAAA) as $r) {
            if (!empty($r['ip'])) { $ips[] = $r['ip']; }
            if (!empty($r['ipv6'])) { $ips[] = $r['ipv6']; }
        }
        if ($ips === []) {
            $ips = (array) (@gethostbynamel($host) ?: []);
        }
        return array_values(array_unique($ips));
    }

    public static function publicIp(string $ip): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $n = ip2long($ip);
            foreach ([['100.64.0.0', 10], ['169.254.0.0', 16], ['192.0.0.0', 24], ['192.0.2.0', 24], ['198.18.0.0', 15], ['198.51.100.0', 24], ['203.0.113.0', 24], ['224.0.0.0', 4], ['240.0.0.0', 4], ['0.0.0.0', 8]] as [$net, $bits]) {
                $mask = -1 << (32 - $bits);
                if (($n & $mask) === (ip2long($net) & $mask)) { return false; }
            }
            return true;
        }
        $bin = inet_pton($ip);
        if ($bin === false) { return false; }
        $hex = bin2hex($bin);
        // ::ffff:a.b.c.d mapped addresses are checked as IPv4
        if (str_starts_with($hex, '00000000000000000000ffff')) { return self::publicIp((string) inet_ntop(substr($bin, 12))); }
        foreach (['fc', 'fd', 'fe8', 'fe9', 'fea', 'feb', 'ff', '20010db8'] as $pre) {
            if (str_starts_with($hex, $pre)) { return false; }
        }
        return $hex !== str_repeat('0', 31) . '1' && $hex !== str_repeat('0', 32);
    }

    private static function resolveRelative(string $loc, string $from): string
    {
        if (preg_match('#^https?://#i', $loc)) { return $loc; }
        $p = parse_url($from);
        $origin = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
        if (str_starts_with($loc, '//')) { return $p['scheme'] . ':' . $loc; }
        if (str_starts_with($loc, '/')) { return $origin . $loc; }
        return $origin . preg_replace('#/[^/]*$#', '/', $p['path'] ?? '/') . $loc;
    }

    /** @return array{error:string,status:int,location:string,body:string,truncated:bool,type:string} */
    private static function request(string $url, ?string $resolve): array
    {
        $body = '';
        $truncated = false;
        $loc = '';
        if (!\App\Http::curlUsable()) {
            return ['error' => 'The page could not be loaded: PHP cURL is not available on this server (missing or disabled).', 'status' => 0, 'location' => '', 'body' => '', 'truncated' => false, 'type' => ''];
        }
        $c = curl_init($url);
        $opts = [
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => self::$timeout, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_USERAGENT => 'RidhuSEOAnalyzer/1.0 (+' . \App\Seo::origin() . ')',
            CURLOPT_ENCODING => '', CURLOPT_SSL_VERIFYPEER => true, CURLOPT_HTTPHEADER => ['Accept: text/html,application/xhtml+xml'],
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$loc): int {
                if (stripos($line, 'location:') === 0) { $loc = trim(substr($line, 9)); }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$body, &$truncated): int {
                if (strlen($body) + strlen($chunk) > self::MAX_BYTES) {
                    $body .= substr($chunk, 0, self::MAX_BYTES - strlen($body));
                    $truncated = true;
                    return 0;   // stop reading: the response is too large
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ];
        if ($resolve !== null) {
            $opts[CURLOPT_RESOLVE] = [$resolve];
            unset($opts[CURLOPT_IPRESOLVE]);
        }
        curl_setopt_array($c, $opts);
        $ok = curl_exec($c);
        $status = (int) curl_getinfo($c, CURLINFO_HTTP_CODE);
        $type = (string) curl_getinfo($c, CURLINFO_CONTENT_TYPE);
        $errno = curl_errno($c);
        $err = curl_error($c);
        curl_close($c);
        if ($ok === false && !$truncated) {
            return ['error' => $errno === CURLE_OPERATION_TIMEDOUT ? 'The request timed out after ' . self::$timeout . ' seconds.' : 'The page could not be loaded: ' . $err, 'status' => $status, 'location' => '', 'body' => '', 'truncated' => false, 'type' => ''];
        }
        return ['error' => '', 'status' => $status, 'location' => $loc, 'body' => $body, 'truncated' => $truncated, 'type' => $type];
    }
}
