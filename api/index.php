<?php

declare(strict_types=1);

/**
 * Public REST API (v1) for the Android / iOS app — JSON over HTTPS.
 *
 *   Base URL:  https://<your-domain>/api/v1/
 *   Docs:      GET /api/v1/  (lists every endpoint)
 *
 * Read endpoints are public (same data as the website). Write endpoints (view, like,
 * share, comment, contact) need no login but are rate-limited per IP address.
 * Every response is  {"ok": true, "data": …, "meta": …}  or  {"ok": false, "error": {code, message}}.
 */
define('NO_SESSION', true);   // the app is stateless — no session cookie
define('RIDHU_API', true);
require dirname(__DIR__) . '/includes/bootstrap.php';

use App\Ads;
use App\AppErrors;
use App\Articles;
use App\Cache;
use App\Categories;
use App\Comments;
use App\ContactMessages;
use App\Database;
use App\Html;
use App\PageCache;
use App\Pages;
use App\Tags;
use App\WebStories;
use App\YouTube;

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, HEAD, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
header('X-Robots-Tag: noindex');
header_remove('Content-Security-Policy');

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$route = trim((string) ($_GET['route'] ?? ''), '/');
$parts = $route === '' ? [] : explode('/', $route);

try {
    api_dispatch($method, $parts);
} catch (Throwable $e) {
    if (Database::isTransient($e)) {
        AppErrors::event('api', 'warning', 'API transient database failure: ' . $e->getMessage(), ['route' => $route], 503);
        header('Retry-After: 30');
        api_error(503, 'service_unavailable', 'Service temporarily unavailable. Please try again shortly.');
    }
    $rec = AppErrors::record($e);
    error_log('[api] [ref ' . ($rec['ref'] ?? '') . '] ' . AppErrors::redact($e->getMessage()));
    api_error(500, 'server_error', 'Something went wrong. Please try again.');
}

/* =========================================================================
   Routing
   ========================================================================= */

function api_dispatch(string $method, array $p): void
{
    if ($method === 'POST') {
        api_input();   // checks the body type & JSON first (415/400), before any rate limit or lookup
    }
    $r0 = $p[0] ?? '';
    $r1 = $p[1] ?? null;
    $r2 = $p[2] ?? null;

    $isGetRoute = $r0 === '' || $r0 === 'config' || $r0 === 'categories' || $r0 === 'home'
        || ($r0 === 'articles' && ($r1 === null || $r2 === 'comments' || $r2 === null))
        || $r0 === 'search' || $r0 === 'tags' || $r0 === 'web-stories' || $r0 === 'videos'
        || ($r0 === 'pages' && $r1 !== null) || $r0 === 'ads'
        || ($r0 === 'push' && $r1 === 'key') || ($r0 === 'live' && $r1 !== null && $r2 === null);
    $isPostRoute = ($r0 === 'articles' && in_array($r2, ['view', 'like', 'unlike', 'share'], true))
        || ($r0 === 'articles' && $r2 === 'comments') || $r0 === 'contact'
        || ($r0 === 'push' && in_array($r1, ['subscribe', 'unsubscribe', 'event'], true));

    if ($method === 'GET' || $method === 'HEAD') {
        if (!$isGetRoute) {
            if ($isPostRoute) {
                header('Allow: POST');
                api_error(405, 'method_not_allowed', 'Use POST for this endpoint.');
            }
            api_error(404, 'not_found', 'Unknown endpoint. See GET /api/v1/ for the list.');
        }
        match (true) {
            $r0 === ''                                     => api_index(),
            $r0 === 'config'                               => api_config(),
            $r0 === 'categories'                           => api_categories(),
            $r0 === 'home'                                 => api_home(),
            $r0 === 'articles' && $r1 === null             => api_articles(),
            $r0 === 'articles' && $r2 === 'comments'       => api_comments((string) $r1),
            $r0 === 'articles' && $r2 === null             => api_article((string) $r1),
            $r0 === 'search'                               => api_search(),
            $r0 === 'tags'                                 => api_tags(),
            $r0 === 'web-stories' && $r1 === null          => api_web_stories(),
            $r0 === 'web-stories'                          => api_web_story((string) $r1),
            $r0 === 'videos'                               => api_videos(),
            $r0 === 'pages' && $r1 !== null                => api_page((string) $r1),
            $r0 === 'ads'                                  => api_ads(),
            $r0 === 'push' && $r1 === 'key'                => api_push_key(),
            $r0 === 'live' && $r1 !== null && $r2 === null => api_live((string) $r1),
        };
        return;
    }
    if ($method === 'POST') {
        if (!$isPostRoute) {
            if ($isGetRoute) {
                header('Allow: GET, HEAD');
                api_error(405, 'method_not_allowed', 'Use GET or HEAD for this endpoint.');
            }
            api_error(404, 'not_found', 'Unknown endpoint.');
        }
        match (true) {
            $r0 === 'articles' && in_array($r2, ['view', 'like', 'unlike', 'share'], true) => api_article_action((string) $r1, (string) $r2),
            $r0 === 'articles' && $r2 === 'comments' => api_comment_create((string) $r1),
            $r0 === 'contact'                        => api_contact(),
            $r0 === 'push' && $r1 === 'subscribe'    => api_push_subscribe(),
            $r0 === 'push' && $r1 === 'unsubscribe'  => api_push_unsubscribe(),
            $r0 === 'push' && $r1 === 'event'        => api_push_event(),
        };
        return;
    }
    header('Allow: GET, HEAD, POST, OPTIONS');
    api_error(405, 'method_not_allowed', 'Use GET, HEAD, or POST.');
}

