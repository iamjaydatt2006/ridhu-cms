<?php

declare(strict_types=1);

namespace App;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Ridhu CMS SEO engine — the single source of every page's <head> metadata and JSON-LD.
 *
 * Page controllers describe WHAT the page is (Seo::forArticle(), forCategory(), …); this class decides
 * HOW it is expressed: title, description, robots, canonical, Open Graph, X cards and one connected
 * schema.org @graph (Organization → WebSite → WebPage → NewsArticle/Person/BreadcrumbList/ImageObject).
 * The shared header renders it with Seo::head(). Nothing here invents data: every value comes from the
 * database, config/brand.php or Admin → Settings, and optional properties are omitted when unknown.
 *
 * See docs/SEO.md for the rules (dates, canonicals, robots, sitemaps, duplicate checks).
 */
final class Seo
{
    /** @deprecated tag archives are always noindex now; kept only so old code keeps loading */
    public const TAG_MIN_ARTICLES = 2;
    /** Google truncates around these lengths; used for trimming and editor warnings. */
    public const TITLE_MAX = 65;
    public const DESC_MAX  = 160;
    public const HEADLINE_MAX = 110;

    public const ROBOTS_INDEX   = 'index, follow, max-snippet:-1, max-image-preview:large, max-video-preview:-1';
    public const ROBOTS_NOINDEX = 'noindex, follow';
    public const ROBOTS_PRIVATE = 'noindex, nofollow';

    private const TRACKING_PARAMS = '/^(utm_[a-z_]+|fbclid|gclid|gbraid|wbraid|dclid|msclkid|mc_cid|mc_eid|igshid|ref|ref_src|_ga|_gl|amp|share|s)$/i';

    /* ======================================================================
       Central robots resolution — the one place that decides index / noindex

       Every public page renders its <head> through the shared header, which
       calls Seo::normalize() and then Seo::head(). The resolver below is the
       only code that decides the robots value actually printed, so no
       template can drift back into indexing a paginated, tag, directory,
       search or utility page — and exactly one robots meta tag is emitted.

       Order (first match wins):
         1. previews and private/utility pages stay noindex, nofollow
            (an explicit noindex from a builder is never removed);
         2. paginated URLs (?page=2+) are noindex, follow — globally,
            whatever the route; page 1, page=0, negative and non-numeric
            values never trigger this on their own;
         3. directory listings (/article/, /category/, /tag/) and every tag
            archive (/tag/{slug}) are noindex, follow;
         4. /search (and ?s= there) is noindex, follow;
         5. everything else keeps the builder's decision: index by default,
            noindex when the content is set to noindex, empty, or switched
            off in the indexing policy (authors, web stories, thin categories
            — thin categories only when the count is already known).

       Only the request URI (already in memory) is read: no database query,
       connection, filesystem or network work is added to any request.
       ====================================================================== */

    /** Utility routes that must never be indexed (matched on the normalized path). */
    private const UTILITY_PATHS = [
        '/login', '/register', '/sign-in', '/signin', '/logout',
        '/admin', '/api', '/install.php', '/cron.php', '/share.php', '/like.php',
    ];

    /**
     * The request as the resolver sees it: normalized path (no query, no fragment,
     * URL-decoded, duplicate slashes collapsed, trailing slash dropped except root)
     * and the query string parsed once. Returns [path, query array].
     */
    public static function requestTarget(?string $uri = null): array
    {
        $uri ??= (string) ($_SERVER['REQUEST_URI'] ?? '');
        // parse_url('//tag//x') would read a host name, so a relative request target is split
        // by hand (as router.php does with the raw request line); absolute URLs use parse_url().
        $parts = parse_url($uri);
        if (is_array($parts) && isset($parts['scheme'])) {
            $path = (string) ($parts['path'] ?? '');
        } else {
            $path = strtok($uri, '?#') ?: '';
        }
        $query = [];
        if (is_array($parts) && !empty($parts['query'])) {
            parse_str($parts['query'], $query);
        }
        $path = rawurldecode($path);
        $path = (string) preg_replace('#/{2,}#', '/', $path);
        if ($path === '' || $path[0] !== '/') {
            $path = '/' . $path;
        }
        $path = $path === '/' ? '/' : rtrim($path, '/');
        return [$path === '' ? '/' : $path, $query];
    }

    /** True when a validated page number is 2 or more. Handles any size without overflow warnings. */
    public static function pageNumber(array $query): int
    {
        $v = $query['page'] ?? null;
        if (is_array($v) || $v === null || !preg_match('/^\d+$/', trim((string) $v))) {
            return 0;
        }
        $digits = ltrim(trim((string) $v), '0');
        if ($digits === '') {
            return 0;                                    // page=0
        }
        return strlen($digits) > 9 ? PHP_INT_MAX : (int) $digits;
    }

    /**
     * The single robots decision for a request. $builder is the value the page
     * builder proposed (ROBOTS_INDEX / ROBOTS_NOINDEX / ROBOTS_PRIVATE); $type is
     * the Seo context type, when known. Pure and request-local: no I/O.
     */
    public static function resolveRobots(string $builder, ?string $type = null, ?string $uri = null): string
    {
        [$path, $query] = self::requestTarget($uri);
        $lower = strtolower($path);

        // 1. Private stays private; an explicit noindex is never silently undone.
        if ($builder === self::ROBOTS_PRIVATE) {
            return self::ROBOTS_PRIVATE;
        }
        foreach (self::UTILITY_PATHS as $u) {
            if ($lower === $u || str_starts_with($lower, $u . '/')) {
                return self::ROBOTS_NOINDEX;
            }
        }
        if (preg_match('#(^|/)login(\.php)?$#i', $lower)) {
            return self::ROBOTS_NOINDEX;                 // /login.php, /admin/login.php, …
        }
        if ($builder === self::ROBOTS_NOINDEX) {
            return self::ROBOTS_NOINDEX;
        }

        // 2. Pagination: every ?page=2+ URL is noindex, follow (page 1 is not).
        if (self::pageNumber($query) > 1) {
            return self::ROBOTS_NOINDEX;
        }

        // 3. Directory listings and every tag archive.
        if ($lower === '/article' || $lower === '/category' || $lower === '/tag'
            || str_starts_with($lower, '/tag/')) {
            return self::ROBOTS_NOINDEX;
        }

        // 4. Search results: /search, /search.php, ?s= on the search route.
        if ($lower === '/search' || $lower === '/search.php'
            || (isset($query['s']) && is_scalar($query['s']) && trim((string) $query['s']) !== '')) {
            return self::ROBOTS_NOINDEX;
        }

        // 5. The builder's decision stands (index by default).
        return $builder;
    }

    /**
     * Thin-category gate for forCategory(): a category page 1 below the configured
     * minimum is noindex, follow — but only when the published count is already
     * known to the caller (it is, without a new query), and never over an explicit
     * editor decision. Returns the props to merge into the category context.
     */
    public static function robotsForCategory(int $total, int $page, bool $hasExplicitNoindex = false): string
    {
        if ($hasExplicitNoindex) {
            return self::ROBOTS_NOINDEX;
        }
        if ($page > 1) {
            return self::ROBOTS_NOINDEX;
        }
        return $total >= SeoConfig::categoryMin() ? self::ROBOTS_INDEX : self::ROBOTS_NOINDEX;
    }

    /* ======================================================================
       Identity, URLs, language, dates
       ====================================================================== */

    /** True when the request is served from a development host (localhost, 127.x, LAN, *.local/*.test). */
    public static function isLocalHost(?string $host = null): bool
    {
        $h = strtolower(explode(':', (string) ($host ?? ($_SERVER['HTTP_HOST'] ?? ($_SERVER['SERVER_NAME'] ?? ''))))[0]);
        return $h === '' || $h === 'localhost' || $h === '::1' || $h === '[::1]' || str_starts_with($h, '127.')
            || str_starts_with($h, '192.168.') || str_starts_with($h, '10.') || str_ends_with($h, '.local') || str_ends_with($h, '.test');
    }

    /**
     * Absolute origin for SEO output, e.g. https://example.com — never a development host in production:
     * if the configured base URL points at localhost while a real domain is being served, the site's domain wins
     * (Settings / config/brand.php, else the host of the current request).
     */
    public static function origin(): string
    {
        static $origin = null;
        if ($origin !== null) {
            return $origin;
        }
        $base = rtrim(base_url(), '/');
        $host = (string) parse_url($base, PHP_URL_HOST);
        // a development base URL served on a real host is re-pointed at the site's configured domain only, never at the
        // request's Host header (anyone can send any Host); without a configured domain it stays, and Seo::head() then
        // prints no canonical rather than a forged one
        if (self::isLocalHost($host) && !self::isLocalHost() && site_domain() !== '') {
            $base = 'https://' . site_domain() . Url::installPath();
        }
        // Preferred hostname and HTTPS from Admin → SEO → Canonical URL settings.
        return $origin = SeoConfig::normalize($base);
    }

