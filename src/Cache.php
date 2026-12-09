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
            if ((int) ($data['stale'] ?? 0) < time()) {          // past the stale window too: remove it
                @unlink($file);
            }
            return null;
        }
        return $data['val'];
    }

    /** An expired value that is still inside its stale window (see remember()), or null. */
    private static function stale(string $key): mixed
    {
        $raw = @file_get_contents(self::path($key));
        $data = $raw === false ? null : @unserialize($raw, ['allowed_classes' => false]);
        if (!is_array($data) || !isset($data['exp'], $data['val']) || (int) ($data['stale'] ?? 0) < time()) {
            return null;
        }
        return $data['val'];
    }

    /** @param int $grace seconds after expiry during which the old value may still be served while one request rebuilds it */
    public static function put(string $key, mixed $value, int $ttl, int $grace = 0): void
    {
        $dir = self::dir();
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return; // cache dir unavailable — skip silently
        }
        $payload = serialize(['exp' => time() + max(1, $ttl), 'stale' => time() + max(1, $ttl) + max(0, $grace), 'val' => $value]);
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
        self::drop($key);
        if (str_starts_with($key, 'health_')) {
            return;
        }
        // (1.9.1: known fragments invalidate only their scope — freshness is bounded by the page TTL
        // and the entry itself is gone, so the next render is fresh; a menu forget no longer stales
        // every cached page. Unknown keys keep the safe global flush.)
        $known = [
            'nav_v2' => ['nav'], 'nav' => ['nav'],
            'breaking_ticker_v3' => ['ticker'], 'ticker' => ['ticker'],
            'home_data' => ['home'], 'stories' => ['stories'], 'web_stories' => ['stories'],
        ];
        foreach ($known as $prefix => $scopes) {
            if ($key === $prefix || str_starts_with($key, $prefix . '_') || str_starts_with($key, $prefix . ':')) {
                PageCache::invalidate($scopes, 'cache:' . $key);
                return;
            }
        }
        PageCache::flush('cache:' . $key);       // whatever this entry fed (menus, ticker, snippets, widgets) is on cached pages too
    }

    private static function drop(string $key): void
    {
        $file = self::path($key);
        if (is_file($file)) {
            @unlink($file);
        }
    }

    /**
     * Drop the data caches that a story change makes outdated, without touching the cached pages: every homepage bundle and
     * side-widget list ("home_data_*": the homepage key carries a version and a hash of the homepage plan, so one fixed
     * name cannot reach it), the navigation (menus link stories by id: App\Nav) and the header ticker.
     */
    public static function dropHomeData(): void
    {
        foreach (glob(self::dir() . '/home_data_*.cache') ?: [] as $file) {
            @unlink($file);
        }
        self::drop('nav_v2');
        self::drop('breaking_ticker_v3');
    }

    /**
     * Drop the data caches (dropHomeData()) and every cached page. Called whenever a story or Web Story changes in a way that
     * StoryInvalidation does not handle, so the homepage and the sidebars never show a removed or outdated story.
     */
    public static function forgetHome(): void
    {
        self::dropHomeData();
        PageCache::flush('content');       // every cached page: a story, a category or a block on it may have changed
    }

    /**
     * The cached value, or $cb's result cached for $ttl seconds. Safe against a cache stampede: when the entry has
     * expired, exactly one request rebuilds it (an exclusive lock on a sibling .lock file); the others receive the old
     * value for up to $grace more seconds, or wait briefly for the new one when there is no old value. Without this,
     * every request that arrives while an expensive page bundle is being rebuilt rebuilds it too, and on a host with
     * few PHP workers that pile-up is how an expired cache entry turns into an HTTP 503. A lock that cannot be
     * created never blocks anything: the callback just runs.
     */
    public static function remember(string $key, int $ttl, callable $cb, ?int $grace = null): mixed
    {
        $hit = self::get($key);
        if ($hit !== null) {
            return $hit;
        }
        $grace = $grace ?? max(30, min(3600, $ttl * 5));
        $dir = self::dir();
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return $cb();                                       // no cache directory: slow, never broken
        }
        $lockFile = self::path($key) . '.lock';
        $lock = @fopen($lockFile, 'c');
        if ($lock === false) {
            return $cb();
        }
        $acquired = false;
        try {
            $acquired = flock($lock, LOCK_EX | LOCK_NB);
            if (!$acquired) {
                $old = self::stale($key);
                if ($old !== null) {
                    return $old;                                // someone else is rebuilding: serve the previous value
                }
                // nothing to serve: wait (at most 3 s) for the rebuild to finish
                $until = microtime(true) + 3.0;
                while (microtime(true) < $until) {
                    usleep(50000);
                    $hit = self::get($key);
                    if ($hit !== null) {
                        return $hit;
                    }
                    if (flock($lock, LOCK_EX | LOCK_NB)) {
                        $acquired = true;
                        break;
                    }
                }
                if (!$acquired) {
                    return $cb();
                }
            }
            $hit = self::get($key);                             // another request may have finished while we waited for the lock
            if ($hit !== null) {
                return $hit;
            }
            $val = $cb();
            self::put($key, $val, $ttl, $grace);
            return $val;
        } finally {
            if (is_resource($lock)) {
                if ($acquired) {
                    flock($lock, LOCK_UN);
                    @unlink($lockFile);
                }
                fclose($lock);
            }
        }
    }

    /** Remove expired cache files whose stale window has passed and stray temp/lock files. */
    public static function prune(): int
    {
        $n = 0;
        $now = time();
        $dir = self::dir();
        foreach (glob($dir . '/*.cache') ?: [] as $f) {
            $raw = @file_get_contents($f);
            $data = $raw !== false ? @unserialize($raw, ['allowed_classes' => false]) : null;
            $stale = is_array($data) ? (int) ($data['stale'] ?? $data['exp'] ?? 0) : 0;
            if ($stale < $now && @unlink($f)) {
                $n++;
            }
        }
        foreach (array_merge(glob($dir . '/tmp_*') ?: [], glob($dir . '/*.cache.lock') ?: []) as $f) {
            if (is_file($f) && (int) @filemtime($f) < $now - 600 && @unlink($f)) {
                $n++;
            }
        }
        return $n;
    }
}
