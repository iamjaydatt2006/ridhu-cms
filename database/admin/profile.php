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
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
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
    ];
    $pw = (string) ($_POST['password'] ?? '');

    if ($form['name'] === '')                 { $errors[] = 'Name is required.'; }
    if ($pw !== '' && strlen($pw) < 8)        { $errors[] = 'Password must be at least 8 characters.'; }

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
        if ($pw !== '') {
            $upd['password'] = $pw;
        }
        Users::update((int) $me['id'], $upd);
        $_SESSION['_admin_flash'] = 'Profile updated.';
        redirect(base_url('admin/profile.php'));
    }
}

$flash = $_SESSION['_admin_flash'] ?? null;
unset($_SESSION['_admin_flash']);

$adminTitle  = 'My Profile';
$adminActive = 'profile';
require __DIR__ . '/includes/head.php';

?>
<div class="page-head">
  <div><h1>My Profile</h1><p>Update your name, photo and public author details</p></div>
  <?php if (!empty($me['username'])): ?><a class="btn ghost" href="<?= e(author_url((string) $me['username'])) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i>View public profile</a><?php endif; ?>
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

      <label class="f-label">New password<input type="password" name="password" placeholder="leave blank to keep current" autocomplete="new-password"></label>

      <div><button class="btn" type="submit"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save Profile</button></div>
    </form>
  </div>
</div>
<?php require __DIR__ . '/includes/foot.php';
