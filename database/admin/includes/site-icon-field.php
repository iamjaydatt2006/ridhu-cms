<?php
defined('APP_ROOT') || exit;   // a page fragment: only included by admin pages (after includes/guard.php)
/**
 * Settings → Branding → Website icon: the current set (previews at real size, file list), upload with a preview and
 * checks before anything is generated, options (fit, background, padding), regenerate and remove. Actions post to
 * settings.php (_siteicon=…) by fetch; see App\SiteIcon.
 */
use App\SiteIcon;

$siActive = SiteIcon::active();
$siMeta   = SiteIcon::meta();
$siOpt    = SiteIcon::options();
$siDir    = SiteIcon::dir();
$siName   = site_name();
?>
<div class="set-full si" id="siteIcon" data-active="<?= $siActive ? '1' : '0' ?>">
  <div class="si-head">
    <span class="f-label-above">Website icon</span>
    <p class="hint">Upload one square image, 512×512 pixels (PNG, WebP or JPEG; transparent PNG or WebP works best). Every favicon, the Apple touch icon, Android and Windows tile icons and the web app manifest are generated from it and used on the website, in the admin and on the sign-in page.</p>
  </div>

  <div class="si-now">
    <?php if ($siActive): ?>
    <div class="si-prev" aria-label="Generated icons at their real sizes">
      <div class="si-tab" aria-hidden="true"><img src="<?= e((string) SiteIcon::url('favicon-16x16.png')) ?>" alt="" width="16" height="16"><span><?= e($siName) ?></span><i class="fa-solid fa-xmark"></i></div>
      <?php foreach ([16 => 'favicon-16x16.png', 32 => 'favicon-32x32.png', 48 => 'favicon-48x48.png', 180 => 'apple-touch-icon.png', 192 => 'android-chrome-192x192.png'] as $px => $f): ?>
      <figure class="si-size"><span class="si-box<?= $px === 180 ? ' is-apple' : '' ?>"><img src="<?= e((string) SiteIcon::url($f)) ?>" alt="" width="<?= min($px, 96) ?>" height="<?= min($px, 96) ?>"></span><figcaption><?= $px ?> px<?= $px > 96 ? ' (shown at 96)' : '' ?></figcaption></figure>
      <?php endforeach; ?>
    </div>
    <details class="si-files">
      <summary>Generated files (<?= count((array) ($siMeta['files'] ?? [])) ?>) · <?= e(date('M j, Y H:i', strtotime((string) ($siMeta['generated_at'] ?? 'now')))) ?> · <?= e((string) ($siMeta['engine'] ?? '')) ?></summary>
      <table class="si-tbl"><thead><tr><th scope="col">File</th><th scope="col">Size</th><th scope="col">Bytes</th></tr></thead><tbody>
      <?php foreach ((array) ($siMeta['files'] ?? []) as $sf): ?>
        <tr><td><a href="<?= e(asset($siDir . '/' . $sf['name'])) ?>" target="_blank" rel="noopener"><?= e((string) $sf['name']) ?></a></td><td><?= e((string) $sf['size']) ?></td><td><?= number_format((int) $sf['bytes']) ?></td></tr>
      <?php endforeach; ?>
      </tbody></table>
      <p class="hint">Source: <?= e((string) ($siMeta['source']['name'] ?? '')) ?> (<?= (int) ($siMeta['source']['width'] ?? 0) ?>×<?= (int) ($siMeta['source']['height'] ?? 0) ?>, <?= e(strtoupper((string) ($siMeta['source']['format'] ?? ''))) ?><?= !empty($siMeta['source']['alpha']) ? ', transparent' : '' ?>). The folder name changes with every new icon, so browsers load the new files at once.</p>
    </details>
    <?php else: ?>
    <p class="si-none"><img src="<?= e(SiteIcon::fallback(32)) ?>" alt="" width="32" height="32"> No website icon yet: the default icon is used. In the admin the sidebar shows the first letter of the site name.</p>
    <?php endif; ?>
  </div>

  <div class="si-upload">
    <label class="f-label-above" for="siFile"><?= $siActive ? 'Replace the icon' : 'Upload the icon' ?></label>
    <input type="file" id="siFile" accept="image/png,image/webp,image/jpeg" aria-describedby="siCheck">
    <div class="si-pick" id="siPick" hidden>
      <span class="si-box si-box-lg"><img id="siPickImg" alt="Selected image"></span>
      <div class="si-pick-tx"><b id="siPickName"></b><span id="siPickInfo" class="hint"></span><ul class="si-notes" id="siCheck" aria-live="polite"></ul></div>
    </div>
    <div class="si-opts">
      <label class="f-label">Fit<select id="siFit"><option value="contain"<?= $siOpt['fit'] === 'contain' ? ' selected' : '' ?>>Contain: show the whole image</option><option value="cover"<?= $siOpt['fit'] === 'cover' ? ' selected' : '' ?>>Cover: fill the square, trim the sides</option></select></label>
      <label class="f-label">Background<select id="siBgMode"><option value="transparent"<?= $siOpt['bg'] === '' ? ' selected' : '' ?>>Transparent</option><option value="white"<?= $siOpt['bg'] === '#ffffff' ? ' selected' : '' ?>>White</option><option value="custom"<?= $siOpt['bg'] !== '' && $siOpt['bg'] !== '#ffffff' ? ' selected' : '' ?>>Colour…</option></select></label>
      <label class="f-label si-bgc"<?= $siOpt['bg'] === '' || $siOpt['bg'] === '#ffffff' ? ' hidden' : '' ?>>Background colour<input type="color" id="siBg" value="<?= e($siOpt['bg'] !== '' ? $siOpt['bg'] : '#ffffff') ?>"></label>
      <label class="f-label"><span>Padding: <output id="siPadOut"><?= (int) $siOpt['pad'] ?></output> %</span><input type="range" id="siPad" min="0" max="20" step="1" value="<?= (int) $siOpt['pad'] ?>"></label>
    </div>
    <p class="hint">The Apple touch icon always gets a background (white when “Transparent” is chosen), because iPhones show transparent icons on black. With a background and at least 10 % padding the icon is also offered to Android as a maskable icon.</p>
    <div class="form-actions si-acts">
      <button type="button" class="btn sm" id="siGen" disabled><i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i>Generate icons</button>
      <?php if ($siActive): ?>
      <button type="button" class="btn ghost sm" id="siRegen"><i class="fa-solid fa-arrows-rotate" aria-hidden="true"></i>Regenerate with these options</button>
      <button type="button" class="btn ghost sm danger" id="siRemove"><i class="fa-solid fa-xmark" aria-hidden="true"></i>Remove custom icon (use default)</button>
      <?php endif; ?>
      <span class="hint" id="siMsg" role="status"></span>
    </div>
  </div>
