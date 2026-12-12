<?php

declare(strict_types=1);

namespace App;

/**
 * Storage for generated sitemap and feed files.
 *
 *  - Files live in storage/cache/seo/{host-hash}/, so a development host and the production
 *    domain never share output.
 *  - Writes go to a temporary file and are renamed into place (atomic on the same filesystem),
 *    so a reader never gets half-written XML.
 *  - Generation of one file holds an exclusive lock; a second request waits and then serves the
 *    fresh file instead of generating it again.
 *  - Content changes mark sections "dirty" (dirty(), cheap file write). A cached file is used
 *    only when it is newer than its section's last change and younger than MAX_AGE, so manual
 *    database edits are picked up too.
 *  - manifest.json records, per file: URL count, bytes, generation time and duration.
 */
final class SitemapStore
{
    /** Default for SeoConfig::maxAge() (Admin → SEO → Sitemap Manager → regeneration interval). */
    public const MAX_AGE = 21600;

    /** Sections that content changes can mark dirty. */
    public const SECTIONS = ['post', 'page', 'category', 'author', 'story', 'image', 'video', 'news', 'feed', 'index'];

    public static function dir(): string
    {
        $host = (string) parse_url(Seo::origin(), PHP_URL_HOST);
        $d    = APP_ROOT . '/storage/cache/seo/' . substr(sha1($host), 0, 12);
        if (!is_dir($d)) {
            @mkdir($d, 0775, true);
        }
        return $d;
    }

    private static function safe(string $name): string
    {
        if (!preg_match('/^[a-z0-9][a-z0-9._-]{0,120}$/', $name)) {
            throw new \InvalidArgumentException('Invalid cache file name.');
        }
        return $name;
    }

    public static function path(string $name): string
    {
        return self::dir() . '/' . self::safe($name);
    }

    /* ------------------------------------------------------------------ dirty flags */

    private static function dirtyFile(): string
    {
        return APP_ROOT . '/storage/cache/seo/dirty.json';
    }

    /** @return array<string,float> section => last change (unix time, with microseconds) */
    public static function dirtyMap(): array
    {
        $f = self::dirtyFile();
        $d = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;
        return is_array($d) ? array_map('floatval', $d) : [];
    }

