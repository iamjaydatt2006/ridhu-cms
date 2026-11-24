<?php

declare(strict_types=1);

/** Image galleries: list, create, edit (items, order, captions, cover), delete. Public ones get /gallery/{slug} and the [gallery id=N] shortcode. */
require __DIR__ . '/includes/guard.php';
require __DIR__ . '/includes/media-nav.php';

use App\Auth;
use App\Media;
use App\MediaGalleries;

Auth::requirePermission('media');
$editId = (int) ($_GET['edit'] ?? 0);
$errors = [];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'delete') {
        $g = MediaGalleries::find((int) ($_POST['id'] ?? 0));
        if ($g !== null) {
            MediaGalleries::delete((int) $g['id']);
            Media::log(null, 'gallery', 'Deleted gallery “' . $g['title'] . '” (the images stay in the library).');
            $_SESSION['_admin_flash'] = 'Gallery deleted. Its images are still in the library.';
        }
        redirect(base_url('admin/media-galleries.php'));
    }
    if ($action === 'save') {
        $id = (int) ($_POST['id'] ?? 0);
        $data = $_POST;
        $data['items'] = array_map('intval', (array) ($_POST['items'] ?? []));
        [$id, $errors] = MediaGalleries::save($data, $id, Auth::id());
        if ($errors === []) {
            Media::log(null, 'gallery', 'Saved gallery #' . $id . ' “' . trim((string) $_POST['title']) . '”.');
            $_SESSION['_admin_flash'] = 'Gallery saved.';
            redirect(base_url('admin/media-galleries.php?edit=' . $id));
        }
        $editId = $id;
    }
}

$flash = $_SESSION['_admin_flash'] ?? null;
unset($_SESSION['_admin_flash']);
$creating = isset($_GET['new']) || ($editId === 0 && $errors !== []);
$g = $editId > 0 ? MediaGalleries::find($editId) : null;
if ($editId > 0 && $g === null) {
    App\ErrorPages::send(404, ['admin' => true, 'message' => 'This gallery does not exist.']);
}
$gItems = $g !== null ? MediaGalleries::items((int) $g['id']) : [];

$adminTitle  = $g !== null ? 'Gallery: ' . $g['title'] : ($creating ? 'New gallery' : 'Image Galleries');
$adminActive = 'media-galleries';
require __DIR__ . '/includes/head.php';
?>
<div class="page-head">
  <div><h1><?= e($g !== null ? (string) $g['title'] : ($creating ? 'New gallery' : 'Image Galleries')) ?></h1>
    <p><?= $g !== null || $creating ? 'Add images from the library, drag them into order and give each one a caption.' : 'Collections of library images. Public galleries have their own page and can be placed in articles.' ?></p></div>
  <div class="page-actions">
    <?php if ($g === null && !$creating): ?><a class="btn" href="media-galleries.php?new=1"><i class="fa-solid fa-plus" aria-hidden="true"></i>New gallery</a>
    <?php else: ?><a class="btn ghost" href="media-galleries.php"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i>All galleries</a>
      <?php if ($g !== null && $g['status'] === 'public'): ?><a class="btn ghost" href="<?= e(MediaGalleries::url($g)) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i>View<span class="sr-only"> (opens in a new tab)</span></a><?php endif; ?>
    <?php endif; ?>
  </div>
</div>
<?= media_tabs('galleries') ?>
<?php if ($flash): ?><div class="alert alert-success" role="status"><?= e((string) $flash) ?></div><?php endif; ?>
<?php if ($errors): ?><div class="alert alert-danger" role="alert"><?= e(implode(' ', $errors)) ?></div><?php endif; ?>

<?php if ($g === null && !$creating): $all = MediaGalleries::all(); ?>
  <?php if ($all === []): ?>
  <div class="panel"><div class="empty"><i class="fa-regular fa-images" aria-hidden="true"></i><p>No galleries yet.</p><a class="btn sm" href="media-galleries.php?new=1">Create the first gallery</a></div></div>
  <?php else: ?>
  <ul class="mg-admin" role="list">
    <?php foreach ($all as $x): ?>
    <li class="panel">
      <a class="mg-admin-cover media-thumb media-thumb--wide" href="media-galleries.php?edit=<?= (int) $x['id'] ?>" tabindex="-1" aria-hidden="true"><?php if ($x['cover_url']): ?><img src="<?= e(base_url((string) $x['cover_url'])) ?>" alt="" loading="lazy"><?php else: ?><i class="fa-regular fa-images" aria-hidden="true"></i><?php endif; ?></a>
      <div class="panel-body">
        <h2 class="panel-title"><a href="media-galleries.php?edit=<?= (int) $x['id'] ?>"><?= e((string) $x['title']) ?></a></h2>
        <p class="hint"><?= (int) $x['items'] ?> image<?= (int) $x['items'] === 1 ? '' : 's' ?> · <?= e(MediaGalleries::LAYOUTS[$x['layout']] ?? (string) $x['layout']) ?> · updated <?= e(fmt_date((string) ($x['updated_at'] ?: $x['created_at']), 'j M Y')) ?></p>
        <span class="pill <?= $x['status'] === 'public' ? 'p-pub' : ($x['status'] === 'private' ? 'p-pend' : 'p-draft') ?>"><?= e(MediaGalleries::STATUSES[$x['status']] ?? '') ?></span>
        <?php if ($x['status'] === 'public'): ?><code class="mg-code">[gallery id=<?= (int) $x['id'] ?>]</code><?php endif; ?>
      </div>
    </li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
