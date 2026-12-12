<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

if (PHP_SAPI !== 'cli' && in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    $reqUri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
    $reqPath = (string) parse_url($reqUri, PHP_URL_PATH);
    if (preg_match('#/index\.php$#i', $reqPath)) {
        $qs = (string) parse_url($reqUri, PHP_URL_QUERY);
        redirect(rtrim(base_url(), '/') . '/' . ($qs !== '' ? '?' . $qs : ''), 301);
    }
}

use App\Articles;
use App\Categories;

App\PageCache::depend('home');   // dropped when a visible story changes (StoryInvalidation)

/* ---------- Category sections: the major sections each get a block, every other menu category is grouped in
   "More Beats" (a beats block with no categories = every active "Show in menu" category without a block of its own).
   A block whose category does not exist, or has no story to show, is left out. Sub-categories are never used here.
   type: lead = lead + headline list, grid3 = three pictured + headlines, beats = several categories side by side. ---------- */
$mainPlan = [
    ['type' => 'lead',  'cats' => ['india'],            'limit' => 6],
    ['type' => 'grid3', 'cats' => ['world'],            'limit' => 6],
    ['type' => 'grid3', 'cats' => ['sports'],           'limit' => 6],
    ['type' => 'grid3', 'cats' => ['entertainment'],    'limit' => 6],
    ['type' => 'grid3', 'cats' => ['business'],         'limit' => 6],
    ['type' => 'grid3', 'cats' => ['education-career'], 'limit' => 6],
    ['type' => 'beats', 'cats' => [],                   'limit' => 3, 'title' => 'More Beats'],
];

$buildSections = static function (array $plan): array {
    $out = [];
    // "More Beats" without chosen categories: every active menu category that has no block of its own, in order
    $taken = [];
    foreach ($plan as $b) {
        if ($b['type'] !== 'beats') {
            foreach ($b['cats'] as $slug) { $taken[$slug] = true; }
        }
    }
    foreach ($plan as $b) {
        if ($b['type'] === 'beats' && $b['cats'] === []) {
            $b['cats'] = array_values(array_filter(array_map(static fn (array $c): string => (string) $c['slug'], Categories::menu()), static fn (string $s): bool => !isset($taken[$s])));
        }
        $secs = [];
        foreach ($b['cats'] as $n => $slug) {
            $cat = Categories::findBySlug($slug);
            if ($cat === null || !empty($cat['parent_id']) || (int) ($cat['is_active'] ?? 1) !== 1) {
                continue;
            }
            // read extra stories: the page shows each story once (index.php), so a block whose
            // newest stories are already in the top band continues with the next ones of its category
            $items = Articles::byCategory((int) $cat['id'], $b['limit'] + 40, 0, false);
            if ($items !== []) {
                if (($b['title'] ?? '') !== '' && $n === 0 && $b['type'] !== 'beats') { $cat['name'] = $b['title']; }
                $secs[] = ['cat' => $cat, 'items' => $items, 'limit' => (int) $b['limit']];
            }
        }
        if ($secs !== []) {
            $out[] = ['type' => $b['type'], 'secs' => $secs, 'title' => (string) ($b['title'] ?? '') !== '' ? (string) $b['title'] : 'More Beats'];
        }
    }
    return $out;
};

/* ---------- Homepage data bundle (cached 60s — this is the bulk of the page's
   DB work: featured/latest + the category-section queries).
   A news homepage tolerates up-to-60s staleness; the cache fails open,
   so an unwritable storage/ dir just means every request recomputes.
   Every key starts with "home_data_": Cache::forgetHome() drops them when a story changes. ---------- */
$home = App\Cache::remember('home_data_v7_' . substr(sha1((string) json_encode($mainPlan)), 0, 12), 60, static function () use ($mainPlan, $buildSections): array {
    return [
        'featured'  => Articles::featured(6),
        'latestAll' => Articles::latest(80),     // the top band's pool: its columns take what fits (App\Layout\Picker)
        'mainSecs'  => $buildSections($mainPlan),
    ];
});
$featured  = $home['featured'];
$latestAll = $home['latestAll'];

/* ---------- Distribution (in memory, from the cached data): every story appears once on the page, in reading
   order; side-by-side columns get about the same height of content instead of a fixed number of stories. ---------- */
