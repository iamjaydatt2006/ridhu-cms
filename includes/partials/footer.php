<?php
declare(strict_types=1);

/**
 * Shared site footer: closes <main>, renders the footer columns, the menu drawer, the phone bottom bar, back-to-top
 * and scripts. Every menu comes from Admin → Navigation (App\Nav locations, rendered by App\NavView).
 */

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
   identity line, copyright, colours, newsletter, credit) and Navigation (footer menus). */
$fEmail  = trim((string) setting('contact_email', ''));
$fPhone  = trim((string) setting('contact_phone', ''));
$fAddr   = App\Organization::displayAddress();   // the office address line, else the separate address fields
$fMap    = safe_http_url((string) setting('contact_map_url', ''));
$fEd     = trim((string) setting('editor_name', ''));
$fPrgi   = trim((string) setting('prgi_reg_no', ''));
$fAbout  = trim((string) setting('footer_about', ''));
$fIdent  = trim(App\Appearance::get('ap_ft_identity')) ?: trim((string) setting('site_tagline', ''));
// Navigation: every menu comes from Admin → Navigation (App\Nav locations, rendered by App\NavView)
$navCtx    ??= App\NavView::ctx($seo ?? []);
// the logo for dark backgrounds when the footer background (Branding → Footer colour or Appearance) is dark; '' = text wordmark
$ftLogo    = site_logo(trim((string) (App\Settings::raw('brand_logo_light') ?? '')) !== '' && App\Theme::footerIsDark());
$ftCopy    = strtr(App\Appearance::get('ap_ft_copyright'), ['{{year}}' => date('Y'), '{{site_name}}' => $ftSite]);
$ftNews    = App\Appearance::on('ap_ft_newsletter');
// the contact block appears only when there is something to show (a new site has no contact details yet): contact
// details, or links in the "Footer contact & support" location
$ftCtLinks = App\Nav::location('footer_contact') !== [];
$ftContact = App\Appearance::on('ap_ft_contact') && ($ftCtLinks || filter_var($fEmail, FILTER_VALIDATE_EMAIL) || ($fPhone !== '' && phone_list($fPhone) !== []) || $fAddr !== '' || trim((string) ($fEd ?? '')) !== '' || trim((string) ($fPrgi ?? '')) !== '');
$ftNlFlash = $_SESSION['_nl_flash'] ?? null;
unset($_SESSION['_nl_flash']);
$ftFollow  = follow_icons('ft-social');
$ftCols    = App\Appearance::on('ap_ft_show');
?>
<?php foreach (App\Nav::placed('above_footer') as $navLoc): if (App\Nav::location($navLoc['slug']) === []) { continue; } /* locations added in Admin → Navigation */ ?>
<nav class="sub-nav sub-nav--custom sub-nav--above-footer" aria-label="<?= e($navLoc['name']) ?>">
  <div class="wrap sub-nav-inner">
    <span class="sub-nav-label"><?= e(App\Nav::title($navLoc['slug'])) ?></span>
    <?= App\NavView::inline($navLoc['slug'], $navCtx, 'sub-nav-list') ?>
  </div>