<?php else: ?>
<form method="post" class="mg-edit" id="mgForm">
  <?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= (int) ($g['id'] ?? 0) ?>">
  <section class="panel" aria-labelledby="hImg">
    <div class="panel-head"><h2 class="panel-title" id="hImg">Images <span class="count" id="mgCount"><?= count($gItems) ?></span></h2>
      <button type="button" class="btn sm" id="mgAdd"><i class="fa-solid fa-plus" aria-hidden="true"></i>Add from library</button></div>
    <div class="panel-body">
      <p class="hint" id="mgHelp">Drag images to reorder them, or use the arrow buttons. The first image is the cover unless you choose another one.</p>
      <ol class="mg-items" id="mgItems" aria-describedby="mgHelp">
        <?php foreach ($gItems as $it): ?>
        <li class="mg-it" draggable="true" data-id="<?= (int) $it['id'] ?>">
          <input type="hidden" name="items[]" value="<?= (int) $it['id'] ?>">
          <span class="media-thumb media-thumb--row"><img src="<?= e(Media::adminSrc($it, 'thumb')) ?>" alt=""></span>
          <div class="mg-it-body">
            <span class="mg-it-name"><?= e((string) ($it['alt_text'] ?: $it['title'] ?: '#' . $it['id'])) ?></span>
            <label class="sr-only" for="cap<?= (int) $it['id'] ?>">Caption for image <?= (int) $it['id'] ?></label>
            <input id="cap<?= (int) $it['id'] ?>" name="captions[<?= (int) $it['id'] ?>]" value="<?= e((string) $it['caption']) ?>" maxlength="500" placeholder="<?= e((string) ($it['media_caption'] ?: 'Caption (optional)')) ?>">
            <?php if ($it['status'] !== 'active'): ?><span class="pill p-rej">In Trash: not shown</span><?php endif; ?>
          </div>
          <span class="mg-it-tools">
            <button type="button" class="icon-btn" data-move="-1" aria-label="Move up"><i class="fa-solid fa-arrow-up" aria-hidden="true"></i></button>
            <button type="button" class="icon-btn" data-move="1" aria-label="Move down"><i class="fa-solid fa-arrow-down" aria-hidden="true"></i></button>
            <button type="button" class="icon-btn" data-remove aria-label="Remove from gallery"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
          </span>
        </li>
        <?php endforeach; ?>
      </ol>
      <p class="empty-s" id="mgEmpty"<?= $gItems ? ' hidden' : '' ?>>No images yet. Use “Add from library”.</p>
    </div>
  </section>
  <aside class="section-stack">
    <section class="panel" aria-labelledby="hGal">
      <div class="panel-head"><h2 class="panel-title" id="hGal">Gallery</h2></div>
      <div class="panel-body form-stack">
        <div class="field"><label for="gTitle">Title <span class="req" aria-hidden="true">*</span></label><input id="gTitle" name="title" required maxlength="200" value="<?= e((string) ($g['title'] ?? ($_POST['title'] ?? ''))) ?>"></div>
        <div class="field"><label for="gSlug">Address</label><input id="gSlug" name="slug" maxlength="200" value="<?= e((string) ($g['slug'] ?? '')) ?>" aria-describedby="gSlugH"><p class="hint" id="gSlugH">/gallery/<b><?= e((string) ($g['slug'] ?? 'made-from-the-title')) ?></b></p></div>
        <div class="field"><label for="gDesc">Description</label><textarea id="gDesc" name="description" rows="3" maxlength="5000"><?= e((string) ($g['description'] ?? '')) ?></textarea></div>
        <div class="field"><label for="gStatus">Status</label><select id="gStatus" name="status" aria-describedby="gStH"><?php foreach (MediaGalleries::STATUSES as $k => $l): ?><option value="<?= $k ?>"<?= ($g['status'] ?? App\MediaSettings::get('media_gallery_status')) === $k ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select>
          <p class="hint" id="gStH">Public: has a page and can be embedded. Private and draft: admin only.</p></div>
        <div class="field"><label for="gLayout">Layout</label><select id="gLayout" name="layout"><?php foreach (MediaGalleries::LAYOUTS as $k => $l): ?><option value="<?= $k ?>"<?= ($g['layout'] ?? App\MediaSettings::get('media_gallery_layout')) === $k ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></div>
        <div class="field"><label for="gCover">Cover image</label><select id="gCover" name="cover_media_id"><option value="0">First image</option><?php foreach ($gItems as $it): ?><option value="<?= (int) $it['id'] ?>"<?= (int) ($g['cover_media_id'] ?? 0) === (int) $it['id'] ? ' selected' : '' ?>><?= e((string) ($it['alt_text'] ?: $it['title'] ?: '#' . $it['id'])) ?></option><?php endforeach; ?></select></div>
        <?php if ($g !== null): ?><div class="field"><span class="f-lbl">Embed in an article</span><code class="mg-code">[gallery id=<?= (int) $g['id'] ?>]</code><p class="hint">Put this on its own line in the article text. Only public galleries are shown.</p></div><?php endif; ?>
        <div class="form-actions"><button type="submit" class="btn"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save gallery</button></div>
      </div>
    </section>
  </aside>
