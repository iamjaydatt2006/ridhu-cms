<?php

declare(strict_types=1);

/** One library file: preview, where it is used, text and rights metadata, technical details, sizes, history. */
require __DIR__ . '/includes/guard.php';
require __DIR__ . '/includes/media-nav.php';

use App\Auth;
use App\Database;
use App\Media;
use App\MediaGalleries;
use App\MediaJobs;
use App\MediaSettings;
use App\MediaTrash;
use App\MediaUsage;

Auth::requirePermission('media');
$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$m = Media::detail($id);
if ($m === null) {
    App\ErrorPages::send(404, ['admin' => true, 'message' => 'This file is not in the library.']);
}
$self = 'media-item.php?id=' . $id;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_check();
    $msg = '';
    $err = '';
    switch ((string) ($_POST['action'] ?? '')) {
        case 'meta':
            Media::updateMeta($id, $_POST + ['decorative' => '']);
            Media::setFolder($id, (int) ($_POST['folder_id'] ?? 0) ?: null);
            $cats = array_map('intval', (array) ($_POST['categories'] ?? []));
            if (trim((string) ($_POST['new_category'] ?? '')) !== '') {
                $cats[] = MediaGalleries::addTerm('media_categories', (string) $_POST['new_category']);
            }
            Media::setCategories($id, $cats);
            Media::log($id, 'meta', 'Text details updated.');
            $msg = 'Details saved.';
            // the alt text should describe the picture, not repeat the headline of the article that uses it
            $alt = mb_strtolower(trim((string) ($_POST['alt_text'] ?? '')));
            if ($alt !== '') {
                foreach (MediaUsage::scan((array) Media::find($id)) as $u) {
                    if ($u['type'] === 'article' && mb_strtolower(trim($u['label'])) === $alt) {
                        $err = 'The alt text is the same as the headline of “' . $u['label'] . '”. Describe what the picture shows instead.';
                        break;
                    }
                }
            }
            break;
        case 'rights':
            Media::saveRights($id, $_POST);
            Media::log($id, 'rights', 'Copyright and licence details updated.');
            App\SitemapStore::dirty(['image']);
            $msg = 'Copyright and licence details saved.';
            break;
        case 'trash':
            $r = MediaTrash::trashAsset($id, Auth::id());
            if ($r['ok']) {
                $_SESSION['_admin_flash'] = $r['message'];
                redirect(base_url('admin/media.php'));
            }
            $err = $r['message'];
            break;
        case 'optimize':
            MediaJobs::enqueue('optimize', $id, [], 'item-' . $id, Auth::id());
            $ran = MediaJobs::run(1, 25.0, 'item-' . $id);
            $msg = $ran[0]['message'] ?? 'Optimisation queued.';
            break;
        case 'regenerate':
            $r = Media::makeDerivatives($id);
            $msg = $r['made'] . ' responsive size(s) written.' . ($r['errors'] ? ' Problems: ' . implode(' ', $r['errors']) : '');
            break;
        case 'refresh':
            $msg = Media::refreshTechnical($id)['message'];
            break;
    }
    if ($msg !== '') { $_SESSION['_admin_flash'] = $msg; }
    if ($err !== '') { $_SESSION['_admin_flash_err'] = $err; }
    redirect(base_url('admin/' . $self));
}

