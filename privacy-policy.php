<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

$page = App\Pages::bySlug('privacy-policy');

$meta = [
    'title'       => $page['title'] ?? 'Privacy Policy',
    'description' => $page['meta_desc'] ?? '',
    'robots'      => 'index, follow',
    'canonical'   => base_url('privacy-policy.php'),
];

require __DIR__ . '/includes/partials/header.php';
?>
<div class="page-body"><h1 class="page-h1"><?= e($page['title'] ?? 'Privacy Policy') ?></h1><?= page_body($page['body'] ?? '<p>This page is not available.</p>') ?></div>
<?php require __DIR__ . '/includes/partials/footer.php';
