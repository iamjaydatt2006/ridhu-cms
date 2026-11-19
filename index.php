<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

use App\Articles;
use App\Categories;

/* ---------- Category sections: Admin → Appearance → Homepage (order, visibility, story count,
   automatic = newest in the category, manual = hand-picked story ids). Defaults reproduce the
   original layout. Sub-categories are never used here.
   type: lead = lead + headline list, grid3 = three pictured + headlines, pair = two half-width blocks,
   list = headline list. ---------- */
$mainPlan = array_values(array_filter(App\Appearance::homeBlocks(), static fn (array $b): bool => $b['visible']));

$buildSections = static function (array $plan): array {
    $out = [];
    foreach ($plan as $b) {
        $secs = [];
        foreach ($b['cats'] as $n => $slug) {
            $cat = Categories::findBySlug($slug);
            if ($cat === null || !empty($cat['parent_id']) || (int) ($cat['is_active'] ?? 1) !== 1) {
                continue;
            }
            $items = $b['source'] === 'manual' && $n === 0 && $b['ids'] !== []
                ? Articles::byIds($b['ids'])
                : Articles::byCategory((int) $cat['id'], $b['limit'], 0, false);
            if ($items !== []) {
                if (($b['title'] ?? '') !== '' && $n === 0) { $cat['name'] = $b['title']; }
                $secs[] = ['cat' => $cat, 'items' => array_slice($items, 0, $b['limit'])];
            }
        }
        if ($secs !== []) {
            $out[] = ['type' => $b['type'] === 'pair' && count($secs) < 2 ? 'grid3' : $b['type'], 'secs' => $secs];
        }
    }
    return $out;
};

/* ---------- Homepage data bundle (cached 60s — this is the bulk of the page's
   DB work: featured/latest/most-read + the category-section queries).
   A news homepage tolerates up-to-60s staleness; the cache fails open,
   so an unwritable storage/ dir just means every request recomputes. ---------- */
$home = App\Cache::remember('home_data_v5_' . substr(sha1((string) json_encode($mainPlan)), 0, 12), 60, static function () use ($mainPlan, $buildSections): array {
    return [
        'featured'  => Articles::featured(6),
        'latestAll' => Articles::latest(26),
        'mostRead'  => Articles::mostRead(8),
        'mainSecs'  => $buildSections($mainPlan),
    ];
});
$featured  = $home['featured'];
$latestAll = $home['latestAll'];
$mostRead  = $home['mostRead'];
$mainSecs  = $home['mainSecs'];

/* ---------- Hero + rails (cheap in-memory derivations from the cached data) ---------- */
$lead = $featured[0] ?? ($latestAll[0] ?? null);
$pool = array_values(array_filter($latestAll, static fn ($a) => (int) $a['id'] !== (int) ($lead['id'] ?? -1)));

if ($mostRead === []) {
    $mostRead = array_slice($latestAll, 0, 8);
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
<?php if (App\Appearance::on('ap_home_top')): ?>
<div class="wrap">
  <?php home_part('top', ['lead' => $lead, 'pool' => $pool]); ?>
</div>
<?php endif; ?>

<?php if ($adHtml = ad_slot('below_hero', '970x90')): ?><aside class="wrap tp-ad" aria-label="Advertisement below the top stories"><div class="lbl" aria-hidden="true">Advertisement</div><?= $adHtml ?></aside><?php endif; ?>

<!-- CATEGORY BLOCKS (main categories) + right column -->
<div class="wrap">
  <div class="hm-layout<?= App\Appearance::on('ap_home_sidebar') ? '' : ' hm-layout--full' ?>">
    <div class="hm-main">
      <?php foreach ($mainSecs as $i => $grp): ?>
        <?php if ($grp['type'] === 'pair'): ?>
          <div class="hm-pair">
            <?php foreach ($grp['secs'] as $sec): home_part('section', ['cat' => $sec['cat'], 'items' => $sec['items'], 'layout' => 'half']); endforeach; ?>
          </div>
        <?php else: ?>
          <?php home_part('section', ['cat' => $grp['secs'][0]['cat'], 'items' => $grp['secs'][0]['items'], 'layout' => $grp['type']]); ?>
        <?php endif; ?>
        <?php if ($i === 1 && ($a = ad_slot('home_mid_1'))): ?><aside class="tp-ad" aria-label="Advertisement between sections"><div class="lbl" aria-hidden="true">Advertisement</div><?= $a ?></aside><?php endif; ?>
        <?php if ($i === 4 && ($a = ad_slot('home_mid_2'))): ?><aside class="tp-ad" aria-label="Second advertisement between sections"><div class="lbl" aria-hidden="true">Advertisement</div><?= $a ?></aside><?php endif; ?>
      <?php endforeach; ?>
    </div>
    <?php if (App\Appearance::on('ap_home_sidebar')) { home_part('sidebar', ['items' => $mostRead]); } ?>
  </div>
</div>
<?php if ($a = ad_slot('home_mid_3')): ?><aside class="wrap tp-ad" aria-label="Advertisement above web stories"><div class="lbl" aria-hidden="true">Advertisement</div><?= $a ?></aside><?php endif; ?>

<!-- WEB STORIES -->
<?php if (App\Appearance::on('ap_home_stories')): ?>
<div class="wrap">
  <?php home_part('visual_stories', ['items' => array_slice($latestAll, 0, 10)]); ?>
</div>
<?php endif; ?>
<?php if ($a = ad_slot('footer')): ?><aside class="wrap tp-ad" aria-label="Advertisement above the footer"><div class="lbl" aria-hidden="true">Advertisement</div><?= $a ?></aside><?php endif; ?>
<?php require __DIR__ . '/includes/partials/footer.php';
