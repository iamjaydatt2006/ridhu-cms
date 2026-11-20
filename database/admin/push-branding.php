<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';
require __DIR__ . '/includes/push-ui.php';

use App\Auth;
use App\Push\Branding;
use App\Push\Config;
use App\Push\Schema;
use App\Settings;

Auth::requireRole('admin');
Schema::ready();

/*
 * Notification icons: each image chosen here is converted into the size browsers expect (Push\Branding) and the
 * generated file becomes the default. The chosen original is remembered (push_*_src) so it can be changed later.
 */
$fields = [
    'icon'          => ['push_icon', 'icon', 'Default notification icon', 'Square logo shown next to every notification. Generated as a 192×192 PNG; transparent areas stay transparent (Android shows it in a circle).'],
    'icon_fallback' => ['push_icon_fallback', 'icon', 'Fallback icon', 'Used when no default icon is set (for example a simpler mark).'],
    'badge'         => ['push_badge', 'badge', 'Badge (Android status bar)', 'Generated as a 96×96 white silhouette: Android paints it in one colour. Use a simple shape on a transparent background; for an opaque picture the dark parts become the shape.'],
    'image'         => ['push_image', 'image', 'Default large image', 'Optional. Shown under the text by Chrome and Edge on Windows, ChromeOS and Android when a notification has no image of its own. Saved as a JPEG up to 1350 px wide; 2:1 works best.'],
];
$errors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $bg = (string) ($_POST['icon_bg'] ?? '');
    $bg = preg_match('/^#[0-9a-f]{6}$/i', $bg) && !empty($_POST['icon_bg_on']) ? strtolower($bg) : '';
    $done = [];
    foreach ($fields as $k => [$key, $kind, $label]) {
        $src = trim((string) ($_POST[$k . '_src'] ?? ''));
        if (!empty($_POST[$k . '_clear'])) {
            Settings::set($key, '');
            Settings::set($key . '_src', '');
            $done[] = $label . ' removed';
            continue;
        }
        if ($src === '' || ($src === (string) Settings::raw($key . '_src') && ($kind !== 'icon' || $bg === (string) Settings::raw('push_icon_bg')) && (string) Settings::raw($key) !== '')) {
            continue;                                                        // unchanged
        }
        $r = Branding::process($src, $kind, $bg);
        if (!$r['ok']) {
            $errors[$k] = $r['error'];
            continue;
        }
        Settings::set($key, $r['url']);
        Settings::set($key . '_src', $src);
        $done[] = $label . ' (' . $r['width'] . '×' . $r['height'] . ', ' . App\Media::humanBytes($r['bytes']) . ')';
    }
    Settings::set('push_icon_bg', $bg);
    Settings::set('push_favicon_fallback', !empty($_POST['push_favicon_fallback']) ? '1' : '0');
    if ($errors === []) {
        $_SESSION['_admin_flash'] = $done ? 'Saved: ' . implode('; ', $done) . '.' : 'Saved.';
        redirect(base_url('admin/push-branding.php'));
    }
}
$flash = $_SESSION['_admin_flash'] ?? null;
unset($_SESSION['_admin_flash']);
$bgVal = (string) (Settings::raw('push_icon_bg') ?? '');

$adminTitle = 'Notification icons';
$adminActive = 'push';
require __DIR__ . '/includes/head.php';
?>
<div class="page-head">
  <div><h1><i class="fa-solid fa-icons" aria-hidden="true"></i>Icons &amp; branding</h1><p>The default look of every notification. Pick images from the media library or upload new ones (PNG, JPEG or WebP); the right sizes are generated when you save.</p></div>
</div>
<?php push_nav('branding'); ?>
<?php if ($flash): ?><div class="alert alert-success" role="status"><?= e((string) $flash) ?></div><?php endif; ?>
<?php if ($errors): ?><div class="alert alert-danger" role="alert">Some images were not saved: <?= e(implode(' ', $errors)) ?></div><?php endif; ?>

