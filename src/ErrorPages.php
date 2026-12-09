<?php

declare(strict_types=1);

namespace App;

/**
 * HTTP error responses: the right status code, headers, a page, and a log entry.
 *
 * Three ways a page is produced:
 *  - send(): the themed page (site header, search, popular stories). Needs the database.
 *  - standalone(): a self-contained page with inline CSS and no database access. Used for
 *    5xx errors, admin errors and whenever the themed page cannot be built.
 *  - writeStatic(): saves standalone pages to /errors/{code}.html so the web server, a
 *    reverse proxy or a CDN can show them when PHP itself is down (502, 503, 504).
 *
 * Nothing internal (SQL, paths, stack traces) is ever shown.
 */
final class ErrorPages
{
    /** code => [heading, description, icon, category, show search/recommendations] */
    public const CODES = [
        400 => ['Bad Request', 'The request could not be understood. Please check the address and try again.', 'triangle-exclamation', 'client', true],
        401 => ['Sign-in Required', 'You need to sign in to see this page.', 'lock', 'auth', false],
        403 => ['Access Denied', 'You do not have permission to open this page.', 'ban', 'auth', true],
        404 => ['Page Not Found', 'The news story you are looking for may have been moved, deleted or is temporarily unavailable.', 'file-circle-question', 'not_found', true],
        405 => ['Method Not Allowed', 'This page cannot be used that way. Please go back and try again.', 'hand', 'client', true],
        408 => ['Request Timeout', 'Your request took too long to arrive. Please check your connection and try again.', 'hourglass-half', 'client', true],
        410 => ['Content Removed', 'This page has been permanently removed and will not come back.', 'box-archive', 'not_found', true],
        413 => ['Content Too Large', 'What you sent is larger than this site accepts. Please send a smaller file or less text.', 'weight-hanging', 'client', false],
        414 => ['Address Too Long', 'The web address is too long to process. Please use a shorter link.', 'link-slash', 'client', true],
        415 => ['Unsupported Format', 'The format of what you sent is not supported here.', 'file-circle-xmark', 'client', false],
        422 => ['Unprocessable Content', 'Some of the information sent could not be accepted. Please check it and try again.', 'circle-exclamation', 'client', false],
        429 => ['Too Many Requests', 'You have made too many requests in a short time. Please wait a moment and try again.', 'gauge-high', 'rate_limit', false],
        500 => ['Something Went Wrong', 'An unexpected error happened on our side. Please try again in a few minutes.', 'server', 'server', false],
        501 => ['Not Supported', 'This site does not support that kind of request.', 'wrench', 'server', false],
        502 => ['Bad Gateway', 'Our server received an invalid response. Please try again in a few minutes.', 'plug-circle-xmark', 'upstream', false],
        503 => ['Temporarily Unavailable', 'The site is briefly unavailable, usually for maintenance. Please try again shortly.', 'screwdriver-wrench', 'server', false],
        504 => ['Gateway Timeout', 'Our server took too long to respond. Please try again in a few minutes.', 'hourglass-end', 'upstream', false],
    ];

    /** Codes with a saved page in /errors/ for the web server and proxies. */
    public const STATIC_CODES = [500, 502, 503, 504];

    private const SETTING = 'error_pages';

    /** @var array<string,mixed>|null */
    private static ?array $cfg = null;

    public static function known(int $code): bool
    {
        return isset(self::CODES[$code]);
    }

    /* ===================== configuration ===================== */

    /** @return array<string,mixed> global options merged with defaults */
    public static function config(): array
    {
        if (self::$cfg !== null) {
            return self::$cfg;
        }
        $saved = [];
        try {
            $raw = Settings::raw(self::SETTING);
            $saved = $raw ? (json_decode($raw, true) ?: []) : [];
        } catch (\Throwable) {
            $saved = [];
        }
        return self::$cfg = array_replace_recursive([
            'links'          => [['Home', '/'], ['Latest news', '/search'], ['Web Stories', '/web-stories/'], ['Contact us', '/contact-us.php']],
            'show_search'    => true,
            'show_popular'   => true,
            'show_trending'  => true,
            'show_contact'   => true,
            'log_enabled'    => true,
            'log_404'        => true,
            'retention_days' => 30,
            'retry_after'    => ['429' => 60, '503' => 120],
            'pages'          => [],          // code => [title, desc, image]
        ], is_array($saved) ? $saved : []);
    }

