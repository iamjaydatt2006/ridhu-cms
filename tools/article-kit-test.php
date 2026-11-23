<?php

declare(strict_types=1);

/**
 * Article experience kit tests (App\ArticleKit, article.php, the editor fields, the ticker).
 *
 *   php tools/article-kit-test.php --yes --base=http://127.0.0.1:8099
 *
 * Creates test stories, a ticker headline and an admin account, checks the public pages and the editor over HTTP,
 * then puts every setting back and removes what it created (also on failure).
 */

if (PHP_SAPI !== 'cli' || !in_array('--yes', $argv, true)) {
    fwrite(STDERR, "Run with --yes --base=URL.\n");
    exit(2);
}
$opt = [];
foreach ($argv as $a) {
    if (preg_match('/^--([a-z]+)(?:=(.*))?$/', $a, $m)) { $opt[$m[1]] = $m[2] ?? '1'; }
}
$base = rtrim((string) ($opt['base'] ?? ''), '/');
if ($base === '') { fwrite(STDERR, "--base is required.\n"); exit(2); }
define('NO_SESSION', true);
require dirname(__DIR__) . '/includes/bootstrap.php';

use App\ArticleKit\Config;
use App\ArticleKit\Extras;
use App\ArticleKit\Ticker;
use App\ArticleKit\View;
use App\Database;
use App\Settings;

$pass = 0;
$fail = 0;
$check = static function (bool $ok, string $what, string $detail = '') use (&$pass, &$fail): void {
    if ($ok) { $pass++; echo "PASS $what\n"; } else { $fail++; echo "FAIL $what" . ($detail !== '' ? " — $detail" : '') . "\n"; }
};
$cat = (int) Database::scalar('SELECT id FROM categories ORDER BY id LIMIT 1');
$tag = 'ak' . getmypid();
// an author with a full profile, so the author box and Person data can be checked against real fields
Database::execute("INSERT INTO users (name, email, username, password_hash, role, status, designation, bio, expertise, social_twitter, website, created_at)
                   VALUES ('Asha Verma', :e, :u, :h, 'author', 'active', 'Senior Correspondent', 'Asha covers courts and city government.', 'Courts, Civic affairs', 'https://x.com/ashaverma', 'https://ashaverma.example.org', NOW())",
    [':e' => $tag . '@test.invalid', ':u' => $tag . 'au', ':h' => password_hash('x', PASSWORD_DEFAULT)]);
$author = Database::lastInsertId();
$admin = (int) Database::scalar("SELECT id FROM users WHERE role = 'admin' AND status = 'active' ORDER BY id LIMIT 1");
$keys = array_merge(array_map(static fn ($f) => 'ax_' . $f, array_keys(Config::FEATURES)), array_keys(Config::OPTIONS), ['ap_show_breaking']);
$saved = [];
foreach ($keys as $k) { $saved[$k] = Settings::raw($k); }
$made = [];
$tickerIds = [];
$tmpAdmin = 0;
$mk = static function (string $title, string $content, array $o = []) use ($cat, $author, $tag, &$made): array {
    $slug = $tag . '-' . count($made);
    Database::execute(
        "INSERT INTO articles (title, slug, subtitle, content, featured_image, image_alt, category_id, author_id, type, status, published_at, modified_at, created_at, is_breaking, meta_keywords)
         VALUES (:t, :s, 'Summary of the test story.', :c, '/assets/img/og-cover.jpg', 'A test picture', :cat, :u, 'article', :st, :p, :p2, NOW(), :b, 'courts, city')",
        [':t' => $title, ':s' => $slug, ':c' => $content, ':cat' => $cat, ':u' => $author, ':st' => $o['status'] ?? 'published',
         ':p' => $o['published'] ?? date('Y-m-d H:i:s', time() - 7200), ':p2' => $o['published'] ?? date('Y-m-d H:i:s', time() - 7200), ':b' => (int) ($o['breaking'] ?? 0)]
    );
    $id = Database::lastInsertId();
    $made[] = $id;
    return ['id' => $id, 'slug' => $slug, 'path' => '/article/' . $slug];
};
$http = static function (string $url, array $o = []): array {
    $c = curl_init($url);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]
        + (isset($o['cookie']) ? [CURLOPT_COOKIEFILE => $o['cookie'], CURLOPT_COOKIEJAR => $o['cookie']] : [])
        + (isset($o['post']) ? [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($o['post'])] : []));
    $b = (string) curl_exec($c);
    $code = (int) curl_getinfo($c, CURLINFO_HTTP_CODE);
    curl_close($c);
    return [$code, $b];
};
$page = static fn (string $p): string => $http($base . $p)[1];
$ld = static function (string $html): array {
    $out = [];
    preg_match_all('#<script type="application/ld\+json"[^>]*>(.*?)</script>#s', $html, $m);
    foreach ($m[1] as $b) { $j = json_decode($b, true); foreach ((array) ($j['@graph'] ?? [$j]) as $n) { $out[] = $n; } }
    return $out;
};

