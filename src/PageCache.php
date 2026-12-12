<?php

declare(strict_types=1);

namespace App;

/**
 * Cache of whole public pages, in files (storage/cache/pages). Works without any extension, Redis or Memcached.
 *
 * Why it exists. Hostinger allows 20 NEW database connections per second for the whole plan, and every PHP request
 * that renders a page opens one. A search-engine crawler or a social-media link preview can send dozens of requests a
 * second, and the pages they ask for are the same for everybody. A page that is answered from this cache needs no
 * database connection at all: includes/bootstrap.php asks for it before the database is configured. A burst of
 * readers then costs one connection per page per few minutes instead of one per request.
 *
 * What is cached: GET and HEAD requests for the pages in RULES, answered 200 with HTML or XML, for a visitor who is
 * not signed in and has nothing personal in the session (no flash message, no preview, no like on this story). The
 * cache key is the path and the query (only ?page= is allowed): never the cookie, the host or a header of the visitor.
 *
 * Per-visitor values. The only per-visitor value in these pages is the CSRF token in forms and the meta tag. While a
 * page is rendered, csrf_token() returns a placeholder; the visitor gets the page with their own token put in its place
 * (a new session is started when needed), and the file keeps the placeholder. No token ever reaches another visitor.
 *
 * Freshness. Each file has a time to live (RULES), and every content change moves the "generation" (flush()), which
 * makes every file stale at once without deleting anything: Cache::forgetHome() does it for story changes, Settings and
 * the database layer for categories, tags, pages, menus, advertisements and the other content tables (Database::PAGE_TABLES),
 * Comments::syncCount() drops just the one story. An expired or old-generation file is rebuilt by ONE request (a marker
 * file); the others are given the previous copy for up to `cache.page_stale_seconds` (default 60) meanwhile.
 *
 * Selective invalidation. A page also lists the "scopes" it depends on (depend(): "article:12", "tag:7", "category:3",
 * "author:5", "home", "content", "missing:tag"). invalidate() records the time a scope changed in a tiny file
 * (pages/inv/<scope>); a page whose render started before that moment is stale, every other page stays. A story edit
 * therefore drops that story, its category, author and tag pages and the home page, not the whole site. A page that
 * declares nothing depends on "content" (any change to a visible story). Settings, menus, categories, pages and every
 * write this class is not told about still use flush(), which stays the safe default.
 *
 * Negative entries. A 404 is stored too, for a page that declared a "missing:*" scope (an unknown tag, category, story
 * or author), for at most 120 s, under the same key rules. Robots and scanners that ask for thousands of addresses that
 * do not exist no longer cost a connection each time. The status stays 404.
 *
 * When the database refuses connections, serveStale() answers with the last copy of the page, whatever its age
 * (up to `cache.page_emergency_seconds`, default 6 hours): readers see the page, not a 503.
 *
 * Safety. Keys are SHA-1 hashes (no path traversal); files are named *.page, are never executed, are written to a
 * temporary file and renamed (a reader never sees half a page), carry a checksum (a damaged file is a miss and is
 * removed), and live in storage/cache which the web server denies. A directory that cannot be written turns the cache
 * off for that request: pages are simply rendered. Nothing here throws into a request.
 *
 * Settings (config/config.php, array `cache`): pages (true), page_ttl (null: per page type), page_stale_seconds (60),
 * page_emergency_seconds (21600), page_max_mb (256: oldest pages are removed above it).
 *
 * Standalone: loaded by includes/bootstrap.php before the autoloader, the helpers' session and the database.
 */
final class PageCache
{
    /** csrf_token() returns this while a page is being captured; the real token replaces it in what the visitor receives. */
    public const PLACEHOLDER = 'RIDHU-CSRF-PLACEHOLDER-0f3a9c1e7b';

