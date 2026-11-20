<?php

declare(strict_types=1);

/**
 * Creates one published live blog (two updates) and one published web story in an empty test database,
 * so CI can run the AMP validator and the structured data checker on real pages.
 * Never run this on a live site: php tools/ci-seed.php --yes
 */
if (PHP_SAPI !== 'cli' || !in_array('--yes', $argv, true)) {
    fwrite(STDERR, "Run: php tools/ci-seed.php --yes (test databases only)\n");
    exit(2);
}
require dirname(__DIR__) . '/includes/bootstrap.php';

use App\Database;

$cat = (int) Database::scalar('SELECT id FROM categories ORDER BY id LIMIT 1');
$usr = (int) Database::scalar("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1");
if ($cat === 0 || $usr === 0) {
    fwrite(STDERR, "Need a category and an admin user.\n");
    exit(1);
}
$_SESSION = [];

Database::execute(
    "INSERT INTO articles (title, slug, subtitle, content, category_id, author_id, type, status, published_at, modified_at, created_at)
     VALUES ('CI live blog', 'ci-live-blog', 'Coverage for CI', '<p>Summary of the coverage.</p>', :c, :u, 'live_blog', 'published', NOW() - INTERVAL 1 HOUR, NOW() - INTERVAL 1 HOUR, NOW())",
    [':c' => $cat, ':u' => $usr]
);
$aid = Database::lastInsertId();
App\Collab\Credits::ensurePrimary($aid, $usr);   // as Articles::save does: the author is credited
App\LiveBlogs::saveMeta($aid, ['state' => 'live', 'coverage_start' => date('Y-m-d\TH:i', time() - 3600), 'coverage_end_expected' => date('Y-m-d\TH:i', time() + 3600), 'location' => 'New Delhi']);
foreach ([['First update', '<p>Coverage has begun.</p>', 'latest'], ['Breaking', '<p>First results are in.</p>', 'breaking']] as [$h, $b, $t]) {
    $r = App\LiveBlogs::saveUpdate($aid, 0, ['heading' => $h, 'body' => $b, 'type' => $t], 'publish', $usr, true);
    if (!$r['ok']) {
        fwrite(STDERR, implode(' ', $r['errors']) . "\n");
        exit(1);
    }
}

$pages = [
    ['id' => 'cover', 'layout' => 'bottom', 'bg_type' => 'image', 'bg' => 'https://example.com/ci-1.jpg', 'bg_alt' => 'A crowd at a rally', 'heading' => 'CI story', 'body' => 'Page one.', 'anim' => 'fade-in', 'advance' => 5],
    ['id' => 'two', 'layout' => 'top', 'bg_type' => 'video', 'bg' => 'https://example.com/ci.mp4', 'bg_poster' => 'https://example.com/ci-poster.jpg', 'captions' => 'https://example.com/ci.vtt', 'bg_alt' => 'Clip', 'heading' => 'Video page', 'cta_label' => 'Read more', 'cta_url' => 'https://example.com/more'],
    ['id' => 'three', 'layout' => 'quote', 'bg_type' => 'color', 'bg_color' => '#1a3e8c', 'body' => 'A quote.', 'source' => 'Agency'],
    ['v' => 2, 'id' => 'canvas', 'bg' => ['type' => 'image', 'src' => 'https://example.com/ci-bg.jpg', 'alt' => 'A counting centre', 'focal' => [30, 60]], 'duration' => 6,
     'cta' => ['label' => 'Read the report', 'url' => 'https://example.com/report'],
     'elements' => [
        ['type' => 'shape', 'id' => 'panel', 'x' => 4, 'y' => 60, 'w' => 92, 'h' => 34, 'fill' => '#000000', 'opacity' => 0.75],
        ['type' => 'text', 'id' => 'head', 'x' => 7, 'y' => 63, 'w' => 86, 'h' => 14, 'text' => 'Element page', 'size' => 8, 'weight' => 700, 'heading' => true, 'anim' => 'fly-in-bottom', 'anim_dur' => 0.8],
        ['type' => 'image', 'id' => 'inset', 'x' => 60, 'y' => 8, 'w' => 34, 'h' => 20, 'src' => 'https://example.com/ci-inset.jpg', 'alt' => 'An inset photo', 'caption' => 'Inset', 'credit' => 'Agency', 'radius' => 8],
        ['type' => 'video', 'id' => 'clip', 'x' => 6, 'y' => 8, 'w' => 50, 'h' => 30, 'src' => 'https://example.com/ci-clip.mp4', 'poster' => 'https://example.com/ci-clip.jpg', 'captions' => 'https://example.com/ci-clip.vtt', 'alt' => 'A clip'],
        ['type' => 'text', 'id' => 'link', 'x' => 7, 'y' => 80, 'w' => 86, 'h' => 10, 'text' => 'Tap for the full story', 'size' => 4.5, 'link' => 'https://example.com/full', 'rot' => -2],
     ]],
    ['id' => 'four', 'layout' => 'center', 'bg_type' => 'image', 'bg' => 'https://example.com/ci-4.jpg', 'bg_alt' => 'Voters', 'image' => 'https://example.com/ci-5.jpg', 'image_alt' => 'A queue', 'caption' => 'Queue', 'heading' => 'Last'],
];
Database::execute(
    "INSERT INTO web_stories (title, slug, slides, status, published_at, modified_at, category_id, author_id, template, language, poster_portrait, tags, created_at)
     VALUES ('CI web story', 'ci-web-story', :s, 'published', NOW() - INTERVAL 1 HOUR, NOW(), :c, :u, 'breaking', 'en-IN', 'https://example.com/ci-poster-p.jpg', 'ci, test', NOW())",
    [':s' => json_encode($pages), ':c' => $cat, ':u' => $usr]
);
echo "seeded: /article/ci-live-blog and /web-stories/ci-web-story\n";
