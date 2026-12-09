<?php

declare(strict_types=1);

namespace App;

/**
 * Small HTTP client for checks (status codes, page bodies). Never follows redirects silently; short timeouts.
 *
 * Transport: cURL when every cURL function it needs can be called, otherwise PHP's http/https stream wrapper.
 * Shared hosts often keep the cURL extension loaded but list single functions (curl_exec, curl_multi_exec) in
 * disable_functions; PHP 8 then removes exactly those functions, so checking curl_init alone is not enough.
 */
final class Http
{
    /** cURL functions get() calls; all of them must exist. */
    private const CURL_FUNCTIONS = ['curl_init', 'curl_setopt_array', 'curl_exec', 'curl_getinfo', 'curl_errno', 'curl_error', 'curl_close'];

    /** Why the last get() returned null: no transport, timed out, refused, invalid response… ('' after an answer). */
    private static string $lastError = '';

    /** Tests only: force a transport ('curl', 'stream' or 'none') instead of detecting it. */
    public static ?string $forceTransport = null;

    /** Every named function exists and is not listed in disable_functions (older PHP keeps disabled functions defined). */
    public static function callable(string ...$functions): bool
    {
        static $disabled = null;
        $disabled ??= array_filter(array_map('trim', explode(',', strtolower((string) ini_get('disable_functions')))));
        foreach ($functions as $f) {
            if (!\function_exists($f) || in_array(strtolower($f), $disabled, true)) {
                return false;
            }
        }
        return true;
    }

    /** The cURL extension is loaded and every function in $functions (default: what get() needs) can be called. */
    public static function curlUsable(array $functions = self::CURL_FUNCTIONS): bool
    {
        if (self::$forceTransport !== null) {
            return self::$forceTransport === 'curl';
        }
        return \extension_loaded('curl') && self::callable(...$functions);
    }

