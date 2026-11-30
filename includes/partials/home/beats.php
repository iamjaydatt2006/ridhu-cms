<?php declare(strict_types=1); ?>
<?php
/**
 * Home "More Beats": the smaller sections side by side, each with the same card: its newest story not shown higher on
 * the page (picture + headline), then up to two more headlines, and a link to the whole section. Sections without
 * such a story are not printed (index.php); the block is left out when none has one.
 *
 * INPUTS: $beats (list of ['cat' => category, 'items' => articles]), $title (block heading)
 */
$beats = array_values(array_filter($beats ?? [], static fn (array $b): bool => !empty($b['items']) && !empty($b['cat'])));
if ($beats === []) {
    return;
}
$title = (string) ($title ?? 'More Beats');
$hid   = 'sec-beats-' . substr(md5($title), 0, 6);
?>
<section class="hm-sec hm-sec--beats" aria-labelledby="<?= e($hid) ?>">
  <header class="sec-head">
    <h2 class="sec-title" id="<?= e($hid) ?>"><?= e($title) ?></h2>
  </header>
  <div class="beats-grid">
<?php foreach ($beats as $b): $cat = $b['cat']; $items = array_values($b['items']); $lead = $items[0]; $more = array_slice($items, 1); $bid = 'beat-' . e((string) $cat['slug']); ?>
    <section class="beat" aria-labelledby="<?= $bid ?>">
      <h3 class="beat-h" id="<?= $bid ?>"><a href="<?= e(category_url((string) $cat['slug'])) ?>"><?= e((string) $cat['name']) ?><?= icon('chevron-right') ?></a></h3>
      <article class="beat-lead">
        <a class="media-frame" href="<?= e(article_url((string) $lead['slug'])) ?>" tabindex="-1" aria-hidden="true"><img loading="lazy" src="<?= e(article_image($lead, '480/270')) ?>"<?= img_srcset($lead, '(max-width:760px) 100vw, 260px') ?> alt="<?= e(card_image_alt($lead)) ?>" width="480" height="270"></a>
        <h4 class="title-sm"><a href="<?= e(article_url((string) $lead['slug'])) ?>"><?= e((string) $lead['title']) ?></a></h4>
        <p class="meta"><time datetime="<?= e(date('c', (int) strtotime((string) $lead['published_at']))) ?>"><?= e(time_ago($lead['published_at'])) ?></time></p>
      </article>
<?php if ($more !== []): ?>
      <ul class="beat-list">
<?php foreach ($more as $a): ?>
        <li><a href="<?= e(article_url((string) $a['slug'])) ?>"><?= e((string) $a['title']) ?></a></li>
<?php endforeach; ?>
      </ul>
<?php endif; ?>
      <a class="beat-all" href="<?= e(category_url((string) $cat['slug'])) ?>">All <?= e((string) $cat['name']) ?> stories<?= icon('chevron-right') ?></a>
    </section>
<?php endforeach; ?>
  </div>
</section>