    /** path pattern => [time to live in seconds, needs the session (for the token)] */
    private const RULES = [
        '#^/$#'                                            => [60, true],
        '#^/article/[A-Za-z0-9][A-Za-z0-9_-]*$#'           => [300, true],
        '#^/live/[A-Za-z0-9][A-Za-z0-9_-]*$#'              => [20, true],
        '#^/live/$#'                                       => [30, true],
        '#^/category/[A-Za-z0-9][A-Za-z0-9_-]*$#'          => [120, true],
        '#^/tag/[A-Za-z0-9][A-Za-z0-9_-]*$#'               => [120, true],
        '#^/(article|category|tag)/$#'                     => [300, true],
        '#^/author/$#'                                     => [300, true],
        '#^/author/[A-Za-z0-9][A-Za-z0-9_.-]*/?$#'         => [180, true],
        '#^/web-stories/([A-Za-z0-9][A-Za-z0-9_-]*/?)?$#'  => [300, true],
        '#^/web-stories/(category|tag)/[A-Za-z0-9][A-Za-z0-9_-]*/?$#' => [300, true],
        '#^/page/[A-Za-z0-9][A-Za-z0-9_-]*$#'              => [600, true],
        '#^/gallery/[A-Za-z0-9][A-Za-z0-9_-]*$#'           => [600, true],
        '#^/(about-us|privacy-policy|terms-of-use|cookie-policy|disclaimer|advertise)\.php$#' => [900, true],
        '#^/robots\.txt$#'                                 => [300, false],
        '#^/sitemap/?$#'                                   => [300, false, ['file' => '/^[a-z0-9-]{1,60}\.xml$/', 'page' => '/^[1-9][0-9]{0,3}$/']],
        '#^/sitemap\.xsl$#'                                => [3600, false],
        '#^/manifest\.php$#'                               => [3600, false],
        '#^/(feed|rss)(/rss)?(\.xml)?/?$#'                 => [120, false],
        '#^/(feed/)?atom\.xml$#'                           => [120, false],
        '#^/feed(/feed)?\.json$#'                          => [120, false],
        '#^/feed/(category|author|tag)/[A-Za-z0-9][A-Za-z0-9_.-]*\.(xml|atom|json)$#' => [120, false],
        '#^/feed/breaking\.(xml|atom|json)$#'              => [60, false],
        '#^/feed/web-stories(?:/[A-Za-z0-9][A-Za-z0-9_-]*)?\.(xml|atom|json)$#' => [120, false],
        '#^/ads\.txt$#'                                    => [600, false],
        '#^/favicon\.ico$#'                                => [3600, false],
        // live-blog refresh: every open live page asks every 30 s; readers converge on the same revision, so one answer
        // serves them all. A new or edited update moves the generation (live_updates is a content table), so it shows at once.
        '#^/live-feed\.php$#'                              => [10, false, ['id' => '/^[1-9][0-9]{0,9}$/', 'rev' => '/^[0-9]{1,10}$/', 'order' => '/^(newest|oldest)$/', 'offset' => '/^[0-9]{1,6}$/']],
        // Addresses under these folders that no route above or in .htaccess serves (a dot, a space or Hindi letters in the name, an
        // old WordPress address): they answer 404 through 404.php, which declares "missing:url". Only that 404 is stored, so a
        // crawler that keeps asking for them does not open a connection each time. Must stay last.
        '#^/(tag|category|article|author|live|page|gallery|web-stories)/.+$#' => [120, true],
    ];

    /** Query parameters a page may have and still be cached (unless a rule lists its own). */
    private const PAGE_QUERY = ['page' => '/^[1-9][0-9]{0,3}$/'];

    /**
     * Campaign and click identifiers that links from social networks, newsletters and ads append (?fbclid=…, ?utm_source=…).
     * They never change what the server renders, but every value is different, so with them every visitor of a shared
     * link was a cache miss and a database connection. They are removed from the request before the page is rendered
     * (the browser keeps them in its address bar, so analytics in the page still sees them), and the page is cached
     * under its clean address.
     */
    private const TRACKING = '/^(utm_[a-z0-9_]+|fbclid|gclid|gbraid|wbraid|dclid|msclkid|mc_cid|mc_eid|igshid|_ga|_gl|ref_src|twclid|ttclid|li_fat_id)$/i';

    /** @var array{key:string,ttl:int,session:bool,path:string}|null the request being served or captured */
    private static ?array $req = null;
    private static bool $capturing = false;
    private static string $token = '';
    private static ?array $cfg = null;
    /** @var list<string> scopes the page being rendered depends on */
    private static array $deps = [];
    /** Generation when the page being captured started rendering: a change during the render must leave the copy stale. */
    private static ?int $renderGen = null;
    /** Longest a stored 404 is trusted (seconds). */
    private const NEGATIVE_TTL = 120;
    /** A 404 page larger than this is not stored (a flood of made-up addresses must not fill the disk). */
    private const NEGATIVE_MAX_BYTES = 65536;
    public static string $state = '-';
    /** Tests only: let match() work on the command line. */
    public static bool $cli = false;

    // ------------------------------------------------------------------ the request

