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
$ftSite = site_name();
?>
</main>
<?php if ($adFoot = ad_slot('footer')): /* every page (Integrations & Monetization → Advertising) */ ?><aside class="wrap tp-ad" aria-label="Advertisement above the footer"><div class="lbl" aria-hidden="true">Advertisement</div><?= $adFoot ?></aside><?php endif; ?>

<!-- ====================  FOOTER  ==================== -->
<?php
/* Everything here is configured in the admin, nothing is hard-coded:
   Site Settings (about text, contact, social links, logos), Appearance → Footer (columns, titles,
   identity line, copyright, colours, newsletter, credit) and Appearance → Navigation (footer menus). */
$fEmail  = trim((string) setting('contact_email', ''));
$fPhone  = trim((string) setting('contact_phone', ''));
$fAddr   = App\Organization::displayAddress();   // the office address line, else the separate address fields
$fMap    = safe_http_url((string) setting('contact_map_url', ''));
$fEd     = trim((string) setting('editor_name', ''));
$fPrgi   = trim((string) setting('prgi_reg_no', ''));
$fAbout  = trim((string) setting('footer_about', ''));
$fIdent  = trim(App\Appearance::get('ap_ft_identity')) ?: trim((string) setting('site_tagline', ''));
$ftMenu    = static fn (string $m): array => App\Nav::tree($m);
$ftSecs    = $ftMenu('footer');
$ftCompany = $ftMenu('company');
$ftLegal   = $ftMenu('legal');
$ftLink    = static function (array $l): string {
    $ext  = !empty($l['external']) || !empty($l['new_tab']);
    $feed = (bool) preg_match('#/(feed(\.xml|\.json)?|rss\.xml|atom\.xml)$#', (string) parse_url((string) $l['url'], PHP_URL_PATH));
    return '<a href="' . e((string) $l['url']) . '"' . ($ext ? ' target="_blank" rel="noopener"' : '') . '>'
        . ($feed ? icon('rss', 'ft-ic') : '') . e((string) $l['label'])
        . ($ext ? icon('arrow-up-right-from-square', 'ft-ext') . '<span class="sr-only"> (opens in a new tab)</span>' : '') . '</a>';
};
$ftDefault = static fn (string $m): array => array_map(static fn (array $d): array => ['label' => $d[0], 'url' => base_url(ltrim($d[1], '/')), 'new_tab' => false], App\Nav::defaultLinks($m));
// the logo for dark backgrounds when the footer background (Branding → Footer colour or Appearance) is dark; '' = text wordmark
$ftLogo    = site_logo(trim((string) (App\Settings::raw('brand_logo_light') ?? '')) !== '' && App\Theme::footerIsDark());
$ftCopy    = strtr(App\Appearance::get('ap_ft_copyright'), ['{{year}}' => date('Y'), '{{site_name}}' => $ftSite]);
$ftNews    = App\Appearance::on('ap_ft_newsletter');
// the contact block appears only when there is something to show (a new site has no contact details yet)
$ftContact = App\Appearance::on('ap_ft_contact') && (filter_var($fEmail, FILTER_VALIDATE_EMAIL) || ($fPhone !== '' && phone_list($fPhone) !== []) || $fAddr !== '' || trim((string) ($fEd ?? '')) !== '' || trim((string) ($fPrgi ?? '')) !== '');
$ftNlFlash = $_SESSION['_nl_flash'] ?? null;
unset($_SESSION['_nl_flash']);
$ftFollow  = follow_icons('ft-social');
$ftCols    = App\Appearance::on('ap_ft_show');
?>
<footer class="site-footer" aria-labelledby="ftTitle">
  <h2 class="sr-only" id="ftTitle"><?= e($ftSite) ?> — site information</h2>
  <?php if ($ftCols): ?>
  <div class="wrap ft-main">
    <div class="ft-grid">
      <?php if (App\Appearance::on('ap_ft_brand')): ?>
      <section class="ft-col ft-brand" aria-label="About <?= e($ftSite) ?>">
        <a class="ft-logo" href="<?= e(base_url()) ?>" aria-label="<?= e($ftSite) ?> home"><?php if ($ftLogo !== ''): $ftDims = seo_img_dims((string) preg_replace('/\?.*$/', '', $ftLogo)); ?><img src="<?= e($ftLogo) ?>"<?= $ftDims ? ' width="' . $ftDims[0] . '" height="' . $ftDims[1] . '"' : '' ?> loading="lazy" alt="<?= e($ftSite) ?>"><?php else: ?><span class="wordmark"><?= e($ftSite) ?></span><?php endif; ?></a>
        <?php if ($fAbout !== ''): ?><p class="ft-about"><?= e(page_text($fAbout)) ?></p><?php endif; ?>
        <?php if ($fIdent !== ''): ?><p class="ft-ident"><?= icon('check', 'ft-ic') ?><span><?= e($fIdent) ?></span></p><?php endif; ?>
        <?php if (str_contains($ftFollow, '<a ')): ?>
        <div class="ft-follow"><h3 class="ft-sub">Follow <?= e($ftSite) ?></h3><?= $ftFollow ?></div>
        <?php endif; ?>
      </section>
      <?php endif; ?>
      <?php if (App\Appearance::on('ap_ft_sections')): ?>
      <nav class="ft-col ft-sections" aria-labelledby="ftSecH">
        <h2 class="ft-h" id="ftSecH"><?= e(App\Appearance::get('ap_ft_t_sections')) ?></h2>
        <ul class="ft-links ft-links--cols">
          <?php if ($ftSecs !== []): foreach ($ftSecs as $l): ?><li><?= $ftLink($l) ?></li><?php endforeach;
          else: foreach ($navCats as $cat): ?><li><a href="<?= e(category_url($cat['slug'])) ?>"><?= e($cat['name']) ?></a></li><?php endforeach; endif; ?>
          <li><a href="<?= e(articles_archive_url()) ?>">All articles</a></li>
          <li><a href="<?= e(categories_url()) ?>">All categories</a></li>
          <li><a href="<?= e(tags_url()) ?>">All topics</a></li>
        </ul>
      </nav>
      <?php endif; ?>
      <?php if (App\Appearance::on('ap_ft_company')): ?>
      <nav class="ft-col ft-company" aria-labelledby="ftCoH">
        <h2 class="ft-h" id="ftCoH"><?= e(App\Appearance::get('ap_ft_t_company')) ?></h2>
        <ul class="ft-links">
          <?php foreach ($ftCompany !== [] ? $ftCompany : $ftDefault('company') as $l): ?><li><?= $ftLink($l) ?></li><?php endforeach; ?>
        </ul>
      </nav>
      <?php endif; ?>
      <?php if ($ftContact || $ftNews): ?>
      <section class="ft-col ft-contact-col" aria-labelledby="<?= $ftContact ? 'ftCtH' : 'ftNewsH' ?>">
        <?php if ($ftContact): ?>
        <h2 class="ft-h" id="ftCtH"><?= e(App\Appearance::get('ap_ft_t_contact')) ?></h2>
        <address class="ft-contact">
          <ul class="ft-links">
            <?php if (filter_var($fEmail, FILTER_VALIDATE_EMAIL)): ?><li class="ft-ci"><?= icon('envelope', 'ft-ic') ?><a href="mailto:<?= e($fEmail) ?>"><?= e($fEmail) ?></a></li><?php endif; ?>
            <?php if ($fPhone !== '' && phone_list($fPhone) !== []): ?><li class="ft-ci"><?= icon('phone', 'ft-ic') ?><span><?= phone_links($fPhone) ?></span></li><?php endif; ?>
            <?php if ($fAddr !== ''): ?><li class="ft-ci"><?= icon('location-dot', 'ft-ic') ?><span><?= e($fAddr) ?><?php if ($fMap !== ''): ?><a class="ft-map" href="<?= e($fMap) ?>" target="_blank" rel="noopener">View on Google Maps<?= icon('arrow-up-right-from-square', 'ft-ext') ?><span class="sr-only"> (opens in a new tab)</span></a><?php endif; ?></span></li><?php endif; ?>
          </ul>
        </address>
        <?php if ($fEd !== '' || $fPrgi !== ''): ?>
        <dl class="ft-meta">
          <?php if ($fEd !== ''): ?><div><dt>Editor-in-Chief</dt><dd><?= e($fEd) ?></dd></div><?php endif; ?>
          <?php if ($fPrgi !== ''): ?><div><dt>PRGI Reg. No.</dt><dd><?= e($fPrgi) ?></dd></div><?php endif; ?>
        </dl>
        <?php endif; ?>
        <?php endif; ?>
        <?php if ($ftNews): ?>
        <form class="ft-news" method="post" action="<?= e(base_url('newsletter.php')) ?>" id="newsletter" aria-labelledby="ftNewsH">
          <?= csrf_field() ?>
          <h3 class="ft-sub" id="ftNewsH">Newsletter</h3>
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
      </section>
      <?php endif; ?>
    </div>
  </div>
  <?php endif; ?>
  <div class="ft-bottom">
    <div class="wrap ft-bottom-in">
      <p class="ft-copy"><?= e($ftCopy) ?></p>
      <nav class="ft-legal" aria-label="Legal">
        <ul><?php foreach ($ftLegal !== [] ? $ftLegal : $ftDefault('legal') as $l): ?><li><?= $ftLink($l) ?></li><?php endforeach; ?>
          <?php if (App\Integrations\Config::consentOn() && App\Integrations\Render::enabled()): /* reopen the cookie banner (assets/js/integrations.js) */ ?><li><button type="button" class="ft-push-btn" data-rtc-open>Cookie preferences</button></li><?php endif; ?>
          <?php $pushCfg = App\Push\Config::publicPrompt(); if ($pushCfg['toggle']): /* reader's own on / off switch (assets/js/push.js) */ ?><li class="ft-push" hidden><button type="button" class="ft-push-btn" data-push-toggle aria-pressed="false"><?= icon('bell') ?><span data-push-label><?= e($pushCfg['text']['toggle_on']) ?></span></button></li><?php endif; ?></ul>
      </nav>
      <?php if (App\Appearance::on('ap_ft_credit')): ?><p class="ft-credit">Developed by <a href="https://jaydatt.pages.dev/" target="_blank" rel="noopener author">Jaydatt Khodave<span class="sr-only"> (opens in a new tab)</span></a></p><?php endif; ?>
    </div>
  </div>
