<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

$page = App\Pages::bySlug('advertise');

$meta = App\Seo::forStatic('advertise', (string) ($page['title'] ?? 'Advertise With Us'), (string) (($page['meta_desc'] ?? '') ?: excerpt((string) ($page['body'] ?? ''), 30)), 'advertise.php');

require __DIR__ . '/includes/partials/header.php';
?>
<div class="page-body"><?= breadcrumb_html($meta['breadcrumbs']) ?><h1 class="page-h1"><?= e($page['title'] ?? 'Advertise With Us') ?></h1><?= page_body($page['body'] ?? '<p>This page is being updated.</p>', (string) ($page['title'] ?? 'Advertise With Us')) ?></div>
<?php require __DIR__ . '/includes/partials/footer.php';