/* =========================================================================
   Output helpers
   ========================================================================= */

function api_send(mixed $data, array $meta = [], int $maxAge = 60): never
{
    $metaOut = $meta + ['request_id' => AppErrors::requestId()];
    $body = (string) json_encode(
        ['ok' => true, 'data' => $data, 'meta' => $metaOut],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($method === 'GET' || $method === 'HEAD') {
        $etag = '"' . md5($body) . '"';
        header('Cache-Control: public, max-age=' . $maxAge);
        header('ETag: ' . $etag);
        if (http_etag_matches($etag)) {
            http_response_code(304);
            exit;
        }
        header('Content-Length: ' . strlen($body));
        if ($method === 'HEAD') {
            exit;
        }
    } else {
        header('Cache-Control: no-store');
    }
    echo $body;
    exit;
}

function api_error(int $status, string $code, string $message): never
{
    http_response_code($status);
    header('Cache-Control: no-store');
    $body = (string) json_encode(
        ['ok' => false, 'error' => ['code' => $code, 'message' => $message], 'meta' => ['request_id' => AppErrors::requestId()]],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    header('Content-Length: ' . strlen($body));
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'HEAD') {
        echo $body;
    }
    exit;
}

/** Absolute URL for a stored path ("/assets/…", "assets/…" or already absolute); null when empty. */
function api_url(?string $path): ?string
{
    $path = trim((string) $path);
    if ($path === '' || str_starts_with($path, 'data:')) {
        return null;
    }
    if (preg_match('#^https?://#i', $path)) {
        return $path;
    }
    if (str_starts_with($path, '//')) {
        return 'https:' . $path;
    }
    return base_url(ltrim($path, '/'));
}

function api_time(?string $dt): ?string
{
    $ts = $dt ? strtotime($dt) : false;
    return $ts ? date('c', $ts) : null;
}

/** Page / per_page from the query string (per_page capped at 50). */
function api_paging(int $default = 20): array
{
    $per  = max(1, min(50, (int) ($_GET['per_page'] ?? $default)));
    $page = max(1, (int) ($_GET['page'] ?? 1));
    return [$page, $per, ($page - 1) * $per];
}

function api_page_meta(int $page, int $per, int $total): array
{
    return ['page' => $page, 'per_page' => $per, 'total' => $total, 'pages' => max(1, (int) ceil($total / $per))];
}

/** Simple per-IP rate limit for write endpoints, e.g. 20 actions / 60 s. (One implementation: App\Api\RateLimit.) */
function api_rate_limit(string $action, int $max, int $seconds): void
{
    if (!App\Api\RateLimit::hit('api_' . $action, client_ip(), $max, $seconds, $retry)) {
        header('Retry-After: ' . max(1, $retry));
        api_error(429, 'rate_limited', 'Too many requests — please slow down.');
    }
}

/** POST body as an array (JSON body or form fields). Bodies are size-bounded before decoding (413). */
function api_input(): array
{
    static $parsed = null;
    if ($parsed !== null) {
        return $parsed;
    }
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $type = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
    if ($method === 'POST' && $type !== '' && !in_array($type, ['application/json', 'application/x-www-form-urlencoded', 'multipart/form-data'], true)) {
        api_error(415, 'unsupported_media_type', 'Send JSON (application/json) or form data.');
    }
    if ($type === 'multipart/form-data') {
        return $parsed = $_POST;   // files/fields already parsed by PHP; never read php://input here
    }
    $raw = App\Api\Json::rawBody();
    if (App\Api\Json::tooLarge($raw)) {
        api_error(413, 'payload_too_large', 'Request body is too large.');
    }
    if ($type === 'application/json' && trim($raw) !== '') {
        $j = json_decode($raw, true);
        if (!is_array($j)) {
            api_error(400, 'invalid_json', 'Request body must be valid JSON.');
        }
        return $parsed = $j;
    }
    $j = $raw !== '' ? json_decode($raw, true) : null;
    return $parsed = (is_array($j) ? $j : $_POST);
}

/* =========================================================================
   Shapes
   ========================================================================= */

/** Compact article for lists. */
function api_card(array $a): array
{
    return [
        'id'           => (int) $a['id'],
        'slug'         => (string) $a['slug'],
        'title'        => (string) $a['title'],
        'subtitle'     => (string) ($a['subtitle'] ?? ''),
        'image'        => api_url($a['featured_image'] ?? ''),
        'image_caption'=> (string) ($a['image_caption'] ?? ''),
        'type'         => (string) ($a['type'] ?? 'article'),
        'video_url'    => ($a['video_url'] ?? '') !== '' ? (string) $a['video_url'] : null,
        'category'     => ['name' => (string) ($a['category_name'] ?? ''), 'slug' => (string) ($a['category_slug'] ?? ''), 'color' => (string) ($a['category_color'] ?? '')],
        'author'       => ['name' => (string) ($a['author_name'] ?? ''), 'avatar' => (avatar_url((string) ($a['author_avatar'] ?? '')) ?: null)],
        'source'       => (string) ($a['source'] ?? ''),
        'published_at' => api_time($a['published_at'] ?? null),
        'time_ago'     => time_ago($a['published_at'] ?? null),
        'reading_time' => (int) ($a['reading_time'] ?? 1),
        'views'        => (int) ($a['views'] ?? 0),
        'likes'        => (int) ($a['likes'] ?? 0),
        'comments'     => (int) ($a['comment_count'] ?? 0),
        'is_breaking'  => (bool) ($a['is_breaking'] ?? false),
        'is_featured'  => (bool) ($a['is_featured'] ?? false),
        'is_trending'  => (bool) ($a['is_trending'] ?? false),
        'url'          => article_url((string) $a['slug']),
    ];
}

/** Article HTML for the app's WebView: cleaned like the website, image/link URLs made absolute. */
function api_html(string $html): string
{
    $html = Html::clean($html);
    return (string) preg_replace_callback(
        '#\b(src|href)=(["\'])(/[^/"\'][^"\']*)\2#i',
        static fn (array $m): string => $m[1] . '=' . $m[2] . base_url(ltrim($m[3], '/')) . $m[2],
        $html
    );
}

function api_story_card(array $s): array
{
    return [
        'id'           => (int) $s['id'],
        'slug'         => (string) $s['slug'],
        'title'        => (string) $s['title'],
        'sub'          => (string) ($s['sub'] ?? ''),
        'cover'        => api_url($s['cover_image'] ?? ''),
        'published_at' => api_time($s['published_at'] ?? null),
        'url'          => base_url('web-story/' . rawurlencode((string) $s['slug'])),
    ];
}

function api_find_article(string $key): ?array
{
    if (ctype_digit($key)) {
        $slug = Database::scalar("SELECT slug FROM articles WHERE id = :id AND status = 'published' AND published_at <= NOW()", [':id' => (int) $key]);
        $key = is_string($slug) ? $slug : '';
    }
    return $key === '' ? null : Articles::findBySlug($key);
}

/* =========================================================================
   Endpoints — read
   ========================================================================= */

function api_index(): never
{
    api_send([
        'name'      => site_name() . ' API',
        'version'   => 'v1',
        'base_url'  => base_url('api/v1/'),
        'endpoints' => [
            'GET  /config'                    => 'Site name, logo, colours, contact, social links & live-TV info',
            'GET  /categories'                => 'Menu categories',
            'GET  /home'                      => 'Home screen: breaking, top stories, latest, most read, category blocks, web stories',
            'GET  /articles'                  => 'List. Filters: category, tag, type (article|video|photo), list (latest|featured|trending|breaking|most_read), page, per_page',
            'GET  /articles/{slug|id}'        => 'Full story (HTML content, tags, related)',
            'GET  /articles/{id}/comments'    => 'Approved comments',
            'POST /articles/{id}/view'        => 'Count a view',
            'POST /articles/{id}/like'        => 'Like (POST /unlike to undo)',
            'POST /articles/{id}/share'       => 'Count a share',
            'POST /articles/{id}/comments'    => 'Add a comment {name, email, body, parent_id?} (may need moderation)',
            'GET  /search?q='                 => 'Search stories',
            'GET  /tags'                      => 'Popular tags (?q= to search)',
            'GET  /web-stories'               => 'Web stories list',
            'GET  /web-stories/{slug}'        => 'One web story with slides',
            'GET  /videos'                    => 'Live TV: live video id + latest YouTube videos',
            'GET  /pages/{slug}'              => 'about-us, contact-us, advertise, privacy-policy, terms-of-use, cookie-policy, disclaimer',
            'GET  /ads?placement='            => 'Active ads for a placement',
            'GET  /live/{id}'                 => 'Live blog: coverage state, latest update and published updates (newest first; page, per_page)',
            'POST /contact'                   => 'Contact form {name, email, subject, body}',
        ],
    ], [], 300);
}

/** A published live blog with its published updates only (drafts, scheduled and deleted updates never appear). */
function api_live(string $ref): never
{
    api_rate_limit('live_read', 240, 60);          // a page polling every 10 s uses 6 a minute
    $id = ctype_digit($ref) ? (int) $ref : 0;
    $a = $id > 0 ? Database::selectOne(
        "SELECT id, slug, title, published_at, modified_at FROM articles WHERE id = :id AND type = 'live_blog' AND status = 'published' AND published_at <= NOW()",
        [':id' => $id]
    ) : null;
    if ($a === null) {
        api_error(404, 'not_found', 'Live blog not found.');
    }
    [$page, $per, $offset] = api_paging(20);
    $m = App\LiveBlogs::meta($id);
    $url = article_url((string) $a['slug']);
    $total = App\LiveBlogs::countPublished($id);
    $items = App\LiveBlogs::apiItems($id, $url, $per, $offset);
    $latest = $page === 1 ? ($items[0] ?? null) : (App\LiveBlogs::apiItems($id, $url, 1, 0)[0] ?? null);
    $last = App\LiveBlogs::lastChange($id);
    api_send([
        'id'          => $id,
        'url'         => $url,
        'title'       => (string) $a['title'],
        'coverage'    => [
            'title'       => (string) ($m['title'] ?? '') ?: null,
            'description' => (string) ($m['description'] ?? '') ?: null,
            'state'       => (string) $m['state'],
            'state_label' => App\LiveBlogs::PUBLIC_STATES[(string) $m['state']] ?? '',
            'start'       => api_time($m['coverage_start'] ?? null),
            'end'         => api_time(($m['state'] === 'ended' ? $m['coverage_end'] : $m['coverage_end_expected']) ?? null),
        ],
        'revision'    => (int) $m['rev'],
        'updated'     => api_time($last),
        'total'       => $total,
        'latest'      => $latest,
        'updates'     => $items,
    ], api_page_meta($page, $per, $total), 15);
}

function api_config(): never
{
    $payload = Cache::remember('api_config_g' . PageCache::currentGeneration(), 300, static function (): array {
        $s = static fn (string $k, string $d = ''): string => (string) setting($k, $d);
        $liveId = trim($s('youtube_live_id'));
        return [
            'site_name'   => site_name(),
            'tagline'     => page_text($s('site_tagline')),
            'language'    => App\Seo::lang(),
            'site_url'    => base_url(),
            // '' = no logo configured: show the site name as text
            'logo'        => site_logo() !== '' ? api_url(site_logo()) : '',
            'logo_light'  => site_logo(true) !== '' ? api_url(site_logo(true)) : '',
            'logo_png'    => site_logo() !== '' ? api_url(site_logo()) : '',
            'icon'        => api_url(App\SiteIcon::src(512)),
            'colors'      => ['primary' => $s('heading_color', '#111316'), 'accent' => $s('icon_color', $s('brand_color', '#1f4b99')), 'brand' => $s('brand_color', '#1f4b99')],
            'contact'     => ['email' => $s('contact_email'), 'ads_email' => $s('contact_ads_email', $s('contact_email')),
                              'phone' => $s('contact_phone'), 'address' => App\Organization::displayAddress(),
                              'postal_address' => (object) App\Organization::address()],
            'social'      => array_filter(['facebook' => $s('social_facebook'), 'x' => $s('social_x'), 'instagram' => $s('social_instagram'),
                                           'youtube' => $s('social_youtube'), 'whatsapp' => $s('social_whatsapp')], static fn ($v) => $v !== '' && $v !== '#'),
            'analytics_id' => preg_replace('/[^A-Za-z0-9\-]/', '', (string) ($s('ga_measurement_id') ?? '')),
            'live_tv'     => ['live_video_id' => preg_match('#^[A-Za-z0-9_-]{11}$#', $liveId) ? $liveId : null, 'channel' => $s('youtube_channel_id') ?: null],
            // the trending topics row of the website (Admin → Navigation → Secondary navigation): the item labels
            'trending_tags' => array_values(array_map(static fn (array $i): string => (string) $i['label'], App\Nav::items('secondary'))),
            'comments_moderated' => $s('comments_moderation', '1') === '1',
        ];
    });
    api_send($payload, [], 300);
}

function api_categories(): never
{
    $out = Cache::remember('api_cats_g' . PageCache::currentGeneration(), 300, static function (): array {
        $rows = [];
        foreach (Categories::menu() as $c) {
            $rows[] = ['id' => (int) $c['id'], 'name' => (string) $c['name'], 'slug' => (string) $c['slug'],
                       'color' => (string) ($c['color'] ?? ''), 'url' => category_url((string) $c['slug'])];
        }
        return $rows;
    });
    api_send($out, [], 300);
}

function api_home(): never
{
    $payload = Cache::remember('home_data_api_home', 60, static function (): array {
        $cards = static fn (array $rows): array => array_map('api_card', $rows);
        $blocks = [];
        foreach (array_slice(Categories::menu(), 0, 8) as $c) {
            $items = Articles::byCategory((int) $c['id'], 5);
            if ($items !== []) {
                $blocks[] = ['category' => ['name' => (string) $c['name'], 'slug' => (string) $c['slug']], 'articles' => $cards($items)];
            }
        }
        return [
            'breaking'    => $cards(Articles::breaking(6)),
            'top'         => $cards(Articles::featured(5) ?: Articles::latest(5)),
            'latest'      => $cards(Articles::latest(15)),
            'trending'    => $cards(Articles::trending(6)),
            'most_read'   => $cards(Articles::mostRead(10)),
            'videos'      => $cards(Articles::byType('video', 6)),
            'categories'  => $blocks,
            'web_stories' => array_map('api_story_card', WebStories::published(10)),
        ];
    });
    api_send($payload);
}

function api_articles(): never
{
    [$page, $per, $off] = api_paging();
    $list = (string) ($_GET['list'] ?? 'latest');

    if (($slug = (string) ($_GET['category'] ?? '')) !== '') {
        $cat = Categories::findBySlug($slug) ?? api_error(404, 'not_found', 'Category not found.');
        api_send(array_map('api_card', Articles::byCategory((int) $cat['id'], $per, $off)),
                 api_page_meta($page, $per, Articles::countByCategory((int) $cat['id'])) + ['category' => ['name' => $cat['name'], 'slug' => $cat['slug']]]);
    }
    if (($slug = (string) ($_GET['tag'] ?? '')) !== '') {
        $tag = Tags::bySlug($slug) ?? api_error(404, 'not_found', 'Tag not found.');
        api_send(array_map('api_card', Articles::byTag((int) $tag['id'], $per, $off)),
                 api_page_meta($page, $per, Articles::countByTag((int) $tag['id'])) + ['tag' => ['name' => $tag['name'], 'slug' => $tag['slug']]]);
    }
    if (($type = (string) ($_GET['type'] ?? '')) !== '') {
        if (!in_array($type, ['article', 'video', 'photo'], true)) {
            api_error(400, 'bad_request', 'type must be article, video or photo.');
        }
        api_send(array_map('api_card', Articles::byType($type, $per)), ['page' => 1, 'per_page' => $per]);
    }
    $rows = match ($list) {
        'featured'  => Articles::featured($per),
        'trending'  => Articles::trending($per),
        'breaking'  => Articles::breaking($per),
        'most_read' => Articles::mostRead($per),
        'latest'    => Articles::latest($per, $off),
        default     => api_error(400, 'bad_request', 'list must be latest, featured, trending, breaking or most_read.'),
    };
    $meta = $list === 'latest'
        ? api_page_meta($page, $per, (int) Database::scalar("SELECT COUNT(*) FROM articles WHERE status = 'published' AND published_at <= NOW()"))
        : ['page' => 1, 'per_page' => $per];
    api_send(array_map('api_card', $rows), $meta);
}

function api_article(string $key): never
{
    $a = api_find_article($key) ?? api_error(404, 'not_found', 'Story not found.');
    $tags = array_map(static fn (string $t): array => ['name' => $t, 'slug' => slugify($t)], Tags::parse((string) ($a['meta_keywords'] ?? '')));
    api_send(api_card($a) + [
        'content_html' => api_html((string) $a['content']),
        'tags'         => $tags,
        'author'       => ['name' => (string) $a['author_name'], 'avatar' => (avatar_url((string) ($a['author_avatar'] ?? '')) ?: null),
                           'designation' => (string) ($a['author_designation'] ?? ''), 'bio' => (string) ($a['author_bio'] ?? '')],
        'meta_title'   => (string) ($a['meta_title'] ?: $a['title']),
        'meta_desc'    => (string) ($a['meta_desc'] ?? ''),
        'updated_at'   => api_time($a['modified_at'] ?? ($a['updated_at'] ?? null)),   // editorial update time (not counter writes)
        'related'      => array_map('api_card', Articles::related((int) $a['category_id'], (int) $a['id'], 6)),
    ]);
}

function api_comments(string $key): never
{
    $a = api_find_article($key) ?? api_error(404, 'not_found', 'Story not found.');
    $out = array_map(static fn (array $c): array => [
        'id'         => (int) $c['id'],
        'parent_id'  => $c['parent_id'] !== null ? (int) $c['parent_id'] : null,
        'name'       => (string) ($c['guest_name'] ?? $c['name'] ?? ''),
        'body'       => (string) $c['body'],
        'created_at' => api_time($c['created_at'] ?? null),
        'time_ago'   => time_ago($c['created_at'] ?? null),
    ], Comments::approvedFor((int) $a['id'], 100));
    api_send($out, ['total' => count($out)], 30);
}

function api_search(): never
{
    $q = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 150);
    if (mb_strlen($q) < 2) {
        api_error(400, 'bad_request', 'q must be at least 2 characters.');
    }
    [$page, $per, $off] = api_paging();
    api_send(array_map('api_card', Articles::search($q, $per, $off)), api_page_meta($page, $per, Articles::countSearch($q)) + ['q' => $q]);
}