</footer>

<!-- ====================  MOBILE DRAWER  ==================== -->
<div class="drawer-overlay" id="drawerOverlay"></div>
<aside class="drawer" id="drawer" aria-label="All sections">
  <div class="drawer-head">
    <?= site_logo_html() ?>
    <button type="button" class="icon-btn drawer-close" id="drawerClose" aria-label="Close" title="Close"><?= icon('close') ?></button>
  </div>
  <ul class="drawer-nav">
    <li><a href="<?= e(base_url()) ?>">Home</a></li>
    <li><a href="<?= e(base_url('search')) ?>">Search</a></li>
    <li><a href="<?= e(articles_archive_url()) ?>">All articles</a></li>
    <li><a href="<?= e(categories_url()) ?>">All categories</a></li>
    <li><a href="<?= e(tags_url()) ?>">All topics</a></li>
    <?php foreach ($navCats as $cat): ?>
    <li><a href="<?= e(category_url($cat['slug'])) ?>"><?= e($cat['name']) ?></a></li>
    <?php endforeach; ?>
    <?php if (App\WebStories::latestPublished() !== null): ?>
    <li><a href="<?= e(base_url('web-stories/')) ?>">Web Stories</a></li>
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
    <li><a href="<?= e(base_url('web-stories/')) ?>"<?= $bnPath === '/web-stories' || $bnPath === '/web-stories.php' || str_starts_with($bnPath, '/web-story/') ? ' class="active" aria-current="page"' : '' ?>><?= icon('stories') ?><span>Stories</span></a></li>
    <li><a href="<?= e(base_url('contact-us.php')) ?>"<?= $bnAt('/contact-us.php', '/contact-us') ?>><?= icon('phone') ?><span>Contact</span></a></li>
    <li><a href="#drawer" id="bnMenu" aria-controls="drawer"><?= icon('menu') ?><span>Menu</span></a></li>
  </ul>
</nav>

<button type="button" class="to-top" id="toTop" aria-label="Back to top" title="Back to top"><?= icon('arrow-up') ?></button>

<script src="<?= asset('js/main.js') ?>?v=<?= $ver ?>" data-lightbox="<?= e(asset('js/lightbox.js') . '?v=' . (int) @filemtime(APP_ROOT . '/assets/js/lightbox.js')) ?>" defer></script>
<?php if (App\Push\Config::enabled()): ?>
<script type="application/json" id="push-config"><?= json_encode($pushCfg ?? App\Push\Config::publicPrompt(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script src="<?= asset('js/push.js') ?>?v=<?= $ver ?>" defer></script>
<?php endif; ?>
<?= App\Integrations\Render::bodyClose() /* cookie banner, "before </body>" code, AdSense loader when only units need it */ ?>
</body>
</html>
