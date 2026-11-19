<?php

declare(strict_types=1);

/**
 * One web story: a valid AMP document (<amp-story>) at /web-story/{slug}.
 * Published stories are public. Admins and editors can open drafts with ?preview=1 (noindex, not counted).
 * /web-story and /web-story/ (no slug) move permanently to the discovery page /web-stories/.
 */
require __DIR__ . '/includes/bootstrap.php';

use App\StoryAmp;
use App\WebStories;

$slug = trim((string) ($_GET['slug'] ?? ''));
if ($slug === '') {
    redirect(base_url('web-stories/'), 301);
}

$story   = WebStories::findBySlugPublished($slug);
$preview = false;
if ($story === null && isset($_GET['preview']) && App\Auth::check() && App\Auth::can('web_stories')) {
    $story = WebStories::findBySlug($slug, false);
    if ($story !== null && App\Auth::isContributor() && (int) $story['author_id'] !== (int) App\Auth::id()) {
        $story = null;
    }
    $preview = $story !== null;
}
if ($story === null || WebStories::visiblePages($story) === [] && !$preview) {
    http_response_code(WebStories::findBySlug($slug, false) === null && App\Gone::has('/web-story/' . $slug) ? 410 : 404);
    require __DIR__ . '/404.php';
    exit;
}

if (!$preview) {
    WebStories::incrementViews((int) $story['id']);
}

header('Content-Type: text/html; charset=utf-8');
// An AMP page loads its runtime from cdn.ampproject.org, plays videos and sound from https:// files and
// may report to analytics, so it gets its own policy instead of the site-wide one. It never allows inline scripts.
header(
    "Content-Security-Policy: default-src 'self'; script-src 'self' https://cdn.ampproject.org https://*.ampproject.net https://www.googletagmanager.com; "
    . "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com https://cdn.ampproject.org; font-src 'self' https://fonts.gstatic.com data:; "
    . "img-src 'self' data: blob: https:; media-src 'self' blob: https:; connect-src 'self' https:; worker-src 'self' blob:; frame-src 'self' https://*.ampproject.net https://www.googletagmanager.com; "
    . "object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'"
);
if ($preview) {
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: no-store');
} else {
    // A live story is polled by readers, so keep its copy fresh; a finished story may be cached by the AMP cache and CDN.
    header('Cache-Control: ' . (($story['live_mode'] ?? 'off') === 'live' ? 'public, max-age=10' : 'public, max-age=300'));
    if (!WebStories::settings()['index'] || ($story['robots'] ?? '') === 'noindex') {
        header('X-Robots-Tag: noindex');
    }
}
echo StoryAmp::render($story, ['preview' => $preview]);