    /**
     * Absolute URL for a path, root-relative URL or absolute URL (protocol-relative → https). A root-relative URL that
     * already starts with the installation folder (e.g. "/cms/tag/x" from base_url()) gets only the scheme and host;
     * any other path is taken relative to the installation, so the folder is never missing or doubled.
     */
    public static function abs(string $url): string
    {
        $url = trim($url);
        if ($url === '' || str_starts_with($url, 'data:')) {
            return '';
        }
        if (str_starts_with($url, '//')) {
            return 'https:' . $url;
        }
        if (preg_match('#^https?://#i', $url)) {
            // our own pages built from a dev base URL are re-pointed at the production origin
            $p = parse_url($url);
            if (self::isLocalHost((string) ($p['host'] ?? '')) && !self::isLocalHost()) {
                $local = rtrim((string) parse_url(base_url(), PHP_URL_PATH), '/');
                $path = (string) ($p['path'] ?? '/');
                if ($local !== '' && ($path === $local || str_starts_with($path, $local . '/'))) {
                    $path = substr($path, strlen($local)) ?: '/';
                }
                return self::origin() . '/' . ltrim($path, '/') . (isset($p['query']) ? '?' . $p['query'] : '');
            }
            return $url;
        }
        $origin = self::origin();
        $folder = rtrim((string) parse_url($origin, PHP_URL_PATH), '/');
        if ($folder !== '' && ($url === $folder || str_starts_with($url, $folder . '/') || str_starts_with($url, $folder . '?'))) {
            return substr($origin, 0, strlen($origin) - strlen($folder)) . $url;
        }
        return $origin . '/' . ltrim($url, '/');
    }

    /** Canonical form of a URL: absolute, no fragment, tracking parameters removed, remaining params sorted. */
    public static function canonical(string $url): string
    {
        $abs = self::abs($url);
        if ($abs === '') {
            return '';
        }
        $p = parse_url($abs);
        if ($p === false || !isset($p['host'])) {
            return $abs;
        }
        $query = '';
        if (!empty($p['query'])) {
            parse_str($p['query'], $q);
            $q = array_filter($q, static fn ($k): bool => !preg_match(self::TRACKING_PARAMS, (string) $k), ARRAY_FILTER_USE_KEY);
            ksort($q);
            $query = $q === [] ? '' : '?' . http_build_query($q);
        }
        $path = $p['path'] ?? '/';
        return ($p['scheme'] ?? 'https') . '://' . strtolower($p['host']) . (isset($p['port']) ? ':' . $p['port'] : '') . $path . $query;
    }

    public static function siteName(): string
    {
        return (string) site_name();
    }

    /** BCP 47 language of the site content, e.g. "en". */
    public static function lang(): string
    {
        $l = strtolower(trim((string) (setting('site_lang', '') ?: brand('site_lang', 'en'))));
        return preg_match('/^[a-z]{2,3}$/', $l) ? $l : 'en';
    }

    /** Open Graph locale, e.g. "en_IN" (config app.locale, kept consistent with the site language). */
    public static function locale(): string
    {
        $loc = (string) config('app.locale', '');
        return preg_match('/^' . self::lang() . '_[A-Z]{2}$/', $loc) ? $loc : self::lang() . '_IN';
    }

    /** schema.org inLanguage, e.g. "en-IN". */
    public static function inLanguage(): string
    {
        return str_replace('_', '-', self::locale());
    }

    /**
     * ISO 8601 with offset in the site time zone (e.g. 2026-11-18T03:30:00+05:30), or null.
     * Stored DATETIMEs are in the site time zone: Database::connect() aligns the MySQL session zone with PHP's.
     */
    public static function iso(?string $datetime): ?string
    {
        if ($datetime === null || trim($datetime) === '' || str_starts_with($datetime, '0000')) {
            return null;
        }
        try {
            $tz = new DateTimeZone(date_default_timezone_get());
            return (new DateTimeImmutable($datetime, $tz))->setTimezone($tz)->format(DATE_ATOM);
        } catch (\Throwable) {
            return null;
        }
    }

    /** Plain text from HTML: tags stripped, entities decoded, whitespace collapsed. */
    public static function plain(string $html): string
    {
        $t = strip_tags(str_replace('<', ' <', $html));
        $t = html_entity_decode($t, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim((string) preg_replace('/\s+/u', ' ', $t));
    }

    /** Trim text to $max characters on a word boundary (adds "…" only when something was cut). */
    public static function trim(string $text, int $max): string
    {
        $text = self::plain($text);
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        $cut = mb_substr($text, 0, $max - 1);
        $sp  = mb_strrpos($cut, ' ');
        if ($sp !== false && $sp > $max * 0.6) {
            $cut = mb_substr($cut, 0, $sp);
        }
        return rtrim($cut, " ,;:.-–—") . '…';
    }

    /** First non-empty candidate, cleaned and trimmed for a meta description. */
    public static function description(?string ...$candidates): string
    {
        foreach ($candidates as $c) {
            $c = self::plain((string) $c);
            if ($c !== '') {
                return self::trim($c, self::DESC_MAX);
            }
        }
        return self::trim((string) setting('default_meta_desc', ''), self::DESC_MAX);
    }

    /** "<page title> — <site>", without repeating the site name. */
    public static function title(string $title, bool $withSite = true): string
    {
        $title = self::plain(page_text($title));
        $site  = self::siteName();
        if (!$withSite || $site === '' || mb_stripos($title, $site) !== false) {
            return $title !== '' ? $title : $site;
        }
        return $title . ' — ' . $site;
    }

    /** Fingerprint of an article's text (case/punctuation-insensitive) for duplicate-content checks. */
    public static function contentHash(string $html): string
    {
        $t = mb_strtolower(self::plain($html));
        $t = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $t);
        return sha1(trim($t));
    }

    /* ======================================================================
       Images
       ====================================================================== */

    /**
     * Image description for OG/schema: absolute URL, pixel size (local files), MIME type.
     * @return array{url:string,width:?int,height:?int,type:?string,alt:string,caption:string,credit:string}|null
     */
    public static function image(?string $src, string $alt = '', string $caption = '', string $credit = ''): ?array
    {
        $src = trim((string) $src);
        if ($src === '' || str_starts_with($src, 'data:')) {
            return null;
        }
        $dims = seo_img_dims(str_starts_with($src, 'http') || str_starts_with($src, '/') ? $src : '/' . $src);
        $ext  = strtolower((string) pathinfo((string) parse_url($src, PHP_URL_PATH), PATHINFO_EXTENSION));
        $mime = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif', 'avif' => 'image/avif'][$ext] ?? null;
        return [
            'url' => self::abs($src), 'width' => $dims[0] ?? null, 'height' => $dims[1] ?? null, 'type' => $mime,
            'alt' => self::plain($alt), 'caption' => self::plain($caption), 'credit' => self::plain($credit),
        ];
    }

    /** Site-wide share image (Admin → Settings → default OG image, else assets/img/og-cover.jpg). */
    public static function defaultImage(): array
    {
        $img = (string) setting('og_default_image', '') ?: asset('img/og-cover.jpg');
        return self::image($img, self::siteName()) ?? ['url' => self::abs($img), 'width' => null, 'height' => null, 'type' => null, 'alt' => self::siteName(), 'caption' => '', 'credit' => ''];
    }

    /**
     * Alt text for an article's lead image: the editor's alt → the media library's alt for that file →
     * the caption (when it says more than the headline) → the headline as the last resort.
     */
    public static function articleImageAlt(array $a): string
    {
        $title = self::plain((string) ($a['title'] ?? ''));
        $lib = Media::forUrl((string) ($a['featured_image'] ?? ''));
        foreach ([(string) ($a['image_alt'] ?? ''), (string) ($lib['alt'] ?? ''), (string) ($a['image_caption'] ?? ''), (string) ($lib['caption'] ?? '')] as $c) {
            $c = self::plain($c);
            if ($c !== '' && mb_strtolower($c) !== mb_strtolower($title)) {
                return self::trim($c, 160);
            }
        }
        return $title;
    }

    /** Caption shown under the lead image (never just a copy of the headline): the article's, else the library's. */
    public static function articleImageCaption(array $a): string
    {
        $c = self::plain((string) ($a['image_caption'] ?? ''));
        if ($c === '') {
            $c = self::plain((string) (Media::forUrl((string) ($a['featured_image'] ?? ''))['caption'] ?? ''));
        }
        return mb_strtolower($c) === mb_strtolower(self::plain((string) ($a['title'] ?? ''))) ? '' : $c;
    }

