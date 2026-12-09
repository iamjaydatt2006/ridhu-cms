<?php

declare(strict_types=1);

namespace App\Update;

use App\Cms;
use App\Http;
use App\Settings;

/**
 * Official releases from the GitHub Releases API of Cms::REPOSITORY (never commits or branches).
 *
 * Eligible = published (not a draft), its tag is a semantic version (vX.Y.Z), it carries the package asset
 * ridhu-cms-vX.Y.Z.zip with its .sha256 and release.json, and it is stable, or a pre-release when the beta channel
 * is chosen. The list is cached with GitHub's ETag: an unchanged list costs no rate limit. Rate limits (403/429 with
 * x-ratelimit-remaining 0, or Retry-After), downtime and time-outs are reported, never fatal.
 */
final class Releases
{
    public const CACHE_KEY = 'update_releases_cache';

    /**
     * @return array{ok:bool,releases:list<array<string,mixed>>,error:string,rate_reset:int,cached:bool}
     */
    public static function fetch(): array
    {
        $cache = json_decode((string) (Settings::raw(self::CACHE_KEY) ?? ''), true);
        $cache = is_array($cache) ? $cache : [];
        $url = Config::apiBase() . '/repos/' . Config::repository() . '/releases?per_page=30';
        $headers = ['Accept: application/vnd.github+json', 'X-GitHub-Api-Version: 2022-11-28', 'User-Agent: RidhuCMS-Updater/' . Cms::VERSION];
        if (!empty($cache['etag']) && isset($cache['raw'])) {
            $headers[] = 'If-None-Match: ' . $cache['etag'];
        }
        $r = Http::get($url, 'GET', 15, ['headers' => $headers]);
        if ($r === null) {
            return ['ok' => false, 'releases' => [], 'error' => 'GitHub could not be reached (' . Http::lastError() . ').', 'rate_reset' => 0, 'cached' => false];
        }
        $remaining = $r['headers']['x-ratelimit-remaining'] ?? null;
        if (in_array($r['code'], [403, 429], true) && ($remaining === '0' || isset($r['headers']['retry-after']))) {
            $reset = isset($r['headers']['retry-after']) ? time() + (int) $r['headers']['retry-after'] : (int) ($r['headers']['x-ratelimit-reset'] ?? (time() + 3600));
            return ['ok' => false, 'releases' => [], 'error' => 'GitHub\'s rate limit for this server is reached; the next check is possible after ' . date('H:i', $reset) . '.', 'rate_reset' => $reset, 'cached' => false];
        }
        if ($r['code'] === 304 && isset($cache['raw']) && is_array($cache['raw'])) {
            return ['ok' => true, 'releases' => self::normalise($cache['raw']), 'error' => '', 'rate_reset' => 0, 'cached' => true];
        }
        if ($r['code'] === 404) {
            return ['ok' => false, 'releases' => [], 'error' => 'The release repository was not found on GitHub.', 'rate_reset' => 0, 'cached' => false];
        }
        if ($r['code'] !== 200) {
            return ['ok' => false, 'releases' => [], 'error' => 'GitHub answered ' . $r['code'] . '; try again later.', 'rate_reset' => 0, 'cached' => false];
        }
        $raw = json_decode($r['body'], true);
        if (!is_array($raw) || !array_is_list($raw)) {
            return ['ok' => false, 'releases' => [], 'error' => 'GitHub sent an unexpected answer.', 'rate_reset' => 0, 'cached' => false];
        }
        // keep only the fields used, and a bounded size: the copy is stored as a setting, and release notes grow
        $slim = array_map(static fn (array $x): array => [
            'tag_name' => (string) ($x['tag_name'] ?? ''), 'name' => (string) ($x['name'] ?? ''), 'body' => self::notes((string) ($x['body'] ?? ''), (string) ($x['html_url'] ?? '')),
            'draft' => (bool) ($x['draft'] ?? false), 'prerelease' => (bool) ($x['prerelease'] ?? false), 'published_at' => (string) ($x['published_at'] ?? ''),
            'html_url' => (string) ($x['html_url'] ?? ''),
            'assets' => array_map(static fn (array $a): array => ['name' => (string) ($a['name'] ?? ''), 'size' => (int) ($a['size'] ?? 0), 'url' => (string) ($a['browser_download_url'] ?? '')],
                array_values(array_filter((array) ($x['assets'] ?? []), 'is_array'))),
        ], array_values(array_filter($raw, 'is_array')));
        try {
            Settings::set(self::CACHE_KEY, (string) json_encode(['etag' => (string) ($r['headers']['etag'] ?? ''), 'fetched_at' => time(), 'raw' => $slim], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } catch (\Throwable $e) {
            // the copy only saves a download next time (ETag): a full or old column must never stop the check itself
            error_log('[updates] release list not cached: ' . $e->getMessage());
        }
        return ['ok' => true, 'releases' => self::normalise($slim), 'error' => '', 'rate_reset' => 0, 'cached' => false];
    }

    /** Most characters of release notes kept per release (the release page has them all). */
    public const NOTES_MAX = 6000;

    /** Release notes, cut at a paragraph boundary with a link to the full text when they are long. */
    public static function notes(string $body, string $url): string
    {
        if (mb_strlen($body) <= self::NOTES_MAX) {
            return $body;
        }
        $cut = mb_substr($body, 0, self::NOTES_MAX);
        $p = mb_strrpos($cut, "\n\n");
        if ($p !== false && $p > self::NOTES_MAX / 2) {
            $cut = mb_substr($cut, 0, $p);
        }
        return rtrim($cut) . "\n\n… The full release notes: " . ($url !== '' ? $url : 'see the release page on GitHub') . "\n";
    }

    /**
     * Releases a site may install, newest version first.
     * @param list<array<string,mixed>> $raw
     * @return list<array<string,mixed>> version, tag, name, notes, published_at, url, prerelease, assets{zip,sha256,sig,manifest}, problems
     */
    public static function normalise(array $raw): array
    {
        $out = [];
        foreach ($raw as $x) {
            if (!empty($x['draft'])) {
                continue;                                  // drafts are never offered
            }
            $v = Version::normalise((string) ($x['tag_name'] ?? ''));
            if ($v === null || !str_starts_with((string) $x['tag_name'], 'v')) {
                continue;                                  // not a version tag
            }
            $assets = [];
            foreach ((array) ($x['assets'] ?? []) as $a) {
                $assets[(string) $a['name']] = $a;
            }
            $zipName = 'ridhu-cms-v' . $v . '.zip';
            $rel = [
                'version' => $v, 'tag' => (string) $x['tag_name'], 'name' => (string) ($x['name'] ?: 'Ridhu CMS ' . $x['tag_name']), 'notes' => (string) ($x['body'] ?? ''),
                'published_at' => (string) ($x['published_at'] ?? ''), 'url' => (string) ($x['html_url'] ?? ''),
                'prerelease' => !empty($x['prerelease']) || Version::isPrerelease($v),
                'assets' => [
                    'zip' => $assets[$zipName] ?? null, 'sha256' => $assets[$zipName . '.sha256'] ?? null,
                    'sig' => $assets[$zipName . '.sig'] ?? null, 'manifest' => $assets['release.json'] ?? null,
                ],
                'problems' => [],
            ];
            if ($rel['assets']['zip'] === null) { $rel['problems'][] = 'no package asset ' . $zipName; }
            if ($rel['assets']['sha256'] === null) { $rel['problems'][] = 'no checksum asset ' . $zipName . '.sha256'; }
            if ($rel['assets']['manifest'] === null) { $rel['problems'][] = 'no release.json manifest (published before one-click updates)'; }
            $out[] = $rel;
        }
        usort($out, static fn (array $a, array $b): int => Version::compare($b['version'], $a['version']));
        return $out;
    }

    /** The newest release this site may install (channel, package assets present), or null. */
    public static function latestEligible(array $releases, bool $beta): ?array
    {
        foreach ($releases as $r) {
            if ($r['problems'] !== [] || ($r['prerelease'] && !$beta)) {
                continue;
            }
            return $r;
        }
        return null;
    }

    /** A small asset (release.json, .sha256, .sig) as text, following GitHub's redirects to trusted hosts only. */
    public static function smallAsset(array $asset, int $max = 2_000_000): ?string
    {
        $dir = APP_ROOT . '/storage/updates/tmp';
        if (!is_dir($dir)) {
            \App\Infrastructure\Fs::ensureDir($dir, 0775);
        }
        $f = $dir . '/asset-' . bin2hex(random_bytes(6));
        $r = Http::download((string) $asset['url'], $f, $max, [Config::class, 'trustedUrl'], ['Accept: application/octet-stream'], 30);
        if (!$r['ok']) {
            return null;
        }
        $s = (string) file_get_contents($f);
        @unlink($f);
        return $s;
    }
}