$uses = $m['status'] === 'active' ? MediaUsage::scan($m) : [];
$live = array_values(array_filter($uses, static fn (array $u): bool => $u['live']));
$folders = MediaGalleries::folders();
$cats = MediaGalleries::categories();
$log = Database::select('SELECT l.*, u.name FROM media_log l LEFT JOIN users u ON u.id = l.user_id WHERE l.media_id = :id ORDER BY l.id DESC LIMIT 30', [':id' => $id]);
$trashed = Database::select("SELECT * FROM media_trash WHERE media_id = :id AND kind = 'original' AND status = 'trashed' ORDER BY id DESC", [':id' => $id]);
$exif = json_decode((string) ($m['exif'] ?? ''), true) ?: [];
$flash = $_SESSION['_admin_flash'] ?? null;
$flashErr = $_SESSION['_admin_flash_err'] ?? null;
unset($_SESSION['_admin_flash'], $_SESSION['_admin_flash_err']);
$publicUrl = base_url((string) $m['url']);
$isImg = $m['type'] === 'image';
$editable = $isImg && $m['format'] !== 'svg' && (int) $m['animated'] !== 1 && $m['status'] === 'active';
$ratio = static function (int $w, int $h): string {
    if ($w <= 0 || $h <= 0) { return '—'; }
    $g = static function (int $a, int $b) use (&$g): int { return $b === 0 ? $a : $g($b, $a % $b); };
    $d = $g($w, $h);
    return ($w / $d) . ':' . ($h / $d) . ($w / $d > 50 ? ' (' . round($w / $h, 2) . ':1)' : '');
};
$unknown = '<span class="ml-unknown">Unknown</span>';
$val = static fn ($v): string => ($v !== null && trim((string) $v) !== '') ? e((string) $v) : $unknown;
$origBytes = (int) ($m['original_bytes'] ?? 0);
$curBytes = (int) ($m['bytes'] ?? ((int) $m['size_kb'] * 1024));
$fileLabel = (string) ($m['filename'] ?: basename((string) $m['url']));

$adminTitle  = $fileLabel;
$adminActive = 'media';
require __DIR__ . '/includes/head.php';
?>
<div class="page-head">
  <div>
    <p class="ml-back"><a href="media.php"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Media Library</a></p>
    <h1 class="ml-title"><?= e($fileLabel) ?></h1>
    <p><?= $isImg && (int) $m['width'] > 0 ? (int) $m['width'] . '×' . (int) $m['height'] . ' · ' : '' ?><?= e(Media::humanBytes($curBytes)) ?> · <?= e(strtoupper((string) $m['format'])) ?> · uploaded <?= e(fmt_date((string) $m['created_at'], 'j M Y, H:i')) ?><?= !empty($m['uploader']) ? ' by ' . e((string) $m['uploader']) : '' ?></p>
  </div>
  <div class="page-actions">
    <?php if ($editable): ?><a class="btn" href="media-editor.php?id=<?= $id ?>"><i class="fa-solid fa-crop-simple" aria-hidden="true"></i>Edit image</a><?php endif; ?>
    <?php if ($m['status'] === 'active'): ?>
    <button type="button" class="btn ghost" data-copy="<?= e($publicUrl) ?>"><i class="fa-solid fa-copy" aria-hidden="true"></i>Copy URL</button>
    <a class="btn ghost" href="media-file.php?id=<?= $id ?>&amp;download=1"><i class="fa-solid fa-download" aria-hidden="true"></i>Download</a>
    <form method="post" action="<?= e($self) ?>" data-confirm="Move this file to the Trash? It is deleted permanently after <?= (int) MediaSettings::trashHours() ?> hours unless you restore it."><?= csrf_field() ?><input type="hidden" name="action" value="trash">
      <button type="submit" class="btn danger"<?= $live !== [] ? ' disabled aria-describedby="mlLiveNote"' : '' ?>><i class="fa-solid fa-trash-can" aria-hidden="true"></i>Move to Trash</button></form>
    <?php endif; ?>
  </div>
</div>
<?= media_tabs($m['status'] === 'trashed' ? 'trash' : 'library') ?>
<?php if ($flash !== null): ?><div class="alert alert-success" role="status"><?= e((string) $flash) ?></div><?php endif; ?>
<?php if ($flashErr !== null): ?><div class="alert alert-danger" role="alert"><?= e((string) $flashErr) ?></div><?php endif; ?>
<?php if ($m['status'] === 'trashed'): ?><div class="alert alert-warning">This file is in the Trash. <a href="media-trash.php">Open the Trash</a> to restore it.</div><?php endif; ?>
<?php if ($live !== []): ?><div class="alert alert-info" id="mlLiveNote"><span><strong>Protected.</strong> Used by <?= e(MediaUsage::summary($live)) ?> that readers can see, so it cannot be moved to the Trash or replaced.</span></div><?php endif; ?>