    /** Whether this request may be answered from or stored in the cache. @return array{key:string,ttl:int,session:bool,path:string}|null */
    public static function match(): ?array
    {
        if ((PHP_SAPI === 'cli' && !self::$cli) || !self::cfg()['pages'] || !in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
            return null;
        }
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = (string) parse_url($uri, PHP_URL_PATH);
        $query = (string) parse_url($uri, PHP_URL_QUERY);
        if ($path === '' || strlen($uri) > 300) {
            return null;
        }
        $q = [];
        if ($query !== '') {
            parse_str($query, $q);
        }
        $tracking = [];
        foreach ($q as $k => $v) {
            if (preg_match(self::TRACKING, (string) $k) === 1) {
                $tracking[] = $k;
                unset($q[$k]);
            }
        }
        foreach (self::RULES as $re => $rule) {
            if (preg_match($re, $path) !== 1) {
                continue;
            }
            [$ttl, $session] = $rule;
            $allowed = $rule[2] ?? self::PAGE_QUERY;
            foreach ($q as $k => $v) {
                if (!isset($allowed[$k]) || !is_string($v) || preg_match($allowed[$k], $v) !== 1) {
                    return null;                          // any other parameter (search, preview, sort …): not cached
                }
            }
            $host = self::host();
            if ($host === null) {
                return null;
            }
            if ($tracking !== []) {
                self::stripTracking($tracking, $q, $path);
            }
            ksort($q);
            $ttl = self::cfg()['page_ttl'] ?? $ttl;
            // path and query first (so one story can be dropped for every host), then the host and scheme the page was asked
            // for: an address the site would redirect (another host, http instead of https) renders, redirects, and is never stored
            return ['key' => sha1($path . '|' . http_build_query($q)) . '-' . substr(sha1($host . '|' . (self::https() ? 's' : 'p')), 0, 8),
                'ttl' => (int) $ttl, 'session' => $session, 'path' => $path];
        }
        return null;
    }

    /** Render the page as if it had been asked for without the tracking parameters. @param list<string> $names */
    private static function stripTracking(array $names, array $clean, string $path): void
    {
        foreach ($names as $n) {
            unset($_GET[$n], $_REQUEST[$n]);
        }
        $qs = http_build_query($clean);
        $_SERVER['QUERY_STRING'] = $qs;
        $_SERVER['REQUEST_URI'] = $path . ($qs !== '' ? '?' . $qs : '');
    }

    private static function https(): bool
    {
        return function_exists('is_https_request') ? is_https_request() : (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    }

    /**
     * The Host header is chosen by the client, so it cannot name a cache entry freely (a flood of made-up host names would
     * fill the disk). Only the site's own host is accepted: app.base_url when it is configured, else the first host that was
     * ever served (kept in pages/host), each with and without "www.".
     */
    private static function host(): ?string
    {
        $h = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
        $h = preg_replace('/:\d+$/', '', $h) ?? '';
        if ($h === '' || !preg_match('/^[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?$/', $h)) {
            return null;
        }
        $bare = preg_replace('/^www\./', '', $h) ?? $h;
        if (in_array($h, ['localhost', '127.0.0.1'], true)) {
            return $h;                                    // development and test copies: a fixed, tiny set of names
        }
        $base = (string) ($GLOBALS['app_config']['app']['base_url'] ?? '');
        $own = $base !== '' ? strtolower((string) parse_url($base, PHP_URL_HOST)) : '';
        if ($own === '') {
            $f = self::dir() . '/host';
            $own = is_file($f) ? trim((string) @file_get_contents($f)) : '';
            if ($own === '') {
                if (!is_dir(self::dir())) {
                    @mkdir(self::dir(), 0750, true);
                }
                @file_put_contents($f, $bare, LOCK_EX);
                $own = $bare;
            }
        }
        return $bare === preg_replace('/^www\./', '', $own) ? $bare : null;
    }

    /**
     * Called by bootstrap before the database is configured. Answers from the cache and ends the request, or (a miss)
     * arranges for the page that is about to be rendered to be stored, and returns.
     */
    public static function serve(): void
    {
        try {
            $req = self::match();
            if ($req === null) {
                return;
            }
            if (is_file(dirname(__DIR__) . '/storage/backups/lock.json')) {
                self::$state = 'maintenance';
                return;                                   // a restore or an update holds the site: bootstrap decides (503 or recovery)
            }
            self::$req = $req;
            self::$deps = [];
            if (!self::visitorIsNeutral($req)) {
                self::$req = null;
                self::$state = 'bypass';
                if (!headers_sent()) {
                    header('X-Ridhu-Cache: BYPASS');      // a cacheable address, deliberately rendered for this visitor alone
                }
                return;
            }
            $page = self::read($req['key']);
            $gen = self::generation();
            self::$renderGen = $gen;
            if ($page !== null) {
                // valid: no content change since it was rendered (neither a site-wide one nor one of its own scopes)
                $valid = $page['gen'] === $gen && self::scopesUntouched($page['deps'], $page['built']);
                $fresh = $valid && $page['exp'] > time();
                if ($fresh) {
                    self::send($page, $req, 'HIT');
                }
                // Only a copy that merely EXPIRED may be given out while another request rebuilds it (labelled STALE). A copy
                // from before a content change is never served: the page may have been deleted, moved or edited.
                if ($valid && !self::claimRebuild($req['key']) && $page['stored'] > time() - self::cfg()['page_stale_seconds'] - $req['ttl']) {
                    self::send($page, $req, 'STALE');
                }
            }
            self::$state = 'miss';
            self::privateWithoutSession($req);
            DbStats::$cache = 'miss';
            self::$capturing = true;
            ob_start([self::class, 'capture']);
        } catch (\Throwable) {
            self::$capturing = false;
        }
    }

    /** True for a visitor whose page is the same as everybody's: nobody signed in, no flash message, no preview, no like on this story. */
    private static function visitorIsNeutral(array $req): bool
    {
        if (!$req['session']) {
            return true;
        }
        if (function_exists('ridhu_boot_session')) {
            ridhu_boot_session();
        }
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return true;                                  // a robot: no session, nothing personal
        }
        foreach (['auth_user_id', '_nl_flash', '_comment_flash', '_preview', '_page_preview', '_admin_flash', '_contact_flash'] as $k) {
            if (!empty($_SESSION[$k])) {
                return false;
            }
        }
        if (!empty($_SESSION['liked'])) {
            return false;                                 // like buttons show this reader's likes
        }
        // a guest who commented has a cookie that makes the comment list personal (their own waiting comments, edit buttons)
        return !(isset($_COOKIE['btn_cid']) && (str_starts_with($req['path'], '/article/') || str_starts_with($req['path'], '/live/')));
    }

