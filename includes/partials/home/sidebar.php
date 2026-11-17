<?php declare(strict_types=1); ?>
<?php
/**
 * Home right column below the top band: numbered "Most Read" list and box ads.
 * INPUT: $items (articles)
 */
$items = array_slice(array_values($items ?? []), 0, 8);
?>
<aside class="hm-side" aria-label="Most read">
<?php if ($items !== []): ?>
  <section class="widget">
    <h2 class="widget-title">Most Read</h2>
    <ol class="rank-list">
<?php foreach ($items as $a): ?>
      <li><a href="<?= e(article_url($a['slug'])) ?>"><?= e($a['title']) ?></a></li>
<?php endforeach; ?>
    </ol>
  </section>
<?php endif; ?>
<?php foreach (['home_box_1', 'home_box_2'] as $slot): ?>
<?php if ($adHtml = ad_slot($slot, '300x250')): ?>
  <div class="ad-box"><span class="ad-label">Advertisement</span><?= $adHtml ?></div>
<?php endif; ?>
<?php endforeach; ?>
</aside>