</form>
<?php if ($g !== null): ?>
<form method="post" class="panel pad" data-confirm="Delete this gallery? The images stay in the library."><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $g['id'] ?>"><button type="submit" class="btn danger"><i class="fa-solid fa-trash-can" aria-hidden="true"></i>Delete gallery</button></form>
<?php endif; ?>
<script>
(function(){
  var list = document.getElementById('mgItems'), empty = document.getElementById('mgEmpty'), count = document.getElementById('mgCount');
  function refresh(){ var n = list.children.length; empty.hidden = n > 0; count.textContent = n; }
  function item(it){
    var li = document.createElement('li'); li.className = 'mg-it'; li.draggable = true; li.dataset.id = it.id;
    li.innerHTML = '<input type="hidden" name="items[]"><span class="media-thumb media-thumb--row"><img alt=""></span><div class="mg-it-body"><span class="mg-it-name"></span><label class="sr-only"></label><input maxlength="500" placeholder="Caption (optional)"></div>'
      + '<span class="mg-it-tools"><button type="button" class="icon-btn" data-move="-1" aria-label="Move up"><i class="fa-solid fa-arrow-up" aria-hidden="true"></i></button><button type="button" class="icon-btn" data-move="1" aria-label="Move down"><i class="fa-solid fa-arrow-down" aria-hidden="true"></i></button><button type="button" class="icon-btn" data-remove aria-label="Remove from gallery"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button></span>';
    li.querySelector('input[type=hidden]').value = it.id;
    li.querySelector('img').src = it.thumb || it.url;
    li.querySelector('.mg-it-name').textContent = it.alt || it.title || ('#' + it.id);
    var cap = li.querySelector('.mg-it-body input'); cap.name = 'captions[' + it.id + ']'; cap.id = 'cap' + it.id;
    var lb = li.querySelector('label'); lb.setAttribute('for', cap.id); lb.textContent = 'Caption for image ' + it.id;
    return li;
  }
  document.getElementById('mgAdd').addEventListener('click', function(){
    window.RidhuMediaPicker(function(url, alt, it){
      if (!it || !it.id) return;
      if (list.querySelector('[data-id="' + it.id + '"]')) { RidhuA11y.announce('That image is already in the gallery.'); return; }
      list.appendChild(item(it)); refresh(); RidhuA11y.announce('Image added. Save the gallery to keep it.');
    }, { multiple: true, title: 'Media Library: choose images for the gallery' });
  });
  list.addEventListener('click', function(e){
    var b = e.target.closest('button'); if (!b) return; var li = b.closest('li');
    if (b.hasAttribute('data-remove')) { li.remove(); refresh(); RidhuA11y.announce('Removed from the gallery.'); return; }
    var d = parseInt(b.getAttribute('data-move'), 10);
    if (d < 0 && li.previousElementSibling) list.insertBefore(li, li.previousElementSibling);
    else if (d > 0 && li.nextElementSibling) list.insertBefore(li.nextElementSibling, li);
    b.focus(); RidhuA11y.announce('Position ' + (Array.prototype.indexOf.call(list.children, li) + 1) + ' of ' + list.children.length);
  });
  var drag = null;
  list.addEventListener('dragstart', function(e){ drag = e.target.closest('li'); if (drag) { drag.classList.add('dragging'); e.dataTransfer.effectAllowed = 'move'; try { e.dataTransfer.setData('text/plain', drag.dataset.id); } catch (x) {} } });
  list.addEventListener('dragend', function(){ if (drag) drag.classList.remove('dragging'); drag = null; });
  list.addEventListener('dragover', function(e){
    if (!drag) return; e.preventDefault();
    var after = null;
    Array.prototype.forEach.call(list.children, function(li){ if (li === drag) return; var r = li.getBoundingClientRect(); if (e.clientY < r.top + r.height / 2 && after === null) after = li; });
    if (after) list.insertBefore(drag, after); else list.appendChild(drag);
  });
})();
</script>
<?php endif; ?>
<?php require __DIR__ . '/includes/foot.php';
