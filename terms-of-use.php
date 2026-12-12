<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

$page = App\Pages::bySlug('terms-of-use');

$meta = App\Seo::forStatic('terms-of-use', (string) ($page['title'] ?? 'Terms of Use'), (string) (($page['meta_desc'] ?? '') ?: excerpt((string) ($page['body'] ?? ''), 30)), 'terms-of-use.php');

require __DIR__ . '/includes/partials/header.php';
?>
<div class="page-body"><?= breadcrumb_html($meta['breadcrumbs']) ?><h1 class="page-h1"><?= e($page['title'] ?? 'Terms of Use') ?></h1><?= page_body($page['body'] ?? '<p>This page is not available.</p>', (string) ($page['title'] ?? 'Terms of Use')) ?></div>
<?php require __DIR__ . '/includes/partials/footer.php';
