<?php

declare(strict_types=1);

namespace App\Security;

/**
 * Automated probes: requests for software this site does not run (WordPress installers, phpMyAdmin, shells, .env and
 * backup files). They always fail (nothing is there), so they only ever arrive at the error handlers 404.php and
 * error.php. This class recognises them there, BEFORE the application starts, so one probe costs no database
 * connection, no session, no themed page and no row in the error log.
 *
 * What it does with a probe
 *  - answers a short plain 404 (or the 403 that Apache already decided) with no body to speak of;
 *  - counts it in storage/logs/security-events.json: per family and per day (30 days), and per address (200 newest);
 *  - after `security.probe_threshold` probes from one address within `security.probe_window` seconds, answers every
 *    request from that address with 429 for `security.probe_block_seconds` (default 15 minutes, never longer than
 *    `security.probe_block_max`). Never permanent, and only on evidence: a person or a search engine does not request
 *    /wp-admin/install.php fifteen times.
 *
 * What it will not do
 *  - block an address it cannot trust. Behind a proxy or CDN the connecting address is the proxy's: unless that proxy is
 *    listed in `app.trusted_proxies`, nobody is blocked (probes are still answered cheaply and counted);
 *  - block private, loopback or reserved addresses;
 *  - look at the User-Agent (it is chosen by the client). Search-engine crawlers are never matched because they do not
 *    request these paths; /.well-known/ is never a probe family.
 *
 * Settings (config/config.php, array `security`): probe_block (true), probe_threshold (15), probe_window (600),
 * probe_block_seconds (900), probe_block_max (3600), probes (true: set false to turn recognition off).
 *
 * This file must load without the application (no autoloader, no helpers, no database).
 */
final class Probes
{
    /** family => regular expression on the decoded request path */
    private const FAMILIES = [
        'wordpress' => '#^/(?:[a-z0-9_-]+/)?(?:wp-(?:admin|includes|content|login|json|config|cron|signup|trackback|comments-post|mail|load|settings|blog-header|links-opml|activate)\b|wordpress(?:/|$)|wp/|xmlrpc\.php|license\.txt$|readme\.html$)#i',
        'dotfiles' => '#(?:^|/)\.(?:env|git|svn|hg|aws|ssh|docker|npmrc|bash_history|htpasswd|ds_store|vscode|idea|travis\.yml|gitlab-ci\.yml)(?:\b|$)#i',
        'dumps-backups' => '#\.(?:sql|sql\.gz|sql\.zip|dump|bak|old|orig|save|swp|tar|tar\.gz|tgz|rar|7z)$|(?:^|/)(?:backup|backups|dump|db|database|site|www|public_html|wwwroot)\.(?:zip|rar|7z|tar|tar\.gz|tgz|sql)$#i',
        'admin-tools' => '#^/(?:phpmyadmin|pma|myadmin|mysqladmin|adminer|dbadmin|sqladmin|phpinfo|info\.php|server-status|server-info|cgi-bin|manager/html|jenkins|actuator|solr|_profiler|_ignition|telescope|horizon|owa|ecp|autodiscover|boaform|hnap1|cpanel|webmail|plesk|vendor/phpunit|laravel|\.well-known/(?:pki-validation/)?(?:cmd|shell)|console/?$)#i',
        'webshells' => '#(?:^|/)(?:shell|c99|r57|wso|alfa|b374k|webshell|cmd|eval-stdin|up|upload|uploader|filemanager|fm|xmrlpc|wp-xmlrpc|adminfuns|mini|ioxi|bypass|0x|sh3ll)\.(?:php\d?|phtml|asp|aspx|jsp)$#i',
        'other-cms' => '#^/(?:administrator/index\.php|joomla|drupal|sites/default|core/install\.php|user/login$|magento|admin/login\.asp|typo3|umbraco|ghost/|node_modules|laravel|storage/logs|\.?config\.(?:json|ya?ml|inc)|composer\.(?:json|lock)|package\.json|yarn\.lock)#i',
    ];

    private static ?array $cfg = null;

