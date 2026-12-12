<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

$page = App\Pages::bySlug('privacy-policy');

$meta = App\Seo::forStatic('privacy-policy', (string) ($page['title'] ?? 'Privacy Policy'), (string) (($page['meta_desc'] ?? '') ?: excerpt((string) ($page['body'] ?? ''), 30)), 'privacy-policy.php');

require __DIR__ . '/includes/partials/header.php';
?>
<div class="page-body"><?= breadcrumb_html($meta['breadcrumbs']) ?><h1 class="page-h1"><?= e($page['title'] ?? 'Privacy Policy') ?></h1><?= page_body($page['body'] ?? '<p>This page is not available.</p>', (string) ($page['title'] ?? 'Privacy Policy')) ?></div>
<?php require __DIR__ . '/includes/partials/footer.php';
