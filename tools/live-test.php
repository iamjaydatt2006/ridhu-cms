<?php

declare(strict_types=1);

/**
 * Live blog tests (App\LiveBlogs, App\LiveView, LiveBlogPosting JSON-LD, live-feed.php, /api/v1/live/{id}, bulk actions).
 *
 *   php tools/live-test.php --yes [--base=http://127.0.0.1:8099] [--user=designqa]
 *
 * Creates two test live blogs (and a test push notification held for approval), checks them, and deletes all of it
 * at the end. --base enables the HTTP checks against a running copy of this site (same database). --user is an
 * active admin account the changes are made as (default: the first admin).
 */

if (PHP_SAPI !== 'cli' || !in_array('--yes', $argv, true)) {
    fwrite(STDERR, "Run with --yes (creates and deletes test data).\n");
    exit(2);
}
$opt = [];
foreach ($argv as $a) {
    if (preg_match('/^--([a-z]+)(?:=(.*))?$/', $a, $m)) { $opt[$m[1]] = $m[2] ?? '1'; }
}
define('NO_SESSION', true);
require dirname(__DIR__) . '/includes/bootstrap.php';

use App\Database;
use App\LiveBlogs;
use App\LiveView;
use App\Seo;
use App\Settings;

$pass = 0;
$fail = 0;
$check = static function (bool $ok, string $what, string $detail = '') use (&$pass, &$fail): void {
    if ($ok) { $pass++; echo "PASS $what\n"; } else { $fail++; echo "FAIL $what" . ($detail !== '' ? " — $detail" : '') . "\n"; }
};

$user = $opt['user'] ?? '';
$uid = (int) Database::scalar($user !== '' ? "SELECT id FROM users WHERE username = :u AND status = 'active'" : "SELECT id FROM users WHERE role = 'admin' AND status = 'active' ORDER BY id LIMIT 1", $user !== '' ? [':u' => $user] : []);
$cat = (int) Database::scalar('SELECT id FROM categories ORDER BY id LIMIT 1');
if ($uid === 0 || $cat === 0) {
    fwrite(STDERR, "Need an active admin user and a category.\n");
    exit(2);
}
$_SESSION = ['auth_user_id' => $uid];             // act as that admin (Auth::id(), Auth::can())

