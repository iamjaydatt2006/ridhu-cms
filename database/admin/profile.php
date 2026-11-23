<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Users;

// Any signed-in staff member (admin/editor/reporter) can edit their OWN profile.
$me = Users::find((int) Auth::id());
if ($me === null) {
    redirect(base_url('admin/index.php'));
}

$errors = [];
$form = [
    'name'           => $me['name'],
    'designation'    => (string) ($me['designation'] ?? ''),
    'bio'            => (string) ($me['bio'] ?? ''),
    'avatar'         => (string) ($me['avatar'] ?? ''),
    'social_twitter' => (string) ($me['social_twitter'] ?? ''),
    'social_fb'      => (string) ($me['social_fb'] ?? ''),
    'expertise'        => (string) ($me['expertise'] ?? ''),
    'website'          => (string) ($me['website'] ?? ''),
    'social_linkedin'  => (string) ($me['social_linkedin'] ?? ''),
    'social_instagram' => (string) ($me['social_instagram'] ?? ''),
    'social_youtube'   => (string) ($me['social_youtube'] ?? ''),
    'author_slug'      => (string) ($me['author_slug'] ?? ''),
    'author_public'    => (int) ($me['author_public'] ?? 0),
    'author_schema'    => (int) ($me['author_schema'] ?? 1),
    'author_slug_saved' => true,
];

/*
 * Change password: its own form. The current password is required (a session left open on a shared computer is not
 * enough), checked with the sign-in throttle; the new one must pass App\PasswordPolicy and be typed twice. On success
 * the session id is renewed and the user stays signed in.
 */
$pwErr = ['current' => null, 'new' => null, 'confirm' => null];
$pwError = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'password') {
    csrf_check();
    $cur = (string) ($_POST['current_password'] ?? '');
    $new = (string) ($_POST['new_password'] ?? '');
    $rep = (string) ($_POST['confirm_password'] ?? '');
    $ctx = ['username' => (string) $me['username'], 'email' => (string) $me['email']];
    if ($cur === '') {
        $pwErr['current'] = 'Enter your current password.';
    } elseif (Auth::throttled()) {
        $m = Auth::retryMinutes();
        $pwErr['current'] = 'Too many incorrect attempts. Wait ' . $m . ' minute' . ($m === 1 ? '' : 's') . ', then try again.';
    } elseif (!Auth::verifyCurrentPassword($cur)) {
        $pwErr['current'] = 'Your current password is incorrect.';
    }
    if ($new === '') {
        $pwErr['new'] = 'Choose a new password.';
    } elseif (($p = App\PasswordPolicy::problems($new, $ctx)) !== []) {
        $pwErr['new'] = implode(' ', $p);
    } elseif ($pwErr['current'] === null && hash_equals($cur, $new)) {
        $pwErr['new'] = 'Choose a password different from the current one.';
    }
    if ($pwErr['new'] === null && !hash_equals($new, $rep)) {
        $pwErr['confirm'] = 'The two passwords do not match.';
    }
    if (array_filter($pwErr) === []) {
        Users::setPassword((int) $me['id'], $new);
        Auth::refreshSession();
        $_SESSION['_pw_flash'] = 'Your password has been changed.';
        redirect(base_url('admin/profile.php#password'));
    }
    $pwError = 'Your password was not changed. Check the fields below.';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $form = [
        'name'           => trim((string) ($_POST['name'] ?? '')),
        'designation'    => trim((string) ($_POST['designation'] ?? '')),
        'bio'            => trim((string) ($_POST['bio'] ?? '')),
        'avatar'         => trim((string) ($_POST['avatar'] ?? '')),
        'social_twitter' => safe_http_url((string) ($_POST['social_twitter'] ?? '')),
        'social_fb'      => safe_http_url((string) ($_POST['social_fb'] ?? '')),
        'expertise'        => mb_substr(trim(strip_tags((string) ($_POST['expertise'] ?? ''))), 0, 255),
        'website'          => safe_http_url((string) ($_POST['website'] ?? '')),
        'social_linkedin'  => safe_http_url((string) ($_POST['social_linkedin'] ?? '')),
        'social_instagram' => safe_http_url((string) ($_POST['social_instagram'] ?? '')),
        'social_youtube'   => safe_http_url((string) ($_POST['social_youtube'] ?? '')),
        'author_slug'      => strtolower(trim((string) ($_POST['author_slug'] ?? ''))),
        'author_public'    => (int) ($me['author_public'] ?? 0),   // switched by administrators (Users → edit)
        'author_schema'    => (int) ($me['author_schema'] ?? 1),
        'author_slug_saved' => true,
    ];

    if ($form['name'] === '')                 { $errors[] = 'Name is required.'; }
    $hasAuthorFields = !empty($_POST['author_fields']);
    if (!$hasAuthorFields) {
        // not sent: the address stays as it is
    } elseif ($form['author_slug'] === '') {
        $form['author_slug'] = App\Authors::uniqueSlug($form['name'], (int) $me['id']);
    } else {
        [$form['author_slug'], $slugErr] = App\Authors::validateSlug($form['author_slug'], (int) $me['id']);
        if ($slugErr !== '') { $errors[] = 'Profile address: ' . $slugErr; }
    }
    $av = App\Users::normaliseAvatar($form['avatar']);
    if ($av === null) { $errors[] = 'The profile photo must be a JPG, PNG or WebP picture from the media library (or an https address of a picture). Leave it empty to show your initial.'; }
    else { $form['avatar'] = $av; }

    if ($errors === []) {
        // Preserve account fields the user may NOT change about themselves.
        $upd = [
            'name'           => $form['name'],
            'email'          => $me['email'],
            'username'       => $me['username'],
            'role'           => $me['role'],
            'status'         => $me['status'],
            'designation'    => $form['designation'],
            'bio'            => $form['bio'],
            'avatar'         => $form['avatar'],
            'social_twitter' => $form['social_twitter'],
            'social_fb'      => $form['social_fb'],
            'expertise'      => $form['expertise'], 'website' => $form['website'], 'social_linkedin' => $form['social_linkedin'],
            'social_instagram' => $form['social_instagram'], 'social_youtube' => $form['social_youtube'],
        ];
        Users::update((int) $me['id'], $upd);
        if ($hasAuthorFields) {
            App\Authors::setSlug((int) $me['id'], $form['author_slug']);   // the old address keeps working (301)
        }
        $_SESSION['_admin_flash'] = 'Profile updated.';
        redirect(base_url('admin/profile.php'));
    }
}

