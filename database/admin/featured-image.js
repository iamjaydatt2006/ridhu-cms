/* Ridhu CMS: featured image field of the story editor (article-edit.php, [data-featured-image]).
 *
 * Every stage shown is a real operation, in this order:
 *   Preparing   checks in the browser: extension, size, and that the browser can decode the picture (dimensions)
 *   Uploading   XMLHttpRequest upload progress events (bytes sent / total), cancellable
 *   Processing  the upload has arrived; the server checks the real type from the bytes, integrity, stores the file
 *   Optimising  media-api.php?action=featured_process: crop, resize, WebP + responsive sizes + AVIF / JPEG copies
 *   Saving      media-api.php?action=featured_meta: alt text, caption, credit, photographer, description → library
 *   Completed   the field holds the new address; the story itself is saved with the form as usual
 * A failed stage can be retried from that stage (the file is not uploaded twice once the server has it).
 * The server validates everything again; nothing here is trusted. */
(function () {
  'use strict';
  var root = document.querySelector('[data-featured-image]');
  if (!root) return;
  var CSRF = (document.querySelector('meta[name="admin-csrf"]') || {}).content || '';
  var q = function (s) { return root.querySelector(s); };
  var input = document.getElementById('fe_image'), file = q('[data-fi-file]'), drop = q('[data-fi-drop]');
  var prog = q('[data-fi-progress]'), bar = q('[data-fi-bar]'), text = q('[data-fi-text]');
  var bCancel = q('[data-fi-cancel]'), bRetry = q('[data-fi-retry]'), bDismiss = q('[data-fi-dismiss]');
  var view = q('[data-fi-view]'), img = q('[data-fi-img]'), facts = q('[data-fi-facts]'), bClear = q('[data-fi-clear]');
  var MAX = +root.getAttribute('data-max') || 0, MAXL = root.getAttribute('data-max-label') || '';
  var TYPES = (root.getAttribute('data-types') || 'jpg,jpeg,png,gif,webp').split(',');
  var meta = { alt: 'f-image-alt', caption: 'f-image-caption', credit: 'f-image-credit', photographer: 'f-image-photographer', description: 'f-image-description' };
  var job = null;           // {file, stage, xhr, ctrl, media}
  var infoFor = '';         // the address whose details are shown

  function fmtBytes(n) {
    n = +n || 0;
    if (n < 1024) return n + ' B';
    if (n < 1048576) return (n / 1024).toFixed(n < 10240 ? 1 : 0) + ' KB';
    return (n / 1048576).toFixed(n < 10485760 ? 2 : 1) + ' MB';
  }
  function say(t, urgent) { text.textContent = t; if (window.RidhuA11y && urgent) RidhuA11y.announce(t, true); }
  function stage(name, state) {
    Array.prototype.forEach.call(prog.querySelectorAll('[data-step]'), function (li) {
      var order = ['prepare', 'upload', 'process', 'optimize', 'save', 'done'], i = order.indexOf(li.getAttribute('data-step')), cur = order.indexOf(name);
      li.className = i < cur ? 'is-done' : (i === cur ? (state === 'error' ? 'is-error' : (name === 'done' ? 'is-done' : 'is-current')) : '');
      if (i === cur) li.setAttribute('aria-current', 'step'); else li.removeAttribute('aria-current');
    });
    prog.classList.toggle('is-error', state === 'error');
    prog.classList.toggle('is-done', name === 'done' && state !== 'error');
    if (job) job.stage = name;
  }
  function buttons(cancel, retry, dismiss) { bCancel.hidden = !cancel; bRetry.hidden = !retry; bDismiss.hidden = !dismiss; }
  function busy(on) {
    root.classList.toggle('is-busy', on);
    if (file) file.disabled = on;
    var ch = q('[data-fi-choose]'); if (ch) ch.disabled = on;
    root.setAttribute('aria-busy', on ? 'true' : 'false');
  }
  function fail(st, message) {
    stage(st, 'error');
    bar.removeAttribute('value');
    bar.value = 0;
    say(message, true);
    buttons(false, true, true);
    busy(false);
  }

  /* -------- details of the image in the field (after an upload, a library pick, or on page load) -------- */
  function showFacts(d) {
    facts.textContent = '';
    var add = function (k, v) { var dt = document.createElement('dt'), dd = document.createElement('dd'); dt.textContent = k; dd.textContent = v; facts.appendChild(dt); facts.appendChild(dd); return dd; };
    add('Dimensions', d.width + ' × ' + d.height + ' px' + (d.original_width && (d.original_width !== d.width || d.original_height !== d.height) ? ' (uploaded ' + d.original_width + ' × ' + d.original_height + ')' : ''));
    add('Uploaded file', d.original_format + ', ' + fmtBytes(d.original_bytes));
    add('Delivered file', d.format + ', ' + fmtBytes(d.bytes));
    add('Saved', d.savings > 0 ? d.savings + '% smaller (' + fmtBytes(d.original_bytes - d.bytes) + ' less)' : (d.optimize_status === 'done' ? 'The uploaded file was already the smallest' : '–'));
    var copies = (d.formats || []).filter(function (f) { return f.kind !== 'delivered'; });
    if (copies.length) add('Copies', copies.map(function (f) { return f.label + ' ' + f.format + ' ' + (f.width ? f.width + 'w ' : '') + fmtBytes(f.bytes); }).join(' · '));
    var st = { done: 'Optimised', pending: 'Waiting to be optimised', processing: 'Optimising…', failed: 'Optimisation failed, the upload is used as it is', skipped: 'Used as uploaded', none: 'Used as uploaded' }[d.optimize_status] || d.optimize_status;
    add('Status', st + (d.optimize_note && d.optimize_status !== 'done' ? ' (' + d.optimize_note + ')' : ''));
    var dd = add('Library', ''); var a = document.createElement('a'); a.href = d.item_url; a.textContent = 'Open item #' + d.id; dd.appendChild(a);
    facts.hidden = false;
  }
  /* an address from a field or an attribute, made safe to hand to an element: http(s) only (never javascript: or data:), resolved,
     and percent-encoded once; '' when it is not a web address */
  function safeWebUrl(value) {
    var u, text = String(value == null ? '' : value).trim();
    if (!text) return '';
    try { u = new URL(text, location.href); } catch (e) { return ''; }
    if (u.protocol !== 'https:' && u.protocol !== 'http:') return '';
    return encodeURI(u.href).replace(/%25([0-9A-F]{2})/gi, '%$1');
  }
  function showImage(value) {
    var url = safeWebUrl(value);
    view.hidden = !url;
    if (bClear) bClear.hidden = !url;
    if (!url) { img.removeAttribute('src'); facts.textContent = ''; return; }
    if (img.getAttribute('src') !== url) img.src = url;
    img.alt = 'Featured image preview';
  }
  function loadInfo(url) {
    infoFor = url;
    facts.textContent = '';
    if (!url || !/^\/?assets\/uploads\//.test(url.replace(/^https?:\/\/[^/]+/, ''))) {
      if (url) { var dt = document.createElement('dt'), dd = document.createElement('dd'); dt.textContent = 'Source'; dd.textContent = 'Not in the Media Library: the address is used as it is.'; facts.appendChild(dt); facts.appendChild(dd); }
      return;
    }
    post('featured_info', { url: url }).then(function (d) { if (d.ok && infoFor === url) showFacts(d); }).catch(function () {});
  }
  img.addEventListener('error', function () { if (img.getAttribute('src')) { facts.textContent = ''; var dt = document.createElement('dt'), dd = document.createElement('dd'); dt.textContent = 'Preview'; dd.textContent = 'This address does not load as an image.'; facts.appendChild(dt); facts.appendChild(dd); } });
  var t;
  input.addEventListener('input', function () {
    var v = input.value.trim();
    showImage(v);
    clearTimeout(t); t = setTimeout(function () { if (v !== infoFor) loadInfo(v); }, 400);
  });
  if (bClear) bClear.addEventListener('click', function () {
    input.value = ''; input.dispatchEvent(new Event('input', { bubbles: true }));
    if (window.RidhuA11y) RidhuA11y.announce('Featured image removed from the story. The file stays in the Media Library.');
    input.focus();
  });

  /* -------- requests -------- */
  function post(action, fields, signal) {
    var fd = new FormData();
    fd.append('_csrf', CSRF);
    Object.keys(fields).forEach(function (k) { fd.append(k, fields[k]); });
    return fetch('media-api.php?action=' + action, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF': CSRF }, signal: signal })
      .then(function (r) {
        return r.json().catch(function () { return { ok: false, message: r.status === 403 ? 'You do not have permission to upload media.' : 'The server answered HTTP ' + r.status + ' without details.' }; })
          .then(function (d) { d.http = r.status; return d; });
      });
  }
  function metaFields() {
    var o = {};
    Object.keys(meta).forEach(function (k) { var el = document.getElementById(meta[k]); if (el) o[k] = el.value; });
    return o;
  }

  /* -------- stage 1: preparing -------- */
  function start(f) {
    if (root.classList.contains('is-busy')) return;     // never two uploads at once
    job = { file: f, media: null };
    prog.hidden = false; busy(true); buttons(false, false, false);
    stage('prepare'); bar.max = 100; bar.removeAttribute('value');
    say('Preparing ' + f.name + ' (' + fmtBytes(f.size) + ')…');
    var ext = (f.name.split('.').pop() || '').toLowerCase();
    if (TYPES.indexOf(ext) < 0) return fail('prepare', 'This file type is not accepted (.' + ext + '). Choose a ' + TYPES.filter(function (x) { return x !== 'jpeg'; }).join(', ').toUpperCase() + ' image.');
    if (MAX && f.size > MAX) return fail('prepare', 'The file is ' + fmtBytes(f.size) + '; the limit is ' + MAXL + '. Make it smaller (for example export at 2560 px wide) and try again.');
    if (f.size === 0) return fail('prepare', 'The file is empty.');
    var url = URL.createObjectURL(f), probe = new Image();
    probe.onload = function () {
      URL.revokeObjectURL(url);
      job.w = probe.naturalWidth; job.h = probe.naturalHeight;
      if (!job.w || !job.h) return fail('prepare', 'The browser could not read the size of this image. The file may be damaged.');
      upload();
    };
    probe.onerror = function () {
      URL.revokeObjectURL(url);
      if (ext === 'avif') { upload(); return; }       // some browsers cannot show AVIF; the server decides
      fail('prepare', 'This file cannot be opened as an image. It may be damaged or not really a ' + ext.toUpperCase() + ' file.');
    };
    probe.src = url;
  }

  /* -------- stage 2 + 3: uploading (real progress) and processing on the server -------- */
  function upload() {
    stage('upload');
    bar.value = 0;
    buttons(true, false, false);
    var fd = new FormData();
    fd.append('_csrf', CSRF);
    fd.append('file', job.file, job.file.name);
    var hf = root.getAttribute('data-hint-from'), he = hf ? document.querySelector(hf) : null;
    if (he && he.value.trim()) fd.append('hint', he.value.trim());
    var a = document.getElementById(meta.alt); if (a && a.value.trim()) fd.append('alt', a.value.trim());
    var x = new XMLHttpRequest();
    job.xhr = x;
    x.open('POST', 'media-api.php?action=featured_upload');
    x.setRequestHeader('X-CSRF', CSRF);
    x.timeout = 600000;
    x.upload.onprogress = function (e) {
      if (!e.lengthComputable) { say('Uploading… ' + fmtBytes(e.loaded) + ' sent'); return; }
      var p = Math.floor(e.loaded / e.total * 100);
      bar.value = p;
      say('Uploading ' + p + '% · ' + fmtBytes(e.loaded) + ' of ' + fmtBytes(e.total));
    };
    x.upload.onload = function () {                     // every byte has been sent; the server is working now
      stage('process'); bar.removeAttribute('value');
      buttons(true, false, false);
      say('Processing on the server: checking the file type and integrity, storing it…');
    };
    x.onload = function () {
      job.xhr = null;
      var d = null;
      try { d = JSON.parse(x.responseText); } catch (e) { d = null; }
      if (!d) return fail('process', x.status === 413 ? 'The file is larger than the server accepts.' : (x.status === 403 ? 'You do not have permission to upload media.' : 'The server answered HTTP ' + x.status + ' without details. Try again.'));
      if (!d.ok) return fail('process', d.message || 'The upload was refused.');
      job.media = d;
      if (d.duplicate) { say(d.message); }
      if (d.needs_optimize) optimize(); else save();
    };
    x.onerror = function () { job.xhr = null; fail(job.stage === 'upload' ? 'upload' : 'process', 'The connection was interrupted' + (job.stage === 'upload' ? ' during the upload' : ' while the server was processing') + '. Check the network and press Retry.'); };
    x.ontimeout = function () { job.xhr = null; fail(job.stage, 'The upload took too long and was stopped. Press Retry.'); };
    x.onabort = function () {
      job.xhr = null;
      var wasProcessing = job.stage === 'process';
      fail(job.stage, wasProcessing ? 'Cancelled. The server had already received the file; if it finished storing it, it is in the Media Library but not used here.' : 'Upload cancelled. Nothing was stored.');
    };
    x.send(fd);
  }

  /* -------- stage 4: optimising -------- */
  function optimize() {
    stage('optimize'); bar.removeAttribute('value');
    buttons(true, false, false);
    say('Optimising: cropping to ' + (root.getAttribute('data-crop') || 'the story shape') + ', resizing, writing WebP, responsive sizes and format copies…');
    job.ctrl = window.AbortController ? new AbortController() : null;
    post('featured_process', { id: job.media.id, crop: root.getAttribute('data-crop') || '' }, job.ctrl && job.ctrl.signal).then(function (d) {
      job.ctrl = null;
      if (!d.ok) {
        // the stored upload stays usable: the field gets it, optimisation can be retried
        job.media = Object.assign(job.media, d);
        return fail('optimize', (d.message || 'Optimisation failed.') + ' Press Retry to try again, or keep the image as uploaded.');
      }
      job.media = d;
      save();
    }).catch(function (e) {
      job.ctrl = null;
      if (e && e.name === 'AbortError') return fail('optimize', 'Cancelled while optimising. The upload is in the Media Library (#' + job.media.id + ') but is not used here.');
      fail('optimize', 'The connection was interrupted while optimising. Press Retry.');
    });
  }

  /* -------- stage 5 + 6: saving the details and completing -------- */
  function save() {
    stage('save'); bar.removeAttribute('value');
    buttons(false, false, false);
    say('Saving the image details in the Media Library…');
    var fields = metaFields(); fields.id = job.media.id;
    post('featured_meta', fields).then(function (d) {
      if (!d.ok) return fail('save', d.message || 'The details could not be saved.');
      complete(d);
    }).catch(function () { fail('save', 'The connection was interrupted while saving the details. Press Retry.'); });
  }
  function complete(d) {
    stage('done'); bar.value = 100;
    input.value = d.url;
    infoFor = d.url;
    showImage(d.url); showFacts(d);
    input.dispatchEvent(new Event('input', { bubbles: true }));    // previews, SEO checks, unsaved-changes state
    infoFor = d.url;
    // the library already had text for this image: fill the story's empty fields from it
    Object.keys(meta).forEach(function (k) { var el = document.getElementById(meta[k]); if (el && !el.value.trim() && d[k]) el.value = d[k]; });
    var msg = (job.media && job.media.duplicate ? 'This image was already in the library; that copy is used. ' : '') +
      'Done: ' + d.width + ' × ' + d.height + ' px, ' + fmtBytes(d.bytes) + (d.savings > 0 ? ' (' + d.savings + '% smaller than the ' + fmtBytes(d.original_bytes) + ' upload)' : '') + '. Save the story to keep it.';
    say(msg, true);
    buttons(false, false, true);
    busy(false);
    job.stage = 'done';
  }

  /* -------- controls -------- */
  bCancel.addEventListener('click', function () {
    if (job && job.xhr) job.xhr.abort();
    else if (job && job.ctrl) job.ctrl.abort();
  });
  bRetry.addEventListener('click', function () {
    if (!job) return;
    busy(true); buttons(false, false, false);
    if (job.media && (job.stage === 'optimize')) optimize();
    else if (job.media && job.stage === 'save') save();
    else { var f = job.file; job = null; busy(false); start(f); }
  });
  bDismiss.addEventListener('click', function () { prog.hidden = true; job = null; busy(false); var ch = q('[data-fi-choose]'); if (ch) ch.focus(); });
  var choose = q('[data-fi-choose]');
  if (choose && file) choose.addEventListener('click', function () { file.click(); });
  if (file) file.addEventListener('change', function () { var f = file.files && file.files[0]; file.value = ''; if (f) start(f); });
  if (drop) {
    ['dragenter', 'dragover'].forEach(function (ev) { drop.addEventListener(ev, function (e) { if (root.classList.contains('is-busy')) return; e.preventDefault(); drop.classList.add('is-over'); }); });
    ['dragleave', 'dragend', 'drop'].forEach(function (ev) { drop.addEventListener(ev, function () { drop.classList.remove('is-over'); }); });
    drop.addEventListener('drop', function (e) {
      e.preventDefault();
      if (root.classList.contains('is-busy')) return;
      var fs = e.dataTransfer && e.dataTransfer.files;
      if (!fs || !fs.length) return;
      if (fs.length > 1) say('Only the first file is used for the featured image.');
      start(fs[0]);
    });
  }
  /* the story is not saved while an upload is still running (it would keep the old image address) */
  var form = root.closest('form');
  if (form) form.addEventListener('submit', function (e) {
    if (!root.classList.contains('is-busy')) return;
    e.preventDefault(); e.stopImmediatePropagation();
    say('Wait until the featured image upload has finished, or cancel it, then save the story.', true);
    prog.scrollIntoView({ block: 'center' });
  }, true);
  window.addEventListener('beforeunload', function (e) { if (root.classList.contains('is-busy')) { e.preventDefault(); e.returnValue = ''; } });

  /* page load: show the saved image and its details */
  var v0 = input.value.trim();
  showImage(v0);
  if (v0) loadInfo(v0);
})();