    public static function save(array $cfg): void
    {
        Settings::set(self::SETTING, (string) json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        self::$cfg = null;
    }

    /** @return array{title:string,desc:string,icon:string,category:string,extras:bool,image:string} */
    public static function page(int $code): array
    {
        $code = self::known($code) ? $code : 500;
        [$t, $d, $i, $c, $x] = self::CODES[$code];
        $o = self::config()['pages'][(string) $code] ?? [];
        return [
            'title'    => trim((string) ($o['title'] ?? '')) ?: $t,
            'desc'     => trim((string) ($o['desc'] ?? '')) ?: $d,
            'icon'     => $i,
            'category' => $c,
            'extras'   => $x,
            'image'    => safe_http_url((string) ($o['image'] ?? '')) !== '' || str_starts_with((string) ($o['image'] ?? ''), '/') ? (string) ($o['image'] ?? '') : '',
        ];
    }

    /* ===================== sending ===================== */

    /**
     * Status line and headers for an error response.
     * @param array{retry?:int,allow?:string} $o
     */
    public static function headers(int $code, array $o = []): void
    {
        if (headers_sent()) {
            return;
        }
        http_response_code($code);
        header_remove('Location');
        header('Content-Type: ' . (self::wantsJson() ? 'application/json; charset=utf-8' : 'text/html; charset=utf-8'));
        header('X-Robots-Tag: noindex');   // same signal as the page's robots meta (noindex, links may be followed)
        header('X-Request-Id: ' . AppErrors::requestId());
        if (AppErrors::cfRay() !== '') {
            header('X-CF-Ray: ' . AppErrors::cfRay());
        }
        // 410 is permanent and may be cached; everything else must not be cached as if it were content.
        header($code === 410 ? 'Cache-Control: public, max-age=3600' : ($code >= 500 || $code === 429 ? 'Cache-Control: no-store' : 'Cache-Control: no-cache, max-age=0'));
        $retry = $o['retry'] ?? (int) (self::config()['retry_after'][(string) $code] ?? 0);
        if (in_array($code, [429, 503], true) && $retry > 0) {
            header('Retry-After: ' . $retry);
        }
        if ($code === 405 && !empty($o['allow'])) {
            header('Allow: ' . $o['allow']);
        }
        if ($code === 401) {
            header('WWW-Authenticate: Cookie realm="Ridhu CMS", form-action="/admin/login.php"');
        }
    }

    /**
     * Send the error and stop. Picks the themed page when possible, the standalone page otherwise.
     * @param array{retry?:int,allow?:string,admin?:bool,log?:bool,message?:string} $o
     */
    public static function send(int $code, array $o = []): never
    {
        $code = self::known($code) ? $code : 500;
        if (($o['log'] ?? true) !== true) {
            self::$noLog = true;              // the status is still sent; it is just not an entry in the error log
        }
        $keep = class_exists(PageCache::class, false) && PageCache::capturing() && $code === 404;
        if ($keep) {
            // Keep the page-cache capture buffer (its handler is PageCache::capture) and discard
            // everything above it. This must be found by handler name, not by level: with the
            // output_buffering ini setting on (the production default), PHP's own buffer sits
            // beneath the capture buffer, so "level 1" is not the capture buffer — cleaning down
            // to level 1 popped and discarded the handler itself, and the 404 was never stored.
            while (ob_get_level() > 0 && (ob_get_status()['name'] ?? '') !== 'App\PageCache::capture') {
                if (!ob_end_clean()) {
                    break;
                }
            }
            if (ob_get_level() > 0 && (ob_get_status()['name'] ?? '') === 'App\PageCache::capture') {
                ob_clean();   // discard whatever was echoed into the capture buffer so far
            }
        } else {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
        }
        self::headers($code, $o);
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') {
            exit;
        }
        if (self::wantsJson()) {
            echo json_encode(['ok' => false, 'error' => ['code' => $code, 'message' => $o['message'] ?? self::page($code)['desc']], 'meta' => ['request_id' => AppErrors::requestId()]]);
            exit;
        }
        if ($code >= 500 || !empty($o['admin'])) {
            echo self::standalone($code, $o);
            exit;
        }
        try {
            echo self::themed($code, $o);
        } catch (\Throwable $e) {
            error_log('[TOP] themed error page failed: ' . $e->getMessage());
            echo self::standalone($code, $o);
        }
        exit;
    }

    /** Fetch/XHR and API clients get JSON instead of a page. */
    public static function wantsJson(): bool
    {
        if (defined('RIDHU_API')) {
            return true;
        }
        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        if (preg_match('#(^|/)api(/|$)|/(?:admin|database/admin)/[^/]+-api\.php$#', $path)) {
            return true;
        }
        $accept = (string) ($_SERVER['HTTP_ACCEPT'] ?? '');
        return ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== ''
            || (str_contains($accept, 'application/json') && !str_contains($accept, 'text/html'));
    }

