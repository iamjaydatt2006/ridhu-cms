<?php
declare(strict_types=1);

/**
 * Reusable story row (category, tag and search listings): section label,
 * headline, standfirst, byline and share buttons on the left, picture on the right.
 * Include via the card() helper. Expects $a (article row) and optional $variant
 * ('compact' hides the standfirst).
 *
 * @var array<string,mixed> $a
 * @var string $variant
 */
$variant = $variant ?? '';
$isVideo = ($a['type'] ?? 'article') === 'video';
?>
<article class="dyn-card" data-key="a<?= (int) ($a['id'] ?? 0) ?>">
  <div class="dyn-card-body">
    <a class="dyn-tag" href="<?= e(category_url($a['category_slug'])) ?>"><?= e($a['category_name']) ?></a>
    <h2 class="dyn-card-title"><a href="<?= e(article_url($a['slug'])) ?>"><?= e($a['title']) ?></a></h2>
    <?php if ($variant !== 'compact' && ($dek = story_dek($a, 24)) !== ''): ?>
    <p class="dek"><?= e($dek) ?></p>
    <?php endif; ?>
    <div class="dyn-meta"><?= e($a['author_name']) ?> <span aria-hidden="true">&middot;</span> <?= e(time_ago($a['published_at'])) ?></div>
    <?= share_row($a) ?>
  </div>
  <a class="thumb media-frame" href="<?= e(article_url($a['slug'])) ?>" tabindex="-1" aria-hidden="true">
    <img loading="lazy" src="<?= e(article_image($a, '480/270')) ?>"<?= img_srcset($a, '(max-width:760px) 120px, 240px') ?> alt="<?= e(card_image_alt($a)) ?>" width="480" height="270">
    <?php if ($isVideo): ?>
    <span class="play"><?= icon('play') ?><span class="sr-only">Video</span></span>
    <?php endif; ?>
  </a>
</article>
