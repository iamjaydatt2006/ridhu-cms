<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Users;

Auth::requireRole('admin');

$errors = [];
$id   = (int) ($_GET['id'] ?? 0);
$form = [
    'id' => 0, 'name' => '', 'email' => '', 'username' => '', 'role' => 'reporter',
    'designation' => '', 'status' => 'active', 'password' => '',
    'bio' => '', 'avatar' => '', 'social_twitter' => '', 'social_fb' => '',
    'expertise' => '', 'website' => '', 'social_linkedin' => '', 'social_instagram' => '', 'social_youtube' => '',
    'author_slug' => '', 'author_public' => 1, 'author_schema' => 1, 'author_slug_saved' => false,
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $form = [
        'id'             => (int) ($_POST['id'] ?? 0),
        'name'           => trim((string) ($_POST['name'] ?? '')),
        'email'          => trim((string) ($_POST['email'] ?? '')),
        'username'       => trim((string) ($_POST['username'] ?? '')),
        'role'           => (string) ($_POST['role'] ?? 'reporter'),
        'designation'    => trim((string) ($_POST['designation'] ?? '')),
        'status'         => ($_POST['status'] ?? 'active') === 'suspended' ? 'suspended' : 'active',
        'password'       => (string) ($_POST['password'] ?? ''),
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
        'author_public'    => !empty($_POST['author_public']) ? 1 : 0,
        'author_schema'    => !empty($_POST['author_schema']) ? 1 : 0,
        'author_slug_saved' => false,
    ];
    if ($form['username'] === '' && $form['email'] !== '') {
        $form['username'] = strtolower((string) preg_replace('/[^a-z0-9]+/i', '', (string) (explode('@', $form['email'])[0] ?? 'user')));
    }
    // Lock-out guard: an admin cannot demote / suspend their OWN account here.
    if ($form['id'] === (int) Auth::id()) {
        $form['role']   = 'admin';
        $form['status'] = 'active';
    }

    $av = Users::normaliseAvatar($form['avatar']);
    if ($av === null) { $errors[] = 'The profile photo must be a JPG, PNG or WebP picture from the media library (or an https address of a picture). Leave it empty to show the initial.'; }
    else { $form['avatar'] = $av; }
    if ($form['name'] === '')                                          { $errors[] = 'Full name is required.'; }
    if (!filter_var($form['email'], FILTER_VALIDATE_EMAIL))            { $errors[] = 'A valid email is required.'; }
    if ($form['username'] === '')                                      { $errors[] = 'Username is required.'; }
    if (!in_array($form['role'], ['admin', 'editor', 'reporter', 'author'], true)) { $errors[] = 'Invalid role.'; }
    if ($form['id'] === 0 && $form['password'] === '')                 { $errors[] = 'Choose a password for the new account.'; }
    if ($form['password'] !== '') {                                     // the same rules as the installer and Change password
        array_push($errors, ...App\PasswordPolicy::problems($form['password'], ['username' => $form['username'], 'email' => $form['email']]));
    }
    if ($errors === [] && Users::loginTaken($form['email'], $form['username'], $form['id'])) { $errors[] = 'That email or username is already in use.'; }
    // public profile address: typed (checked) or made from the name; only when the form has these fields
    $hasAuthorFields = !empty($_POST['author_fields']);
    if (!$hasAuthorFields) {
        // not sent (an older form or a script): the address and visibility stay as they are
    } elseif ($form['author_slug'] === '') {
        $form['author_slug'] = App\Authors::uniqueSlug($form['name'], $form['id']);
    } else {
        [$form['author_slug'], $slugErr] = App\Authors::validateSlug($form['author_slug'], $form['id']);
        if ($slugErr !== '') { $errors[] = 'Profile address: ' . $slugErr; }
    }

    if ($errors === []) {
        if ($form['id'] > 0) { Users::update($form['id'], $form); $_SESSION['_admin_flash'] = 'User updated.'; $uid = $form['id']; }
        else                 { $uid = Users::create($form); Users::update($uid, ['password' => ''] + $form); $_SESSION['_admin_flash'] = 'User created.'; }   // update() stores the profile fields create() does not know
        if ($hasAuthorFields) {
            App\Authors::setSlug($uid, $form['author_slug']);    // the old address keeps working (301)
            App\Authors::setVisibility($uid, (bool) $form['author_public'], (bool) $form['author_schema']);
        }
        redirect(base_url('admin/reporters.php'));
    }
    $id = $form['id'];
} elseif ($id > 0 && ($u = Users::find($id)) !== null) {
    $form = [
        'id' => (int) $u['id'], 'name' => $u['name'], 'email' => $u['email'], 'username' => $u['username'],
        'role' => $u['role'], 'designation' => (string) ($u['designation'] ?? ''), 'status' => $u['status'], 'password' => '',
        'bio' => (string) ($u['bio'] ?? ''), 'avatar' => (string) ($u['avatar'] ?? ''),
        'social_twitter' => (string) ($u['social_twitter'] ?? ''), 'social_fb' => (string) ($u['social_fb'] ?? ''),
        'expertise' => (string) ($u['expertise'] ?? ''), 'website' => (string) ($u['website'] ?? ''), 'social_linkedin' => (string) ($u['social_linkedin'] ?? ''),
        'social_instagram' => (string) ($u['social_instagram'] ?? ''), 'social_youtube' => (string) ($u['social_youtube'] ?? ''),
        'author_slug' => (string) ($u['author_slug'] ?? ''), 'author_public' => (int) ($u['author_public'] ?? 0), 'author_schema' => (int) ($u['author_schema'] ?? 1),
        'author_slug_saved' => ($u['status'] ?? '') === 'active',
    ];
}

