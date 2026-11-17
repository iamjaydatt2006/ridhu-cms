<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

$page = App\Pages::bySlug('about-us');

$meta = [
    'title'       => $page['title'] ?? 'About Us',
    'description' => $page['meta_desc'] ?? '',
    'robots'      => 'index, follow',
    'canonical'   => base_url('about-us.php'),
];

/* ---- Editorial team (managed in Admin → Team) ---- */
$team = array_slice(App\TeamMembers::active(), 0, 4);

require __DIR__ . '/includes/partials/header.php';
?>
<div class="page-body"><h1 class="page-h1"><?= e($page['title'] ?? 'About Us') ?></h1><?= page_body($page['body'] ?? '<p>This page is not available.</p>') ?></div>

<?php if ($team !== []): ?>
<section class="team-section wrap">
  <h2 class="team-head">Our Editorial Team</h2>
  <p class="team-intro">The people behind <?= e(setting('site_name', 'Blue Tick News')) ?> &mdash; who report, edit, and shape our journalism every day.</p>
  <div class="team-grid">
    <?php foreach ($team as $m): require __DIR__ . '/includes/partials/team-card.php'; endforeach; ?>
  </div>
</section>
<?php endif; ?>
<?php require __DIR__ . '/includes/partials/footer.php';
