<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

use App\WebStories;

/* Web Stories index — grid of all published stories. Tapping a card opens the
   full-screen viewer at /web-story/{slug}. */
$stories = WebStories::published(60);

$meta = App\Seo::forStories(array_map(static fn (array $s): string => base_url('web-story/' . rawurlencode((string) $s['slug'])), array_slice($stories, 0, 30)));

require __DIR__ . '/includes/partials/header.php';
?>
<div class="wrap dyn">
  <?= breadcrumb_html($meta['breadcrumbs']) ?>
  <div class="dyn-head">
    <h1>Web Stories</h1>
    <span class="more"><?= count($stories) ?> Stories</span>
  </div>

  <?php if ($stories === []): ?>
    <div class="dyn-empty"><p>No web stories have been published yet.</p></div>
  <?php else: ?>
  <div class="wsx-grid">
    <?php foreach ($stories as $s): $cover = (string) ($s['cover_image'] ?? ''); $n = count(WebStories::slides($s)); ?>
    <a class="wsx-card" href="<?= e(base_url('web-story/' . rawurlencode((string) $s['slug']))) ?>">
      <span class="wsx-img media-frame"><?php if ($cover !== ''): ?><img loading="lazy" src="<?= e($cover) ?>" alt="<?= e($s['title']) ?>" width="360" height="640"><?php endif; ?></span>
      <span class="wsx-body">
        <span class="wsx-title"><?= e($s['title']) ?></span>
        <span class="wsx-sub"><?= $n ?> Photos<?= !empty($s['sub']) ? ' · ' . e($s['sub']) : '' ?></span>
      </span>
    </a>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</div>

<?php require __DIR__ . '/includes/partials/footer.php';
