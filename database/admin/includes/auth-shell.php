<?php

declare(strict_types=1);

defined('APP_ROOT') || exit;   // a page fragment: only included by the admin's public pages

/**
 * The page around the forms that work without signing in (forgot / reset password): the same look as login.php.
 * auth_shell_open('Title', 'form-id', 'Skip label') … auth_shell_close(). With $formId '' the skip link goes to <main>.
 */
function auth_shell_open(string $title, string $formId, string $skipLabel): void
{
    $siteName = site_name();
    $faV = (string) @filemtime(APP_ROOT . '/assets/vendor/fontawesome/css/fontawesome.min.css');
    $v = static fn (string $f): string => (string) @filemtime(APP_ROOT . '/assets/' . $f);
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');              // the reset link (token) never leaves in a Referer header
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="no-referrer">
<title><?= e($title) ?> | <?= e($siteName) ?></title>
<?= App\SiteIcon::tags() ?>
<?= App\Appearance::fontLink() ?>
<link rel="stylesheet" href="<?= e(base_url('assets/css/site.css')) ?>?v=<?= $v('css/site.css') ?>">
<?= brand_theme_css() ?>
<?= App\Appearance::css() ?>
<link rel="stylesheet" href="<?= e(base_url('assets/vendor/fontawesome/css/fontawesome.min.css')) ?>?v=<?= $faV ?>">
<link rel="stylesheet" href="<?= e(base_url('assets/vendor/fontawesome/css/solid.min.css')) ?>?v=<?= $faV ?>">
<link rel="stylesheet" href="<?= e(base_url('assets/css/auth.css')) ?>?v=<?= $v('css/auth.css') ?>">
</head>
<body class="auth-body">
<a class="skip-link" href="#<?= e($formId !== '' ? $formId : 'main-content') ?>"><?= e($skipLabel) ?></a>
<header class="auth-top">
  <div class="auth-top-in">
    <a class="auth-logo" href="<?= e(base_url('/')) ?>"><?= site_logo_html() ?></a>
    <a class="auth-top-link" href="login.php"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i><span class="lg">Back to sign in</span><span class="sm">Sign in</span></a>
  </div>
</header>
<main class="auth-main" id="main-content" tabindex="-1">
  <div class="auth-card">
    <span class="auth-eyebrow"><?= e(cms_name()) ?> · Admin</span>
<?php
}

function auth_shell_close(): void
{
    $v = static fn (string $f): string => (string) @filemtime(APP_ROOT . '/assets/' . $f);
    ?>
  </div>
</main>
<footer class="auth-foot">
  <div class="auth-foot-in">
    <span>&copy; <?= date('Y') ?> <?= e(site_name()) ?></span>
    <span>Powered by <?= e(cms_name()) ?></span>
  </div>
</footer>
<script src="<?= e(base_url('assets/js/auth.js')) ?>?v=<?= $v('js/auth.js') ?>" defer></script>
</body>
</html>
<?php
}