    /** Credit line of the lead image: the article's, else the library's. */
    public static function articleImageCredit(array $a): string
    {
        $c = self::plain((string) ($a['image_credit'] ?? ''));
        return $c !== '' ? $c : self::plain((string) (Media::forUrl((string) ($a['featured_image'] ?? ''))['credit'] ?? ''));
    }

    /* ======================================================================
       schema.org entities (stable @id values; referenced, never duplicated)
       ====================================================================== */

    public static function orgId(): string
    {
        return self::origin() . '/#organization';
    }

    public static function websiteId(): string
    {
        return self::origin() . '/#website';
    }

    /** Verified profile links of the publication (Admin → Settings → social links). */
    public static function sameAs(): array
    {
        $out = [];
        foreach (['social_facebook', 'social_x', 'social_youtube', 'social_instagram'] as $k) {
            $u = safe_http_url((string) setting($k, ''));
            if ($u !== '' && !str_contains($u, '/share/')) {   // a "share/p/…" post link is not a profile
                $out[] = $u;
            }
        }
        return array_values(array_unique($out));
    }

    public static function organization(): array
    {
        $logo = self::image(SeoConfig::publisherLogo());
        $org  = [
            '@type' => SeoConfig::orgType(),
            '@id'   => self::orgId(),
            'name'  => SeoConfig::publisherName(),
            'url'   => self::origin() . '/',
        ];
        if ($logo !== null) {
            $org['logo'] = array_filter(['@type' => 'ImageObject', '@id' => self::origin() . '/#logo', 'url' => $logo['url'],
                'contentUrl' => $logo['url'], 'width' => $logo['width'], 'height' => $logo['height'], 'caption' => SeoConfig::publisherName()]);
            $org['image'] = ['@id' => self::origin() . '/#logo'];
        }
        $desc = trim((string) setting('site_org_description', '')) ?: (string) setting('footer_about', '');
        if (($d = self::plain(page_text($desc))) !== '') {
            $org['description'] = self::trim($d, 300);
        }
        if (($legal = trim((string) setting('site_legal_name', ''))) !== '' && $legal !== $org['name']) {
            $org['legalName'] = $legal;
        }
        if (($s = self::sameAs()) !== []) {
            $org['sameAs'] = $s;
        }
        $email = trim((string) setting('contact_email', ''));
        $phone = phone_list((string) setting('contact_phone', ''))[0][1] ?? '';
        $general = trim((string) setting('contact_general_email', ''));
        if (filter_var($general, FILTER_VALIDATE_EMAIL) || filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $org['email'] = filter_var($general, FILTER_VALIDATE_EMAIL) ? $general : $email;
        }
        if ($phone !== '') {
            $org['telephone'] = $phone;
        }
        if ($email !== '' || $phone !== '') {
            $org['contactPoint'] = [array_filter(['@type' => 'ContactPoint', 'contactType' => 'editorial',
                'email' => $email ?: null, 'telephone' => $phone ?: null, 'url' => self::abs('contact-us.php')])];
        }
        // customer support (Site Settings → Contact information): an email address, a phone number or an https:// page
        if (($sup = trim((string) setting('contact_support', ''))) !== '') {
            $kind = filter_var($sup, FILTER_VALIDATE_EMAIL) ? 'email' : (preg_match('#^https://#i', $sup) ? 'url' : 'telephone');
            $sup  = $kind === 'telephone' ? (phone_list($sup)[0][1] ?? '') : $sup;
            if ($sup !== '') {
                $org['contactPoint'][] = ['@type' => 'ContactPoint', 'contactType' => 'customer support', $kind => $sup];
            }
        }
        if (($addr = Organization::postalAddress()) !== null) {
            $org['address'] = $addr;
        }
        // the newsroom's published standards pages (Admin → Pages): only while they are public (looked up once a request)
        static $stdCache = null;
        $std = $stdCache ?? [];
        foreach ($stdCache === null ? ['publishingPrinciples' => 'editorial-policy', 'correctionsPolicy' => 'corrections-policy', 'masthead' => 'editorial-team'] : [] as $prop => $slug) {
            try {
                $pg = Pages::visible($slug);
            } catch (\Throwable) {
                $pg = null;
            }
            if ($pg !== null && (int) ($pg['is_system'] ?? 0) === 0 && (string) ($pg['robots'] ?? '') !== 'noindex') {
                $std[$prop] = self::origin() . Pages::path($pg);
            }
        }
        $stdCache = $std;
        if ($org['@type'] !== 'NewsMediaOrganization') {
            $std = array_intersect_key($std, ['publishingPrinciples' => 1]);   // the other two are NewsMediaOrganization properties
        }
        return $org + $std;
    }

    public static function website(): array
    {
        return array_filter([
            '@type'       => 'WebSite',
            '@id'         => self::websiteId(),
            'url'         => self::origin() . '/',
            'name'        => self::siteName(),
            'description' => self::trim((string) setting('default_meta_desc', ''), 300) ?: null,
            'publisher'   => ['@id' => self::orgId()],
            'inLanguage'  => self::inLanguage(),
            'potentialAction' => [
                '@type'       => 'SearchAction',
                'target'      => ['@type' => 'EntryPoint', 'urlTemplate' => self::abs('search') . '?q={search_term_string}'],
                'query-input' => 'required name=search_term_string',
            ],
        ]);
    }

    /** Desk / bureau / team accounts are organisations, not people. */
    public static function isDeskAccount(array $u): bool
    {
        return (bool) preg_match('/\b(desk|team|bureau|staff|newsroom)\b/i', (string) ($u['name'] ?? ''))
            || (bool) preg_match('/-desk$/i', (string) ($u['username'] ?? ''));
    }

    /**
     * Author entity from a users row (keys: name, username, avatar, designation, bio, social_twitter, social_fb).
     * Only facts the newsroom entered are used; missing properties are omitted.
     */
    public static function person(array $u): array
    {
        $au   = author_url((string) ($u['username'] ?? ''));   // '' = no public profile
        $url  = $au !== '' ? self::abs($au) : '';
        $desk = self::isDeskAccount($u);
        $p = [
            '@type' => $desk ? 'Organization' : 'Person',
            '@id'   => ($url !== '' ? $url : self::origin() . '/#author-' . md5((string) ($u['name'] ?? ''))) . '#' . ($desk ? 'organization' : 'person'),
            'name'  => self::plain((string) ($u['name'] ?? '')),
        ];
        // "Author schema" switched off for this person (Users → edit): the name only (a byline still needs it)
        $info = !empty($u['username']) ? Authors::info((string) $u['username']) : null;
        if ($info !== null && !$info['schema']) {
            return $p;
        }
        if ($url !== '') {
            $p['url'] = $url;
        }
        if (($av = avatar_url((string) ($u['avatar'] ?? ''))) !== '' && ($img = self::image((string) strtok($av, '?'))) !== null) {
            $p[$desk ? 'logo' : 'image'] = array_filter(['@type' => 'ImageObject', 'url' => $img['url'], 'width' => $img['width'], 'height' => $img['height']]);
        }
        $job = self::plain((string) ($u['designation'] ?? ''));
        if (!$desk && $job !== '' && mb_strtolower($job) !== mb_strtolower($p['name'])) {
            $p['jobTitle'] = $job;
        }
        if (($bio = self::plain((string) ($u['bio'] ?? ''))) !== '') {
            $p['description'] = self::trim($bio, 300);
        }
        // only profiles the author (or an admin) entered; nothing is looked up or guessed
        $same = array_values(array_unique(array_filter(array_map(static fn (string $k): string => safe_http_url((string) ($u[$k] ?? '')),
            ['social_twitter', 'social_fb', 'social_linkedin', 'social_instagram', 'social_youtube', 'website']))));
        if ($same !== []) {
            $p['sameAs'] = $same;
        }
        $topics = array_values(array_filter(array_map(static fn (string $t): string => self::plain(trim($t)), explode(',', (string) ($u['expertise'] ?? ''))), static fn (string $t): bool => $t !== ''));
        if (!$desk && $topics !== []) {
            $p['knowsAbout'] = array_slice($topics, 0, 12);
        }
        if ($desk) {
            $p['parentOrganization'] = ['@id' => self::orgId()];
        } else {
            $p['worksFor'] = ['@id' => self::orgId()];
        }
        return $p;
    }