<form method="post" class="push-composer" data-push-composer data-branding>
  <?= csrf_field() ?>
  <div class="push-main">
    <?php foreach ($fields as $k => [$key, $kind, $label, $help]):
        $cur = Config::get($key);
        $src = (string) ($_POST[$k . '_src'] ?? (Settings::raw($key . '_src') ?? '')); ?>
    <section class="panel" aria-labelledby="b-<?= $k ?>">
      <div class="panel-head"><h2 class="panel-title" id="b-<?= $k ?>"><?= e($label) ?></h2><p><?= e($help) ?></p></div>
      <div class="panel-body push-brand-row">
        <div class="push-brand-current push-brand-<?= $kind ?>">
          <?php if ($cur !== ''): ?><img src="<?= e(Config::abs($cur)) ?>?v=<?= e(substr(md5($cur), 0, 6)) ?>" alt="Current <?= e(strtolower($label)) ?>"><span class="hint">Current: <?= e(basename($cur)) ?></span>
          <?php else: ?><span class="push-brand-empty">Not set</span><?php endif; ?>
        </div>
        <div class="form-stack">
          <div class="field">
            <label for="b-<?= $k ?>-src">Source image</label>
            <div class="push-img-row">
              <span class="push-thumb" id="b-<?= $k ?>-thumb" aria-hidden="true"></span>
              <input id="b-<?= $k ?>-src" name="<?= $k ?>_src" value="<?= e($src) ?>" maxlength="500" placeholder="/assets/uploads/…" data-thumb="#b-<?= $k ?>-thumb"<?= $kind === 'icon' && $k === 'icon' ? ' data-push-field="icon"' : ($kind === 'badge' ? ' data-push-field="badge"' : ($kind === 'image' ? ' data-push-field="image"' : '')) ?><?= isset($errors[$k]) ? ' aria-invalid="true"' : '' ?>>
              <button type="button" class="btn sm ghost media-pick-btn" data-target="#b-<?= $k ?>-src"><i class="fa-solid fa-images" aria-hidden="true"></i>Library</button>
              <button type="button" class="btn sm ghost media-upload-btn" data-target="#b-<?= $k ?>-src"><i class="fa-solid fa-upload" aria-hidden="true"></i>Upload</button>
            </div>
            <?= push_err($errors, $k) ?>
          </div>
          <?php if ($cur !== ''): ?><label class="check"><input type="checkbox" name="<?= $k ?>_clear" value="1"> Remove</label><?php endif; ?>
          <?php if ($k === 'icon'): ?>
          <div class="push-grid">
            <label class="check"><input type="checkbox" name="icon_bg_on" value="1"<?= $bgVal !== '' ? ' checked' : '' ?>> Put the icon on a background colour</label>
            <label class="f-label">Background<input type="color" name="icon_bg" value="<?= e($bgVal !== '' ? $bgVal : '#ffffff') ?>"></label>
          </div>
          <?php endif; ?>
        </div>
      </div>
    </section>
    <?php endforeach; ?>
    <section class="panel">
      <div class="panel-body">
        <label class="check"><input type="checkbox" name="push_favicon_fallback" value="1"<?= Config::bool('push_favicon_fallback') ? ' checked' : '' ?>> Use the website icon (Settings → Branding → Website icon) when no notification icon is set</label>
        <p class="hint">Icon used now: <?= e(Config::icon()) ?></p>
      </div>
    </section>
    <div class="push-actions"><button class="btn" type="submit"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save and generate</button></div>
  </div>
  <aside class="push-side" aria-label="Preview">
    <section class="panel"><div class="panel-head"><h2 class="panel-title">Preview</h2><p>A sample notification with these images (the source image is shown before saving).</p></div><div class="panel-body">
      <input type="hidden" data-push-field="title" value="<?= e(Config::defaultTitle()) ?>">
      <input type="hidden" data-push-field="body" value="A sample story headline appears here, the way readers see it.">
      <?php push_previews(); ?></div></section>
  </aside>
</form>
<script src="push.js?v=<?= (int) @filemtime(__DIR__ . '/push.js') ?>" defer></script>
<?php require __DIR__ . '/includes/foot.php';