$adminTitle  = $form['id'] ? 'Edit User' : 'Add User';
$adminActive = 'reporters';
require __DIR__ . '/includes/head.php';

?>
<div class="page-head">
  <div><h1><?= $form['id'] ? 'Edit User' : 'Add User' ?></h1><p><?= $form['id'] ? 'Update account &amp; author profile' : 'Create a staff / author account' ?></p></div>
  <a class="btn ghost" href="reporters.php"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i>Back to list</a>
</div>

<?php if ($errors !== []): ?>
<div class="alert alert-danger"><?= e(implode(' ', $errors)) ?></div>
<?php endif; ?>

<div class="panel">
  <div class="panel-body pad">
    <form method="post" autocomplete="off" style="display:flex;flex-direction:column;gap:16px">
      <?= csrf_field() ?>
      <input type="hidden" name="id" value="<?= (int) $form['id'] ?>">

      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:16px">
        <label class="f-label">Full name<input name="name" value="<?= e($form['name']) ?>" required></label>
        <label class="f-label">Designation<input name="designation" value="<?= e($form['designation']) ?>" placeholder="e.g. Senior Correspondent"></label>
        <label class="f-label">Email<input type="email" name="email" value="<?= e($form['email']) ?>" required></label>
        <label class="f-label">Username<input name="username" value="<?= e($form['username']) ?>" placeholder="auto from email"></label>
        <label class="f-label">Role<select name="role">
          <?php foreach (['reporter' => 'Reporter', 'author' => 'Author', 'editor' => 'Editor', 'admin' => 'Admin'] as $rv => $rl): ?>
          <option value="<?= $rv ?>"<?= $form['role'] === $rv ? ' selected' : '' ?>><?= $rl ?></option>
          <?php endforeach; ?>
        </select>
          <small style="font-weight:400;color:var(--text-mute,var(--muted))">Reporter: writes news (needs approval) &middot; Editor: more access, set on <a href="permissions.php">Permissions</a> &middot; Admin: everything &middot; Author: like Reporter (own news, needs approval) with its own column on Permissions.</small></label>
        <label class="f-label">Status<select name="status">
          <option value="active"<?= $form['status'] === 'active' ? ' selected' : '' ?>>Active</option>
          <option value="suspended"<?= $form['status'] === 'suspended' ? ' selected' : '' ?>>Suspended</option>
        </select></label>
      </div>

      <label class="f-label">Password<input type="password" name="password" placeholder="<?= $form['id'] ? 'leave blank to keep current' : 'at least ' . App\PasswordPolicy::MIN_LENGTH . ' characters' ?>" autocomplete="new-password"></label>

      <hr style="border:none;border-top:1px solid var(--line);margin:4px 0">
      <div style="font-size:var(--fs-xs);text-transform:uppercase;letter-spacing:.6px;color:var(--text-mute,var(--muted));font-weight:700">Public author profile</div>

      <div>
        <label for="av_image" style="font-size:var(--fs-sm);font-weight:600;display:block;margin-bottom:4px">Profile photo</label>
        <div style="display:flex;gap:8px">
          <input id="av_image" name="avatar" value="<?= e($form['avatar']) ?>" data-preview="#av_prev" placeholder="/assets/uploads/…  or click Upload (blank = initials)">
          <button type="button" class="btn media-pick-btn" data-target="#av_image"><i class="fa-solid fa-images" aria-hidden="true"></i>Media</button>
          <button type="button" class="btn ghost media-upload-btn" data-target="#av_image" data-crop="1:1"><i class="fa-solid fa-upload" aria-hidden="true"></i>Upload</button>
        </div>
        <div id="av_prev" class="media-prev" style="width:90px;height:90px;border-radius:50%;margin-top:8px"></div>
      </div>
      <label class="f-label">Bio<textarea name="bio" rows="3" placeholder="Short author biography shown on the public profile page" style="resize:vertical"><?= e($form['bio']) ?></textarea></label>
      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:16px">
        <label class="f-label">X / Twitter URL<input name="social_twitter" value="<?= e($form['social_twitter']) ?>" placeholder="https://x.com/..."></label>
        <label class="f-label">Facebook URL<input name="social_fb" value="<?= e($form['social_fb']) ?>" placeholder="https://facebook.com/..."></label>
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

      <?php $apCanSwitch = true; $apNameSel = 'input[name="name"]'; require __DIR__ . '/includes/author-public-fields.php'; ?>

      <div style="display:flex;gap:12px;align-items:center;margin-top:4px">
        <button class="btn" type="submit"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i><?= $form['id'] ? 'Update User' : 'Create User' ?></button>
        <a href="reporters.php" style="font-size:var(--fs-sm);color:var(--muted)">Cancel</a>
        <?php if ($form['id'] && $form['username']): ?>
        <a href="author-view.php?id=<?= (int) $form['id'] ?>" style="font-size:var(--fs-sm)">View details <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>
        <?php endif; ?>
      </div>
    </form>
  </div>
</div>
<?php require __DIR__ . '/includes/foot.php';
