<?php
declare(strict_types=1);

/**
 * Shared site footer: closes <main>, renders footer columns (dynamic
 * categories), mobile drawer, bottom nav, back-to-top and scripts.
 */

$navCats = $navCats ?? App\Categories::menu();
// Cache-busting version = newest mtime of the JS/CSS bundle (see header.php).
$ver = (string) (@max(
    (int) @filemtime(APP_ROOT . '/assets/js/main.js'),
    (int) @filemtime(APP_ROOT . '/assets/js/push.js')
) ?: '1');
$ftSite = (string) setting('site_name', 'Blue Tick News');
?>
</main>

<!-- ====================  FOOTER  ==================== -->
<?php
$fEmail = trim((string) setting('contact_email', 'blueticknewsnews@gmail.com'));
$fPhone = trim((string) setting('contact_phone', ''));
$fAddr  = trim((string) setting('contact_address', ''));
$fEd    = trim((string) setting('editor_name', ''));
$fPrgi  = trim((string) setting('prgi_reg_no', ''));
$fAbout = trim((string) setting('footer_about', ''));
?>
<footer class="site-footer">
  <div class="wrap">
    <div class="ft-grid">
      <div class="ft-col ft-brand">
        <a class="ft-logo" href="<?= e(base_url()) ?>" aria-label="<?= e($ftSite) ?> home"><img src="<?= e(brand_asset('brand_logo', 'img/logo.webp')) ?>" width="1200" height="177" loading="lazy" alt="<?= e($ftSite) ?>"></a>
        <?php if ($fAbout !== ''): ?><p class="ft-about"><?= e(page_text($fAbout)) ?></p><?php endif; ?>
        <div class="ft-follow"><span>Follow us</span><?= follow_icons('sm') ?></div>
      </div>
      <nav class="ft-col" aria-label="Sections">
        <h2 class="ft-h">Sections</h2>
        <ul class="ft-links ft-links--2">
          <?php foreach ($navCats as $cat): ?><li><a href="<?= e(category_url($cat['slug'])) ?>"><?= e($cat['name']) ?></a></li><?php endforeach; ?>
        </ul>
      </nav>
      <nav class="ft-col" aria-label="Company">
        <h2 class="ft-h">Company</h2>
        <ul class="ft-links">
          <li><a href="<?= e(base_url('about-us.php')) ?>">About Us</a></li>
          <li><a href="<?= e(base_url('contact-us.php')) ?>">Contact Us</a></li>
          <li><a href="<?= e(base_url('advertise.php')) ?>">Advertise</a></li>
          <li><a href="<?= e(base_url('web-stories.php')) ?>">Web Stories</a></li>
          <li><a href="<?= e(base_url('feed')) ?>">RSS Feed</a></li>
        </ul>
      </nav>
      <div class="ft-col">
        <h2 class="ft-h">Contact</h2>
        <ul class="ft-links ft-contact">
          <?php if ($fEmail !== ''): ?><li><a href="mailto:<?= e($fEmail) ?>"><?= e($fEmail) ?></a></li><?php endif; ?>
          <?php if ($fPhone !== ''): ?><li><?= phone_links($fPhone) ?></li><?php endif; ?>
          <?php if ($fAddr !== ''): ?><li><?= e($fAddr) ?></li><?php endif; ?>
          <?php if ($fEd !== ''): ?><li>Editor-in-Chief: <?= e($fEd) ?></li><?php endif; ?>
          <?php if ($fPrgi !== ''): ?><li>PRGI Registration No: <?= e($fPrgi) ?></li><?php endif; ?>
        </ul>
      </div>
    </div>
    <div class="ft-bottom">
      <p>&copy; <?= e(date('Y')) ?> <?= e($ftSite) ?>. All rights reserved.</p>
      <nav class="ft-legal" aria-label="Legal">
        <a href="<?= e(base_url('privacy-policy.php')) ?>">Privacy Policy</a>
        <a href="<?= e(base_url('terms-of-use.php')) ?>">Terms of Use</a>
        <a href="<?= e(base_url('cookie-policy.php')) ?>">Cookie Policy</a>
        <a href="<?= e(base_url('disclaimer.php')) ?>">Disclaimer</a>
      </nav>
      <p class="ft-credit">Developed by <a href="https://gmaxmart.com" target="_blank" rel="noopener">GMaxMart.com</a></p>
    </div>
  </div>
</footer>

<!-- ====================  MOBILE DRAWER  ==================== -->
<div class="drawer-overlay" id="drawerOverlay"></div>
<aside class="drawer" id="drawer" aria-label="All sections">
  <div class="drawer-head">
    <img src="<?= e(brand_asset('brand_logo', 'img/logo.webp')) ?>" width="1200" height="177" alt="<?= e($ftSite) ?>">
    <button type="button" class="icon-btn drawer-close" id="drawerClose" aria-label="Close" title="Close"><?= icon('close') ?></button>
  </div>
  <ul class="drawer-nav">
    <li><a href="<?= e(base_url()) ?>">Home</a></li>
    <li><a href="<?= e(base_url('search')) ?>">Search</a></li>
    <?php foreach ($navCats as $cat): ?>
    <li><a href="<?= e(category_url($cat['slug'])) ?>"><?= e($cat['name']) ?></a></li>
    <?php endforeach; ?>
    <?php if (App\WebStories::latestPublished() !== null): ?>
    <li><a href="<?= e(base_url('web-story')) ?>">Web Stories</a></li>
    <?php endif; ?>
  </ul>
</aside>

<!-- ====================  MOBILE BOTTOM NAV  ==================== -->
<?php $bnPath = rtrim((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/');
      $bnAt = static fn (string ...$p): string => in_array($bnPath, $p, true) ? ' class="active" aria-current="page"' : ''; ?>
<nav class="bottom-nav" aria-label="Bottom navigation">
  <ul class="bottom-nav-list">
    <li><a href="<?= e(base_url()) ?>"<?= $bnAt('', '/index.php') ?>><?= icon('home') ?><span>Home</span></a></li>
    <li><a href="<?= e(base_url('about-us.php')) ?>"<?= $bnAt('/about-us.php', '/about-us') ?>><?= icon('info') ?><span>About</span></a></li>
    <li><a href="<?= e(base_url('web-stories.php')) ?>"<?= $bnAt('/web-stories.php', '/web-story') ?>><?= icon('stories') ?><span>Stories</span></a></li>
    <li><a href="<?= e(base_url('contact-us.php')) ?>"<?= $bnAt('/contact-us.php', '/contact-us') ?>><?= icon('phone') ?><span>Contact</span></a></li>
    <li><a href="#drawer" id="bnMenu" aria-controls="drawer"><?= icon('menu') ?><span>Menu</span></a></li>
  </ul>
</nav>

<button type="button" class="to-top" id="toTop" aria-label="Back to top" title="Back to top"><?= icon('arrow-up') ?></button>

<script src="<?= asset('js/main.js') ?>?v=<?= $ver ?>" defer></script>
<script src="<?= asset('js/push.js') ?>?v=<?= $ver ?>" defer></script>
</body>
</html>
