<?php

declare(strict_types=1);

require dirname(__DIR__) . '/includes/bootstrap.php';
header('X-Robots-Tag: noindex, nofollow');

use App\Auth;

// Already signed in → go to the dashboard.
if (Auth::check()) {
    redirect(base_url('admin/index.php'));
}

$error = null;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_check();
    $identifier = trim((string) ($_POST['identifier'] ?? ''));
    $password   = (string) ($_POST['password'] ?? '');

    if ($identifier === '' || $password === '') {
        $error = 'Please enter your username/email and password.';
    } elseif (Auth::attempt($identifier, $password)) {
        redirect(base_url('admin/index.php'));
    } else {
        $error = 'Invalid credentials, or too many attempts. Please try again.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<title>Login | <?= e(setting('site_name', 'Blue Tick News')) ?> Admin</title>
<link rel="icon" href="<?= e(brand_asset('brand_favicon', 'img/favicon-192.png')) ?>">
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="admin.css?v=<?= filemtime(__DIR__ . '/admin.css') ?>">
<?= brand_theme_css() /* login page follows the same Branding colour theme */ ?>
</head>
<body>
<a class="skip-link" href="#main-content">Skip to sign-in form</a>
<main class="login-wrap" id="main-content"><div class="login-card">
  <img class="logo" src="<?= e(brand_asset('brand_logo', 'img/logo.webp')) ?>" width="1200" height="177" alt="<?= e(setting('site_name', 'Blue Tick News')) ?>" title="<?= e(setting('site_name', 'Blue Tick News')) ?>"><br>
  <span class="badge">ADMIN PANEL</span>
  <h1>Welcome back</h1>
  <div class="sub">Sign in to manage <?= e(setting('site_name', 'Blue Tick News')) ?></div>

  <?php if ($error !== null): ?>
  <div class="alert alert-danger"><?= e($error) ?></div>
  <?php endif; ?>

  <form id="adminLoginForm" method="post" action="login.php" autocomplete="on">
    <?= csrf_field() ?>
    <div class="field"><label for="f-identifier">Username or Email</label><input id="f-identifier" class="inp" type="text" name="identifier" value="<?= e($_POST['identifier'] ?? '') ?>" placeholder="admin" required autofocus></div>
    <div class="field"><label for="adminPw">Password</label>
      <div class="pw-wrap">
        <input class="inp" id="adminPw" type="password" name="password" placeholder="••••••••" autocomplete="current-password" required>
        <button class="pw-eye" type="button" id="pwEye" aria-label="Show password" aria-pressed="false" title="Show password">
          <i class="fa-solid fa-eye eye-on" aria-hidden="true"></i><i class="fa-solid fa-eye-slash eye-off" aria-hidden="true"></i>
        </button>
      </div>
    </div>
    <button class="btn" type="submit"><i class="fa-solid fa-right-to-bracket" aria-hidden="true"></i>Sign In</button>
  </form>
  <script>
  (function () {
    var i = document.getElementById('adminPw'), b = document.getElementById('pwEye');
    if (!i || !b) return;
    b.addEventListener('click', function () {
      var show = i.type === 'password';
      i.type = show ? 'text' : 'password';
      b.classList.toggle('on', show);
      b.setAttribute('aria-pressed', show ? 'true' : 'false');
      var t = show ? 'Hide password' : 'Show password';
      b.setAttribute('aria-label', t); b.title = t;
      i.focus();
    });
  })();
  </script>
  <?php $loginHelp = trim((string) setting('contact_general_email', (string) setting('contact_email', ''))); ?>
  <div class="alt">Forgot password? <?php if ($loginHelp !== ''): ?><a href="mailto:<?= e($loginHelp) ?>?subject=<?= rawurlencode('Admin password reset') ?>">Ask the administrator</a><?php else: ?>Ask the site administrator to reset it.<?php endif; ?></div>
</div></main>
</body>
</html>
