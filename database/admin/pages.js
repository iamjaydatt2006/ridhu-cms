/* Ridhu CMS: the page editor (database/admin/pages.php). The form works without this file; this adds:
 *  - autosave: every change is sent (debounced) as this editor's private working copy (pages.php?action=autosave,
 *    page_autosaves). The page itself only changes when it is saved. The status says "Saving…", "Working copy saved"
 *    (with the time) or what went wrong; failed requests are retried with a growing pause and the work is also kept
 *    on this device (localStorage) until a save is confirmed;
 *  - one request at a time, the newest state wins (a sequence number; the server ignores older ones), and no
 *    autosave while the form is being saved (the save is the newer version);
 *  - a warning before leaving with changes that are neither saved nor autosaved;
 *  - restoring a working copy (from the server, or from this device after a failure);
 *  - the address made from the title for a new page, character counters, the featured image preview.
 */
(function () {
  'use strict';
  var form = document.getElementById('pgForm');
  if (!form) return;
  var ta = document.getElementById('pg-body'), st = document.getElementById('pgState');
  var pageId = +form.getAttribute('data-page-id') || 0, key = form.getAttribute('data-key') || '', version = +form.getAttribute('data-version') || 0;
  var CSRF = form.getAttribute('data-csrf') || '';
  var LS = 'ridhu-page:' + (pageId ? 'p' + pageId : 'n' + key);
  var SKIP = { _csrf: 1, op: 1, id: 1, base_version: 1, draft_key: 1 };

  function fields() {
    var o = {};
    new FormData(form).forEach(function (v, k) { if (!SKIP[k] && typeof v === 'string') o[k] = v; });
    o.body = ta && ta.ridhuGetHtml ? ta.ridhuGetHtml() : (ta ? ta.value : '');
    return o;
  }
  function fp(o) { return JSON.stringify(Object.keys(o).sort().map(function (k) { return [k, o[k]]; })); }
  function time(d) { return d.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' }); }
  function status(state, text) { if (!st) return; st.setAttribute('data-state', state); st.textContent = text; }

  var initial = st ? st.textContent : '';                              // "All changes saved" after a save, else "No changes"
  var baseline = null, confirmed = null, seq = 0, inflight = false, queued = false, timer = 0, failures = 0, submitting = false, blocked = false;

  function keepLocal() { try { localStorage.setItem(LS, JSON.stringify({ at: Date.now(), version: version, fields: fields() })); } catch (e) { /* storage full or off */ } }
  function dropLocal() { try { localStorage.removeItem(LS); } catch (e) { /* */ } }

  function changed() {
    if (baseline === null || submitting) return;
    var h = fp(fields());
    if (h === confirmed) { status('saved', confirmed === baseline ? initial : 'Working copy saved'); return; }
    status('dirty', 'Unsaved changes');
    keepLocal();
    if (blocked) return;
    clearTimeout(timer);
    timer = setTimeout(flush, 1500);
  }
  function flush() {
    if (submitting || blocked) return;
    if (inflight) { queued = true; return; }
    var f = fields(), h = fp(f);
    if (h === confirmed) return;
    inflight = true;
    var my = ++seq;
    status('saving', 'Saving…');
    fetch('pages.php?action=autosave', {
      method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF': CSRF, 'X-Requested-With': 'fetch' },
      body: JSON.stringify({ page_id: pageId, key: key, base_version: version, seq: my, fields: f })
    }).then(function (r) {
      return r.json().then(function (d) { return { code: r.status, d: d }; }, function () { return { code: r.status, d: null }; });
    }).then(function (res) {
      inflight = false;
      var d = res.d;
      if (d && d.status === 'saved') {
        confirmed = h; failures = 0;
        if (fp(fields()) === h) { status('saved', 'Working copy saved · ' + time(new Date()) + ' · not on the site until you ' + (pageId ? 'save' : 'save the page')); dropLocal(); keepLocal(); }
        else { status('dirty', 'Unsaved changes'); timer = setTimeout(flush, 800); }
      } else if (d && d.status === 'stale') {
        /* a newer request of this editor was stored first */
      } else if (res.code === 419) {
        blocked = true; status('error', 'Your session has expired: sign in again in another tab. Your changes are kept on this device.');
      } else if (res.code === 413 || res.code === 410) {
        blocked = true; status('error', (d && d.error) || 'The working copy could not be saved.');
      } else { retry(); }
      if (queued && !blocked) { queued = false; flush(); }
    }, function () { inflight = false; retry(); });
  }
  function retry() {
    failures++;
    var off = navigator.onLine === false;
    status(off ? 'offline' : 'error', off ? 'Offline: your changes are kept on this device and saved when the connection returns.' : 'The working copy could not be saved: retrying… (your changes are kept on this device)');
    clearTimeout(timer);
    timer = setTimeout(flush, Math.min(30000, 2000 * Math.pow(2, failures - 1)));
  }
  window.addEventListener('online', function () { if (!blocked) { failures = 0; flush(); } });

  form.addEventListener('input', changed);
  form.addEventListener('change', changed);
  if (ta) ta.addEventListener('richtext-change', changed);
  form.addEventListener('submit', function (e) {
    var sub = e.submitter;
    if (sub && sub.getAttribute('formtarget') === '_blank') return;   // Preview: this page stays open and keeps autosaving
    if (e.defaultPrevented) return;                                     // a confirmation dialog is open
    submitting = true; clearTimeout(timer); keepLocal();
    status('saving', 'Saving the page…');
    form.querySelectorAll('.pg-buttons [type=submit]').forEach(function (b) { if (b.getAttribute('formtarget') !== '_blank') setTimeout(function () { b.disabled = true; }, 0); });
  });
  // the browser's back-forward cache brings the page back as it was: the form can be used again
  window.addEventListener('pageshow', function (e) { if (e.persisted) { submitting = false; form.querySelectorAll('.pg-buttons [type=submit]').forEach(function (b) { b.disabled = false; }); } });
  window.addEventListener('beforeunload', function (e) {
    if (submitting || baseline === null) return;
    var h = fp(fields());
    if (h !== baseline && h !== confirmed) { keepLocal(); e.preventDefault(); e.returnValue = ''; }
  });

  /* put a set of saved fields back into the form */
  function apply(f) {
    Object.keys(f).forEach(function (k) {
      if (k === 'body' || k === 'body_mode') return;
      var el = form.elements[k];
      if (el && typeof el.value === 'string' && el.type !== 'hidden') el.value = f[k];
      else if (el && k === 'status') el.value = f[k];
    });
    if (typeof f.body === 'string' && ta && ta.ridhuSetHtml) ta.ridhuSetHtml(f.body);
    form.querySelectorAll('[data-count]').forEach(count);
    preview();
    changed();
  }
  function restoreBanner(text, f, onDiscard) {
    var box = document.createElement('div');
    box.className = 'alert alert-warning pg-restore'; box.setAttribute('role', 'alert');
    box.innerHTML = '<p><strong></strong></p><div class="pg-restore-act"><button type="button" class="btn"><i class="fa-solid fa-rotate-left" aria-hidden="true"></i>Restore changes</button><button type="button" class="btn ghost">Discard</button></div>';
    box.querySelector('strong').textContent = text;
    box.querySelector('.btn:not(.ghost)').addEventListener('click', function () { apply(f); box.remove(); });
    box.querySelector('.btn.ghost').addEventListener('click', function () { if (onDiscard) onDiscard(); box.remove(); });
    form.parentNode.insertBefore(box, form);
  }

  /* address made from the title (new pages, until the address is typed) */
  var title = document.getElementById('pg-title'), slug = document.getElementById('pg-slug');
  function slugify(s) {
    return String(s || '').normalize('NFKD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/&/g, ' and ').replace(/[^a-z0-9\u0900-\u097f]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 150);
  }
  if (title && slug && !slug.readOnly) {
    title.addEventListener('input', function () { if (slug.getAttribute('data-auto') === '1') slug.value = slugify(title.value).replace(/[\u0900-\u097f]/g, ''); });
    slug.addEventListener('input', function () { slug.setAttribute('data-auto', slug.value === '' ? '1' : '0'); });
    slug.addEventListener('change', function () { slug.value = slugify(slug.value).replace(/[\u0900-\u097f]/g, ''); });
  }

  /* counters */
  function count(c) {
    var el = document.getElementById(c.getAttribute('data-count')), n = el ? el.value.length : 0, max = +c.getAttribute('data-max');
    c.textContent = n + ' / ' + max; c.classList.toggle('over', n > max);
  }
  form.querySelectorAll('[data-count]').forEach(function (c) {
    var el = document.getElementById(c.getAttribute('data-count'));
    if (el) el.addEventListener('input', function () { count(c); });
    count(c);
  });

  /* featured image preview */
  var img = document.getElementById('pg-image'), prev = document.getElementById('pgImgPrev'), clear = document.getElementById('pgImgClear');
  /* an address from a field or an attribute, made safe to hand to an element: http(s) only (never javascript: or data:), resolved,
     and percent-encoded once; '' when it is not a web address */
  function safeWebUrl(value) {
    var u, text = String(value == null ? '' : value).trim();
    if (!text) return '';
    try { u = new URL(text, location.href); } catch (e) { return ''; }
    if (u.protocol !== 'https:' && u.protocol !== 'http:') return '';
    return encodeURI(u.href).replace(/%25([0-9A-F]{2})/gi, '%$1');
  }
  function preview() {
    if (!img || !prev) return;
    var u = img.value.trim(), ok = /^(https?:\/\/|\/(?!\/))[^\s"'<>]+$/i.test(u), safe = ok ? safeWebUrl(u) : '';
    prev.textContent = '';
    if (safe) { var im = document.createElement('img'); im.src = safe; im.alt = ''; prev.appendChild(im); } else { var sp = document.createElement('span'); sp.textContent = u ? 'The address must start with https:// or /' : 'No image'; prev.appendChild(sp); }
    if (clear) clear.hidden = u === '';
  }
  if (img) { img.addEventListener('input', preview); img.addEventListener('change', preview); }
  if (clear) clear.addEventListener('click', function () { img.value = ''; img.dispatchEvent(new Event('change', { bubbles: true })); preview(); img.focus(); });

  /* a failed save: the first problem gets the focus */
  var errs = document.getElementById('pgErrors');
  if (errs) { var bad = form.querySelector('[aria-invalid="true"]'); (bad || errs).focus(); }

  function start() {
    baseline = confirmed = fp(fields());
    if (form.getAttribute('data-saved') === '1') dropLocal();           // the save was confirmed: this device's copy is done
    var srv = document.getElementById('pgAutosaved');
    var restoreBtn = document.getElementById('pgRestoreBtn');
    if (srv && restoreBtn) {
      restoreBtn.addEventListener('click', function () {
        var f = {}; try { f = JSON.parse(srv.textContent); } catch (e) { /* */ }
        apply(f);
        document.getElementById('pgRestore').remove();
      });
      return;
    }
    // no copy on the server, but one on this device (the connection failed while writing)
    var local = null; try { local = JSON.parse(localStorage.getItem(LS) || 'null'); } catch (e) { local = null; }
    if (local && local.fields && fp(local.fields) !== baseline) {
      restoreBanner('Unsaved changes from ' + new Date(local.at).toLocaleString() + ' were kept on this device.', local.fields, dropLocal);
    } else if (local) { dropLocal(); }
  }
  if (!ta || ta.ridhuReady) setTimeout(start, 0);
  else { var started = false; ta.addEventListener('richtext-ready', function () { if (!started) { started = true; setTimeout(start, 0); } }); setTimeout(function () { if (!started) { started = true; start(); } }, 6000); }
})();
