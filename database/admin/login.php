<?php

declare(strict_types=1);

require dirname(__DIR__) . '/includes/bootstrap.php';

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
<div class="login-wrap"><div class="login-card">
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
          <svg class="eye-on" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5C6.5 5 2.1 8.4 1 12c1.1 3.6 5.5 7 11 7s9.9-3.4 11-7c-1.1-3.6-5.5-7-11-7zm0 11.5a4.5 4.5 0 110-9 4.5 4.5 0 010 9zm0-7a2.5 2.5 0 100 5 2.5 2.5 0 000-5z"/></svg>
          <svg class="eye-off" viewBox="0 0 24 24" aria-hidden="true"><path d="M2.3 3.7L3.7 2.3l18 18-1.4 1.4-3.2-3.2A12 12 0 0112 19C6.5 19 2.1 15.6 1 12c.6-1.9 1.9-3.7 3.7-5.1L2.3 3.7zM12 7a5 5 0 015 5c0 .6-.1 1.1-.3 1.6l-1.6-1.6A3 3 0 0012 9l-1.6-1.6C10.9 7.1 11.4 7 12 7zm0-2c5.5 0 9.9 3.4 11 7-.5 1.5-1.5 3-2.9 4.2l-1.4-1.4A8.6 8.6 0 0021 12c-1.1-2.9-4.5-5-9-5-.9 0-1.7.1-2.5.3L7.9 5.7C9.2 5.2 10.6 5 12 5z"/></svg>
        </button>
      </div>
    </div>
    <button class="btn" type="submit">Sign In</button>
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
  <div class="alt">Forgot password? <a href="#">Contact the administrator</a></div>
</div></div>
</body>
</html>