    /** The database is unreachable: answer 503 without touching it. */
    public static function unavailable(string $ref = '', int $retryAfter = 120): never
    {
        $json = self::wantsJson();
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        if (!headers_sent()) {
            http_response_code(503);
            header('Content-Type: ' . ($json ? 'application/json; charset=utf-8' : 'text/html; charset=utf-8'));
            header('Retry-After: ' . max(1, $retryAfter));
            header('Cache-Control: no-store');
            header('X-Robots-Tag: noindex, nofollow');
            header('X-Request-Id: ' . AppErrors::requestId());
            if (AppErrors::cfRay() !== '') {
                header('X-CF-Ray: ' . AppErrors::cfRay());
            }
            if ($ref !== '') {
                header('X-Error-Ref: ' . $ref);
            }
        }
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
            if ($json) {
                echo json_encode(['ok' => false, 'error' => ['code' => 503, 'ref' => $ref, 'message' => 'The service is temporarily unavailable. Please try again in a moment.' . ($ref !== '' ? ' Error reference: ' . $ref . '.' : '')], 'meta' => ['request_id' => AppErrors::requestId()]]);
                exit;
            }
            $f = self::staticFile(503);
            $page = is_file($f) ? (string) file_get_contents($f) : self::standalone(503, ['nodb' => true]);
            if ($ref !== '' && str_contains($page, '</main>')) {
                $page = str_replace('</main>', '<p style="margin-top:24px;font-size:14px;color:#636363">Error reference: <code>' . htmlspecialchars($ref, ENT_QUOTES) . '</code></p></main>', $page);
            }
            echo $page;
        }
        exit;
    }

    /** Uncaught exception or fatal error: log it privately, answer 500. */
    public static function fatal(\Throwable|array $e): void
    {
        $msg = $e instanceof \Throwable ? get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine()
                                        : (string) ($e['message'] ?? '') . ' @ ' . ($e['file'] ?? '') . ':' . ($e['line'] ?? '');
        $rec = ['ref' => ''];
        try {
            $rec = AppErrors::record($e);
        } catch (\Throwable) {
        }
        error_log('[TOP] ' . ($rec['ref'] !== '' ? '[ref ' . $rec['ref'] . '] ' : '') . AppErrors::redact($msg));
        // the 500 is written to the error log by recordFinal() when the request ends, like every other status
        $admin = AppErrors::viewerIsAdmin();
        $json = self::wantsJson();
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: ' . ($json ? 'application/json; charset=utf-8' : 'text/html; charset=utf-8'));
            header('Cache-Control: no-store');
            header('X-Robots-Tag: noindex, nofollow');
            header('X-Request-Id: ' . AppErrors::requestId());
            if (AppErrors::cfRay() !== '') {
                header('X-CF-Ray: ' . AppErrors::cfRay());
            }
            if ($rec['ref'] !== '') {
                header('X-Error-Ref: ' . $rec['ref']);
            }
        }
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') {
            return;
        }
        if ($json) {
            echo json_encode(['ok' => false, 'error' => ['code' => 500, 'ref' => $rec['ref'],
                'message' => 'Something went wrong. Please try again.' . ($rec['ref'] !== '' ? ' Error reference: ' . $rec['ref'] . '.' : ''),
            ] + ($admin && $rec['ref'] !== '' ? ['detail' => $rec['class'] . ': ' . $rec['message'] . ' (' . $rec['where'] . ')'] : []), 'meta' => ['request_id' => AppErrors::requestId()]]);
            return;
        }
        if ($admin && $rec['ref'] !== '') {
            echo self::adminFatal($rec);
            return;
        }
        $f = self::staticFile(500);
        $page = is_file($f) ? (string) file_get_contents($f) : self::standalone(500, ['nodb' => true]);
        if ($rec['ref'] !== '' && str_contains($page, '</main>')) {     // a reference to quote when reporting the problem
            $page = str_replace('</main>', '<p style="margin-top:24px;font-size:14px;color:#636363">Error reference: <code>' . $rec['ref'] . '</code></p></main>', $page);
        }
        echo $page;
    }

    /** The 500 page for a signed-in administrator: what failed and where, and where to read the full record. */
    private static function adminFatal(array $r): string
    {
        $h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $base = '';
        try {
            $base = rtrim(base_url(), '/');
        } catch (\Throwable) {
        }
        return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">'
            . '<title>500 · Error ' . $h($r['ref']) . '</title><style>body{margin:0;font:15px/1.6 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;color:#111;background:#fff}'
            . 'main{max-width:900px;margin:48px auto;padding:0 20px}h1{font-size:24px;margin:0 0 4px}code,pre{font-family:ui-monospace,Menlo,Consolas,monospace;font-size:13px}'
            . 'pre{background:#f5f5f5;border:1px solid #ddd;padding:12px;overflow:auto;white-space:pre-wrap;overflow-wrap:anywhere}.m{color:#555}a{color:#1a3e8c}'
            . '.k{display:inline-block;border:1px solid #111;padding:6px 14px;text-decoration:none;color:#111;margin:8px 8px 0 0}</style></head><body><main>'
            . '<h1>This page stopped with an error</h1><p class="m">Only administrators see these details. Reference <code>' . $h($r['ref']) . '</code> · ' . $h((string) $r['at']) . ' · PHP ' . $h((string) $r['php']) . ' · CMS ' . $h((string) $r['cms']) . '</p>'
            . '<pre>' . $h($r['class'] . ': ' . $r['message']) . "\n" . 'at ' . $h($r['where']) . '</pre>'
            . ($r['trace'] !== [] ? '<details><summary>Call stack (' . count($r['trace']) . ' frames)</summary><pre>' . $h(implode("\n", $r['trace'])) . '</pre></details>' : '')
            . '<p>The request did not finish. The record is kept in <strong>System → Error Pages → Application errors</strong>; quote the reference when you report it.</p>'
            . '<a class="k" href="' . $h($base) . '/admin/error-pages.php?tab=app&amp;ref=' . $h($r['ref']) . '">Application errors</a><a class="k" href="' . $h($base) . '/admin/">Dashboard</a>'
            . '</main></body></html>';
    }

    /* ===================== request checks (run from bootstrap) ===================== */

    /** Reject requests the application can never serve, before any page code runs. */
    public static function guardRequest(): void
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if (!in_array($method, ['GET', 'HEAD', 'POST', 'OPTIONS'], true)) {
            self::send(501, ['log' => false]);
        }
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        if (strlen($uri) > 2048) {
            self::send(414, ['log' => false]);
        }
        $qs = (string) ($_SERVER['QUERY_STRING'] ?? '');
        if ($qs !== '' && !mb_check_encoding(rawurldecode($qs), 'UTF-8')) {
            self::send(400, ['log' => false]);
        }
        // PHP drops a POST body bigger than post_max_size and leaves $_POST empty: say so instead of failing silently.
        $len = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($method === 'POST' && $len > 0 && $len > self::iniBytes((string) ini_get('post_max_size'))) {
            AppErrors::event('http', 'warning', 'POST exceeded post_max_size (' . $len . ' bytes)', ['content_length' => $len], 413);
            self::send(413, ['log' => false]);
        }
    }

    private static function iniBytes(string $v): int
    {
        $v = trim($v);
        $n = (int) $v;
        if ($n <= 0) {
            return PHP_INT_MAX;
        }
        return match (strtolower(substr($v, -1))) {
            'g' => $n * 1073741824, 'm' => $n * 1048576, 'k' => $n * 1024, default => $n,
        };
    }

    /* ===================== logging ===================== */

    /** Strip anything secret from a request path before it is stored. */
    public static function redactUrl(string $uri): string
    {
        $path = (string) parse_url($uri, PHP_URL_PATH);
        $qs   = (string) parse_url($uri, PHP_URL_QUERY);
        // decoded once; Unicode addresses (Hindi slugs) are kept as they are, only control characters are removed. A path
        // that is not valid UTF-8 stays percent-encoded, so two different addresses never collapse into one entry.
        $dec = rawurldecode($path);
        $path = (mb_check_encoding($dec, 'UTF-8') ? (string) preg_replace('~[\x00-\x1F\x7F]~u', '', $dec) : (string) preg_replace('~[^\x21-\x7E]~', '', $path)) ?: '/';
        if ($qs !== '') {
            parse_str($qs, $q);
            foreach ($q as $k => $v) {
                if (preg_match('/pass|pwd|token|secret|key|auth|session|csrf|sig|code|email|otp|phone/i', (string) $k)) {
                    $q[$k] = '[redacted]';
                } elseif (!is_scalar($v)) {
                    $q[$k] = '[…]';
                } else {
                    $q[$k] = mb_substr((string) $v, 0, 80);
                    if (filter_var($q[$k], FILTER_VALIDATE_EMAIL)) {
                        $q[$k] = '[redacted]';
                    }
                }
            }
            $qs = http_build_query($q);
        }
        return mb_substr($path . ($qs !== '' ? '?' . $qs : ''), 0, 500);
    }

    /** True when this request's status must not become an error-log entry (previews, internal answers). */
    private static bool $noLog = false;

    /** Keep this request out of the error log (the status itself is unchanged). */
    public static function noLog(): void
    {
        self::$noLog = true;
    }

    /**
     * The single place where the error log is written, called when the request ends (registered by includes/bootstrap.php
     * after every other handler). It reads the status that was really sent, after routing, redirects, error pages and
     * fatal-error handling: an address is never logged as 404 because some code once thought it would be, and a page that
     * answered 200 is never an entry. 2xx and 3xx answers are counted in the request statistics (DbStats), not here.
     * A 200 for an address that has an unresolved 404 / 410 entry marks that entry resolved (a file marker, no query).
     */
    public static function recordFinal(): void
    {
        try {
            if (PHP_SAPI === 'cli') {
                return;
            }
            $code = (int) http_response_code();
            DbStats::$status = $code;
            $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
            if ($code >= 200 && $code < 300 && in_array($method, ['GET', 'HEAD'], true)) {
                self::noteSuccess((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH), $code);
                return;
            }
            if ($code < 400 || self::$noLog || !self::known($code) || str_contains((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), self::CHECK_AGENT)) {
                return;
            }
            if (($code === 503 && !Database::isOpen()) || !Database::isConfigured()) {
                return;                       // the database failed or the request ended before DB configuration (cache hit / rate limit / probe)
            }
            if (class_exists(PageCache::class, false) && in_array(PageCache::$state, ['hit', 'stale'], true)) {
                return;                       // cached negative response: already logged on the miss that built it
            }
            if (!Database::isOpen()) {
                Database::reconnect();        // throws instead of ending the request when the database is unreachable
            }
            self::log($code);
        } catch (\Throwable) {
            // logging must never change the answer
        }
    }

    /** User-Agent of the CMS's own status checks (recheck()): never logged, never a "visitor". */
    public const CHECK_AGENT = 'RidhuStatusCheck/1.0';

    private static function markerFile(string $path): string
    {
        $h = sha1(strtolower(rtrim($path, '/') ?: '/'));
        return APP_ROOT . '/storage/cache/e404/' . substr($h, 0, 2) . '/' . $h;
    }

    /** A 200 for an address with an open 404/410 entry: queue it as resolved (cron writes it to the table). */
    public static function noteSuccess(string $path, int $code = 200): void
    {
        $m = self::markerFile($path);
        if (!is_file($m)) {
            return;
        }
        @unlink($m);
        @file_put_contents(APP_ROOT . '/storage/cache/e404-resolved.queue', time() . '|' . $code . '|' . mb_substr($path, 0, 480) . "\n", FILE_APPEND | LOCK_EX);
    }

    /** What kind of address a logged URL is (for filtering and for deciding what an entry means). */
    public static function kindOf(string $url): string
    {
        $p = (string) parse_url($url, PHP_URL_PATH);
        if (class_exists(Security\Probes::class) && Security\Probes::family($p) !== null) {
            return 'scanner';
        }
        return match (true) {
            (bool) preg_match('#sitemap[^/]*\.(xml|xsl)$|^/sitemap/?$#', $p) => 'sitemap',
            (bool) preg_match('#^/(feed|rss)(/|\.|$)|^/atom\.xml$#', $p) => 'feed',
            (bool) preg_match('#^/(assets|favicon|errors)/|\.(css|js|map|png|jpe?g|gif|webp|avif|svg|ico|woff2?|ttf|mp4|webm|pdf)$#i', $p) => 'asset',
            (bool) preg_match('#^/admin(/|$)#', $p) => 'admin',
            (bool) preg_match('#^/api(/|$)|\.php$#', $p) => 'api',
            (bool) preg_match('#^/(article|category|tag|author|live|web-stories|web-story|page|gallery|search)(/|$)|^/$#', $p) => 'content',
            default => 'other',
        };
    }

    /**
     * Write the queued "now answers 200" notes to the table (cron, every minute). @return int entries marked resolved
     */
    public static function applyResolved(): int
    {
        $q = APP_ROOT . '/storage/cache/e404-resolved.queue';
        if (!is_file($q) || (int) @filesize($q) === 0) {
            return 0;
        }
        $work = $q . '.' . bin2hex(random_bytes(4));
        if (!@rename($q, $work)) {
            return 0;
        }
        $n = 0;
        $seen = [];
        foreach ((array) @file($work, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $l) {
            [$at, $code, $path] = array_pad(explode('|', $l, 3), 3, '');
            if ($path === '' || isset($seen[$path])) {
                continue;
            }
            $seen[$path] = true;
            $path = self::redactUrl($path);   // the form the entry was stored in (Unicode kept, see redactUrl())
            $n += Database::execute("UPDATE error_log_entries SET current_code = :c, checked_at = FROM_UNIXTIME(:t), resolved_at = FROM_UNIXTIME(:t2)
                                      WHERE code IN (404, 410) AND resolved_at IS NULL AND (url = :p OR url LIKE :pq)",
                [':c' => (int) $code, ':t' => (int) $at, ':t2' => (int) $at, ':p' => $path, ':pq' => addcslashes($path, '%_\\') . '?%'], true);
        }
        @unlink($work);
        return $n;
    }

    /**
     * Ask the site itself what these addresses answer now (no redirects followed), and record it. Paced (0.3 s), bounded.
     * @param list<int> $ids entries to check; [] = the oldest-checked still-failing ones
     * @return array{checked:int,resolved:int,failing:int,results:array<int,int>}
     */
    public static function recheck(array $ids = [], int $limit = 20): array
    {
        $limit = max(1, min(100, $limit));
        $rows = $ids !== []
            ? Database::select('SELECT id, url, method FROM error_log_entries WHERE id IN (' . implode(',', array_map('intval', array_slice($ids, 0, $limit))) . ')')
            : Database::select("SELECT id, url, method FROM error_log_entries WHERE resolved_at IS NULL AND code >= 400 AND method IN ('GET', 'HEAD')
                                  AND last_seen > NOW() - INTERVAL 30 DAY AND (checked_at IS NULL OR checked_at < NOW() - INTERVAL 1 DAY) AND COALESCE(kind, '') <> 'scanner'
                                ORDER BY checked_at IS NOT NULL, checked_at, last_seen DESC LIMIT " . $limit);
        $out = ['checked' => 0, 'resolved' => 0, 'failing' => 0, 'results' => []];
        $origin = rtrim(base_url(), '/');
        if ($rows !== []) {
            Database::release();                      // do not hold a MySQL connection idle during paced HTTP checks
        }
        $updates = [];
        foreach ($rows as $i => $r) {
            if ($i > 0) {
                usleep(300000);
            }
            $url = (string) $r['url'];
            $parts = explode('?', $url, 2);
            $target = $origin . implode('/', array_map('rawurlencode', explode('/', $parts[0]))) . (isset($parts[1]) ? '?' . $parts[1] : '');
            $res = Http::get($target, 'GET', 10, ['headers' => ['User-Agent: ' . self::CHECK_AGENT]]);
            $code = (int) ($res['code'] ?? 0);
            if ($code === 0) {
                continue;                     // no answer: say nothing rather than something wrong
            }
            $updates[(int) $r['id']] = $code;
        }
        foreach ($updates as $id => $code) {
            $ok = $code < 400;
            Database::execute('UPDATE error_log_entries SET current_code = :c, checked_at = NOW(), resolved_at = ' . ($ok ? 'COALESCE(resolved_at, NOW())' : 'NULL') . ' WHERE id = :id',
                [':c' => $code, ':id' => $id], true);
            $out['checked']++;
            $out['results'][$id] = $code;
            $ok ? $out['resolved']++ : $out['failing']++;
        }
        return $out;
    }

    /** Entries kept at most; the oldest go first (random probe URLs can otherwise add a row each). Setting: error_pages.max_entries. */
    private const MAX_ENTRIES = 5000;

    public static function log(int $code): void
    {
        $c = self::config();
        if (!$c['log_enabled'] || ($code === 404 && !$c['log_404']) || PHP_SAPI === 'cli') {
            return;
        }
        $rawPath = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        // Not faults of this site: /.well-known/ resources nobody here serves (traffic-advice, assetlinks …) and the
        // site's own crawler checking that a missing page answers 404 (SiteCrawler asks for /no-such-page-xxxxxx).
        if (str_starts_with($rawPath, '/.well-known/') || (str_contains($rawPath, '/no-such-page-') && str_contains((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 'RidhuSiteCrawl'))) {
            return;
        }
        $url = self::redactUrl((string) ($_SERVER['REQUEST_URI'] ?? '/'));
        $ref = (string) ($_SERVER['HTTP_REFERER'] ?? '');
        $ref = $ref !== '' ? self::redactUrl($ref) : '';
        $refHost = (string) parse_url((string) ($_SERVER['HTTP_REFERER'] ?? ''), PHP_URL_HOST);
        if ($refHost !== '') {
            $ref = $refHost . $ref;
        }
        $method = substr(strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')), 0, 8);
        $cat = self::page($code)['category'];
        $severity = $code >= 500 ? 'error' : (in_array($code, [401, 403, 429], true) ? 'warning' : 'info');
        $ip = in_array($cat, ['auth', 'rate_limit'], true) ? mb_substr(client_ip(), 0, 45) : null;   // only for access errors
        $p = [':c' => $code, ':m' => $method, ':u' => $url, ':h' => sha1($code . '|' . $method . '|' . $url), ':r' => mb_substr($ref, 0, 500), ':cat' => $cat];
        if (in_array($code, [404, 410], true)) {
            $mk = self::markerFile($rawPath);  // a later 200 for this address will mark the entry resolved (noteSuccess)
            @mkdir(dirname($mk), 0750, true);
            @touch($mk);
        }
        try {
            $n = Database::execute(
                'INSERT INTO error_log_entries (code, method, url, url_hash, referrer, category, kind, severity, request_id, last_ip, last_agent, current_code, checked_at, occurrences, first_seen, last_seen)
                 VALUES (:c, :m, :u, :h, :r, :cat, :kind, :sev, :rid, :ip, :ua, :c2, NOW(), 1, NOW(), NOW())
                 ON DUPLICATE KEY UPDATE occurrences = occurrences + 1, last_seen = NOW(), request_id = VALUES(request_id), last_ip = COALESCE(VALUES(last_ip), last_ip), last_agent = COALESCE(VALUES(last_agent), last_agent),
                        kind = VALUES(kind), current_code = VALUES(current_code), checked_at = NOW(), resolved_at = NULL,
                        referrer = COALESCE(NULLIF(VALUES(referrer), \'\'), referrer)',
                $p + [':sev' => $severity, ':rid' => AppErrors::requestId(), ':ip' => $ip, ':ua' => $ip !== null ? mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 120) : null,
                    ':kind' => self::kindOf($url), ':c2' => $code],
                true   // a counter that may be one too high after a lost connection is harmless; a lost entry is not
            );
            if ($n === 1 && random_int(1, 40) === 1) {            // a new row: now and then make sure the table stays bounded
                self::enforceLimit();
            }
        } catch (\Throwable $e) {
            if (!($e instanceof \PDOException && (int) ($e->errorInfo[1] ?? 0) === 1054)) {
                return;                                          // logging must never break the error page
            }
            try {                                                // the migration for the new columns has not run yet
                Database::execute(
                    'INSERT INTO error_log_entries (code, method, url, url_hash, referrer, category, occurrences, first_seen, last_seen)
                     VALUES (:c, :m, :u, :h, :r, :cat, 1, NOW(), NOW())
                     ON DUPLICATE KEY UPDATE occurrences = occurrences + 1, last_seen = NOW()',
                    $p
                );
            } catch (\Throwable) {
            }
        }
    }

    /** Delete the oldest entries beyond the limit (in batches of 500, so no long table lock). */
    public static function enforceLimit(): int
    {
        $max = max(500, (int) (self::config()['max_entries'] ?? self::MAX_ENTRIES));
        $total = (int) Database::scalar('SELECT COUNT(*) FROM error_log_entries');
        $removed = 0;
        while ($total - $removed > $max && $removed < 5000) {
            $n = Database::execute('DELETE FROM error_log_entries ORDER BY last_seen ASC, id ASC LIMIT ' . min(500, $total - $removed - $max), [], true);
            if ($n === 0) {
                break;
            }
            $removed += $n;
        }
        return $removed;
    }

    /**
     * Delete entries not seen within the retention window, in batches of 1,000 (a long DELETE on a big table would hold
     * locks). Only error_log_entries is touched: never the activity log, the application errors or other tables.
     * Returns rows removed.
     */
    public static function prune(?int $days = null): int
    {
        $days = max(1, $days ?? (int) self::config()['retention_days']);
        $removed = 0;
        for ($i = 0; $i < 200; $i++) {
            $n = Database::execute('DELETE FROM error_log_entries WHERE last_seen < (NOW() - INTERVAL ' . $days . ' DAY) LIMIT 1000', [], true);
            $removed += $n;
            if ($n < 1000) {
                break;
            }
        }
        return $removed;
    }

    /** Empty the error log (batched). Returns rows removed. */
    public static function clearLog(): int
    {
        $removed = 0;
        for ($i = 0; $i < 500; $i++) {
            $n = Database::execute('DELETE FROM error_log_entries LIMIT 1000', [], true);
            $removed += $n;
            if ($n < 1000) {
                break;
            }
        }
        return $removed;
    }

    /* ===================== rendering ===================== */

    /** Same-site page the visitor came from (for "Go back"), or ''. */
    private static function backUrl(): string
    {
        $ref = (string) ($_SERVER['HTTP_REFERER'] ?? '');
        $host = (string) parse_url(base_url(), PHP_URL_HOST);
        return $ref !== '' && parse_url($ref, PHP_URL_HOST) === $host && $ref !== base_url(ltrim((string) ($_SERVER['REQUEST_URI'] ?? ''), '/')) ? $ref : '';
    }

    private static function linkUrl(string $u): string
    {
        $u = trim($u);
        if (str_starts_with($u, '/') && !str_starts_with($u, '//')) {
            return base_url(ltrim($u, '/'));
        }
        return safe_http_url($u);
    }

    /** Themed page inside the normal site layout. */
    public static function themed(int $code, array $o = []): string
    {
        $p   = self::page($code);
        $cfg = self::config();
        $meta = Seo::forError($p['title']);
        $back = self::backUrl();
        $popular = $trending = [];
        // (1.9.1: cached for a minute — every 404 used to pay both card queries; error pages are not
        // page-cached, so this is the difference between a cheap 404 and a small database render.)
        if ($p['extras'] && $cfg['show_popular']) {
            $popular = Cache::remember('error_popular_v1', 60, static fn (): array => Articles::mostRead(4));
        }
        if ($p['extras'] && $cfg['show_trending']) {
            $trending = Cache::remember('error_trending_v1', 60, static fn (): array => Articles::trending(5));
        }
        ob_start();
        require APP_ROOT . '/includes/partials/header.php';
        ?>
<div class="wrap dyn err-wrap">
  <section class="err" aria-labelledby="err-title">
    <div class="err-main">
      <?php if ($p['image'] !== ''): ?><img class="err-img" src="<?= e($p['image']) ?>" alt="" width="320" height="200" loading="eager"><?php else: ?><div class="err-ic" aria-hidden="true"><?= icon($p['icon']) ?></div><?php endif; ?>
      <p class="err-code"><span class="visually-hidden">Error </span><?= $code ?></p>
      <h1 id="err-title" class="err-title"><?= e($p['title']) ?></h1>
      <p class="err-desc"><?= e($p['desc']) ?></p>
      <div class="err-actions">
        <a class="btn btn-primary" href="<?= e(base_url()) ?>"><?= icon('home') ?>Go to homepage</a>
        <?php if ($back !== ''): ?><a class="btn btn-secondary" href="<?= e($back) ?>"><?= icon('arrow-left') ?>Go back</a><?php endif; ?>
        <?php if ($code === 401): ?><a class="btn btn-secondary" href="<?= e(base_url('admin/login.php')) ?>"><?= icon('lock') ?>Sign in</a><?php endif; ?>
        <?php if ($cfg['show_contact'] && in_array($code, [403, 410, 429, 500, 501, 502, 503, 504], true)): ?><a class="btn btn-secondary" href="<?= e(base_url('contact-us.php')) ?>"><?= icon('envelope') ?>Contact us</a><?php endif; ?>
      </div>
      <?php if ($p['extras'] && $cfg['show_search']): ?>
      <form class="err-search" role="search" action="<?= e(base_url('search')) ?>" method="get">
        <label for="err-q" class="field-label">Search the news</label>
        <div class="err-search-row"><input class="input" id="err-q" type="search" name="q" maxlength="150" placeholder="Search stories, places, people">
        <button class="btn btn-primary" type="submit"><?= icon('search') ?>Search news</button></div>
      </form>
      <?php endif; ?>
      <?php $links = array_values(array_filter((array) $cfg['links'], static fn ($l): bool => is_array($l) && trim((string) ($l[0] ?? '')) !== '' && self::linkUrl((string) ($l[1] ?? '')) !== '')); ?>
      <?php if ($links !== []): ?>
      <nav class="err-links" aria-label="Useful links"><ul>
        <?php foreach ($links as [$label, $url]): ?><li><a href="<?= e(self::linkUrl((string) $url)) ?>"><?= e((string) $label) ?></a></li><?php endforeach; ?>
      </ul></nav>
      <?php endif; ?>
    </div>
    <?php if ($popular !== [] || $trending !== []): ?>
    <div class="err-more">
      <?php if ($popular !== []): ?>
      <section aria-labelledby="err-pop"><h2 id="err-pop" class="err-h2">Popular news</h2>
        <ul class="err-list"><?php foreach ($popular as $a): ?><li><a href="<?= e(article_url((string) $a['slug'])) ?>"><?= e((string) $a['title']) ?></a></li><?php endforeach; ?></ul></section>
      <?php endif; ?>
      <?php if ($trending !== []): ?>
      <section aria-labelledby="err-tr"><h2 id="err-tr" class="err-h2">Trending now</h2>
        <ul class="err-list"><?php foreach ($trending as $a): ?><li><a href="<?= e(article_url((string) $a['slug'])) ?>"><?= e((string) $a['title']) ?></a></li><?php endforeach; ?></ul></section>
      <?php endif; ?>
    </div>
    <?php endif; ?>
  </section>
</div>
<?php
        require APP_ROOT . '/includes/partials/footer.php';
        return (string) ob_get_clean();
    }

    /**
     * Self-contained page: inline CSS, the logo, no database, no scripts.
     * @param array{nodb?:bool,admin?:bool} $o
     */
    public static function standalone(int $code, array $o = []): string
    {
        $nodb = !empty($o['nodb']);
        if ($nodb) {
            [$t, $d] = self::CODES[$code] ?? self::CODES[500];
            $p = ['title' => $t, 'desc' => $d, 'icon' => (self::CODES[$code] ?? self::CODES[500])[2]];
        } else {
            $p = self::page($code);
        }
        $brand = Settings::brandAll();
        // The site's own name and logo (Admin → Settings); without the database, the defaults. '' logo = text wordmark.
        $fileLogo = (string) ($brand['logo'] ?? '');
        $bp = rtrim((string) parse_url(base_url(), PHP_URL_PATH), '/');   // '' at the domain root, '/news' in a subfolder
        $fileLogo = $fileLogo !== '' && is_file(APP_ROOT . '/assets/' . ltrim($fileLogo, '/')) ? $bp . '/assets/' . ltrim($fileLogo, '/') : '';
        try {
            $site = $nodb ? (string) ($brand['site_name'] ?? '') : site_name();
            $logo = $nodb ? $fileLogo : site_logo();
        } catch (\Throwable) {
            [$site, $logo] = [(string) ($brand['site_name'] ?? ''), $fileLogo];
        }
        $site = $site !== '' ? $site : 'Website';
        // Root-relative (with the installation folder), so the saved /errors/*.html files work on any host name.
        $lp = parse_url($logo);
        if (isset($lp['host']) && (string) parse_url(base_url(), PHP_URL_HOST) === $lp['host']) {
            $logo = ($lp['path'] ?? '/') . (isset($lp['query']) ? '?' . $lp['query'] : '');
        }
        $home  = $bp . '/';
        $admin = !empty($o['admin']);
        $icon  = icon($p['icon']);
        $h  = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
        $h .= '<meta name="robots" content="noindex, nofollow"><title>' . e($code . ' ' . $p['title'] . ' | ' . $site) . '</title>';
        try {
            $fonts = Appearance::fontLink();                    // the site's interface + editorial fonts
        } catch (\Throwable) {
            $fonts = '';                                        // no database: system fonts
        }
        $h .= $fonts;
        $h .= '<style>*{box-sizing:border-box}body{margin:0;font:16px/1.6 "Montserrat",system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;background:#fff;color:#111;display:flex;min-height:100vh;min-height:100dvh;align-items:center;justify-content:center}'
            . 'main{width:min(560px,100%);padding:40px 24px;text-align:center}.logo{display:block;margin:0 auto 32px;height:40px;width:auto;max-width:100%}.wm{display:block;margin:0 0 32px;font-size:24px;font-weight:800;color:#111;text-decoration:none;overflow-wrap:anywhere}'
            . '.ic{width:40px;height:40px;margin:0 auto 12px;color:#636363}.ic svg{width:100%;height:100%;fill:currentColor}'
            . '.code{margin:0;font-size:72px;font-weight:800;line-height:1;letter-spacing:-.03em;color:#1a3e8c}h1{margin:12px 0 8px;font-family:"Faustina",Georgia,"Times New Roman",serif;font-size:28px;font-weight:700;line-height:1.2}'
            . 'p.d{margin:0 auto 24px;max-width:44ch;color:#4d4d4d}.a{display:flex;flex-wrap:wrap;gap:12px;justify-content:center}'
            . '.a a{display:inline-flex;align-items:center;min-height:44px;padding:0 20px;border:1px solid #111;font-weight:600;text-decoration:none;color:#111}'
            . '.a a.p{background:#111;color:#fff}.a a:hover{background:#1a3e8c;border-color:#1a3e8c;color:#fff}a:focus-visible{outline:2px solid #1a3e8c;outline-offset:2px}'
            . 'hr{width:48px;margin:0 auto 24px;border:0;border-top:2px solid #111}</style></head><body><main>';
        $h .= '<a href="' . $home . '">' . ($logo !== '' ? '<img class="logo" src="' . e($logo) . '" alt="' . e($site) . '" height="40">' : '<span class="wm">' . e($site) . '</span>') . '</a><hr>';
        $h .= '<div class="ic" aria-hidden="true">' . $icon . '</div>';
        $h .= '<p class="code"><span style="position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0)">Error </span>' . $code . '</p>';
        $h .= '<h1>' . e($p['title']) . '</h1><p class="d">' . e($p['desc']) . '</p><div class="a">';
        $h .= $admin ? '<a class="p" href="' . $bp . '/admin/">Back to dashboard</a><a href="' . $home . '">View website</a>'
                     : '<a class="p" href="' . $home . '">Go to homepage</a>' . ($code >= 500 || $code === 429 ? '<a href="' . $bp . '/contact-us.php">Contact us</a>' : '');
        return $h . '</div></main></body></html>';
    }

    /* ===================== static files for the web server ===================== */

    public static function staticFile(int $code): string
    {
        return APP_ROOT . '/errors/' . $code . '.html';
    }

    /** Write /errors/{500,502,503,504}.html from the current texts. @return array<int,bool> */
    public static function writeStatic(): array
    {
        $dir = APP_ROOT . '/errors';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $out = [];
        foreach (self::STATIC_CODES as $code) {
            $out[$code] = @file_put_contents(self::staticFile($code), self::standalone($code)) !== false;
        }
        return $out;
    }
}
