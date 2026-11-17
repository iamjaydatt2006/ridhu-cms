<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

$page = App\Pages::bySlug('advertise');

$meta = [
    'title'       => $page['title'] ?? 'Advertise With Us',
    'description' => $page['meta_desc'] ?? 'Reach a large and active readership through {{site_name}}.',
    'robots'      => 'index, follow',
    'canonical'   => base_url('advertise.php'),
];

require __DIR__ . '/includes/partials/header.php';
?>
<div class="page-body"><h1 class="page-h1"><?= e($page['title'] ?? 'Advertise With Us') ?></h1><?= page_body($page['body'] ?? '<p>This page is being updated.</p>') ?></div>
<?php require __DIR__ . '/includes/partials/footer.php';