    /**
     * BreadcrumbList for a page. $crumbs = [[name, url], …] from Home to the current page.
     * The same array renders the visible breadcrumb (breadcrumb_html()), so both always match.
     */
    public static function breadcrumbs(array $crumbs, string $pageUrl): array
    {
        $items = [];
        foreach (array_values($crumbs) as $i => [$name, $url]) {
            $items[] = ['@type' => 'ListItem', 'position' => $i + 1, 'name' => self::plain((string) $name), 'item' => self::canonical((string) ($url ?: $pageUrl))];
        }
        return ['@type' => 'BreadcrumbList', '@id' => $pageUrl . '#breadcrumb', 'itemListElement' => $items];
    }

    /** ItemList of URLs (category / tag / author / story listings). */
    public static function itemList(array $urls, string $pageUrl): array
    {
        $els = [];
        foreach (array_values($urls) as $i => $u) {
            $els[] = ['@type' => 'ListItem', 'position' => $i + 1, 'url' => self::canonical((string) $u)];
        }
        return ['@type' => 'ItemList', '@id' => $pageUrl . '#itemlist', 'numberOfItems' => count($els), 'itemListElement' => $els];
    }

    /** YouTube video ID from a URL, or ''. */
    public static function youtubeId(string $url): string
    {
        return preg_match('#(?:youtu\.be/|youtube(?:-nocookie)?\.com/(?:watch\?(?:.*&)?v=|embed/|shorts/|live/))([A-Za-z0-9_-]{11})#', $url, $m) ? $m[1] : '';
    }

    /* ======================================================================
       Page contexts (what each controller passes to the header as $meta)
       ====================================================================== */

    /** Common defaults for every page context. */
    private static function base(array $ctx): array
    {
        return $ctx + [
            'type' => 'page', 'title' => self::siteName(), 'description' => '', 'canonical' => '', 'robots' => self::ROBOTS_INDEX,
            'image' => null, 'og_type' => 'website', 'og' => [], 'twitter' => [], 'article' => null, 'breadcrumbs' => [],
            'webpage_type' => 'WebPage', 'graph' => [], 'prev' => null, 'next' => null, 'author' => null, 'active' => '',
        ];
    }

    public static function forHome(): array
    {
        $url = self::origin() . '/';
        $tag = trim((string) setting('site_tagline', ''));
        return self::base([
            'type' => 'home', 'title' => self::siteName() . ($tag !== '' ? ' — ' . self::trim($tag, 60) : ''), 'title_raw' => true,
            'description' => self::description((string) setting('default_meta_desc', '')),
            'canonical' => $url, 'active' => 'home',
        ]);
    }

    /**
     * Article page.
     * @param array $a        article row (Articles::findBySlug: all article columns plus category and author aliases)
     * @param array $tags     tag names
     * @param array $sections category names (primary first)
     * @param array $parents  [[name, url], …] parent categories of the primary category (outermost first)
     */
    public static function forArticle(array $a, array $tags, array $sections, array $parents = [], bool $preview = false, ?array $comments = null, ?array $live = null, array $corrections = []): array
    {
        $own   = self::canonical(article_url((string) $a['slug']));
        $canon = $own;
        $cu    = trim((string) ($a['canonical_url'] ?? ''));
        if ($cu !== '' && preg_match('#^https?://#i', $cu) && !self::isLocalHost((string) parse_url($cu, PHP_URL_HOST))) {
            $canon = self::canonical($cu);           // syndicated / republished story: the original is canonical
        }
        $published = self::iso((string) ($a['published_at'] ?? ''));
        $modified  = self::iso((string) ($a['modified_at'] ?? '')) ?? $published;
        if ($published !== null && $modified !== null && strtotime($modified) < strtotime($published)) {
            $modified = $published;                  // never "modified" before it was published
        }

        $headline = self::plain((string) $a['title']);
        $desc     = self::description((string) ($a['meta_desc'] ?? ''), (string) ($a['subtitle'] ?? ''), (string) ($a['content'] ?? ''));
        $alt      = self::articleImageAlt($a);
        $lead     = self::image((string) ($a['featured_image'] ?? ''), $alt, self::articleImageCaption($a), self::articleImageCredit($a));
        $leadLib  = Media::forUrl((string) ($a['featured_image'] ?? ''));
        $social   = self::image((string) ($a['og_image'] ?? ''), $alt) ?? $lead;
        $twImg    = self::image((string) ($a['twitter_image'] ?? ''), $alt) ?? $social;

        $author = [
            'name' => $a['author_name'] ?? '', 'username' => $a['author_username'] ?? '', 'avatar' => $a['author_avatar'] ?? '',
            'designation' => $a['author_designation'] ?? '', 'bio' => $a['author_bio'] ?? '',
            'social_twitter' => $a['author_twitter'] ?? '', 'social_fb' => $a['author_fb'] ?? '',
            'expertise' => $a['author_expertise'] ?? '', 'website' => $a['author_website'] ?? '', 'social_linkedin' => $a['author_linkedin'] ?? '',
            'social_instagram' => $a['author_instagram'] ?? '', 'social_youtube' => $a['author_youtube'] ?? '',
        ];
        $person = self::person($author);
        $graph = [$person];
        $authorRefs = [['@id' => $person['@id']]];
        $authorNames = [$author['name']];
        $authorUrls = [$person['url'] ?? ''];
        // Every publicly credited author is its own Person (App\Collab\Credits::publicFor), in byline order: the same
        // list the visible byline is drawn from. No credited active author: the publisher is the author.
        if (isset($a['credits']) && is_array($a['credits'])) {
            $graph = [];
            $authorRefs = [];
            $authorNames = [];
            $authorUrls = [];
            foreach ($a['credits'] as $c) {
                $p = self::person(Collab\Credits::asPerson($c));
                if (in_array($p['@id'], array_column($graph, '@id'), true)) {
                    continue;
                }
                $graph[] = $p;
                $authorRefs[] = ['@id' => $p['@id']];
                $authorNames[] = (string) $c['name'];
                $authorUrls[] = $p['url'] ?? '';
            }
            if ($authorRefs === []) {
                $authorRefs = [['@id' => self::orgId()]];
                $authorNames = [site_name()];
            }
            $person = $graph[0] ?? ['url' => ''];
            $author['social_twitter'] = (string) ($a['credits'][0]['social_twitter'] ?? '');
        }
        $article = [
            '@type'            => isset(Articles::SCHEMA_TYPES[(string) ($a['schema_type'] ?? '')]) ? (string) $a['schema_type'] : 'NewsArticle',
            '@id'              => $own . '#article',
            'isPartOf'         => ['@id' => $own . '#webpage'],
            'mainEntityOfPage' => ['@id' => $own . '#webpage'],
            'url'              => $canon,
            'headline'         => self::trim($headline, self::HEADLINE_MAX),
            'description'      => $desc,
            'datePublished'    => $published,
            'dateModified'     => $modified,
            'author'           => $authorRefs,
            'publisher'        => ['@id' => self::orgId()],
            'articleSection'   => count($sections) === 1 ? $sections[0] : array_values($sections),
            'inLanguage'       => self::inLanguage(),
            'isAccessibleForFree' => true,
            'wordCount'        => text_word_count((string) ($a['content'] ?? '')),
        ];
        $alts = self::plain((string) ($a['meta_title'] ?? ''));
        if ($alts !== '' && mb_strtolower($alts) !== mb_strtolower($headline)) {
            $article['alternativeHeadline'] = $alts;
        }
        if ($tags !== []) {
            $article['keywords'] = array_values($tags);
        }
        // Own reporting only: a story with a named outside source or a canonical elsewhere is not claimed as ours.
        $ownCanon = trim((string) ($a['canonical_url'] ?? ''));
        if (trim((string) ($a['source'] ?? '')) === '' && ($ownCanon === '' || self::canonical($ownCanon) === $canon) && $published !== null) {
            $article['copyrightHolder'] = ['@id' => self::orgId()];
            $article['copyrightYear'] = (int) substr($published, 0, 4);
        }
        if ($live !== null) {
            // A live blog is one LiveBlogPosting with its published updates as BlogPosting items.
            $article['@type'] = 'LiveBlogPosting';
            $m = $live['meta'];
            if (($cd = self::plain((string) ($m['description'] ?? ''))) !== '') {
                $article['description'] = $cd;      // the coverage summary written for this live blog
            }
            $start = self::iso((string) ($m['coverage_start'] ?? '')) ?? $published;
            if ($start !== null) {
                $article['coverageStartTime'] = $start;
            }
            if (($m['state'] ?? '') === 'ended') {
                $end = self::iso((string) ($m['coverage_end'] ?? ''));
                if ($end !== null) {
                    $article['coverageEndTime'] = $end;
                }
            } elseif (($exp = self::iso((string) ($m['coverage_end_expected'] ?? ''))) !== null) {
                $article['coverageEndTime'] = $exp;   // planned end while coverage is running
            }
            $lang = trim((string) ($m['language'] ?? '')) ?: self::inLanguage();
            $article['inLanguage'] = $lang;
            $ups = [];
            foreach ($live['updates'] as $u) {
                $o = LiveView::schema($u, $own, $lang);
                if ($o !== []) {
                    $ups[] = $o;
                }
            }
            if ($ups !== []) {
                $article['liveBlogUpdate'] = $ups;
            }
            $lastIso = self::iso((string) ($live['last'] ?? ''));
            if ($lastIso !== null && ($article['dateModified'] === null || strtotime($lastIso) > strtotime((string) $article['dateModified']))) {
                $article['dateModified'] = $lastIso;
            }
            unset($article['wordCount']);
        }
        // published corrections and clarifications (the public log on the page): schema.org CorrectionComment
        $cc = [];
        foreach ($corrections as $c) {
            if (!in_array($c['kind'] ?? '', ['correction', 'clarification'], true) || empty($c['is_visible'])) {
                continue;
            }
            $txt = self::plain(trim((string) $c['title'] . (trim((string) ($c['body'] ?? '')) !== '' ? '. ' . $c['body'] : '')));
            if ($txt !== '' && ($d = self::iso((string) $c['occurred_at'])) !== null) {
                $cc[] = ['@type' => 'CorrectionComment', 'text' => self::trim($txt, 500), 'datePublished' => $d];
            }
        }
        if ($cc !== []) {
            $article['correction'] = $cc;
        }
        if ($comments !== null && $comments['items'] !== []) {
            $article['commentCount'] = (int) $comments['count'];   // readers can see these; pending / spam / removed are excluded
            $article['comment']      = $comments['items'];
        }
        if ($lead !== null) {
            $graph[] = array_filter([
                '@type' => 'ImageObject', '@id' => $own . '#primaryimage', 'url' => $lead['url'], 'contentUrl' => $lead['url'],
                'width' => $lead['width'], 'height' => $lead['height'], 'caption' => $lead['caption'] ?: null,
                'description' => $lead['alt'] ?: null, 'creditText' => $lead['credit'] ?: null,
                // creator, copyright and licence only when the media library records them (never guessed from the credit line)
                'creator' => ($leadLib['creator'] ?? '') !== '' ? ['@type' => 'Person', 'name' => $leadLib['creator']] : null,
                'copyrightNotice' => ($leadLib['copyright'] ?? '') !== '' ? $leadLib['copyright'] : null,
                'license' => ($leadLib['license_url'] ?? '') !== '' ? $leadLib['license_url'] : null,
                'inLanguage' => self::inLanguage(), 'representativeOfPage' => true,
            ], static fn ($v): bool => $v !== null);
            $article['image'] = ['@id' => $own . '#primaryimage'];
            $article['thumbnailUrl'] = $lead['url'];
        }
        if (($yt = self::youtubeId((string) ($a['video_url'] ?? ''))) !== '') {
            $graph[] = [
                '@type' => 'VideoObject', '@id' => $own . '#video', 'name' => $headline, 'description' => $desc,
                'thumbnailUrl' => ['https://i.ytimg.com/vi/' . $yt . '/hqdefault.jpg'], 'uploadDate' => $published,
                'embedUrl' => 'https://www.youtube.com/embed/' . $yt, 'url' => 'https://www.youtube.com/watch?v=' . $yt,
                'publisher' => ['@id' => self::orgId()], 'inLanguage' => self::inLanguage(),
            ];
            $article['video'] = ['@id' => $own . '#video'];
        }
        $graph[] = array_filter($article, static fn ($v): bool => $v !== null);

        $crumbs = ($a['type'] ?? '') === 'live_blog'
            ? [['Home', self::origin() . '/'], [LiveBlogs::settings()['index_title'], self::canonical(\live_url())], [$headline, $own]]   // Home › Live Updates › headline
            : array_merge([['Home', self::origin() . '/']], $parents,
                [[(string) $a['category_name'], category_url((string) $a['category_slug'])], [$headline, $own]]);

        $robots = $preview ? self::ROBOTS_PRIVATE : (($a['robots'] ?? '') === 'noindex' ? self::ROBOTS_NOINDEX : self::ROBOTS_INDEX);
        return self::base([
            'type' => 'article', 'title' => (string) (($a['meta_title'] ?? '') ?: $headline), 'description' => $desc,
            'canonical' => $canon, 'self' => $own, 'robots' => $robots, 'image' => $social, 'og_type' => 'article',
            'og' => ['title' => (string) ($a['og_title'] ?? ''), 'description' => (string) ($a['og_desc'] ?? '')],
            'twitter' => ['title' => (string) ($a['twitter_title'] ?? ''), 'description' => (string) ($a['twitter_desc'] ?? ''), 'image' => $twImg,
                          'creator' => $author['social_twitter']],
            'article' => ['published' => $published, 'modified' => $modified, 'section' => (string) $a['category_name'], 'tags' => $tags,
                          'author' => array_values(array_filter($authorUrls))],
            'author' => implode(', ', array_filter($authorNames)), 'breadcrumbs' => $crumbs, 'webpage_type' => 'WebPage', 'graph' => $graph,
            'primary_image' => $lead !== null ? $own . '#primaryimage' : null,
            'webpage_extra' => array_filter(['datePublished' => $published, 'dateModified' => $modified]),
            'active' => (string) $a['category_slug'],
        ]);
    }