function api_tags(): never
{
    [$page, $per, $off] = api_paging(30);
    $q = trim((string) ($_GET['q'] ?? ''));
    $where = "a.status = 'published' AND a.published_at <= NOW()";
    $p = [];
    if ($q !== '') {
        $where .= ' AND (t.name LIKE :q1 OR t.slug LIKE :q2)';
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $p = [':q1' => $like, ':q2' => $like];
    }
    $total = (int) Database::scalar("SELECT COUNT(DISTINCT t.id) FROM tags t JOIN article_tag at ON at.tag_id = t.id JOIN articles a ON a.id = at.article_id WHERE $where", $p);
    $rows = Database::select(
        "SELECT t.name, t.slug, COUNT(*) AS posts
           FROM tags t JOIN article_tag at ON at.tag_id = t.id JOIN articles a ON a.id = at.article_id
          WHERE $where GROUP BY t.id, t.name, t.slug ORDER BY posts DESC, t.name ASC LIMIT " . $per . ' OFFSET ' . $off,
        $p
    );
    api_send(array_map(static fn (array $t): array => ['name' => $t['name'], 'slug' => $t['slug'], 'stories' => (int) $t['posts'],
                                                     'url' => base_url('tag/' . rawurlencode((string) $t['slug']))], $rows), api_page_meta($page, $per, $total), 300);
}

