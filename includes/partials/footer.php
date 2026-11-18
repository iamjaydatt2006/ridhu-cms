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
<?php
// Admin → Appearance → Footer: column toggles and titles; links come from the footer menus (App\Nav).
$ftMenu    = static fn (string $m): array => App\Nav::tree($m);
$ftSecs    = $ftMenu('footer');
$ftCompany = $ftMenu('company');
$ftLegal   = $ftMenu('legal');
$ftLink    = static fn (array $l): string => '<a href="' . e($l['url']) . '"' . ($l['new_tab'] ? ' target="_blank" rel="noopener"' : '') . '>' . e($l['label']) . '</a>';
$ftDefault = static fn (string $m): array => array_map(static fn (array $d): array => ['label' => $d[0], 'url' => base_url(ltrim($d[1], '/')), 'new_tab' => false], App\Nav::defaultLinks($m));
$ftLogo    = trim((string) (App\Settings::raw('brand_logo_light') ?? '')) !== '' && trim((string) (App\Settings::raw('ap_footer_bg') ?? '')) !== ''
    ? brand_asset('brand_logo_light', 'img/logo-light.webp') : brand_asset('brand_logo', 'img/logo.webp');
$ftCopy    = strtr(App\Appearance::get('ap_ft_copyright'), ['{{year}}' => date('Y'), '{{site_name}}' => $ftSite]);
$ftNews    = App\Appearance::on('ap_ft_newsletter');
$ftNlFlash = $_SESSION['_nl_flash'] ?? null;
unset($_SESSION['_nl_flash']);
?>
<footer class="site-footer">
  <div class="wrap">
    <div class="ft-grid">
      <?php if (App\Appearance::on('ap_ft_brand')): ?>
      <div class="ft-col ft-brand">
        <a class="ft-logo" href="<?= e(base_url()) ?>" aria-label="<?= e($ftSite) ?> home"><img src="<?= e($ftLogo) ?>" width="1200" height="177" loading="lazy" alt="<?= e($ftSite) ?>"></a>
        <?php if ($fAbout !== ''): ?><p class="ft-about"><?= e(page_text($fAbout)) ?></p><?php endif; ?>
        <div class="ft-follow"><span>Follow us</span><?= follow_icons('sm') ?></div>
      </div>
      <?php endif; ?>
      <?php if (App\Appearance::on('ap_ft_sections')): ?>
      <nav class="ft-col" aria-label="<?= e(App\Appearance::get('ap_ft_t_sections')) ?>">
        <h2 class="ft-h"><?= e(App\Appearance::get('ap_ft_t_sections')) ?></h2>
        <ul class="ft-links ft-links--2">
          <?php if ($ftSecs !== []): foreach ($ftSecs as $l): ?><li><?= $ftLink($l) ?></li><?php endforeach;
          else: foreach ($navCats as $cat): ?><li><a href="<?= e(category_url($cat['slug'])) ?>"><?= e($cat['name']) ?></a></li><?php endforeach; endif; ?>
        </ul>
      </nav>
      <?php endif; ?>
      <?php if (App\Appearance::on('ap_ft_company')): ?>
      <nav class="ft-col" aria-label="<?= e(App\Appearance::get('ap_ft_t_company')) ?>">
        <h2 class="ft-h"><?= e(App\Appearance::get('ap_ft_t_company')) ?></h2>
        <ul class="ft-links">
          <?php foreach ($ftCompany !== [] ? $ftCompany : $ftDefault('company') as $l): ?><li><?= $ftLink($l) ?></li><?php endforeach; ?>
        </ul>
      </nav>
      <?php endif; ?>
      <?php if (App\Appearance::on('ap_ft_contact') || $ftNews): ?>
      <div class="ft-col">
        <?php if (App\Appearance::on('ap_ft_contact')): ?>
        <h2 class="ft-h"><?= e(App\Appearance::get('ap_ft_t_contact')) ?></h2>
        <ul class="ft-links ft-contact">
          <?php if ($fEmail !== ''): ?><li><a href="mailto:<?= e($fEmail) ?>"><?= e($fEmail) ?></a></li><?php endif; ?>
          <?php if ($fPhone !== ''): ?><li><?= phone_links($fPhone) ?></li><?php endif; ?>
          <?php if ($fAddr !== ''): ?><li><?= e($fAddr) ?></li><?php endif; ?>
          <?php if ($fEd !== ''): ?><li>Editor-in-Chief: <?= e($fEd) ?></li><?php endif; ?>
          <?php if ($fPrgi !== ''): ?><li>PRGI Registration No: <?= e($fPrgi) ?></li><?php endif; ?>
        </ul>
        <?php endif; ?>
        <?php if ($ftNews): ?>
        <form class="ft-news" method="post" action="<?= e(base_url('newsletter.php')) ?>" id="newsletter">
          <?= csrf_field() ?>
          <h2 class="ft-h" id="ftNewsH">Newsletter</h2>
          <p id="ftNewsTx"><?= e(App\Appearance::get('ap_ft_news_text')) ?></p>
          <div class="ft-news-row">
            <label class="sr-only" for="ftNewsEmail">Email address</label>
            <input id="ftNewsEmail" type="email" name="email" required maxlength="190" autocomplete="email" placeholder="you@example.com" aria-describedby="ftNewsTx">
            <input type="text" name="website" tabindex="-1" autocomplete="off" class="hp-field" aria-hidden="true">
            <button type="submit">Subscribe</button>
          </div>
          <?php if ($ftNlFlash !== null): ?><p class="ft-news-msg" role="status"><?= e((string) $ftNlFlash) ?></p><?php endif; ?>
        </form>
        <?php endif; ?>
      </div>
      <?php endif; ?>
    </div>
    <div class="ft-bottom">
      <p><?= e($ftCopy) ?></p>
      <nav class="ft-legal" aria-label="Legal">
        <?php foreach ($ftLegal !== [] ? $ftLegal : $ftDefault('legal') as $l): ?><?= $ftLink($l) ?><?php endforeach; ?>
      </nav>
      <?php if (App\Appearance::on('ap_ft_credit')): ?><p class="ft-credit">Developed by <a href="https://gmaxmart.com" target="_blank" rel="noopener">GMaxMart.com</a></p><?php endif; ?>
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