    /** @return array{gen:int,exp:int,stored:int,status:int,headers:list<string>,article:int,deps:list<string>,built:int,body:string}|null */
    private static function read(string $key): ?array
    {
        $f = self::file($key);
        $raw = is_file($f) ? @file_get_contents($f) : false;
        if ($raw === false || $raw === '') {
            return null;
        }
        $nl = strpos($raw, "\n");
        $meta = $nl === false ? null : json_decode(substr($raw, 0, $nl), true);
        $body = $nl === false ? '' : substr($raw, $nl + 1);
        if (!is_array($meta) || !isset($meta['crc'], $meta['len'], $meta['exp'], $meta['gen']) || strlen($body) !== (int) $meta['len'] || crc32($body) !== (int) $meta['crc']) {
            @unlink($f);                                  // damaged or cut off: a miss, and gone
            return null;
        }
        return ['gen' => (int) $meta['gen'], 'exp' => (int) $meta['exp'], 'stored' => (int) ($meta['stored'] ?? 0), 'status' => (int) ($meta['status'] ?? 200),
            'headers' => array_values(array_filter((array) ($meta['headers'] ?? []), 'is_string')), 'article' => (int) ($meta['article'] ?? 0),
            'deps' => array_values(array_filter((array) ($meta['deps'] ?? []), 'is_string')), 'built' => (int) ($meta['built'] ?? 0), 'body' => $body];
    }

