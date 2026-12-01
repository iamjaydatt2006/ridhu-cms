<?php

declare(strict_types=1);

namespace App\Security;

/**
 * Is this address really a search-engine crawler? The User-Agent header is written by the client and proves nothing.
 * The check is the one the search engines document: the address's reverse DNS name must end in the engine's domain,
 * and that name must resolve back to the same address. The answer is kept in a file (a day when confirmed, an hour when
 * not), and the lookup only happens for an address that is over a rate limit, never for ordinary requests.
 */
final class Crawlers
{
    /** Domains whose crawlers publish reverse-DNS verification. */
    public const DOMAINS = ['googlebot.com', 'google.com', 'search.msn.com', 'crawl.yahoo.net', 'crawl.baidu.com', 'crawl.baidu.jp', 'yandex.ru', 'yandex.net', 'yandex.com', 'applebot.apple.com'];

    /** @var (callable(string):?string)|null reverse lookup, replaceable in tests */
    public static $reverse = null;
    /** @var (callable(string):list<string>)|null forward lookup, replaceable in tests */
    public static $forward = null;

    public static function verified(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        $dir = dirname(__DIR__, 2) . '/storage/cache/rl';
        $f = $dir . '/crawler-' . substr(sha1($ip), 0, 16);
        if (is_file($f)) {
            $ok = (string) @file_get_contents($f) === '1';
            if (time() - (int) @filemtime($f) < ($ok ? 86400 : 3600)) {
                return $ok;
            }
        }
        $ok = self::lookup($ip);
        if (is_dir($dir) || @mkdir($dir, 0750, true)) {
            @file_put_contents($f, $ok ? '1' : '0', LOCK_EX);
        }
        return $ok;
    }

    private static function lookup(string $ip): bool
    {
        $host = self::$reverse !== null ? (self::$reverse)($ip) : @gethostbyaddr($ip);
        if (!is_string($host) || $host === '' || $host === $ip) {
            return false;
        }
        $host = strtolower(rtrim($host, '.'));
        $match = false;
        foreach (self::DOMAINS as $d) {
            if ($host === $d || str_ends_with($host, '.' . $d)) {
                $match = true;
                break;
            }
        }
        if (!$match) {
            return false;
        }
        $addrs = self::$forward !== null ? (self::$forward)($host) : self::resolve($host);
        $bin = @inet_pton($ip);
        foreach ($addrs as $a) {
            if ($bin !== false && @inet_pton($a) === $bin) {
                return true;
            }
        }
        return false;
    }

    /** @return list<string> */
    private static function resolve(string $host): array
    {
        $out = [];
        foreach (@dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $r) {
            $out[] = (string) ($r['ip'] ?? $r['ipv6'] ?? '');
        }
        if ($out === []) {
            $a = @gethostbynamel($host);
            $out = is_array($a) ? $a : [];
        }
        return array_values(array_filter($out));
    }
}
