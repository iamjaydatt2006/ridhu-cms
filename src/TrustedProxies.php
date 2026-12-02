<?php

declare(strict_types=1);

namespace App;

/**
 * The proxies (CDN, a reverse proxy of the host) whose forwarded client address may be believed.
 *
 * Why it matters. Behind a proxy every request arrives from the proxy's address. Unless that address is listed here, the
 * CMS uses it for every visitor: sign-in throttling and the request limits then share one counter (the limits switch
 * themselves off rather than block a shared address). Listing an address that is NOT a proxy in front of the site is worse:
 * whoever connects from it could then pick any client address by sending X-Forwarded-For. So nothing is ever trusted
 * automatically; an administrator adds ranges, and the forwarded headers are read only when the CONNECTING address
 * (REMOTE_ADDR) is in one of them (client_ip()).
 *
 * Two sources, both read without the database: `app.trusted_proxies` in config/config.php (as before), and
 * config/trusted-proxies.php written by Admin → Hosting & Server → Trusted proxies (atomic, mode 0640, never in a backup's
 * public files; the deployment never overwrites config/). Standalone: no autoloader, no helpers needed.
 */
final class TrustedProxies
{
    public const FILE = '/config/trusted-proxies.php';

    /** @var list<string>|null */
    private static ?array $cache = null;

