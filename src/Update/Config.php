<?php

declare(strict_types=1);

namespace App\Update;

use App\Cms;
use App\Settings;

/**
 * Update settings (Admin → Updates → Settings) and the fixed trust rules.
 *
 * Mandatory, not switchable: a verified full backup before every update, maintenance mode while files and the
 * database change, the SHA-256 checksum of the release, the signature when a public key is set (Cms::RELEASE_PUBLIC_KEY),
 * package validation and automatic rollback.
 *
 * Test copies only: config 'update' => ['test_mode' => true, 'api_base' => 'http://127.0.0.1:PORT', 'faults' => [...]]
 * points the updater at a local fake GitHub (tools/update-test.php). Ignored unless test_mode is true in the config
 * file on the server; never settable from the admin.
 */
final class Config
{
    public const DEFAULTS = [
        'update_auto_check'   => '1',       // check GitHub in the background (cron)
        'update_channel'      => 'stable',  // stable | beta (pre-releases)
        'update_check_hours'  => '6',
        'update_auto_install' => 'off',     // off | security | patch | minor  (never major)
        'update_notify'       => '1',       // dashboard notice and sidebar badge
    ];
    public const CHANNELS = ['stable' => 'Stable releases only', 'beta' => 'Stable and beta (pre-release) versions'];
    public const HOURS = [1, 3, 6, 12, 24];
    public const AUTO = ['off' => 'Never (notify only)', 'security' => 'Security releases only', 'patch' => 'Patch releases (x.y.Z) and security releases', 'minor' => 'Minor and patch releases (x.Y.z), never major'];

    public static function get(string $k): string
    {
        $v = Settings::raw($k);
        return $v === null || $v === '' ? (self::DEFAULTS[$k] ?? '') : $v;
    }

    public static function autoCheck(): bool { return self::get('update_auto_check') === '1'; }
    public static function beta(): bool { return self::get('update_channel') === 'beta'; }
    public static function notify(): bool { return self::get('update_notify') === '1'; }
    public static function hours(): int { $h = (int) self::get('update_check_hours'); return in_array($h, self::HOURS, true) ? $h : 6; }
    public static function autoInstall(): string { $a = self::get('update_auto_install'); return isset(self::AUTO[$a]) ? $a : 'off'; }

    /** @param array<string,mixed> $in */
    public static function save(array $in): void
    {
        Settings::set('update_auto_check', !empty($in['auto_check']) ? '1' : '0');
        Settings::set('update_channel', isset(self::CHANNELS[$in['channel'] ?? '']) ? (string) $in['channel'] : 'stable');
        $h = (int) ($in['hours'] ?? 6);
        Settings::set('update_check_hours', (string) (in_array($h, self::HOURS, true) ? $h : 6));
        Settings::set('update_auto_install', isset(self::AUTO[$in['auto_install'] ?? '']) ? (string) $in['auto_install'] : 'off');
        Settings::set('update_notify', !empty($in['notify']) ? '1' : '0');
    }

    // ------------------------------------------------------------------ fixed trust rules

    public static function testMode(): bool
    {
        return (config('update.test_mode', false) === true);
    }

    /** GitHub REST API base (a local fake in test copies only). */
    public static function apiBase(): string
    {
        return self::testMode() && is_string(config('update.api_base')) ? rtrim((string) config('update.api_base'), '/') : 'https://api.github.com';
    }

    public static function repository(): string
    {
        return Cms::REPOSITORY;
    }

    /**
     * May a release asset be downloaded from this address (every redirect hop is checked)? HTTPS and GitHub's own
     * hosts only; the test copy's fake server in test mode.
     */
    public static function trustedUrl(string $url): bool
    {
        $p = parse_url($url);
        if ($p === false || empty($p['host']) || empty($p['scheme'])) {
            return false;
        }
        if (self::testMode() && str_starts_with($url, self::apiBase() . '/')) {
            return true;
        }
        $host = strtolower((string) $p['host']);
        return strtolower((string) $p['scheme']) === 'https' && !isset($p['user']) && !isset($p['port'])
            && in_array($host, ['api.github.com', 'github.com', 'objects.githubusercontent.com', 'release-assets.githubusercontent.com', 'codeload.github.com'], true);
    }

    /** A simulated fault for the test suite (only in test mode): disk_free, missing_extension, backup, download, extract, migrate, apply, verify, kill_after_apply, pause_after_apply (seconds). */
    public static function fault(string $name): mixed
    {
        if (!self::testMode()) {
            return null;
        }
        $f = (array) config('update.faults', []);
        $file = APP_ROOT . '/storage/updates/test-faults.json';           // set by the test runner between scenarios
        if (is_file($file)) {
            $f = array_merge($f, (array) json_decode((string) file_get_contents($file), true));
        }
        return $f[$name] ?? null;
    }
}
