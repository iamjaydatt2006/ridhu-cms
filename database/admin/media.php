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

    // upload
    if (isset($_FILES['file']) && ($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $f = $_FILES['file'];
        if (($f['error'] ?? 1) !== UPLOAD_ERR_OK) {
            $errors[] = 'Upload failed — the file may be larger than the server limit (' . ini_get('upload_max_filesize') . ').';
        } elseif (($f['size'] ?? 0) > 2 * 1024 * 1024) {
            $errors[] = 'Maximum file size is 2 MB.';
        } elseif (!is_uploaded_file($f['tmp_name'])) {
            $errors[] = 'Invalid upload.';
        } else {
            $info    = @getimagesize($f['tmp_name']);
            $allowed = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp'];
            if ($info === false || !isset($allowed[$info[2]])) {
                $errors[] = 'Only real JPG, PNG, GIF or WebP images are allowed.';
            } else {
                $ext  = $allowed[$info[2]];
                $name = 'up_' . bin2hex(random_bytes(8)) . '.' . $ext;
                if (!is_dir($uploadDir)) {
                    @mkdir($uploadDir, 0775, true);
                }
                if (move_uploaded_file($f['tmp_name'], $uploadDir . '/' . $name)) {
                    // Resize + WebP (GIFs kept as-is) — see Media::optimize().
                    [$w, $h] = [(int) $info[0], (int) $info[1]];
                    if ($opt = Media::optimize($uploadDir . '/' . $name, (int) $info[2])) {
                        [$name, $w, $h] = $opt;
                        Media::makeVariants($uploadDir . '/' . $name);   // 480 / 800 px copies for phones (srcset)
                    }
                    Media::create([
                        'url' => 'assets/uploads/' . $name, 'type' => 'image',
                        'alt_text' => trim((string) ($_POST['alt_text'] ?? '')),
                        'width' => $w, 'height' => $h,
                        'size_kb' => (int) round(filesize($uploadDir . '/' . $name) / 1024), 'uploaded_by' => Auth::id(),
                    ]);
                    $_SESSION['_admin_flash'] = 'Image uploaded.';
                    redirect(base_url('admin/media.php'));
                }
                $errors[] = 'Could not save the uploaded file (is /assets/uploads writable?).';
            }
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
      <?php foreach ($media as $m): $u = base_url((string) $m['url']); $mAlt = ($m['alt_text'] ?? '') !== '' ? (string) $m['alt_text'] : 'Uploaded image'; ?>
      <button type="button" class="wp-thumb"
        data-url="<?= e($u) ?>"
        data-alt="<?= e((string) ($m['alt_text'] ?? '')) ?>"
        data-dim="<?= (int) $m['width'] ?> &times; <?= (int) $m['height'] ?>"
        data-size="<?= (int) $m['size_kb'] ?> KB"
        data-date="<?= e($m['created_at'] ? fmt_date($m['created_at'], 'M j, Y') : '') ?>"
        data-id="<?= (int) $m['id'] ?>">
        <img src="<?= e($u) ?>" alt="<?= e($mAlt) ?>" title="<?= e($mAlt) ?>" loading="lazy">
      </button>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?= admin_pager($mPage, $mPages, 'media.php') ?>
  </div>
</div>

<!-- Attachment details modal -->
<div class="wp-modal" id="wpModal">
  <div class="wp-modal-box">
    <button type="button" class="wp-modal-x" id="wpModalX" title="Close" aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
    <div class="wp-modal-grid">
      <div class="wp-modal-img"><img id="wpmImg" src="" alt=""></div>
      <div class="wp-modal-info">
        <h3>Attachment details</h3>
        <dl>
          <dt>Dimensions</dt><dd id="wpmDim"></dd>
          <dt>File size</dt><dd id="wpmSize"></dd>
          <dt>Uploaded</dt><dd id="wpmDate"></dd>
          <dt>Alt text</dt><dd id="wpmAlt"></dd>
        </dl>
        <label style="display:flex;flex-direction:column;gap:4px;font-size:var(--fs-sm);font-weight:600">File URL<input id="wpmUrl" readonly onclick="this.select()"></label>
        <div style="display:flex;gap:8px;margin-top:16px;align-items:center">
          <button type="button" class="btn" id="wpmCopy"><i class="fa-solid fa-copy" aria-hidden="true"></i>Copy URL</button>
          <form method="post" id="wpmDel" onsubmit="return confirm('Delete this image permanently?');" style="margin-left:auto">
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
      set('wpmDim', d.dim); set('wpmSize', d.size); set('wpmDate', d.date || '—'); set('wpmAlt', d.alt || '—');
      document.getElementById('wpmUrl').value = d.url;
      document.getElementById('wpmDelId').value = d.id;
      modal.classList.add('open');
    });
  });
  document.getElementById('wpModalX').addEventListener('click', function(){ modal.classList.remove('open'); });
  modal.addEventListener('click', function(e){ if (e.target === modal) modal.classList.remove('open'); });
  document.addEventListener('keydown', function(e){ if (e.key === 'Escape') modal.classList.remove('open'); });
  document.getElementById('wpmCopy').addEventListener('click', function(){
    var b = this; navigator.clipboard.writeText(document.getElementById('wpmUrl').value).then(function(){ var t = b.textContent; b.textContent = 'Copied!'; setTimeout(function(){ b.textContent = t; }, 1200); });
  });
})();
</script>
<?php require __DIR__ . '/includes/foot.php';