function api_web_stories(): never
{
    [, $per] = api_paging(20);
    api_send(array_map('api_story_card', WebStories::published($per)), [], 120);
}

function api_web_story(string $slug): never
{
    $s = WebStories::findBySlugPublished($slug) ?? api_error(404, 'not_found', 'Web story not found.');
    $slides = array_map(static fn (array $sl): array => [
        'image'   => api_url($sl['img'] ?? ''),
        'heading' => trim(strip_tags((string) ($sl['heading'] ?? ''))),
        'body'    => trim(strip_tags((string) ($sl['body'] ?? ''))),
        'source'  => (string) ($sl['source'] ?? ''),
    ], WebStories::slides($s));
    api_send(api_story_card($s) + ['slides' => $slides], [], 120);
}

function api_videos(): never
{
    $liveId = trim((string) setting('youtube_live_id', ''));
    $ch = YouTube::channel();
    api_send([
        'live_video_id' => preg_match('#^[A-Za-z0-9_-]{11}$#', $liveId) ? $liveId : null,
        'channel'       => $ch === null ? null : ['title' => $ch['title'] ?? '', 'thumb' => $ch['thumb'] ?? null, 'subscribers' => (int) ($ch['subs'] ?? 0)],
        // is_short = up to 60 s (the app shows these in its vertical Shorts feed); playable=false = embedding is disabled.
        'videos'        => array_map(static fn (array $v): array => [
            'id' => $v['id'], 'title' => $v['title'], 'thumb' => $v['thumb'] ?? null,
            'published_at' => api_time($v['published'] ?? null), 'url' => YouTube::watchUrl((string) $v['id']),
            'seconds' => isset($v['seconds']) ? (int) $v['seconds'] : null,
            'is_short' => isset($v['seconds']) && (int) $v['seconds'] > 0 && (int) $v['seconds'] <= 60,
            'playable' => ($v['playable'] ?? true) !== false,
        ], YouTube::videos(40)),
    ], [], 300);
}

