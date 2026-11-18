<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Media;

Auth::requirePermission('media');

$uploadDir = dirname(__DIR__) . '/assets/uploads';
$errors    = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'delete') {
        $url = Media::delete((int) ($_POST['id'] ?? 0));
        if ($url !== null) {
            $path = dirname(__DIR__) . '/' . ltrim((string) preg_replace('#^/+#', '', $url), '/');
            if (is_file($path) && str_starts_with(realpath($path) ?: '', realpath($uploadDir) ?: 'x')) {
                @unlink($path);
                Media::deleteVariants($path);
            }
        }
        $_SESSION['_admin_flash'] = 'Media deleted.';
        redirect(base_url('admin/media.php'));
    }

    if ($action === 'update_meta') {
        $mid = (int) ($_POST['id'] ?? 0);
        $ok  = $mid > 0 && Media::updateMeta($mid, $_POST);
        if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch') {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => $ok, 'message' => $ok ? 'Image details saved.' : 'Image not found.']);
            exit;
        }
        $_SESSION['_admin_flash'] = $ok ? 'Image details saved.' : 'Image not found.';
        redirect(base_url('admin/media.php'));
    }

    // upload
    if (isset($_FILES['file']) && ($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        try {
            $up = Media::storeUpload($_FILES['file'], [
                'by' => Auth::id(), 'alt' => trim((string) ($_POST['alt_text'] ?? '')),
                'hint' => trim((string) ($_POST['alt_text'] ?? '')),
            ]);
            $_SESSION['_admin_flash'] = $up['duplicate'] ? 'This image is already in the library — the existing copy is used.' : 'Image uploaded.';
            redirect(base_url('admin/media.php'));
        } catch (\RuntimeException $e) {
            $errors[] = $e->getMessage();
        }
    }
}

$allMedia = Media::all();
$mTotal   = count($allMedia);
$mPages   = max(1, (int) ceil($mTotal / 24));
$mPage    = min(max(1, (int) ($_GET['page'] ?? 1)), $mPages);
$media    = array_slice($allMedia, ($mPage - 1) * 24, 24);
$flash = $_SESSION['_admin_flash'] ?? null;
unset($_SESSION['_admin_flash']);

$adminTitle  = 'Media Library';
$adminActive = 'media';
require __DIR__ . '/includes/head.php';

?>
<div class="page-head">
  <div><h1>Media Library</h1><p><?= count($media) ?> item<?= count($media) === 1 ? '' : 's' ?> &middot; max 2 MB &middot; JPG / PNG / GIF / WebP</p></div>
</div>

<?php if ($flash !== null): ?>
<div class="alert alert-success"><?= e((string) $flash) ?></div>
<?php endif; ?>
<?php if ($errors !== []): ?>
<div class="alert alert-danger"><?= e(implode(' ', $errors)) ?></div>
<?php endif; ?>

<!-- Upload -->
<div class="panel" style="margin-bottom:20px">
  <div class="panel-body pad">
    <form method="post" enctype="multipart/form-data">
      <?= csrf_field() ?>
      <div class="wp-dropzone" id="wpDrop">
        <i class="fa-solid fa-cloud-arrow-up fa-2x" aria-hidden="true"></i>
        <p><strong>Drop an image here</strong> or <label class="wp-pick">select a file<input type="file" name="file" id="wpFile" accept="image/jpeg,image/png,image/gif,image/webp" required hidden></label></p>
        <small>JPG, PNG, GIF or WebP &middot; up to 2 MB</small>
        <div class="wp-fname" id="wpFileName"></div>
      </div>
      <div style="display:flex;gap:12px;margin-top:16px;align-items:flex-end;flex-wrap:wrap">
        <label style="flex:1;min-width:220px;display:flex;flex-direction:column;gap:4px;font-size:var(--fs-sm);font-weight:600">Alt text (optional)<input name="alt_text"></label>
        <button class="btn" type="submit"><i class="fa-solid fa-upload" aria-hidden="true"></i>Upload</button>
      </div>
    </form>
  </div>
