<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\WebStories;

Auth::requirePermission('web_stories');

$id      = (int) ($_GET['id'] ?? 0);
$editing = $id > 0;
$story   = $editing ? WebStories::find($id) : null;

if ($editing && $story === null) {
    http_response_code(404);
    exit('Web story not found.');
}

$errors = [];
$form = [
    'title'       => $story['title']       ?? '',
    'slug'        => $story['slug']        ?? '',
    'sub'         => $story['sub']         ?? '',
    'cover_image' => $story['cover_image'] ?? '',
    'status'      => $story['status']      ?? 'published',   // new stories: publish by default
    'is_featured' => (int) ($story['is_featured'] ?? 0),
    'position'    => (int) ($story['position'] ?? WebStories::nextPosition()),
    'meta_title'  => $story['meta_title']  ?? '',
    'meta_desc'   => $story['meta_desc']   ?? '',
];
$slides = $editing ? WebStories::slides($story) : [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    $form['title']       = trim((string) ($_POST['title'] ?? ''));
    $form['slug']        = trim((string) ($_POST['slug'] ?? ''));
    $form['sub']         = trim((string) ($_POST['sub'] ?? ''));
    $form['cover_image'] = trim((string) ($_POST['cover_image'] ?? ''));
    $form['status']      = ($_POST['status'] ?? 'draft') === 'published' ? 'published' : 'draft';
    $form['is_featured'] = isset($_POST['is_featured']) ? 1 : 0;
    $form['position']    = (int) ($_POST['position'] ?? 0);
    $form['meta_title']  = trim((string) ($_POST['meta_title'] ?? ''));
    $form['meta_desc']   = trim((string) ($_POST['meta_desc'] ?? ''));

    // rebuild slides from the parallel arrays (positional = display order)
    $imgs   = (array) ($_POST['slide_img'] ?? []);
    $heads  = (array) ($_POST['slide_heading'] ?? []);
    $bodies = (array) ($_POST['slide_body'] ?? []);
    $slides = [];
    foreach ($imgs as $i => $img) {
        $img = trim((string) $img);
        if ($img === '') {
            continue;
        }
        $slides[] = [
            'img'     => $img,
            'heading' => trim((string) ($heads[$i] ?? '')),
            'body'    => trim((string) ($bodies[$i] ?? '')),
        ];
    }

    if ($form['title'] === '')  { $errors[] = 'Title is required.'; }
    if ($slides === [])         { $errors[] = 'Add at least one slide (each slide needs an image).'; }

    if ($errors === []) {
        // unique slug (auto from title when blank)
        $base = slugify($form['slug'] !== '' ? $form['slug'] : $form['title']);
        $slug = $base; $k = 2;
        while (WebStories::slugTaken($slug, $editing ? $id : 0)) { $slug = $base . '-' . $k++; }
        $form['slug'] = $slug;

        if ($form['cover_image'] === '') { $form['cover_image'] = $slides[0]['img']; }
        // Auto-fill card + SEO text left blank (same rules as the editor's live auto-fill).
        $slideText = trim((string) preg_replace('/\s+/u', ' ', strip_tags(implode(' ', array_map(
            static fn (array $sl): string => $sl['heading'] . ' ' . $sl['body'], $slides
        )))));
        if ($form['sub'] === '')        { $form['sub']        = count($slides) . ' तस्वीरें'; }
        if ($form['meta_title'] === '') { $form['meta_title'] = text_trim_words($form['title'], 60); }
        if ($form['meta_desc'] === '')  { $form['meta_desc']  = text_trim_words($slideText !== '' ? $form['title'] . ' — ' . $slideText : $form['title'] . ' — तस्वीरों में देखें।', 155); }

        $data = $form + ['slides' => $slides];

        if ($editing) {
            $data['published_at'] = $story['published_at'] ?? null;
            WebStories::update($id, $data);
            $_SESSION['_admin_flash'] = 'Web story updated.';
        } else {
            $id = WebStories::create($data);
            $_SESSION['_admin_flash'] = 'Web story created.';
        }
        redirect(base_url('admin/web-stories.php'));
    }
}

