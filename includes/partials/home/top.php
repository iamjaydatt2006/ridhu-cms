<?php declare(strict_types=1); ?>
<?php
/**
 * Home top band, three editorial columns (desktop):
 *   left   — compact text-first headlines with section labels (first one pictured)
 *   centre — lead story (headline above a large picture) + story rows with standfirst
 *   right  — box ad + "Just In" time line
 * Tablet: centre + right, left drops below the centre. Phone: centre, left, right.
 *
 * INPUTS: $lead (article|null), $pool (articles, newest first, without the lead)
 */
if (empty($lead)) {
    return;
}
$pool   = array_values($pool ?? []);
$rows   = array_slice($pool, 0, 6);
$left   = array_slice($pool, 6, 6);
$justIn = array_slice($pool, 12, 10);
?>
<section class="hm-top" aria-label="Top stories">

  <div class="hm-centre">
    <article class="lead">
      <a class="kicker" href="<?= e(category_url($lead['category_slug'])) ?>"><?= e($lead['category_name']) ?></a>
      <h2 class="lead-title"><a href="<?= e(article_url($lead['slug'])) ?>"><?= e($lead['title']) ?></a></h2>
      <a class="lead-img media-frame" href="<?= e(article_url($lead['slug'])) ?>" tabindex="-1" aria-hidden="true"><img src="<?= e(article_image($lead, '960/540')) ?>"<?= img_srcset($lead, '(max-width:760px) 100vw, 640px') ?> alt="<?= e($lead['title']) ?>" width="960" height="540" fetchpriority="high"></a>
      <?php if (($dek = story_dek($lead, 34)) !== ''): ?><p class="lead-dek"><?= e($dek) ?></p><?php endif; ?>
      <p class="meta"><?= e($lead['author_name']) ?> <span aria-hidden="true">·</span> <?= e(time_ago($lead['published_at'])) ?></p>
    </article>

<?php if ($rows !== []): ?>
    <div class="story-rows">
<?php foreach ($rows as $a): ?>
      <article class="story-row">
        <div class="story-row-body">
          <h3 class="story-row-title"><a href="<?= e(article_url($a['slug'])) ?>"><?= e($a['title']) ?></a></h3>
          <?php if (($dek = story_dek($a, 24)) !== ''): ?><p class="dek"><?= e($dek) ?></p><?php endif; ?>
        </div>
        <a class="story-row-img media-frame" href="<?= e(article_url($a['slug'])) ?>" tabindex="-1" aria-hidden="true"><img loading="lazy" src="<?= e(article_image($a, '340/192')) ?>"<?= img_srcset($a, '(max-width:760px) 120px, 170px') ?> alt="<?= e($a['title']) ?>" width="340" height="192"></a>
      </article>
<?php endforeach; ?>
    </div>
<?php endif; ?>
  </div>

<?php if ($left !== []): ?>
  <div class="hm-left" role="group" aria-label="More headlines">
<?php foreach ($left as $i => $a): ?>
    <article class="brief">
      <a class="kicker" href="<?= e(category_url($a['category_slug'])) ?>"><?= e($a['category_name']) ?></a>
      <h3 class="brief-title"><a href="<?= e(article_url($a['slug'])) ?>"><?= e($a['title']) ?></a></h3>
      <?php if ($i === 0): ?><a class="brief-img media-frame" href="<?= e(article_url($a['slug'])) ?>" tabindex="-1" aria-hidden="true"><img loading="lazy" src="<?= e(article_image($a, '360/220')) ?>"<?= img_srcset($a, '(max-width:760px) 100vw, 220px') ?> alt="<?= e($a['title']) ?>" width="360" height="220"></a><?php endif; ?>
    </article>
<?php endforeach; ?>
  </div>
<?php endif; ?>

  <aside class="hm-right" aria-label="Just in">
<?php if ($adHtml = ad_slot('sidebar_300x250', '300x250')): ?>
    <div class="ad-box"><span class="ad-label">Advertisement</span><?= $adHtml ?></div>
<?php endif; ?>
<?php if ($justIn !== []): ?>
    <section class="widget">
      <h2 class="widget-title">Just In</h2>
      <ol class="timeline">
<?php foreach ($justIn as $a): ?>
        <li><time datetime="<?= e(date('c', (int) strtotime((string) $a['published_at']))) ?>"><?= e(time_ago($a['published_at'])) ?></time><a href="<?= e(article_url($a['slug'])) ?>"><?= e($a['title']) ?></a></li>
<?php endforeach; ?>
      </ol>
    </section>
<?php endif; ?>
  </aside>

</section>
