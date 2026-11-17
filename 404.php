<?php

declare(strict_types=1);

if (!defined('APP_ROOT')) {
    require __DIR__ . '/includes/bootstrap.php';
}
if (http_response_code() === 200) {
    http_response_code(404);
}

$meta = [
    'title'  => 'Page Not Found — ' . setting('site_name', 'Blue Tick News'),
    'robots' => 'noindex, follow',
];
require __DIR__ . '/includes/partials/header.php';
?>
<div class="wrap dyn">
  <div class="dyn-empty">
    <h1>Page not found</h1>
    <p class="muted">Error 404</p>
    <p>The page you are looking for does not exist or has been moved.</p>
    <p><a class="btn btn-primary" href="<?= e(base_url()) ?>">Go to homepage</a></p>
  </div>
</div>
<?php require __DIR__ . '/includes/partials/footer.php';
