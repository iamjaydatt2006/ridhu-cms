<?php

declare(strict_types=1);

namespace App;

/**
 * Addresses that look like files but are answered by the CMS (sitemaps, feeds, robots.txt, ads.txt, the IndexNow key).
 * .htaccess rewrites them to their scripts. Some front servers (LiteSpeed or nginx in front of Apache on shared hosting)
 * answer .xml / .txt / .json requests themselves and, when no such file exists, hand the request to the ErrorDocument
 * (404.php) without applying the rewrite rules. 404.php then calls route(): the request is answered by the script the
 * rewrite rule names, with the same parameters, so the visitor gets the real answer (200, or the script's own genuine 404),
 * not a blanket 404 that would also be logged as one.
 *
 * The table mirrors the file-like rules of .htaccess; tools/reliability-http.php checks that each address gives the same
 * answer through both paths. Standalone: called before the application is loaded.
 */
final class FallbackRoute
{
    /** @return array{0:string,1:array<string,string>}|null script and $_GET values for a path, or null */
    public static function match(string $path): ?array
    {
        $rules = [
            '#^/((?:[a-z]+-)?sitemap(?:-[a-z0-9-]+)?\.xml)$#' => ['sitemap.php', static fn (array $m): array => ['file' => $m[1]]],
            '#^/sitemap\.xsl$#' => ['sitemap-xsl.php', static fn (array $m): array => []],
            '#^/robots\.txt$#' => ['robots.php', static fn (array $m): array => []],
            '#^/ads\.txt$#' => ['ads-txt.php', static fn (array $m): array => []],
            '#^/(?:feed|rss)(?:/rss)?\.xml$#' => ['feed.php', static fn (array $m): array => ['format' => 'rss']],
            '#^/(?:feed/)?atom\.xml$#' => ['feed.php', static fn (array $m): array => ['format' => 'atom']],
            '#^/feed(?:/feed)?\.json$#' => ['feed.php', static fn (array $m): array => ['format' => 'json']],
            '#^/feed/(category|author|tag)/([A-Za-z0-9][A-Za-z0-9_.-]*?)\.(xml|atom|json)$#' => ['feed.php', static fn (array $m): array => ['type' => $m[1], 'key' => $m[2], 'format' => ['xml' => 'rss', 'atom' => 'atom', 'json' => 'json'][$m[3]]]],
            '#^/feed/breaking\.(xml|atom|json)$#' => ['feed.php', static fn (array $m): array => ['type' => 'breaking', 'key' => 'all', 'ext' => $m[1]]],
            '#^/feed/web-stories\.(xml|atom|json)$#' => ['feed.php', static fn (array $m): array => ['type' => 'web-stories', 'key' => 'all', 'ext' => $m[1]]],
            '#^/feed/web-stories/([A-Za-z0-9][A-Za-z0-9_-]*)\.(xml|atom|json)$#' => ['feed.php', static fn (array $m): array => ['type' => 'web-stories', 'key' => $m[1], 'ext' => $m[2]]],
            '#^/([A-Za-z0-9\-]{8,128})\.txt$#' => ['indexnow-key.php', static fn (array $m): array => ['k' => $m[1]]],
        ];
        foreach ($rules as $re => [$script, $params]) {
            if (preg_match($re, $path, $m) === 1) {
                return [$script, $params($m)];
            }
        }
        return null;
    }

    /**
     * Called by 404.php. When the web server used its ErrorDocument for an address of the table above, run the script and
     * end the request. Returns when there is nothing to do.
     */
    public static function route(): void
    {
        if (defined('RIDHU_FALLBACK_ROUTE') || (int) ($_SERVER['REDIRECT_STATUS'] ?? 0) !== 404) {
            return;
        }
        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        $hit = self::match($path);
        if ($hit === null) {
            return;
        }
        define('RIDHU_FALLBACK_ROUTE', true);
        [$script, $params] = $hit;
        foreach ($params as $k => $v) {
            $_GET[$k] = $v;
        }
        http_response_code(200);                          // the script sets its own status (404 when the feed or sitemap does not exist)
        header('X-Ridhu-Route: fallback');                // visible in the diagnostics: the rewrite rules were not applied to this address
        require dirname(__DIR__) . '/' . $script;
        exit;
    }
}