$adminTitle  = $editing ? 'Edit Web Story' : 'Add Web Story';
$adminActive = 'web-stories';
require __DIR__ . '/includes/head.php';

?>
<div class="page-head">
  <div><h1><?= e($adminTitle) ?></h1><p>Full-screen tap-through story · slides show in order.</p></div>
  <a class="btn ghost" href="web-stories.php"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i>Back to list</a>
</div>

<?php if ($errors !== []): ?>
<div class="alert alert-danger">
  <strong>Please fix:</strong><ul style="margin:8px 0 0 20px"><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul>
</div>
<?php endif; ?>

<form method="post" autocomplete="off" action="web-story-edit.php<?= $editing ? '?id=' . $id : '' ?>">
  <?= csrf_field() ?>
  <div class="ae-grid">
    <!-- Main: slides -->
    <div class="panel" style="padding:20px">
      <div style="margin-bottom:16px"><label class="f-label-above" for="f-title">Title *</label><input id="f-title" type="text" name="title" maxlength="200" value="<?= e($form['title']) ?>" required></div>
      <div style="margin-bottom:16px"><label class="f-label-above" for="f-sub">Sub-line <span style="color:var(--muted);font-weight:400">— small text on the card</span></label><input id="f-sub" type="text" name="sub" maxlength="200" value="<?= e($form['sub']) ?>" placeholder="e.g. In 6 photos · 2026"></div>

      <div style="display:flex;align-items:center;justify-content:space-between;margin:24px 0 12px">
        <div style="font-weight:700;font-size:var(--fs-md)">Slides</div>
        <button type="button" class="btn" id="addSlide" style="padding:8px 12px;font-size:var(--fs-sm)"><i class="fa-solid fa-plus" aria-hidden="true"></i> Add slide</button>
      </div>
      <p style="font-size:var(--fs-xs);color:var(--muted);margin:0 0 12px">Tip: wrap a word in <code>&lt;span class="hl"&gt;…&lt;/span&gt;</code> to highlight it in the heading.</p>

      <div id="slidesWrap"></div>
    </div>

    <!-- Sidebar -->
    <div>
      <div class="panel" style="padding:20px;margin-bottom:20px">
        <h2 class="panel-title side-title">Publish</h2>
        <div style="margin-bottom:12px"><label class="f-label-above" for="f-status">Status</label>
          <select id="f-status" name="status">
            <option value="draft"<?= $form['status'] === 'draft' ? ' selected' : '' ?>>Draft</option>
            <option value="published"<?= $form['status'] === 'published' ? ' selected' : '' ?>>Published</option>
          </select>
        </div>
        <label style="display:flex;align-items:center;gap:8px;margin-bottom:8px"><input type="checkbox" name="is_featured" value="1"<?= $form['is_featured'] ? ' checked' : '' ?>> Featured (shows first)</label>
        <div style="margin:12px 0"><label class="f-label-above" for="f-position">Order position</label><input id="f-position" type="number" name="position" value="<?= (int) $form['position'] ?>"></div>
        <button class="btn" type="submit" style="width:100%;justify-content:center;margin-top:8px"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i><?= $editing ? 'Update Story' : 'Create Story' ?></button>
        <?php if ($editing): ?><a href="<?= e(base_url('web-story/' . rawurlencode((string) $form['slug']))) ?>" target="_blank" rel="noopener" style="display:block;text-align:center;margin-top:12px;font-size:var(--fs-sm);color:var(--brand)"><i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i> Preview story</a><?php endif; ?>
      </div>

      <div class="panel" style="padding:20px;margin-bottom:20px">
        <h2 class="panel-title side-title">Cover & URL</h2>
        <div style="margin-bottom:12px"><label class="f-label-above" for="f-slug">Slug (URL) <span style="color:var(--muted);font-weight:400">— blank = auto</span></label><input id="f-slug" type="text" name="slug" maxlength="220" value="<?= e($form['slug']) ?>" placeholder="my-story"></div>
        <div style="margin-bottom:8px"><label class="f-label-above" for="coverImg">Cover image <span style="color:var(--muted);font-weight:400">— blank = 1st slide</span></label>
          <div style="display:flex;gap:8px;margin-top:4px">
            <input id="coverImg" type="text" name="cover_image" maxlength="255" value="<?= e($form['cover_image']) ?>" placeholder="/assets/…" data-preview="#coverPrev">
            <button type="button" class="btn ghost media-pick-btn" data-target="#coverImg"><i class="fa-solid fa-images" aria-hidden="true"></i>Media</button>
          </div>
        </div>
        <div id="coverPrev" style="width:100%;aspect-ratio:3/4;max-width:120px;border-radius:0;background:#0002 center/cover no-repeat;margin-top:6px<?= $form['cover_image'] ? ';background-image:url(' . e($form['cover_image']) . ')' : '' ?>"></div>
      </div>

      <div class="panel" style="padding:20px">
        <h2 class="panel-title side-title">SEO <span style="font-weight:400;color:var(--muted);font-size:var(--fs-xs)">— optional</span></h2>
        <div style="margin-bottom:12px"><label class="f-label-above" for="f-meta-title">Meta title</label><input id="f-meta-title" type="text" name="meta_title" maxlength="200" value="<?= e($form['meta_title']) ?>"></div>
        <div><label class="f-label-above" for="f-meta-desc">Meta description</label><textarea id="f-meta-desc" style="min-height:60px" name="meta_desc" maxlength="255"><?= e($form['meta_desc']) ?></textarea></div>
      </div>
    </div>
  </div>
