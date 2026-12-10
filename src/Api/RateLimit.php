<?php

declare(strict_types=1);

namespace App\Api;

use App\Cache;

/**
 * One fixed-window, per-principal rate limiter for every JSON endpoint (public API, admin AJAX, session AJAX).
 *
 * This is the single implementation: previously api/index.php, admin/live-api.php, like.php, share.php and
 * admin/seo-analyzer-api.php each re-implemented the same sliding-window-of-timestamps logic against different
 * stores (file cache vs session). Limits are enforced identically here; the caller decides the response shape.
 *
 * Storage: the file cache (storage/cache), keyed by bucket + sanitized principal. Fails open like Cache itself:
 * on a host where the cache directory is not writable the limit simply does not apply (same behaviour as before
 * for the endpoints that used Cache; session-backed endpoints now share callers' buckets correctly).
 */
final class RateLimit
{
    /**
     * Record one hit for $principal in $bucket; true when the caller is still within $max hits per $seconds.
     * $retryAfter receives the seconds until the oldest hit leaves the window (for a Retry-After header).
     */
    public static function hit(string $bucket, string $principal, int $max, int $seconds, ?int &$retryAfter = null): bool
    {
        $retryAfter = 0;
        if ($max <= 0 || $seconds <= 0) {
            return true;
        }
        $key = 'rl_' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $bucket) . '_' . md5($principal);
        $now = time();
        $hits = array_values(array_filter((array) (Cache::get($key) ?? []), static fn ($t): bool => is_numeric($t) && (int) $t > $now - $seconds));
        if (count($hits) >= $max) {
            $retryAfter = max(1, $seconds - ($now - (int) min($hits)));
            // keep the window persisted so concurrent workers see the same count
            Cache::put($key, $hits, $seconds);
            return false;
        }
        $hits[] = $now;
        Cache::put($key, $hits, $seconds);
        return true;
    }

    /** Current hits in the window without recording a new one (diagnostics/tests). */
    public static function peek(string $bucket, string $principal, int $seconds): int
    {
        $key = 'rl_' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $bucket) . '_' . md5($principal);
        $now = time();
        return count(array_filter((array) (Cache::get($key) ?? []), static fn ($t): bool => is_numeric($t) && (int) $t > $now - $seconds));
    }

    /** Clear a bucket+principal (tests, and a successful long-running action that should reset its allowance). */
    public static function clear(string $bucket, string $principal): void
    {
        Cache::forget('rl_' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $bucket) . '_' . md5($principal));
    }
}
