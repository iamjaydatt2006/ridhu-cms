<?php

declare(strict_types=1);

require dirname(__DIR__) . '/includes/bootstrap.php';
require_once APP_ROOT . '/includes/auth-ui.php';
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');

use App\Auth;

// Already signed in → go to the dashboard.
if (Auth::check()) {
    redirect(base_url('admin/index.php'));
}

/*
 * Sign-in. One message for an unknown account and a wrong password (Auth::login takes as long for both), so the
 * page never tells whether a username or e-mail address exists. Too many failures from one IP address get their own
 * message: that says nothing about any account. An expired form token shows a message instead of a bare error page.
 */
$error = null;
$fieldErr = ['identifier' => null, 'password' => null];
$notice = isset($_GET['signed_out']) ? 'You have signed out.' : null;
$identifier = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $identifier = mb_substr(trim((string) ($_POST['identifier'] ?? '')), 0, 160);
    $password   = (string) ($_POST['password'] ?? '');
    $notice = null;

    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        // Two different causes, two different messages: the browser sent no session at all (cookies blocked, or the
        // session expired on the server) or it sent a form from an older visit.
        $error = empty($_SESSION['_csrf']) || !isset($_COOKIE['topsid'])
            ? 'Your session expired or this browser did not keep its session cookie. The form has been reloaded; enter your details again. If this keeps happening, allow cookies for this site.'
            : 'The sign-in form expired (it was opened in another tab or is too old). Enter your details again.';
            } elseif ($identifier === '' || $password === '') {
        $fieldErr['identifier'] = $identifier === '' ? 'Enter your username or e-mail address.' : null;
        $fieldErr['password'] = $password === '' ? 'Enter your password.' : null;
        $error = 'Enter your username or e-mail address and your password.';
    } else {
        switch (Auth::login($identifier, $password)) {
            case Auth::OK:
                redirect(base_url('admin/index.php'));
            case Auth::THROTTLED:
                $m = Auth::retryMinutes();
                $error = 'Too many unsuccessful sign-in attempts from your network. Wait ' . $m . ' minute' . ($m === 1 ? '' : 's') . ', then try again.';
                http_response_code(429);
                header('Retry-After: ' . ($m * 60));
                break;
            case Auth::UNAVAILABLE:
                // Not a wrong password and not counted as one: the server could not check. Safe to press Sign in again.
                $ref = (string) (App\AppErrors::event('auth', 'error', 'Sign-in answered "temporarily unavailable"', [], 503)['ref'] ?? '');
                $error = 'The website could not check your details just now because the server is busy or restarting. Your password has not been counted as wrong. Wait a few seconds and press Sign in again.'
                    . ($ref !== '' ? ' (Reference ' . $ref . ')' : '');
                http_response_code(503);
                header('Retry-After: 10');
                break;
            default:
                $error = 'The username, e-mail address or password is incorrect.';
        }
    }
}

$siteName = site_name();
$help = trim((string) setting('contact_general_email', (string) setting('contact_email', '')));
$faV = (string) @filemtime(APP_ROOT . '/assets/vendor/fontawesome/css/fontawesome.min.css');
$v = static fn (string $f): string => (string) @filemtime(APP_ROOT . '/assets/' . $f);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="same-origin">
<title>Sign in | <?= e($siteName) ?></title>
<?= App\SiteIcon::tags() ?>
<?= App\Appearance::fontLink() ?>
<link rel="stylesheet" href="<?= e(base_url('assets/css/site.css')) ?>?v=<?= $v('css/site.css') ?>">
<?= brand_theme_css() /* Settings → Branding colours, as on the website */ ?>
<?= App\Appearance::css() ?>
<link rel="stylesheet" href="<?= e(base_url('assets/vendor/fontawesome/css/fontawesome.min.css')) ?>?v=<?= $faV ?>">
<link rel="stylesheet" href="<?= e(base_url('assets/vendor/fontawesome/css/solid.min.css')) ?>?v=<?= $faV ?>">
<link rel="stylesheet" href="<?= e(base_url('assets/css/auth.css')) ?>?v=<?= $v('css/auth.css') ?>">
</head>
<body class="auth-body">
<a class="skip-link" href="#signin">Skip to the sign-in form</a>
<header class="auth-top">
  <div class="auth-top-in">
    <a class="auth-logo" href="<?= e(base_url('/')) ?>"><?= site_logo_html() ?></a>
    <a class="auth-top-link" href="<?= e(base_url('/')) ?>"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i><span class="lg">Back to <?= e($siteName) ?></span><span class="sm">Website</span></a>
  </div>
</header>

<main class="auth-main" id="main-content">
  <div class="auth-card">
    <span class="auth-eyebrow"><?= e(cms_name()) ?> · Admin</span>
    <h1>Sign in</h1>
    <p class="auth-lede">Sign in to manage <?= e($siteName) ?>.</p>

    <?php if ($notice !== null): ?>
    <div class="notice notice--ok" role="status"><i class="fa-solid fa-circle-check" aria-hidden="true"></i><p><?= e($notice) ?></p></div>
    <?php endif; ?>
    <?php if ($error !== null): ?>
    <div class="notice notice--err" role="alert" id="signin-error"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><p><?= e($error) ?></p></div>
    <?php endif; ?>

    <form class="auth-form" id="signin" method="post" action="login.php" data-guard>
      <?= csrf_field() ?>
      <div class="field">
        <label class="field-label" for="f-identifier">Username or e-mail address</label>
        <input id="f-identifier" type="text" name="identifier" value="<?= e($identifier) ?>" maxlength="160"
               autocomplete="username" autocapitalize="none" autocorrect="off" spellcheck="false" required
               data-msg-required="Enter your username or e-mail address."<?= auth_aria('f-identifier', $fieldErr['identifier']) ?><?= $identifier === '' ? ' autofocus' : '' ?>>
        <?= auth_error('f-identifier', $fieldErr['identifier']) ?>
      </div>
      <div class="field">
        <label class="field-label" for="f-password">Password</label>
        <?= auth_password_input(['id' => 'f-password', 'name' => 'password', 'autocomplete' => 'current-password', 'error' => $fieldErr['password'],
            'attrs' => 'data-msg-required="Enter your password."' . ($identifier !== '' ? ' autofocus' : '')]) ?>
        <?= auth_error('f-password', $fieldErr['password']) ?>
      </div>
      <button class="btn btn-primary auth-submit" type="submit" data-busy-label="Signing in"><i class="fa-solid fa-right-to-bracket" aria-hidden="true"></i><span>Sign in</span></button>
    </form>

    <p class="auth-alt"><a href="forgot-password.php">Forgot your password?</a> We email you a link to choose a new one<?php if ($help !== ''): ?>, or
      <a href="mailto:<?= e($help) ?>?subject=<?= rawurlencode('Admin password reset: ' . $siteName) ?>">contact the site administrator</a><?php endif; ?>.</p>
  </div>
</main>

<footer class="auth-foot">
  <div class="auth-foot-in">
    <span>&copy; <?= date('Y') ?> <?= e($siteName) ?></span>
    <span>Powered by <?= e(cms_name()) ?></span>
  </div>
</footer>
<script src="<?= e(base_url('assets/js/auth.js')) ?>?v=<?= $v('js/auth.js') ?>" defer></script>
</body>
</html>
