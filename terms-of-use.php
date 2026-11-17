<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

$page = App\Pages::bySlug('terms-of-use');

$meta = [
    'title'       => $page['title'] ?? 'Terms of Use',
    'description' => $page['meta_desc'] ?? '',
    'robots'      => 'index, follow',
    'canonical'   => base_url('terms-of-use.php'),
];

require __DIR__ . '/includes/partials/header.php';
?>
<div class="page-body"><h1 class="page-h1"><?= e($page['title'] ?? 'Terms of Use') ?></h1><?= page_body($page['body'] ?? '<p>This page is not available.</p>') ?></div>
<?php require __DIR__ . '/includes/partials/footer.php';