    /** Category archive (paginated). $parents = [[name, url], …]; $urls = article URLs listed on this page. */
    public static function forCategory(array $cat, array $parents, array $urls, int $page, int $pages, int $total): array
    {
        $base  = category_url((string) $cat['slug']);
        $url   = self::canonical($base . ($page > 1 ? '?page=' . $page : ''));
        $name  = self::plain((string) $cat['name']);
        $title = (string) (($cat['meta_title'] ?? '') ?: $name . ' News');
        $desc  = self::description((string) ($cat['meta_desc'] ?? ''), (string) ($cat['description'] ?? ''),
            'Latest ' . $name . ' news, updates and analysis from ' . self::siteName() . '.');
        return self::paginated(self::base([
            'type' => 'category', 'title' => $title, 'description' => $desc, 'canonical' => $url,
            // page 1 only, and only once the category clears the thin threshold ($total is already
            // counted by the controller — no extra query); pages 2+ are noindex, follow.
            // An editor-set noindex on the category row (if the column exists) always wins.
            'robots' => self::robotsForCategory($total, $page, ($cat['robots'] ?? '') === 'noindex'), 'webpage_type' => 'CollectionPage',
            'breadcrumbs' => array_merge([['Home', self::origin() . '/']], $parents, [[$name, $base]]),
            'graph' => $urls !== [] ? [self::itemList($urls, $url)] : [], 'webpage_extra' => ['mainEntity' => $urls !== [] ? ['@id' => $url . '#itemlist'] : null],
            'active' => (string) $cat['slug'],
        ]), $base, $page, $pages);
    }

    /** Every tag archive is noindex, follow (all pages) — crawlers still reach it, links are followed. */
    public static function forTag(string $name, string $baseUrl, array $urls, int $page, int $pages, int $total): array
    {
        $url  = self::canonical($baseUrl . ($page > 1 ? '?page=' . $page : ''));
        $name = self::plain($name);
        return self::paginated(self::base([
            'type' => 'tag', 'title' => $name . (SeoConfig::isNews() ? ' — Latest News & Updates' : ''),
            'description' => self::description((SeoConfig::isNews() ? 'Latest news, updates and reports on ' : 'Everything on ') . $name . ' from ' . self::siteName() . '.'),
            'canonical' => $url, 'robots' => self::ROBOTS_NOINDEX,
            'webpage_type' => 'CollectionPage', 'breadcrumbs' => [['Home', self::origin() . '/'], ['#' . $name, $baseUrl]],
            'graph' => $urls !== [] ? [self::itemList($urls, $url)] : [], 'webpage_extra' => ['mainEntity' => $urls !== [] ? ['@id' => $url . '#itemlist'] : null],
        ]), $baseUrl, $page, $pages);
    }