    /** PHP streams can fetch this scheme: allow_url_fopen on, the wrapper registered (https needs OpenSSL). */
    public static function streamsUsable(string $scheme = 'http'): bool
    {
        if (self::$forceTransport !== null) {
            return self::$forceTransport === 'stream';
        }
        $scheme = strtolower($scheme);
        return filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOL)
            && in_array($scheme, stream_get_wrappers(), true)
            && ($scheme !== 'https' || \extension_loaded('openssl'))
            && self::callable('stream_context_create', 'file_get_contents');
    }

    /** 'curl', 'stream' or '' (no way to make a request) for a URL. */
    public static function transport(string $url = 'https://x'): string
    {
        if (self::curlUsable()) {
            return 'curl';
        }
        return self::streamsUsable((string) parse_url($url, PHP_URL_SCHEME)) ? 'stream' : '';
    }

    /** Human-readable: why no request can be made, '' when one can. */
    public static function unavailableReason(string $url = 'https://x'): string
    {
        if (self::transport($url) !== '') {
            return '';
        }
        $curl = !\extension_loaded('curl') ? 'the PHP cURL extension is not installed' : 'cURL functions are disabled (disable_functions)';
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $stream = match (true) {
            !filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOL) => 'allow_url_fopen is off',
            $scheme === 'https' && !\extension_loaded('openssl') => 'the OpenSSL extension is missing for https',
            default => 'the ' . $scheme . ' stream wrapper is not available',
        };
        return 'No HTTP client is available: ' . $curl . ' and ' . $stream . '.';
    }

    public static function lastError(): string
    {
        return self::$lastError;
    }

    /**
     * @param array{headers?:list<string>,verify_tls?:bool} $opts extra request headers; verify_tls (default true)
     * @return array{code:int,headers:array<string,string>,body:string,transport:string}|null null when nothing answered (see lastError())
     */
    public static function get(string $url, string $method = 'GET', int $timeout = 8, array $opts = []): ?array
    {
        self::$lastError = '';
        if (!preg_match('#^https?://#i', $url)) {
            self::$lastError = 'not an http(s) address';
            return null;
        }
        $headers = array_values(array_filter((array) ($opts['headers'] ?? []), static fn ($h) => is_string($h) && !preg_match('/[\r\n]/', $h)));
        $verify = (bool) ($opts['verify_tls'] ?? true);
        $r = match (self::transport($url)) {
            'curl' => self::curl($url, $method, $timeout, $headers, $verify),
            'stream' => self::stream($url, $method, $timeout, $headers, $verify),
            default => null,
        };
        if ($r === null && self::$lastError === '') {
            self::$lastError = self::unavailableReason($url) ?: 'no answer';
        }
        return $r;
    }

    /** cURL with IPv4: some networks advertise IPv6 that does not work, and PHP's stream wrapper then fails. */
    private static function curl(string $url, string $method, int $timeout, array $headers, bool $verify): ?array
    {
        $h = [];
        $c = \curl_init($url);
        if ($c === false) {
            self::$lastError = 'cURL could not start a request';
            return null;
        }
        \curl_setopt_array($c, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
            CURLOPT_NOBODY => $method === 'HEAD', CURLOPT_CUSTOMREQUEST => $method, CURLOPT_USERAGENT => 'RidhuCheck/1.0 (+' . Seo::origin() . ')',
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4, CURLOPT_SSL_VERIFYPEER => $verify, CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
            CURLOPT_MAXFILESIZE => 4 * 1024 * 1024, CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$h): int {
                if (preg_match('#^HTTP/\S+\s+\d{3}#', $line)) { $h = []; }        // a 100 Continue before the real answer
                elseif (str_contains($line, ':')) { [$k, $v] = explode(':', $line, 2); $h[strtolower(trim($k))] = trim($v); }
                return strlen($line);
            },
        ]);
        $body = \curl_exec($c);
        $code = (int) \curl_getinfo($c, CURLINFO_HTTP_CODE);
        $errno = \curl_errno($c);
        $err = \curl_error($c);
        if ($code === 0) {
            self::$lastError = $errno === 28 ? 'timed out after ' . $timeout . ' s' : 'cURL error ' . $errno . ($err !== '' ? ': ' . $err : '');
            return null;
        }
        return ['code' => $code, 'headers' => $h, 'body' => is_string($body) ? $body : '', 'transport' => 'curl'];
    }

    /** PHP's http/https stream wrapper: the fallback where cURL is missing or disabled. */
    private static function stream(string $url, string $method, int $timeout, array $headers, bool $verify): ?array
    {
        $ctx = \stream_context_create([
            'http' => ['method' => $method, 'ignore_errors' => true, 'follow_location' => 0, 'max_redirects' => 1, 'timeout' => (float) $timeout,
                'protocol_version' => 1.1, 'header' => implode("\r\n", array_merge(['User-Agent: RidhuCheck/1.0', 'Accept: */*', 'Connection: close'], $headers)) . "\r\n"],
            'ssl'  => ['verify_peer' => $verify, 'verify_peer_name' => $verify, 'allow_self_signed' => !$verify],
        ]);
        $t = microtime(true);
        error_clear_last();
        $body = @\file_get_contents($url, false, $ctx, 0, 4 * 1024 * 1024);
        $lines = \function_exists('http_get_last_response_headers') ? (\http_get_last_response_headers() ?? []) : ($http_response_header ?? []);
        if ($lines === []) {
            $e = (string) (error_get_last()['message'] ?? '');
            self::$lastError = (str_contains(strtolower($e), 'timed out') || microtime(true) - $t >= $timeout - 0.5)
                ? 'timed out after ' . $timeout . ' s'
                : 'no answer' . ($e !== '' ? ': ' . preg_replace('/^file_get_contents\([^)]*\):\s*/', '', $e) : '');
            return null;
        }
        $code = 0;
        $h = [];
        foreach ($lines as $l) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $l, $m)) { $code = (int) $m[1]; $h = []; }
            elseif (str_contains($l, ':')) { [$k, $v] = explode(':', $l, 2); $h[strtolower(trim($k))] = trim($v); }
        }
        if ($code < 100 || $code > 599) {
            self::$lastError = 'invalid response (no HTTP status line)';
            return null;
        }
        return ['code' => $code, 'headers' => $h, 'body' => is_string($body) ? $body : '', 'transport' => 'stream'];
    }

    /**
     * Stream a URL into a file (release packages: larger than get()'s 4 MB cap). Redirects are followed by hand, at
     * most 5, and only to addresses $trusted accepts (every hop). The file is written to $dest only when the whole body
     * arrived (expected Content-Length, size cap, 2xx); a broken or cut download leaves no file.
     *
     * @param callable(string):bool $trusted
     * @param list<string> $headers
     * @return array{ok:bool,code:int,bytes:int,error:string,url:string}
     */
    public static function download(string $url, string $dest, int $maxBytes, callable $trusted, array $headers = [], int $timeout = 300): array
    {
        $headers = array_values(array_filter($headers, static fn ($h) => is_string($h) && !preg_match('/[\r\n]/', $h)));
        $tmp = $dest . '.part-' . bin2hex(random_bytes(4));
        for ($hop = 0; $hop < 6; $hop++) {
            if (!$trusted($url)) {
                return ['ok' => false, 'code' => 0, 'bytes' => 0, 'error' => 'refused an address outside the trusted release hosts', 'url' => $url];
            }
            $r = self::transport($url) === 'curl' ? self::curlToFile($url, $tmp, $maxBytes, $headers, $timeout) : self::streamToFile($url, $tmp, $maxBytes, $headers, $timeout);
            if ($r['code'] >= 300 && $r['code'] < 400 && $r['location'] !== '') {
                @unlink($tmp);
                $url = self::resolve($url, $r['location']);
                continue;
            }
            if ($r['error'] === '' && ($r['code'] < 200 || $r['code'] > 299)) {
                $r['error'] = 'the server answered ' . $r['code'];
            }
            if ($r['error'] === '' && $r['length'] !== null && $r['length'] !== $r['bytes']) {
                $r['error'] = 'the download was cut off (' . $r['bytes'] . ' of ' . $r['length'] . ' bytes)';
            }
            if ($r['error'] !== '') {
                @unlink($tmp);
                return ['ok' => false, 'code' => $r['code'], 'bytes' => $r['bytes'], 'error' => $r['error'], 'url' => $url];
            }
            if (!@rename($tmp, $dest)) {
                @unlink($tmp);
                return ['ok' => false, 'code' => $r['code'], 'bytes' => $r['bytes'], 'error' => 'could not store the download', 'url' => $url];
            }
            return ['ok' => true, 'code' => $r['code'], 'bytes' => $r['bytes'], 'error' => '', 'url' => $url];
        }
        @unlink($tmp);
        return ['ok' => false, 'code' => 0, 'bytes' => 0, 'error' => 'too many redirects', 'url' => $url];
    }

    /** @return array{code:int,bytes:int,length:?int,location:string,error:string} */
    private static function curlToFile(string $url, string $file, int $max, array $headers, int $timeout): array
    {
        $fh = @fopen($file, 'wb');
        if ($fh === false) {
            return ['code' => 0, 'bytes' => 0, 'length' => null, 'location' => '', 'error' => 'cannot write the temporary file'];
        }
        $h = [];
        $c = \curl_init($url);
        $over = false;
        \curl_setopt_array($c, [
            CURLOPT_FILE => $fh, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_USERAGENT => 'RidhuCMS-Updater/' . Cms::VERSION, CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_HTTPHEADER => $headers, CURLOPT_NOPROGRESS => false,
            CURLOPT_PROGRESSFUNCTION => static function ($ch, $dlTotal, $dlNow) use ($max, &$over): int { if ($dlNow > $max) { $over = true; return 1; } return 0; },
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$h): int {
                if (preg_match('#^HTTP/\S+\s+\d{3}#', $line)) { $h = []; }
                elseif (str_contains($line, ':')) { [$k, $v] = explode(':', $line, 2); $h[strtolower(trim($k))] = trim($v); }
                return strlen($line);
            },
        ]);
        \curl_exec($c);
        $code = (int) \curl_getinfo($c, CURLINFO_HTTP_CODE);
        $errno = \curl_errno($c);
        fclose($fh);
        $bytes = (int) @filesize($file);
        $err = $over ? 'the file is larger than allowed (' . $max . ' bytes)' : ($errno !== 0 ? ($errno === 28 ? 'timed out' : 'download interrupted (cURL error ' . $errno . ')') : '');
        return ['code' => $code, 'bytes' => $bytes, 'length' => isset($h['content-length']) && $code >= 200 && $code < 300 ? (int) $h['content-length'] : null,
            'location' => (string) ($h['location'] ?? ''), 'error' => $code === 0 && $err === '' ? 'no answer' : $err];
    }

    /** @return array{code:int,bytes:int,length:?int,location:string,error:string} */
    private static function streamToFile(string $url, string $file, int $max, array $headers, int $timeout): array
    {
        if (!self::streamsUsable((string) parse_url($url, PHP_URL_SCHEME))) {
            return ['code' => 0, 'bytes' => 0, 'length' => null, 'location' => '', 'error' => 'no HTTP client is available (cURL and allow_url_fopen are both off)'];
        }
        $ctx = \stream_context_create([
            'http' => ['method' => 'GET', 'ignore_errors' => true, 'follow_location' => 0, 'max_redirects' => 1, 'timeout' => 30.0, 'protocol_version' => 1.1,
                'header' => implode("\r\n", array_merge(['User-Agent: RidhuCMS-Updater/' . Cms::VERSION, 'Connection: close'], $headers)) . "\r\n"],
            'ssl'  => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $in = @fopen($url, 'rb', false, $ctx);
        if ($in === false) {
            return ['code' => 0, 'bytes' => 0, 'length' => null, 'location' => '', 'error' => 'no answer'];
        }
        $meta = stream_get_meta_data($in);
        $code = 0;
        $h = [];
        foreach ((array) ($meta['wrapper_data'] ?? []) as $l) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $l, $m)) { $code = (int) $m[1]; $h = []; }
            elseif (str_contains((string) $l, ':')) { [$k, $v] = explode(':', (string) $l, 2); $h[strtolower(trim($k))] = trim($v); }
        }
        $err = '';
        $bytes = 0;
        $start = time();
        if ($code >= 200 && $code < 300) {
            $out = @fopen($file, 'wb');
            if ($out === false) {
                fclose($in);
                return ['code' => $code, 'bytes' => 0, 'length' => null, 'location' => '', 'error' => 'cannot write the temporary file'];
            }
            while (!feof($in)) {
                $chunk = fread($in, 262144);
                if ($chunk === false) { $err = 'download interrupted'; break; }
                $bytes += strlen($chunk);
                if ($bytes > $max) { $err = 'the file is larger than allowed (' . $max . ' bytes)'; break; }
                if (!\App\Infrastructure\Fs::writeAll($out, $chunk)) { $err = 'could not write the temporary file'; break; }
                if (time() - $start > $timeout) { $err = 'timed out'; break; }
                if (stream_get_meta_data($in)['timed_out'] ?? false) { $err = 'download interrupted (timed out)'; break; }
            }
            fclose($out);
        }
        fclose($in);
        return ['code' => $code, 'bytes' => $bytes, 'length' => isset($h['content-length']) && $code >= 200 && $code < 300 ? (int) $h['content-length'] : null,
            'location' => (string) ($h['location'] ?? ''), 'error' => $err];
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
                $url = self::resolve($url, $r['headers']['location']);
                continue;
            }
            return $r['code'];
        }
        return 0;
    }

    /** An absolute URL for a Location header (absolute, protocol-relative or a path). */
    public static function resolve(string $base, string $location): string
    {
        if (preg_match('#^https?://#i', $location)) {
            return $location;
        }
        if (str_starts_with($location, '//')) {
            return (string) parse_url($base, PHP_URL_SCHEME) . ':' . $location;
        }
        return (string) preg_replace('#^(https?://[^/]+).*$#', '$1', $base) . '/' . ltrim($location, '/');
    }
}