function api_page(string $slug): never
{
    $allowed = ['about-us', 'contact-us', 'advertise', 'privacy-policy', 'terms-of-use', 'cookie-policy', 'disclaimer'];
    if (!in_array($slug, $allowed, true) || ($p = Pages::bySlug($slug)) === null) {
        api_error(404, 'not_found', 'Page not found.');
    }
    api_send(['slug' => $slug, 'title' => page_text((string) $p['title']), 'content_html' => api_html(page_body((string) $p['body']))], [], 600);
}

function api_ads(): never
{
    $placement = (string) ($_GET['placement'] ?? '');
    if (!in_array($placement, Ads::placements(), true) && !array_key_exists($placement, Ads::placements())) {
        api_error(400, 'bad_request', 'Unknown placement.');
    }
    $out = [];
    foreach (Ads::allForPlacement($placement) as $ad) {
        $out[] = ['id' => (int) $ad['id'], 'title' => (string) ($ad['title'] ?? ''),
                  'images' => array_values(array_filter(array_map('api_url', ad_images($ad)))),
                  'target_url' => ($ad['target_url'] ?? '') !== '' ? (string) $ad['target_url'] : null];
    }
    api_send($out, ['placement' => $placement], 300);
}

/* =========================================================================
   Endpoints — write (rate-limited, no login)
   ========================================================================= */

