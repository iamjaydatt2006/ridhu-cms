/* Media Library: upload queue (real XHR progress, cancel, background optimisation), selection and bulk actions. */
(function(){
  'use strict';
  var $ = function(s, c){ return (c || document).querySelector(s); };
  var $$ = function(s, c){ return Array.prototype.slice.call((c || document).querySelectorAll(s)); };
  var CSRF = ($('meta[name="admin-csrf"]') || {}).content || '';
  var say = function(t){ if (window.RidhuA11y) RidhuA11y.announce(t); };
  var human = function(b){ return b >= 1048576 ? (b / 1048576).toFixed(1) + ' MB' : (b >= 1024 ? Math.round(b / 1024) + ' KB' : b + ' B'); };

  /* ---------- upload panel ---------- */
  var toggle = $('#mlUploadToggle'), panel = $('#mlUpload');
  if (toggle && panel) {
    toggle.addEventListener('click', function(){
      var open = panel.hidden; panel.hidden = !open; toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
      if (open) { var p = $('#mlFiles', panel); if (p) p.focus(); }   /* the real (visually hidden) file input */
    });
  }
  var drop = $('#mlDrop'), input = $('#mlFiles'), list = $('#mlQueue');
  if (drop && input && list) {
    var MAX = parseInt(drop.getAttribute('data-max'), 10) || 0;
    var ACCEPT = (drop.getAttribute('data-accept') || '').split(',');
    var batch = 'up-' + Date.now().toString(36) + Math.random().toString(36).slice(2, 6);
    var items = [], active = 0, PARALLEL = 2, running = false, shownDone = 0;
    var head = $('#mlQueueHead'), sum = $('#mlQueueSum'), reload = $('#mlReload');

    ['dragenter', 'dragover'].forEach(function(ev){ drop.addEventListener(ev, function(e){ e.preventDefault(); drop.classList.add('drag'); }); });
    ['dragleave', 'drop'].forEach(function(ev){ drop.addEventListener(ev, function(e){ e.preventDefault(); drop.classList.remove('drag'); }); });
    drop.addEventListener('drop', function(e){ if (e.dataTransfer && e.dataTransfer.files.length) add(e.dataTransfer.files); });
    input.addEventListener('change', function(){ add(input.files); input.value = ''; });

    function summary(){
      var c = { queued: 0, uploading: 0, processing: 0, done: 0, error: 0, cancelled: 0, duplicate: 0 };
      items.forEach(function(it){ c[it.state] = (c[it.state] || 0) + 1; });
      var parts = [];
      if (c.uploading + c.queued) parts.push((c.uploading + c.queued) + ' uploading');
      if (c.processing) parts.push(c.processing + ' optimising');
      if (c.done) parts.push(c.done + ' done');
      if (c.duplicate) parts.push(c.duplicate + ' already in library');
      if (c.error) parts.push(c.error + ' failed');
      if (c.cancelled) parts.push(c.cancelled + ' cancelled');
      sum.textContent = parts.join(' · ');
      head.hidden = items.length === 0;
      var busy = c.uploading + c.queued + c.processing;
      reload.hidden = busy > 0 || (c.done + c.duplicate) === 0;
      if (busy === 0 && c.done > shownDone) { shownDone = c.done; refreshResults(); }
      $('#mlCancelAll').hidden = (c.uploading + c.queued) === 0;
    }
    function set(it, state, text, link){
      it.state = state; it.li.setAttribute('data-state', state);
      it.msg.textContent = text;
      if (link) { it.link.href = link; it.link.hidden = false; }
      if (state !== 'uploading' && state !== 'queued') it.cancel.hidden = true;
      it.retry.hidden = !((state === 'error' || state === 'cancelled') && it.valid && !it.id);   /* invalid files can not be retried */
      if (state === 'done' || state === 'duplicate' || state === 'processing') { it.bar.value = 100; }
      summary();
    }
    function add(files){
      Array.prototype.forEach.call(files, function(file){
        var li = document.createElement('li'); li.className = 'ml-qi';
        li.innerHTML = '<span class="ml-qn"></span><span class="ml-qs"></span><progress max="100" value="0"></progress><span class="ml-qm"></span>'
          + '<a class="btn sm ghost ml-ql" hidden>Open</a><button type="button" class="btn sm ghost ml-qc">Cancel</button><button type="button" class="btn sm ghost ml-qr" hidden>Retry</button>';
        $('.ml-qn', li).textContent = file.name; $('.ml-qs', li).textContent = human(file.size);
        var it = { file: file, li: li, bar: $('progress', li), msg: $('.ml-qm', li), link: $('.ml-ql', li), cancel: $('.ml-qc', li), retry: $('.ml-qr', li), state: 'queued', xhr: null, id: 0, valid: true };
        it.retry.setAttribute('aria-label', 'Retry ' + file.name);
        it.retry.addEventListener('click', function(){ it.bar.value = 0; it.cancel.hidden = false; set(it, 'queued', 'Waiting…'); pump(); });
        it.bar.setAttribute('aria-label', 'Upload progress for ' + file.name);
        it.cancel.setAttribute('aria-label', 'Cancel ' + file.name);
        it.cancel.addEventListener('click', function(){ if (it.xhr) it.xhr.abort(); else if (it.state === 'queued') set(it, 'cancelled', 'Cancelled.'); });
        list.appendChild(li); items.push(it);
        var ext = (file.name.split('.').pop() || '').toLowerCase();
        var okType = ACCEPT.indexOf(file.type) >= 0 || (file.type === '' && ['jpg','jpeg','png','gif','webp','avif','svg','mp4','webm','pdf'].indexOf(ext) >= 0);
        if (!okType) { it.valid = false; set(it, 'error', 'This file type is not accepted.'); }
        else if (MAX && file.size > MAX) { it.valid = false; set(it, 'error', 'Larger than the ' + human(MAX) + ' limit.'); }
        else set(it, 'queued', 'Waiting…');
      });
      say(files.length + ' file' + (files.length === 1 ? '' : 's') + ' added to the upload queue.');
      pump();
    }
    function pump(){
      while (active < PARALLEL) {
        var next = items.filter(function(i){ return i.state === 'queued'; })[0];
        if (!next) break;
        start(next);
      }
    }
    function start(it){
      active++; set(it, 'uploading', 'Uploading…');
      var fd = new FormData(); fd.append('file', it.file); fd.append('batch', batch); fd.append('_csrf', CSRF);
      var folder = $('#mlUpFolder'); if (folder && folder.value) fd.append('folder', folder.value);
      var x = new XMLHttpRequest(); it.xhr = x;
      x.open('POST', 'media-api.php?action=upload');
      x.setRequestHeader('X-CSRF', CSRF);
      x.upload.addEventListener('progress', function(e){ if (e.lengthComputable) { var p = Math.round(e.loaded / e.total * 100); it.bar.value = p; it.msg.textContent = 'Uploading… ' + p + '%'; } });
      x.addEventListener('load', function(){
        var d = null; try { d = JSON.parse(x.responseText); } catch (e) {}
        if (x.status >= 200 && x.status < 300 && d && d.ok) {
          it.id = d.id;
          if (d.duplicate) set(it, 'duplicate', d.message, 'media-item.php?id=' + d.id);
          else if (d.status === 'pending') { set(it, 'processing', 'Uploaded. Optimising…', 'media-item.php?id=' + d.id); runJobs(); }
          else set(it, 'done', d.message || 'Uploaded.', 'media-item.php?id=' + d.id);
        } else {
          set(it, 'error', (d && (d.message || (d.error && d.error.message))) || (x.status === 413 ? 'The file is larger than the server accepts.' : 'Upload failed (HTTP ' + x.status + ').'));
        }
      });
      x.addEventListener('error', function(){ set(it, 'error', 'Network error. Check the connection and try again.'); });
      x.addEventListener('abort', function(){ set(it, 'cancelled', 'Cancelled.'); });
      x.addEventListener('loadend', function(){ it.xhr = null; active--; pump(); });
      x.send(fd);
    }
    /* optimisation runs as background jobs; the page asks the server to work through this batch */
    function runJobs(){
      if (running) return; running = true;
      var fd = new FormData(); fd.append('batch', batch); fd.append('_csrf', CSRF);
      fetch('media-api.php?action=run_jobs', { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF': CSRF } })
        .then(function(r){ return r.json(); })
        .then(function(d){
          running = false;
          (d.batch || []).forEach(function(j){
            var it = items.filter(function(i){ return i.id === j.media_id; })[0]; if (!it || it.state !== 'processing') return;
            if (j.type !== 'optimize') return;
            if (j.status === 'completed') set(it, 'done', j.result || 'Optimised.');
            else if (j.status === 'failed') set(it, 'error', 'Stored, but optimisation failed: ' + (j.error || 'unknown error') + ' The original is kept.');
            else if (j.error) it.msg.textContent = 'Retrying optimisation: ' + j.error;
          });
          var waiting = items.some(function(i){ return i.state === 'processing'; });
          if (waiting) setTimeout(runJobs, d.pending > 0 ? 300 : 3000);
        })
        .catch(function(){ running = false; setTimeout(runJobs, 4000); });
    }
    $('#mlCancelAll').addEventListener('click', function(){
      items.forEach(function(it){ if (it.xhr) it.xhr.abort(); else if (it.state === 'queued') set(it, 'cancelled', 'Cancelled.'); });
    });
    window.addEventListener('beforeunload', function(e){ if (items.some(function(i){ return i.state === 'uploading' || i.state === 'queued'; })) { e.preventDefault(); e.returnValue = ''; } });
  }

  /* ---------- background behind transparent previews (light / dark checkerboard), remembered in this browser ---------- */
  var bgSeg = $('[data-alpha-bg]');
  if (bgSeg) {
    bgSeg.hidden = false;
    var paintBg = function(){ var dark = document.documentElement.classList.contains('ml-alpha-dark'); $$('button', bgSeg).forEach(function(b){ b.setAttribute('aria-pressed', (b.getAttribute('data-bg') === 'dark') === dark ? 'true' : 'false'); }); };
    bgSeg.addEventListener('click', function(e){
      var b = e.target.closest('button[data-bg]'); if (!b) return;
      var dark = b.getAttribute('data-bg') === 'dark';
      document.documentElement.classList.toggle('ml-alpha-dark', dark);
      try { localStorage.setItem('ml-alpha-bg', dark ? 'dark' : 'light'); } catch (e2) {}
      paintBg(); say(dark ? 'Dark background behind transparent images.' : 'Light background behind transparent images.');
    });
    paintBg();
  }

  /* ---------- library results: replaced in place after uploads (same page, filters and selection) ---------- */
  var refreshing = false;
  function refreshResults(){
    var res = $('#mlResults'), pager = $('#mlPager');
    if (!res || refreshing) return;
    refreshing = true;
    fetch(location.href, { credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } })
      .then(function(r){ if (!r.ok) throw new Error('HTTP ' + r.status); return r.text(); })
      .then(function(html){
        var doc = new DOMParser().parseFromString(html, 'text/html');
        var nr = doc.getElementById('mlResults'), np = doc.getElementById('mlPager');
        if (!nr) return;
        var keep = selectedIds();
        res.replaceWith(nr);
        if (pager && np) pager.replaceWith(np);
        var all0 = $('#mlAll'); if (all0 && $('input.ml-check', nr)) { all0.disabled = false; all0.setAttribute('aria-controls', 'mlItems'); }
        restore(keep);
        say('The library was updated with the new files.');
        if (reload) reload.hidden = true;
      })
      .catch(function(){ /* the "Show new files" link stays as the fallback */ })
      .then(function(){ refreshing = false; });
  }

  /* ---------- selection + bulk actions ----------
     Only the selection indicator changes (.is-selected: inset ring and tint, see admin.css); no size, border width or
     position. The selection survives switching between grid and list view, thumbnail size and density on the same
     page of results (sessionStorage, keyed by the filters and page); a bulk action clears it. */
  var form = $('#mlBulk');
  if (!form) return;
  var all = $('#mlAll'), count = $('#mlCount'), action = $('#mlAction'), meta = $('#mlMetaFields');
  var checks = function(){ return $$('input.ml-check', form); };
  var KEY = (function(){
    var q = new URLSearchParams(location.search);
    ['view', 'grid', 'mode'].forEach(function(k){ q.delete(k); });
    Array.from(q.keys()).forEach(function(k){ if (q.get(k) === '' || (k === 'page' && q.get(k) === '1') || (k === 'sort' && q.get(k) === 'new')) q.delete(k); });   /* defaults and empty filters do not change the result set */
    q.sort && q.sort();
    return 'ml-sel:' + location.pathname + '?' + q.toString();
  })();
  function selectedIds(){ return checks().filter(function(x){ return x.checked; }).map(function(x){ return x.value; }); }
  function save(ids){ try { if (ids.length) sessionStorage.setItem(KEY, JSON.stringify(ids)); else sessionStorage.removeItem(KEY); } catch (e) {} }
  function restore(ids){ checks().forEach(function(x){ x.checked = ids.indexOf(x.value) >= 0; }); update(true); }
  var lastN = -1;
  function update(silent){
    var c = checks(), n = 0;
    c.forEach(function(x){
      var card = x.closest('.ml-card, tr');
      if (card) card.classList.toggle('is-selected', x.checked);
      if (x.checked) n++;
    });
    count.textContent = n + ' selected';
    form.classList.toggle('has-sel', n > 0);
    if (all) { all.checked = n > 0 && n === c.length; all.indeterminate = n > 0 && n < c.length; }
    save(selectedIds());
    if (!silent && n !== lastN) say(n === 0 ? 'No files selected.' : n + ' file' + (n === 1 ? '' : 's') + ' selected.');
    lastN = n;
  }
  if (all) all.addEventListener('change', function(){ var on = all.checked; checks().forEach(function(x){ x.checked = on; }); update(true); say(on ? 'All ' + checks().length + ' files on this page selected.' : 'Selection cleared.'); lastN = on ? checks().length : 0; });
  form.addEventListener('change', function(e){ if (e.target.classList && e.target.classList.contains('ml-check')) update(); });
  /* shift-click selects a range */
  var last = null;
  form.addEventListener('click', function(e){
    var c = e.target.closest && e.target.closest('input.ml-check'); if (!c) return;
    var list = checks();
    if (e.shiftKey && last && last !== c && list.indexOf(last) >= 0) { var a = list.indexOf(last), b = list.indexOf(c); list.slice(Math.min(a, b), Math.max(a, b) + 1).forEach(function(x){ x.checked = c.checked; }); update(); }
    last = c;
  });
  function extras(){
    var v = action.value;
    $$('.ml-extra', form).forEach(function(x){ x.hidden = (' ' + x.getAttribute('data-for') + ' ').indexOf(' ' + v + ' ') < 0; });
    if (meta) meta.hidden = v !== 'meta';
  }
  action.addEventListener('change', extras); extras();
  form.addEventListener('submit', function(e){
    var n = selectedIds().length;
    if (!action.value) { e.preventDefault(); say('Choose a bulk action first.'); action.focus(); return; }
    if (n === 0) { e.preventDefault(); say('Select at least one file.'); alert('Select at least one file first.'); return; }
    if (action.value === 'trash' && !confirm('Move ' + n + ' file' + (n === 1 ? '' : 's') + ' to the Trash? Files used by published content are skipped. Trashed files are deleted permanently after the retention period.')) { e.preventDefault(); return; }
    if (action.value === 'convert' && !confirm('Convert ' + n + ' file' + (n === 1 ? '' : 's') + '? Files that are used anywhere are skipped, because converting changes the address.')) { e.preventDefault(); return; }
    save([]);                                                            /* the action runs: start fresh afterwards */
  });
  var stored = []; try { stored = JSON.parse(sessionStorage.getItem(KEY) || '[]') || []; } catch (e) { stored = []; }
  restore(Array.isArray(stored) ? stored.map(String) : []);
  lastN = selectedIds().length;
})();
