<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

$page = App\Pages::bySlug('disclaimer');

$meta = App\Seo::forStatic('disclaimer', (string) ($page['title'] ?? 'Disclaimer'), (string) (($page['meta_desc'] ?? '') ?: excerpt((string) ($page['body'] ?? ''), 30)), 'disclaimer.php');

require __DIR__ . '/includes/partials/header.php';
?>
<div class="page-body"><?= breadcrumb_html($meta['breadcrumbs']) ?><h1 class="page-h1"><?= e($page['title'] ?? 'Disclaimer') ?></h1><?= page_body($page['body'] ?? '<p>This page is not available.</p>', (string) ($page['title'] ?? 'Disclaimer')) ?></div>
<?php require __DIR__ . '/includes/partials/footer.php';
