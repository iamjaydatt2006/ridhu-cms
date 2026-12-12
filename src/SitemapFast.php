<?php

declare(strict_types=1);

namespace App;

/**
 * Answers a sitemap request from the generated file WITHOUT starting the application (no database connection), when the
 * file is fresh. Search engines fetch sitemaps often and in bursts, and before this every one of those requests opened a
 * connection only to learn that the file on disk was still good.
 *
 * "Fresh" has the meaning App\SitemapStore::fresh() gives it, using only files: the file is younger than the
 * regeneration interval that was in force when it was written (manifest.json, field max_age; 6 hours when unknown), and
 * no content change (storage/cache/seo/dirty.json) is newer than the moment its generation started. Any doubt, a missing
 * file or a request this class does not understand falls through to sitemap.php, which regenerates (once, under a lock)
 * exactly as before. The URLs, the headers, the ETag and the 304 answers are the ones sitemap.php sends.
 */
final class SitemapFast
{
    /**
     * X-Robots-Tag of every sitemap answer (index, sections, news, the stylesheet and their error answers). The XML file
     * itself is not a search result, but the URLs it lists must be followed: "noindex" alone left that to the crawler.
     */
    public const ROBOTS = 'noindex, follow';

    public static function serve(): void
    {
        try {
            if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true) || is_file(dirname(__DIR__) . '/storage/backups/lock.json')) {
                return;
            }
            $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
            if (!preg_match('#^/((?:[a-z]+-)?sitemap(?:-[a-z0-9-]+)?\.xml)$#', $path, $m) || str_contains((string) ($_SERVER['QUERY_STRING'] ?? ''), 'file=')) {
                return;
            }
            $name = $m[1];
            // only the folder sitemap.php itself served for this scheme and host, under the current settings
            $https = function_exists('is_https_request') ? is_https_request() : (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
            $map = json_decode((string) @file_get_contents(dirname(__DIR__) . '/storage/cache/seo/hosts.json'), true);
            $entry = is_array($map) ? ($map[($https ? 's' : 'p') . '|' . strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''))] ?? null) : null;
            if (!is_array($entry) || (int) ($entry['gen'] ?? -1) !== PageCache::currentGeneration() || !preg_match('/^[a-f0-9]{12}$/', (string) ($entry['dir'] ?? ''))) {
                return;
            }
            $best = dirname(__DIR__) . '/storage/cache/seo/' . $entry['dir'] . '/' . $name;
            if (!is_file($best) || (int) @filesize($best) === 0) {
                return;
            }
            $mtime = (int) filemtime($best);
            $manifest = json_decode((string) @file_get_contents(dirname($best) . '/manifest.json'), true);
            $info = is_array($manifest) ? (array) ($manifest[$name] ?? []) : [];
            if (!isset($info['started'], $info['max_age'])) {
                return;                                        // written by an older version: let sitemap.php decide once
            }
            if (time() - $mtime > (int) $info['max_age']) {
                return;
            }
            $dirty = json_decode((string) @file_get_contents(dirname($best, 2) . '/dirty.json'), true);
            foreach (is_array($dirty) ? $dirty : [] as $at) {
                if ((float) $at >= (float) $info['started']) {
                    return;                                    // something changed since it was generated
                }
            }
            $size = (int) filesize($best);
            $etag = '"' . substr(sha1($name . $mtime . $size), 0, 16) . '"';
            header('Content-Type: application/xml; charset=UTF-8');
            header('X-Robots-Tag: ' . self::ROBOTS);
            header('X-Ridhu-Sitemap: generated');
            header('X-Ridhu-Cache: SITEMAP');
            header('Cache-Control: public, max-age=300');
            header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
            header('ETag: ' . $etag);
            DbStats::$outcome = 'hit';
            DbStats::$cache = 'hit';
            $etagMatched = function_exists('http_etag_matches')
                ? http_etag_matches($etag)
                : trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag;
            if ($etagMatched
                || (!isset($_SERVER['HTTP_IF_NONE_MATCH']) && strtotime((string) ($_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? '')) >= $mtime)) {
                http_response_code(304);
                exit;
            }
            header('Content-Length: ' . $size);
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
                readfile($best);
            }
            exit;
        } catch (\Throwable) {
            // fall through to sitemap.php
        }
    }
}
