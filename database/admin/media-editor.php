<?php

declare(strict_types=1);

/** Image editor: resize (with ratio lock or percentage), aspect-ratio presets, crop, rotate, flip; save as a new file or replace an unused one. */
require __DIR__ . '/includes/guard.php';
require __DIR__ . '/includes/media-nav.php';

use App\Auth;
use App\Media;
use App\MediaUsage;

Auth::requirePermission('media');
$id = (int) ($_GET['id'] ?? 0);
$m = Media::find($id);
if ($m === null || $m['status'] !== 'active' || $m['type'] !== 'image' || $m['format'] === 'svg' || (int) $m['animated'] === 1) {
    App\ErrorPages::send(404, ['admin' => true, 'message' => 'This file cannot be edited (only library images in JPG, PNG, WebP, AVIF or still GIF).']);
}
$uses = MediaUsage::scan($m);
$canReplace = $uses === [];
$engineOk = App\ImageEngine::engineFor((string) $m['format'], 'webp') !== '' || App\ImageEngine::engineFor((string) $m['format'], (string) $m['format']) !== '';   // same choice as Media::saveEdit
$fileLabel = (string) ($m['filename'] ?: basename((string) $m['url']));

$adminTitle  = 'Edit image';
$adminActive = 'media';
require __DIR__ . '/includes/head.php';
?>
<div class="page-head">
  <div><p class="ml-back"><a href="media-item.php?id=<?= $id ?>"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i> <?= e($fileLabel) ?></a></p>
    <h1>Edit image</h1><p>Changes are previewed here and applied on the server to the best copy of the original. Nothing is saved until you choose how.</p></div>
</div>
<?= media_tabs('library') ?>
<?php if (!$engineOk): ?><div class="alert alert-danger" role="alert">This server has no image library that can process <?= e(strtoupper((string) $m['format'])) ?> files (<?= e(App\ImageEngine::describe()) ?>). Editing is not possible.</div><?php endif; ?>

