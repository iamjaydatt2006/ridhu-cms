<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

$page = App\Pages::bySlug('cookie-policy');

$meta = App\Seo::forStatic('cookie-policy', (string) ($page['title'] ?? 'Cookie Policy'), (string) (($page['meta_desc'] ?? '') ?: excerpt((string) ($page['body'] ?? ''), 30)), 'cookie-policy.php');

require __DIR__ . '/includes/partials/header.php';
?>
<div class="page-body"><?= breadcrumb_html($meta['breadcrumbs']) ?><h1 class="page-h1"><?= e($page['title'] ?? 'Cookie Policy') ?></h1><?= page_body($page['body'] ?? '<p>This page is not available.</p>', (string) ($page['title'] ?? 'Cookie Policy')) ?></div>
<?php require __DIR__ . '/includes/partials/footer.php';
