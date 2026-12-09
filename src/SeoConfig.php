<?php

declare(strict_types=1);

namespace App;

/**
 * Central SEO configuration (Admin → SEO → Canonical URL settings / Indexing controls).
 * Every generator (pages, sitemaps, feeds, robots.txt, structured data) reads these values;
 * no production URL is written anywhere else.
 *
 *  - Production URL: the `site_url` setting (also used by base_url()), else config app.base_url.
 *  - Preferred hostname (www / without www) and HTTPS are applied to it by origin().
 *  - Optional 301 redirect of public requests to that origin (never for /admin/, never on
 *    development hosts), so one address is canonical.
 */
final class SeoConfig
{
    /** key => [default, label] for settings edited on the SEO pages. */
    public const DEFAULTS = [
        'seo_host_pref'        => 'asis',   // asis | www | bare
        'seo_force_https'      => '1',
        'seo_redirect_host'    => '0',      // 301 public requests to the canonical origin
        'seo_publisher_name'   => '',
        'seo_publisher_logo'   => '',
        'seo_org_type'         => '',       // '' = the site default (config/brand.php org_type)
        'seo_news_name'        => '',
        'seo_sitemap_per_file' => '10000',
        'seo_regen_hours'      => '6',
        'seo_feed_items'       => '30',
        'seo_index_tag_min'    => '2',   // deprecated: tag archives are always noindex now (kept so saved settings survive)
        'seo_index_category_min' => '3',
        'seo_index_authors'    => '1',
        'seo_index_stories'    => '1',
    ];

    public static function get(string $key): string
    {
        $v = Settings::raw($key);
        return $v === null || $v === '' ? (self::DEFAULTS[$key] ?? '') : $v;
    }

    /** Production URL as entered (site_url or config), without trailing slash; '' if unknown. */
    public static function productionUrl(): string
    {
        $u = trim((string) (Settings::raw('site_url') ?? ''));
        if (!preg_match('#^https?://[^/\s]+#i', $u)) {
            $u = (string) config('app.base_url', '');
        }
        return rtrim($u, '/');
    }

    /** Apply the HTTPS and hostname rules to an absolute base URL. Development hosts are left alone. */
    public static function normalize(string $base): string
    {
        $p = parse_url($base);
        if ($p === false || empty($p['host']) || Seo::isLocalHost((string) $p['host'])) {
            return rtrim($base, '/');
        }
        $host = strtolower((string) $p['host']);
        $pref = self::get('seo_host_pref');
        if ($pref === 'www' && !str_starts_with($host, 'www.')) {
            $host = 'www.' . $host;
        } elseif ($pref === 'bare' && str_starts_with($host, 'www.')) {
            $host = substr($host, 4);
        }
        $scheme = self::get('seo_force_https') === '1' ? 'https' : strtolower((string) ($p['scheme'] ?? 'https'));
        $port   = isset($p['port']) && !in_array((int) $p['port'], [80, 443], true) ? ':' . $p['port'] : '';
        return $scheme . '://' . $host . $port . rtrim((string) ($p['path'] ?? ''), '/');
    }

    public static function publisherName(): string
    {
        return trim(self::get('seo_publisher_name')) ?: Seo::siteName();
    }

    /** Publisher type in structured data: Organization or NewsMediaOrganization (Admin → SEO → Canonical, else the site default). */
    public static function orgType(): string
    {
        $t = trim(self::get('seo_org_type')) ?: brand('org_type', 'Organization');
        return in_array($t, self::ORG_TYPES, true) ? $t : 'Organization';
    }

    public const ORG_TYPES = ['Organization', 'NewsMediaOrganization'];

    /** A news publisher (enables news wording such as "Latest News" in titles). */
    public static function isNews(): bool
    {
        return self::orgType() === 'NewsMediaOrganization';
    }

    /** Absolute publisher logo URL (structured data, feeds). */
    public static function publisherLogo(): string
    {
        $l = trim(self::get('seo_publisher_logo'));
        return Seo::abs($l !== '' ? $l : (site_logo() ?: SiteIcon::src(512)));   // no logo: the square site icon
    }

    public static function newsName(): string
    {
        return trim(self::get('seo_news_name')) ?: self::publisherName();
    }

    /** @deprecated tag archives are always noindex now; kept so old settings and callers keep working. */
    public static function tagMin(): int
    {
        return max(1, min(50, (int) self::get('seo_index_tag_min')));
    }

    /** Minimum published stories for a category page 1 to stay indexable (0 = always index). */
    public static function categoryMin(): int
    {
        return max(0, min(50, (int) self::get('seo_index_category_min')));
    }

    public static function indexAuthors(): bool
    {
        return self::get('seo_index_authors') === '1';
    }

    public static function indexStories(): bool
    {
        return self::get('seo_index_stories') === '1';
    }

    /** Seconds after which a cached sitemap or feed is rebuilt even without a change event. */
    public static function maxAge(): int
    {
        return 3600 * max(1, min(48, (int) self::get('seo_regen_hours')));
    }

    /**
     * 301 to the canonical origin when the request came in on another host or scheme
     * (public GET/HEAD only; admin, API, CLI and development hosts are never redirected).
     */
    public static function enforce(): void
    {
        if (PHP_SAPI === 'cli' || self::get('seo_redirect_host') !== '1' || Seo::isLocalHost()) {
            return;
        }
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $uri    = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        if (!in_array($method, ['GET', 'HEAD'], true) || preg_match('#(^|/)(admin|api)(/|$)|^/\.well-known/#', (string) parse_url($uri, PHP_URL_PATH))) {
            return;
        }
        $origin = Seo::origin();
        $want   = parse_url($origin);
        if (empty($want['host']) || Seo::isLocalHost((string) $want['host'])) {
            return;
        }
        $https  = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
            || str_contains(strtolower((string) ($_SERVER['HTTP_CF_VISITOR'] ?? '')), '"https"');
        $host   = strtolower(explode(':', (string) ($_SERVER['HTTP_HOST'] ?? ''))[0]);
        $reqPath = (string) parse_url($uri, PHP_URL_PATH);
        $isIndex = (bool) preg_match('#/index\.php$#i', $reqPath);
        if ($host === strtolower((string) $want['host']) && ($https ? 'https' : 'http') === ($want['scheme'] ?? 'https') && !$isIndex) {
            return;
        }
        $path = (string) ($want['path'] ?? '');
        $targetUri = $isIndex ? preg_replace('#/index\.php(\?|$)#i', '/$1', $uri) : $uri;
        header('Location: ' . $want['scheme'] . '://' . $want['host'] . (isset($want['port']) ? ':' . $want['port'] : '')
            . ($path !== '' && str_starts_with((string) $targetUri, $path) ? '' : $path) . $targetUri, true, 301);
        exit;
    }
}