</div>
<script>
(function () {
  var box = document.getElementById('siteIcon'); if (!box) return;
  var token = document.querySelector('form[enctype] input[name="_csrf"]').value;
  var $ = function (id) { return document.getElementById(id); };
  var file = $('siFile'), gen = $('siGen'), msg = $('siMsg'), notes = $('siCheck');
  var opts = function () {
    var m = $('siBgMode').value;
    return { fit: $('siFit').value, bg: m === 'transparent' ? 'transparent' : (m === 'white' ? '#ffffff' : $('siBg').value), pad: $('siPad').value };
  };
  $('siBgMode').addEventListener('change', function () { box.querySelector('.si-bgc').hidden = this.value !== 'custom'; });
  $('siPad').addEventListener('input', function () { $('siPadOut').value = this.value; });
  function note(list, cls) { (list || []).forEach(function (t) { var li = document.createElement('li'); li.className = cls; li.textContent = t; notes.appendChild(li); }); }
  function send(act, withFile) {
    var fd = new FormData(), o = opts();
    fd.append('_csrf', token); fd.append('_siteicon', act);
    Object.keys(o).forEach(function (k) { fd.append(k, o[k]); });
    if (withFile && file.files[0]) fd.append('icon', file.files[0]);
    return fetch(location.pathname, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); })
      .catch(function () { return { ok: false, errors: ['The connection to the server was lost.'] }; });
  }
  function busy(on, text) { box.querySelectorAll('.si-acts button').forEach(function (b) { b.disabled = on || (b === gen && !gen.dataset.ok); }); msg.textContent = text || ''; }
  // 1. a file is chosen: show it, then let the server check its real contents (nothing is saved yet)
  file.addEventListener('change', function () {
    var f = file.files[0]; notes.textContent = ''; gen.dataset.ok = ''; gen.disabled = true;
    if (!f) { $('siPick').hidden = true; return; }
    var url = URL.createObjectURL(f), img = $('siPickImg');
    img.onload = function () {
      $('siPickInfo').textContent = img.naturalWidth + '×' + img.naturalHeight + ' px · ' + Math.round(f.size / 1024) + ' KB';
    };
    img.src = url; $('siPickName').textContent = f.name; $('siPick').hidden = false;
    busy(true, 'Checking the image…');
    send('check', true).then(function (d) {
      notes.textContent = '';
      note(d.errors, 'is-err'); note(d.warnings, 'is-warn');
      if (d.ok) { note(['Ready: ' + d.width + '×' + d.height + ' ' + String(d.format).toUpperCase() + (d.alpha ? ', with transparency' : ', no transparency') + '.'], 'is-ok'); gen.dataset.ok = '1'; }
      busy(false, d.ok ? '' : 'This image cannot be used.');
    });
  });
  function done(d, okText) {
    if (d.ok) { try { sessionStorage.setItem('siFlash', okText + ((d.warnings || []).length ? ' Note: ' + d.warnings.join(' ') : '')); } catch (e) {} location.reload(); return; }
    notes.textContent = ''; note(d.errors, 'is-err'); busy(false, 'Nothing was changed.');
  }
  gen.addEventListener('click', function () { busy(true, 'Generating every icon size…'); send('generate', true).then(function (d) { done(d, d.unchanged ? 'These icons are already in use.' : 'Icons generated and applied to the website and admin.'); }); });
  if ($('siRegen')) $('siRegen').addEventListener('click', function () { busy(true, 'Regenerating…'); send('regenerate', false).then(function (d) { done(d, 'Icons regenerated with the new options.'); }); });
  if ($('siRemove')) $('siRemove').addEventListener('click', function () {
    if (!confirm('Remove the custom website icon? The default icon is used again and the generated files are deleted.')) return;
    busy(true, 'Removing…'); send('remove', false).then(function (d) { done(d, 'Custom icon removed; the default icon is used.'); });
  });
  try { var fl = sessionStorage.getItem('siFlash'); if (fl) { sessionStorage.removeItem('siFlash'); msg.textContent = fl; box.scrollIntoView({ block: 'start' }); } } catch (e) {}
})();
</script>
