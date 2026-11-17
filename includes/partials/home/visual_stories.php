<?php declare(strict_types=1); ?>
<?php
/**
 * Web Stories rail (9:16 pictures, title below).
 *
 * Prefers real Web Stories (App\WebStories) linking to /web-story/{slug}.
 * Falls back to the passed article $items when no web stories are published
 * yet, so the homepage section is never empty.
 */

$items = isset($items) && is_array($items) ? $items : [];
$ws    = class_exists(\App\WebStories::class) ? \App\WebStories::published(12) : [];

$cards = $ws !== []
    ? array_map(static fn (array $s): array => [
        'url' => base_url('web-story/' . rawurlencode((string) $s['slug'])), 'img' => (string) ($s['cover_image'] ?? ''), 'title' => (string) $s['title'],
      ], $ws)
    : array_map(static fn (array $a): array => [
        'url' => article_url($a['slug']), 'img' => article_image($a, '360/640'), 'title' => (string) $a['title'],
      ], $items);

if ($cards === []) {
    return;
}
?>
<section class="hm-sec vstories" aria-labelledby="sec-web-stories">
  <header class="sec-head">
    <h2 class="sec-title" id="sec-web-stories"><a href="<?= e(base_url('web-story')) ?>"><?= $ws !== [] ? 'Web Stories' : 'Visual Stories' ?><?= icon('chevron-right') ?></a></h2>
  </header>
  <div class="vs-rail">
<?php foreach ($cards as $c): ?>
    <a class="vs-card" href="<?= e($c['url']) ?>">
      <span class="vs-img media-frame"><?php if ($c['img'] !== ''): ?><img loading="lazy" src="<?= e($c['img']) ?>" alt="<?= e($c['title']) ?>" width="360" height="640"><?php endif; ?></span>
      <span class="vs-title"><?= e($c['title']) ?></span>
    </a>
<?php endforeach; ?>
  </div>
</section>
