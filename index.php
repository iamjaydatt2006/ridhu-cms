<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

use App\Articles;
use App\Categories;

/* ---------- Category block plan: main (top-level) categories only, in this order.
   Sub-categories are never used on the home page, and a block lists only its own category's stories.
   type: lead = lead + headline list, grid3 = three pictured + three headlines, pair = two half-width blocks side by side. ---------- */
$mainPlan = [
    ['lead',  ['india']],
    ['grid3', ['world']],
    ['pair',  ['politics', 'crime']],
    ['grid3', ['sports']],
    ['grid3', ['entertainment']],
    ['pair', ['business', 'spiritual']],
    ['pair', ['education-career', 'opinion']],
];

$buildSections = static function (array $plan): array {
    $out = [];
    foreach ($plan as [$type, $slugs]) {
        $secs = [];
        foreach ($slugs as $slug) {
            $cat = Categories::findBySlug($slug);
            if ($cat === null || !empty($cat['parent_id']) || (int) ($cat['is_active'] ?? 1) !== 1) {
                continue;
            }
            $items = Articles::byCategory((int) $cat['id'], 6, 0, false);
            if ($items !== []) {
                $secs[] = ['cat' => $cat, 'items' => $items];
            }
        }
        if ($secs !== []) {
            $out[] = ['type' => $type, 'secs' => $secs];
        }
    }
    return $out;
};

/* ---------- Homepage data bundle (cached 60s — this is the bulk of the page's
   DB work: featured/latest/most-read + the category-section queries).
   A news homepage tolerates up-to-60s staleness; the cache fails open,
   so an unwritable storage/ dir just means every request recomputes. ---------- */
$home = App\Cache::remember('home_data_v4', 60, static function () use ($mainPlan, $buildSections): array {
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
<h1 class="sr-only"><?= e(setting('site_name', 'Blue Tick News')) ?> — Latest News on India, World, Business, Sports & Entertainment</h1>

<!-- TOP BAND: left headlines · lead story + rows · ad + "Just In" -->
<div class="wrap">
  <?php home_part('top', ['lead' => $lead, 'pool' => $pool]); ?>
</div>

<?php if ($adHtml = ad_slot('below_hero', '970x90')): ?><div class="wrap tp-ad"><div class="lbl">Advertisement</div><?= $adHtml ?></div><?php endif; ?>

<!-- CATEGORY BLOCKS (main categories) + right column -->
<div class="wrap">
  <div class="hm-layout">
    <div class="hm-main">
      <?php foreach ($mainSecs as $i => $grp): ?>
        <?php if ($grp['type'] === 'pair'): ?>
          <div class="hm-pair">
            <?php foreach ($grp['secs'] as $sec): home_part('section', ['cat' => $sec['cat'], 'items' => $sec['items'], 'layout' => 'half']); endforeach; ?>
          </div>
        <?php else: ?>
          <?php home_part('section', ['cat' => $grp['secs'][0]['cat'], 'items' => $grp['secs'][0]['items'], 'layout' => $grp['type']]); ?>
        <?php endif; ?>
        <?php if ($i === 1 && ($a = ad_slot('home_mid_1'))): ?><div class="tp-ad"><div class="lbl">Advertisement</div><?= $a ?></div><?php endif; ?>
        <?php if ($i === 4 && ($a = ad_slot('home_mid_2'))): ?><div class="tp-ad"><div class="lbl">Advertisement</div><?= $a ?></div><?php endif; ?>
      <?php endforeach; ?>
    </div>
    <?php home_part('sidebar', ['items' => $mostRead]); ?>
  </div>
</div>
<?php if ($a = ad_slot('home_mid_3')): ?><div class="wrap tp-ad"><div class="lbl">Advertisement</div><?= $a ?></div><?php endif; ?>

<!-- WEB STORIES -->
<div class="wrap">
  <?php home_part('visual_stories', ['items' => array_slice($latestAll, 0, 10)]); ?>
</div>
<?php if ($a = ad_slot('footer')): ?><div class="wrap tp-ad"><div class="lbl">Advertisement</div><?= $a ?></div><?php endif; ?>
<?php require __DIR__ . '/includes/partials/footer.php';
