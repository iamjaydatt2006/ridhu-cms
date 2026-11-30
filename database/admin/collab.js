/* Ridhu CMS: newsroom collaboration in the article editor (src/Collab, collab-api.php).
   - author picker: search, add, roles, primary author, drag-and-drop and keyboard ordering
   - working copy: debounced autosave to the server (private) + a copy on this device; recovery on return
   - save status, presence (who has the story open: editing / reviewing / viewing), "updated by" notices
   - internal comments, replies, paragraph comments, suggested edits, @mentions
   Saving the story itself stays a normal form submit; the server checks the version and merges (see Save.php). */
(function () {
  'use strict';
  var RC = window.RC || null;
  var form = document.getElementById('articleForm');
  if (!RC || !form) return;

  var $ = function (s, c) { return (c || document).querySelector(s); };
  var $$ = function (s, c) { return Array.prototype.slice.call((c || document).querySelectorAll(s)); };
  var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); };
  var tab = (Math.random().toString(36).slice(2) + Math.random().toString(36).slice(2)).slice(0, 12);   // this tab (request order, presence)

  function api(action, data, method) {
    var get = method === 'GET';
    var url = RC.api + '?action=' + encodeURIComponent(action);
    if (get && data) Object.keys(data).forEach(function (k) { url += '&' + encodeURIComponent(k) + '=' + encodeURIComponent(data[k]); });
    return fetch(url, {
      method: get ? 'GET' : 'POST', credentials: 'same-origin',
      headers: get ? {} : { 'Content-Type': 'application/json', 'X-CSRF': RC.csrf },
      body: get ? undefined : JSON.stringify(Object.assign({ action: action }, data || {}))
    }).then(function (r) {
      // a page instead of JSON (the sign-in page after a session expired): _html
      return r.json().catch(function () { return { ok: false, _html: true, error: 'The server answered ' + r.status + '.' }; }).then(function (d) { d._status = r.status; if (r.redirected) d._html = true; return d; });
    });
  }
  function timeOf(iso) { var d = iso ? new Date(iso) : new Date(); return d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }); }
  function ago(sec) { return sec < 15 ? 'now' : sec < 60 ? sec + ' s ago' : Math.round(sec / 60) + ' min ago'; }
  function initial(n) { return (String(n || '?').trim().charAt(0) || '?').toUpperCase(); }
  function avatar(name, src, cls) {
    return src ? '<img class="' + cls + '" src="' + esc(src) + '" alt="" width="28" height="28" loading="lazy">'
               : '<span class="' + cls + '" aria-hidden="true">' + esc(initial(name)) + '</span>';
  }

  /* ------------------------------------------------------------------ form state */
  var ta = form.querySelector('[name="content"]');
  function contentHtml() { return ta && ta.ridhuGetHtml ? ta.ridhuGetHtml() : (ta ? ta.value : ''); }   // the editor's current HTML (either mode), not the textarea
  var CONTROL = ['_csrf', 'wf_action', 'draft_key'];
  function fields() {
    var out = {};
    new FormData(form).forEach(function (v, k) {
      if (typeof v !== 'string' || CONTROL.indexOf(k) !== -1) return;
      if (/\[\]$/.test(k)) { (out[k] = out[k] || []).push(v); return; }
      out[k] = v;
    });
    out.content = contentHtml();
    return out;
  }
  function fingerprint(f) {
    var c = Object.assign({}, f); delete c.base_version; delete c.resolved_rev; delete c.orig_push; delete c.orig_live; delete c.confirm_duplicate;
    return JSON.stringify(Object.keys(c).sort().map(function (k) { return [k, c[k]]; }));
  }
  /* cyrb53: a fast 53-bit hash of the form state; the server echoes it back, which is how a save is confirmed */
  function hashOf(str) {
    var h1 = 0xdeadbeef, h2 = 0x41c6ce57;
    for (var i = 0, ch; i < str.length; i++) { ch = str.charCodeAt(i); h1 = Math.imul(h1 ^ ch, 2654435761); h2 = Math.imul(h2 ^ ch, 1597334677); }
    h1 = Math.imul(h1 ^ (h1 >>> 16), 2246822507) ^ Math.imul(h2 ^ (h2 >>> 13), 3266489909);
    h2 = Math.imul(h2 ^ (h2 >>> 16), 2246822507) ^ Math.imul(h1 ^ (h1 >>> 13), 3266489909);
    return (4294967296 * (2097151 & h2) + (h1 >>> 0)).toString(16);
  }
  var baseline = null, dirty = !!RC.unsaved, submitting = false;
  function setBaseline() { baseline = fingerprint(fields()); }
  /** the form differs from the story as it was loaded (presence "editing", merge notices) */
  function checkDirty() {
    if (baseline === null) return dirty;
    var d = RC.unsaved || fingerprint(fields()) !== baseline;
    if (d !== dirty) { dirty = d; beatSoon(); }
    return dirty;
  }

  /* ------------------------------------------------------------------ save status */
  var saveEl = $('#cbSave'), saveTx = saveEl ? $('.cb-save-t', saveEl) : null, retryBtn = $('#cbRetry');
  var STATES = { saved: 'fa-circle-check', recovered: 'fa-circle-check', dirty: 'fa-pen', saving: 'fa-rotate', offline: 'fa-cloud-arrow-down', error: 'fa-triangle-exclamation', conflict: 'fa-code-branch', readonly: 'fa-lock', new: 'fa-circle-check' };
  function status(state, text, retry) {
    if (!saveEl) return;
    saveEl.setAttribute('data-state', state);
    var i = $('i', saveEl); if (i) i.className = 'fa-solid ' + (STATES[state] || 'fa-circle');
    saveTx.textContent = text;
    if (retryBtn) retryBtn.hidden = !retry;
  }

  /* ------------------------------------------------------------------ this device's copy (IndexedDB, else localStorage) */
  var Local = (function () {
    var LSP = 'rc-work2-', dbp = null;
    function db() {
      if (!dbp) dbp = new Promise(function (res, rej) {
        if (!window.indexedDB) { rej(new Error('no IndexedDB')); return; }
        var r = indexedDB.open('ridhu-editor', 1);
        r.onupgradeneeded = function () { r.result.createObjectStore('work', { keyPath: 'k' }); };
        r.onsuccess = function () { res(r.result); };
        r.onerror = function () { rej(r.error); };
        r.onblocked = function () { rej(new Error('blocked')); };
      });
      return dbp;
    }
    function run(mode, fn) {
      return db().then(function (d) {
        return new Promise(function (res, rej) {
          var t = d.transaction('work', mode), req = fn(t.objectStore('work'));
          t.oncomplete = function () { res(req ? req.result : undefined); };
          t.onerror = t.onabort = function () { rej(t.error); };
        });
      });
    }
    function lsGet(k) { try { return JSON.parse(localStorage.getItem(LSP + k) || 'null'); } catch (e) { return null; } }
    function lsPut(e) { try { localStorage.setItem(LSP + e.k, JSON.stringify(e)); return true; } catch (x) { return false; } }
    function lsDel(k) { try { localStorage.removeItem(LSP + k); } catch (e) {} }
    function lsAll() { var out = []; try { for (var i = 0; i < localStorage.length; i++) { var n = localStorage.key(i); if (n && n.indexOf(LSP) === 0) { var v = lsGet(n.slice(LSP.length)); if (v) out.push(v); } } } catch (e) {} return out; }
    return {
      put: function (e) { return run('readwrite', function (s) { return s.put(e); }).then(function () { lsDel(e.k); }).catch(function () { lsPut(e); }); },
      get: function (k) { return run('readonly', function (s) { return s.get(k); }).then(function (v) { return v || lsGet(k); }).catch(function () { return lsGet(k); }); },
      del: function (k) { lsDel(k); return run('readwrite', function (s) { return s.delete(k); }).catch(function () {}); },
      all: function () { return run('readonly', function (s) { return s.getAll(); }).then(function (v) { return (v || []).concat(lsAll()); }).catch(function () { return lsAll(); }); }
    };
  })();
  /* A new story's copy is keyed by this tab until the server issues its draft key (sessionStorage: survives a reload). */
  var newTab = (function () { try { var t = sessionStorage.getItem('rc-new-tab'); if (!t) { t = tab; sessionStorage.setItem('rc-new-tab', t); } return t; } catch (e) { return tab; } })();
  var S = {
    key: RC.draftKey || (RC.draft && RC.draft.key) || null,   // a new story's draft key (confirmed by the server)
    issued: RC.newKey || null,                                // the key this page was given, used until the server confirms one
    rev: RC.draft ? +RC.draft.rev : 0,                        // the server copy this tab builds on
    confirmed: null, confirmedAt: '',                         // hash of the state the server confirmed, and when
    seq: 0, inflight: null, queued: null, failures: 0, lastSent: 0,
    blocked: null,                                            // conflict | forbidden | session | too_large
    force: false, replace: !!RC.draft,                        // replace: the server copy was not taken over; keep it as a checkpoint
    recovered: false
  };
  function localKey() { return RC.me.id + ':' + (RC.id ? 'a' + RC.id : (S.key ? 'd' + S.key : 'n' + newTab)); }
  var localT = null;
  function keepLocal(now) {
    clearTimeout(localT);
    var write = function () {
      var f = fields(), h = hashOf(fingerprint(f));
      if (h === S.confirmed) { Local.del(localKey()); return; }   // nothing the server does not have
      Local.put({ k: localKey(), user: RC.me.id, article: RC.id || 0, key: S.key, fields: f, hash: h, rev: S.rev,
        base: +(($('#f-base-version') || {}).value || RC.version || 0), at: Date.now(), title: String(f.title || '') });
    };
    if (now) write(); else localT = setTimeout(write, 400);
  }

  /* ------------------------------------------------------------------ autosave (the person's private working copy) */
  var timer = null, firstChange = 0, retryTimer = null;
  function currentHash() { return hashOf(fingerprint(fields())); }
  function unsynced() { return RC.canEdit !== false && (currentHash() !== S.confirmed || !!S.inflight); }
  function savedText() {
    var t = S.confirmedAt ? ' · ' + timeOf(S.confirmedAt) : '';
    return (S.recovered ? 'Recovered unsaved changes' + (t ? ' · saved' + t : '') : 'All changes saved' + t)
      + (RC.published && checkDirty() ? ' · not on the site until you press Update' : '');
  }
  function onChange(kind) {
    if (RC.canEdit === false || baseline === null) return;           // widgets setting themselves up before start() are not edits
    keepLocal();
    if (S.blocked) return;
    if (currentHash() === S.confirmed && !S.inflight) { status(S.recovered ? 'recovered' : 'saved', savedText()); return; }
    status('dirty', 'Unsaved changes');
    var now = Date.now();
    if (!firstChange) firstChange = now;
    // text: 1.5 s after the last keystroke, but never more than 10 s of typing without a save; choices: at once
    schedule(now - firstChange > 10000 ? 0 : (kind === 'text' ? 1500 : 300));
  }
  function schedule(ms, source) { clearTimeout(timer); timer = setTimeout(function () { flush(source || 'auto'); }, ms); }
  function draftParam() { return RC.id ? '' : (S.key || S.issued || ''); }
  function setKey(k) {
    if (!k || RC.id) return;
    S.issued = null;
    if (!new RegExp('[?&]draft=' + k + '(&|$)').test(location.search)) {          // a reload continues this story
      try { history.replaceState(history.state, '', 'article-edit.php?draft=' + k + location.hash); } catch (e) {}
    }
    if (S.key === k) return;
    var old = localKey();
    S.key = k;
    var hid = $('#f-draft-key'); if (hid) hid.value = k;
    Local.get(old).then(function (e) { if (e) { e.k = localKey(); e.key = k; Local.put(e); Local.del(old); } });
  }
  /* the new story's autosaved copy was saved or discarded elsewhere: stop autosaving here, keep the page as it is */
  function gone() {
    if (submitting) return;                           // the form is saving this story right now
    S.blocked = 'gone';
    keepLocal(true);
    status('error', 'Autosave stopped: this story\'s autosaved copy was saved or discarded in another tab. This page is kept on this device. Press Save draft to keep it, or Retry now to start a new autosaved copy.', true);
  }
  function payload(source) {
    var f = fields();
    return { f: f, h: hashOf(fingerprint(f)), body: { id: RC.id || 0, draft: draftParam(), base_version: +(($('#f-base-version') || {}).value || RC.version || 0), fields: f,
      client: { id: tab, seq: ++S.seq, rev: S.rev, hash: '', source: source, force: S.force, replace: S.replace } } };
  }
  function flush(source) {
    clearTimeout(timer); timer = null;
    if (submitting || RC.canEdit === false || S.blocked) return;
    var h = currentHash();
    if (h === S.confirmed) { firstChange = 0; return; }
    if (S.inflight) { S.queued = source || 'auto'; return; }        // one request at a time: the next one carries the latest state
    var gap = Date.now() - S.lastSent;
    if (gap < 1100 && source !== 'leave') { schedule(1100 - gap, source); return; }   // the server stores at most one copy a second
    var p = payload(source || 'auto');
    p.body.client.hash = p.h;
    var seq = p.body.client.seq;
    S.inflight = { seq: seq, hash: p.h }; S.lastSent = Date.now();
    firstChange = 0;
    status('saving', 'Saving…');
    api('autosave', p.body).then(function (d) { answer(d, seq, p.h); }, function () { answer(null, seq, p.h); });
  }
  function answer(d, seq, sentHash) {
    S.inflight = null;
    var code = d ? d._status : 0;
    if (d && d.status === 'saved' && d.seq === seq && d.client_hash === sentHash) {
      S.rev = +d.rev || S.rev; S.confirmed = sentHash; S.confirmedAt = d.saved_at || new Date().toISOString();
      S.failures = 0; S.force = false; S.replace = false;
      if (d.draft_key) setKey(d.draft_key);
      clearTimeout(retryTimer);
      if (currentHash() === S.confirmed) { status(S.recovered ? 'recovered' : 'saved', savedText()); Local.del(localKey()); }
      else { status('dirty', 'Unsaved changes'); schedule(300); }
    } else if (d && d.status === 'stale') {
      /* a newer request of this tab was stored first: nothing to do */
    } else if (code === 409 && d && d.status === 'conflict') {
      S.blocked = 'conflict';
      status('conflict', 'Not saved: this working copy was changed in another tab or device', false);
      offerConflict(d.server || {});
    } else if (code === 429) {
      schedule(((d && d.retry_after) || 1) * 1000 + 250, 'retry');
    } else if (code === 410 && d && d.status === 'gone') {
      gone();
    } else if (code === 403) {
      S.blocked = 'forbidden';
      status('readonly', (d && d.error) || 'You cannot change this story. Your changes are kept on this device.');
    } else if (code === 413) {
      S.blocked = 'too_large';
      status('error', (d && d.error) || 'Too large to autosave: press Save to keep your work.');
    } else if (code === 419 || (d && d._html)) {
      S.blocked = 'session';
      status('error', 'Your session has expired. Sign in again (for example in another tab); your changes are stored on this device and sync when you come back here.', true);
      retryLater(refreshToken);
    } else {
      var off = navigator.onLine === false || !d;
      status(off && navigator.onLine === false ? 'offline' : 'error', off && navigator.onLine === false
        ? 'You are offline. Changes are stored locally and will sync when connection returns.'
        : 'Unable to save changes. Retrying...', true);
      retryLater(function () { flush('retry'); });
    }
    if (S.queued && !S.blocked) { var q = S.queued; S.queued = null; flush(q); }
  }
  function retryLater(fn) {
    S.failures++;
    clearTimeout(retryTimer);
    retryTimer = setTimeout(fn, Math.min(60000, 2000 * Math.pow(2, S.failures - 1)));   // 2, 4, 8 … 60 s
  }
  function refreshToken() {
    fetch(RC.api + '?action=token', { credentials: 'same-origin', redirect: 'manual' }).then(function (r) {
      if (r.type === 'opaqueredirect' || !r.ok) throw new Error('signed out');
      return r.json();
    }).then(function (d) {
      if (!d || !d.ok || !d.csrf) throw new Error('no token');
      RC.csrf = d.csrf; S.blocked = null; S.failures = 0; flush('retry');
    }).catch(function () { retryLater(refreshToken); });
  }
  if (retryBtn) retryBtn.addEventListener('click', function () {
    S.failures = 0; clearTimeout(retryTimer);
    if (S.blocked === 'gone') {                       // chosen on purpose: this page becomes a new autosaved copy
      var old = localKey();
      S.key = null; S.issued = null; S.rev = 0; S.confirmed = null; S.replace = false; S.blocked = null;
      var hid = $('#f-draft-key'); if (hid) hid.value = '';
      try { history.replaceState(history.state, '', 'article-edit.php' + location.hash); } catch (e) {}
      Local.del(old); keepLocal(true);
      flush('manual'); return;
    }
    if (S.blocked === 'session') refreshToken(); else { if (S.blocked !== 'conflict') S.blocked = null; flush('retry'); }
  });
  form.addEventListener('input', function (e) { onChange(e.target && /^(TEXTAREA|INPUT)$/.test(e.target.tagName) && !/checkbox|radio|hidden/.test(e.target.type) ? 'text' : 'choice'); });
  form.addEventListener('change', function () { onChange('choice'); });
  document.addEventListener('richtext-change', function () { onChange('text'); });
  document.addEventListener('richtext-blur', function () { if (timer) flush('blur'); });
  form.addEventListener('focusout', function () { if (timer) setTimeout(function () { if (timer) flush('blur'); }, 0); });
  // moving to another section of the editor saves what is pending
  var lastSec = null;
  form.addEventListener('focusin', function (e) { var sec = e.target.closest && e.target.closest('.ae-sec'); if (sec && lastSec && sec !== lastSec && timer) flush('section'); if (sec) lastSec = sec; });
  $$('.ae-jump a').forEach(function (a) { a.addEventListener('click', function () { if (timer) flush('section'); }); });
  window.addEventListener('online', function () { if (S.blocked !== 'conflict' && S.blocked !== 'forbidden' && S.blocked !== 'gone') { if (S.blocked === 'session') { refreshToken(); return; } S.blocked = null; S.failures = 0; flush('retry'); } });
  window.addEventListener('offline', function () { if (unsynced()) status('offline', 'You are offline. Changes are stored locally and will sync when connection returns.', true); });
  // every 10 s: anything the server has not confirmed is sent again
  setInterval(function () { if (!submitting && RC.canEdit !== false && !S.blocked && !S.inflight && baseline !== null && currentHash() !== S.confirmed) flush('retry'); }, 10000);
  /* leaving or hiding the page: keep the copy on this device now, and send it (keepalive survives the page) */
  function leaveSave() {
    if (submitting || RC.canEdit === false || baseline === null) return;
    keepLocal(true);
    if (S.blocked || currentHash() === S.confirmed) return;
    var p = payload('leave'); p.body.client.hash = p.h;
    var body = JSON.stringify(Object.assign({ action: 'autosave' }, p.body));
    if (body.length < 60000) {
      try {
        // the page may live on (a hidden tab): learn the key and revision, so the next autosave updates this copy
        fetch(RC.api + '?action=autosave', { method: 'POST', keepalive: true, credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF': RC.csrf }, body: body })
          .then(function (r) { return r.json().then(function (d) { d._status = r.status; return d; }); })
          .then(function (d) {
            if (d && d.status === 'saved' && d.client_hash === p.h) {
              S.rev = Math.max(S.rev, +d.rev || 0);
              if (d.draft_key) setKey(d.draft_key);
              if (!S.inflight && currentHash() === p.h) { S.confirmed = p.h; S.confirmedAt = d.saved_at || ''; status(S.recovered ? 'recovered' : 'saved', savedText()); Local.del(localKey()); }
            } else if (d && d._status === 410 && d.status === 'gone' && !submitting) {
              gone();
            }
          }).catch(function () {});
      } catch (e) {}
    }
  }
  document.addEventListener('visibilitychange', function () { if (document.hidden) leaveSave(); });
  window.addEventListener('pagehide', leaveSave);
  form.addEventListener('submit', function (e) {
    var sub = e.submitter;
    if (sub && (sub.formTarget === '_blank' || sub.getAttribute('formtarget') === '_blank')) { flush('manual'); return; }   // Preview opens a new tab: this page stays and keeps autosaving
    submitting = true;
    keepLocal(true);
    try { sessionStorage.setItem('rc-submitted', localKey()); sessionStorage.removeItem('rc-new-tab'); } catch (e) {}
  });
  window.addEventListener('beforeunload', function (e) {
    // only when something is not confirmed by the server; autosave, not this prompt, is what keeps the work
    if (submitting || baseline === null || !unsynced()) return;
    keepLocal(true);
    e.preventDefault(); e.returnValue = '';
  });

  /* ------------------------------------------------------------------ putting a copy back into the form */
  var KEEP = ['base_version', 'resolved_rev', 'orig_push', 'orig_live', 'authors[]', 'primary_author', 'content', '_csrf', 'draft_key'];
  function ensureRows(f) {
    // key takeaways: as many rows as the copy has
    var tl = $('[data-kit-take]'), add = $('[data-take="add"]'), want = (f['ax_take[]'] || []).length;
    if (tl && add) { var guard = 0; while ($$('.kit-take-i', tl).length < want && !add.disabled && guard++ < 10) add.click(); }
    // corrections & updates: the rows of the copy, by their own index; rows the copy no longer has are removed
    var cl = $('[data-cor-list]'), tpl = $('[data-cor-tpl]');
    if (cl && tpl) {
      var idx = {}; Object.keys(f).forEach(function (k) { var m = k.match(/^ax_cor\[([A-Za-z0-9_]+)\]\[/); if (m) idx[m[1]] = true; });
      $$('[data-cor-row]', cl).forEach(function (row) { var n = $('input[name^="ax_cor["]', row), m = n && n.name.match(/^ax_cor\[([A-Za-z0-9_]+)\]/); if (m && !idx[m[1]]) row.remove(); else if (m) delete idx[m[1]]; });
      Object.keys(idx).forEach(function (i) { var w = document.createElement('div'); w.innerHTML = tpl.innerHTML.replace(/__I__/g, i); if (w.firstElementChild) cl.appendChild(w.firstElementChild); });
    }
  }
  function applyFields(f, base) {
    ensureRows(f);
    var missing = [], seen = {};
    $$('input[name], select[name], textarea[name]', form).forEach(function (el) { if (el.type !== 'file') (seen[el.name] = seen[el.name] || []).push(el); });
    Object.keys(f).forEach(function (n) { if (!seen[n] && KEEP.indexOf(n) === -1) missing.push(n); });
    Object.keys(seen).forEach(function (name) {
      if (KEEP.indexOf(name) !== -1) return;
      var els = seen[name], val = f[name], has = Object.prototype.hasOwnProperty.call(f, name), list = Array.isArray(val) ? val : (has ? [val] : []), at = 0;
      els.forEach(function (el) {
        if (el.type === 'checkbox' || el.type === 'radio') {
          el.checked = list.indexOf(el.value) !== -1;                   // not in the copy = not ticked
        } else if (el.tagName === 'SELECT' && el.multiple) {
          $$('option', el).forEach(function (o) { o.selected = list.indexOf(o.value) !== -1; });
        } else if (has) {
          el.value = list[at] !== undefined ? list[at] : ''; at++;       // repeated names (takeaways, hidden lists) in order
        } else {
          return;                                                       // a field the copy does not know keeps its value
        }
        el.dispatchEvent(new Event('input', { bubbles: true }));
        el.dispatchEvent(new Event('change', { bubbles: true }));
      });
    });
    if (f['authors[]'] && Picker.set) Picker.set(f['authors[]'], f.primary_author);
    if (typeof f.content === 'string' && ta) { if (ta.ridhuSetHtml) ta.ridhuSetHtml(f.content); else ta.value = f.content; }
    var bv = $('#f-base-version'); if (bv && base) bv.value = base;      // a later Save merges with anything newer
    form.dispatchEvent(new CustomEvent('ridhu-restored', { bubbles: true }));   // widgets redraw (chips, pickers, previews)
    RC.unsaved = true; dirty = true;
    return missing;
  }

  /* ------------------------------------------------------------------ recovery */
  var box = $('#cbRecover');
  function fmt(t) { return new Date(t).toLocaleString([], { dateStyle: 'medium', timeStyle: 'short' }); }
  function restore(src, msg) {
    var miss = applyFields(src.fields, src.base);
    if (src.where === 'server') { S.replace = false; S.rev = Math.max(S.rev, +src.rev || 0); }
    S.recovered = true;
    if (box) box.hidden = true;
    notice(esc(msg) + (miss.length ? ' Some fields could not be put back automatically (' + esc(miss.slice(0, 6).join(', ')) + (miss.length > 6 ? '…' : '') + '); add them again by hand.' : ''), miss.length ? 'warning' : 'info', !!miss.length);
    setTimeout(function () { flush('recover'); }, 50);
  }
  function offer(main, alt) {
    if (!box) return;
    var stale = main.base && RC.id && main.base < RC.version;
    $('.cb-recover-h', box).textContent = main.where === 'checkpoint' ? 'Load this checkpoint?' : 'Unsaved changes found.';
    $('.cb-recover-t', box).textContent = (main.where === 'device' ? 'Kept on this device, from ' : main.where === 'checkpoint' ? 'Autosaved ' : 'Autosaved on the server, from ') + fmt(main.at) + '.'
      + (stale ? ' The story was saved since (version ' + main.base + ' → ' + RC.version + '); when you save, both are merged and anything you both changed is shown to you to decide.' : '');
    var altBtn = $('[data-recover="alt"]', box);
    altBtn.hidden = !alt;
    if (alt) altBtn.textContent = 'Use the ' + (alt.where === 'device' ? 'copy on this device' : 'server copy') + ' from ' + fmt(alt.at) + ' instead';
    box.hidden = false;
    box.onclick = function (e) {
      var b = e.target.closest('[data-recover]'); if (!b) return;
      var act = b.getAttribute('data-recover');
      if (act === 'restore' || act === 'alt') {
        var src = act === 'alt' ? alt : main;
        if (src.where !== 'server' && src.olderThanServer) { S.force = true; }   // chosen on purpose: the server copy is kept as a checkpoint
        restore(src, 'Recovered unsaved changes from ' + fmt(src.at) + (src.where === 'device' ? ' (this device)' : '') + '. They are being saved now.');
      } else {
        box.hidden = true;
        Local.del(localKey());
        if (main.where !== 'checkpoint') api('draft_discard', { id: RC.id || 0, draft: draftParam() }).then(function () {
          S.replace = false; S.rev = 0;
          if (!RC.id && S.key) {                                          // that key is closed now: this page starts a new copy
            S.key = null; S.issued = null; S.confirmed = null;
            var hid = $('#f-draft-key'); if (hid) hid.value = '';
            try { history.replaceState(history.state, '', 'article-edit.php' + location.hash); } catch (e) {}
          }
        });
        notice('Discarded. The last state stays in the story history for a while, should you need it.', 'info');
      }
    };
  }
  function offerConflict(server) {
    if (!box) return;
    $('.cb-recover-h', box).textContent = 'This working copy changed elsewhere.';
    $('.cb-recover-t', box).textContent = 'It was saved from another tab or device at ' + (server.at ? fmt(server.at) : 'a moment ago') + '. Nothing was overwritten, and your changes here are kept on this device.';
    var r = $('[data-recover="restore"]', box), alt = $('[data-recover="alt"]', box), dis = $('[data-recover="discard"]', box);
    r.innerHTML = '<i class="fa-solid fa-check" aria-hidden="true"></i>Keep this tab\'s version';
    alt.hidden = false; alt.textContent = 'Load the other version';
    dis.hidden = true;
    box.hidden = false;
    box.onclick = function (e) {
      var b = e.target.closest('[data-recover]'); if (!b) return;
      box.hidden = true; dis.hidden = false;
      r.innerHTML = '<i class="fa-solid fa-rotate-left" aria-hidden="true"></i>Restore them';
      if (b.getAttribute('data-recover') === 'restore') { S.blocked = null; S.force = true; flush('manual'); return; }   // the other version is kept as a checkpoint
      api('draft', { id: RC.id || 0, draft: draftParam() }, 'GET').then(function (d) {
        var dr = d && d.draft; S.blocked = null;
        if (!dr) { flush('manual'); return; }
        keepLocal(true);
        S.rev = +dr.rev; S.confirmed = null;
        restore({ fields: dr.fields, base: dr.base_version, at: dr.at, rev: dr.rev, where: 'server' }, 'Loaded the version saved elsewhere (' + fmt(dr.at) + '). This tab\'s version was kept on this device.');
      });
    };
  }
  function recovery() {
    var cur = currentHash();
    var submitted = null; try { submitted = sessionStorage.getItem('rc-submitted'); sessionStorage.removeItem('rc-submitted'); } catch (e) {}
    var legacyKey = 'rc-work-' + (RC.id || 'new') + '-' + RC.me.id, legacy = null;
    try { legacy = JSON.parse(localStorage.getItem(legacyKey) || 'null'); localStorage.removeItem(legacyKey); } catch (e) {}
    var getDraft = RC.draft ? api('draft', { id: RC.id || 0, draft: draftParam() }, 'GET').then(function (d) { return d && d.ok ? d.draft : null; }, function () { return null; }) : Promise.resolve(null);
    var getLocal = Local.get(localKey()).then(function (e) {
      if (e && RC.saved && submitted === e.k) { Local.del(e.k); return null; }        // that copy was saved by the form
      if (!e && legacy && legacy.fields) e = { fields: legacy.fields, base: legacy.base, rev: 0, at: new Date(legacy.at).getTime(), hash: hashOf(fingerprint(legacy.fields)) };
      return e;
    });
    var getOrphan = !RC.id && !S.key ? Local.all().then(function (all) {   // a new story on this device that never reached the server
      return all.filter(function (e) { return e.user === RC.me.id && !e.article && !e.key && e.k !== localKey() && e.hash !== cur; }).sort(function (a, b) { return b.at - a.at; })[0] || null;
    }) : Promise.resolve(null);
    var getCp = RC.checkpoint ? api('checkpoint', { cp: RC.checkpoint }, 'GET').then(function (d) { return d && d.ok ? d.checkpoint : null; }, function () { return null; }) : Promise.resolve(null);
    Promise.all([getDraft, getLocal, getOrphan, getCp]).then(function (r) {
      var dr = r[0], loc = r[1], orphan = r[2], cp = r[3];
      var server = dr ? { fields: dr.fields, base: dr.base_version, at: dr.at, rev: +dr.rev, hash: hashOf(fingerprint(dr.fields)), where: 'server' } : null;
      var device = loc && loc.fields ? { fields: loc.fields, base: loc.base, at: loc.at, rev: +loc.rev || 0, hash: loc.hash, where: 'device' } : null;
      if (device && server && device.hash === server.hash) device = null;        // the same state
      if (device && device.hash === cur) device = null;
      if (cp) {                                                                   // "Load into the editor" from the history page
        offer({ fields: cp.fields, base: cp.base_version, at: cp.at, where: 'checkpoint', olderThanServer: !!server }, null);
        return;
      }
      if (RC.openDraft && server) {                                               // ?draft=KEY: continue that story without asking
        var pick = device && device.rev >= server.rev ? device : server;          // never an older copy over a newer one
        restore(pick, 'Continuing your unsaved story, autosaved ' + fmt(pick.at) + (pick.where === 'device' ? ' (newer changes from this device)' : '') + '.');
        return;
      }
      if (server && server.hash === cur) server = null;
      if (device && (!server || device.rev >= server.rev)) { offer(device, server); return; }   // the device copy builds on the latest server copy
      if (server) { if (device) device.olderThanServer = true; offer(server, device); return; }
      if (orphan) { offer({ fields: orphan.fields, base: orphan.base, at: orphan.at, where: 'device', rev: 0 }, null); Local.del(orphan.k); }
    });
  }

  /* ------------------------------------------------------------------ notices */
  var noticeEl = $('#cbNotice');
  function notice(html, kind, keep) {
    if (!noticeEl) return;
    noticeEl.className = 'alert alert-' + (kind || 'info') + ' cb-notice';
    noticeEl.innerHTML = html;
    noticeEl.hidden = false;
    if (!keep) setTimeout(function () { if (noticeEl.innerHTML === html) noticeEl.hidden = true; }, 12000);
  }

  /* ------------------------------------------------------------------ unsaved new stories (Add New): discard */
  var drafts = $('#cbDrafts');
  function ask(o) { return window.RidhuDialog ? window.RidhuDialog.confirm(o) : Promise.resolve(window.confirm(o.text)); }
  if (drafts) drafts.addEventListener('click', function (e) {
    var one = e.target.closest('[data-draft-discard]'), all = e.target.closest('[data-draft-discard-all]');
    if (!one && !all) return;
    var btn = one || all, li = one ? one.closest('li') : null;
    var items = all ? $$('li[data-key]', drafts) : [li];
    var keys = items.map(function (x) { return x.getAttribute('data-key'); });
    var title = li ? ($('.cb-d-t', li) || {}).textContent || 'Untitled story' : '';
    ask(all
      ? { title: 'Discard all ' + keys.length + ' unsaved stories?', text: 'Their autosaved text and autosave history are deleted for good. Stories you saved, submitted or published are not affected.', ok: 'Discard all', danger: true }
      : { title: 'Discard this unsaved story?', text: '“' + title + '”: its autosaved text and autosave history are deleted for good. Stories you saved, submitted or published are not affected.', ok: 'Discard', danger: true }
    ).then(function (yes) {
      if (!yes) { btn.focus(); return; }
      btn.disabled = true;
      api('drafts_discard', all ? { all: 1 } : { keys: keys }).then(function (d) {
        btn.disabled = false;
        if (!d || !d.ok) {
          notice(esc((d && d._status === 419) ? 'Your session expired. Reload the page and try again; nothing was discarded.' : ((d && d.error) || 'Nothing was discarded. Try again.')), 'warning');
          return;
        }
        var next = li && (li.nextElementSibling || li.previousElementSibling);
        items.forEach(function (x) { Local.del(RC.me.id + ':d' + x.getAttribute('data-key')); x.remove(); });
        var left = $$('li[data-key]', drafts).length;
        notice(all || keys.length > 1 ? 'Discarded ' + (d.removed || keys.length) + ' unsaved stories.' : 'Discarded “' + esc(title) + '”.', 'info');
        if (!left) {                                                 // nothing left to recover: the panel goes away
          drafts.remove(); drafts = null;
          var t = $('#f-title'); if (t) t.focus();
          return;
        }
        var n = $('#cbDraftsN'); if (n) n.textContent = left;
        var fa = $('.cb-drafts-f', drafts); if (fa && left < 2) fa.remove();
        var f = next && next.isConnected ? $('a, button', next) : $('summary', drafts); if (f) f.focus();
      }, function () {
        btn.disabled = false;
        notice('Nothing was discarded: the server could not be reached. Try again.', 'warning');
      });
    });
  });

  /* ------------------------------------------------------------------ presence */
  var people = $('#cbPeople'), beatTimer = null, beatFail = 0, seenVersion = +RC.version || 0, lastStatus = RC.status;
  function renderPeople(list) {
    var others = list.filter(function (p) { return !p.me; });
    if (!others.length) { people.innerHTML = '<span class="cb-solo">Only you</span>'; return; }
    people.innerHTML = '<span class="cb-lbl">Here now</span>' + others.slice(0, 6).map(function (p) {
      return '<span class="cb-person st-' + esc(p.state) + '" title="' + esc(p.name + ' · ' + p.label + ' · active ' + ago(p.ago)) + '">'
        + avatar(p.name, p.avatar, 'cb-av') + '<span class="cb-pn">' + esc(p.name.split(' ')[0]) + '</span><span class="cb-ps">' + esc(p.label) + '</span></span>';
    }).join('') + (others.length > 6 ? '<span class="cb-more">+' + (others.length - 6) + '</span>' : '');
  }
  function beat() {
    clearTimeout(beatTimer);
    if (!RC.id) return;
    api('beat', { id: RC.id, tab: tab, dirty: checkDirty() ? 1 : 0, activity: document.hidden ? 'away' : (dirty ? 'editing' : 'reading'), version: +(($('#f-base-version') || {}).value || RC.version) }).then(function (d) {
      if (!d.ok) throw new Error(d.error || '');
      beatFail = 0;
      renderPeople(d.people || []);
      var cnt = $('#cbCount'); if (cnt) { cnt.textContent = d.comments_open; cnt.hidden = !d.comments_open; }
      bell(d.unread);
      if (d.latest && d.latest.version > seenVersion && d.latest.user_id !== RC.me.id) {
        seenVersion = d.latest.version;
        var who = esc(d.latest.name || 'Someone') + ' saved version ' + d.latest.version + ' at ' + timeOf(d.latest.at) + '.';
        notice(checkDirty()
          ? who + ' Your changes are not lost: when you press Save they are merged with it, and anything you both changed is shown to you to decide. <a href="revisions.php?id=' + RC.id + '&amp;a=' + RC.version + '&amp;b=' + d.latest.version + '">See what changed</a>'
          : who + ' <a class="btn sm" href="article-edit.php?id=' + RC.id + '">Load the latest version</a>', 'warning', true);
        $('#cbVer').textContent = 'You are on version ' + RC.version + ' · latest ' + d.latest.version;
      }
      if (d.status && d.status !== lastStatus) {
        lastStatus = d.status;
        notice('The story status changed to <strong>' + esc(d.status) + '</strong>. Reload to see the new options.', 'info', true);
      }
    }).catch(function () { beatFail++; }).then(function () {
      var wait = document.hidden ? 60000 : 20000;
      if (beatFail) wait = Math.min(120000, wait * Math.pow(2, beatFail));
      beatTimer = setTimeout(beat, wait);
    });
  }
  var soonT = null;
  function beatSoon() { clearTimeout(soonT); soonT = setTimeout(beat, 800); }
  document.addEventListener('visibilitychange', function () { if (!document.hidden) beatSoon(); });
  window.addEventListener('pagehide', function () {
    if (!RC.id || !navigator.sendBeacon) return;
    var fd = new FormData(); fd.append('action', 'leave'); fd.append('id', RC.id); fd.append('tab', tab); fd.append('_csrf', RC.csrf);
    navigator.sendBeacon(RC.api + '?action=leave', fd);
  });
  function bell(n) {
    var b = document.getElementById('ntCount');
    if (!b || typeof n !== 'number') return;
    b.textContent = n > 99 ? '99+' : n; b.hidden = n < 1;
  }

  /* ------------------------------------------------------------------ author picker */
  var Picker = (function () {
    var box = $('#authorPicker');
    if (!box || box.getAttribute('data-can') !== '1') return {};
    var list = $('#apList', box), primary = $('#apPrimary'), search = $('#apSearch'), results = $('#apResults');
    var live = document.createElement('p'); live.className = 'sr-only'; live.setAttribute('aria-live', 'polite'); box.appendChild(live);
    var byId = {}; RC.staff.forEach(function (u) { byId[u.id] = u; });
    function say(t) { live.textContent = t; }
    function chips() { return $$('.ap-chip', list); }
    function sync() {
      var cs = chips();
      if (!cs.some(function (c) { return c.getAttribute('data-id') === primary.value; }) && cs[0]) primary.value = cs[0].getAttribute('data-id');
      cs.forEach(function (c, i) {
        var id = c.getAttribute('data-id'), role = $('[data-role]', c).value, isP = id === primary.value;
        $('input[name="authors[]"]', c).value = id + ':' + role;
        c.classList.toggle('is-primary', isP);
        var st = $('[data-act=primary]', c); st.setAttribute('aria-pressed', isP ? 'true' : 'false'); $('i', st).className = (isP ? 'fa-solid' : 'fa-regular') + ' fa-star';
        $('[data-act=up]', c).disabled = i === 0; $('[data-act=down]', c).disabled = i === cs.length - 1;
        $('[data-act=remove]', c).disabled = cs.length === 1;
      });
      form.dispatchEvent(new Event('change', { bubbles: true }));
    }
    function chip(u, role) {
      var li = document.createElement('li');
      li.className = 'ap-chip'; li.setAttribute('data-id', u.id); li.setAttribute('data-name', u.name); li.draggable = true;
      var opts = Object.keys(RC.roles).map(function (k) { return '<option value="' + k + '"' + (k === role ? ' selected' : '') + '>' + esc(RC.roles[k][0]) + (RC.roles[k][1] ? '' : ' (internal)') + '</option>'; }).join('');
      li.innerHTML = '<span class="ap-grip" aria-hidden="true"><i class="fa-solid fa-grip-vertical"></i></span>' + avatar(u.name, u.avatar, 'ap-av')
        + '<span class="ap-tx"><b class="ap-name">' + esc(u.name) + '</b>' + (u.designation ? '<small>' + esc(u.designation) + '</small>' : '') + '</span>'
        + '<label class="sr-only" for="apRole' + u.id + '">Role of ' + esc(u.name) + '</label><select class="ap-role" id="apRole' + u.id + '" data-role>' + opts + '</select>'
        + '<span class="ap-btns"><button type="button" class="icon-btn ap-star" data-act="primary" aria-pressed="false" aria-label="Primary author: ' + esc(u.name) + '" title="Primary author"><i class="fa-regular fa-star" aria-hidden="true"></i></button>'
        + '<button type="button" class="icon-btn" data-act="up" aria-label="Move ' + esc(u.name) + ' up" title="Move up"><i class="fa-solid fa-arrow-up" aria-hidden="true"></i></button>'
        + '<button type="button" class="icon-btn" data-act="down" aria-label="Move ' + esc(u.name) + ' down" title="Move down"><i class="fa-solid fa-arrow-down" aria-hidden="true"></i></button>'
        + '<button type="button" class="icon-btn ap-x" data-act="remove" aria-label="Remove ' + esc(u.name) + '" title="Remove"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button></span>'
        + '<input type="hidden" name="authors[]" value="' + u.id + ':' + role + '">';
      return li;
    }
    function add(u) {
      if (chips().some(function (c) { return +c.getAttribute('data-id') === u.id; })) { say(u.name + ' is already credited.'); return; }
      list.appendChild(chip(u, chips().length ? 'co_author' : 'lead'));
      sync(); say(u.name + ' added as ' + (chips().length > 1 ? 'co-author' : 'lead author') + '.');
    }
    list.addEventListener('click', function (e) {
      var b = e.target.closest('button[data-act]'); if (!b) return;
      var c = b.closest('.ap-chip'), act = b.getAttribute('data-act'), name = c.getAttribute('data-name');
      if (act === 'primary') { primary.value = c.getAttribute('data-id'); say(name + ' is the primary author.'); }
      if (act === 'up' && c.previousElementSibling) { list.insertBefore(c, c.previousElementSibling); say(name + ' moved up.'); b.focus(); }
      if (act === 'down' && c.nextElementSibling) { list.insertBefore(c.nextElementSibling, c); say(name + ' moved down.'); b.focus(); }
      if (act === 'remove' && chips().length > 1) { var next = c.nextElementSibling || c.previousElementSibling; c.remove(); say(name + ' removed.'); if (next) $('[data-act=remove]', next).focus(); }
      sync();
    });
    list.addEventListener('change', function (e) { if (e.target.matches('[data-role]')) sync(); });
    // drag and drop ordering
    var dragged = null;
    list.addEventListener('dragstart', function (e) { dragged = e.target.closest('.ap-chip'); if (!dragged) return; dragged.classList.add('is-drag'); e.dataTransfer.effectAllowed = 'move'; try { e.dataTransfer.setData('text/plain', dragged.getAttribute('data-id')); } catch (x) {} });
    list.addEventListener('dragover', function (e) {
      if (!dragged) return; e.preventDefault();
      var over = e.target.closest('.ap-chip'); if (!over || over === dragged) return;
      var r = over.getBoundingClientRect();
      list.insertBefore(dragged, e.clientY > r.top + r.height / 2 ? over.nextSibling : over);
    });
    list.addEventListener('dragend', function () { if (dragged) { dragged.classList.remove('is-drag'); say(dragged.getAttribute('data-name') + ' moved.'); } dragged = null; sync(); });
    // search
    var hits = [], active = -1;
    function show() {
      var q = search.value.trim().toLowerCase();
      var have = chips().map(function (c) { return +c.getAttribute('data-id'); });
      hits = q === '' ? [] : RC.staff.filter(function (u) { return have.indexOf(u.id) === -1 && (u.name.toLowerCase().indexOf(q) !== -1 || u.username.toLowerCase().indexOf(q) !== -1); }).slice(0, 8);
      active = hits.length ? 0 : -1;
      results.innerHTML = hits.length ? hits.map(function (u, i) {
        return '<li role="option" id="apOpt' + u.id + '" data-i="' + i + '" aria-selected="' + (i === active) + '">' + avatar(u.name, u.avatar, 'ap-av') + '<span><b>' + esc(u.name) + '</b><small>' + esc(u.designation || u.role) + '</small></span></li>';
      }).join('') : (q ? '<li class="ap-none" role="option" aria-disabled="true">No active reporter matches “' + esc(q) + '”</li>' : '');
      results.hidden = !q;
      search.setAttribute('aria-expanded', q ? 'true' : 'false');
      search.setAttribute('aria-activedescendant', active >= 0 ? 'apOpt' + hits[active].id : '');
    }
    function mark() { $$('li[data-i]', results).forEach(function (li) { li.setAttribute('aria-selected', +li.getAttribute('data-i') === active ? 'true' : 'false'); }); search.setAttribute('aria-activedescendant', active >= 0 ? 'apOpt' + hits[active].id : ''); }
    function choose(i) { if (!hits[i]) return; add(hits[i]); search.value = ''; show(); search.focus(); }
    search.addEventListener('input', show);
    search.addEventListener('keydown', function (e) {
      if (e.key === 'ArrowDown' && hits.length) { e.preventDefault(); active = (active + 1) % hits.length; mark(); }
      else if (e.key === 'ArrowUp' && hits.length) { e.preventDefault(); active = (active - 1 + hits.length) % hits.length; mark(); }
      else if (e.key === 'Enter') { e.preventDefault(); choose(active); }
      else if (e.key === 'Escape') { search.value = ''; show(); }
    });
    results.addEventListener('mousedown', function (e) { e.preventDefault(); });
    results.addEventListener('click', function (e) { var li = e.target.closest('li[data-i]'); if (li) choose(+li.getAttribute('data-i')); });
    search.addEventListener('blur', function () { setTimeout(function () { results.hidden = true; search.setAttribute('aria-expanded', 'false'); }, 150); });
    sync();
    return {
      set: function (vals, prim) {
        list.innerHTML = '';
        (vals || []).forEach(function (v) { var p = String(v).split(':'), u = byId[+p[0]] || { id: +p[0], name: '#' + p[0], avatar: '', designation: '' }; list.appendChild(chip(u, p[1] || 'co_author')); });
        if (prim) primary.value = prim;
        sync();
      }
    };
  })();

  /* ------------------------------------------------------------------ mentions */
  function mentions(textarea, menu) {
    if (!textarea || !menu) return;
    var hits = [], active = 0, start = -1;
    function close() { menu.hidden = true; hits = []; textarea.removeAttribute('aria-activedescendant'); }
    textarea.addEventListener('input', function () {
      var pos = textarea.selectionStart, before = textarea.value.slice(0, pos), m = before.match(/(^|[\s(])@([\w.-]{0,40})$/);
      if (!m) return close();
      start = pos - m[2].length - 1;
      var q = m[2].toLowerCase();
      hits = RC.staff.filter(function (u) { return u.id !== RC.me.id && (u.username.toLowerCase().indexOf(q) === 0 || u.name.toLowerCase().indexOf(q) !== -1); }).slice(0, 6);
      if (!hits.length) return close();
      active = 0;
      menu.innerHTML = hits.map(function (u, i) { return '<div role="option" id="mn' + textarea.id + i + '" data-i="' + i + '" aria-selected="' + (i === 0) + '">' + avatar(u.name, u.avatar, 'ap-av') + '<b>' + esc(u.name) + '</b> <small>@' + esc(u.username) + '</small></div>'; }).join('');
      menu.hidden = false;
    });
    function insert(i) {
      var u = hits[i]; if (!u) return;
      var v = textarea.value, pos = textarea.selectionStart;
      textarea.value = v.slice(0, start) + '@' + u.username + ' ' + v.slice(pos);
      var c = start + u.username.length + 2; textarea.setSelectionRange(c, c); close(); textarea.focus();
    }
    textarea.addEventListener('keydown', function (e) {
      if (menu.hidden) return;
      if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        e.preventDefault(); active = (active + (e.key === 'ArrowDown' ? 1 : hits.length - 1)) % hits.length;
        $$('[data-i]', menu).forEach(function (o) { o.setAttribute('aria-selected', +o.getAttribute('data-i') === active ? 'true' : 'false'); });
        textarea.setAttribute('aria-activedescendant', 'mn' + textarea.id + active);
      } else if (e.key === 'Enter' || e.key === 'Tab') { e.preventDefault(); insert(active); }
      else if (e.key === 'Escape') { e.preventDefault(); close(); }
    });
    menu.addEventListener('mousedown', function (e) { e.preventDefault(); var o = e.target.closest('[data-i]'); if (o) insert(+o.getAttribute('data-i')); });
    textarea.addEventListener('blur', function () { setTimeout(close, 150); });
  }

  /* ------------------------------------------------------------------ comments drawer */
  var drawer = $('#clDrawer'), scrim = $('#clScrim'), openBtn = $('#cbComments'), listEl = $('#clList'), filter = 'open', lastFocus = null;
  /* the story's blocks: from the visual editor, or parsed from the HTML source (cleaned, inert) in source mode */
  function editable() { return ta && ta.ridhuEditable ? ta.ridhuEditable() : null; }
  /* source mode: the HTML is cleaned by DOMPurify into an inert fragment (nothing in it runs or loads) */
  function blockRoot() {
    var r = editable(); if (r) return r;
    if (!window.DOMPurify) return null;
    return DOMPurify.sanitize(contentHtml(), { RETURN_DOM_FRAGMENT: true, ADD_TAGS: ['iframe', 'oembed'], SANITIZE_DOM: false, FORCE_BODY: true });
  }
  function paragraphs() {
    var root = blockRoot();
    var nodes = root ? $$(':scope > *', root) : [];
    return nodes.map(function (n) { return (n.innerText || n.textContent || '').replace(/\s+/g, ' ').trim(); }).filter(function (t) { return t.length > 0; });
  }
  function fillAnchors() {
    var sel = $('#clAnchor'); if (!sel) return;
    var keep = sel.value;
    sel.innerHTML = '<option value="">The whole story</option>' + paragraphs().map(function (t, i) {
      return '<option value="' + esc(t.slice(0, 500)) + '">¶' + (i + 1) + ': ' + esc(t.length > 70 ? t.slice(0, 70) + '…' : t) + '</option>';
    }).join('');
    sel.value = keep;
  }
  function openDrawer() {
    if (!drawer) return;
    lastFocus = document.activeElement;
    drawer.hidden = false; if (scrim) scrim.hidden = false;
    document.body.classList.add('cl-open');
    openBtn.setAttribute('aria-expanded', 'true');
    fillAnchors(); loadComments();
    var s = window.getSelection && String(window.getSelection()).trim();
    var ed0 = editable();
    if (s && ed0 && ed0.contains(window.getSelection().anchorNode)) { $('#clFrom').value = s.slice(0, 2000); }
    setTimeout(function () { $('#clBody').focus(); }, 30);
  }
  function closeDrawer() {
    if (!drawer || drawer.hidden) return;
    drawer.hidden = true; if (scrim) scrim.hidden = true;
    document.body.classList.remove('cl-open');
    openBtn.setAttribute('aria-expanded', 'false');
    if (lastFocus && lastFocus.focus) lastFocus.focus();
  }
  if (openBtn) openBtn.addEventListener('click', function () { drawer.hidden ? openDrawer() : closeDrawer(); });
  if ($('#clClose')) $('#clClose').addEventListener('click', closeDrawer);
  if (scrim) scrim.addEventListener('click', closeDrawer);
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && drawer && !drawer.hidden && !e.defaultPrevented) closeDrawer(); });
  if (location.hash && /^#comment-\d+$/.test(location.hash) && drawer) setTimeout(openDrawer, 600);

  function rel(iso) { var s = Math.round((Date.now() - new Date(iso)) / 1000); return s < 60 ? 'just now' : s < 3600 ? Math.round(s / 60) + ' min ago' : s < 86400 ? Math.round(s / 3600) + ' h ago' : new Date(iso).toLocaleDateString(); }
  function item(c) {
    var st = { open: 'Open', resolved: 'Resolved', accepted: 'Accepted', rejected: 'Not accepted' }[c.status] || c.status;
    var h = '<article class="cl-item st-' + esc(c.status) + '" id="comment-' + c.id + '" data-id="' + c.id + '">'
      + '<header>' + avatar(c.user, c.avatar, 'cl-av') + '<b>' + esc(c.user) + '</b><time datetime="' + esc(c.at) + '" title="' + esc(new Date(c.at).toLocaleString()) + '">' + rel(c.at) + '</time>'
      + (c.status !== 'open' ? '<span class="pill">' + esc(st) + (c.resolver ? ' by ' + esc(c.resolver) : '') + '</span>' : '') + '</header>';
    if (c.anchor) h += '<button type="button" class="cl-anchor" data-anchor="' + esc(c.anchor) + '" title="Show this paragraph in the editor"><i class="fa-solid fa-paragraph" aria-hidden="true"></i>' + esc(c.anchor.length > 120 ? c.anchor.slice(0, 120) + '…' : c.anchor) + '</button>';
    if (c.kind === 'suggestion') h += '<p class="cl-sugg"><del>' + esc(c.from) + '</del> <i class="fa-solid fa-arrow-right" aria-hidden="true"></i> <ins>' + esc(c.to) + '</ins></p>';
    if (c.body) h += '<div class="cl-body">' + c.body + '</div>';      // escaped on the server (Notes::render)
    c.replies.forEach(function (r) {
      h += '<div class="cl-reply">' + avatar(r.user, r.avatar, 'cl-av sm') + '<div><b>' + esc(r.user) + '</b> <time datetime="' + esc(r.at) + '">' + rel(r.at) + '</time><div class="cl-body">' + r.body + '</div></div></div>';
    });
    h += '<div class="cl-acts">';
    if (c.can_accept) h += '<button type="button" class="btn sm" data-do="accept"><i class="fa-solid fa-check" aria-hidden="true"></i>Accept</button><button type="button" class="btn ghost sm" data-do="reject">Reject</button>';
    if (c.status === 'open' && c.kind === 'comment') h += '<button type="button" class="btn ghost sm" data-do="resolve"><i class="fa-solid fa-check" aria-hidden="true"></i>Resolve</button>';
    if (c.status === 'resolved') h += '<button type="button" class="btn ghost sm" data-do="reopen">Reopen</button>';
    h += '<button type="button" class="btn text sm" data-do="reply">Reply</button></div>';
    h += '<form class="cl-rform" hidden><label class="sr-only" for="rp' + c.id + '">Reply</label><textarea id="rp' + c.id + '" rows="2" maxlength="5000" placeholder="Reply… (@username to mention)"></textarea><div class="cl-mentions" role="listbox" hidden></div><div class="cl-new-foot"><button class="btn sm" type="submit">Reply</button><button class="btn ghost sm" type="button" data-do="cancel">Cancel</button></div></form>';
    return h + '</article>';
  }
  function loadComments() {
    if (!listEl) return;
    api('comments', { id: RC.id, filter: filter }, 'GET').then(function (d) {
      if (!d.ok) { listEl.innerHTML = '<p class="alert alert-danger">' + esc(d.error) + '</p>'; return; }
      listEl.innerHTML = d.items.length ? d.items.map(item).join('') : '<p class="hint">' + (filter === 'open' ? 'No open comments.' : 'No comments yet.') + '</p>';
      $$('.cl-rform', listEl).forEach(function (f) { mentions($('textarea', f), $('.cl-mentions', f)); });
      var cnt = $('#cbCount'); if (cnt) { cnt.textContent = d.open; cnt.hidden = !d.open; }
      if (location.hash && $(location.hash, listEl)) { $(location.hash, listEl).classList.add('is-target'); $(location.hash, listEl).scrollIntoView({ block: 'center' }); }
    }).catch(function () { listEl.innerHTML = '<p class="alert alert-danger">Comments could not be loaded. Check the connection and try again.</p>'; });
  }
  $$('.cl-filter [data-f]').forEach(function (b) {
    b.addEventListener('click', function () {
      filter = b.getAttribute('data-f');
      $$('.cl-filter [data-f]').forEach(function (x) { x.setAttribute('aria-selected', x === b ? 'true' : 'false'); });
      loadComments();
    });
  });
  var newForm = $('#clNew');
  if (newForm) {
    mentions($('#clBody'), $('#clMentions'));
    newForm.addEventListener('change', function (e) {
      if (e.target.name === 'kind') { var sug = e.target.value === 'suggestion'; $('.cl-sug', newForm).hidden = !sug; $('#clBody').required = !sug; $('label[for=clBody]', newForm).firstChild.textContent = sug ? 'Note (optional) ' : 'Comment '; }
    });
    newForm.addEventListener('submit', function (e) {
      e.preventDefault();
      var kind = (newForm.querySelector('[name=kind]:checked') || {}).value || 'comment';
      var data = { id: RC.id, kind: kind, body: $('#clBody').value, anchor: $('#clAnchor').value, from: $('#clFrom').value, to: $('#clTo').value };
      var msg = $('.cl-msg', newForm), btn = $('button[type=submit]', newForm);
      btn.disabled = true; msg.textContent = 'Posting…';
      api('comment', data).then(function (d) {
        if (!d.ok) { msg.textContent = d.error || 'Not posted.'; return; }
        msg.textContent = 'Posted.'; $('#clBody').value = ''; $('#clFrom').value = ''; $('#clTo').value = '';
        filter = 'open'; $$('.cl-filter [data-f]').forEach(function (x) { x.setAttribute('aria-selected', x.getAttribute('data-f') === 'open' ? 'true' : 'false'); });
        loadComments();
      }).catch(function () { msg.textContent = 'Not posted: the server could not be reached. Your text is still here.'; })
        .then(function () { btn.disabled = false; });
    });
  }
  if (listEl) listEl.addEventListener('click', function (e) {
    var an = e.target.closest('.cl-anchor');
    if (an) {
      var want = an.getAttribute('data-anchor').slice(0, 60), root = editable();
      if (!root) { notice('The paragraph is shown in the visual editor: switch from HTML source to Visual to see it.', 'info'); return; }
      var hit = root && $$(':scope > *', root).filter(function (n) { return (n.innerText || '').replace(/\s+/g, ' ').trim().indexOf(want) === 0; })[0];
      if (hit) { hit.scrollIntoView({ block: 'center', behavior: 'smooth' }); hit.classList.add('rc-flash'); setTimeout(function () { hit.classList.remove('rc-flash'); }, 2200); if (matchMedia('(max-width: 1024px)').matches) closeDrawer(); }
      else { notice('That paragraph has changed since the comment was made.', 'info'); }
      return;
    }
    var b = e.target.closest('[data-do]'); if (!b) return;
    var art = b.closest('.cl-item'), cid = +art.getAttribute('data-id'), act = b.getAttribute('data-do');
    var done = function (d) { if (!d.ok) { notice(esc(d.error || 'That did not work.'), 'danger'); return; } loadComments(); return d; };
    if (act === 'reply') { var f = $('.cl-rform', art); f.hidden = false; $('textarea', f).focus(); }
    if (act === 'cancel') { $('.cl-rform', art).hidden = true; }
    if (act === 'resolve' || act === 'reopen') api('comment_status', { comment_id: cid, status: act === 'resolve' ? 'resolved' : 'open' }).then(done);
    if (act === 'reject') { var why = window.prompt('Why not? (optional, sent as a reply)') ; if (why === null) return; api('reject', { comment_id: cid, why: why }).then(done); }
    if (act === 'accept') {
      if (checkDirty() && !window.confirm('Accepting changes the saved story now. Your unsaved changes stay in the form and are merged with it when you save. Continue?')) return;
      b.disabled = true;
      api('accept', { comment_id: cid }).then(function (d) {
        if (done(d)) notice('Suggestion applied to the saved story (version ' + d.version + ').' + (checkDirty() ? ' Your unsaved changes will be merged with it when you save.' : ' <a class="btn sm" href="article-edit.php?id=' + RC.id + '">Load it</a>'), 'success', true);
      }).catch(function () { b.disabled = false; notice('The server could not be reached.', 'danger'); });
    }
  });
  if (listEl) listEl.addEventListener('submit', function (e) {
    var f = e.target.closest('.cl-rform'); if (!f) return;
    e.preventDefault();
    var cid = +f.closest('.cl-item').getAttribute('data-id'), t = $('textarea', f);
    api('reply', { comment_id: cid, body: t.value }).then(function (d) { if (!d.ok) { notice(esc(d.error || 'Reply not posted.'), 'danger'); return; } loadComments(); })
      .catch(function () { notice('Reply not posted: the server could not be reached. Your text is still in the box.', 'danger'); });
  });

  /* ------------------------------------------------------------------ start */
  function start() {
    setBaseline();
    S.confirmed = RC.unsaved ? null : hashOf(baseline);        // what the page shows is what the server has
    clearTimeout(timer); timer = null;
    if (RC.canEdit === false) { status('readonly', 'Read only: you can comment and suggest edits'); }
    else if (!RC.unsaved) { status(RC.id ? 'saved' : 'new', RC.id ? 'All changes saved' : 'Not saved yet'); }
    else if (RC.unsaved) { dirty = true; status('dirty', 'Not saved yet: fix the problems shown above, then Save'); schedule(300); }
    recovery();
    beat();
  }
  if (!ta || ta.ridhuReady || !ta.hasAttribute('data-richtext')) { setTimeout(start, 50); }
  else {
    var started = false;
    document.addEventListener('richtext-ready', function () { if (!started) { started = true; setTimeout(start, 60); } });
    setTimeout(function () { if (!started) { started = true; start(); } }, 6000);   // editor slow or failed: start anyway
  }
})();