<div class="ml-detail">
  <div class="ml-dcol">
    <section class="panel" aria-labelledby="hPrev">
      <div class="panel-head"><h2 class="panel-title" id="hPrev">Preview</h2><?php if ($isImg): ?><span class="hint">Aspect ratio <?= e($ratio((int) $m['width'], (int) $m['height'])) ?></span><?php endif; ?></div>
      <div class="panel-body ml-preview<?= (int) ($m['has_alpha'] ?? 0) === 1 ? ' is-alpha' : '' ?>">
        <?php if ($isImg): ?><img src="<?= e(Media::adminSrc($m)) ?>" alt="<?= e((string) $m['alt_text']) ?>"<?= (int) $m['width'] > 0 ? ' width="' . (int) $m['width'] . '" height="' . (int) $m['height'] . '"' : '' ?>>
        <?php elseif ($m['type'] === 'video'): ?><video src="<?= e(Media::adminSrc($m)) ?>" controls preload="metadata"></video>
        <?php else: ?><p><a href="<?= e(Media::adminSrc($m)) ?>">Open the file</a></p><?php endif; ?>
      </div>
      <div class="panel-foot"><label class="sr-only" for="mlUrl">File URL</label><input id="mlUrl" readonly value="<?= e($publicUrl) ?>"></div>
    </section>

    <section class="panel" aria-labelledby="hUse">
      <div class="panel-head"><h2 class="panel-title" id="hUse">Where it is used</h2><span class="hint">Checked just now</span></div>
      <?php if ($uses === []): ?><div class="empty-s">Not used in any article, live update, web story, page, ad, profile, gallery or site setting.</div>
      <?php else: ?>
      <ul class="list-r ml-uses">
        <?php foreach ($uses as $u): ?>
        <li><span class="tx"><a href="<?= e($u['link']) ?>"><?= e($u['label'] !== '' ? $u['label'] : ucfirst(str_replace('_', ' ', $u['type'])) . ' #' . $u['id']) ?></a>
          <small><?= e(ucfirst(str_replace('_', ' ', $u['type']))) ?> · field <?= e($u['field']) ?></small></span>
          <?= $u['live'] ? '<span class="pill p-pub">' . e(ucfirst($u['status'])) . '</span>' : '<span class="pill p-draft">' . e(ucfirst($u['status'])) . '</span>' ?></li>
        <?php endforeach; ?>
      </ul>
      <?php endif; ?>
    </section>

    <?php if ($isImg && $m['format'] !== 'svg'): ?>
    <section class="panel" aria-labelledby="hSizes">
      <div class="panel-head"><h2 class="panel-title" id="hSizes">Responsive sizes</h2>
        <?php if ($editable): ?><form method="post" action="<?= e($self) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="regenerate"><button class="btn sm ghost" type="submit"><i class="fa-solid fa-rotate" aria-hidden="true"></i>Regenerate</button></form><?php endif; ?></div>
      <?php if ($m['derivatives'] === []): ?><div class="empty-s">No responsive sizes yet<?= in_array($m['optimize_status'], ['pending', 'processing'], true) ? ' (optimisation is queued)' : '' ?>.</div>
      <?php else: ?>
      <div class="tbl-wrap"><table data-nosort><thead><tr><th scope="col">Size</th><th scope="col">Dimensions</th><th scope="col">File size</th><th scope="col">Format</th><th scope="col">File</th></tr></thead><tbody>
        <?php foreach ($m['derivatives'] as $k => $d): ?><tr><td><?= e(Media::KIND_LABELS[$k] ?? $k) ?></td><td><?= (int) $d['width'] ?>×<?= (int) $d['height'] ?></td><td><?= e(Media::humanBytes((int) $d['bytes'])) ?></td><td><?= e(strtoupper((string) $d['format'])) ?></td><td><a href="<?= e(base_url((string) $d['url'])) ?>" target="_blank" rel="noopener"><?= e(basename((string) $d['url'])) ?><span class="sr-only"> (opens in a new tab)</span></a></td></tr><?php endforeach; ?>
      </tbody></table></div>
      <?php endif; ?>
    </section>
    <?php endif; ?>
  </div>

  <div class="ml-dcol">
    <section class="panel" aria-labelledby="hText">
      <div class="panel-head"><h2 class="panel-title" id="hText">Text and organisation</h2></div>
      <form method="post" action="<?= e($self) ?>" class="panel-body form-stack">
        <?= csrf_field() ?><input type="hidden" name="action" value="meta">
        <?php if ($isImg): ?>
        <div class="field"><label for="mAlt">Alternative text</label>
          <input id="mAlt" name="alt_text" maxlength="255" value="<?= e((string) $m['alt_text']) ?>" aria-describedby="mAltHelp"<?= (int) $m['decorative'] === 1 ? ' disabled' : '' ?>>
          <p class="hint" id="mAltHelp">Say what the picture shows, for people who cannot see it. Do not start with “image of” and do not repeat the headline or caption.</p></div>
        <label class="ml-inline"><input type="checkbox" name="decorative" value="1" id="mDeco"<?= (int) $m['decorative'] === 1 ? ' checked' : '' ?>> Decorative image (adds nothing to the text; shown with an empty alt="")</label>
        <?php endif; ?>
        <div class="field"><label for="mTitle">Title</label><input id="mTitle" name="title" maxlength="255" value="<?= e((string) $m['title']) ?>"></div>
        <div class="field"><label for="mCap">Caption <small>(shown under the image)</small></label><textarea id="mCap" name="caption" maxlength="500" rows="2"><?= e((string) $m['caption']) ?></textarea></div>
        <div class="field"><label for="mDesc">Description</label><textarea id="mDesc" name="description" maxlength="2000" rows="3"><?= e((string) $m['description']) ?></textarea></div>
        <div class="ml-fgrid">
          <div class="field"><label for="mCredit">Credit line</label><input id="mCredit" name="credit" maxlength="160" value="<?= e((string) $m['credit']) ?>" placeholder="e.g. Photo: Name / Agency"></div>
          <div class="field"><label for="mSource">Source URL</label><input id="mSource" name="source" type="url" maxlength="255" value="<?= e((string) $m['source']) ?>" placeholder="https://"></div>
          <div class="field"><label for="mFolder">Folder</label><select id="mFolder" name="folder_id"><option value="0">No folder</option><?php foreach ($folders as $fo): ?><option value="<?= (int) $fo['id'] ?>"<?= (int) $m['folder_id'] === (int) $fo['id'] ? ' selected' : '' ?>><?= e((string) $fo['name']) ?></option><?php endforeach; ?></select></div>
        </div>
        <fieldset class="field"><legend>Categories</legend>
          <div class="ml-cats"><?php foreach ($cats as $c): ?><label class="ml-inline"><input type="checkbox" name="categories[]" value="<?= (int) $c['id'] ?>"<?= in_array((int) $c['id'], $m['categories'], true) ? ' checked' : '' ?>> <?= e((string) $c['name']) ?></label><?php endforeach; ?>
          <?php if ($cats === []): ?><span class="hint">No categories yet.</span><?php endif; ?></div>
          <label class="sr-only" for="mNewCat">New category</label><input id="mNewCat" name="new_category" maxlength="120" placeholder="Add a new category">
        </fieldset>
        <div class="form-actions"><button type="submit" class="btn"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save details</button></div>
      </form>
    </section>

    <section class="panel" aria-labelledby="hRights">
      <div class="panel-head"><h2 class="panel-title" id="hRights">Copyright and licence</h2>
        <span class="pill <?= ($m['rights_status'] ?? 'unknown') === 'verified' ? 'p-pub' : (($m['rights_status'] ?? 'unknown') === 'entered' ? 'p-ok' : 'p-pend') ?>"><?= e(['verified' => 'Verified', 'entered' => 'Entered, not verified', 'unknown' => 'Unknown'][$m['rights_status'] ?? 'unknown'] ?? 'Unknown') ?></span></div>
      <form method="post" action="<?= e($self) ?>" class="panel-body form-stack">
        <?= csrf_field() ?><input type="hidden" name="action" value="rights">
        <p class="hint">Only enter what you know. Empty fields are shown as “Unknown”. Values read from the camera file (EXIF) are filled in but stay unverified until you confirm them.</p>
        <div class="ml-fgrid">
          <div class="field"><label for="rCreator">Creator / photographer</label><input id="rCreator" name="creator" maxlength="160" value="<?= e((string) $m['creator']) ?>"></div>
          <div class="field"><label for="rHolder">Copyright holder</label><input id="rHolder" name="copyright_holder" maxlength="160" value="<?= e((string) $m['copyright_holder']) ?>"></div>
          <div class="field"><label for="rNotice">Copyright notice</label><input id="rNotice" name="copyright_notice" maxlength="255" value="<?= e((string) $m['copyright_notice']) ?>" placeholder="© 2025 Name"></div>
          <div class="field"><label for="rLic">Licence</label><select id="rLic" name="license_type"><?php foreach (MediaSettings::LICENSES as $k => $l): ?><option value="<?= e($k) ?>"<?= (string) ($m['license_type'] ?? '') === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
          <div class="field"><label for="rLicUrl">Licence URL</label><input id="rLicUrl" name="license_url" type="url" maxlength="255" value="<?= e((string) $m['license_url']) ?>" placeholder="https://"></div>
          <div class="field"><label for="rAttr">Attribution required</label><select id="rAttr" name="attribution_required"><?php foreach (['' => 'Unknown', '1' => 'Yes', '0' => 'No'] as $k => $l): ?><option value="<?= $k ?>"<?= (string) ($m['attribution_required'] ?? '') === (string) $k ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></div>
        </div>
        <div class="field"><label for="rAttrText">Attribution text</label><input id="rAttrText" name="attribution_text" maxlength="255" value="<?= e((string) $m['attribution_text']) ?>"></div>
        <div class="field"><label for="rUse">Usage rights and restrictions</label><textarea id="rUse" name="usage_rights" rows="2" maxlength="2000"><?= e((string) $m['usage_rights']) ?></textarea></div>
        <div class="field"><label for="rStatus">Status of these details</label><select id="rStatus" name="rights_status"><?php foreach (['unknown' => 'Unknown', 'entered' => 'Entered, not verified', 'verified' => 'Verified with the rights holder or agency'] as $k => $l): ?><option value="<?= $k ?>"<?= ($m['rights_status'] ?? 'unknown') === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
        <div class="form-actions"><button type="submit" class="btn"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save rights</button></div>
      </form>
    </section>

    <section class="panel" aria-labelledby="hTech">
      <div class="panel-head"><h2 class="panel-title" id="hTech">Technical details</h2>
        <span class="btn-group">
          <?php if ($editable && in_array($m['optimize_status'], ['none', 'failed', 'pending'], true)): ?><form method="post" action="<?= e($self) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="optimize"><button class="btn sm" type="submit"><i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i>Optimise now</button></form><?php endif; ?>
          <form method="post" action="<?= e($self) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="refresh"><button class="btn sm ghost" type="submit">Re-read file</button></form>
        </span></div>
      <dl class="ml-dl panel-body">
        <dt>Optimisation</dt><dd><?= media_opt_pill((string) $m['optimize_status']) ?><?= !empty($m['optimize_error']) ? ' <span class="hint">' . e((string) $m['optimize_error']) . '</span>' : '' ?><?= !empty($m['engine']) ? ' <span class="hint">(' . e((string) $m['engine']) . ')</span>' : '' ?></dd>
        <dt>MIME type</dt><dd><?= $val($m['mime']) ?></dd>
        <dt>Original</dt><dd><?= e(strtoupper((string) ($m['original_format'] ?? '')) ?: '—') ?><?= (int) $m['original_width'] > 0 ? ' · ' . (int) $m['original_width'] . '×' . (int) $m['original_height'] : '' ?><?= $origBytes > 0 ? ' · ' . e(Media::humanBytes($origBytes)) : '' ?></dd>
        <dt>Delivered</dt><dd><?= e(strtoupper((string) $m['format'])) ?><?= (int) $m['width'] > 0 ? ' · ' . (int) $m['width'] . '×' . (int) $m['height'] : '' ?> · <?= e(Media::humanBytes($curBytes)) ?></dd>
        <dt>Compression</dt><dd><?= $origBytes > 0 && $curBytes < $origBytes ? (int) round((1 - $curBytes / $origBytes) * 100) . '% smaller than the original' : '—' ?></dd>
        <dt>Orientation</dt><dd><?= $m['orientation'] !== null ? ((int) $m['orientation'] === 1 ? 'Normal' : 'EXIF ' . (int) $m['orientation'] . ' (applied)') : $unknown ?></dd>
        <dt>Colour profile</dt><dd><?= $m['color_profile'] !== null ? e((string) $m['color_profile']) : 'None embedded' ?></dd>
        <dt>Transparency</dt><dd><?= $m['has_alpha'] === null ? $unknown : ((int) $m['has_alpha'] === 1 ? 'Yes' : 'No') ?></dd>
        <dt>Original file name</dt><dd><?= $val($m['original_name']) ?></dd>
        <?php if (!empty($m['original_url'])): ?><dt>Original kept at</dt><dd><a href="<?= e(base_url((string) $m['original_url'])) ?>">/<?= e((string) $m['original_url']) ?></a></dd><?php endif; ?>
        <?php foreach ($trashed as $t): ?><dt>Original in Trash</dt><dd><?= e((string) $t['original_name']) ?> · <?= e(Media::humanBytes((int) $t['bytes'])) ?> · deleted after <?= e(fmt_date((string) $t['expires_at'], 'j M, H:i')) ?> · <a href="media-trash.php">Trash</a></dd><?php endforeach; ?>
      </dl>
      <?php if ($exif !== []): ?>
      <details class="ml-exif"><summary>Camera data (EXIF, <?= count($exif) ?> fields; GPS position is never stored)</summary>
        <dl class="ml-dl"><?php foreach ($exif as $k => $v): ?><dt><?= e((string) $k) ?></dt><dd><?= e((string) $v) ?></dd><?php endforeach; ?></dl></details>
      <?php endif; ?>
    </section>

    <section class="panel" aria-labelledby="hLog">
      <div class="panel-head"><h2 class="panel-title" id="hLog">History</h2></div>
      <?php if ($log === []): ?><div class="empty-s">No events yet.</div><?php else: ?>
      <ul class="list-r ml-log"><?php foreach ($log as $l): ?><li><span class="tx"><?= e((string) $l['message']) ?><small><?= e(fmt_date((string) $l['created_at'], 'j M Y, H:i')) ?><?= $l['name'] ? ' · ' . e((string) $l['name']) : '' ?></small></span><?php if ($l['level'] !== 'info'): ?><span class="pill <?= $l['level'] === 'error' ? 'p-rej' : 'p-pend' ?>"><?= e(ucfirst((string) $l['level'])) ?></span><?php endif; ?></li><?php endforeach; ?></ul>
      <?php endif; ?>
    </section>
  </div>