function api_article_action(string $key, string $action): never
{
    api_rate_limit('act', 60, 60);
    $a = api_find_article($key) ?? api_error(404, 'not_found', 'Story not found.');
    $id = (int) $a['id'];
    // Idempotency: a retried view/like/share (same Idempotency-Key, same caller) counts once for 10 minutes.
    // Callers that send no key keep today's behaviour; a key never lets one caller inflate counts for others.
    $idem = trim((string) ($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? ''));
    if ($idem !== '' && preg_match('/^[A-Za-z0-9._-]{8,128}$/', $idem)) {
        $idemKey = 'api_idem_' . md5($action . '|' . $id . '|' . client_ip() . '|' . $idem);
        if (($prev = Cache::get($idemKey)) !== null) {
            api_send($prev + ['idempotent_replay' => true]);
        }
        match ($action) {
            'view'   => Articles::incrementViews($id),
            'like'   => Articles::addLike($id),
            'unlike' => Articles::removeLike($id),
            'share'  => Articles::addShare($id),
        };
        $row = Database::selectOne('SELECT views, likes FROM articles WHERE id = :id', [':id' => $id]) ?? [];
        $result = ['id' => $id, 'views' => (int) ($row['views'] ?? 0), 'likes' => (int) ($row['likes'] ?? 0)];
        Cache::put($idemKey, $result, 600);
        api_send($result);
    }
    match ($action) {
        'view'   => Articles::incrementViews($id),
        'like'   => Articles::addLike($id),
        'unlike' => Articles::removeLike($id),
        'share'  => Articles::addShare($id),
    };
    $row = Database::selectOne('SELECT views, likes FROM articles WHERE id = :id', [':id' => $id]) ?? [];
    api_send(['id' => $id, 'views' => (int) ($row['views'] ?? 0), 'likes' => (int) ($row['likes'] ?? 0)]);
}

