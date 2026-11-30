<?php

declare(strict_types=1);

/**
 * Forgot password: a staff member asks for a reset link by username or email (App\PasswordReset). The answer is the
 * same whether the account exists or not, and the email is sent after the page has been delivered.
 */
require dirname(__DIR__) . '/includes/bootstrap.php';
require_once APP_ROOT . '/includes/auth-ui.php';
require __DIR__ . '/includes/auth-shell.php';

use App\Auth;
use App\PasswordReset;

if (Auth::check()) {
    redirect(base_url('admin/index.php'));
}

$sent = false;
$error = null;
$fieldErr = null;
$identifier = '';
$mail = null;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $identifier = mb_substr(trim((string) ($_POST['identifier'] ?? '')), 0, 160);
    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        $error = 'The form expired. Please enter your username or e-mail address again.';
    } elseif ($identifier === '') {
        $fieldErr = 'Enter your username or e-mail address.';
        $error = $fieldErr;
    } else {
        try {
            $mail = PasswordReset::request($identifier, client_ip());
        } catch (Throwable $e) {
            error_log('[password-reset] ' . $e->getMessage());       // e.g. the migration has not run yet: same answer
        }
        $sent = true;
    }
}

auth_shell_open('Forgot password', $sent ? '' : 'forgot', $sent ? 'Skip to the content' : 'Skip to the form');
?>
    <h1>Forgot your password?</h1>
    <?php if ($sent): ?>
    <div class="notice notice--ok" role="status"><i class="fa-solid fa-circle-check" aria-hidden="true"></i>
      <p>If an account with that username or e-mail address exists, we have sent it a link to choose a new password. The link works for one hour. Check your spam folder if it does not arrive within a few minutes.</p></div>
    <p class="auth-alt"><a href="login.php">Back to sign in</a></p>
    <?php else: ?>
    <p class="auth-lede">Enter the username or e-mail address of your account. We will email you a link to choose a new password.</p>
    <?php if ($error !== null): ?>
    <div class="notice notice--err" role="alert"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><p><?= e($error) ?></p></div>
    <?php endif; ?>
    <form class="auth-form" id="forgot" method="post" action="forgot-password.php" data-guard>
      <?= csrf_field() ?>
      <div class="field">
        <label class="field-label" for="f-identifier">Username or e-mail address</label>
        <input id="f-identifier" type="text" name="identifier" value="<?= e($identifier) ?>" maxlength="160" autocomplete="username"
               autocapitalize="none" autocorrect="off" spellcheck="false" required autofocus
               data-msg-required="Enter your username or e-mail address."<?= auth_aria('f-identifier', $fieldErr) ?>>
        <?= auth_error('f-identifier', $fieldErr) ?>
      </div>
      <button class="btn btn-primary auth-submit" type="submit" data-busy-label="Sending"><i class="fa-solid fa-paper-plane" aria-hidden="true"></i><span>Send the reset link</span></button>
    </form>
    <p class="auth-alt">Remembered it? <a href="login.php">Sign in</a>. Without access to that mailbox, ask an administrator to set a new password in Reporters.</p>
    <?php endif; ?>
<?php
auth_shell_close();
if ($mail !== null) {
    PasswordReset::finishResponse();
    PasswordReset::deliver($mail);
}