</div>
<script>
(function(){
  var deco = document.getElementById('mDeco'), alt = document.getElementById('mAlt');
  if (deco && alt) deco.addEventListener('change', function(){ alt.disabled = deco.checked; });
  document.querySelectorAll('[data-copy]').forEach(function(b){
    b.addEventListener('click', function(){
      var url = b.getAttribute('data-copy'), t = b.innerHTML;
      var done = function(ok){ RidhuA11y.announce(ok ? 'File URL copied' : 'Copy the URL from the field that opened'); b.textContent = ok ? 'Copied' : 'Press Ctrl+C'; setTimeout(function(){ b.innerHTML = t; }, 1500); };
      /* the Clipboard API needs HTTPS (or localhost); otherwise select the address in a temporary field */
      var fallback = function(){
        var f = document.createElement('input'); f.value = url; f.readOnly = true; f.setAttribute('aria-label', 'File URL');
        f.style.cssText = 'position:fixed;left:-9999px;top:0'; document.body.appendChild(f); f.select();
        var ok = false; try { ok = document.execCommand('copy'); } catch (e) {}
        f.remove(); if (!ok) window.prompt('File URL', url); done(ok);
      };
      if (navigator.clipboard && window.isSecureContext) navigator.clipboard.writeText(url).then(function(){ done(true); }, fallback); else fallback();
    });
  });
})();
</script>
<?php require __DIR__ . '/includes/foot.php';
