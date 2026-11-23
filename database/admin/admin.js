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

  /* media picker (reusable) */
  (function(){
    var modal = null, onPick = null;
    function build(){
      modal = document.createElement('div');
      modal.className = 'media-modal';
      modal.innerHTML = '<div class="media-modal-box"><div class="media-modal-head"><h2 class="media-modal-h" id="mediaPickTitle">Media Library</h2><button type="button" class="media-modal-x" aria-label="Close the media library" title="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button></div><div class="media-modal-grid" role="list" aria-busy="true"></div></div>';
      document.body.appendChild(modal);
      modal.addEventListener('click', function(e){ if(e.target===modal || (e.target.closest && e.target.closest('.media-modal-x'))) shut(); });
      return modal;
    }
    function shut(){ if(modal) RidhuDialog.close(modal); onPick=null; }
    function openPicker(cb){
      onPick = cb;
      var m = modal || build();
      RidhuDialog.open(m, { labelledby: 'mediaPickTitle' });
      var grid = m.querySelector('.media-modal-grid');
      grid.setAttribute('aria-busy', 'true');
      grid.innerHTML = '<p class="media-modal-msg" role="status">Loading images…</p>';
      fetch('media-list.php', { credentials:'same-origin' }).then(function(r){ return r.json(); }).then(function(d){
        grid.removeAttribute('aria-busy');
        if(!d.items || !d.items.length){ grid.innerHTML = '<p class="media-modal-msg" role="status">No images yet — upload some in <a href="media.php">Media</a>.</p>'; return; }
        grid.innerHTML = '';
        RidhuA11y.announce(d.items.length + ' images. Choose one.');
        d.items.forEach(function(it){
          var b = document.createElement('button');
          b.type='button'; b.className='media-pick-item media-thumb' + (it.has_alpha ? ' is-alpha' : ''); b.title = it.alt || it.url;
          b.setAttribute('role', 'listitem');
          b.setAttribute('aria-label', 'Choose ' + (it.alt || (it.url.split('/').pop() || 'image')));
          var img = document.createElement('img'); img.src = it.thumb || it.url; img.alt = ''; img.loading='lazy';
          b.appendChild(img);
          b.addEventListener('click', function(){ var cb=onPick; shut(); if(cb) cb(it.url, it.alt, it); });
          grid.appendChild(b);
        });
      }).catch(function(){ grid.removeAttribute('aria-busy'); grid.innerHTML = '<p class="media-modal-msg" role="alert">Could not load the media library. Close this window and try again.</p>'; });
    }
    window.RidhuMediaPicker = openPicker;   // used by the web story editor and galleries: openPicker(function(url, alt, item){ … }); item = {id, url, thumb, alt, title, width, height}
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
        if(inp) openPicker(function(url){ fillTarget(inp, url, btn); });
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
    document.addEventListener('keydown', function(e){ if(e.key==='Escape') shut(); });
    /* live thumbnail preview for inputs with data-preview="#box" */
    $$('input[data-preview]').forEach(function(inp){
      var box = document.querySelector(inp.getAttribute('data-preview'));
      /* .media-thumb boxes show an <img> (whole image, centred, padded: the shared thumbnail component); others (the
         round avatar) keep the cropped background */
      function upd(){
        if(!box) return;
        var v = inp.value.trim();
        if (box.classList.contains('media-thumb')){
          var im = box.querySelector('img');
          if (v){ if(!im){ im = document.createElement('img'); im.alt = ''; box.appendChild(im); } if (im.getAttribute('src') !== v) im.src = v; box.classList.add('has'); }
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