$flash = $_SESSION['_admin_flash'] ?? null;
$pwFlash = $_SESSION['_pw_flash'] ?? null;
unset($_SESSION['_admin_flash'], $_SESSION['_pw_flash']);

$adminTitle  = 'My Profile';
$adminActive = 'profile';
require __DIR__ . '/includes/head.php';

?>
<div class="page-head">
  <div><h1>My Profile</h1><p>Update your name, photo and public author details</p></div>
  <?php if (($myUrl = author_url((string) ($me['username'] ?? ''))) !== ''): ?><a class="btn ghost" href="<?= e($myUrl) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i>View public profile</a><?php endif; ?>
</div>

<?php if ($flash !== null): ?><div class="alert alert-success"><?= e((string) $flash) ?></div><?php endif; ?>
<?php if ($errors !== []): ?><div class="alert alert-danger"><?= e(implode(' ', $errors)) ?></div><?php endif; ?>

<div class="panel">
  <div class="panel-body pad">
    <form method="post" autocomplete="off" style="display:flex;flex-direction:column;gap:16px">
      <?= csrf_field() ?>
      <p style="font-size:var(--fs-sm);color:var(--muted);margin:0">Signed in as <strong>@<?= e($me['username']) ?></strong> &middot; <?= e($me['email']) ?> &middot; <?= e(ucfirst((string) $me['role'])) ?></p>

      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:16px">
        <label class="f-label">Full name<input name="name" value="<?= e($form['name']) ?>" required></label>
        <label class="f-label">Designation<input name="designation" value="<?= e($form['designation']) ?>" placeholder="e.g. Senior Correspondent"></label>
      </div>

      <div>
        <label for="av_image" style="font-size:var(--fs-sm);font-weight:600;display:block;margin-bottom:4px">Profile photo</label>
        <div style="display:flex;gap:8px">
          <input id="av_image" name="avatar" value="<?= e($form['avatar']) ?>" data-preview="#av_prev" placeholder="/assets/uploads/…  or click Upload (blank = initials)">
          <button type="button" class="btn media-pick-btn" data-target="#av_image"><i class="fa-solid fa-images" aria-hidden="true"></i>Media</button>
          <button type="button" class="btn ghost media-upload-btn" data-target="#av_image" data-crop="1:1"><i class="fa-solid fa-upload" aria-hidden="true"></i>Upload</button>
        </div>
        <div id="av_prev" class="media-prev" style="width:90px;height:90px;border-radius:50%;margin-top:8px"></div>
      </div>

      <label class="f-label">Bio<textarea name="bio" rows="3" placeholder="Short bio shown on your public author page" style="resize:vertical"><?= e($form['bio']) ?></textarea></label>

      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:16px">
        <label class="f-label">X / Twitter URL<input name="social_twitter" value="<?= e($form['social_twitter']) ?>" placeholder="https://x.com/…"></label>
        <label class="f-label">Facebook URL<input name="social_fb" value="<?= e($form['social_fb']) ?>" placeholder="https://facebook.com/…"></label>
      </div>
      <div class="row">
        <label class="f-label">Areas of expertise <small>(comma-separated, e.g. Courts, Elections; used as knowsAbout in structured data)</small><input name="expertise" maxlength="255" value="<?= e($form['expertise']) ?>"></label>
        <label class="f-label">Personal website<input name="website" type="url" value="<?= e($form['website']) ?>" placeholder="https://"></label>
      </div>
      <div class="row">
        <label class="f-label">LinkedIn URL<input name="social_linkedin" type="url" value="<?= e($form['social_linkedin']) ?>" placeholder="https://linkedin.com/in/…"></label>
        <label class="f-label">Instagram URL<input name="social_instagram" type="url" value="<?= e($form['social_instagram']) ?>" placeholder="https://instagram.com/…"></label>
        <label class="f-label">YouTube URL<input name="social_youtube" type="url" value="<?= e($form['social_youtube']) ?>" placeholder="https://youtube.com/@…"></label>
      </div>

      <?php $apCanSwitch = false; $apNameSel = 'input[name="name"]'; require __DIR__ . '/includes/author-public-fields.php'; ?>
      <div><button class="btn" type="submit"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save Profile</button></div>
    </form>
  </div>
