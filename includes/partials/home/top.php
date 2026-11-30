<?php declare(strict_types=1); ?>
<?php
/**
 * Home top band, three editorial columns (desktop):
 *   left   — compact text-first headlines with section labels (first one pictured)
 *   centre — lead story (headline above a large picture) + story rows with standfirst
 *   right  — box ad + "Just In" time line
 * Tablet: centre + right side by side, the left headlines in a row below both. Phone: centre, left, right.
 *
 * INPUTS (index.php, App\Layout\Picker): $lead (article|null), $rows, $left, $justIn (articles, each shown once on the
 * page; the side columns hold about as much as the centre, not a fixed number), $ad (box advertisement HTML or '').
 * A column with nothing to show is left out and the others take its room. $justInSpare / $leftSpare: a few more stories,
 * hidden, that assets/js/main.js shows only while the column is shorter than the centre (the estimate's remainder).
 */
if (empty($lead)) {
    return;
}
$rows   = array_values($rows ?? []);
$left   = array_values($left ?? []);
$justIn = array_values($justIn ?? []);
$ad     = (string) ($ad ?? '');
$justInSpare = $justIn !== [] ? array_values($justInSpare ?? []) : [];   // shown by assets/js/main.js only while they fit
$leftSpare   = $left !== [] ? array_values($leftSpare ?? []) : [];
$mods   = ($left === [] ? ' hm-top--no-left' : '') . ($justIn === [] && $ad === '' ? ' hm-top--no-right' : '');
?>
<section class="hm-top<?= $mods ?>" aria-label="Top stories">

  <div class="hm-centre">
    <article class="lead">
      <a class="kicker" href="<?= e(category_url($lead['category_slug'])) ?>"><?= e($lead['category_name']) ?></a>
      <h2 class="lead-title"><a href="<?= e(article_url($lead['slug'])) ?>"><?= e($lead['title']) ?></a></h2>
      <a class="lead-img media-frame" href="<?= e(article_url($lead['slug'])) ?>" tabindex="-1" aria-hidden="true"><img src="<?= e(article_image($lead, '960/540')) ?>"<?= img_srcset($lead, '(max-width:760px) 100vw, 640px') ?> alt="<?= e(card_image_alt($lead)) ?>" width="960" height="540" fetchpriority="high"></a>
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
        <a class="story-row-img media-frame" href="<?= e(article_url($a['slug'])) ?>" tabindex="-1" aria-hidden="true"><img loading="lazy" src="<?= e(article_image($a, '340/192')) ?>"<?= img_srcset($a, '(max-width:760px) 120px, 170px') ?> alt="<?= e(card_image_alt($a)) ?>" width="340" height="192"></a>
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
      <?php if ($i === 0): ?><a class="brief-img media-frame" href="<?= e(article_url($a['slug'])) ?>" tabindex="-1" aria-hidden="true"><img loading="lazy" src="<?= e(article_image($a, '360/220')) ?>"<?= img_srcset($a, '(max-width:760px) 100vw, 220px') ?> alt="<?= e(card_image_alt($a)) ?>" width="360" height="220"></a><?php endif; ?>
    </article>
<?php endforeach; ?>
<?php foreach ($leftSpare as $a): ?>
    <article class="brief" data-spare hidden>
      <a class="kicker" href="<?= e(category_url($a['category_slug'])) ?>"><?= e($a['category_name']) ?></a>
      <h3 class="brief-title"><a href="<?= e(article_url($a['slug'])) ?>"><?= e($a['title']) ?></a></h3>
    </article>
<?php endforeach; ?>
  </div>
<?php endif; ?>

<?php if ($justIn !== [] || $ad !== ''): ?>
  <aside class="hm-right" aria-label="Just in">
<?php if ($ad !== ''): ?>
    <div class="ad-box"><span class="ad-label">Advertisement</span><?= $ad ?></div>
<?php endif; ?>
<?php if ($justIn !== []): ?>
    <section class="widget">
      <h2 class="widget-title">Just In</h2>
      <ol class="timeline">
<?php foreach ($justIn as $a): ?>
        <li><time datetime="<?= e(date('c', (int) strtotime((string) $a['published_at']))) ?>"><?= e(time_ago($a['published_at'])) ?></time><a href="<?= e(article_url($a['slug'])) ?>"><?= e($a['title']) ?></a></li>
<?php endforeach; ?>
<?php foreach ($justInSpare as $a): ?>
        <li data-spare hidden><time datetime="<?= e(date('c', (int) strtotime((string) $a['published_at']))) ?>"><?= e(time_ago($a['published_at'])) ?></time><a href="<?= e(article_url($a['slug'])) ?>"><?= e($a['title']) ?></a></li>
<?php endforeach; ?>
      </ol>
    </section>
<?php endif; ?>
  </aside>
<?php endif; ?>

</section>