</div>

<!-- Library grid -->
<div class="panel">
  <div class="panel-body pad">
    <?php if ($media === []): ?>
      <p style="text-align:center;padding:32px;color:var(--muted)">No media yet &mdash; drop or select an image above.</p>
    <?php else: ?>
    <div class="wp-grid">
      <?php foreach ($media as $m): $u = base_url((string) $m['url']); $mAlt = ($m['alt_text'] ?? '') !== '' ? (string) $m['alt_text'] : (trim((string) ($m['title'] ?? '')) !== '' ? (string) $m['title'] : 'Image without a description'); ?>
      <button type="button" class="wp-thumb"
        data-url="<?= e($u) ?>"
        data-alt="<?= e((string) ($m['alt_text'] ?? '')) ?>"
        data-title="<?= e((string) ($m['title'] ?? '')) ?>"
        data-caption="<?= e((string) ($m['caption'] ?? '')) ?>"
        data-description="<?= e((string) ($m['description'] ?? '')) ?>"
        data-dim="<?= (int) $m['width'] ?> &times; <?= (int) $m['height'] ?>"
        data-size="<?= (int) $m['size_kb'] ?> KB"
        data-date="<?= e($m['created_at'] ? fmt_date($m['created_at'], 'M j, Y') : '') ?>"
        data-id="<?= (int) $m['id'] ?>">
        <img src="<?= e($u) ?>" alt="<?= e($mAlt) ?>" loading="lazy">
      </button>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?= admin_pager($mPage, $mPages, 'media.php') ?>
  </div>
</div>

<!-- Attachment details modal -->
<div class="wp-modal" id="wpModal" hidden>
  <div class="wp-modal-box">
    <button type="button" class="wp-modal-x" id="wpModalX" title="Close" aria-label="Close attachment details"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
    <div class="wp-modal-grid">
      <div class="wp-modal-img"><img id="wpmImg" src="" alt=""></div>
      <div class="wp-modal-info">
        <h2 class="wp-modal-h" id="wpmTitle">Attachment details</h2>
        <dl>
          <dt>Dimensions</dt><dd id="wpmDim"></dd>
          <dt>File size</dt><dd id="wpmSize"></dd>
          <dt>Uploaded</dt><dd id="wpmDate"></dd>
        </dl>
        <form id="wpmMeta" method="post" class="form-stack" novalidate>
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="update_meta">
          <input type="hidden" name="id" id="wpmMetaId" value="">
          <div class="field"><label for="wpmAltIn">Alternative text <small>(what the picture shows, for screen readers; leave empty if purely decorative)</small></label>
            <input id="wpmAltIn" name="alt_text" maxlength="255" aria-describedby="wpmAltHelp"><p class="hint" id="wpmAltHelp">Do not start with “image of”. Do not repeat the caption.</p></div>
          <div class="field"><label for="wpmTitleIn">Title</label><input id="wpmTitleIn" name="title" maxlength="255"></div>
          <div class="field"><label for="wpmCapIn">Caption <small>(shown under the picture)</small></label><input id="wpmCapIn" name="caption" maxlength="500"></div>
          <div class="field"><label for="wpmDescIn">Description</label><textarea id="wpmDescIn" name="description" rows="3" maxlength="2000"></textarea></div>
          <p class="hint" id="wpmMetaMsg" role="status"></p>
          <button type="submit" class="btn"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save details</button>
        </form>
        <label style="display:flex;flex-direction:column;gap:4px;font-size:var(--fs-sm);font-weight:600" for="wpmUrl">File URL</label><input id="wpmUrl" readonly onclick="this.select()">
        <div style="display:flex;gap:8px;margin-top:16px;align-items:center">
          <button type="button" class="btn" id="wpmCopy"><i class="fa-solid fa-copy" aria-hidden="true"></i>Copy URL</button>
          <form method="post" id="wpmDel" data-confirm="Delete this image permanently? Stories that use it will show no image." style="margin-left:auto">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="id" id="wpmDelId" value="">
            <button type="submit" class="btn danger"><i class="fa-solid fa-trash" aria-hidden="true"></i>Delete</button>
          </form>
        </div>
      </div>
    </div>
  </div>
