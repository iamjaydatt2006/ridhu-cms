<?php

declare(strict_types=1);

/** Public image gallery (/gallery/{slug}). Only galleries with status "public" exist for readers. */
require __DIR__ . '/includes/bootstrap.php';

use App\MediaGalleries;

$g = MediaGalleries::findBySlug((string) ($_GET['slug'] ?? ''));
if ($g === null || $g['status'] !== 'public') {
    http_response_code(404);
    require __DIR__ . '/404.php';
    exit;
}
$items = MediaGalleries::items((int) $g['id'], true);
$meta = App\Seo::forGallery($g, $items);
require __DIR__ . '/includes/partials/header.php';
?>
<div class="wrap dyn">
  <?= breadcrumb_html($meta['breadcrumbs']) ?>
  <div class="dyn-head"><h1><?= e((string) $g['title']) ?></h1></div>
  <?php if (trim((string) $g['description']) !== ''): ?><p class="mg-desc"><?= nl2br(e((string) $g['description'])) ?></p><?php endif; ?>
  <?php if ($items === []): ?>
    <div class="dyn-empty"><h2>This gallery has no photos yet</h2></div>
  <?php else: ?>
    <p class="result-count"><?= count($items) ?> photo<?= count($items) === 1 ? '' : 's' ?></p>
    <?= MediaGalleries::render($g, true) ?>
  <?php endif; ?>
</div>
<?php require __DIR__ . '/includes/partials/footer.php';
