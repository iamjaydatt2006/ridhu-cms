<?php declare(strict_types=1); ?>
<?php
/**
 * Home category block. One section heading, then one of three layouts:
 *   lead  — lead story (picture, headline, standfirst) beside a headline list
 *   grid3 — three pictured stories, then three text headlines
 *   half  — lead picture + three rows (two halves sit side by side)
 *
 * INPUTS: $cat (name, slug), $items (articles of this category only), $layout
 */
if (empty($items) || empty($cat)) {
    return;
}
$layout = $layout ?? 'grid3';
$items  = array_values($items);
$url    = static fn (array $a): string => e(article_url($a['slug']));
?>
<section class="hm-sec hm-sec--<?= e($layout) ?>" aria-labelledby="sec-<?= e($cat['slug']) ?>">
  <header class="sec-head">
    <h2 class="sec-title" id="sec-<?= e($cat['slug']) ?>"><a href="<?= e(category_url($cat['slug'])) ?>"><?= e($cat['name']) ?><?= icon('chevron-right') ?></a></h2>
  </header>

<?php if ($layout === 'lead'): $lead = $items[0]; $list = array_slice($items, 1); ?>
  <div class="sec-lead">
    <article class="sec-lead-main">
      <a class="media-frame" href="<?= $url($lead) ?>" tabindex="-1" aria-hidden="true"><img loading="lazy" src="<?= e(article_image($lead, '640/360')) ?>"<?= img_srcset($lead, '(max-width:760px) 100vw, 420px') ?> alt="<?= e(card_image_alt($lead)) ?>" width="640" height="360"></a>
      <h3 class="title-md"><a href="<?= $url($lead) ?>"><?= e($lead['title']) ?></a></h3>
      <?php if (($dek = story_dek($lead, 26)) !== ''): ?><p class="dek"><?= e($dek) ?></p><?php endif; ?>
      <p class="meta"><?= e($lead['author_name']) ?> <span aria-hidden="true">·</span> <?= e(time_ago($lead['published_at'])) ?></p>
    </article>
<?php if ($list !== []): ?>
    <ul class="headline-list">
<?php foreach ($list as $a): ?>
      <li><a href="<?= $url($a) ?>"><?= e($a['title']) ?></a></li>
<?php endforeach; ?>
    </ul>
<?php endif; ?>
  </div>

<?php elseif ($layout === 'half'): $lead = $items[0]; $rows = array_slice($items, 1, 3); ?>
  <article class="sec-half-lead">
    <a class="media-frame" href="<?= $url($lead) ?>" tabindex="-1" aria-hidden="true"><img loading="lazy" src="<?= e(article_image($lead, '640/360')) ?>"<?= img_srcset($lead, '(max-width:760px) 100vw, 400px') ?> alt="<?= e(card_image_alt($lead)) ?>" width="640" height="360"></a>
    <h3 class="title-md"><a href="<?= $url($lead) ?>"><?= e($lead['title']) ?></a></h3>
    <p class="meta"><?= e($lead['author_name']) ?> <span aria-hidden="true">·</span> <?= e(time_ago($lead['published_at'])) ?></p>
  </article>
<?php if ($rows !== []): ?>
  <div class="mini-rows">
<?php foreach ($rows as $a): ?>
    <article class="mini-row">
      <h3 class="title-sm"><a href="<?= $url($a) ?>"><?= e($a['title']) ?></a></h3>
      <a class="mini-row-img media-frame" href="<?= $url($a) ?>" tabindex="-1" aria-hidden="true"><img loading="lazy" src="<?= e(article_image($a, '240/136')) ?>"<?= img_srcset($a, '120px') ?> alt="<?= e(card_image_alt($a)) ?>" width="240" height="136"></a>
    </article>
<?php endforeach; ?>
  </div>
<?php endif; ?>

<?php elseif ($layout === 'list'): ?>
  <ul class="sec-list">
<?php foreach ($items as $a): ?>
    <li><a href="<?= $url($a) ?>"><?= e($a['title']) ?></a><time datetime="<?= e(date('c', strtotime((string) $a['published_at']))) ?>"><?= e(time_ago($a['published_at'])) ?></time></li>
<?php endforeach; ?>
  </ul>

<?php else: $big = array_slice($items, 0, 3); $more = array_slice($items, 3); ?>
  <div class="grid3">
<?php foreach ($big as $a): ?>
    <article class="tile">
      <a class="media-frame" href="<?= $url($a) ?>" tabindex="-1" aria-hidden="true"><img loading="lazy" src="<?= e(article_image($a, '480/270')) ?>"<?= img_srcset($a, '(max-width:760px) 100vw, 270px') ?> alt="<?= e(card_image_alt($a)) ?>" width="480" height="270"></a>
      <h3 class="title-sm"><a href="<?= $url($a) ?>"><?= e($a['title']) ?></a></h3>
      <p class="meta"><?= e(time_ago($a['published_at'])) ?></p>
    </article>
<?php endforeach; ?>
  </div>
<?php if ($more !== []): ?>
  <ul class="grid3 grid3--text">
<?php foreach ($more as $a): ?>
    <li><a href="<?= $url($a) ?>"><?= e($a['title']) ?></a></li>
<?php endforeach; ?>
  </ul>
<?php endif; ?>
<?php endif; ?>
</section>