</div>

<script>
(function(){
  var fi = document.getElementById('wpFile'), dz = document.getElementById('wpDrop'), fn = document.getElementById('wpFileName');
  if (fi && dz) {
    fi.addEventListener('change', function(){ fn.textContent = fi.files[0] ? fi.files[0].name : ''; });
    ['dragover','dragenter'].forEach(function(ev){ dz.addEventListener(ev, function(e){ e.preventDefault(); dz.classList.add('drag'); }); });
    ['dragleave','drop'].forEach(function(ev){ dz.addEventListener(ev, function(e){ e.preventDefault(); dz.classList.remove('drag'); }); });
    dz.addEventListener('drop', function(e){ if (e.dataTransfer.files.length) { fi.files = e.dataTransfer.files; fn.textContent = fi.files[0].name; } });
  }
  var modal = document.getElementById('wpModal');
  function set(id, v){ var el = document.getElementById(id); if (el) el.textContent = v; }
  document.querySelectorAll('.wp-thumb').forEach(function(t){
    t.addEventListener('click', function(){
      var d = t.dataset;
      document.getElementById('wpmImg').src = d.url;
      document.getElementById('wpmImg').alt = d.alt;
      set('wpmDim', d.dim); set('wpmSize', d.size); set('wpmDate', d.date || '—');
      document.getElementById('wpmMetaId').value = d.id;
      document.getElementById('wpmAltIn').value = d.alt || ''; document.getElementById('wpmTitleIn').value = d.title || '';
      document.getElementById('wpmCapIn').value = d.caption || ''; document.getElementById('wpmDescIn').value = d.description || '';
      document.getElementById('wpmMetaMsg').textContent = '';
      window.__wpmThumb = t;
      document.getElementById('wpmUrl').value = d.url;
      document.getElementById('wpmDelId').value = d.id;
      RidhuDialog.open(modal, { labelledby: 'wpmTitle', focus: '#wpModalX', onClose: function(){ modal.hidden = true; } });
    });
  });
  document.getElementById('wpmMeta').addEventListener('submit', function(e){
    e.preventDefault();
    var f = this, msg = document.getElementById('wpmMetaMsg'), btn = f.querySelector('button[type=submit]');
    btn.disabled = true; msg.textContent = 'Saving…';
    fetch('media.php', { method: 'POST', body: new FormData(f), credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } })
      .then(function(r){ if(!r.ok) throw 0; return r.json(); })
      .then(function(d){
        msg.textContent = d.message;
        if (d.ok && window.__wpmThumb) {
          var t = window.__wpmThumb, v = function(id){ return document.getElementById(id).value; };
          t.dataset.alt = v('wpmAltIn'); t.dataset.title = v('wpmTitleIn'); t.dataset.caption = v('wpmCapIn'); t.dataset.description = v('wpmDescIn');
          t.querySelector('img').alt = v('wpmAltIn') || v('wpmTitleIn') || 'Image without a description';
        }
      })
      .catch(function(){ msg.textContent = 'Could not save. Check your connection and try again.'; msg.setAttribute('role', 'alert'); })
      .then(function(){ btn.disabled = false; });
  });
  document.getElementById('wpModalX').addEventListener('click', function(){ RidhuDialog.close(modal); });
  modal.addEventListener('click', function(e){ if (e.target === modal) RidhuDialog.close(modal); });
  document.getElementById('wpmCopy').addEventListener('click', function(){
    var b = this; navigator.clipboard.writeText(document.getElementById('wpmUrl').value).then(function(){ var t = b.textContent; b.textContent = 'Copied!'; RidhuA11y.announce('File URL copied'); setTimeout(function(){ b.textContent = t; }, 1200); });
  });
})();
</script>
<?php require __DIR__ . '/includes/foot.php';