$pick = new App\Layout\Picker();
$lead = $featured[0] ?? ($latestAll[0] ?? null);
$top  = ['lead' => $lead, 'rows' => [], 'left' => [], 'justIn' => [], 'ad' => '', 'justInSpare' => [], 'leftSpare' => []];
if ($lead !== null) {
    $pick->mark([$lead]);
    $avail = count($pick->available($latestAll));
    // the centre's story rows set the band's height; with few stories the rows give way so the side columns get some
    $top['rows'] = $pick->take($latestAll, $avail >= 18 ? 6 : intdiv($avail, 3));
    $centreH = App\Layout\Fit::lead($lead, story_dek($lead, 34))
        + App\Layout\Picker::height($top['rows'], static fn (array $a): float => App\Layout\Fit::row($a, story_dek($a, 24) !== ''));
    $top['left'] = $pick->fill($latestAll, $centreH, static fn (array $a, int $i): float => App\Layout\Fit::brief($a, $i === 0));
    $top['ad'] = (string) ad_slot('sidebar_300x250', '300x250');
    $top['justIn'] = $pick->fill($latestAll, $centreH - ($top['ad'] !== '' ? App\Layout\Fit::AD_BOX : 0) - App\Layout\Fit::WIDGET,
        static fn (array $a): float => App\Layout\Fit::timeline($a));
} elseif ($lead !== null) {
    $pick->mark([$lead]);
}

/* trailing "More Beats" blocks render full-width below .hm-layout (like Web Stories) so they do not elongate the
   main column beside an exhausted sidebar; reserve each active beat's lead story first so none disappears. */
$mainGroups    = $home['mainSecs'];
$tailBeatPlans = [];
while ($mainGroups !== [] && ($mainGroups[array_key_last($mainGroups)]['type'] ?? '') === 'beats') {
    array_unshift($tailBeatPlans, array_pop($mainGroups));
}

/* category blocks: stories not shown above */
$mainSecs = [];
foreach ($mainGroups as $grp) {
    $secs = [];
    foreach ($grp['secs'] as $sec) {
        $items = $pick->take($sec['items'], $sec['limit']);
        $pick->mark($items);
        if ($items !== []) {
            $secs[] = ['cat' => $sec['cat'], 'items' => $items];
        }
    }
    if ($secs !== []) {
        $mainSecs[] = ['type' => $grp['type'] === 'pair' && count($secs) < 2 ? 'grid3' : $grp['type'], 'secs' => $secs, 'title' => $grp['title'] ?? ''];
    }
}

$tailBeatDraft = [];
foreach ($tailBeatPlans as $ti => $grp) {
    $secs = [];
    foreach ($grp['secs'] as $si => $sec) {
        $leadBeat = $pick->take($sec['items'], 1);
        $pick->mark($leadBeat);
        if ($leadBeat !== []) {
            $secs[$si] = ['cat' => $sec['cat'], 'lead' => $leadBeat, 'pool' => $sec['items'], 'limit' => (int) $sec['limit']];
        }
    }
    if ($secs !== []) {
        $tailBeatDraft[$ti] = ['title' => $grp['title'] ?? '', 'secs' => $secs];
    }
}

/* the right column beside the blocks: widgets up to the blocks' height */
$sideAds = [];
foreach (['home_box_1', 'home_box_2'] as $slot) {
    if (($h = ad_slot($slot, '300x250')) !== '') {
        $sideAds[] = $h;
    }
}
$midAds = array_filter([1 => ad_slot('home_mid_1'), 4 => ad_slot('home_mid_2')], static fn (string $h): bool => $h !== '');
// An advertisement "between sections" stands between two sections: after the last one it would sit right above the next
// banner (above web stories, above the footer) and two advertisements would follow each other.
$sectionFollows = static fn (int $i): bool => $i < count($mainSecs) - 1;
$mainH = 0.0;
foreach ($mainSecs as $i => $grp) {
    $mainH += ($grp['type'] === 'beats' ? App\Layout\Fit::beats($grp['secs']) : App\Layout\Fit::homeSection($grp['type'], $grp['secs'][0]['items'])) + (isset($midAds[$i]) ? 160 : 0);
}
$sideWidgets = App\Layout\Widgets::build($pick, $mainH - count($sideAds) * App\Layout\Fit::AD_BOX);

$tailBeats = [];
foreach ($tailBeatDraft as $grp) {
    $secs = [];
    foreach ($grp['secs'] as $sec) {
        $extraNeed = max(0, $sec['limit'] - count($sec['lead']));
        $more = $pick->take($sec['pool'], $extraNeed);
        $pick->mark($more);
        $secs[] = ['cat' => $sec['cat'], 'items' => array_merge($sec['lead'], $more)];
    }
    if ($secs !== []) {
        $tailBeats[] = ['secs' => $secs, 'title' => $grp['title']];
    }
}

/* Spares for the top band's side columns: the estimates above are within about one item, the real heights depend on
   the fonts and the browser. Stories that no section of the page uses go to each side column hidden; assets/js/main.js
   shows them, one by one, only while that column is shorter than the centre. Chosen last, so they never take a story
   from a section below and never repeat one. "Just In" stays in time order: only stories older than its last line. */