</form>

<template id="slideTpl">
  <div class="slide-row">
    <div class="slide-thumb"></div>
    <div class="slide-main">
      <div class="slide-imgrow">
        <input class="slide-img-inp" type="text" name="slide_img[]" placeholder="Image URL / path" autocomplete="off">
        <button type="button" class="s-btn s-media"><i class="fa-solid fa-images" aria-hidden="true"></i>Media</button>
        <button type="button" class="s-btn s-upload"><i class="fa-solid fa-upload" aria-hidden="true"></i>Upload</button>
      </div>
      <input class="slide-head-inp" type="text" name="slide_heading[]" placeholder="Heading (use &lt;span class=&quot;hl&quot;&gt; to highlight)" maxlength="240">
      <textarea class="slide-body-inp" name="slide_body[]" placeholder="Caption / body text" rows="2"></textarea>
    </div>
    <div class="slide-side">
      <button type="button" class="s-ic s-up" title="Move up" aria-label="Move up"><i class="fa-solid fa-chevron-up" aria-hidden="true"></i></button>
      <button type="button" class="s-ic s-down" title="Move down" aria-label="Move down"><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></button>
      <button type="button" class="s-ic s-del" title="Remove" aria-label="Remove"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
    </div>
  </div>
</template>


<script>
/* Auto-fill: slug (from the title), sub-line, meta title/description and cover image.
   Runs when the writer leaves the title or any slide field; a value typed by hand is kept. */