    /** Author profile. $u = users row. */
    public static function forAuthor(array $u, array $urls, int $page, int $pages, int $total): array
    {
        $base   = Authors::url((string) $u['author_slug']);
        $url    = self::canonical($base . ($page > 1 ? '?page=' . $page : ''));
        $person = self::person($u);
        $desig  = self::plain((string) ($u['designation'] ?? ''));
        $graph  = [$person];
        if ($urls !== []) {
            $graph[] = self::itemList($urls, $url);
        }
        return self::paginated(self::base([
            'type' => 'author', 'title' => self::plain((string) $u['name']) . ($desig !== '' && $desig !== $u['name'] ? ', ' . $desig : ''),
            'description' => self::description((string) ($u['bio'] ?? ''), self::plain((string) $u['name']) . ' — news and reports on ' . self::siteName() . '.'),
            'canonical' => $url, 'robots' => ($page <= 1 && $total > 0 && SeoConfig::indexAuthors()) ? self::ROBOTS_INDEX : self::ROBOTS_NOINDEX, 'og_type' => 'profile',
            'image' => ($av = avatar_url((string) ($u['avatar'] ?? ''))) !== '' ? self::image((string) strtok($av, '?'), (string) $u['name']) : null,
            'webpage_type' => 'ProfilePage', 'webpage_extra' => ['mainEntity' => ['@id' => $person['@id']]],
            'breadcrumbs' => [['Home', self::origin() . '/'], ['Authors', self::canonical(Authors::directoryUrl())], [self::plain((string) $u['name']), $base]], 'graph' => $graph,
        ]), $base, $page, $pages);
    }

    /**
     * Author directory /author/: CollectionPage with an ItemList of the profiles on the page (ProfilePage URLs).
     * Searched views are noindex (they would duplicate the directory).
     */
    public static function forAuthorDirectory(array $profileUrls, int $page, int $pages, int $total, string $q): array
    {
        $ctx = self::forArchive([
            'path' => Authors::directoryUrl(), 'title' => 'Authors — ' . self::siteName(),
            'desc' => 'The reporters, editors and contributors of ' . self::siteName() . ': their profiles and the stories they wrote.',
            'crumb' => 'Authors', 'urls' => $profileUrls, 'page' => $page, 'pages' => $pages, 'total' => $total,
            'filtered' => $q !== '', 'query' => ['q' => $q],
        ]);
        return $ctx;
    }

    /** Directory-listing sections that are never indexed (the resolver enforces this too, belt and braces). */
    private static function archiveIndexable(string $path): bool
    {
        $p = strtolower('/' . trim((string) parse_url($path, PHP_URL_PATH), '/'));
        return !in_array($p, ['/article', '/category', '/tag'], true);
    }

    /**
     * Listing pages served through forArchive(): /live/, the author directory, /article/, /category/, /tag/.
     * CollectionPage + ItemList of what the page lists. Filtered or searched views are noindex (they would
     * duplicate the listing), pages 2+ are always noindex, follow, and the directory listings
     * /article/, /category/ and /tag/ are noindex on every page. resolveRobots() makes the final call.
     * @param array{path:string,title:string,desc:string,crumb:string,urls:list<string>,page:int,pages:int,total:int,filtered?:bool,query?:array<string,string>} $o
     */
    public static function forArchive(array $o): array
    {
        $base = self::canonical((string) $o['path']);
        $q = array_filter((array) ($o['query'] ?? []), static fn ($v): bool => $v !== '' && $v !== null);
        if ((int) $o['page'] > 1) {
            $q['page'] = (string) $o['page'];
        }
        $url = self::canonical($base . ($q !== [] ? '?' . http_build_query($q) : ''));
        // Only unfiltered page 1 may be indexed, and only when the section type allows it at all
        // (/article/, /category/, /tag/ directory listings are noindex — see resolveRobots()).
        $index = empty($o['filtered']) && (int) $o['total'] > 0 && (int) $o['page'] <= 1 && self::archiveIndexable($base);
        $ctx = self::base([
            'type' => 'archive', 'title' => (string) $o['title'], 'description' => self::description((string) $o['desc']),
            'canonical' => $url, 'robots' => $index ? self::ROBOTS_INDEX : self::ROBOTS_NOINDEX, 'webpage_type' => 'CollectionPage',
            'breadcrumbs' => [['Home', self::origin() . '/'], [(string) $o['crumb'], $base]],
            'graph' => $o['urls'] !== [] ? [self::itemList($o['urls'], $url)] : [],
            'webpage_extra' => ['mainEntity' => $o['urls'] !== [] ? ['@id' => $url . '#itemlist'] : null],
        ]);
        $page = (int) $o['page'];
        $pages = (int) $o['pages'];
        if ($page > 1) {
            $ctx['title'] .= ' — Page ' . $page;
            $ctx['description'] = self::trim('Page ' . $page . ': ' . $ctx['description'], self::DESC_MAX);
        }
        $pq = static function (int $p) use ($o, $base): string {
            $x = array_filter((array) ($o['query'] ?? []), static fn ($v): bool => $v !== '' && $v !== null);
            if ($p > 1) { $x['page'] = (string) $p; }
            return self::canonical($base . ($x !== [] ? '?' . http_build_query($x) : ''));
        };
        $ctx['prev'] = $page > 1 ? $pq($page - 1) : null;
        $ctx['next'] = $page < $pages ? $pq($page + 1) : null;
        return $ctx;
    }

    /** Public image gallery (/gallery/{slug}): ImageGallery page with one ImageObject per image (rights only when recorded). */
    public static function forGallery(array $g, array $items): array
    {
        $url = self::canonical('gallery/' . rawurlencode((string) $g['slug']));
        $objects = [];
        foreach ($items as $it) {
            $lib = Media::forUrl((string) $it['url']) ?? [];
            $abs = self::abs('/' . ltrim((string) $it['url'], '/'));
            $objects[] = array_filter([
                '@type' => 'ImageObject', 'contentUrl' => $abs, 'url' => $abs, 'width' => (int) $it['width'] ?: null, 'height' => (int) $it['height'] ?: null,
                'caption' => self::plain((string) ($it['caption'] ?: $it['media_caption'] ?: '')) ?: null, 'description' => (int) $it['decorative'] === 1 ? null : (self::plain((string) $it['alt_text']) ?: null),
                'creditText' => ($lib['credit'] ?? '') ?: null, 'creator' => ($lib['creator'] ?? '') !== '' ? ['@type' => 'Person', 'name' => $lib['creator']] : null,
                'copyrightNotice' => ($lib['copyright'] ?? '') ?: null, 'license' => ($lib['license_url'] ?? '') ?: null,
            ], static fn ($v): bool => $v !== null);
        }
        $cover = $items[0] ?? null;
        return self::base([
            'type' => 'gallery', 'title' => self::plain((string) $g['title']),
            'description' => self::description((string) ($g['description'] ?? ''), count($items) . ' photos: ' . self::plain((string) $g['title']) . ' on ' . self::siteName() . '.'),
            'canonical' => $url, 'webpage_type' => 'ImageGallery',
            'image' => $cover !== null ? self::image('/' . ltrim((string) $cover['url'], '/'), (string) $cover['alt_text']) : null,
            'breadcrumbs' => [['Home', self::origin() . '/'], [self::plain((string) $g['title']), $url]],
            'webpage_extra' => $objects !== [] ? ['associatedMedia' => $objects] : [],
        ]);
    }

    /** Built-in CMS page (about, contact, policies): its own file; the SEO fields come from Admin → Pages. */
    public static function forStatic(string $slug, string $title, string $desc, string $path): array
    {
        $p = Pages::bySlug($slug);
        return $p !== null ? self::forPage($p, false, $path) : self::forPage(['slug' => $slug, 'title' => $title, 'meta_desc' => $desc, 'is_system' => 1], false, $path);
    }

    /**
     * A content page (Admin → Pages): SEO title, description (meta description, else excerpt, else the text),
     * canonical (its own address unless the editor set another), robots, featured or social image, Open Graph
     * texts, author, published and modified times. $preview: not indexed.
     */
    public static function forPage(array $p, bool $preview = false, ?string $path = null): array
    {
        $slug = (string) ($p['slug'] ?? '');
        $type = ['about-us' => 'AboutPage', 'contact-us' => 'ContactPage'][$slug] ?? 'WebPage';
        $own  = self::canonical($path ?? ltrim(Pages::path($p), '/'));
        $canon = ($c = safe_http_url((string) ($p['canonical_url'] ?? ''))) !== '' ? $c : $own;
        $title = (string) ($p['title'] ?? '');
        $desc = (string) (($p['meta_desc'] ?? '') ?: (($p['excerpt'] ?? '') ?: excerpt((string) ($p['body'] ?? ''), 30)));
        $imgSrc = (string) (($p['og_image'] ?? '') ?: ($p['featured_image'] ?? ''));
        $published = !empty($p['published_at']) ? self::iso((string) $p['published_at']) : null;
        $modified = !empty($p['updated_at']) ? self::iso((string) $p['updated_at']) : null;
        $author = !empty($p['author_id']) ? (string) Database::scalar('SELECT name FROM users WHERE id = :id', [':id' => (int) $p['author_id']]) : '';
        return self::base([
            'type' => 'page', 'title' => (string) (($p['seo_title'] ?? '') ?: $title), 'description' => self::description(page_text($desc)),
            'canonical' => $canon, 'self' => $own,
            'robots' => $preview ? self::ROBOTS_PRIVATE : (($p['robots'] ?? '') === 'noindex' ? self::ROBOTS_NOINDEX : self::ROBOTS_INDEX),
            'image' => $imgSrc !== '' ? self::image($imgSrc, (string) ($p['image_alt'] ?? '')) : null,
            'og' => ['title' => (string) ($p['og_title'] ?? ''), 'description' => (string) ($p['og_desc'] ?? '')],
            'author' => $author !== '' ? $author : null,
            'webpage_type' => $type, 'breadcrumbs' => [['Home', self::origin() . '/'], [$title, $own]],
            'webpage_extra' => array_filter(['datePublished' => $published, 'dateModified' => $modified])
                + ($type !== 'WebPage' ? ['about' => ['@id' => self::orgId()]] : []),
        ]);
    }

