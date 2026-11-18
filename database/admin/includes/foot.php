</main><!-- /.content -->
</div><!-- /.main -->
</div><!-- /.app -->
<?php if (!empty($adminRichText)): ?>
<script src="<?= e(base_url('assets/vendor/ckeditor5/ckeditor.js')) ?>"></script>
<script>
(function(){
  if (!window.ClassicEditor) return;
  var CSRF = '<?= e(csrf_token()) ?>';
  function MediaUpload(editor){
    editor.plugins.get('FileRepository').createUploadAdapter = function(loader){
      return {
        upload: function(){
          return loader.file.then(function(file){
            return new Promise(function(resolve, reject){
              var data = new FormData(); data.append('file', file);
              var ht = document.getElementById('f-title'); if (ht && ht.value.trim()) { data.append('hint', ht.value.trim()); }   // descriptive file name
              var xhr = new XMLHttpRequest();
              xhr.open('POST', 'media-upload.php', true);
              xhr.setRequestHeader('X-CSRF', CSRF);
              xhr.responseType = 'json';
              xhr.onload = function(){
                var r = xhr.response || {};
                if (xhr.status >= 200 && xhr.status < 300 && r.url) resolve({ default: r.url });
                else reject((r.error && r.error.message) || 'Upload failed');
              };
              xhr.onerror = function(){ reject('Upload failed'); };
              xhr.send(data);
            });
          });
        },
        abort: function(){}
      };
    };
  }

  /* ImageWidth — lets an image carry a CSS width (%), rendered as an inline
     style on the <figure> (block) or <img> (inline). No build plugin needed;
     the size buttons below the editor drive it. */
  function ImageWidth(editor){
    var schema = editor.model.schema;
    ['imageBlock','imageInline'].forEach(function(n){
      if (schema.isRegistered(n)) schema.extend(n, { allowAttributes: ['dataWidth'] });
    });
    function imgOf(v){
      if (!v) return null;
      if (v.is && v.is('element','img')) return v;
      if (v.getChildren) { for (var c of v.getChildren()){ var r = imgOf(c); if (r) return r; } }
      return null;
    }
    function downcast(evt, data, api){
      if (!api.consumable.consume(data.item, evt.name)) return;
      var w = data.attributeNewValue, writer = api.writer;
      var viewEl = api.mapper.toViewElement(data.item);
      if (!viewEl) return;
      var target = data.item.is('element','imageInline') ? (imgOf(viewEl) || viewEl) : viewEl;
      if (w) writer.setStyle('width', w, target); else writer.removeStyle('width', target);
    }
    ['editingDowncast','dataDowncast'].forEach(function(p){
      editor.conversion.for(p).add(function(d){
        d.on('attribute:dataWidth:imageBlock', downcast, { priority:'low' });
        d.on('attribute:dataWidth:imageInline', downcast, { priority:'low' });
      });
    });
    editor.conversion.for('upcast').add(function(d){
      function up(evt, data, api){
        var w = data.viewItem.getStyle && data.viewItem.getStyle('width');
        if (!w || !data.modelRange) return;
        for (var it of data.modelRange.getItems()){
          if (it.is('element','imageBlock') || it.is('element','imageInline')){
            if (schema.checkAttribute(it, 'dataWidth')) api.writer.setAttribute('dataWidth', w, it);
            break;
          }
        }
      }
      d.on('element:figure', up, { priority:'low' });
      d.on('element:img', up, { priority:'low' });
    });
  }
  function selectedImage(editor){
    var el = editor.model.document.selection.getSelectedElement();
    return el && (el.is('element','imageBlock') || el.is('element','imageInline')) ? el : null;
  }
  /* batch (optional): reuse one batch while dragging/sliding so it is a single undo step */
  function setImageWidth(editor, w, batch){
    var el = selectedImage(editor); if (!el) return;
    var fn = function(writer){ if (w) writer.setAttribute('dataWidth', w, el); else writer.removeAttribute('dataWidth', el); };
    if (batch) editor.model.enqueueChange(batch, fn); else editor.model.change(fn);
  }

  document.querySelectorAll('textarea[data-richtext]').forEach(function(el){
    ClassicEditor.create(el, {
      extraPlugins: [MediaUpload, ImageWidth],
      toolbar: { items: ['undo','redo','|','heading','|','bold','italic','link','|','bulletedList','numberedList','blockQuote','|','insertImage','insertTable','mediaEmbed'], shouldNotGroupWhenFull: true },
      mediaEmbed: {
        extraProviders: [
          { name: 'x-twitter', url: /^(?:www\.)?x\.com\/\S+/ },
          { name: 'generic', url: /^\S+/ } // accept any URL; rendered server-side or as a link
        ]
      },
      heading: { options: [
        { model:'paragraph', title:'Paragraph', class:'ck-heading_paragraph' },
        { model:'heading2', view:'h2', title:'Heading 2', class:'ck-heading_heading2' },
        { model:'heading3', view:'h3', title:'Heading 3', class:'ck-heading_heading3' }
      ] },
      image: { toolbar: ['toggleImageCaption','imageTextAlternative','|','imageStyle:inline','imageStyle:block','imageStyle:side'] },
      link: { addTargetToExternalLinks: true }
    }).then(function(editor){
      if (el.form) el.form.addEventListener('submit', function(){ editor.updateSourceElement(); });
      attachEmbedTool(editor);
      attachSizeTool(editor);
      attachResizeHandles(editor);
      // Tell the page when the writer leaves the editor (the article form auto-fills SEO fields then).
      editor.ui.focusTracker.on('change:isFocused', function(evt, name, focused){
        if (focused) return;
        editor.updateSourceElement();
        el.dispatchEvent(new CustomEvent('richtext-blur', { bubbles: true }));
      });
    }).catch(function(e){ console.error(e); });
  });

  /* "Embed code" helper — paste a platform embed snippet (YouTube / X / Instagram /
     TikTok / Facebook …); the media URL is extracted and inserted via MediaEmbed. */
  function urlFromEmbed(code){
    code = String(code || '').trim();
    if (/^https?:\/\/\S+$/i.test(code)) return code;                                  // plain URL
    var m = code.match(/<iframe[^>]*\bsrc\s*=\s*["']?([^"'\s>]+)/i); if (m) return m[1];  // iframe embeds
    m = code.match(/data-instgrm-permalink\s*=\s*["']([^"'?]+)/i); if (m) return m[1];    // instagram
    m = code.match(/\bcite\s*=\s*["'](https?:\/\/[^"']+)/i); if (m) return m[1];          // tiktok
    m = code.match(/href\s*=\s*["'](https?:\/\/(?:www\.)?(?:twitter\.com|x\.com)\/[^"']+\/status\/[^"']+)/i);
    if (m) return m[1];                                                                   // twitter/x
    m = code.match(/https?:\/\/[^\s"'<>]+/i); return m ? m[0] : null;                     // fallback: first URL
  }
  function embedDialog(onInsert){
    var ov = document.createElement('div');
    ov.style.cssText = 'position:fixed;inset:0;background:rgba(17,17,17,.4);z-index:9999;display:grid;place-items:center;padding:16px';
    ov.innerHTML =
      '<div style="background:var(--card,#fff);color:inherit;border-radius:0;max-width:560px;width:100%;padding:20px;border:1px solid #d0d0d0">' +
      '<h3 style="margin:0 0 8px;font-size:var(--fs-lg)">Embed code</h3>' +
      '<p style="margin:0 0 12px;font-size:var(--fs-sm);color:#555555">YouTube / X (Twitter) / Instagram / TikTok / Facebook ka embed code ya seedha URL paste karein.</p>' +
      '<textarea style="width:100%;min-height:130px;padding:12px 12px;border:1px solid #d0d0d0;border-radius:0;font:12.5px/1.5 monospace;background:inherit;color:inherit" placeholder=\'<iframe src="https://www.youtube.com/embed/…"></iframe>\'></textarea>' +
      '<div style="display:flex;gap:8px;justify-content:flex-end;margin-top:12px">' +
      '<button type="button" data-x style="padding:8px 16px;border:1px solid #d0d0d0;border-radius:0;background:none;color:inherit;cursor:pointer"><i class="fa-solid fa-xmark" aria-hidden="true"></i>Cancel</button>' +
      '<button type="button" data-ok style="padding:8px 16px;border:0;border-radius:0;background:var(--brand);color:#fff;cursor:pointer;font-weight:600"><i class="fa-solid fa-check" aria-hidden="true"></i>Insert</button>' +
      '</div></div>';
    document.body.appendChild(ov);
    var ta = ov.querySelector('textarea'); ta.focus();
    function close(){ ov.remove(); }
    ov.addEventListener('click', function(e){ if (e.target === ov) close(); });
    ov.querySelector('[data-x]').addEventListener('click', close);
    ov.querySelector('[data-ok]').addEventListener('click', function(){
      var url = urlFromEmbed(ta.value);
      if (!url) { ta.style.borderColor = '#b42318'; ta.placeholder = 'Is code me koi URL nahi mila — dobara check karein.'; return; }
      close(); onInsert(url);
    });
  }
  /* Size buttons — appear under the editor only when an image is selected;
     click sets its width (%). Works with the ImageWidth plugin above. */
  function attachSizeTool(editor){
    var box = editor.ui.view.element; if (!box || !box.parentNode) return;
    var bar = document.createElement('div');
    bar.style.cssText = 'display:none;gap:6px;align-items:center;margin-top:7px;flex-wrap:wrap;font-size:var(--fs-sm)';
    var lbl = document.createElement('span');
    lbl.textContent = 'Image size:';
    lbl.style.cssText = 'font-weight:600;color:#555555';
    bar.appendChild(lbl);
    // slider: 5–100 % of the content width, one undo step per slide
    var range = document.createElement('input');
    range.type = 'range'; range.setAttribute('aria-label', 'Image width (%)'); range.min = '5'; range.max = '100'; range.step = '1';
    range.style.cssText = 'width:180px;accent-color:var(--brand);cursor:pointer';
    var val = document.createElement('b');
    val.style.cssText = 'min-width:58px;color:inherit';
    var batch = null;
    range.addEventListener('input', function(){
      if (!batch) batch = editor.model.createBatch ? editor.model.createBatch() : null;
      setImageWidth(editor, range.value + '%', batch); val.textContent = range.value + '%';
    });
    range.addEventListener('change', function(){ batch = null; });
    bar.appendChild(range); bar.appendChild(val);
    [['25%','25%'],['50%','50%'],['75%','75%'],['100%','100%'],['Original','']].forEach(function(s){
      var b = document.createElement('button');
      b.type = 'button'; b.textContent = s[0];
      b.style.cssText = 'padding:5px 11px;font-weight:600;border:1px solid #d0d0d0;border-radius:0;background:none;color:inherit;cursor:pointer';
      b.addEventListener('click', function(){ setImageWidth(editor, s[1]); editor.editing.view.focus(); sync(); });
      bar.appendChild(b);
    });
    var tip = document.createElement('span');
    tip.textContent = '— या image के कोने को खींचकर छोटा/बड़ा करें';
    tip.style.cssText = 'color:#777777';
    bar.appendChild(tip);
    box.parentNode.insertBefore(bar, box.nextSibling);
    function sync(){
      var el = selectedImage(editor);
      bar.style.display = el ? 'flex' : 'none';
      if (!el) return;
      var w = String(el.getAttribute('dataWidth') || '');
      var pct = /%$/.test(w) ? parseInt(w, 10) : 100;
      range.value = String(pct); val.textContent = w ? pct + '%' : 'Original';
    }
    editor.model.document.selection.on('change', sync);
    editor.model.document.on('change:data', sync);
  }

  /* Corner handles on the selected image: drag to resize (sets width in % of the
     content area, same as the slider). Pointer events, so it works with touch too. */
  function attachResizeHandles(editor){
    var view = editor.editing.view, editable = editor.ui.view.editable.element;
    var handles = ['l','r'].map(function(dir){
      var h = document.createElement('div'); h.className = 'img-rs-handle'; h.dataset.dir = dir; h.style.display = 'none';
      document.body.appendChild(h); return h;
    });
    var badge = document.createElement('div'); badge.className = 'img-rs-badge'; badge.style.display = 'none';
    document.body.appendChild(badge);

    function imageDom(){
      var el = selectedImage(editor); if (!el) return null;
      var v = editor.editing.mapper.toViewElement(el); if (!v) return null;
      var dom = view.domConverter.mapViewToDom(v); if (!dom) return null;
      return dom.querySelector && dom.querySelector('img') || dom;
    }
    function place(){
      var img = imageDom();
      var show = !!img && editor.ui.focusTracker.isFocused;
      handles.forEach(function(h){ h.style.display = show ? 'block' : 'none'; });
      if (!show) return;
      var r = img.getBoundingClientRect();
      handles[0].style.left = (r.left - 7) + 'px'; handles[0].style.top = (r.bottom - 7) + 'px';
      handles[1].style.left = (r.right - 7) + 'px'; handles[1].style.top = (r.bottom - 7) + 'px';
    }
    editor.model.document.selection.on('change', function(){ requestAnimationFrame(place); });
    view.on('render', function(){ requestAnimationFrame(place); });
    editor.ui.focusTracker.on('change:isFocused', function(){ setTimeout(place, 0); });
    window.addEventListener('scroll', place, true);
    window.addEventListener('resize', place);

    handles.forEach(function(h){
      h.addEventListener('pointerdown', function(e){
        var img = imageDom(); if (!img) return;
        e.preventDefault(); h.setPointerCapture(e.pointerId);
        var el = selectedImage(editor);
        var cs = getComputedStyle(editable);
        var areaW = editable.clientWidth - parseFloat(cs.paddingLeft) - parseFloat(cs.paddingRight);
        // a centred block image grows on both sides, so it moves twice as fast as the pointer
        var centred = el.is('element','imageBlock') && el.getAttribute('imageStyle') !== 'side';
        var startX = e.clientX, startW = img.getBoundingClientRect().width;
        var sign = h.dataset.dir === 'r' ? 1 : -1, batch = editor.model.createBatch ? editor.model.createBatch() : null;
        function move(ev){
          var w = startW + sign * (ev.clientX - startX) * (centred ? 2 : 1);
          var pct = Math.max(5, Math.min(100, Math.round(w / areaW * 100)));
          setImageWidth(editor, pct + '%', batch);
          badge.textContent = pct + '%'; badge.style.display = 'block';
          badge.style.left = (ev.clientX + 14) + 'px'; badge.style.top = (ev.clientY + 14) + 'px';
        }
        function up(){
          h.removeEventListener('pointermove', move); h.removeEventListener('pointerup', up); h.removeEventListener('pointercancel', up);
          badge.style.display = 'none'; view.focus(); place();
        }
        h.addEventListener('pointermove', move); h.addEventListener('pointerup', up); h.addEventListener('pointercancel', up);
      });
    });
  }
  function attachEmbedTool(editor){
    var box = editor.ui.view.element; if (!box || !box.parentNode) return;
    var btn = document.createElement('button');
    btn.type = 'button';
    btn.innerHTML = '&lt;/&gt; Embed code <span style="font-weight:400;color:var(--muted)">— YouTube, X, Instagram, TikTok…</span>';
    btn.style.cssText = 'margin-top:7px;padding:6px 12px;font-size:var(--fs-sm);font-weight:600;border:1px solid #d0d0d0;border-radius:0;background:none;color:inherit;cursor:pointer';
    box.parentNode.insertBefore(btn, box.nextSibling);
    btn.addEventListener('click', function(){
      embedDialog(function(url){
        editor.execute('mediaEmbed', url);
        editor.editing.view.focus();
      });
    });
  }
})();
</script>
<?php endif; ?>
<script src="admin.js?v=<?= filemtime(dirname(__DIR__) . '/admin.js') ?>"></script>
</body>
</html>