function api_comment_create(string $key): never
{
    api_rate_limit('comment', 5, 600);
    $a = api_find_article($key) ?? api_error(404, 'not_found', 'Story not found.');
    $in = api_input();
    $name  = trim((string) ($in['name'] ?? ''));
    $email = trim((string) ($in['email'] ?? ''));
    $body  = trim((string) ($in['body'] ?? ''));
    if ($name === '' || mb_strlen($name) > 120) {
        api_error(422, 'invalid', 'Please enter your name.');
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        api_error(422, 'invalid', 'Please enter a valid email.');
    }
    if (mb_strlen($body) < 2 || mb_strlen($body) > 2000) {
        api_error(422, 'invalid', 'Comment must be 2–2000 characters.');
    }
    $ip    = client_ip();
    $actor = ['hash' => hash('sha256', 'api:' . $ip), 'user_id' => null, 'staff' => false];
    $parent = (int) ($in['parent_id'] ?? 0);
    $res = Comments::submit((int) $a['id'], $parent > 0 ? $parent : null, ['name' => $name, 'email' => $email, 'body' => $body], $actor, $ip);
    if (!$res['ok']) {
        api_error($res['code'], $res['code'] === 429 ? 'rate_limited' : 'invalid', (string) (reset($res['errors']) ?: 'Comment not accepted.'));
    }
    api_send(['id' => $res['id'], 'status' => $res['status'], 'message' => $res['status'] === 'approved' ? 'Comment posted.' : 'Thanks! Your comment will appear after review.']);
}