    public static function forSearch(string $q): array
    {
        return self::base([
            'type' => 'search', 'title' => $q !== '' ? 'Search results for “' . self::trim($q, 60) . '”' : 'Search',
            'description' => self::description('Search the latest news on ' . self::siteName() . '.'),
            'canonical' => self::canonical('search'), 'robots' => self::ROBOTS_NOINDEX, 'webpage_type' => 'SearchResultsPage',
        ]);
    }

    /** @param array{page?:int,pages?:int,path?:string,title?:string,desc?:string,crumb?:list<array{0:string,1:string}>} $o */
    public static function forStories(array $urls, array $o = []): array
    {
        $base = self::canonical((string) ($o['path'] ?? 'web-stories/'));
        $page = (int) ($o['page'] ?? 1);
        $url  = $page > 1 ? $base . '?page=' . $page : $base;
        $rootPage = ($o['path'] ?? 'web-stories/') === 'web-stories/' || ($o['path'] ?? '') === '' || trim((string) ($o['path'] ?? ''), '/') === 'web-stories';
        $idx  = $rootPage && $page <= 1 && WebStories::settings()['index'] && SeoConfig::indexStories();
        $root = self::canonical('web-stories/');
        return self::paginated([
            'type' => 'stories', 'title' => (string) ($o['title'] ?? 'Web Stories'),
            'description' => self::description((string) ($o['desc'] ?? ''), self::siteName() . ' Web Stories: the news in pictures and quick highlights.'),
            'canonical' => $url, 'robots' => $idx ? self::ROBOTS_INDEX : self::ROBOTS_NOINDEX, 'webpage_type' => 'CollectionPage', 'active' => 'web-stories',
            'breadcrumbs' => array_merge([['Home', self::origin() . '/'], ['Web Stories', $root]], (array) ($o['crumb'] ?? [])),
            'graph' => $urls !== [] ? [self::itemList($urls, $url)] : [], 'webpage_extra' => ['mainEntity' => $urls !== [] ? ['@id' => $url . '#itemlist'] : null],
        ], $base, $page, (int) ($o['pages'] ?? 1));
    }

    /**
     * One AMP web story. $s = WebStories::findBySlug() row, $poster = absolute portrait poster URL.
     * The page prints one NewsArticle (with the story's real author) inside the site's shared graph.
     */
    public static function forStory(array $s, string $poster, int $pageCount = 0, bool $preview = false): array
    {
        // Google recommends images in several aspect ratios: the portrait poster first, then square and landscape.
        $images = array_values(array_unique(array_filter([$poster, WebStories::url((string) ($s['poster_square'] ?? '')), WebStories::url((string) ($s['poster_landscape'] ?? ''))])));
        $url  = self::canonical('web-stories/' . rawurlencode((string) $s['slug']));
        $own  = $url;
        $cu   = trim((string) ($s['canonical_url'] ?? ''));
        $canon = $cu !== '' && preg_match('#^https://#i', $cu) && !self::isLocalHost((string) parse_url($cu, PHP_URL_HOST)) ? self::canonical($cu) : $url;
        $desc = self::description((string) ($s['meta_desc'] ?? ''), (string) ($s['sub'] ?? ''), $pageCount > 0 ? (string) $s['title'] : '');
        $img  = self::image($poster, (string) $s['title']);
        $pub  = self::iso((string) ($s['published_at'] ?? ''));
        $mod  = self::iso((string) ($s['modified_at'] ?? '')) ?? $pub;
        if ($pub !== null && $mod !== null && strtotime($mod) < strtotime($pub)) {
            $mod = $pub;
        }
        $graph = [];
        $author = ['@id' => self::orgId()];
        if (!empty($s['author_name'])) {
            $person = self::person(['name' => $s['author_name'], 'username' => $s['author_username'] ?? '', 'avatar' => '', 'designation' => '', 'bio' => '', 'social_twitter' => '', 'social_fb' => '']);
            $graph[] = $person;
            $author = ['@id' => $person['@id']];
        }
        $graph[] = array_filter([
            '@type' => 'NewsArticle', '@id' => $own . '#article', 'headline' => self::trim((string) $s['title'], self::HEADLINE_MAX),
            'description' => $desc, 'url' => $canon, 'mainEntityOfPage' => ['@id' => $own . '#webpage'], 'isPartOf' => ['@id' => $own . '#webpage'],
            'image' => $images !== [] ? $images : null, 'datePublished' => $pub,
            'keywords' => WebStories::tagList((string) ($s['tags'] ?? '')) ?: null, 'dateModified' => $mod, 'author' => [$author], 'publisher' => ['@id' => self::orgId()],
            'articleSection' => (string) ($s['category_name'] ?? '') ?: null, 'inLanguage' => (string) ($s['language'] ?? '') ?: self::inLanguage(), 'isAccessibleForFree' => true,
        ], static fn ($v): bool => $v !== null);
        $robots = $preview ? self::ROBOTS_PRIVATE : (($s['robots'] ?? '') === 'noindex' || !WebStories::settings()['index'] ? self::ROBOTS_NOINDEX : self::ROBOTS_INDEX);
        return self::base([
            'type' => 'story', 'title' => (string) (($s['meta_title'] ?? '') ?: $s['title']), 'description' => $desc, 'canonical' => $canon, 'self' => $own,
            'robots' => $robots, 'image' => $img, 'og_type' => 'article',
            'article' => ['published' => $pub, 'modified' => $mod, 'section' => (string) ($s['category_name'] ?? '') ?: 'Web Stories', 'tags' => [], 'author' => ($au = author_url((string) ($s['author_username'] ?? ''))) !== '' ? self::canonical($au) : ''],
            'author' => (string) ($s['author_name'] ?? '') ?: null,
            'graph' => $graph, 'webpage_extra' => array_filter(['datePublished' => $pub, 'dateModified' => $mod]), 'active' => 'web-stories',
            // no BreadcrumbList: a full-screen story shows no visible breadcrumb, and markup must match what is visible
        ]);
    }

    public static function forError(string $title = 'Page not found'): array
    {
        return self::base(['type' => 'error', 'title' => $title, 'robots' => self::ROBOTS_NOINDEX, 'canonical' => '']);
    }

    /**
     * Page N of an archive: title/description note the page, rel prev/next set, canonical stays
     * self-referencing, and every page beyond the first is noindex, follow (a private value is kept).
     */
    private static function paginated(array $ctx, string $base, int $page, int $pages): array
    {
        if ($page > 1) {
            $ctx['title'] .= ' — Page ' . $page;
            $ctx['description'] = self::trim('Page ' . $page . ': ' . $ctx['description'], self::DESC_MAX);
            if (($ctx['robots'] ?? self::ROBOTS_INDEX) !== self::ROBOTS_PRIVATE) {
                $ctx['robots'] = self::ROBOTS_NOINDEX;
            }
        }
        $ctx['prev'] = $page > 1 ? self::canonical($base . ($page > 2 ? '?page=' . ($page - 1) : '')) : null;
        $ctx['next'] = $page < $pages ? self::canonical($base . '?page=' . ($page + 1)) : null;
        return $ctx;
    }

    /* ======================================================================
       Rendering
       ====================================================================== */

    /**
     * Accepts a context from a for*() builder. Older controllers that still pass the legacy $meta keys
     * (title/description/canonical/robots/og_image/jsonld) are mapped onto the same pipeline.
     */
    public static function normalize(array $meta): array
    {
        if (!isset($meta['type'])) {
            $legacy = $meta['jsonld'] ?? [];
            $meta = self::base([
                'type' => 'page', 'title' => (string) ($meta['title'] ?? self::siteName()), 'description' => self::description((string) ($meta['description'] ?? '')),
                'canonical' => isset($meta['canonical']) ? self::canonical((string) $meta['canonical']) : '',
                'robots' => (string) ($meta['robots'] ?? self::ROBOTS_INDEX),
                'image' => !empty($meta['og_image']) ? self::image((string) $meta['og_image']) : null, 'active' => (string) ($meta['active'] ?? ''),
            ]);
            foreach ((array) $legacy as $block) {          // keep a legacy block, but inside the one graph
                if (is_array($block)) {
                    unset($block['@context']);
                    $meta['graph'][] = $block;
                }
            }
        }
        $meta = self::base($meta);
        // The central resolver has the final word on every page, whatever the builder proposed.
        $meta['robots'] = self::resolveRobots((string) $meta['robots'], (string) ($meta['type'] ?? null));
        return $meta;
    }

