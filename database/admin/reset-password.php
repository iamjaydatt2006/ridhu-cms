<?php

declare(strict_types=1);

/**
 * Choose a new password through an emailed link (App\PasswordReset): the link works once, for one hour. The token
 * travels in the address only on the first visit; the form posts it, and the page sends no Referer anywhere.
 */
require dirname(__DIR__) . '/includes/bootstrap.php';
require_once APP_ROOT . '/includes/auth-ui.php';
require __DIR__ . '/includes/auth-shell.php';

use App\PasswordPolicy;
use App\PasswordReset;

$token = (string) ($_POST['token'] ?? ($_GET['token'] ?? ''));
$token = preg_match('/^[a-f0-9]{64}$/', $token) ? $token : '';
$error = null;
$done = false;
$mail = null;
$account = null;
try {
    $account = $token !== '' ? PasswordReset::find($token) : null;
} catch (Throwable $e) {
    error_log('[password-reset] ' . $e->getMessage());
}
if ($account !== null && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        $error = 'The form expired. Please enter your new password again.';
    } else {
        $r = PasswordReset::complete($token, (string) ($_POST['password'] ?? ''), (string) ($_POST['confirm'] ?? ''), client_ip());
        $done = $r['ok'];
        $error = $r['ok'] ? null : $r['error'];
        $mail = $r['mail'];
    }
}

$showForm = !$done && $account !== null;
auth_shell_open('Choose a new password', $showForm ? 'reset' : '', $showForm ? 'Skip to the form' : 'Skip to the content');
?>
    <h1>Choose a new password</h1>
    <?php if ($done): ?>
    <div class="notice notice--ok" role="status"><i class="fa-solid fa-circle-check" aria-hidden="true"></i><p>Your password has been changed. You can now sign in with it.</p></div>
    <p class="auth-alt"><a class="btn btn-primary" href="login.php">Sign in</a></p>
    <?php elseif ($account === null): ?>
    <div class="notice notice--err" role="alert"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><p>This link has expired or was already used. Reset links work once, for one hour.</p></div>
    <p class="auth-alt"><a href="forgot-password.php">Ask for a new link</a></p>
    <?php else: ?>
    <p class="auth-lede">For the account <strong><?= e($account['username']) ?></strong>.</p>
    <?php if ($error !== null): ?>
    <div class="notice notice--err" role="alert"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><p><?= e($error) ?></p></div>
    <?php endif; ?>
    <form class="auth-form" id="reset" method="post" action="reset-password.php" data-guard>
      <?= csrf_field() ?>
      <input type="hidden" name="token" value="<?= e($token) ?>">
      <input type="hidden" id="r-user" value="<?= e($account['username']) ?>">
      <input type="hidden" id="r-email" value="<?= e($account['email']) ?>">
      <div class="field">
        <label class="field-label" for="r-pass">New password</label>
        <?= auth_password_input(['id' => 'r-pass', 'name' => 'password', 'autocomplete' => 'new-password', 'describedby' => 'r-pass-rules',
            'attrs' => 'maxlength="200" data-pw-meter data-user="#r-user" data-email="#r-email" data-msg-required="Choose a new password." autofocus']) ?>
        <?= auth_password_rules('r-pass', PasswordPolicy::requirements()) ?>
      </div>
      <div class="field">
        <label class="field-label" for="r-confirm">Type it again</label>
        <?= auth_password_input(['id' => 'r-confirm', 'name' => 'confirm', 'autocomplete' => 'new-password',
            'attrs' => 'maxlength="200" data-match="r-pass" data-msg-required="Type the password again."']) ?>
      </div>
      <button class="btn btn-primary auth-submit" type="submit" data-busy-label="Saving"><i class="fa-solid fa-key" aria-hidden="true"></i><span>Save the new password</span></button>
    </form>
    <?php endif; ?>
<?php
auth_shell_close();
if ($mail !== null) {
    PasswordReset::finishResponse();
    PasswordReset::deliver($mail);
}