    /** Send a stored page and end the request. */
    private static function send(array $page, array $req, string $label): never
    {
        if ($req['session'] && function_exists('ridhu_boot_session')) {
            ridhu_boot_session();
        }
        $token = '';
        if (str_contains($page['body'], self::PLACEHOLDER)) {
            if (session_status() === PHP_SESSION_ACTIVE) {
                if (empty($_SESSION['_csrf'])) {
                    $_SESSION['_csrf'] = bin2hex(random_bytes(32));
                }
                $token = (string) $_SESSION['_csrf'];
            } else {
                $token = bin2hex(random_bytes(32));       // a robot never submits the form
            }
        }
        if (!headers_sent()) {
            http_response_code($page['status']);
            foreach ($page['headers'] as $h) {
                header($h, true);
            }
            header('X-Request-Id: ' . AppErrors::requestId());
            header('X-Ridhu-Cache: ' . $label);
            self::privateWithoutSession($req);
        }
        if ($page['article'] > 0) {
            self::countView($page['article']);            // a reader, whether the copy is fresh or the previous one
        }
        DbStats::$outcome = $label === 'HIT' ? 'hit' : 'stale';
        DbStats::$cache = $label === 'HIT' ? 'hit' : 'stale';
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
            echo $token === '' ? $page['body'] : str_replace(self::PLACEHOLDER, $token, $page['body']);
        }
        exit;
    }

    /**
     * An HTML page carries a per-visitor form token. With a session, PHP marks it "no-store"; without one (robots,
     * monitors) PHP sent no Cache-Control at all, which let a shared cache (a CDN rule, a proxy) store a copy and hand
     * it to readers whose session the token does not match. Browsers may keep it but must ask again before reuse.
     */
    private static function privateWithoutSession(array $req): void
    {
        if ($req['session'] && session_status() !== PHP_SESSION_ACTIVE && !headers_sent()) {
            header('Cache-Control: private, no-cache');
        }
    }

    /** A story read from the cache is still a reading: counted in a file, added to the database by cron (ViewBuffer). */
    private static function countView(int $articleId): void
    {
        if (function_exists('is_crawler_request') ? is_crawler_request() : false) {
            return;
        }
        $seen = (array) ($_SESSION['_viewed'] ?? []);
        if (session_status() === PHP_SESSION_ACTIVE && !in_array($articleId, $seen, true)) {
            $seen[] = $articleId;
            $_SESSION['_viewed'] = array_slice($seen, -200);
            ViewBuffer::add($articleId);
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['_cmt_t'] ??= time();               // the comment form's "shown at" time (anti-spam), set when the form was rendered
        }
    }

    /**
     * The database refused the connection: answer with the last copy of this page (any age within the emergency window)
     * instead of a 503. Ends the request when there is one.
     */
    public static function serveStale(): void
    {
        try {
            $req = self::$req ?? self::match();
            if ($req === null || is_file(dirname(__DIR__) . '/storage/backups/lock.json') || !self::visitorIsNeutral($req)) {
                return;
            }
            $page = self::read($req['key']);
            if ($page !== null && $page['stored'] > time() - (int) self::cfg()['page_emergency_seconds']) {
                while (ob_get_level() > 0) {
                    ob_end_clean();
                }
                self::send($page, $req, 'STALE');
            }
        } catch (\Throwable) {
        }
    }

    // ------------------------------------------------------------------ capture

    /** True while the page being rendered is stored afterwards. */
    public static function capturing(): bool
    {
        return self::$capturing;
    }

    /** The visitor's token for the page being captured: the placeholder goes into the page, the real value is remembered. */
    public static function token(string $real): string
    {
        self::$token = $real;
        return self::PLACEHOLDER;
    }

    /** Mark the page being rendered as the page of a story (views are counted when it is served from the cache). */
    public static function story(int $articleId): void
    {
        $GLOBALS['__pagecache_article'] = $articleId;
        self::depend('article:' . $articleId);
    }

    /**
     * Declare what the page being rendered shows, so that only a change to one of these scopes drops it (invalidate()).
     * Scope names are lower-case letters, digits, ":", "_" and "-". Without any call the page depends on "content".
     */
    public static function depend(string ...$scopes): void
    {
        foreach ($scopes as $scope) {
            if (self::scopeFile($scope) !== null && !in_array($scope, self::$deps, true)) {
                self::$deps[] = $scope;
            }
        }
    }

    private static string $acc = '';

    /**
     * ob_start callback: store the finished page when it qualifies, and hand the visitor their copy. Only a page that ran
     * to its end is stored: a buffer that is discarded (ob_end_clean after an error, a redirect, a 503) is never kept, and
     * a page flushed in several parts is put together first.
     */
    public static function capture(string $buffer, int $phase = PHP_OUTPUT_HANDLER_FINAL): string
    {
        $out = self::$token !== '' ? str_replace(self::PLACEHOLDER, self::$token, $buffer) : $buffer;
        try {
            if (!self::$capturing || self::$req === null) {
                return $out;
            }
            if ($phase & PHP_OUTPUT_HANDLER_CLEAN) {
                self::$acc = '';
                if ($phase & PHP_OUTPUT_HANDLER_FINAL) {
                    self::$capturing = false;              // the buffer was thrown away at the end of the request
                }
                return $out;
            }
            self::$acc .= $buffer;
            if (!($phase & PHP_OUTPUT_HANDLER_FINAL)) {
                return $out;                               // part of a page that is flushed in pieces
            }
            $buffer = self::$acc;
            self::$acc = '';
            $fatal = error_get_last();
            if ($fatal !== null && in_array($fatal['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
                self::$capturing = false;
                return $out;
            }
            self::$capturing = false;
            $status = (int) http_response_code();
            $headers = headers_list();
            $type = '';
            $keep = [];
            $skip = ['set-cookie', 'date', 'content-length', 'x-request-id', 'x-ridhu-cache', 'location', 'connection', 'expires', 'pragma', 'transfer-encoding', 'last-modified', 'etag'];
            if (self::$req['session']) {
                $skip[] = 'cache-control';                // HTML pages carry the session's "no-store"; an answer without a session keeps its own (feeds, robots.txt, the live refresh)
            }
            foreach ($headers as $h) {
                $name = strtolower(trim((string) strstr($h, ':', true)));
                if ($name === 'content-type') {
                    $type = strtolower($h);
                }
                if ($name === 'x-ridhu-nocache') {
                    return $out;                          // a page that says it must not be cached
                }
                if (!in_array($name, $skip, true)) {
                    $keep[] = $h;
                }
            }
            if ($type === '') {
                $type = 'content-type: ' . strtolower((string) ini_get('default_mimetype'));   // pages that never call header('Content-Type') get PHP's default (text/html)
                $keep[] = 'Content-Type: ' . ((string) ini_get('default_mimetype') ?: 'text/html') . '; charset=' . ((string) ini_get('default_charset') ?: 'UTF-8');
            }
            // HTML pages: only 200. Answers without a session (feeds, robots.txt, ads.txt, the live refresh): a 404 as well,
            // so a missing ads.txt or feed is not a database connection for every crawler that asks (it is dropped with the
            // rest of the cache when content changes).
            $negative = $status === 404 && (!self::$req['session'] || self::$deps !== []);   // a 404 of a page that named what it was looking for
            $ok = ($status === 200 || ($negative && strlen($buffer) <= self::NEGATIVE_MAX_BYTES)) && strlen($buffer) > 10 && (str_contains($type, 'text/html') || str_contains($type, 'xml') || str_contains($type, 'text/plain') || str_contains($type, 'json') || str_contains($type, 'image/'))
                && !self::sessionIsPersonal();
            if ($ok) {
                $article = (int) ($GLOBALS['__pagecache_article'] ?? 0);
                self::write(self::$req['key'], $buffer, $keep, $status, $status === 404 ? min(self::$req['ttl'], self::NEGATIVE_TTL) : self::$req['ttl'], $article,
                    self::$deps !== [] ? self::$deps : ['content'], (int) round(self::startedAt() * 1000000));
                if (!headers_sent()) {
                    header('X-Ridhu-Cache: MISS');
                }
            } else {
                @unlink(self::file(self::$req['key']) . '.rebuild');   // the address now redirects or is gone: nobody is rebuilding it
                if (self::sessionIsPersonal() && !headers_sent()) {
                    header('X-Ridhu-Cache: BYPASS');      // the visitor signed in or opened a preview while the page rendered
                }
            }
        } catch (\Throwable) {
            // a page that cannot be stored is still delivered
        }
        return $out;
    }

    /** The page was rendered for a visitor with personal state: never store it. */
    private static function sessionIsPersonal(): bool
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return false;
        }
        foreach (['auth_user_id', '_preview', '_page_preview'] as $k) {
            if (!empty($_SESSION[$k])) {
                return true;
            }
        }
        return false;
    }

    /** @param list<string> $deps scopes the page depends on (invalidate()); $built: microseconds when its rendering started */
    private static function write(string $key, string $body, array $headers, int $status, int $ttl, int $article, array $deps = [], int $built = 0): void
    {
        $f = self::file($key);
        $dir = dirname($f);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            return;
        }
        $meta = json_encode(['gen' => self::$renderGen ?? self::generation(), 'exp' => time() + max(1, $ttl), 'stored' => time(), 'status' => $status, 'headers' => $headers,
            'article' => $article, 'deps' => $deps, 'built' => $built, 'len' => strlen($body), 'crc' => crc32($body)], JSON_UNESCAPED_SLASHES);
        $tmp = $dir . '/.tmp-' . bin2hex(random_bytes(6));
        if (@file_put_contents($tmp, $meta . "\n" . $body, LOCK_EX) === false) {
            @unlink($tmp);
            return;
        }
        @chmod($tmp, 0640);
        if (!@rename($tmp, $f)) {
            @unlink($tmp);
        }
        @unlink($f . '.rebuild');
    }

    /** One request at a time rebuilds an expired page: true when this request won (the marker is a file younger than 30 s). */
    private static function claimRebuild(string $key): bool
    {
        $m = self::file($key) . '.rebuild';
        $age = is_file($m) ? time() - (int) @filemtime($m) : 999;
        if ($age < 30) {
            return false;
        }
        @mkdir(dirname($m), 0750, true);
        @touch($m);
        return true;
    }

    // ------------------------------------------------------------------ invalidation and upkeep

    /** Every cached page becomes stale (and is rebuilt on its next request). One small write; nothing is deleted. */
    public static function flush(string $cause = 'unspecified'): void
    {
        try {
            self::logFlush($cause);
            $dir = self::dir();
            if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
                return;
            }
            // Read and move it under one lock (generation.lock): two flushes at once must give two steps, or a page rendered
            // between them could carry the generation of the second change without its content. The new value is renamed
            // into place, so a reader (generation(), unlocked) never sees an empty or half-written file.
            $h = @fopen($dir . '/generation.lock', 'c');
            if ($h === false || !flock($h, LOCK_EX)) {
                $h === false || fclose($h);
                return;
            }
            try {
                $tmp = $dir . '/.tmp-gen-' . bin2hex(random_bytes(6));
                if (@file_put_contents($tmp, (string) (self::generation() + 1)) === false || !@rename($tmp, $dir . '/generation')) {
                    @unlink($tmp);
                }
            } finally {
                flock($h, LOCK_UN);
                fclose($h);
            }
        } catch (\Throwable) {
        }
    }

    /**
     * Drop only the pages that depend on these scopes (see depend()). One tiny file per scope holds the moment of the change;
     * nothing is deleted and no other page is touched. Written atomically. Never throws into the request.
     * @param list<string> $scopes e.g. ['article:12', 'home', 'tag:7']
     */
    public static function invalidate(array $scopes, string $cause = 'unspecified'): void
    {
        try {
            $dir = self::dir() . '/inv';
            if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
                self::flush($cause);                      // cannot record a scoped change: fall back to dropping everything
                return;
            }
            $now = (string) (int) round(microtime(true) * 1000000);
            $names = [];
            foreach (array_unique($scopes) as $scope) {
                $f = self::scopeFile((string) $scope);
                if ($f === null) {
                    continue;
                }
                $tmp = $dir . '/.tmp-' . bin2hex(random_bytes(6));
                if (@file_put_contents($tmp, $now, LOCK_EX) === false || !@rename($tmp, $f)) {
                    @unlink($tmp);
                    self::flush($cause);                  // a scope that cannot be recorded must not leave a stale page behind
                    return;
                }
                $names[] = (string) $scope;
            }
            if ($names !== []) {
                self::logFlush('scoped:' . $cause);
            }
        } catch (\Throwable) {
        }
    }

    /** The file holding the last change of a scope, or null for a name that is not a valid scope. */
    private static function scopeFile(string $scope): ?string
    {
        return preg_match('/^[a-z0-9_:-]{1,64}$/', $scope) === 1 ? self::dir() . '/inv/' . str_replace(':', '-', $scope) : null;
    }

    /** True when none of the scopes changed after the page's rendering started. A page without scopes only follows flush(). */
    private static function scopesUntouched(array $scopes, int $builtMicro): bool
    {
        foreach ($scopes as $scope) {
            $f = self::scopeFile((string) $scope);
            $changed = $f !== null && is_file($f) ? (int) @file_get_contents($f) : 0;
            if ($changed >= $builtMicro && $changed > 0) {
                return false;
            }
        }
        return true;
    }

    private static function startedAt(): float
    {
        return (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true));
    }

    /**
     * Why the cache was emptied, one line per event (storage/logs/pagecache-flush.log, cut at 64 KB). If pages are
     * flushed every few seconds, the hit ratio collapses and every reader opens a connection again: this log shows
     * which write did it (table name, never values).
     */
    private static function logFlush(string $cause): void
    {
        $f = dirname(__DIR__) . '/storage/logs/pagecache-flush.log';
        if (is_file($f) && (int) @filesize($f) > 65536) {
            @rename($f, $f . '.1');
        }
        $cause = preg_replace('/[^a-z0-9_:.\- ]/i', '', mb_substr($cause, 0, 60)) ?? '';
        $who = PHP_SAPI === 'cli' ? 'cli' : (DbStats::endpoint() . ' ' . (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        @file_put_contents($f, time() . '|' . $cause . '|' . $who . "\n", FILE_APPEND | LOCK_EX);
    }

    /** @return array{count:int,global:int,scoped:int,by_cause:array<string,int>,by_source:array<string,int>,last:int} invalidations (global: the whole cache; scoped: some pages) in the last $hours hours */
    public static function flushSummary(int $hours = 24): array
    {
        $out = ['count' => 0, 'global' => 0, 'scoped' => 0, 'by_cause' => [], 'by_source' => [], 'last' => 0];
        $since = time() - $hours * 3600;
        foreach ([dirname(__DIR__) . '/storage/logs/pagecache-flush.log.1', dirname(__DIR__) . '/storage/logs/pagecache-flush.log'] as $f) {
            foreach (is_file($f) ? (array) @file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [] as $l) {
                $p = explode('|', $l);
                if (count($p) < 3 || (int) $p[0] < $since) {
                    continue;
                }
                $out['count']++;
                $out[str_starts_with($p[1], 'scoped:') ? 'scoped' : 'global']++;
                $out['by_cause'][$p[1]] = ($out['by_cause'][$p[1]] ?? 0) + 1;
                $out['by_source'][$p[2]] = ($out['by_source'][$p[2]] ?? 0) + 1;
                $out['last'] = max($out['last'], (int) $p[0]);
            }
        }
        arsort($out['by_cause']);
        arsort($out['by_source']);
        return $out;
    }

    /** Only these pages: a comment was added or approved on a story. */
    public static function forgetPaths(array $paths): void
    {
        foreach ($paths as $p) {
            $h = sha1((string) $p . '|');
            foreach (glob(self::dir() . '/' . substr($h, 0, 2) . '/' . $h . '-*.page') ?: [] as $f) {
                @unlink($f);
            }
        }
    }

    /** Make every page past its time to live (tests; the emergency copy stays usable). */
    public static function expireAll(): void
    {
        foreach (glob(self::dir() . '/*/*.page') ?: [] as $f) {
            $raw = (string) @file_get_contents($f);
            $nl = strpos($raw, "\n");
            $meta = $nl === false ? null : json_decode(substr($raw, 0, $nl), true);
            if (is_array($meta)) {
                $meta['exp'] = time() - 10;
                @file_put_contents($f, json_encode($meta, JSON_UNESCAPED_SLASHES) . substr($raw, $nl), LOCK_EX);
            }
        }
    }

    /**
     * Delete what can no longer be used: files older than the emergency window, rebuild markers and temporary files that were
     * left behind, scope files older than any page that could still depend on them, and, when the cache is over its size limit
     * (cache.page_max_mb, 256), the oldest pages first. @return int files removed
     */
    public static function prune(): int
    {
        $n = 0;
        $old = time() - (int) self::cfg()['page_emergency_seconds'] - 3600;
        $pages = [];
        $bytes = 0;
        $files = array_merge(glob(self::dir() . '/*/*') ?: [], glob(self::dir() . '/*/.tmp-*') ?: []);   // "*" does not match a leading dot
        foreach ($files as $f) {
            if (!is_file($f)) {
                continue;
            }
            $mtime = (int) @filemtime($f);
            $marker = str_ends_with($f, '.rebuild') || str_contains(basename($f), '.tmp-');
            if ($mtime < ($marker ? time() - 600 : $old)) {
                $n += @unlink($f) ? 1 : 0;
            } elseif (!$marker && str_ends_with($f, '.page')) {
                $pages[$f] = $mtime;
                $bytes += (int) @filesize($f);
            }
        }
        $cap = self::cfg()['page_max_bytes'];
        if ($bytes > $cap) {
            asort($pages);                                // the oldest first
            foreach (array_keys($pages) as $f) {
                if ($bytes <= (int) ($cap * 0.9)) {
                    break;
                }
                $bytes -= (int) @filesize($f);
                $n += @unlink($f) ? 1 : 0;
            }
        }
        return $n;
    }

    /** @return array{writable:bool,files:int,bytes:int,generation:int,enabled:bool} */
    public static function status(): array
    {
        $files = glob(self::dir() . '/*/*.page') ?: [];
        $bytes = 0;
        foreach ($files as $f) {
            $bytes += (int) @filesize($f);
        }
        return ['writable' => is_dir(self::dir()) ? is_writable(self::dir()) : is_writable(dirname(self::dir())), 'files' => count($files), 'bytes' => $bytes,
            'generation' => self::generation(), 'enabled' => (bool) self::cfg()['pages']];
    }

    // ------------------------------------------------------------------ internals

    /** The current generation (it moves on every content or settings change). */
    public static function currentGeneration(): int
    {
        return self::generation();
    }

    private static function generation(): int
    {
        // Deliberately not memoised: under the PHP built-in server (and any long-lived worker) a static
        // survives across requests, so a memoised generation would go on matching pages stored before
        // the last flush() from another process. The file holds a few bytes; it is read once or twice
        // per request.
        return (int) @file_get_contents(self::dir() . '/generation');
    }

    public static function dir(): string
    {
        return dirname(__DIR__) . '/storage/cache/pages';
    }

    private static function file(string $key): string
    {
        $key = preg_replace('/[^a-f0-9-]/', '', $key) ?? '';
        return self::dir() . '/' . substr($key, 0, 2) . '/' . $key . '.page';
    }

    /** @return array{pages:bool,page_ttl:?int,page_stale_seconds:int,page_emergency_seconds:int,page_max_bytes:int} */
    public static function cfg(): array
    {
        if (self::$cfg === null) {
            $c = $GLOBALS['app_config']['cache'] ?? null;
            if (!is_array($c)) {
                $c = [];
                $root = dirname(__DIR__) . '/config/';
                foreach (['config.local.php', 'config.php'] as $f) {
                    if (is_file($root . $f)) {
                        try {
                            $all = require $root . $f;
                            $c = is_array($all) ? (array) ($all['cache'] ?? []) : [];
                        } catch (\Throwable) {
                        }
                        break;
                    }
                }
            }
            self::$cfg = [
                'pages' => (bool) ($c['pages'] ?? true),
                'page_ttl' => isset($c['page_ttl']) ? max(1, (int) $c['page_ttl']) : null,
                'page_stale_seconds' => max(0, (int) ($c['page_stale_seconds'] ?? 60)),
                'page_emergency_seconds' => max(60, (int) ($c['page_emergency_seconds'] ?? 21600)),
                'page_max_bytes' => max(1, (int) ($c['page_max_mb'] ?? 256)) * 1048576,
            ];
        }
        return self::$cfg;
    }

    /** Tests: forget the loaded settings and the generation. */
    public static function reset(): void
    {
        self::$cfg = null;
        self::$req = null;
        self::$capturing = false;
        self::$token = '';
        self::$deps = [];
        self::$renderGen = null;
    }
}