try {
    foreach (array_keys(Config::FEATURES) as $f) { Settings::set('ax_' . $f, Config::FEATURES[$f][2] ? '1' : '0'); }
    Settings::set('ap_show_breaking', '1');

    // ------------------------------------------------------------ settings inheritance
    $check(Config::effective([])['share'] === true, 'system default: share on');
    Settings::set('ax_share', '0');
    $check(Config::effective([])['share'] === false, 'site setting overrides the default');
    $check(Config::effective(['share' => 'on'])['share'] === true && Config::effective(['progress' => 'off'])['progress'] === false, 'story setting overrides the site setting');
    Settings::set('ax_share', '1');
    Settings::set('ax_channel', '1');
    Settings::set('ax_channel_whatsapp', '');
    Settings::set('ax_channel_telegram', '');
    $check(Config::effective([])['channel'] === false, 'channel box stays off without a channel address');
    $check(!Config::validChannel('whatsapp', 'https://evil.example/channel/x') && Config::validChannel('whatsapp', 'https://whatsapp.com/channel/0029VaAbCdEfGhIjKlMn') && Config::validChannel('telegram', 'https://t.me/ridhutimes') && !Config::validChannel('telegram', 'javascript:alert(1)'), 'only official channel addresses');
    $check(Config::save(['f' => ['channel' => '1'], 'ax_channel_whatsapp' => 'https://example.com/x']) !== [], 'settings: an unofficial channel link is refused');

    // ------------------------------------------------------------ editor input
    [$x, $c, $e] = Extras::fromPost(['ax' => ['audio' => 'off', 'bogus' => 'on', 'share' => 'maybe'], 'ax_take' => ['One', '', 'Two', str_repeat('x', 230), 'Four', 'Five', 'Six'],
        'ax_audio_url' => 'javascript:alert(1)', 'ax_ads_off' => ['in_article', 'nope'], 'ax_cor' => [['title' => 'T', 'at' => date('Y-m-d\TH:i', time() + 86400), 'kind' => 'x'], ['title' => '', 'body' => '']]], $admin);
    $check($x['settings'] === ['audio' => 'off'], 'only known switches with on / off are kept');
    $check(count($x['takeaways']) === 5 && $e !== [], 'takeaways: at most five, empty lines dropped, too long reported');
    $check(count(array_filter($e, static fn ($m) => str_contains($m, 'Recorded audio'))) === 1, 'audio address must be an https:// or library audio file');
    $check($x['ads_off'] === ['in_article'], 'ad placements: unknown names dropped');
    $check(count($c) === 1 && $c[0]['kind'] === 'update' && count(array_filter($e, static fn ($m) => str_contains($m, 'future'))) === 1, 'corrections: empty rows ignored, future time refused, unknown type becomes Update');
    [$x2] = Extras::fromPost(['ax_take' => ['Suggested point'], 'ax_take_suggested' => '1'], $admin);
    $check($x2['takeaways_reviewed'] === false, 'suggested takeaways are not reviewed until an editor ticks the check');

    // ------------------------------------------------------------ the story page
    $other = $mk('Other published story', '<p>Other story text.</p>');
    $draft = $mk('Draft story', '<p>Draft.</p>', ['status' => 'draft']);
    $words = '<p>' . implode('</p><p>', array_fill(0, 12, str_repeat('Word ', 40))) . '</p>';
    $content = '<p>Opening paragraph of the test story.</p><p>[read-also id="' . $other['id'] . '" title="Custom card headline" label="Courts"]</p><p>[read-also id="' . $draft['id'] . '"]</p><p>[read-also id="999999999"]</p>'
        . $words . '<figure class="media"><oembed url="https://www.youtube.com/watch?v=dQw4w9WgXcQ"></oembed></figure>'
        . '<figure class="media"><oembed url="https://twitter.com/x/status/1"></oembed></figure><p>Last paragraph.</p>';
    $content = App\Html::forStorage($content);              // stored exactly as the editor stores it
    $art = $mk('Kit test story about the city council', $content);
    $stats = View::readingStats($content);
    $check($stats['words'] === text_word_count('Opening paragraph of the test story. ' . str_repeat('Word ', 480) . ' Last paragraph.') && $stats['minutes'] === (int) ceil($stats['words'] / 200), 'reading time counts the story text only (no card shortcodes, no embeds)', json_encode($stats));
    Extras::save($art['id'], ['settings' => [], 'takeaways' => ['Council approved the budget.', 'Vote was 7 to 2.'], 'takeaways_reviewed' => true, 'audio_url' => '', 'ads_off' => []], [
        ['id' => 0, 'kind' => 'correction', 'title' => 'An earlier version gave the wrong vote count', 'body' => 'The vote was 7 to 2, not 6 to 3.', 'occurred_at' => date('Y-m-d H:i:s', time() - 1800), 'editor_id' => $admin, 'is_visible' => 1],
        ['id' => 0, 'kind' => 'update', 'title' => 'HIDDEN-ENTRY', 'body' => '', 'occurred_at' => date('Y-m-d H:i:s', time() - 600), 'editor_id' => $admin, 'is_visible' => 0],
    ], $admin);
    $mod = (string) Database::scalar('SELECT modified_at FROM articles WHERE id = :a', [':a' => $art['id']]);
    $check(strtotime($mod) > time() - 120, 'a visible correction moves the story\'s modified time (dateModified)');
    $p = $page($art['path']);
    $check(str_contains($p, 'class="ak-take"') && str_contains($p, 'Council approved the budget.') && str_contains($p, 'Vote was 7 to 2.'), 'key takeaways shown');
    $check(substr_count($p, 'class="ak-ra"') === 1 && str_contains($p, 'Custom card headline') && str_contains($p, 'Read also · Courts') && str_contains($p, 'href="' . article_url($other['slug']) . '"'), 'Read Also: one card for the published story with its custom headline and label');
    $check(!str_contains($p, '[read-also') && !str_contains($p, 'Draft story'), 'Read Also: unpublished, missing and raw shortcodes never show');
    $check(str_contains($p, 'class="ak-facade"') && !preg_match('#<iframe[^>]*youtube[^>]*>(?!.*</template>)#s', (string) preg_replace('#<template>.*?</template>#s', '', $p)) && str_contains($p, 'i.ytimg.com/vi/dQw4w9WgXcQ/hqdefault.jpg'), 'YouTube: click-to-load thumbnail, no iframe until the click');
    $check(str_contains($p, 'aspect-ratio:720 / 405'), 'video placeholder keeps the video\'s aspect ratio');
    $check(!str_contains($p, 'platform.twitter.com/widgets.js"></script>') && str_contains($p, 'data-embed-script="https://platform.twitter.com/widgets.js"') && str_contains($p, 'View this post on X'), 'X post: link stays, the X script loads only on request');
    $check(str_contains($p, 'id="corrections"') && str_contains($p, 'An earlier version gave the wrong vote count') && !str_contains($p, 'HIDDEN-ENTRY'), 'corrections log: visible entries only');
    $check((bool) preg_match('#<time datetime="[0-9T:+-]{25}" class="ak-rel" data-ts="\d+" data-abs="[^"]+" title="[^"]+">(\d+ (minute|hour)s? ago|Just now)</time>#', $p), 'relative time keeps the exact ISO time in datetime');
    $check(str_contains($p, 'min read') && str_contains($p, $stats['minutes'] . ' min read'), 'reading time shown (' . $stats['minutes'] . ' min)');
    $check(str_contains($p, 'class="ak-author"') && str_contains($p, 'Senior Correspondent') && str_contains($p, 'Covers:</span> Courts, Civic affairs') && str_contains($p, 'href="https://x.com/ashaverma"') && str_contains($p, 'All stories by Asha Verma'), 'author box from the author\'s record (role, expertise, profiles, archive)');
    $check(!str_contains($p, 'ak-author-cred') && !preg_match('/Ph\.?D|award/i', (string) preg_replace('#<script.*?</script>#s', '', substr($p, strpos($p, 'ak-author') ?: 0, 3000))), 'author box invents nothing (no credentials that were not entered)');
    $check(str_contains($p, 'class="ak-tools"') && str_contains($p, 'data-font="1"') && str_contains($p, 'class="ak-audio ak-wait" data-speech') && str_contains($p, 'not a recorded narration'), 'text size buttons and the speech player (hidden until the browser can speak)');
    $check(str_contains($p, 'class="read-progress"') && str_contains($p, 'js/article.js'), 'progress bar and article script');
    // page structure: every <div> closed once, and the sidebar still inside the two-column layout
    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="utf-8"?>' . $p);
    $side = (new DOMXPath($dom))->query('//aside[contains(@class,"dyn-side-col")]')->item(0);
    $check(substr_count($p, '<div') === substr_count($p, '</div>'), 'every <div> on the story page is closed exactly once', substr_count($p, '<div') . ' vs ' . substr_count($p, '</div>'));
    $check($side !== null && str_contains((string) $side->parentNode->getAttribute('class'), 'dyn-layout'), 'the sidebar sits in the two-column layout beside the story');
    $nodes = $ld($p);
    $types = array_column($nodes, '@type');
    $na = array_values(array_filter($nodes, static fn ($n) => ($n['@type'] ?? '') === 'NewsArticle'));
    $check(count($na) === 1 && count(array_keys($types, 'BreadcrumbList', true)) === 1, 'one NewsArticle and one BreadcrumbList', json_encode($types));
    $n = $na[0] ?? [];
    foreach (['headline', 'description', 'image', 'datePublished', 'dateModified', 'author', 'publisher', 'mainEntityOfPage', 'articleSection', 'keywords', 'wordCount', 'inLanguage'] as $k) {
        $check(!empty($n[$k]), "NewsArticle has $k");
    }
    $check(preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d$/', (string) ($n['datePublished'] ?? '')) === 1, 'ISO 8601 date with the site offset', (string) ($n['datePublished'] ?? ''));
    $check(($n['correction'][0]['@type'] ?? '') === 'CorrectionComment' && str_contains((string) $n['correction'][0]['text'], 'wrong vote count') && count($n['correction']) === 1, 'the visible correction is in NewsArticle (CorrectionComment); the update and the hidden entry are not');
    $person = array_values(array_filter($nodes, static fn ($x) => ($x['@type'] ?? '') === 'Person' && ($x['name'] ?? '') === 'Asha Verma'))[0] ?? [];
    $check(($person['jobTitle'] ?? '') === 'Senior Correspondent' && in_array('https://x.com/ashaverma', (array) ($person['sameAs'] ?? []), true) && (App\Authors::flush() ?? true) && ($person['url'] ?? '') === App\Seo::abs(author_url($tag . 'au')) && ($person['url'] ?? '') !== '', 'author Person from the record (jobTitle, sameAs, profile URL)');
    $bc = array_values(array_filter($nodes, static fn ($x) => ($x['@type'] ?? '') === 'BreadcrumbList'))[0]['itemListElement'] ?? [];
    $check(count($bc) >= 3 && array_column($bc, 'position') === range(1, count($bc)) && str_ends_with((string) end($bc)['item'], '/article/' . $art['slug']), 'breadcrumb: Home → category → story, positions 1…n, canonical URLs');
    $check(str_contains($p, 'max-image-preview:large') && str_contains($p, 'name="twitter:card" content="summary_large_image"') && str_contains($p, 'property="og:image"') && str_contains($p, 'rel="canonical" href="' . App\Seo::canonical(article_url($art['slug'])) . '"'), 'Discover metadata: max-image-preview:large, large X card, og:image, canonical');
    // per-story switches
    Extras::save($art['id'], ['settings' => ['share' => 'off', 'author_bio' => 'off', 'takeaways' => 'off', 'corrections' => 'off', 'progress' => 'off', 'audio' => 'off', 'font_controls' => 'off', 'read_also' => 'off', 'embed_facade' => 'off'], 'takeaways' => ['Council approved the budget.'], 'takeaways_reviewed' => true, 'audio_url' => '', 'ads_off' => []], array_map(static fn ($r) => array_intersect_key($r, array_flip(['id', 'kind', 'title', 'body', 'occurred_at', 'editor_id', 'is_visible'])) + ['body' => (string) $r['body']], Extras::corrections($art['id'], false)), $admin);
    $p = $page($art['path']);
    $check(!str_contains($p, 'class="card-share"') && !str_contains($p, 'class="ak-author"') && !str_contains($p, 'class="ak-take"') && !str_contains($p, 'id="corrections"') && !str_contains($p, 'class="read-progress"') && !str_contains($p, 'class="ak-tools"'), 'story overrides switch parts off');
    $check(!str_contains($p, 'class="ak-ra"') && !str_contains($p, '[read-also') && str_contains($p, '<iframe') && !str_contains($p, 'ak-facade'), 'Read Also and click-to-load off: shortcodes removed, embeds load normally');
    $check(!isset($ld($p)[0]) || !array_filter($ld($p), static fn ($x) => isset($x['correction'])), 'with the log hidden, corrections leave the structured data too');
    // unreviewed takeaways stay hidden
    Extras::save($art['id'], ['settings' => [], 'takeaways' => ['Machine suggestion'], 'takeaways_reviewed' => false, 'audio_url' => '/assets/uploads/test.mp3', 'ads_off' => ['after_article']], [], $admin);
    $p = $page($art['path']);
    $check(!str_contains($p, 'Machine suggestion'), 'unreviewed (suggested) takeaways are not published');
    $check(str_contains($p, '<audio controls preload="none" src="' . base_url('assets/uploads/test.mp3') . '"') && !str_contains($p, 'data-speech'), 'a recorded audio file replaces the computer voice');
    $check(!str_contains($p, 'id="corrections"'), 'deleting every entry removes the log');

    // ------------------------------------------------------------ ads: per-story placements, preview placeholders
    $adId = App\Ads::create(['title' => 'AK after', 'ad_type' => 'image', 'placement' => 'after_article', 'image' => '/assets/img/og-cover.jpg', 'is_active' => 1, 'min_height' => 90]);
    $ad2 = App\Ads::create(['title' => 'AK below title', 'ad_type' => 'image', 'placement' => 'below_title', 'image' => '/assets/img/og-cover.jpg', 'is_active' => 1, 'min_height' => 90]);
    $p = $page($art['path']);
    $check(!str_contains($p, 'data-ad="' . $adId . '"') && str_contains($p, 'data-ad="' . $ad2 . '"'), 'a story can switch off one placement, others stay');
    $check(str_contains($p, 'ad-slot-leaderboard') && str_contains($p, 'ad-slot-responsive') && str_contains($p, 'min-height:90px'), 'ad containers carry the placement classes and reserved height');
    App\Integrations\Render::reset();
    App\Integrations\Render::context('article', ['id' => $art['id']], [$cat], true);
    $pv = App\Integrations\Render::ad('below_title');
    $check(str_contains($pv, 'ad-preview') && str_contains($pv, 'AK below title') && !str_contains($pv, '<img'), 'preview: a labelled placeholder, never the real ad');
    App\Ads::delete($adId);
    App\Ads::delete($ad2);

    // ------------------------------------------------------------ channel box
    Settings::set('ax_channel_whatsapp', 'https://whatsapp.com/channel/0029VaAbCdEfGhIjKlMn');
    Settings::set('ax_channel_telegram', 'https://t.me/ridhutimes');
    Settings::set('ax_channel_position', 'after_content');
    Settings::set('ax_channel', '1');
    $p = $page($art['path']);
    $check(str_contains($p, 'class="ak-channel"') && str_contains($p, 'href="https://whatsapp.com/channel/0029VaAbCdEfGhIjKlMn"') && str_contains($p, 'href="https://t.me/ridhutimes"'), 'channel box with the official links');
    Settings::set('ax_channel_position', 'in_content');
    Settings::set('ax_channel_after', '3');
    $p = $page($art['path']);
    $bodyHtml = preg_match('#data-article-body>(.*?)</div>\s*<#s', $p, $bm) ? $bm[1] : '';
    $check(str_contains($bodyHtml, 'class="ak-channel"') && substr_count($p, 'class="ak-channel"') === 1, 'channel box inside the story, once');
    Settings::set('ax_channel', '0');

    // ------------------------------------------------------------ breaking ticker
    App\Cache::forget(Ticker::CACHE);
    $old = $mk('Old breaking story', '<p>Old.</p>', ['breaking' => 1, 'published' => date('Y-m-d H:i:s', time() - 3 * 86400)]);
    $p = $page('/');
    $check(!str_contains($p, 'class="bv-breaking is-live"'), 'a three-day-old breaking story does not make the ticker say “Breaking” (at most it is among the latest headlines)');
    [$row] = Ticker::clean(['headline' => 'AK ticker headline now', 'url' => '/article/' . $art['slug'], 'priority' => 500, 'is_active' => 1]);
    $tickerIds[] = Ticker::save($row, $admin);
    [$row] = Ticker::clean(['headline' => 'AK ticker ended', 'starts_at' => date('Y-m-d\TH:i', time() - 7200), 'ends_at' => date('Y-m-d\TH:i', time() - 3600), 'is_active' => 1]);
    $tickerIds[] = Ticker::save($row, $admin);
    [$row] = Ticker::clean(['headline' => 'AK ticker later', 'starts_at' => date('Y-m-d\TH:i', time() + 3600), 'is_active' => 1]);
    $tickerIds[] = Ticker::save($row, $admin);
    $check(Ticker::clean(['headline' => 'x', 'url' => 'javascript:alert(1)'])[1] !== [] && Ticker::clean(['headline' => 'x', 'starts_at' => '2026-01-02T10:00', 'ends_at' => '2026-01-01T10:00'])[1] !== [], 'ticker: unsafe link and end before start refused');
    $p = $page('/');
    $check(str_contains($p, 'AK ticker headline now') && !str_contains($p, 'AK ticker ended') && !str_contains($p, 'AK ticker later'), 'ticker: only headlines inside their time window');
    $check(str_contains($p, 'class="bv-breaking is-live"') && str_contains($p, 'class="bv-br-close"') && str_contains($p, 'rt-ticker-closed'), 'ticker: breaking label, close button, no-shift restore of the choice');

    // ------------------------------------------------------------ the editor over HTTP (admin)
    $pw = 'Ak-Admin-' . bin2hex(random_bytes(4)) . '!A1';
    Database::execute("INSERT INTO users (name, email, username, password_hash, role, status, created_at) VALUES ('AK Admin', :e, :u, :h, 'admin', 'active', NOW())",
        [':e' => $tag . 'a@test.invalid', ':u' => $tag . 'ad', ':h' => password_hash($pw, PASSWORD_DEFAULT)]);
    $tmpAdmin = Database::lastInsertId();
    $jar = tempnam(sys_get_temp_dir(), 'akjar');
    [, $lp] = $http($base . '/admin/login.php', ['cookie' => $jar]);
    preg_match('/name="_csrf" value="([^"]+)"/', $lp, $tm);
    $http($base . '/admin/login.php', ['cookie' => $jar, 'post' => ['_csrf' => $tm[1] ?? '', 'identifier' => $tag . 'ad', 'password' => $pw]]);
    [$c, $ed] = $http($base . '/admin/article-edit.php?id=' . $art['id'], ['cookie' => $jar]);
    $check($c === 200 && str_contains($ed, 'Article experience &amp; engagement') && str_contains($ed, 'name="ax[audio]"') && str_contains($ed, 'Site setting (on)') && str_contains($ed, 'data-cor-tpl'), 'editor shows the Article experience section with inheritance');
    // save through the real form: take every field of the form, then change the kit fields
    preg_match('/name="_csrf" value="([^"]+)"/', $ed, $tm);
    $form = ['_csrf' => $tm[1] ?? '', 'wf_action' => 'save', 'title' => 'Kit test story about the city council', 'content' => $content, 'category_id' => $cat, 'categories' => [$cat], 'author_id' => $author,
             'slug' => $art['slug'], 'subtitle' => 'Summary of the test story.', 'featured_image' => '/assets/img/og-cover.jpg', 'image_alt' => 'A test picture', 'type' => 'article',
             'ax' => ['share' => 'off'], 'ax_take' => ['Editor point one', 'Editor point two'], 'ax_cor' => [['kind' => 'clarification', 'title' => 'Clarified the venue', 'at' => date('Y-m-d\TH:i', time() - 60), 'editor' => $admin, 'visible' => '1']]];
    $http($base . '/admin/article-edit.php?id=' . $art['id'], ['cookie' => $jar, 'post' => $form]);
    $xx = Extras::load($art['id']);
    $cc = Extras::corrections($art['id'], false);
    $check($xx['settings'] === ['share' => 'off'] && $xx['takeaways'] === ['Editor point one', 'Editor point two'] && count($cc) === 1 && $cc[0]['kind'] === 'clarification', 'saving the story saves switches, takeaways and corrections', json_encode([$xx, count($cc)]));
    $form['_csrf'] = 'bad';
    $form['ax_take'] = ['Should not save'];
    $http($base . '/admin/article-edit.php?id=' . $art['id'], ['cookie' => $jar, 'post' => $form]);
    $check(Extras::load($art['id'])['takeaways'] === ['Editor point one', 'Editor point two'], 'a save without the right CSRF token changes nothing');
    [$c, $sp] = $http($base . '/admin/article-experience.php', ['cookie' => $jar]);
    $check($c === 200 && str_contains($sp, 'Components on story pages'), 'Settings → Article Experience opens for an admin');
    @unlink($jar);

    // ------------------------------------------------------------ sitemaps unchanged
    $news = $page('/news-sitemap.xml');
    $check(substr_count($news, '/article/' . $art['slug'] . '<') === 1 || !str_contains($news, '<urlset') || substr_count($news, $art['slug']) <= 1, 'news sitemap lists the story at most once');
} catch (Throwable $e) {
    $check(false, 'unexpected error', $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ($saved as $k => $v) {
        $v === null ? Database::execute('DELETE FROM settings WHERE setting_key = :k', [':k' => $k]) : Settings::set($k, $v);
    }
    foreach ($tickerIds as $t) { Database::execute('DELETE FROM breaking_items WHERE id = :i', [':i' => $t]); }
    foreach ($made as $id) { Database::execute('DELETE FROM articles WHERE id = :a', [':a' => $id]); }
    Database::execute('DELETE FROM users WHERE id IN (:a, :b)', [':a' => $author, ':b' => $tmpAdmin]);
    Database::execute("DELETE FROM integration_log WHERE area = 'ad' AND summary LIKE '%AK %'");
    Database::execute("DELETE FROM login_attempts WHERE ip = '127.0.0.1'");
    App\Cache::forget(Ticker::CACHE);
    Settings::flush();
    echo "Settings restored, test data removed.\n";
}
echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
