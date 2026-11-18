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

    /** @var array<string,string>|null config/brand.php — the single source of portal identity */
    private static ?array $brand = null;

    /** @return array<string,string> */
    public static function brandAll(): array
    {
        if (self::$brand === null) {
            $f = dirname(__DIR__) . '/config/brand.php';
            $b = is_file($f) ? require $f : [];
            self::$brand = is_array($b) ? array_map('strval', $b) : [];
        }
        return self::$brand;
    }

    /** One value from config/brand.php ('' when unknown). */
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
        Database::execute(
            'INSERT INTO settings (setting_key, setting_value) VALUES (:k, :v)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)',
            [':k' => $key, ':v' => $value]
        );
        self::$cache[$key] = $value;
        if (in_array($key, self::SEO_OUTPUT_KEYS, true) || (str_starts_with($key, 'seo_') && !in_array($key, ['seo_sitemap_generated', 'seo_validation', 'seo_cron_last'], true) && !preg_match('/_v\d+$/', $key))) {
            SitemapStore::dirtyAll();   // the site URL, name, language or a sitemap/feed option changed
        }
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
