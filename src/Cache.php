<?php

declare(strict_types=1);

namespace App;

/**
 * Tiny file-based cache for expensive, read-only data (e.g. the homepage's
 * article/section bundle).
 *
 * Fails OPEN: if the cache directory can't be created or a read/write fails,
 * the callback is simply executed and its value returned uncached — a slow
 * page, never a broken one. Values are stored in storage/cache (kept out of the
 * web root by storage/.htaccess). Cached values must not be literal null
 * (get() treats null as a miss); the homepage bundle is always an array.
 */
final class Cache
{
    private static function dir(): string
    {
        return APP_ROOT . '/storage/cache';
    }

    private static function path(string $key): string
    {
        $safe = preg_replace('/[^A-Za-z0-9_.-]/', '_', $key) ?? 'key';
        return self::dir() . '/' . $safe . '.cache';
    }

    public static function get(string $key): mixed
    {
        $file = self::path($key);
        if (!is_file($file)) {
            return null;
        }
        $raw = @file_get_contents($file);
        if ($raw === false) {
            return null;
        }
        // allowed_classes:false — cache holds plain arrays/scalars; refuse object
        // instantiation so a tampered file can't trigger object injection.
        $data = @unserialize($raw, ['allowed_classes' => false]);
        if (!is_array($data) || !isset($data['exp'], $data['val'])) {
            return null;
        }
        if ((int) $data['exp'] < time()) {
            @unlink($file);
            return null;
        }
        return $data['val'];
    }

    public static function put(string $key, mixed $value, int $ttl): void
    {
        $dir = self::dir();
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return; // cache dir unavailable — skip silently
        }
        $payload = serialize(['exp' => time() + max(1, $ttl), 'val' => $value]);
        // Write to a temp file then rename, so a concurrent reader never sees a
        // half-written cache file.
        $tmp = $dir . '/tmp_' . bin2hex(random_bytes(6));
        if (@file_put_contents($tmp, $payload, LOCK_EX) !== false) {
            if (!@rename($tmp, self::path($key))) {
                @unlink($tmp);
            }
        }
    }

    /**
     * Return the cached value for $key, or run $cb, cache its result for $ttl
     * seconds, and return it.
     */
    /** Drop one entry (used when an article changes so the homepage never shows a removed story). */
    public static function forget(string $key): void
    {
        $file = self::path($key);
        if (is_file($file)) {
            @unlink($file);
        }
    }

    /**
     * Drop every cached homepage bundle, the side-widget lists and the navigation ("home_data_*": the homepage key carries a version
     * and a hash of the homepage plan, so one fixed name cannot reach it). Called whenever a story or Web Story
     * changes, so the homepage and the sidebars never show a removed or outdated story.
     */
    public static function forgetHome(): void
    {
        foreach (glob(self::dir() . '/home_data_*.cache') ?: [] as $file) {
            @unlink($file);
        }
        self::forget('nav_v2');   // menus link stories by id (App\Nav): their titles, addresses and status follow
    }

    public static function remember(string $key, int $ttl, callable $cb): mixed
    {
        $hit = self::get($key);
        if ($hit !== null) {
            return $hit;
        }
        $val = $cb();
        self::put($key, $val, $ttl);
        return $val;
    }
}