if ($top['justIn'] !== [] || $top['left'] !== []) {
    $rest = $pick->available($latestAll);
    $lastJust = $top['justIn'] !== [] ? (int) strtotime((string) end($top['justIn'])['published_at']) : 0;
    $older = array_values(array_filter($rest, static fn (array $a): bool => (int) strtotime((string) $a['published_at']) <= $lastJust));
    $top['justInSpare'] = $top['justIn'] !== [] ? $pick->take($older, 4) : [];
    $top['leftSpare'] = $top['left'] !== [] ? $pick->take($rest, 3) : [];
}

/** Render a home partial with an isolated variable scope. */
function home_part(string $name, array $vars = []): void
{
    $file = __DIR__ . '/includes/partials/home/' . $name . '.php';
    if (!is_file($file)) {
        return;
    }
    extract($vars, EXTR_OVERWRITE);
    include $file;
}

/* ---------- SEO ---------- */
$meta = App\Seo::forHome();

require __DIR__ . '/includes/partials/header.php';
?>
<h1 class="sr-only"><?= e(site_name()) ?><?= trim((string) setting('site_tagline', '')) !== '' ? ' — ' . e((string) setting('site_tagline', '')) : '' ?></h1>

<!-- TOP BAND: left headlines · lead story + rows · ad + "Just In" -->
<div class="wrap">
  <?php home_part('top', $top); ?>
</div>

<?php if ($adHtml = ad_slot('below_hero', '970x90')): ?><aside class="wrap tp-ad" aria-label="Advertisement below the top stories"><div class="lbl" aria-hidden="true">Advertisement</div><?= $adHtml ?></aside><?php endif; ?>

<!-- CATEGORY BLOCKS (main categories) + right column -->
<?php $hasSide = $sideWidgets !== [] || $sideAds !== []; /* nothing for the right column: the blocks take the full width */ ?>
<?php if ($mainSecs !== [] || $hasSide): ?>
<div class="wrap">
  <div class="hm-layout<?= $hasSide ? '' : ' hm-layout--full' ?>">
    <div class="hm-main">
      <?php foreach ($mainSecs as $i => $grp): ?>
        <?php if ($grp['type'] === 'beats'): ?>
          <?php home_part('beats', ['beats' => $grp['secs'], 'title' => $grp['title']]); ?>
        <?php elseif ($grp['type'] === 'pair'): ?>
          <div class="hm-pair">
            <?php foreach ($grp['secs'] as $sec): home_part('section', ['cat' => $sec['cat'], 'items' => $sec['items'], 'layout' => 'half']); endforeach; ?>
          </div>
        <?php else: ?>
          <?php home_part('section', ['cat' => $grp['secs'][0]['cat'], 'items' => $grp['secs'][0]['items'], 'layout' => $grp['type']]); ?>
        <?php endif; ?>
        <?php if (isset($midAds[$i]) && ($sectionFollows($i) || $tailBeats !== [])): ?><aside class="tp-ad" aria-label="<?= $i === 1 ? 'Advertisement between sections' : 'Second advertisement between sections' ?>"><div class="lbl" aria-hidden="true">Advertisement</div><?= $midAds[$i] ?></aside><?php endif; ?>
      <?php endforeach; ?>
    </div>
    <?php if ($hasSide) { home_part('sidebar', ['widgets' => $sideWidgets, 'ads' => $sideAds]); } ?>
  </div>
</div>
<?php endif; ?>
<?php if ($tailBeats !== []): ?>
<div class="wrap">
  <?php foreach ($tailBeats as $ti => $grp): ?>
    <?php home_part('beats', ['beats' => $grp['secs'], 'title' => $grp['title']]); ?>
    <?php if ($ti === 0 && count($mainSecs) <= 4 && isset($midAds[4]) && count($tailBeats) > 1): ?><aside class="tp-ad" aria-label="Second advertisement between sections"><div class="lbl" aria-hidden="true">Advertisement</div><?= $midAds[4] ?></aside><?php endif; ?>
  <?php endforeach; ?>
</div>
<?php endif; ?>
<?php
/* WEB STORIES: published Web Stories only (never articles). The strip is left out with fewer than four stories; the
   advertisement placed above it ("home_mid_3") and the wrapper go with it, so no banner lands on the footer banner and
   no empty block is left. */
ob_start();
home_part('visual_stories');
$storiesHtml = trim((string) ob_get_clean());
?>
<?php if ($storiesHtml !== ''): ?>
<?php if ($a = ad_slot('home_mid_3')): ?><aside class="wrap tp-ad" aria-label="Advertisement above web stories"><div class="lbl" aria-hidden="true">Advertisement</div><?= $a ?></aside><?php endif; ?>
<div class="wrap">
  <?= $storiesHtml ?>
</div>
<?php endif; ?>
<?php require __DIR__ . '/includes/partials/footer.php';