$keep = [];
foreach (['push_enabled', 'push_require_approval'] as $k) { $keep[$k] = Settings::raw($k); }
$made = [];
$pushIds = [];
$tag = 'lt' . getmypid();
$mk = static function (string $title, string $status) use ($cat, $uid, $tag, &$made): int {
    Database::execute(
        "INSERT INTO articles (title, slug, subtitle, content, featured_image, category_id, author_id, type, status, published_at, modified_at, created_at)
         VALUES (:t, :s, 'Live test summary.', '<p>Summary of the coverage.</p>', '/assets/img/og-cover.jpg', :c, :u, 'live_blog', :st, " . ($status === 'published' ? 'NOW() - INTERVAL 2 HOUR' : 'NULL') . ', NOW() - INTERVAL 2 HOUR, NOW() - INTERVAL 2 HOUR)',
        [':t' => $title, ':s' => $tag . '-' . count($made), ':c' => $cat, ':u' => $uid, ':st' => $status]
    );
    $id = Database::lastInsertId();
    $made[] = $id;
    return $id;
};

try {
    // ------------------------------------------------------------ schema (fresh install and upgrade use the same step)
    $check(Settings::get('live_v2') !== null, 'migration live_v2 has run');
    foreach (['live_blogs' => ['title', 'description', 'default_order', 'auto_publish', 'notify'], 'live_updates' => ['sort_key', 'client_token', 'push_id']] as $t => $cols) {
        foreach ($cols as $c) {
            $check((bool) Database::scalar('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c', [':t' => $t, ':c' => $c]), "column $t.$c");
        }
    }
    $check((bool) Database::scalar("SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'live_updates' AND INDEX_NAME = 'uq_lu_token' AND NON_UNIQUE = 0 LIMIT 1"), 'unique index on (article_id, client_token)');
    $check(date_default_timezone_get() !== '', 'timezone is set: ' . date_default_timezone_get() . ' (' . date('P') . ')');
    $check(date('P') === (string) Database::scalar("SELECT TIME_FORMAT(TIMEDIFF(NOW(), UTC_TIMESTAMP()), '%H:%i')") || ltrim(date('P'), '+') === (string) Database::scalar("SELECT TIME_FORMAT(TIMEDIFF(NOW(), UTC_TIMESTAMP()), '%H:%i')"), 'MySQL session time zone matches PHP');

    // ------------------------------------------------------------ coverage settings
    $a = $mk('Live test: election results', 'published');
    $err = LiveBlogs::saveMeta($a, ['state' => 'live', 'coverage_start' => date('Y-m-d\TH:i', time() - 7200), 'title' => 'Election results: live updates',
        'description' => 'Counting of votes, <b>results</b> and reactions.', 'default_order' => 'oldest', 'auto_publish' => '', 'notify' => '1', 'show_badge' => '1']);
    $m = LiveBlogs::meta($a);
    $check($err === [] && $m['title'] === 'Election results: live updates' && $m['description'] === 'Counting of votes, results and reactions.', 'coverage title and description saved (tags stripped)');
    $check($m['default_order'] === 'oldest' && (int) $m['auto_publish'] === 0 && (int) $m['notify'] === 1, 'default order, auto publish and notifications saved');
    $check(LiveBlogs::saveMeta($a, ['state' => 'live', 'coverage_start' => '2026-11-20T10:00', 'coverage_end_expected' => '2026-11-20T09:00']) !== [], 'expected end before start is refused');
    LiveBlogs::saveMeta($a, ['state' => 'live', 'coverage_start' => date('Y-m-d\TH:i', time() - 7200), 'title' => 'Election results: live updates', 'description' => 'Counting of votes and reactions.', 'notify' => '0', 'show_badge' => '1']);

    // ------------------------------------------------------------ updates
    $ids = [];
    foreach (['First update' => 'latest', 'Second update' => 'latest', 'Third update' => 'analysis'] as $h => $t) {
        $r = LiveBlogs::saveUpdate($a, 0, ['heading' => $h, 'body' => '<p>' . $h . ' text.</p>', 'type' => $t], 'publish', $uid, true);
        $ids[] = $r['id'];
        usleep(1100000);                          // distinct publish seconds
    }
    $check(count(array_filter($ids)) === 3, 'three updates published');
    $noHead = LiveBlogs::saveUpdate($a, 0, ['heading' => '', 'body' => LiveBlogs::textToHtml("Text only update without a heading, long enough to be cut for the structured data headline because Google asks for one on every update.\n\nSecond paragraph <script>alert(1)</script>")], 'publish', $uid, true);
    $ids[] = $noHead['id'];
    $draft = LiveBlogs::saveUpdate($a, 0, ['heading' => 'SECRET DRAFT', 'body' => '<p>Not public.</p>'], 'draft', $uid, true);
    $sched = LiveBlogs::saveUpdate($a, 0, ['heading' => 'SECRET SCHEDULED', 'body' => '<p>Later.</p>', 'scheduled_for' => date('Y-m-d\TH:i', time() + 3600)], 'schedule', $uid, true);
    $check($draft['status'] === 'draft' && $sched['status'] === 'scheduled', 'draft and scheduled updates saved');
    $tok = bin2hex(random_bytes(16));
    $q1 = LiveBlogs::saveUpdate($a, 0, ['heading' => 'Quick one', 'body' => '<p>Once.</p>', 'client_token' => $tok], 'draft', $uid, true);
    $q2 = LiveBlogs::saveUpdate($a, 0, ['heading' => 'Quick one', 'body' => '<p>Once.</p>', 'client_token' => $tok], 'draft', $uid, true);
    $check($q1['ok'] && $q2['ok'] && $q1['id'] === $q2['id'] && !empty($q2['duplicate']), 'the same quick-update token creates one update');
    $check((int) Database::scalar("SELECT COUNT(*) FROM live_updates WHERE article_id = :a AND heading = 'Quick one'", [':a' => $a]) === 1, 'only one row for the repeated submission');
    $check(LiveBlogs::saveUpdate($a, 0, ['heading' => '', 'body' => ''], 'publish', $uid, true)['ok'] === false, 'an empty update is refused');
    $check(LiveBlogs::saveUpdate($a, 0, ['heading' => 'x'], 'publish', $uid, false)['ok'] === false, 'publishing without the permission is refused');
    $html = LiveBlogs::textToHtml("a <b>&\nb\n\nc");
    $check($html === '<p>a &lt;b&gt;&amp;<br>b</p><p>c</p>', 'quick-update text becomes escaped paragraphs', $html);

    // ------------------------------------------------------------ order, move, pin
    $feed = LiveBlogs::feed($a, 'newest', 0, 50);
    $order = array_map(static fn ($u) => (int) $u['id'], $feed['items']);
    $check($order === array_reverse($ids), 'newest first by position', json_encode($order));
    $check(!in_array($draft['id'], $order, true) && !in_array($sched['id'], $order, true) && $feed['total'] === 4, 'drafts and scheduled updates are not in the feed');
    $pubBefore = Database::select('SELECT id, published_at FROM live_updates WHERE article_id = :a ORDER BY id', [':a' => $a]);
    $rev0 = (int) LiveBlogs::meta($a)['rev'];
    $mod0 = (string) Database::scalar('SELECT modified_at FROM articles WHERE id = :a', [':a' => $a]);
    $check(LiveBlogs::move($ids[1], 'up', $uid) === '', 'move an update up');
    $order2 = array_map(static fn ($u) => (int) $u['id'], LiveBlogs::feed($a, 'newest', 0, 50)['items']);
    $check($order2 === [$ids[3], $ids[1], $ids[2], $ids[0]], 'it swapped places with its neighbour', json_encode($order2));
    $check(Database::select('SELECT id, published_at FROM live_updates WHERE article_id = :a ORDER BY id', [':a' => $a]) === $pubBefore, 'moving never changes publish times');
    $ch = LiveBlogs::changes($a, $rev0);
    $check(count($ch['changed']) === 2 && $ch['rev'] === $rev0 + 1, 'readers get both moved updates in one change');
    $check((string) Database::scalar('SELECT modified_at FROM articles WHERE id = :a', [':a' => $a]) === $mod0, 'moving does not change the story\'s modified time');
    $check(LiveBlogs::move($ids[3], 'up', $uid) !== '', 'the top update cannot move further up');
    $check(LiveBlogs::move($draft['id'], 'up', $uid) !== '', 'a draft cannot be moved');
    LiveBlogs::move($ids[1], 'down', $uid);
    $check(array_map(static fn ($u) => (int) $u['id'], LiveBlogs::feed($a, 'newest', 0, 50)['items']) === array_reverse($ids), 'move down restores the order');
    $check(LiveBlogs::act($ids[0], 'pin', $uid, true) === '', 'pin');
    $f2 = LiveBlogs::feed($a, 'newest', 0, 50);
    $check(count($f2['pinned']) === 1 && (int) $f2['pinned'][0]['id'] === $ids[0] && !in_array($ids[0], array_map(static fn ($u) => (int) $u['id'], $f2['items']), true), 'a pinned update is shown once, in the pinned box');
    $check(LiveBlogs::move($ids[0], 'down', $uid) !== '', 'a pinned update cannot be moved');
    $ol = array_map(static fn ($u) => (int) $u['id'], LiveBlogs::feed($a, 'oldest', 0, 50)['items']);
    $check($ol === [$ids[1], $ids[2], $ids[3]], 'oldest first', json_encode($ol));

    // ------------------------------------------------------------ HTML of one update
    $u0 = LiveBlogs::feed($a, 'newest', 0, 50)['items'][0];
    $h = LiveView::update($u0);
    $check(str_contains($h, 'id="update-' . $u0['id'] . '"') && str_contains($h, 'href="#update-' . $u0['id'] . '"'), 'every update has a stable #update-N anchor');
    $check(str_contains($h, 'data-sort="' . $u0['sort_key'] . '"') && str_contains($h, 'class="lb-ago"'), 'update carries its position and a relative time');
    $check(!str_contains(LiveView::update(LiveBlogs::findUpdate($noHead['id']) + ['author_name' => '']), '<script>'), 'script in text is escaped');
    $now = 1795000000;
    $check(LiveView::ago($now - 10, $now) === 'Just now' && LiveView::ago($now - 300, $now) === '5 minutes ago' && LiveView::ago($now - 60, $now) === '1 minute ago'
        && LiveView::ago($now - 7200, $now) === '2 hours ago', 'relative times');
    $old = (int) strtotime('2026-11-20 10:30:00');
    $check(LiveView::ago($old, $old + 2 * 86400) === '20 November 2026, 10:30 AM', 'older than a day: full date', LiveView::ago($old, $old + 2 * 86400));

    // ------------------------------------------------------------ structured data
    $art = App\Articles::findBySlug($tag . '-0');
    $meta = Seo::forArticle($art, [], [(string) $art['category_name']], [], false, null, ['meta' => LiveBlogs::meta($a), 'updates' => LiveBlogs::forSchema($a), 'last' => LiveBlogs::lastChange($a)]);
    $types = array_map(static fn ($n) => $n['@type'] ?? '', $meta['graph']);
    $lbp = array_values(array_filter($meta['graph'], static fn ($n) => ($n['@type'] ?? '') === 'LiveBlogPosting'));
    $check(count($lbp) === 1, 'exactly one LiveBlogPosting', json_encode($types));
    $check(!in_array('NewsArticle', $types, true) && !in_array('Article', $types, true), 'no competing NewsArticle / Article node');
    $n = $lbp[0] ?? [];
    $url = Seo::canonical(article_url($tag . '-0'));
    foreach (['@id', 'mainEntityOfPage', 'url', 'headline', 'description', 'image', 'datePublished', 'dateModified', 'coverageStartTime', 'author', 'publisher', 'liveBlogUpdate'] as $k) {
        $check(!empty($n[$k]), "LiveBlogPosting has $k");
    }
    $check(($n['description'] ?? '') === 'Counting of votes and reactions.', 'description = coverage description');
    $check(empty($n['coverageEndTime']), 'no coverageEndTime while live without an expected end');
    $ups = $n['liveBlogUpdate'] ?? [];
    $check(count($ups) === 4, 'liveBlogUpdate has the 4 published updates only', (string) count($ups));
    $okUps = true;
    foreach ($ups as $bp) {
        if (($bp['@type'] ?? '') !== 'BlogPosting' || !preg_match('~^' . preg_quote($url, '~') . '#update-\d+$~', (string) ($bp['url'] ?? '')) || empty($bp['headline']) || empty($bp['datePublished']) || empty($bp['dateModified']) || empty($bp['author'])) { $okUps = false; }
    }
    $check($okUps, 'each update: BlogPosting with headline, dates, author and a #update-N url');
    $json = json_encode($meta['graph']);
    $check(!str_contains($json, 'SECRET'), 'drafts and scheduled updates never reach the JSON-LD');
    $nh = array_values(array_filter($ups, static fn ($bp) => str_ends_with((string) $bp['url'], '#update-' . $noHead['id'])))[0] ?? [];
    $check(isset($nh['headline']) && mb_strlen($nh['headline']) <= 110 && str_starts_with($nh['headline'], 'Text only update'), 'an update without heading gets a headline from its text');
    $check(str_ends_with((string) ($n['datePublished'] ?? ''), '+05:30') || date('P') !== '+05:30', 'dates carry the site offset (' . date('P') . ')', (string) ($n['datePublished'] ?? ''));

    // ------------------------------------------------------------ coverage states
    $r0 = (int) LiveBlogs::meta($a)['rev'];
    $check(LiveBlogs::setState($a, 'paused', $uid) === '' && LiveBlogs::meta($a)['state'] === 'paused' && (int) LiveBlogs::meta($a)['rev'] > $r0, 'pause (readers are told)');
    $check(LiveBlogs::setState($a, 'ended', $uid) === '' && !empty(LiveBlogs::meta($a)['coverage_end']), 'ending coverage records the end time');
    $meta2 = Seo::forArticle($art, [], [(string) $art['category_name']], [], false, null, ['meta' => LiveBlogs::meta($a), 'updates' => LiveBlogs::forSchema($a), 'last' => LiveBlogs::lastChange($a)]);
    $n2 = array_values(array_filter($meta2['graph'], static fn ($x) => ($x['@type'] ?? '') === 'LiveBlogPosting'))[0] ?? [];
    $check(($n2['coverageEndTime'] ?? '') === date('c', (int) strtotime((string) LiveBlogs::meta($a)['coverage_end'])), 'coverageEndTime = the recorded end');
    $check(LiveBlogs::setState($a, 'live', $uid) === '' && LiveBlogs::meta($a)['coverage_end'] === null, 'reopening clears the end time');
    $check(LiveBlogs::setState($a, 'nonsense', $uid) !== '', 'unknown state refused');
    // never ends by itself: make every update two days old and run the scheduler
    Database::execute('UPDATE live_updates SET published_at = published_at - INTERVAL 2 DAY, modified_at = NULL WHERE article_id = :a', [':a' => $a]);
    LiveBlogs::publishDue();
    App\Workflow::tick();
    $check(LiveBlogs::meta($a)['state'] === 'live', 'coverage stays live after two quiet days (no automatic end)');
    // scheduled coverage goes live at its start time
    $b = $mk('Live test: scheduled coverage', 'published');
    LiveBlogs::saveMeta($b, ['state' => 'upcoming', 'coverage_start' => date('Y-m-d\TH:i', time() - 60)]);
    $check(LiveBlogs::startDue() >= 1 && LiveBlogs::meta($b)['state'] === 'live', 'scheduled coverage goes live at its start time');
    // scheduled update is published at its time, positioned by that time
    Database::execute('UPDATE live_updates SET scheduled_for = NOW() - INTERVAL 1 MINUTE WHERE id = :id', [':id' => $sched['id']]);
    LiveBlogs::publishDue();
    $su = LiveBlogs::findUpdate($sched['id']);
    $check($su['status'] === 'published' && (int) $su['sort_key'] === (int) strtotime((string) $su['published_at']) * 1000, 'a scheduled update is published at its time');

    // ------------------------------------------------------------ push for an update
    Settings::set('push_enabled', '0');
    $check(LiveBlogs::pushUpdate($ids[1])['ok'] === false, 'no push while push notifications are off');
    Settings::set('push_enabled', '1');
    Settings::set('push_require_approval', '1');     // held for approval: nothing is sent by this test
    $p1 = LiveBlogs::pushUpdate($ids[1]);
    if ($p1['id'] > 0) { $pushIds[] = $p1['id']; }
    $pn = $p1['id'] ? Database::selectOne('SELECT * FROM push_notifications WHERE id = :i', [':i' => $p1['id']]) : null;
    $check($p1['ok'] && $pn !== null && $pn['status'] === 'pending_approval' && $pn['source'] === 'live', 'push created and held for approval');
    $check($pn !== null && str_ends_with((string) $pn['url'], '#update-' . $ids[1]) && $pn['dedupe_key'] === 'live-update:' . $ids[1], 'push links to #update-N, dedupe key live-update:N');
    $p2 = LiveBlogs::pushUpdate($ids[1]);
    $check(!$p2['ok'] && (int) Database::scalar("SELECT COUNT(*) FROM push_notifications WHERE dedupe_key = :k", [':k' => 'live-update:' . $ids[1]]) === 1, 'a second push for the same update is refused');
    $check(App\Push\Notifications::ofArticle($a) === null, 'live-update pushes are not mistaken for the story\'s own announcement');
    LiveBlogs::saveMeta($a, ['state' => 'live', 'notify' => '1', 'title' => 'Election results: live updates', 'description' => 'Counting of votes and reactions.', 'show_badge' => '1']);
    $imp = LiveBlogs::saveUpdate($a, 0, ['heading' => 'Breaking result', 'body' => '<p>Big news.</p>', 'type' => 'breaking'], 'publish', $uid, true);
    $auto = (int) Database::scalar('SELECT push_id FROM live_updates WHERE id = :i', [':i' => $imp['id']]);
    if ($auto > 0) { $pushIds[] = $auto; }
    $check($auto > 0, 'an important update on a live blog with notifications creates its push automatically');
    $plain = LiveBlogs::saveUpdate($a, 0, ['heading' => 'Normal update', 'body' => '<p>Minor.</p>'], 'publish', $uid, true);
    $check((int) Database::scalar('SELECT COALESCE(push_id, 0) FROM live_updates WHERE id = :i', [':i' => $plain['id']]) === 0, 'a normal update does not');

    // ------------------------------------------------------------ admin list, stats, bulk
    $st = LiveBlogs::adminStats();
    $check($st['total'] >= 2 && $st['live'] >= 2 && $st['updates'] >= 6, 'dashboard numbers', json_encode($st));
    $check(LiveBlogs::adminTotal(['q' => 'Live test: election']) === 1 && LiveBlogs::adminTotal(['q' => (string) $a]) === 1, 'search by title and by ID');
    $check(LiveBlogs::adminTotal(['status' => 'live', 'q' => 'Live test']) === 2 && LiveBlogs::adminTotal(['status' => 'completed', 'q' => 'Live test']) === 0, 'status filter');
    $check(LiveBlogs::adminTotal(['from' => date('Y-m-d', time() + 86400), 'q' => 'Live test']) === 0 && LiveBlogs::adminTotal(['from' => date('Y-m-d', time() - 86400), 'q' => 'Live test']) === 2, 'date filter');
    $rows = LiveBlogs::adminSearch(['q' => 'Live test'], 10, 0, 'updates', 'desc');
    $check(count($rows) === 2 && (int) $rows[0]['id'] === $a && (int) $rows[0]['published_n'] >= 6, 'sort by number of updates');
    $c = $mk('Live test: draft blog', 'draft');
    $check(LiveBlogs::adminTotal(['status' => 'draft', 'q' => 'Live test']) === 1, 'an unpublished live blog is listed as Draft');
    $res = App\Bulk\Registry::get('live_blogs');
    $check($res !== null, 'bulk actions available for live blogs');
    if ($res !== null) {
        $loaded = $res->load([$b]);
        $check($res->applies('end', $loaded[$b]) && !$res->applies('live', $loaded[$b]), 'bulk: End applies to a live blog, Go Live does not');
        $res->apply($loaded[$b], 'end', [], 1);
        $check(LiveBlogs::meta($b)['state'] === 'ended' && LiveBlogs::meta($b)['coverage_end'] !== null, 'bulk: End coverage');
        $check($res->countMatching(['status' => 'completed', 'q' => 'Live test']) === 1, 'bulk: select all matching uses the same filters');
    }

    // ------------------------------------------------------------ HTTP (needs a running copy of the site on the same database)
    $base = rtrim((string) ($opt['base'] ?? ''), '/');
    if ($base !== '') {
        $get = static function (string $u): array {
            $ctx = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 20]]);
            $body = @file_get_contents($u, false, $ctx);
            $code = isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $mm) ? (int) $mm[1] : 0;
            return [$code, (string) $body];
        };
        [$code, $body] = $get($base . '/live-feed.php?id=' . $a . '&rev=0');
        $j = json_decode($body, true);
        $check($code === 200 && ($j['ok'] ?? false) && !str_contains($body, 'SECRET DRAFT'), 'live-feed.php: changes, published only');
        $check(isset($j['changed'][0]['sort']), 'live-feed.php: changes carry the position');
        [$code] = $get($base . '/live-feed.php?id=' . $c . '&rev=0');
        $check($code === 404, 'live-feed.php: a draft live blog is not found');
        [$code, $body] = $get($base . '/api/v1/live/' . $a);
        $j = json_decode($body, true);
        $check($code === 200 && ($j['ok'] ?? false) && ($j['data']['coverage']['state'] ?? '') === 'live' && count($j['data']['updates'] ?? []) >= 6, 'API /live/{id}: state and updates');
        $check(($j['data']['latest']['url'] ?? '') !== '' && str_contains((string) $j['data']['latest']['url'], '#update-') && !str_contains($body, 'SECRET DRAFT'), 'API: latest update with its #update-N url, no drafts');
        [$code] = $get($base . '/api/v1/live/' . $c);
        $check($code === 404, 'API: a draft live blog is not found');
        [$code] = $get($base . '/article/' . $tag . '-0');
        $check($code === 301, 'the old /article/ address of a live blog redirects to /live/', "HTTP $code");
        [$code, $body] = $get($base . '/live/' . $tag . '-0');
        $check($code === 200 && str_contains($body, 'id="update-' . $ids[1] . '"'), 'article page shows the updates with anchors', "HTTP $code");
        $check(str_contains($body, 'Election results: live updates') && str_contains($body, 'id="lb-jump"') && str_contains($body, 'class="lb-live"'), 'coverage title, tools and LIVE badge on the page');
        $check(!str_contains($body, 'SECRET DRAFT'), 'no draft on the page');
        preg_match_all('#<script type="application/ld\+json"[^>]*>(.*?)</script>#s', $body, $mm);
        $nodes = [];
        foreach ($mm[1] as $blob) {
            $d = json_decode(html_entity_decode($blob), true) ?? json_decode($blob, true);
            foreach ((array) ($d['@graph'] ?? [$d]) as $g) { $nodes[] = $g['@type'] ?? ''; }
        }
        $check(count(array_keys($nodes, 'LiveBlogPosting', true)) === 1 && !in_array('NewsArticle', $nodes, true) && in_array('BreadcrumbList', $nodes, true) && array_intersect(['Organization', 'NewsMediaOrganization'], $nodes) !== [],
            'page JSON-LD: one LiveBlogPosting, BreadcrumbList and Organization, no NewsArticle', json_encode($nodes));
    } else {
        echo "SKIP HTTP checks (no --base)\n";
    }
} catch (Throwable $e) {
    $check(false, 'unexpected error', $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ($pushIds as $p) {
        try { Database::execute('DELETE FROM push_notifications WHERE id = :i', [':i' => $p]); } catch (Throwable) {}
    }
    foreach ($made as $id) {
        Database::execute('DELETE FROM article_events WHERE article_id = :a', [':a' => $id]);
        Database::execute('DELETE FROM articles WHERE id = :a', [':a' => $id]);   // live_blogs and live_updates cascade
    }
    foreach ($keep as $k => $v) {
        $v === null ? Database::execute('DELETE FROM settings WHERE setting_key = :k', [':k' => $k]) : Settings::set($k, $v);
    }
    App\Cache::forget('home_data_v1');
    $left = (int) Database::scalar('SELECT COUNT(*) FROM articles WHERE slug LIKE :s', [':s' => $tag . '-%']);
    echo $left === 0 ? "Test data removed.\n" : "WARNING: $left test stories left.\n";
}
echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