    /** Family name of a request path, or null when the path is not a known probe. Never matches /.well-known/ resources. */
    public static function family(string $path): ?string
    {
        $path = '/' . ltrim(str_replace('\\', '/', rawurldecode($path)), '/');
        if (str_starts_with($path, '/.well-known/') && !preg_match('#/\.well-known/(?:pki-validation/)?(?:cmd|shell)#i', $path)) {
            return null;
        }
        if (!self::cfg()['probes']) {
            return null;
        }
        foreach (self::FAMILIES as $name => $re) {
            if (preg_match($re, $path) === 1) {
                return $name;
            }
        }
        return null;
    }

    /** /.well-known/ resources nobody here serves (traffic-advice, assetlinks, …) end as a cheap 404, not as an application error. */
    public static function isWellKnown(string $path): bool
    {
        return str_starts_with('/' . ltrim(rawurldecode($path), '/'), '/.well-known/');
    }

    /**
     * Entry point of 404.php and error.php, before the application is loaded. Ends the request when the path is a probe
     * or an unserved /.well-known/ path; returns otherwise.
     */
    public static function handle(int $status): void
    {
        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        if (self::isWellKnown($path) && self::family($path) === null) {
            self::send(404, false, 300);
        }
        $family = self::family($path);
        if ($family === null) {
            return;
        }
        $status = in_array($status, [403, 404], true) ? $status : 404;
        try {
            self::record($family, $path, $status);
        } catch (\Throwable) {
            // counting a probe must never fail the answer
        }
        self::send($status, true);
    }