    /**
     * Record that content behind these sections changed. The sitemap index and feeds always
     * follow (their lastmod and items depend on every section).
     * @param list<string> $sections
     */
    public static function dirty(array $sections): void
    {
        $sections = array_values(array_filter(array_unique(array_merge($sections, ['index', 'feed'])),
            static fn (string $s): bool => in_array(explode('#', $s)[0], self::SECTIONS, true)));
        $f = self::dirtyFile();
        if (!is_dir(dirname($f))) {
            @mkdir(dirname($f), 0775, true);
        }
        $h = @fopen($f, 'c+');
        if ($h === false) {
            return;
        }
        try {
            flock($h, LOCK_EX);
            $map = json_decode((string) stream_get_contents($h), true);
            $map = is_array($map) ? $map : [];
            $now = microtime(true);
            foreach ($sections as $s) {
                $map[$s] = $now;
            }
            ftruncate($h, 0);
            rewind($h);
            \App\Infrastructure\Fs::writeAll($h, (string) json_encode($map));
            fflush($h);
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
        // The data caches built from content (home blocks, menus, ticker) are dropped. Cached PAGES are not: the write
        // that changed the content drops them itself (Database::afterWrite for every visible table, StoryInvalidation for
        // a story: only that story's pages). Flushing every page here made each publish, edit, scheduled publication and
        // upload empty the whole page cache, so readers' requests went to the database again.
        Cache::dropHomeData();
    }

    /**
     * One article changed: mark only the files that can contain it (its range of the article,
     * image and video sitemaps), plus Google News, feeds, the index and the small sections whose
     * lastmod follows the newest story. Other article sitemap files stay cached.
     */
    public static function dirtyArticle(int $id): void
    {
        $keys = ['news', 'page', 'category', 'author'];
        foreach (Sitemap::RANGED as $s) {
            $keys[] = $id > 0 ? $s . '#' . Sitemap::chunkOf($s, $id) : $s;
        }
        self::dirty($keys);
    }

    /** Mark everything dirty (settings that affect all output, e.g. the site URL or name). */
    public static function dirtyAll(): void
    {
        self::dirty(self::SECTIONS);
    }

    /** True when a cached file exists and is newer than every section it depends on. */
    public static function fresh(string $name, array $sections): bool
    {
        $p = self::path($name);
        if (!is_file($p)) {
            return false;
        }
        $mt = (float) filemtime($p);
        if (time() - $mt > SeoConfig::maxAge()) {
            return false;
        }
        // Compare with the moment generation STARTED (microseconds): a change made while the
        // file was being written still invalidates it, and a change in the same second before
        // it does not cause a needless rebuild (filemtime has only whole seconds).
        $started = (float) (self::manifest()[$name]['started'] ?? $mt);
        $map = self::dirtyMap();
        foreach ($sections as $s) {
            if (($map[$s] ?? 0) >= $started) {
                return false;
            }
        }
        return true;
    }

    /* ------------------------------------------------------------------ generation */

    /**
     * Return the path of an up-to-date file, generating it with $writer(string $tmpPath): int
     * (returns the URL/item count) when needed. Concurrent callers wait for one generator.
     * @param list<string> $sections
     */
    public static function get(string $name, array $sections, callable $writer, bool $force = false): string
    {
        $path = self::path($name);
        if (!$force && self::fresh($name, $sections)) {
            return $path;
        }
        $lock = @fopen($path . '.lock', 'c');
        if ($lock !== false) {
            flock($lock, LOCK_EX);
        }
        try {
            // Another request may have finished while we waited for the lock.
            if (!$force && self::fresh($name, $sections)) {
                return $path;
            }
            $t0   = microtime(true);
            $last = null;
            for ($attempt = 1; $attempt <= 2; $attempt++) {            // one retry for transient failures (DB timeout, disk)
                $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
                try {
                    $count = (int) $writer($tmp);
                    clearstatcache(true, $tmp);
                    if (!is_file($tmp) || filesize($tmp) === 0) {
                        throw new \RuntimeException('Generator wrote nothing for ' . $name);
                    }
                    if (!@rename($tmp, $path)) {             // atomic replace
                        throw new \RuntimeException('Could not move the generated file into place: ' . $name . ' (is storage/cache writable?)');
                    }
                    clearstatcache(true, $path);
                    $ms = (int) round((microtime(true) - $t0) * 1000);
                    self::record($name, ['urls' => $count, 'bytes' => (int) filesize($path), 'generated' => time(), 'started' => $t0, 'ms' => $ms, 'max_age' => SeoConfig::maxAge()]);
                    if ($attempt > 1) {
                        SeoLog::add('warning', 'generate', "$name generated on the second attempt", ['error' => $last?->getMessage()]);
                    }
                    return $path;
                } catch (\Throwable $e) {
                    @unlink($tmp);
                    $last = $e;
                    if ($attempt === 1) {
                        usleep(250000);
                        Database::reconnectIfGone();
                    }
                }
            }
            // Both attempts failed: keep serving the previous file if there is one, and report it.
            $info = self::manifest()[$name] ?? [];
            self::record($name, ['error' => $last->getMessage(), 'failed_at' => time()] + $info);
            SeoLog::add('error', 'generate', "$name could not be generated: " . $last->getMessage(), ['file' => $name, 'stale' => is_file($path)]);
            if (is_file($path)) {
                return $path;
            }
            throw $last;
        } finally {
            if ($lock !== false) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    /* ------------------------------------------------------------------ manifest */

    /** @return array<string,array{urls:int,bytes:int,generated:int,ms:int}> */
    public static function manifest(): array
    {
        $f = self::dir() . '/manifest.json';
        $d = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;
        return is_array($d) ? $d : [];
    }

    private static function record(string $name, array $info): void
    {
        $f = self::dir() . '/manifest.json';
        $h = @fopen($f, 'c+');
        if ($h === false) {
            return;
        }
        try {
            flock($h, LOCK_EX);
            $m = json_decode((string) stream_get_contents($h), true);
            $m = is_array($m) ? $m : [];
            $m[$name] = $info;
            ftruncate($h, 0);
            rewind($h);
            \App\Infrastructure\Fs::writeAll($h, (string) json_encode($m, JSON_UNESCAPED_SLASHES));
            fflush($h);
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
    }

    /** Delete cached files that are no longer part of the sitemap set (e.g. post-sitemap-9 after deletions). */
    public static function prune(array $keep): int
    {
        $n = 0;
        foreach (glob(self::dir() . '/*.xml') ?: [] as $f) {
            if (str_starts_with(basename($f), 'feed') || str_starts_with(basename($f), 'robots')) {
                continue;
            }
            if (!in_array(basename($f), $keep, true)) {
                @unlink($f);
                @unlink($f . '.lock');
                $n++;
            }
        }
        $m = self::manifest();
        foreach (array_keys($m) as $k) {
            if (str_ends_with($k, '.xml') && !in_array($k, $keep, true) && !str_starts_with($k, 'feed')) {
                unset($m[$k]);
            }
        }
        \App\Infrastructure\Fs::putJson(self::dir() . '/manifest.json', $m);
        return $n;
    }

    /** Remove every cached file for this host (next request regenerates). */
    public static function clear(): void
    {
        foreach (glob(self::dir() . '/*') ?: [] as $f) {
            if (is_file($f) && !str_ends_with($f, 'manifest.json')) {
                @unlink($f);
            }
        }
    }
}
