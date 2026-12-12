<?php declare(strict_types=1); ?>
<?php
/**
 * Home right column beside the category blocks: editorial widgets (App\Layout\Widgets: Most Read, Trending News,
 * Latest Updates, Popular Articles, Editor's Picks; only those with stories) and box ads.
 * INPUTS: $widgets (Widgets::build), $ads (advertisement HTML, only placements that show something)
 */
$widgets = $widgets ?? [];
$ads     = array_values($ads ?? []);
$first   = array_shift($ads);
if (count($widgets) < 2) {
    $ads = [];                 // the second box would stand directly under the first: one banner per spot
}
?>
<aside class="hm-side" aria-label="More stories">
<?php $variant = 'home'; $all = $widgets; $widgets = array_slice($all, 0, 1); require __DIR__ . '/../side-widgets.php'; ?>
<?php if ($first !== null): ?>
  <div class="ad-box"><span class="ad-label">Advertisement</span><?= $first ?></div>
<?php endif; ?>
<?php $widgets = array_slice($all, 1); require __DIR__ . '/../side-widgets.php'; ?>
<?php foreach ($ads as $adHtml): ?>
  <div class="ad-box"><span class="ad-label">Advertisement</span><?= $adHtml ?></div>
<?php endforeach; ?>
</aside>
