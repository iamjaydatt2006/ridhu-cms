/* Ridhu CMS — Admin panel interactions */
(function(){
  'use strict';
  try { if (localStorage.getItem('ml-alpha-bg') === 'dark') document.documentElement.classList.add('ml-alpha-dark'); } catch (e) {}   /* Media Library: dark checkerboard */
  var $=function(s,c){return (c||document).querySelector(s);};
  var $$=function(s,c){return Array.prototype.slice.call((c||document).querySelectorAll(s));};

  /* ---------- display preferences (sidebar rail, table density, content width) ---------- */
  var root=document.documentElement, PKEY='btn-admin-prefs';
  try{ localStorage.removeItem('top-admin-theme'); }catch(e){}           /* dark theme was retired */
  function prefs(){ try{ return JSON.parse(localStorage.getItem(PKEY)||'{}'); }catch(e){ return {}; } }
  function savePref(k,v){ var p=prefs(); if(v) p[k]=v; else delete p[k]; try{ localStorage.setItem(PKEY, JSON.stringify(p)); }catch(e){} }
  function applyPrefs(){
    var p=prefs();
    if(p.rail) root.setAttribute('data-sb','rail'); else root.removeAttribute('data-sb');
    if(p.density==='compact') root.setAttribute('data-density','compact'); else root.removeAttribute('data-density');
    if(p.width==='fixed') root.setAttribute('data-width','fixed'); else root.removeAttribute('data-width');
    $$('[data-pref]').forEach(function(cb){ var on=cb.getAttribute('data-on')||true; cb.checked = p[cb.getAttribute('data-pref')]===on || (on===true && !!p[cb.getAttribute('data-pref')]); });
  }
  $$('[data-pref]').forEach(function(cb){ cb.addEventListener('change',function(){ savePref(cb.getAttribute('data-pref'), cb.checked ? (cb.getAttribute('data-on')||true) : null); applyPrefs(); }); });
  applyPrefs();

  /* ---------- navigation: mobile drawer + desktop rail ---------- */
  var sb=$('#sidebar'), bg=$('.drawer-bg'), mb=$('.menu-btn');
  var mq=window.matchMedia('(max-width:1024px)'), lastFocus=null;
  function drawerOpen(){ return sb && sb.classList.contains('open'); }
  function openDrawer(){
    if(!sb) return; lastFocus=document.activeElement;
    sb.classList.add('open'); if(bg){ bg.hidden=false; } document.body.classList.add('no-scroll');
    if(mb) mb.setAttribute('aria-expanded','true');
    var f=$('.sb-nav a.active',sb)||$('.sb-close',sb); if(f) f.focus();
  }
  function closeDrawer(){
    if(!drawerOpen()) return;
    sb.classList.remove('open'); if(bg){ bg.hidden=true; } document.body.classList.remove('no-scroll');
    if(mb) mb.setAttribute('aria-expanded','false');
    if(lastFocus && lastFocus.focus) lastFocus.focus();
  }
  if(mb) mb.addEventListener('click',function(){
    if(mq.matches){ drawerOpen() ? closeDrawer() : openDrawer(); }
    else { var rail=!prefs().rail; savePref('rail', rail); applyPrefs(); mb.setAttribute('aria-expanded', rail ? 'false' : 'true'); }
  });
  if(mb && !mq.matches) mb.setAttribute('aria-expanded', prefs().rail ? 'false' : 'true');
  var sc=$('.sb-close'); if(sc) sc.addEventListener('click',closeDrawer);
  if(bg) bg.addEventListener('click',closeDrawer);
  if(sb) sb.addEventListener('click',function(e){ if(mq.matches && e.target.closest('.sb-nav a')) closeDrawer(); });   /* close after navigation */
  if(sb) sb.addEventListener('keydown',function(e){                       /* keep Tab inside the open drawer */
    if(e.key!=='Tab' || !drawerOpen()) return;
    var f=$$('a[href],button:not([disabled])',sb).filter(function(x){ return x.offsetParent!==null; });
    if(!f.length) return; var first=f[0], last=f[f.length-1];
    if(e.shiftKey && document.activeElement===first){ e.preventDefault(); last.focus(); }
    else if(!e.shiftKey && document.activeElement===last){ e.preventDefault(); first.focus(); }
  });
  document.addEventListener('keydown',function(e){ if(e.key==='Escape' && drawerOpen()){ e.preventDefault(); closeDrawer(); } });
  mq.addEventListener ? mq.addEventListener('change',function(){ closeDrawer(); }) : mq.addListener(closeDrawer);

  /* ---------- account dropdown (and any [data-dd]) ---------- */
  $$('[data-dd]').forEach(function(dd){
    var btn=$('button[aria-haspopup]',dd), menu=$('.dd-menu',dd); if(!btn||!menu) return;
    function show(v){ menu.hidden=!v; btn.setAttribute('aria-expanded', v?'true':'false'); if(v){ var f=$('[role=menuitem],input',menu); if(f) f.focus(); } }
    btn.addEventListener('click',function(e){ e.stopPropagation(); show(menu.hidden); });
    menu.addEventListener('click',function(e){ e.stopPropagation(); });
    document.addEventListener('click',function(){ if(!menu.hidden) show(false); });
    dd.addEventListener('keydown',function(e){
      if(e.key==='Escape' && !menu.hidden){ e.stopPropagation(); show(false); btn.focus(); }
      if((e.key==='ArrowDown'||e.key==='ArrowUp') && !menu.hidden){
        e.preventDefault(); var it=$$('[role=menuitem],input',menu), i=it.indexOf(document.activeElement);
        it[(i + (e.key==='ArrowDown'?1:-1) + it.length) % it.length].focus();
      }
    });
  });
  document.addEventListener('keydown',function(e){ if(e.key==='Escape') closeDrawer(); });

  /* tables written in the rich-text editor are story content, not admin lists: none of the admin's table
     enhancements (sorting buttons, captions, card labels) may touch them, or they would be saved into the story */
  function isContent(el){ return !!(el.closest && el.closest('.ed, .jodit-container, .rt-content, [contenteditable="true"]')); }
  window.RidhuIsContent = isContent;   /* the other blocks of this file use it too */
  /* required fields: every form marks them the same way (a red * after the label, as the article and page editors
     do). Screen readers already announce "required" from the attribute, so the mark is hidden from them. */
  $$('input[required], select[required], textarea[required]').forEach(function(f){
    if (f.type === 'hidden' || f.type === 'checkbox' || f.type === 'radio' || isContent(f)) return;
    var lab = (f.labels && f.labels[0]) || f.closest('label');
    if (!lab || lab.querySelector('.req') || /\*\s*$/.test(lab.textContent.split('\n')[0] || '')) return;
    var mark = document.createElement('span'); mark.className = 'req'; mark.setAttribute('aria-hidden', 'true'); mark.textContent = ' *';
    // the label's own text and the mark in one inline box: in a flex or grid label (.f-label) a separate element would
    // become a row of its own
    var first = Array.prototype.find.call(lab.childNodes, function(n){ return n.nodeType === 3 && n.data.trim(); });
    if (first) {
      var box = document.createElement('span'); box.className = 'f-text';
      first.parentNode.insertBefore(box, first); box.appendChild(first); box.appendChild(mark);
    } else if (!lab.contains(f)) {
      var hint = lab.querySelector('small, .hint');          // before a note inside the label ("Title (up to 90 characters)")
      if (hint) lab.insertBefore(mark, hint); else lab.appendChild(mark);
    }
  });
  /* sortable table columns — every column except "Action" */
  function cellText(td){ return td ? td.textContent.trim() : ''; }
  $$('.panel table').forEach(function(table){
    if(isContent(table)) return;
    if(table.hasAttribute('data-nosort')){ $$('thead th', table).forEach(function(th){ if(th.querySelector('a[href]')) th.classList.add('th-link'); }); return; } /* e.g. the permissions grid: rows must stay in order */
    $$('thead th', table).forEach(function(th){ if(th.querySelector('a[href]')) th.classList.add('th-link'); });   /* server-sorted headers (the phone sort strip) */
    if(document.querySelector('.dyn-pager')) return; /* paginated list: sorting one page in the browser would mislead */
    var ths = $$('thead th', table);
    ths.forEach(function(th, ci){
      if(/action/i.test(th.textContent)) return;
      if(th.querySelector('a[href]')){ th.classList.add('th-link'); return; } /* server-side sorted column (has a link) — don't double-bind */
      if(!th.textContent.trim() || th.querySelector('input,button,select')) return; /* checkbox / empty header columns */
      th.classList.add('th-sort');
      var btn = document.createElement('button');   /* keyboard-operable; the cell itself stays a table cell */
      btn.type = 'button'; btn.className = 'th-btn';
      while(th.firstChild) btn.appendChild(th.firstChild);
      th.appendChild(btn);
      btn.addEventListener('click', function(){
        var tbody = table.querySelector('tbody'); if(!tbody) return;
        var rows = Array.prototype.slice.call(tbody.querySelectorAll('tr')).filter(function(r){ return r.children.length > 1; });   /* skip "no results" rows */
        if(rows.length < 2) return;
        var asc = th.getAttribute('aria-sort') !== 'ascending';
        ths.forEach(function(t){ t.removeAttribute('aria-sort'); });
        th.setAttribute('aria-sort', asc ? 'ascending' : 'descending');
        rows.sort(function(a,b){
          var ta = cellText(a.children[ci]), tb = cellText(b.children[ci]);
          var na = parseFloat(ta.replace(/,/g,'').replace(/[^0-9.\-]/g,'')),
              nb = parseFloat(tb.replace(/,/g,'').replace(/[^0-9.\-]/g,''));
          var numeric = /\d/.test(ta) && /\d/.test(tb) && !isNaN(na) && !isNaN(nb);
          var cmp = numeric ? (na - nb) : ta.localeCompare(tb);
          return asc ? cmp : -cmp;
        });
        rows.forEach(function(r){ tbody.appendChild(r); });
      });
    });
  });

  /* article editor: show fields only relevant to the selected type ([data-type="video,photo"]) */
  (function(){
    var sel = document.getElementById('articleType');
    if (!sel) return;
    var fields = $$('[data-type]');
    function apply(){
      var t = sel.value;
      fields.forEach(function(el){
        var types = (el.getAttribute('data-type') || '').split(',').map(function(s){ return s.trim(); });
        el.style.display = types.indexOf(t) >= 0 ? '' : 'none';
      });
    }
    sel.addEventListener('change', apply); apply();
  })();

  /* Media Library picker (reusable): RidhuMediaPicker(onPick, {multiple, current, title})
     onPick(url, alt, item) is called once per chosen image, after the user confirms ("Use this image" or a double click),
     never on the first click. item = {id, url, thumb, alt, title, name, format, width, height, caption, credit}.
     The picker is one RidhuDialog: it opens above whatever dialog opened it (the stack decides the layer), the dialog
     below is inert and keeps its state, Escape and Cancel close only the picker, focus returns to the opener.
     Search, format filter and "Load more" use media-list.php (one page at a time; older answers are ignored). */
  (function(){
    var PER = 40;
    var modal = null, st = null, seq = 0, ctl = null, qT = 0;
    var FORMATS = [['', 'All formats'], ['jpg', 'JPEG'], ['png', 'PNG'], ['webp', 'WebP'], ['gif', 'GIF'], ['avif', 'AVIF'], ['svg', 'SVG']];
    function q(s){ return modal.querySelector(s); }
    function esc(s){ return String(s == null ? '' : s).replace(/[&<>"']/g, function(c){ return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
    function build(){
      modal = document.createElement('div');
      modal.className = 'media-modal';
      modal.hidden = true;
      modal.innerHTML = '<div class="media-modal-box">'
        + '<div class="media-modal-head"><h2 class="media-modal-h" id="mediaPickTitle">Media Library</h2><button type="button" class="media-modal-x" data-mp-x aria-label="Close the Media Library" title="Close (Esc)"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button></div>'
        + '<div class="mp-tools" role="search"><label class="mp-search"><span class="sr-only">Search images</span><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i><input type="search" data-mp-q placeholder="Search by name, description or caption" autocomplete="off" maxlength="100"></label>'
        + '<label class="mp-format"><span class="sr-only">Format</span><select data-mp-format>' + FORMATS.map(function(f){ return '<option value="' + f[0] + '">' + f[1] + '</option>'; }).join('') + '</select></label></div>'
        + '<p class="mp-count" data-mp-count role="status" aria-live="polite"></p>'
        + '<div class="mp-body"><div class="media-modal-grid" role="list" aria-label="Images" aria-describedby="mpHelp"></div>'
        + '<div class="mp-state" data-mp-state hidden></div>'
        + '<p class="mp-more" hidden><button type="button" class="btn ghost" data-mp-more>Load more</button></p></div>'
        + '<p class="sr-only" id="mpHelp">Select an image, then press Use this image. Arrow keys move between images.</p>'
        + '<div class="media-modal-foot"><p class="mp-sel" data-mp-sel aria-live="polite">No image selected</p>'
        + '<div class="mp-act"><button type="button" class="btn ghost" data-mp-cancel>Cancel</button><button type="button" class="btn" data-mp-ok disabled><i class="fa-solid fa-check" aria-hidden="true"></i><span data-mp-ok-l>Use this image</span></button></div></div>'
        + '</div>';
      document.body.appendChild(modal);
      // a click on the backdrop (outside the box) or the close / cancel buttons: close without choosing
      modal.addEventListener('mousedown', function(e){ if(e.target === modal) shut(); });
      modal.addEventListener('click', function(e){ if(e.target.closest && e.target.closest('[data-mp-x],[data-mp-cancel]')) shut(); });
      q('[data-mp-ok]').addEventListener('click', confirm);
      q('[data-mp-more]').addEventListener('click', function(){ load(st.page + 1); });
      q('[data-mp-q]').addEventListener('input', function(){ clearTimeout(qT); qT = setTimeout(function(){ load(1); }, 300); });
      q('[data-mp-q]').addEventListener('keydown', function(e){ if(e.key === 'Enter'){ e.preventDefault(); clearTimeout(qT); load(1); } });
      q('[data-mp-format]').addEventListener('change', function(){ load(1); });
      var grid = q('.media-modal-grid');
      grid.addEventListener('click', function(e){ var b = e.target.closest('.media-pick-item'); if(b) toggle(b); });
      grid.addEventListener('dblclick', function(e){ var b = e.target.closest('.media-pick-item'); if(b){ toggle(b, true); confirm(); } });
      grid.addEventListener('keydown', function(e){
        var items = Array.prototype.slice.call(grid.querySelectorAll('.media-pick-item')), i = items.indexOf(document.activeElement);
        if(i < 0) return;
        var cols = items.filter(function(b){ return b.offsetTop === items[0].offsetTop; }).length || 1;
        var to = { ArrowRight: i + 1, ArrowLeft: i - 1, ArrowDown: i + cols, ArrowUp: i - cols, Home: 0, End: items.length - 1 }[e.key];
        if(to === undefined) return;
        e.preventDefault();
        if(items[Math.max(0, Math.min(items.length - 1, to))]) items[Math.max(0, Math.min(items.length - 1, to))].focus();
      });
      return modal;
    }
    function shut(){
      if(!modal || !st) return;
      seq++; if(ctl){ try{ ctl.abort(); }catch(e){} ctl = null; }
      clearTimeout(qT);
      st = null;
      RidhuDialog.close(modal);
      modal.hidden = true;
    }
    function confirm(){
      if(!st || !st.sel.length) return;
      var picked = st.sel.slice(), cb = st.cb;
      shut();                                                       // first back to the dialog that asked …
      picked.forEach(function(it){ try{ cb(it.url, it.alt, it); }catch(e){ if(window.console) console.error(e); } });   // … then it gets the images
    }
    function label(){
      var n = st.sel.length, ok = q('[data-mp-ok]');
      ok.disabled = n === 0;
      q('[data-mp-ok-l]').textContent = st.multiple ? (n > 1 ? 'Add ' + n + ' images' : 'Add image') : 'Use this image';
      q('[data-mp-sel]').textContent = n === 0 ? (st.multiple ? 'No images selected' : 'No image selected')
        : n === 1 ? 'Selected: ' + st.sel[0].name + (st.sel[0].width ? ' (' + st.sel[0].width + ' × ' + st.sel[0].height + ')' : '') : n + ' images selected';
    }
    function toggle(b, only){
      var it = b._item; if(!it || !st) return;
      var at = st.sel.findIndex(function(s){ return s.id === it.id; });
      if(st.multiple){
        if(at >= 0 && !only) st.sel.splice(at, 1); else if(at < 0) st.sel.push(it);
      } else {
        st.sel = [it];
      }
      Array.prototype.forEach.call(q('.media-modal-grid').querySelectorAll('.media-pick-item'), function(x){
        var on = st.sel.some(function(s){ return s.id === x._item.id; });
        x.setAttribute('aria-pressed', on ? 'true' : 'false'); x.classList.toggle('is-selected', on);
      });
      label();
    }
    function stateMsg(html, kind){
      var s = q('[data-mp-state]');
      s.hidden = !html; s.className = 'mp-state' + (kind ? ' is-' + kind : '');
      s.setAttribute('role', kind === 'error' ? 'alert' : 'status');
      s.innerHTML = html || '';
    }
    function card(it){
      var b = document.createElement('button');
      b.type = 'button'; b.className = 'media-pick-item'; b._item = it;
      var on = st.sel.some(function(s){ return s.id === it.id; });
      b.setAttribute('aria-pressed', on ? 'true' : 'false'); if(on) b.classList.add('is-selected');
      b.setAttribute('aria-label', (it.alt || it.name) + (it.width ? ', ' + it.width + ' by ' + it.height + ' pixels' : '') + (st.current && it.url.replace(/^https?:\/\/[^/]+/, '') === st.current ? ', in use' : ''));
      b.title = it.name;
      b.innerHTML = '<span class="media-thumb' + (it.has_alpha ? ' is-alpha' : '') + '"><img alt="" loading="lazy" decoding="async"></span>'
        + '<span class="mp-name">' + esc(it.name) + '</span><span class="mp-meta">' + (it.width ? it.width + ' × ' + it.height : '') + (it.format ? (it.width ? ' · ' : '') + esc(it.format) : '') + '</span>'
        + '<span class="mp-check" aria-hidden="true"><i class="fa-solid fa-check"></i></span>';
      var img = b.querySelector('img'), tried = false;
      // a missing thumbnail falls back to the file itself; a missing file says so (the item stays listed)
      img.onerror = function(){
        if(!tried && it.thumb && img.getAttribute('src') !== it.url){ tried = true; img.src = it.url; return; }
        img.remove(); b.querySelector('.media-thumb').classList.add('is-broken');
        b.querySelector('.media-thumb').innerHTML = '<span><i class="fa-regular fa-image" aria-hidden="true"></i> Preview unavailable</span>';
      };
      img.src = it.thumb || it.url;
      return b;
    }
    function load(page){
      if(!st) return;
      var my = ++seq, grid = q('.media-modal-grid'), more = q('[data-mp-more]');
      if(ctl){ try{ ctl.abort(); }catch(e){} }
      ctl = window.AbortController ? new AbortController() : null;
      var term = q('[data-mp-q]').value.trim(), fmt = q('[data-mp-format]').value;
      if(page === 1){ grid.innerHTML = ''; q('[data-mp-count]').textContent = ''; }
      grid.setAttribute('aria-busy', 'true');
      more.disabled = true; more.parentNode.hidden = page === 1;
      stateMsg('<span class="spinner" aria-hidden="true"></span> Loading images…', 'loading');
      var url = 'media-list.php?per=' + PER + '&page=' + page + (term ? '&q=' + encodeURIComponent(term) : '') + (fmt ? '&format=' + fmt : '');
      fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' }, signal: ctl ? ctl.signal : undefined })
        .then(function(r){
          return r.json().catch(function(){ return null; }).then(function(d){
            if(r.status === 401 || r.status === 403) throw new Error('You do not have access to the Media Library (sign in again, or ask an administrator).');
            if(!r.ok || !d || !d.ok) throw new Error((d && d.error && d.error.message) || 'The Media Library could not be loaded (HTTP ' + r.status + ').');
            return d;
          });
        })
        .then(function(d){
          if(my !== seq || !st) return;                              // an older answer (the search changed meanwhile)
          grid.removeAttribute('aria-busy'); more.disabled = false;
          st.page = d.page;
          d.items.forEach(function(it){ grid.appendChild(card(it)); });
          var shown = grid.children.length;
          more.parentNode.hidden = !d.more;
          if(!d.total){
            stateMsg(term || fmt
              ? 'No image matches ' + (term ? '“' + esc(term) + '”' : 'this format') + '. <button type="button" class="btn text sm" data-mp-clear>Show all images</button>'
              : 'The Media Library has no images yet. Close this window and use <b>Upload</b>, or add images in <a href="media.php" target="_blank" rel="noopener">Media<span class="sr-only"> (opens in a new tab)</span></a>.', 'empty');
            var c = q('[data-mp-clear]'); if(c) c.addEventListener('click', function(){ q('[data-mp-q]').value = ''; q('[data-mp-format]').value = ''; load(1); q('[data-mp-q]').focus(); });
            q('[data-mp-count]').textContent = term || fmt ? 'No matching images.' : 'No images.';
            return;
          }
          stateMsg('');
          q('[data-mp-count]').textContent = (shown < d.total ? 'Showing ' + shown + ' of ' + d.total : d.total) + ' image' + (d.total === 1 ? '' : 's') + (term ? ' matching “' + term + '”' : '') + '.';
          if(page > 1 && grid.children[(page - 1) * PER]) grid.children[(page - 1) * PER].focus();   // "Load more": on to the first new image
        })
        .catch(function(er){
          if(my !== seq || !st || (er && er.name === 'AbortError')) return;
          grid.removeAttribute('aria-busy'); more.disabled = false;
          stateMsg(esc(er && er.message && !/Failed to fetch|NetworkError|Load failed/i.test(er.message) ? er.message : 'The Media Library could not be loaded: the connection failed.') + ' <button type="button" class="btn ghost sm" data-mp-retry><i class="fa-solid fa-rotate-right" aria-hidden="true"></i>Try again</button>', 'error');
          q('[data-mp-retry]').addEventListener('click', function(){ load(page); });
        });
    }
    function openPicker(cb, opts){
      opts = opts || {};
      var m = modal || build();
      if(st && RidhuDialog.isOpen(m)){ st.cb = cb; return; }          // already open (a double click): the same picker
      st = { cb: cb, multiple: !!opts.multiple, sel: [], page: 1, current: opts.current ? String(opts.current).replace(/^https?:\/\/[^/]+/, '') : '' };
      q('.media-modal-h').textContent = opts.title || (st.multiple ? 'Media Library: choose images' : 'Media Library: choose an image');
      q('.media-modal-grid').setAttribute('aria-label', st.multiple ? 'Images (select one or more)' : 'Images (select one)');
      q('[data-mp-q]').value = ''; q('[data-mp-format]').value = '';
      label();
      m.hidden = false;
      RidhuDialog.open(m, { labelledby: 'mediaPickTitle', focus: '[data-mp-q]' });
      load(1);
    }
    window.RidhuMediaPicker = openPicker;
    /* fill the target input — append (one URL per line) when the button has data-append */
    function fillTarget(inp, url, btn){
      if (btn && btn.hasAttribute('data-append')){ var cur = inp.value.trim(); inp.value = (cur ? cur + '\n' : '') + url; }
      else { inp.value = url; }
      inp.dispatchEvent(new Event('input'));
    }
    /* image fields: a .media-pick-btn (data-target="#input") fills the input */
    $$('.media-pick-btn').forEach(function(btn){
      btn.addEventListener('click', function(){
        var sel = btn.getAttribute('data-target');
        var inp = sel ? document.querySelector(sel) : null;
        if(inp) openPicker(function(url){ fillTarget(inp, url, btn); }, { current: btn.hasAttribute('data-append') ? '' : inp.value.trim() });
      });
    });
    /* image fields: a .media-upload-btn (data-target) uploads a local file → media library → fills input */
    var ADMIN_CSRF = (document.querySelector('meta[name="admin-csrf"]') || {}).content || '';
    $$('.media-upload-btn').forEach(function(btn){
      var fi = document.createElement('input'); fi.type='file'; fi.accept='image/jpeg,image/png,image/gif,image/webp'; fi.style.display='none';
      document.body.appendChild(fi);
      btn.addEventListener('click', function(){ fi.click(); });
      fi.addEventListener('change', function(){
        var f = fi.files && fi.files[0]; if(!f) return;
        var inp = document.querySelector(btn.getAttribute('data-target')); if(!inp) return;
        var lbl = btn.textContent; btn.textContent = '…'; btn.disabled = true;
        var data = new FormData(); data.append('file', f);
        var cropv = btn.getAttribute('data-crop'); if(cropv){ data.append('crop', cropv); }
        /* descriptive file name: "data-hint-from" names an input (e.g. the headline) whose text names the file */
        var hf = btn.getAttribute('data-hint-from'), he = hf ? document.querySelector(hf) : null;
        if (he && he.value.trim()) { data.append('hint', he.value.trim()); }
        fetch('media-upload.php', { method:'POST', credentials:'same-origin', headers:{ 'X-CSRF': ADMIN_CSRF }, body:data })
          .then(function(r){ return r.json(); })
          .then(function(d){ if(d && d.url){ fillTarget(inp, d.url, btn); } else { alert((d && d.error && d.error.message) || 'Upload failed'); } })
          .catch(function(){ alert('Upload failed'); })
          .then(function(){ btn.textContent = lbl; btn.disabled = false; fi.value = ''; });
      });
    });
    /* an address from a field or an attribute, made safe to hand to an element: http(s) only (never javascript: or data:), resolved,
       and percent-encoded once; '' when it is not a web address */
    function safeWebUrl(value) {
      var u, text = String(value == null ? '' : value).trim();
      if (!text) return '';
      try { u = new URL(text, location.href); } catch (e) { return ''; }
      if (u.protocol !== 'https:' && u.protocol !== 'http:') return '';
      return encodeURI(u.href).replace(/%25([0-9A-F]{2})/gi, '%$1');
    }
    /* live thumbnail preview for inputs with data-preview="#box" */
    $$('input[data-preview]').forEach(function(inp){
      var box = document.querySelector(inp.getAttribute('data-preview'));
      /* .media-thumb boxes show an <img> (whole image, centred, padded: the shared thumbnail component); others (the
         round avatar) keep the cropped background */
      function upd(){
        if(!box) return;
        var v = inp.value.trim();
        if (box.classList.contains('media-thumb')){
          var im = box.querySelector('img'), sv = safeWebUrl(v);
          if (sv){ if(!im){ im = document.createElement('img'); im.alt = ''; box.appendChild(im); } if (im.getAttribute('src') !== sv) im.src = sv; box.classList.add('has'); }
          else { if (im) im.remove(); box.classList.remove('has'); }
          return;
        }
        if(v){ box.style.backgroundImage='url("'+v.replace(/"/g,'%22')+'")'; box.classList.add('has'); } else { box.classList.remove('has'); box.style.backgroundImage=''; }
      }
      inp.addEventListener('input', upd); upd();
    });
    /* (rich-text editing: editor.js, Jodit + CodeMirror 6 — loaded by includes/foot.php) */
  })();

  /* ---------- sidebar groups: expand / collapse (state persisted; the current page's group always opens) ---------- */
  (function(){
    var GKEY='btn-admin-sb-open', saved=null;
    try{ saved=JSON.parse(localStorage.getItem(GKEY)||'null'); }catch(e){}
    var groups=$$('.sidebar .sb-group');
    function set(g,open){ var b=$('.sb-sec',g); b.setAttribute('aria-expanded', open?'true':'false'); g.classList.toggle('collapsed',!open); }
    function save(){ try{ localStorage.setItem(GKEY, JSON.stringify(groups.filter(function(g){ return !g.classList.contains('collapsed'); }).map(function(g){ return g.getAttribute('data-group'); }))); }catch(e){} }
    groups.forEach(function(g){
      var hasActive=!!$('.sb-nav a.active',g);
      set(g, hasActive || (saved ? saved.indexOf(g.getAttribute('data-group'))>=0 : true));
      $('.sb-sec',g).addEventListener('click',function(){ set(g, g.classList.contains('collapsed')); save(); });
    });
  })();

  /* sidebar: drag-to-reorder groups & items (persisted) */
  (function(){
    var sb = $('.sidebar'); if(!sb) return;
    var stack = $('.sb-stack', sb); if(!stack) return;
    var GK='top-admin-sb-grouporder', IK='top-admin-sb-itemorder';
    function getAfter(container, sel, y, exclude){
      var best={off:-Infinity, el:null};
      $$(sel, container).forEach(function(el){
        if(el===exclude || el.parentElement!==container) return;
        var b=el.getBoundingClientRect(), off=y-b.top-b.height/2;
        if(off<0 && off>best.off){ best={off:off, el:el}; }
      });
      return best.el;
    }
    function saveGroups(){ try{ localStorage.setItem(GK, JSON.stringify($$('.sb-group',stack).map(function(g){return g.getAttribute('data-group');}))); }catch(e){} }
    function saveItems(){ var m={}; $$('.sb-group',stack).forEach(function(g){ m[g.getAttribute('data-group')]=$$('.sb-nav a',g).map(function(a){return a.getAttribute('href');}); }); try{ localStorage.setItem(IK, JSON.stringify(m)); }catch(e){} }
    /* restore saved order */
    try{
      var go=JSON.parse(localStorage.getItem(GK)||'null');
      if(go&&go.length) go.forEach(function(n){ var g=stack.querySelector('.sb-group[data-group="'+n+'"]'); if(g) stack.appendChild(g); });
      var io=JSON.parse(localStorage.getItem(IK)||'null');
      if(io) $$('.sb-group',stack).forEach(function(g){ var arr=io[g.getAttribute('data-group')], nav=$('.sb-nav',g); if(arr&&nav) arr.forEach(function(h){ var a=$$('a',nav).filter(function(x){return x.getAttribute('href')===h;})[0]; if(a) nav.appendChild(a); }); });
    }catch(e){}
    /* group drag (handle = .sb-sec header) */
    var dragGroup=null;
    $$('.sb-group',stack).forEach(function(grp){
      var sec=$('.sb-sec',grp); if(!sec) return;
      sec.setAttribute('draggable','true');
      sec.setAttribute('title','Click to expand or collapse · drag to reorder');
      sec.addEventListener('dragstart',function(e){ dragGroup=grp; e.dataTransfer.effectAllowed='move'; try{e.dataTransfer.setData('text/plain','g');}catch(_){} setTimeout(function(){grp.classList.add('sb-dragging');},0); });
      sec.addEventListener('dragend',function(){ grp.classList.remove('sb-dragging'); dragGroup=null; saveGroups(); });
    });
    stack.addEventListener('dragover',function(e){ if(!dragGroup) return; e.preventDefault(); var after=getAfter(stack,'.sb-group',e.clientY,dragGroup); if(after==null) stack.appendChild(dragGroup); else stack.insertBefore(dragGroup,after); });
    /* item drag (within each group's nav) */
    var dragItem=null;
    $$('.sb-nav',sb).forEach(function(nav){
      $$('a',nav).forEach(function(a){
        a.setAttribute('draggable','true');
        a.addEventListener('dragstart',function(e){ e.stopPropagation(); dragItem=a; e.dataTransfer.effectAllowed='move'; try{e.dataTransfer.setData('text/plain','i');}catch(_){} setTimeout(function(){a.classList.add('sb-dragging');},0); });
        a.addEventListener('dragend',function(e){ e.stopPropagation(); a.classList.remove('sb-dragging'); dragItem=null; saveItems(); });
      });
      nav.addEventListener('dragover',function(e){ if(!dragItem||dragItem.parentElement!==nav) return; e.preventDefault(); e.stopPropagation(); var after=getAfter(nav,'a',e.clientY,dragItem); if(after==null) nav.appendChild(dragItem); else nav.insertBefore(dragItem,after); });
    });
  })();
})();

/* Show/hide eye on every password field (login pages have their own button and are skipped). */
(function(){
  var EYE='<i class="fa-solid fa-eye eye-on" aria-hidden="true"></i><i class="fa-solid fa-eye-slash eye-off" aria-hidden="true"></i>';
  function addEye(i){
    if (i.dataset.eye || (i.parentNode && i.parentNode.classList.contains('pw-wrap'))) return;
    i.dataset.eye = '1';
    var w = document.createElement('span'); w.className = 'pw-wrap pw-auto';
    i.parentNode.insertBefore(w, i); w.appendChild(i);
    var b = document.createElement('button'); b.type = 'button'; b.className = 'pw-eye';
    b.setAttribute('aria-label', 'Show password'); b.setAttribute('aria-pressed', 'false'); b.title = 'Show password'; b.innerHTML = EYE;
    w.appendChild(b);
    b.addEventListener('click', function(){
      var show = i.type === 'password'; i.type = show ? 'text' : 'password';
      b.classList.toggle('on', show); b.setAttribute('aria-pressed', show ? 'true' : 'false');
      var t = show ? 'Hide password' : 'Show password'; b.setAttribute('aria-label', t); b.title = t; i.focus();
    });
  }
  function scan(){ var l = document.querySelectorAll('input[type=password]'); for (var k = 0; k < l.length; k++) addEye(l[k]); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', scan); else scan();
})();

/* Shared form behaviour: confirmations, double-submit guard, auto-submit filters,
   and stacked "card" rows for wide tables on small screens. */
(function(){
  'use strict';
  var $$ = function(s, r){ return Array.prototype.slice.call((r || document).querySelectorAll(s)); };

  /* Confirm destructive actions: <form data-confirm="..."> or <button data-confirm="..."> */
  document.addEventListener('submit', function(e){
    var f = e.target; if(!(f instanceof HTMLFormElement)) return;
    var btn = e.submitter || null;
    var msg = (btn && btn.getAttribute('data-confirm')) || f.getAttribute('data-confirm');
    if(msg && f.dataset.confirmed !== '1'){
      e.preventDefault(); e.stopImmediatePropagation();
      if(!window.RidhuDialog){ if(window.confirm(msg)){ f.dataset.confirmed = '1'; resubmit(f, btn); } return; }
      var danger = !!((btn && btn.classList.contains('danger')) || f.hasAttribute('data-danger'));
      RidhuDialog.confirm({ title: (btn && btn.getAttribute('data-confirm-title')) || (danger ? 'Are you sure?' : 'Please confirm'), text: msg, danger: danger,
        ok: (btn && (btn.getAttribute('data-confirm-ok') || btn.textContent.trim())) || 'OK' }).then(function(yes){ if(yes){ f.dataset.confirmed = '1'; resubmit(f, btn); } });
      return;
    }
    delete f.dataset.confirmed;
    /* <button data-prompt="question" data-prompt-field="note">: ask for text (e.g. a reject reason) and send it */
    var ask = btn && btn.getAttribute('data-prompt');
    if(ask){
      var ans = window.prompt(ask, '');
      if(ans === null || !ans.trim()){ e.preventDefault(); e.stopImmediatePropagation(); return; }
      var fld = f.querySelector('[name="' + (btn.getAttribute('data-prompt-field') || 'note') + '"]');
      if(fld) fld.value = ans.trim();
    }
  }, true);
  /* Double-submit guard (bubble phase, so forms handled by their own JS have already called preventDefault). */
  document.addEventListener('submit', function(e){
    var f = e.target; if(!(f instanceof HTMLFormElement)) return;
    var btn = e.submitter || null;
    // a submission into another window (Preview: formtarget="_blank") leaves this page as it is: no guard, nothing disabled
    var other = (btn && btn.getAttribute('formtarget')) || f.target;
    if(e.defaultPrevented || f.method.toLowerCase() !== 'post' || f.hasAttribute('data-no-guard') || (other && other !== '_self')) return;
    if(f.dataset.submitting === '1'){ e.preventDefault(); return; }
    f.dataset.submitting = '1';
    f.setAttribute('aria-busy', 'true');
    setTimeout(function(){ $$('button[type=submit],button:not([type]),input[type=submit]', f).forEach(function(b){ if(b.formTarget === '_blank') return; b.disabled = true; if(b === btn) b.classList.add('is-loading'); }); }, 0);
  });
  window.addEventListener('pageshow', function(){
    $$('form[data-submitting]').forEach(function(f){ delete f.dataset.submitting; f.removeAttribute('aria-busy'); $$('[disabled].is-loading,button[disabled]', f).forEach(function(b){ if(!b.hasAttribute('data-keep-disabled')){ b.disabled = false; b.classList.remove('is-loading'); } }); });
  });
  function resubmit(f, btn){
    if(f.requestSubmit){ f.requestSubmit(btn && btn.form === f ? btn : undefined); return; }
    if(btn && btn.name){ var h = document.createElement('input'); h.type = 'hidden'; h.name = btn.name; h.value = btn.value; f.appendChild(h); }
    f.submit();
  }
  document.addEventListener('click', function(e){
    var a = e.target.closest && e.target.closest('a[data-confirm]');
    if(!a) return;
    e.preventDefault();
    var go = function(yes){ if(yes) location.href = a.href; };
    if(window.RidhuDialog) RidhuDialog.confirm({ text: a.getAttribute('data-confirm'), danger: a.classList.contains('danger'), ok: a.textContent.trim() || 'OK' }).then(go);
    else go(window.confirm(a.getAttribute('data-confirm')));
  });

  /* Auto-submit: page-size selects and filter dropdowns */
  $$('form[data-autosubmit] select, [data-autosubmit-field]').forEach(function(el){
    el.addEventListener('change', function(){ if(el.form){ el.form.requestSubmit ? el.form.requestSubmit() : el.form.submit(); } });
  });

  /* Every data table gets a caption (the panel heading, else the page title) so a screen reader
     announces what the table is. Existing captions are left alone. */
  (function(){
    var h1 = document.querySelector('main h1, .page-head h1');
    $$('main table').forEach(function(t){
      if (t.querySelector('caption') || t.closest('[hidden]') || window.RidhuIsContent(t)) return;
      var panel = t.closest('.panel, section'), h = panel && panel.querySelector('.panel-title, h2, h3');
      var text = (h && !h.contains(t) ? h.textContent : (h1 ? h1.textContent : '')).replace(/\s+/g, ' ').trim();
      if (!text) return;
      var c = document.createElement('caption'); c.className = 'sr-only'; c.textContent = text;
      t.insertBefore(c, t.firstChild);
    });
  })();

  /* Scrolling regions (wide tables, previews) must be reachable by keyboard: when one scrolls
     and contains nothing focusable, make it a focusable, named region. Re-checked on resize. */
  function scrollRegions(){
    $$('.tbl-wrap, pre.robots-preview, .inbox-items').forEach(function(el){
      var scrolls = el.scrollWidth > el.clientWidth + 1 || el.scrollHeight > el.clientHeight + 1;
      var hasFocusable = Array.prototype.some.call(el.querySelectorAll('a[href], button:not([disabled]), input:not([type=hidden]):not([disabled]), select, textarea'),
        function(f){ return f.getClientRects().length > 0; });
      if (scrolls && !hasFocusable) {
        el.setAttribute('tabindex', '0');
        if (!el.hasAttribute('aria-label') && !el.hasAttribute('aria-labelledby')) {
          var h = el.closest('.panel, section'); h = h && h.querySelector('h2, .panel-title');
          el.setAttribute('role', 'region');
          el.setAttribute('aria-label', (h ? h.textContent.trim() : 'Scrollable content') + ' (scrollable)');
        }
      } else if (el.getAttribute('tabindex') === '0' && el.getAttribute('role') === 'region') {
        el.removeAttribute('tabindex'); el.removeAttribute('role'); el.removeAttribute('aria-label');
      }
    });
  }
  scrollRegions();
  var srT; window.addEventListener('resize', function(){ clearTimeout(srT); srT = setTimeout(scrollRegions, 200); });

  /* Flash messages: the server-rendered alert is announced once (it is already in the page). */
  $$('.content > .alert').forEach(function(a){
    if (!a.hasAttribute('role')) a.setAttribute('role', a.classList.contains('alert-danger') ? 'alert' : 'status');
  });

  /* Card rows: copy each column header onto its cells so CSS can label them on phones */
  $$('table.tbl-cards').forEach(function(t){
    if(window.RidhuIsContent(t)) return;
    var heads = $$('thead th', t).map(function(th){   // visible header text only (not "(sorted descending)" for screen readers)
      var c = th.cloneNode(true); $$('.sr-only,.visually-hidden', c).forEach(function(x){ x.remove(); });
      return c.textContent.replace(/\s+/g, ' ').trim();
    });
    $$('tbody tr', t).forEach(function(tr){
      Array.prototype.forEach.call(tr.children, function(td, i){ if(heads[i] && !td.hasAttribute('data-label') && !td.hasAttribute('colspan')) td.setAttribute('data-label', heads[i]); });
      // the card's heading: the cell the page marked, else the first cell that is not a checkbox or a row number
      if (!tr.querySelector(':scope > .cell-main') && !tr.querySelector(':scope > td[colspan]')) {
        var main = Array.prototype.filter.call(tr.children, function(td){ return td.tagName === 'TD' && !td.classList.contains('bulk-cell') && !td.classList.contains('cb') && !td.classList.contains('cell-sn'); })[0];
        if (main) main.classList.add('cell-main');
      }
    });
  });
})();

/* ---------- newsroom notifications (bell in the top bar; collab-api.php) ---------- */
(function(){
  var dd = document.querySelector('[data-nt]'); if (!dd) return;
  var btn = dd.querySelector('button[aria-haspopup]'), list = document.getElementById('ntList'), count = document.getElementById('ntCount');
  var csrf = (document.querySelector('meta[name=admin-csrf]') || {}).content || '';
  function esc(s){ return String(s == null ? '' : s).replace(/[&<>"']/g, function(c){ return { '&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#39;' }[c]; }); }
  function setCount(n){ if (!count) return; count.textContent = n > 99 ? '99+' : n; count.hidden = n < 1; btn.setAttribute('aria-label', 'Notifications' + (n > 0 ? ', ' + n + ' unread' : '')); }
  function post(data){ return fetch('collab-api.php?action=notif_read', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF': csrf }, body: JSON.stringify(Object.assign({ action: 'notif_read' }, data)) }).then(function(r){ return r.json(); }); }
  function load(){
    fetch('collab-api.php?action=notifications', { credentials: 'same-origin' }).then(function(r){ return r.json(); }).then(function(d){
      if (!d.ok) throw 0;
      setCount(d.unread);
      list.innerHTML = d.items.length ? d.items.map(function(n){
        return '<li class="' + (n.read ? '' : 'nt-new') + '"><a role="menuitem" href="' + esc(n.url) + '" data-nt="' + n.id + '"><b>' + esc(n.title) + '</b>' + (n.body ? '<span>' + esc(n.body.length > 160 ? n.body.slice(0, 160) + '…' : n.body) + '</span>' : '') + '<small><time datetime="' + esc(n.at) + '">' + esc(new Date(n.at).toLocaleString()) + '</time></small></a></li>';
      }).join('') : '<li><span class="hint" style="display:block;padding:8px 12px">No notifications yet.</span></li>';
    }).catch(function(){ list.innerHTML = '<li><span class="hint" style="display:block;padding:8px 12px">Could not load notifications.</span></li>'; });
  }
  btn.addEventListener('click', function(){ if (btn.getAttribute('aria-expanded') === 'true') load(); });
  dd.addEventListener('click', function(e){
    var a = e.target.closest && e.target.closest('a[data-nt]');
    if (a && navigator.sendBeacon) { var fd = new FormData(); fd.append('action', 'notif_read'); fd.append('ids[]', a.getAttribute('data-nt')); fd.append('_csrf', csrf); navigator.sendBeacon('collab-api.php?action=notif_read', fd); }
    if (e.target.closest && e.target.closest('[data-nt-all]')) { post({ all: 1 }).then(function(d){ if (d.ok) { setCount(0); load(); } }); }
  });
  /* the notifications page marks an item read when it is opened, too */
  document.querySelectorAll('.content .nt-list a[data-nt]').forEach(function(a){ a.addEventListener('click', function(){ if (navigator.sendBeacon) { var fd = new FormData(); fd.append('action', 'notif_read'); fd.append('ids[]', a.getAttribute('data-nt')); fd.append('_csrf', csrf); navigator.sendBeacon('collab-api.php?action=notif_read', fd); } }); });
})();
