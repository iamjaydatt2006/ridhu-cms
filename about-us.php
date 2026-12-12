<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

$page = App\Pages::bySlug('about-us');

$meta = App\Seo::forStatic('about-us', (string) ($page['title'] ?? 'About Us'), (string) (($page['meta_desc'] ?? '') ?: excerpt((string) ($page['body'] ?? ''), 30)), 'about-us.php');

/* ---- Editorial team (managed in Admin → Team) ---- */
$team = array_slice(App\TeamMembers::active(), 0, 4);

require __DIR__ . '/includes/partials/header.php';
?>
<div class="page-body"><?= breadcrumb_html($meta['breadcrumbs']) ?><h1 class="page-h1"><?= e($page['title'] ?? 'About Us') ?></h1><?= page_body($page['body'] ?? '<p>This page is not available.</p>', (string) ($page['title'] ?? 'About Us')) ?></div>

<?php if ($team !== []): ?>
<section class="team-section wrap">
  <h2 class="team-head">Our Editorial Team</h2>
  <p class="team-intro">The people behind <?= e(site_name()) ?> &mdash; who report, edit, and shape our journalism every day.</p>
  <div class="team-grid">
    <?php foreach ($team as $m): require __DIR__ . '/includes/partials/team-card.php'; endforeach; ?>
  </div>
</section>
<?php endif; ?>
<?php require __DIR__ . '/includes/partials/footer.php';
