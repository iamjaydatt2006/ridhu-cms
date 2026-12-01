<?php

declare(strict_types=1);

namespace App;

/**
 * Key/value site settings, loaded once per request and cached in memory.
 */
final class Settings
{
    /** @var array<string,string>|null */
    private static ?array $cache = null;

    /** @return array<string,string> */
    private static function load(): array
    {
        if (self::$cache === null) {
            self::$cache = [];
            foreach (Database::select('SELECT setting_key, setting_value FROM settings') as $row) {
                self::$cache[$row['setting_key']] = (string) $row['setting_value'];
            }
        }
        return self::$cache;
    }

    /** @var array<string,string>|null default website identity (config/brand.php, plus the demo identity on demo installs) */
    private static ?array $brand = null;

    /**
     * Default identity values, used when Admin → Settings has none: config/brand.php (neutral), overlaid by
     * database/demo/identity.php unless the install profile is "clean". Demo installs and installations made
     * before profiles existed therefore look as they always did; a clean install never sees the demo brand.
     * @return array<string,string>
     */
    public static function brandAll(): array
    {
        if (self::$brand === null) {
            $root = dirname(__DIR__);
            $b = is_file($root . '/config/brand.php') ? require $root . '/config/brand.php' : [];
            $b = is_array($b) ? $b : [];
            if (self::profile() !== 'clean' && is_file($root . '/database/demo/identity.php')) {
                $d = require $root . '/database/demo/identity.php';
                $b = is_array($d) ? array_merge($b, $d) : $b;
            }
            self::$brand = array_map('strval', $b);
        }
        return self::$brand;
    }

    /**
     * "clean" (installed without demo content), "demo", or "" (installed before profiles existed: treated like
     * demo). Without a database (installer, static error pages) the neutral defaults apply ("clean").
     */
    public static function profile(): string
    {
        try {
            return (string) (self::load()['install_profile'] ?? '');
        } catch (\Throwable) {
            return 'clean';
        }
    }

    /** Forget cached values (tests, and after the installer wrote the profile). */
    public static function flush(): void
    {
        self::$cache = null;
        self::$brand = null;
    }

    /** One default identity value ('' when unknown); see brandAll(). */
    public static function brand(string $key, string $default = ''): string
    {
        return self::brandAll()[$key] ?? $default;
    }

    /** The value stored in the database only (no brand.php fallback) - used by the admin form. */
    public static function raw(string $key): ?string
    {
        return self::load()[$key] ?? null;
    }

    /**
     * Admin-saved value when it is non-empty, otherwise the config/brand.php default,
     * otherwise the caller's fallback.
     */
    public static function get(string $key, ?string $default = null): ?string
    {
        $v = self::load()[$key] ?? null;
        if ($v !== null && trim($v) !== '') {
            return $v;
        }
        $b = self::brandAll()[$key] ?? null;
        if ($b !== null && $b !== '') {
            return $b;
        }
        return $v ?? $default;
    }

    public static function set(string $key, string $value): void
    {
        self::load(); // populate the full cache before mutating, else later get()s read a 1-key cache
        $write = static fn () => Database::execute(
            'INSERT INTO settings (setting_key, setting_value) VALUES (:k, :v)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)',
            [':k' => $key, ':v' => $value],
            true   // an upsert of an absolute value: running it twice stores the same thing, so a lost connection may repeat it
        );
        // the system's own bookkeeping (cron, updates, statistics) changes nothing readers see: cached pages stay
        self::isBookkeeping($key) ? Database::quietly($write) : $write();
        self::$cache[$key] = $value;
        if (in_array($key, self::SEO_OUTPUT_KEYS, true) || (str_starts_with($key, 'seo_') && !in_array($key, ['seo_sitemap_generated', 'seo_validation', 'seo_cron_last', 'seo_crawl_last'], true) && !preg_match('/_v\d+$/', $key))) {
            SitemapStore::dirtyAll();   // the site URL, name, language or a sitemap/feed option changed
        }
    }

    /**
     * Keys the system writes about itself (cron, updates, statistics, caches of its own). They change every minute and show
     * on no public page, so saving them must not discard the cached pages.
     */
    private static function isBookkeeping(string $key): bool
    {
        return (bool) preg_match('/^(cron_|push_cron|push_cleanup|seo_(cron|crawl|validation|sitemap_generated)|update_|cms_|error_log_pruned|upgrade_|opcache_|integrity_|site_icon_v|health_'
            . '|backup_before_update_tried$|backup_storage_warned$|sitemap_static_synced$|sitemap_diagnostics$|hosting_http_checks$|draft_key_secret$|push_event_secret$|vapid_private$|appearance_draft$|appearance_backup$)'
            . '|_v\d+$|_last$|_at$|_waiting$/', $key);
    }

    /** Settings that appear in sitemaps and feeds. */
    private const SEO_OUTPUT_KEYS = ['site_url', 'site_name', 'site_lang', 'default_meta_desc', 'brand_logo', 'brand_favicon'];

    /** @return array<string,string> every setting as a key/value map */
    public static function all(): array
    {
        return self::load();
    }

    /**
     * Override values for the current request only (nothing is written). Used to
     * preview an unpublished appearance draft.
     * @param array<string,string> $pairs
     */
    public static function overlay(array $pairs): void
    {
        self::load();
        foreach ($pairs as $k => $v) {
            self::$cache[(string) $k] = (string) $v;
        }
    }

    /** @param array<string,string> $pairs bulk upsert */
    public static function setMany(array $pairs): void
    {
        foreach ($pairs as $k => $v) {
            self::set((string) $k, (string) $v);
        }
    }
}
