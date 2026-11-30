<?php

declare(strict_types=1);

namespace App;

/**
 * The hosting environment, as this PHP process sees it: limits, disabled functions, the control panel (hPanel,
 * cPanel, other), the web server, the cron commands for this installation and the folders that must never be served.
 * Nothing here assumes a particular host: Hostinger, cPanel, LiteSpeed, Apache and plain PHP / MySQL hosting are
 * detected from the paths and server variables, and anything unknown falls back to generic wording.
 */
final class Hosting
{
    /** Apache 2.4 and 2.2 (and LiteSpeed, which reads both) deny every request into a folder. */
    public const DENY_RULES = "# Never served to the web (Ridhu CMS).\n<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n";

    /** The deny file older versions wrote ("Deny from all" outside IfModule fails on Apache 2.4 without mod_access_compat). */
    private const LEGACY_DENY = "Require all denied\nDeny from all\n";

    /** Write the deny .htaccess and an empty index.html into a private folder (and upgrade the old deny file). */
    public static function protectDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $ht = $dir . '/.htaccess';
        $cur = is_file($ht) ? (string) @file_get_contents($ht) : null;
        if ($cur === null || $cur === self::LEGACY_DENY) {
            @file_put_contents($ht, self::DENY_RULES);
        }
        if (!is_file($dir . '/index.html')) {
            @file_put_contents($dir . '/index.html', '');
        }
    }

    // ------------------------------------------------------------------ PHP limits

    /** php.ini size ("128M", "1G", "-1") in bytes; -1 = unlimited. */
    public static function iniBytes(string $v): int
    {
        $v = trim($v);
        if ($v === '' || $v === '-1') {
            return -1;
        }
        $n = (int) $v;
        return match (strtolower(substr($v, -1))) { 'g' => $n * 1073741824, 'm' => $n * 1048576, 'k' => $n * 1024, default => $n };
    }

    /** @return list<string> functions listed in disable_functions */
    public static function disabledFunctions(): array
    {
        return array_values(array_filter(array_map(static fn ($f) => strtolower(trim((string) $f)), explode(',', (string) ini_get('disable_functions')))));
    }

    /** A function exists and is not disabled. */
    public static function canCall(string $fn): bool
    {
        return function_exists($fn) && !in_array(strtolower($fn), self::disabledFunctions(), true);
    }

    /**
     * Seconds a long job may run in this request: 0 = no limit (the command line, max_execution_time 0, or the limit
     * can be lifted), else the configured max_execution_time.
     */
    public static function timeBudget(): int
    {
        if (PHP_SAPI === 'cli') {
            return 0;
        }
        $max = (int) ini_get('max_execution_time');
        if ($max === 0) {
            return 0;
        }
        return self::canCall('set_time_limit') ? 0 : $max;
    }

    // ------------------------------------------------------------------ the server

    /** 'hostinger' | 'cpanel' | 'plesk' | 'generic' (from the installation path and the server variables). */
    public static function panel(): string
    {
        $root = str_replace('\\', '/', (string) (realpath(APP_ROOT) ?: APP_ROOT));
        if (preg_match('#^/home/u\d+/(?:domains/[^/]+/)?public_html#', $root) || isset($_SERVER['HOSTINGER_SERVER']) || is_dir('/opt/hostinger')) {
            return 'hostinger';
        }
        if (preg_match('#^/var/www/vhosts/#', $root)) {
            return 'plesk';
        }
        if (is_dir('/usr/local/cpanel') || preg_match('#^/home\d*/[a-z][a-z0-9]{0,15}/public_html#', $root)) {
            return 'cpanel';
        }
        return 'generic';
    }

    /** Name of the control panel for messages: "hPanel", "cPanel", "Plesk" or "your hosting control panel". */
    public static function panelName(): string
    {
        return ['hostinger' => 'hPanel', 'cpanel' => 'cPanel', 'plesk' => 'Plesk'][self::panel()] ?? 'your hosting control panel';
    }

    /** 'LiteSpeed', 'Apache', 'nginx', 'PHP built-in server' or what the server says. */
    public static function webServer(): string
    {
        $s = (string) ($_SERVER['SERVER_SOFTWARE'] ?? '');
        return match (true) {
            PHP_SAPI === 'cli-server' => 'PHP built-in server',
            stripos($s, 'litespeed') !== false || PHP_SAPI === 'litespeed' => 'LiteSpeed',
            stripos($s, 'apache') !== false || str_starts_with(PHP_SAPI, 'apache') => 'Apache',
            stripos($s, 'nginx') !== false => 'nginx',
            PHP_SAPI === 'cli' => 'command line',
            default => $s !== '' ? mb_substr($s, 0, 60) : 'unknown',
        };
    }

    // ------------------------------------------------------------------ cron

    /** Secret of the web cron address (cron.php?token=…): created on first use, 48 hex characters. */
    public static function cronToken(bool $renew = false): string
    {
        $t = (string) (Settings::raw('cron_token') ?? '');
        if ($renew || !preg_match('/^[a-f0-9]{48}$/', $t)) {
            $t = bin2hex(random_bytes(24));
            Settings::set('cron_token', $t);
        }
        return $t;
    }

    /** The web cron address, with its secret. */
    public static function cronUrl(): string
    {
        return base_url('cron.php') . '?token=' . self::cronToken();
    }

    /**
     * The PHP command-line binary to put into a cron job. The web server's own binary (PHP_BINARY) is often an
     * LSAPI / FPM binary that cannot run scripts from cron, so the usual CLI locations of this PHP version come first.
     */
    public static function phpCli(): string
    {
        if (self::panel() === 'hostinger') {
            return '/usr/bin/php';                            // what Hostinger's cron documentation uses (the site's PHP version)
        }
        $v = PHP_MAJOR_VERSION . PHP_MINOR_VERSION;
        $dot = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
        $candidates = ['/opt/alt/php' . $v . '/usr/bin/php', '/usr/local/bin/ea-php' . $v, '/opt/cpanel/ea-php' . $v . '/root/usr/bin/php', '/usr/bin/php' . $dot, '/usr/local/bin/php', '/usr/bin/php'];
        if (PHP_SAPI === 'cli' && PHP_BINARY !== '') {
            array_unshift($candidates, PHP_BINARY);
        }
        foreach ($candidates as $c) {
            if (@is_file($c) && @is_executable($c)) {
                return $c;
            }
        }
        return '/usr/bin/php';
    }

    /** The full command-line cron entry for this installation (every minute). */
    public static function cronCommand(): string
    {
        return self::phpCli() . ' ' . self::cronScript() . ' --quiet';
    }

    /** Absolute path of tools/cron.php (hPanel's "PHP" cron type takes only this path). */
    public static function cronScript(): string
    {
        return str_replace('\\', '/', (string) (realpath(APP_ROOT) ?: APP_ROOT)) . '/tools/cron.php';
    }

    /** A cron entry that calls the web address (hosts without command-line cron, or external cron services). */
    public static function cronWebCommand(): string
    {
        // quoted by hand: some hosts disable escapeshellarg()
        return "curl -fsS --max-time 300 -o /dev/null '" . str_replace("'", "'\\''", self::cronUrl()) . "'";
    }

    /** @return array{at:string,source:string,seconds:int,age:?int} the last cron run (Settings: cron_last) */
    public static function lastCron(): array
    {
        $j = json_decode((string) (Settings::raw('cron_last') ?? ''), true);
        $at = is_array($j) ? (string) ($j['at'] ?? '') : '';
        if ($at === '') {
            $at = (string) (Settings::raw('seo_cron_last') ?? '');
        }
        return ['at' => $at, 'source' => is_array($j) ? (string) ($j['source'] ?? '') : '', 'seconds' => is_array($j) ? (int) ($j['seconds'] ?? 0) : 0,
                'age' => $at !== '' ? time() - (int) strtotime($at) : null];
    }
}
