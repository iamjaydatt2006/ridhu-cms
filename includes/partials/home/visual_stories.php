<?php declare(strict_types=1); ?>
<?php
/**
 * Homepage "Visual Stories": published Web Stories only (App\WebStories::viewable: table web_stories, status
 * 'published', publish time reached, at least one visible page; drafts, pending, scheduled and archived stories are
 * excluded by the query), with
 * their own cover (WebStories::cardImage) and address (/web-stories/{slug}). News articles never appear here: with
 * fewer published stories than the minimum (Appearance → Homepage) the section is not shown at all. A "Trending" row follows when at least three viewed stories are
 * not already in the first row.
 */

$ws = \App\WebStories::viewable(12);   // published and openable (a story with no visible page would be a dead link)
// a row of one or two posters looks unfinished: the strip appears from Appearance → Homepage → "shown from" stories
// (default 4); /web-stories/ always lists every story
if ($ws === [] || count($ws) < max(1, (int) App\Appearance::get('ap_home_stories_min'))) {
    return;
}
$stripStories = $ws;
$stripTitle   = 'Visual Stories';
$stripId      = 'sec-web-stories';
require __DIR__ . '/../story-strip.php';
// "Trending" lists only stories the row above does not show (never the same posters twice)
$shown = array_flip(array_map(static fn (array $s): int => (int) $s['id'], $ws));
$tr = array_values(array_filter(\App\WebStories::trending(8), static fn (array $s): bool => !isset($shown[(int) $s['id']]) && \App\WebStories::visiblePages($s) !== []));
if (count($tr) >= 3) {
    $stripStories = $tr; $stripTitle = 'Trending Visual Stories'; $stripId = 'sec-trending-stories';
    require __DIR__ . '/../story-strip.php';
}