</nav>
<?php endforeach; ?>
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
      <?php if (App\Appearance::on('ap_ft_company') && App\Nav::location('footer_company') !== []): /* the newsroom column comes first: who we are, then what we cover */ ?>
      <nav class="ft-col ft-company" aria-labelledby="ftCoH">
        <h2 class="ft-h" id="ftCoH"><?= e(App\Appearance::get('ap_ft_t_company')) ?></h2>
        <?= App\NavView::links('footer_company', $navCtx) ?>
      </nav>
      <?php endif; ?>
      <?php if (App\Appearance::on('ap_ft_sections') && App\Nav::location('footer_sections') !== []): ?>
      <nav class="ft-col ft-sections" aria-labelledby="ftSecH">
        <h2 class="ft-h" id="ftSecH"><?= e(App\Appearance::get('ap_ft_t_sections')) ?></h2>
        <?= App\NavView::links('footer_sections', $navCtx, 'ft-links ft-links--cols') ?>
      </nav>
      <?php endif; ?>
      <?php foreach (App\Nav::placed('footer_column') as $navI => $navLoc): if (App\Nav::location($navLoc['slug']) === []) { continue; } /* footer columns added in Admin → Navigation */ ?>
      <nav class="ft-col ft-custom" aria-labelledby="ftNav<?= (int) $navI ?>">
        <h2 class="ft-h" id="ftNav<?= (int) $navI ?>"><?= e($navLoc['name']) ?></h2>
        <?= App\NavView::links($navLoc['slug'], $navCtx) ?>
      </nav>
      <?php endforeach; ?>
      <?php if ($ftContact || $ftNews): ?>
      <section class="ft-col ft-contact-col" aria-labelledby="<?= $ftContact ? 'ftCtH' : 'ftNewsH' ?>">
        <?php if ($ftContact): ?>
        <h2 class="ft-h" id="ftCtH"><?= e(App\Appearance::get('ap_ft_t_contact')) ?></h2>
        <?php if ($ftCtLinks): /* Admin → Navigation → Footer contact & support */ ?>
        <nav aria-label="<?= e(App\Appearance::get('ap_ft_t_contact')) ?>"><?= App\NavView::links('footer_contact', $navCtx, 'ft-links ft-support') ?></nav>
        <?php endif; ?>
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
        <?php ob_start(); ?>
          <?php if (App\Integrations\Config::consentOn() && App\Integrations\Render::enabled()): /* reopen the cookie banner (assets/js/integrations.js) */ ?><li><button type="button" class="ft-push-btn" data-rtc-open>Cookie preferences</button></li><?php endif; ?>
          <?php $pushCfg = App\Push\Config::publicPrompt(); if ($pushCfg['toggle']): /* reader's own on / off switch (assets/js/push.js) */ ?><li class="ft-push" hidden><button type="button" class="ft-push-btn" data-push-toggle aria-pressed="false"><?= icon('bell') ?><span data-push-label><?= e($pushCfg['text']['toggle_on']) ?></span></button></li><?php endif; ?>
        <?php $ftExtra = trim((string) ob_get_clean()); /* Admin → Navigation → Footer legal, then the reader's own switches */ ?>
        <?= App\Nav::location('footer_legal') !== [] ? App\NavView::links('footer_legal', $navCtx, 'ft-legal-list', $ftExtra) : ($ftExtra !== '' ? '<ul class="ft-legal-list">' . $ftExtra . '</ul>' : '') ?>
      </nav>
      <?php if (App\Appearance::on('ap_ft_credit')): $credit = credits(); /* Admin → Settings → Branding & Credits */ ?><p class="ft-credit"><?= e($credit['text']) ?> <strong><?= e($credit['name']) ?></strong> · <?= e($credit['cms']) ?></p><?php endif; ?>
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
  <?= App\NavView::drawer('mobile_drawer', $navCtx) /* Admin → Navigation → Menu drawer */ ?>
  <?php foreach (App\Nav::placed('drawer_end') as $navLoc): if (App\Nav::location($navLoc['slug']) === []) { continue; } ?>
  <h2 class="drawer-h"><?= e($navLoc['name']) ?></h2>
  <?= App\NavView::drawer($navLoc['slug'], $navCtx) ?>
  <?php endforeach; ?>
</aside>

<!-- ====================  MOBILE BOTTOM NAV  ==================== -->
<?php if (App\Nav::location('mobile_bottom') !== []): /* Admin → Navigation → Phone bottom bar */ ?>
<nav class="bottom-nav" aria-label="Bottom navigation">
  <?= App\NavView::bottom('mobile_bottom', $navCtx) ?>
</nav>
<?php endif; ?>

<button type="button" class="to-top" id="toTop" aria-label="Back to top" title="Back to top"><?= icon('arrow-up') ?></button>

<script src="<?= asset('js/main.js') ?>?v=<?= $ver ?>" data-lightbox="<?= e(asset('js/lightbox.js') . '?v=' . (int) @filemtime(APP_ROOT . '/assets/js/lightbox.js')) ?>" defer></script>
<?php if (App\Push\Config::enabled()): ?>
<script type="application/json" id="push-config"><?= json_encode($pushCfg ?? App\Push\Config::publicPrompt(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script src="<?= asset('js/push.js') ?>?v=<?= $ver ?>" defer></script>
<?php endif; ?>
<?= App\Integrations\Render::bodyClose() /* cookie banner, "before </body>" code, AdSense loader when only units need it */ ?>
</body>
</html>