</div>
<?php require_once APP_ROOT . '/includes/auth-ui.php'; ?>
<div class="panel" id="password">
  <div class="panel-head"><h2 class="panel-title">Change password</h2></div>
  <div class="panel-body pad">
    <?php if ($pwFlash !== null): ?><div class="alert alert-success" role="status"><?= e((string) $pwFlash) ?></div><?php endif; ?>
    <?php if ($pwError !== null): ?><div class="alert alert-danger" role="alert"><?= e($pwError) ?></div><?php endif; ?>
    <p style="font-size:var(--fs-sm);color:var(--muted);margin:0 0 var(--sp-4)">Enter your current password, then the new one twice. You stay signed in on this device.</p>
    <form class="pw-form" method="post" action="profile.php#password" data-guard>
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="password">
      <input type="text" name="username" value="<?= e($me['username']) ?>" autocomplete="username" hidden>
      <div class="field">
        <label class="f-label" for="pw-current">Current password</label>
        <input id="pw-current" type="password" name="current_password" autocomplete="current-password" required data-msg-required="Enter your current password."<?= auth_aria('pw-current', $pwErr['current']) ?>>
        <p class="caps-hint" data-caps-for="pw-current" hidden>Caps Lock is on</p>
        <?= auth_error('pw-current', $pwErr['current']) ?>
      </div>
      <div class="field">
        <label class="f-label" for="pw-new">New password</label>
        <input id="pw-new" type="password" name="new_password" autocomplete="new-password" required data-pw-meter data-user-value="<?= e($me['username']) ?>" data-email-value="<?= e($me['email']) ?>"
               maxlength="200" data-msg-required="Choose a new password."<?= auth_aria('pw-new', $pwErr['new'], 'pw-new-rules') ?>>
        <p class="caps-hint" data-caps-for="pw-new" hidden>Caps Lock is on</p>
        <?= auth_password_rules('pw-new', App\PasswordPolicy::requirements()) ?>
        <?= auth_error('pw-new', $pwErr['new']) ?>
      </div>
      <div class="field">
        <label class="f-label" for="pw-confirm">Confirm new password</label>
        <input id="pw-confirm" type="password" name="confirm_password" autocomplete="new-password" required data-match="pw-new" maxlength="200" data-msg-required="Type the new password again."<?= auth_aria('pw-confirm', $pwErr['confirm']) ?>>
        <?= auth_error('pw-confirm', $pwErr['confirm']) ?>
      </div>
      <div><button class="btn" type="submit" data-busy-label="Changing password"><i class="fa-solid fa-key" aria-hidden="true"></i>Change password</button></div>
    </form>
  </div>
</div>
<script src="<?= e(base_url('assets/js/auth.js')) ?>?v=<?= (int) @filemtime(APP_ROOT . '/assets/js/auth.js') ?>" defer></script>
<?php require __DIR__ . '/includes/foot.php';