/** Browser push (Web Push): the public key the browser needs to subscribe. */
function api_push_key(): never
{
    api_send(['key' => App\WebPush::keys()['public']], [], 3600);
}

function api_push_subscribe(): never
{
    api_rate_limit('push', 20, 600);
    $in  = api_input();
    $sub = is_array($in['subscription'] ?? null) ? $in['subscription'] : $in;
    $keys = is_array($sub['keys'] ?? null) ? $sub['keys'] : [];
    if (!App\Push\Config::enabled()) {
        api_error(403, 'disabled', 'Notifications are switched off on this site.');
    }
    $ok = App\WebPush::subscribe(
        trim((string) ($sub['endpoint'] ?? '')),
        trim((string) ($keys['p256dh'] ?? '')),
        trim((string) ($keys['auth'] ?? '')),
        (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''),
        ['lang' => (string) ($sub['lang'] ?? ''), 'expires' => is_numeric($sub['expirationTime'] ?? null) ? (int) $sub['expirationTime'] : null]
    );
    if (!$ok) {
        api_error(422, 'invalid', 'This browser subscription is not valid.');
    }
    api_send(['subscribed' => true]);
}

function api_push_unsubscribe(): never
{
    api_rate_limit('push', 20, 600);
    $endpoint = trim((string) (api_input()['endpoint'] ?? ''));
    if ($endpoint !== '') {
        App\WebPush::unsubscribe($endpoint);
    }
    api_send(['subscribed' => false]);
}

/**
 * Receipt from the service worker: a notification was shown or clicked. Identified by the delivery id and its HMAC
 * token from the encrypted message, so nobody can count clicks for deliveries they did not receive. Counted once.
 */
function api_push_event(): never
{
    api_rate_limit('push_event', 120, 600);
    $in = api_input();
    $d = (int) ($in['d'] ?? 0);
    $type = (string) ($in['type'] ?? '');
    if (!in_array($type, ['shown', 'click'], true) || !App\Push\Payload::checkToken($d, (string) ($in['k'] ?? ''))) {
        api_error(422, 'invalid', 'Unknown notification.');
    }
    $col = $type === 'click' ? 'clicked_at' : 'shown_at';
    $n = App\Database::execute("UPDATE push_deliveries SET $col = NOW()" . ($type === 'click' ? ', shown_at = COALESCE(shown_at, NOW())' : '') . " WHERE id = :d AND $col IS NULL", [':d' => $d]);
    if ($n === 1) {
        $nid = (int) App\Database::scalar('SELECT notification_id FROM push_deliveries WHERE id = :d', [':d' => $d]);
        App\Database::execute('UPDATE push_notifications SET shown = (SELECT COUNT(*) FROM push_deliveries WHERE notification_id = :n AND shown_at IS NOT NULL),
            clicks = (SELECT COUNT(*) FROM push_deliveries WHERE notification_id = :n2 AND clicked_at IS NOT NULL) WHERE id = :n3', [':n' => $nid, ':n2' => $nid, ':n3' => $nid]);
    }
    api_send(['recorded' => $n === 1]);
}

function api_contact(): never
{
    api_rate_limit('contact', 3, 600);
    $in = api_input();
    $d = [
        'name'    => trim((string) ($in['name'] ?? '')),
        'email'   => trim((string) ($in['email'] ?? '')),
        'subject' => mb_substr(trim((string) ($in['subject'] ?? '')), 0, 200),
        'body'    => trim((string) ($in['body'] ?? $in['message'] ?? '')),
        'ip'      => client_ip(),
    ];
    if ($d['name'] === '') {
        api_error(422, 'invalid', 'Please enter your name.');
    }
    if (!filter_var($d['email'], FILTER_VALIDATE_EMAIL)) {
        api_error(422, 'invalid', 'Please enter a valid email.');
    }
    if (mb_strlen($d['body']) < 10 || mb_strlen($d['body']) > 5000) {
        api_error(422, 'invalid', 'Message must be 10–5000 characters.');
    }
    ContactMessages::create($d);
    api_send(['message' => 'Thank you! We will get back to you soon.']);
}