(function(){
  var form = document.querySelector('input[name="title"]') && document.querySelector('input[name="title"]').form;
  if(!form) return;
  var F = {};
  ['slug','sub','meta_title','meta_desc','cover_image'].forEach(function(n){
    var el = form.querySelector('[name="'+n+'"]'); if(!el) return;
    F[n] = {el: el, auto: el.value.trim() === ''};
    el.addEventListener('input', function(e){ if(e.isTrusted) F[n].auto = el.value.trim() === ''; });
  });
  function trimWords(t, max){
    t = String(t).replace(/\s+/g, ' ').trim(); if(t.length <= max) return t;
    var cut = t.slice(0, max - 1), sp = cut.lastIndexOf(' ');
    return (sp > max * 0.6 ? cut.slice(0, sp) : cut).replace(/[\s,;:\-–—]+$/, '') + '…';
  }
  function set(n, v){
    var f = F[n]; if(!f || !f.auto || !v) return;
    f.el.value = v; f.el.dispatchEvent(new Event('input', {bubbles:true}));
  }
  function fill(){
    var title = form.querySelector('[name="title"]').value.trim();
    var rows = [].slice.call(document.querySelectorAll('#slidesWrap .slide-row')).filter(function(r){
      return r.querySelector('.slide-img-inp').value.trim() !== '';
    });
    var text = rows.map(function(r){
      return (r.querySelector('.slide-head-inp').value + ' ' + r.querySelector('.slide-body-inp').value).replace(/<[^>]*>/g, ' ');
    }).join(' ').replace(/\s+/g, ' ').trim();
    if(rows.length) set('sub', rows.length + ' तस्वीरें');
    if(rows.length) set('cover_image', rows[0].querySelector('.slide-img-inp').value.trim());
    if(title){
      set('meta_title', trimWords(title, 60));
      set('meta_desc', trimWords(title + ' — ' + (text || 'तस्वीरों में देखें।'), 155));
      if(F.slug && F.slug.auto){
        fetch('slug.php?type=story&id=<?= (int) $id ?>&title=' + encodeURIComponent(title), {credentials:'same-origin'})
          .then(function(r){ return r.json(); }).then(function(d){ if(F.slug.auto && d.slug) set('slug', d.slug); }).catch(function(){});
      }
    }
  }
  form.querySelector('[name="title"]').addEventListener('blur', fill);
  var wrap = document.getElementById('slidesWrap');
  if(wrap){ wrap.addEventListener('focusout', fill); wrap.addEventListener('change', fill); }
  form.addEventListener('submit', fill);
})();
(function(){
  var wrap = document.getElementById('slidesWrap');
  var tpl  = document.getElementById('slideTpl');
  var CSRF = (document.querySelector('meta[name="admin-csrf"]')||{}).content || '';
  var existing = <?= json_encode(array_map(static fn ($s) => [
      'img' => $s['img'], 'heading' => $s['heading'], 'body' => $s['body'],
  ], $slides), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

  function thumb(row){
    var v = row.querySelector('.slide-img-inp').value.trim();
    row.querySelector('.slide-thumb').style.backgroundImage = v ? 'url("'+v.replace(/"/g,'%22')+'")' : '';
  }
  function addRow(data){
    var row = tpl.content.firstElementChild.cloneNode(true);
    if(data){
      row.querySelector('.slide-img-inp').value  = data.img || '';
      row.querySelector('.slide-head-inp').value = data.heading || '';
      row.querySelector('.slide-body-inp').value = data.body || '';
    }
    wrap.appendChild(row); thumb(row); refresh();
    return row;
  }
  function refresh(){
    var rows = wrap.querySelectorAll('.slide-row');
    var empty = wrap.querySelector('.slide-empty');
    if(rows.length === 0 && !empty){
      var d = document.createElement('div'); d.className='slide-empty'; d.textContent='No slides yet — click “Add slide”.'; wrap.appendChild(d);
    } else if(rows.length && empty){ empty.remove(); }
  }

  document.getElementById('addSlide').addEventListener('click', function(){ addRow(null).querySelector('.slide-img-inp').focus(); });

  wrap.addEventListener('input', function(e){ if(e.target.classList.contains('slide-img-inp')) thumb(e.target.closest('.slide-row')); });
  wrap.addEventListener('click', function(e){
    var row = e.target.closest('.slide-row'); if(!row) return;
    if(e.target.classList.contains('s-del')){ row.remove(); refresh(); }
    else if(e.target.classList.contains('s-up')){ var p = row.previousElementSibling; if(p && p.classList.contains('slide-row')) wrap.insertBefore(row, p); }
    else if(e.target.classList.contains('s-down')){ var n = row.nextElementSibling; if(n && n.classList.contains('slide-row')) wrap.insertBefore(n, row); }
    else if(e.target.classList.contains('s-media')){ pickMedia(function(url){ var inp=row.querySelector('.slide-img-inp'); inp.value=url; thumb(row); }); }
    else if(e.target.classList.contains('s-upload')){ uploadFor(row.querySelector('.slide-img-inp'), function(){ thumb(row); }); }
  });

  /* ---- media picker (shared by slides + cover) ---- */
  var modal;
  function buildModal(){
    modal = document.createElement('div'); modal.className='wsm';
    modal.innerHTML = '<div class="wsm-box"><div class="media-modal-head"><h2 class="media-modal-h" id="wsmTitle">Media Library</h2><button type="button" class="media-modal-x" aria-label="Close the media library" title="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button></div><div class="wsm-grid" role="list"></div></div>';
    document.body.appendChild(modal);
    modal.addEventListener('click', function(e){ if(e.target===modal || (e.target.closest && e.target.closest('.media-modal-x'))) RidhuDialog.close(modal); });
  }
  function pickMedia(cb){
    if(!modal) buildModal();
    RidhuDialog.open(modal, { labelledby: 'wsmTitle' });
    var grid = modal.querySelector('.wsm-grid'); grid.setAttribute('aria-busy','true'); grid.innerHTML='<p role="status">Loading images…</p>';
    fetch('media-list.php',{credentials:'same-origin'}).then(function(r){return r.json();}).then(function(d){
      grid.innerHTML=''; grid.removeAttribute('aria-busy');
      if(!d.items || !d.items.length){ grid.innerHTML='<p role="status">No images. Upload in Media.</p>'; return; }
      RidhuA11y.announce(d.items.length + ' images. Choose one.');
      d.items.forEach(function(it){
        var b=document.createElement('button'); b.type='button'; b.setAttribute('role','listitem');
        b.setAttribute('aria-label', 'Choose ' + (it.alt || (it.url.split('/').pop() || 'image')));
        var im=document.createElement('img'); im.src=it.url; im.alt=''; im.loading='lazy'; b.appendChild(im);
        b.addEventListener('click', function(){ RidhuDialog.close(modal); cb(it.url); });
        grid.appendChild(b);
      });
    }).catch(function(){ grid.removeAttribute('aria-busy'); grid.innerHTML='<p role="alert">Could not load the media library.</p>'; });
  }
  function uploadFor(inp, done){
    var fi=document.createElement('input'); fi.type='file'; fi.accept='image/jpeg,image/png,image/gif,image/webp';
    fi.addEventListener('change', function(){
      var f=fi.files&&fi.files[0]; if(!f) return;
      var data=new FormData(); data.append('file',f);
      fetch('media-upload.php',{method:'POST',credentials:'same-origin',headers:{'X-CSRF':CSRF},body:data})
        .then(function(r){return r.json();}).then(function(d){ if(d&&d.url){ inp.value=d.url; if(done) done(); } else alert((d&&d.error&&d.error.message)||'Upload failed'); })
        .catch(function(){ alert('Upload failed'); });
    });
    fi.click();
  }
  // cover "Media" button uses the same picker
  var coverBtn = document.querySelector('.media-pick-btn[data-target="#coverImg"]');
  if(coverBtn){ coverBtn.addEventListener('click', function(){ pickMedia(function(url){ var c=document.getElementById('coverImg'); c.value=url; document.getElementById('coverPrev').style.backgroundImage='url("'+url.replace(/"/g,'%22')+'")'; }); }); }
  var coverInp = document.getElementById('coverImg');
  if(coverInp){ coverInp.addEventListener('input', function(){ document.getElementById('coverPrev').style.backgroundImage = coverInp.value.trim() ? 'url("'+coverInp.value.trim().replace(/"/g,'%22')+'")' : ''; }); }

  /* seed existing slides */
  if(existing && existing.length){ existing.forEach(addRow); } else { refresh(); }
})();
</script>
<?php require __DIR__ . '/includes/foot.php';