    /** Whole SEO block of <head>: title, meta, canonical, Open Graph, X card and one JSON-LD @graph. */
    public static function head(array $meta): string
    {
        $m      = self::normalize($meta);
        $site   = self::siteName();
        $title  = !empty($m['title_raw']) ? self::plain((string) $m['title']) : self::title((string) $m['title']);
        $desc   = self::description((string) $m['description']);
        $canon  = (string) $m['canonical'];
        $self   = (string) ($m['self'] ?? $canon);
        $img    = $m['image'] ?: self::defaultImage();
        $robots = (string) $m['robots'];
        if (self::isLocalHost() === false && self::isLocalHost((string) parse_url($canon, PHP_URL_HOST))) {
            $canon = '';                                   // never publish a development canonical
        }

        $h = [];
        $h[] = '<title>' . e($title) . '</title>';
        $h[] = '<meta name="description" content="' . e($desc) . '">';
        $h[] = '<meta name="robots" content="' . e($robots) . '">';
        if (!empty($m['author'])) {
            $h[] = '<meta name="author" content="' . e((string) $m['author']) . '">';
        }
        if ($canon !== '') {
            $h[] = '<link rel="canonical" href="' . e($canon) . '">';
        }
        if (!empty($m['prev'])) { $h[] = '<link rel="prev" href="' . e((string) $m['prev']) . '">'; }
        if (!empty($m['next'])) { $h[] = '<link rel="next" href="' . e((string) $m['next']) . '">'; }

        // Open Graph
        $ogTitle = self::plain((string) (($m['og']['title'] ?? '') ?: ($m['type'] === 'home' ? $title : (string) $m['title'])));
        $ogDesc  = self::description((string) ($m['og']['description'] ?? ''), $desc);
        $h[] = '<meta property="og:type" content="' . e((string) $m['og_type']) . '">';
        $h[] = '<meta property="og:site_name" content="' . e($site) . '">';
        $h[] = '<meta property="og:locale" content="' . e(self::locale()) . '">';
        $h[] = '<meta property="og:title" content="' . e($ogTitle) . '">';
        $h[] = '<meta property="og:description" content="' . e($ogDesc) . '">';
        if ($canon !== '') {
            $h[] = '<meta property="og:url" content="' . e($canon) . '">';
        }
        $h = array_merge($h, self::ogImage($img, 'og:image'));
        if (is_array($m['article'])) {
            $art = $m['article'];
            if (!empty($art['published'])) { $h[] = '<meta property="article:published_time" content="' . e($art['published']) . '">'; }
            if (!empty($art['modified']))  {
                $h[] = '<meta property="article:modified_time" content="' . e($art['modified']) . '">';
                $h[] = '<meta property="og:updated_time" content="' . e($art['modified']) . '">';
            }
            foreach ((array) ($art['author'] ?? []) as $au) {      // one per credited author
                if ($au !== '') { $h[] = '<meta property="article:author" content="' . e((string) $au) . '">'; }
            }
            if (!empty($art['section']))   { $h[] = '<meta property="article:section" content="' . e($art['section']) . '">'; }
            foreach (array_slice((array) ($art['tags'] ?? []), 0, 10) as $t) {
                $h[] = '<meta property="article:tag" content="' . e((string) $t) . '">';
            }
        }

        // X / Twitter (falls back to the Open Graph values, so both always agree)
        $tw    = (array) $m['twitter'];
        $twImg = $tw['image'] ?? $img;
        $h[] = '<meta name="twitter:card" content="' . (!empty($twImg['url']) && (int) ($twImg['width'] ?? 1200) >= 300 ? 'summary_large_image' : 'summary') . '">';
        $h[] = '<meta name="twitter:title" content="' . e(self::plain((string) (($tw['title'] ?? '') ?: $ogTitle))) . '">';
        $h[] = '<meta name="twitter:description" content="' . e(self::description((string) ($tw['description'] ?? ''), $ogDesc)) . '">';
        if (!empty($twImg['url'])) {
            $h[] = '<meta name="twitter:image" content="' . e((string) $twImg['url']) . '">';
            $h[] = '<meta name="twitter:image:alt" content="' . e((string) (($twImg['alt'] ?? '') ?: $ogTitle)) . '">';
        }
        if (($site_h = self::xHandle((string) setting('social_x', ''))) !== '') {
            $h[] = '<meta name="twitter:site" content="' . e($site_h) . '">';
        }
        if (($cr = self::xHandle((string) ($tw['creator'] ?? ''))) !== '') {
            $h[] = '<meta name="twitter:creator" content="' . e($cr) . '">';
        }

        // JSON-LD: one connected graph, page entities first referenced by @id
        $h[] = '<script type="application/ld+json">' . json_encode(self::graph($m, $title, $desc, $canon !== '' ? $self : ''),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) . '</script>';
        return implode("\n", $h) . "\n";
    }

    /** The page's schema.org graph (Organization, WebSite, WebPage, BreadcrumbList + page entities), de-duplicated by @id. */
    public static function graph(array $m, string $title, string $desc, string $url): array
    {
        $nodes = [self::organization(), self::website()];
        if ($url !== '' && $m['type'] !== 'error') {
            $page = [
                '@type' => $m['webpage_type'], '@id' => $url . '#webpage', 'url' => $url, 'name' => $title, 'description' => $desc,
                'isPartOf' => ['@id' => self::websiteId()], 'publisher' => ['@id' => self::orgId()], 'inLanguage' => self::inLanguage(),
            ];
            if (!empty($m['breadcrumbs'])) {
                $page['breadcrumb'] = ['@id' => $url . '#breadcrumb'];
            }
            if (!empty($m['primary_image'])) {
                $page['primaryImageOfPage'] = ['@id' => $m['primary_image']];
            }
            foreach ((array) ($m['webpage_extra'] ?? []) as $k => $v) {
                if ($v !== null) { $page[$k] = $v; }
            }
            $nodes[] = $page;
            if (!empty($m['breadcrumbs'])) {
                $nodes[] = self::breadcrumbs($m['breadcrumbs'], $url);
            }
        }
        foreach ((array) $m['graph'] as $n) {
            $nodes[] = $n;
        }
        $seen = [];
        $out  = [];
        foreach ($nodes as $n) {
            $id = $n['@id'] ?? null;
            if ($id !== null && isset($seen[$id])) {
                continue;                                  // same entity twice → keep the first
            }
            if ($id !== null) { $seen[$id] = true; }
            $out[] = $n;
        }
        return ['@context' => 'https://schema.org', '@graph' => $out];
    }

    /** og:image + secure_url/type/width/height/alt lines. */
    private static function ogImage(?array $img, string $prop): array
    {
        if (empty($img['url'])) {
            return [];
        }
        $l = ['<meta property="' . $prop . '" content="' . e((string) $img['url']) . '">'];
        if (str_starts_with((string) $img['url'], 'https://')) {
            $l[] = '<meta property="' . $prop . ':secure_url" content="' . e((string) $img['url']) . '">';
        }
        if (!empty($img['type']))   { $l[] = '<meta property="' . $prop . ':type" content="' . e((string) $img['type']) . '">'; }
        if (!empty($img['width']))  { $l[] = '<meta property="' . $prop . ':width" content="' . (int) $img['width'] . '">'; }
        if (!empty($img['height'])) { $l[] = '<meta property="' . $prop . ':height" content="' . (int) $img['height'] . '">'; }
        if (!empty($img['alt']))    { $l[] = '<meta property="' . $prop . ':alt" content="' . e((string) $img['alt']) . '">'; }
        return $l;
    }

    /** "@handle" from an X/Twitter profile URL or handle, or ''. */
    public static function xHandle(string $v): string
    {
        $v = trim($v);
        if ($v === '' || $v === '#') {
            return '';
        }
        if (preg_match('#(?:twitter\.com|x\.com)/@?([A-Za-z0-9_]{1,15})(?:[/?]|$)#i', $v, $m) || preg_match('/^@?([A-Za-z0-9_]{1,15})$/', $v, $m)) {
            return in_array(strtolower($m[1]), ['intent', 'share', 'home', 'i'], true) ? '' : '@' . $m[1];
        }
        return '';
    }
}
