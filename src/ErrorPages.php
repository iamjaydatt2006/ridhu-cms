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
     * @param array{retry?:int,allow?:string,admin?:bool,message?:string} $o
     */
    public static function send(int $code, array $o = []): never
    {
        $code = self::known($code) ? $code : 500;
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
            self::send(501);
        }
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        if (strlen($uri) > 2048) {
            self::send(414);
        }
        $qs = (string) ($_SERVER['QUERY_STRING'] ?? '');
        if ($qs !== '' && !mb_check_encoding(rawurldecode($qs), 'UTF-8')) {
            self::send(400);
        }
        // PHP drops a POST body bigger than post_max_size and leaves $_POST empty: say so instead of failing silently.
        $len = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($method === 'POST' && $len > 0 && $len > self::iniBytes((string) ini_get('post_max_size'))) {
            AppErrors::event('http', 'warning', 'POST exceeded post_max_size (' . $len . ' bytes)', ['content_length' => $len], 413);
            self::send(413);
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

    /**
     * Remember the status that was really sent for the request statistics (DbStats). Registered last by
     * includes/bootstrap.php, after the fatal-error page has set its 500.
     */
    public static function captureStatus(): void
    {
        if (PHP_SAPI !== 'cli') {
            DbStats::$status = (int) http_response_code();
        }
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
        $h .= Theme::fontLink();                                // the site's interface + editorial fonts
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