    /** Every trusted range (configuration file and admin file), validated, without duplicates. @return list<string> */
    public static function ranges(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }
        $cfg = (array) (self::appConfig()['trusted_proxies'] ?? []);
        $out = [];
        foreach (array_merge($cfg, self::saved()) as $r) {
            if (is_string($r) && self::valid(trim($r)) === null) {
                $out[strtolower(trim($r))] = true;
            }
        }
        return self::$cache = array_keys($out);
    }

    /** The ranges saved in the admin. @return list<string> */
    public static function saved(): array
    {
        $f = dirname(__DIR__) . self::FILE;
        if (!is_file($f)) {
            return [];
        }
        try {
            $d = require $f;
        } catch (\Throwable) {
            return [];
        }
        return is_array($d) ? array_values(array_filter((array) ($d['ranges'] ?? []), 'is_string')) : [];
    }

    /**
     * Why a range is refused, or null when it is acceptable. An address or CIDR range, IPv4 or IPv6, no wider than /8 (IPv4)
     * or /16 (IPv6): "everything" or most of the internet can never be a proxy in front of one site.
     */
    public static function valid(string $r): ?string
    {
        [$net, $bits] = array_pad(explode('/', $r, 2), 2, null);
        $bin = @inet_pton((string) $net);
        if ($bin === false || filter_var($net, FILTER_VALIDATE_IP) === false) {
            return 'not an IP address or range';
        }
        $max = strlen($bin) * 8;
        if ($bits !== null && (!ctype_digit($bits) || (int) $bits > $max)) {
            return 'the prefix after / must be 0 to ' . $max;
        }
        $n = $bits === null ? $max : (int) $bits;
        if ($n < ($max === 32 ? 8 : 16)) {
            return 'too wide (at least /' . ($max === 32 ? 8 : 16) . ')';
        }
        return null;
    }

    /**
     * Save the admin's list (replaces it). @param list<string> $ranges
     * @return array{ok:bool,saved:list<string>,errors:list<string>}
     */
    public static function save(array $ranges, string $by, bool $cloudflare = false): array
    {
        $ok = [];
        $errors = [];
        foreach ($ranges as $r) {
            $r = strtolower(trim((string) $r));
            if ($r === '' || str_starts_with($r, '#')) {
                continue;
            }
            $why = self::valid($r);
            if ($why !== null) {
                $errors[] = $r . ': ' . $why;
                continue;
            }
            $ok[$r] = true;
            if (count($ok) >= 200) {
                break;
            }
        }
        if ($errors !== []) {
            return ['ok' => false, 'saved' => [], 'errors' => $errors];
        }
        $f = dirname(__DIR__) . self::FILE;
        $body = "<?php\n// Trusted proxies, written by Admin → Hosting & Server → Trusted proxies. Edit there, or delete this file to trust none.\nreturn "
            . var_export(['ranges' => array_keys($ok), 'cloudflare' => $cloudflare, 'saved_at' => date('c'), 'by' => mb_substr($by, 0, 60)], true) . ";\n";
        $tmp = $f . '.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $body, LOCK_EX) === false || !@rename($tmp, $f)) {
            @unlink($tmp);
            return ['ok' => false, 'saved' => [], 'errors' => ['config/ is not writable; add the ranges to app.trusted_proxies in config/config.php instead.']];
        }
        @chmod($f, 0640);
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($f, true);
        }
        self::$cache = null;
        return ['ok' => true, 'saved' => array_keys($ok), 'errors' => []];
    }

    /** Cloudflare's current ranges, from cloudflare.com (only when an administrator asks). @return array{ok:bool,ranges:list<string>,error:string} */
    public static function cloudflare(): array
    {
        $all = [];
        foreach (['https://www.cloudflare.com/ips-v4', 'https://www.cloudflare.com/ips-v6'] as $u) {
            $r = Http::get($u, 'GET', 10);
            if (($r['code'] ?? 0) !== 200) {
                return ['ok' => false, 'ranges' => [], 'error' => 'cloudflare.com could not be reached (' . Http::lastError() . ').'];
            }
            foreach (preg_split('/\s+/', trim((string) ($r['body'] ?? ''))) ?: [] as $line) {
                if ($line !== '' && self::valid($line) === null) {
                    $all[] = strtolower($line);
                }
            }
        }
        return $all === [] ? ['ok' => false, 'ranges' => [], 'error' => 'cloudflare.com answered without any range.'] : ['ok' => true, 'ranges' => $all, 'error' => ''];
    }

    /** Is $ip in one of $ranges? @param list<string> $ranges */
    public static function contains(string $ip, array $ranges): bool
    {
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return false;
        }
        foreach ($ranges as $r) {
            [$net, $bits] = array_pad(explode('/', trim((string) $r), 2), 2, null);
            $nb = @inet_pton((string) $net);
            if ($nb === false || strlen($nb) !== strlen($bin)) {
                continue;
            }
            $n = $bits === null ? strlen($bin) * 8 : max(0, min(strlen($bin) * 8, (int) $bits));
            $full = intdiv($n, 8);
            if (substr($bin, 0, $full) !== substr($nb, 0, $full)) {
                continue;
            }
            $rem = $n % 8;
            if ($rem === 0 || ((ord($bin[$full]) ^ ord($nb[$full])) & (0xFF << (8 - $rem)) & 0xFF) === 0) {
                return true;
            }
        }
        return false;
    }

    /** Read CF-Connecting-IP? Only when the saved ranges were imported as Cloudflare's (or app.trusted_proxy_cloudflare is true). */
    public static function cloudflareHeader(): bool
    {
        if ((bool) (self::appConfig()['trusted_proxy_cloudflare'] ?? false)) {
            return true;
        }
        $f = dirname(__DIR__) . self::FILE;
        if (!is_file($f)) {
            return false;
        }
        try {
            $d = require $f;
        } catch (\Throwable) {
            return false;
        }
        return is_array($d) && !empty($d['cloudflare']);
    }

    /**
     * The visitor's address. The connecting address (REMOTE_ADDR), unless that address is a trusted proxy: then the
     * address the proxy reports. X-Forwarded-For is read from the right (the end the trusted proxy wrote) and the first
     * address that is not itself a trusted proxy is the client; anything further left was written by the client and is
     * ignored. CF-Connecting-IP is believed only for Cloudflare ranges (another proxy may pass a client's own header on).
     */
    public static function clientIp(): string
    {
        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $ranges = self::ranges();
        if ($remote === '' || $ranges === [] || !self::contains($remote, $ranges)) {
            return $remote;
        }
        if (self::cloudflareHeader()) {
            $cf = trim((string) ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
            if ($cf !== '' && filter_var($cf, FILTER_VALIDATE_IP)) {
                return $cf;
            }
        }
        foreach (array_reverse(array_map('trim', explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '')))) as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
                break;                                     // a malformed entry: what is left of it cannot be trusted either
            }
            if (!self::contains($ip, $ranges)) {
                return $ip;
            }
        }
        return $remote;
    }

    /** The `app` section of the configuration, also before the application has loaded it (404.php, the probe handler). */
    private static function appConfig(): array
    {
        if (isset($GLOBALS['app_config']) && is_array($GLOBALS['app_config'])) {
            return (array) ($GLOBALS['app_config']['app'] ?? []);
        }
        static $loaded = null;
        if ($loaded === null) {
            $loaded = [];
            foreach (['config.local.php', 'config.php'] as $f) {
                $path = dirname(__DIR__) . '/config/' . $f;
                if (is_file($path)) {
                    try {
                        $c = require $path;
                        $loaded = is_array($c) ? (array) ($c['app'] ?? []) : [];
                    } catch (\Throwable) {
                    }
                    break;
                }
            }
        }
        return $loaded;
    }

    /** Tests and the admin page after saving. */
    public static function reset(): void
    {
        self::$cache = null;
    }
}