    /** A short plain answer, no application, no database. */
    private static function send(int $status, bool $probe, int $cacheSeconds = 0): never
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: text/plain; charset=utf-8');
            header($cacheSeconds > 0 ? 'Cache-Control: public, max-age=' . $cacheSeconds : 'Cache-Control: no-store');
            header('X-Robots-Tag: noindex, nofollow');
            header('X-Content-Type-Options: nosniff');
            if ($probe) {
                header('Connection: close');
            }
        }
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
            echo $status === 403 ? "Forbidden\n" : "Not found\n";
        }
        exit;
    }

    // ------------------------------------------------------------------ blocking

    /** Called by includes/bootstrap.php before the database is opened. Ends the request when this address is blocked. */
    public static function enforce(): void
    {
        if (!self::cfg()['probe_block']) {
            return;                                   // (includes/bootstrap.php calls this for web requests only)
        }
        $f = self::markerFile(self::clientIp());
        if (!is_file($f)) {
            return;
        }
        $until = (int) @file_get_contents($f);
        if ($until <= time()) {
            @unlink($f);
            return;
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        http_response_code(429);
        header('Retry-After: ' . max(1, $until - time()));
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        echo "Too many requests for paths that do not exist here. Try again later.\n";
        exit;
    }

    /** @return array{trusted:bool,reason:string} whether this request's address is reliable enough to block */
    public static function canBlock(string $ip): array
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return ['trusted' => false, 'reason' => 'private or reserved address'];
        }
        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $viaProxy = (string) ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? '') !== '' || (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '') !== '' || (string) ($_SERVER['HTTP_FORWARDED'] ?? '') !== '';
        if ($viaProxy && !self::inRanges($remote, (array) (self::appCfg()['trusted_proxies'] ?? []))) {
            return ['trusted' => false, 'reason' => 'the request came through a proxy that is not in app.trusted_proxies'];
        }
        return ['trusted' => true, 'reason' => ''];
    }

    public static function unblock(string $ip): void
    {
        @unlink(self::markerFile($ip));
        $d = self::read();
        unset($d['ips'][self::ipKey($ip)]);
        self::write($d);
    }

    // ------------------------------------------------------------------ recording

    private static function record(string $family, string $path, int $status): void
    {
        $cfg = self::cfg();
        $ip = self::clientIp();
        $now = time();
        $day = date('Y-m-d', $now);
        $fh = self::lockedOpen();
        if ($fh === null) {
            return;
        }
        try {
            $d = self::decode(stream_get_contents($fh) ?: '');
            $d['days'][$day][$family] = (int) ($d['days'][$day][$family] ?? 0) + 1;
            $fam = $d['families'][$family] ?? ['count' => 0, 'first' => $now, 'codes' => []];
            $fam['count']++;
            $fam['last'] = $now;
            $fam['sample'] = mb_substr($path, 0, 120);
            $fam['codes'][(string) $status] = (int) ($fam['codes'][(string) $status] ?? 0) + 1;
            $d['families'][$family] = $fam;
            $k = self::ipKey($ip);
            $e = $d['ips'][$k] ?? ['ip' => $ip, 'count' => 0, 'first' => $now, 'hits' => [], 'blocked_until' => 0, 'blocks' => 0];
            $e['count']++;
            $e['last'] = $now;
            $e['family'] = $family;
            $e['hits'] = array_values(array_filter(array_merge((array) $e['hits'], [$now]), static fn ($t): bool => $t > $now - $cfg['probe_window']));
            $e['hits'] = array_slice($e['hits'], -100);
            if ($cfg['probe_block'] && count($e['hits']) >= $cfg['probe_threshold'] && (int) $e['blocked_until'] <= $now && self::canBlock($ip)['trusted']) {
                $e['blocks'] = (int) $e['blocks'] + 1;
                $secs = (int) min($cfg['probe_block_max'], $cfg['probe_block_seconds'] * (2 ** min(3, $e['blocks'] - 1)));   // 15 min, then 30, 60 (capped): a repeat offender waits longer, nobody is banned for good
                $e['blocked_until'] = $now + $secs;
                $e['hits'] = [];
                @file_put_contents(self::markerFile($ip), (string) ($now + $secs), LOCK_EX);
            }
            $d['ips'][$k] = $e;
            // keep the file small: 30 days of daily counts, the 200 most recent addresses
            krsort($d['days']);
            $d['days'] = array_slice($d['days'], 0, 30, true);
            if (count($d['ips']) > 200) {
                uasort($d['ips'], static fn (array $a, array $b): int => (int) ($b['last'] ?? 0) <=> (int) ($a['last'] ?? 0));
                $d['ips'] = array_slice($d['ips'], 0, 200, true);
            }
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, (string) json_encode($d, JSON_UNESCAPED_SLASHES));
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    /**
     * For Admin → Error Pages → Security events.
     * @return array{families:array<string,array<string,mixed>>,days:array<string,array<string,int>>,ips:list<array<string,mixed>>,total_24h:int,blocked:int}
     */
    public static function summary(): array
    {
        $d = self::read();
        $now = time();
        $ips = [];
        foreach ($d['ips'] as $e) {
            $e['blocked'] = (int) ($e['blocked_until'] ?? 0) > $now;
            unset($e['hits']);
            $ips[] = $e;
        }
        usort($ips, static fn (array $a, array $b): int => (int) ($b['last'] ?? 0) <=> (int) ($a['last'] ?? 0));
        $today = (array) ($d['days'][date('Y-m-d')] ?? []);
        $yesterday = (array) ($d['days'][date('Y-m-d', $now - 86400)] ?? []);
        return ['families' => $d['families'], 'days' => $d['days'], 'ips' => array_slice($ips, 0, 50),
            'total_24h' => array_sum($today) + array_sum($yesterday), 'blocked' => count(array_filter($ips, static fn (array $e): bool => $e['blocked']))];
    }

    public static function clear(): void
    {
        @unlink(self::file());
        foreach (glob(dirname(__DIR__, 2) . '/storage/cache/pb_*') ?: [] as $f) {
            @unlink($f);
        }
    }

    // ------------------------------------------------------------------ internals

    public static function file(): string
    {
        return dirname(__DIR__, 2) . '/storage/logs/security-events.json';
    }

    private static function markerFile(string $ip): string
    {
        return dirname(__DIR__, 2) . '/storage/cache/pb_' . self::ipKey($ip);
    }

    private static function ipKey(string $ip): string
    {
        return substr(sha1('probe|' . $ip), 0, 16);
    }

    /** @return resource|null the log file, opened and exclusively locked */
    private static function lockedOpen()
    {
        $f = self::file();
        if (!is_dir(dirname($f)) && !@mkdir(dirname($f), 0750, true) && !is_dir(dirname($f))) {
            return null;
        }
        $fh = @fopen($f, 'c+');
        if ($fh === false) {
            return null;
        }
        if (!flock($fh, LOCK_EX)) {
            fclose($fh);
            return null;
        }
        return $fh;
    }

    /** @return array{families:array,days:array,ips:array} */
    private static function read(): array
    {
        $raw = is_file(self::file()) ? (string) @file_get_contents(self::file()) : '';
        return self::decode($raw);
    }

    private static function write(array $d): void
    {
        $fh = self::lockedOpen();
        if ($fh !== null) {
            ftruncate($fh, 0);
            fwrite($fh, (string) json_encode($d, JSON_UNESCAPED_SLASHES));
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    /** @return array{families:array,days:array,ips:array} */
    private static function decode(string $raw): array
    {
        $d = json_decode($raw, true);
        $d = is_array($d) ? $d : [];
        return ['families' => (array) ($d['families'] ?? []), 'days' => (array) ($d['days'] ?? []), 'ips' => (array) ($d['ips'] ?? [])];
    }

    /** @return array{probes:bool,probe_block:bool,probe_threshold:int,probe_window:int,probe_block_seconds:int,probe_block_max:int} */
    public static function cfg(): array
    {
        if (self::$cfg === null) {
            $s = (array) (self::appCfg()['security'] ?? []);
            self::$cfg = [
                'probes' => (bool) ($s['probes'] ?? true),
                'probe_block' => (bool) ($s['probe_block'] ?? true),
                'probe_threshold' => max(3, (int) ($s['probe_threshold'] ?? 15)),
                'probe_window' => max(30, (int) ($s['probe_window'] ?? 600)),
                'probe_block_seconds' => max(60, (int) ($s['probe_block_seconds'] ?? 900)),
                'probe_block_max' => max(60, (int) ($s['probe_block_max'] ?? 3600)),
            ];
        }
        return self::$cfg;
    }

    /** The app section of the configuration, read directly (the error handlers run before the application). */
    private static function appCfg(): array
    {
        $global = $GLOBALS['app_config'] ?? null;
        if (is_array($global)) {
            return ['trusted_proxies' => $global['app']['trusted_proxies'] ?? [], 'security' => $global['security'] ?? ($global['app']['security'] ?? [])];
        }
        $root = dirname(__DIR__, 2) . '/config/';
        foreach (['config.local.php', 'config.php'] as $f) {
            if (is_file($root . $f)) {
                try {
                    $c = require $root . $f;
                    return is_array($c) ? ['trusted_proxies' => $c['app']['trusted_proxies'] ?? [], 'security' => $c['security'] ?? ($c['app']['security'] ?? [])] : [];
                } catch (\Throwable) {
                    return [];
                }
            }
        }
        return [];
    }

    /** The visitor's address: the connecting address, or the forwarded one when the connecting address is a listed proxy. */
    public static function clientIp(): string
    {
        if (function_exists('client_ip')) {
            return client_ip();
        }
        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $proxies = (array) (self::appCfg()['trusted_proxies'] ?? []);
        if ($remote === '' || $proxies === [] || !self::inRanges($remote, $proxies)) {
            return $remote;
        }
        $cf = trim((string) ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
        if ($cf !== '' && filter_var($cf, FILTER_VALIDATE_IP)) {
            return $cf;
        }
        foreach (array_reverse(array_map('trim', explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '')))) as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP) && !self::inRanges($ip, $proxies)) {
                return $ip;
            }
        }
        return $remote;
    }

    /** @param list<string> $ranges addresses or CIDR ranges (IPv4 and IPv6) */
    private static function inRanges(string $ip, array $ranges): bool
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
}