<div class="ie" id="ie" data-src="<?= e(Media::adminSrc($m)) ?>" data-id="<?= $id ?>" data-w="<?= (int) $m['width'] ?>" data-h="<?= (int) $m['height'] ?>" data-quality="<?= (int) App\MediaSettings::int('media_webp_quality') ?>">
  <section class="panel ie-stage" aria-labelledby="ieH">
    <div class="panel-head">
      <h2 class="panel-title" id="ieH">Crop and transform</h2>
      <div class="btn-group" role="toolbar" aria-label="Transform">
        <button type="button" class="btn sm ghost" data-op="rotl"><i class="fa-solid fa-rotate-left" aria-hidden="true"></i>Rotate left</button>
        <button type="button" class="btn sm ghost" data-op="rotr"><i class="fa-solid fa-rotate-right" aria-hidden="true"></i>Rotate right</button>
        <button type="button" class="btn sm ghost" data-op="fliph" aria-pressed="false"><i class="fa-solid fa-left-right" aria-hidden="true"></i>Flip horizontal</button>
        <button type="button" class="btn sm ghost" data-op="flipv" aria-pressed="false"><i class="fa-solid fa-up-down" aria-hidden="true"></i>Flip vertical</button>
        <button type="button" class="btn sm ghost" data-op="reset"><i class="fa-solid fa-arrow-rotate-left" aria-hidden="true"></i>Reset</button>
      </div>
    </div>
    <div class="panel-body">
      <div class="ie-presets" role="group" aria-label="Aspect ratio">
        <?php foreach (['free' => 'Free', 'orig' => 'Original', '1:1' => '1:1', '4:3' => '4:3', '3:2' => '3:2', '16:9' => '16:9', '9:16' => '9:16', '4:5' => '4:5', '2:3' => '2:3'] as $k => $l): ?>
        <button type="button" class="btn sm ghost" data-ratio="<?= e($k) ?>" aria-pressed="<?= $k === 'free' ? 'true' : 'false' ?>"><?= e($l) ?></button>
        <?php endforeach; ?>
      </div>
      <div class="ie-canvas-wrap" id="ieWrap">
        <canvas id="ieCanvas" tabindex="0" role="img" aria-label="Image with crop area. Drag to draw or move the crop area; arrow keys move it, Shift + arrow keys resize it." aria-describedby="ieCropInfo"></canvas>
        <p class="ie-loading" id="ieLoading" role="status">Loading image…</p>
      </div>
      <div class="ie-crop-fields" role="group" aria-label="Crop area in pixels">
        <div class="field"><label for="cX">Left</label><input id="cX" type="number" min="0" step="1"></div>
        <div class="field"><label for="cY">Top</label><input id="cY" type="number" min="0" step="1"></div>
        <div class="field"><label for="cW">Crop width</label><input id="cW" type="number" min="1" step="1"></div>
        <div class="field"><label for="cH">Crop height</label><input id="cH" type="number" min="1" step="1"></div>
      </div>
      <p class="hint" id="ieCropInfo"></p>
    </div>
  </section>

  <aside class="section-stack">
    <section class="panel" aria-labelledby="ieOutH">
      <div class="panel-head"><h2 class="panel-title" id="ieOutH">Output size</h2></div>
      <div class="panel-body form-stack">
        <div class="ie-wh">
          <div class="field"><label for="oW">Width (px)</label><input id="oW" type="number" min="1" step="1"></div>
          <button type="button" class="icon-btn ie-lock" id="oLock" aria-pressed="true" aria-label="Keep aspect ratio" title="Keep aspect ratio"><i class="fa-solid fa-link" aria-hidden="true"></i></button>
          <div class="field"><label for="oH">Height (px)</label><input id="oH" type="number" min="1" step="1"></div>
        </div>
        <div class="field"><label for="oPct">Scale (%)</label><input id="oPct" type="number" min="1" max="100" step="1" value="100" aria-describedby="oPctH"><p class="hint" id="oPctH">Images are never made larger than the crop area.</p></div>
        <dl class="ml-dl ie-sum">
          <dt>Before</dt><dd id="ieBefore"><?= (int) $m['width'] ?>×<?= (int) $m['height'] ?> · <?= e(Media::humanBytes((int) ($m['bytes'] ?? 0))) ?></dd>
          <dt>After</dt><dd id="ieAfter">—</dd>
          <dt>Estimated size</dt><dd id="ieEst" aria-live="polite">—</dd>
        </dl>
        <p class="hint">The estimate comes from your browser’s WebP encoder; the saved file can differ a little.</p>
      </div>
    </section>
    <section class="panel" aria-labelledby="iePrevH">
      <div class="panel-head"><h2 class="panel-title" id="iePrevH">Preview</h2>
        <div class="seg" role="group" aria-label="Compare"><button type="button" id="ieShowAfter" class="on" aria-pressed="true">After</button><button type="button" id="ieShowBefore" aria-pressed="false">Before</button></div></div>
      <div class="panel-body ie-prev"><canvas id="iePrev" role="img" aria-label="Preview of the edited image"></canvas><img id="ieOrig" alt="Original image" hidden></div>
    </section>
    <section class="panel" aria-labelledby="ieSaveH">
      <div class="panel-head"><h2 class="panel-title" id="ieSaveH">Save</h2></div>
      <div class="panel-body form-stack">
        <button type="button" class="btn" id="ieSaveNew"<?= $engineOk ? '' : ' disabled' ?>><i class="fa-solid fa-copy" aria-hidden="true"></i>Save as new file</button>
        <button type="button" class="btn ghost" id="ieReplace"<?= $engineOk && $canReplace ? '' : ' disabled aria-describedby="ieRepNote"' ?>><i class="fa-solid fa-file-pen" aria-hidden="true"></i>Replace this file</button>
        <p class="hint" id="ieRepNote"><?= $canReplace ? 'Nothing uses this file, so it can be replaced. The current version goes to the Trash.' : 'Replacing is off: this file is used by ' . e(MediaUsage::summary($uses)) . '. Save a new file instead; the original stays as it is.' ?></p>
        <p class="ie-msg" id="ieMsg" role="status" aria-live="polite"></p>
      </div>
    </section>
  </aside>
</div>
<script src="media-editor.js?v=<?= filemtime(__DIR__ . '/media-editor.js') ?>"></script>
<?php require __DIR__ . '/includes/foot.php';
