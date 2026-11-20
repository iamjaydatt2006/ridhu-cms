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
  var tab = (Math.random().toString(36).slice(2) + Math.random().toString(36).slice(2)).slice(0, 12);
  var LS = 'rc-work-' + (RC.id || 'new') + '-' + RC.me.id;

  function api(action, data, method) {
    var get = method === 'GET';
    var url = RC.api + '?action=' + encodeURIComponent(action);
    if (get && data) Object.keys(data).forEach(function (k) { url += '&' + encodeURIComponent(k) + '=' + encodeURIComponent(data[k]); });
    return fetch(url, {
      method: get ? 'GET' : 'POST', credentials: 'same-origin',
      headers: get ? {} : { 'Content-Type': 'application/json', 'X-CSRF': RC.csrf },
      body: get ? undefined : JSON.stringify(Object.assign({ action: action }, data || {}))
    }).then(function (r) {
      return r.json().catch(function () { return { ok: false, error: 'The server answered ' + r.status + '.' }; }).then(function (d) { d._status = r.status; return d; });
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
  function contentHtml() { return ta && ta.ridhuGetHtml ? ta.ridhuGetHtml() : (ta ? ta.value : ''); }
  function fields() {
    var out = {};
    new FormData(form).forEach(function (v, k) {
      if (typeof v !== 'string' || k === '_csrf' || k === 'wf_action') return;
      if (/\[\]$/.test(k)) { (out[k] = out[k] || []).push(v); return; }
      out[k] = v;
    });
    out.content = contentHtml();
    return out;
  }
  function fingerprint(f) {
    var c = Object.assign({}, f); delete c.base_version; delete c.resolved_rev; delete c.orig_push; delete c.orig_live;
    return JSON.stringify(Object.keys(c).sort().map(function (k) { return [k, c[k]]; }));
  }
  var baseline = null, dirty = !!RC.unsaved, submitting = false;
  function setBaseline() { baseline = fingerprint(fields()); }
  function checkDirty() {
    if (baseline === null) return dirty;
    var d = RC.unsaved || fingerprint(fields()) !== baseline;
    if (d !== dirty) { dirty = d; beatSoon(); }
    return dirty;
  }

  /* ------------------------------------------------------------------ save status */
  var saveEl = $('#cbSave'), saveTx = saveEl ? $('.cb-save-t', saveEl) : null;
  function status(state, text) {
    if (!saveEl) return;
    saveEl.setAttribute('data-state', state);
    var ic = { saved: 'fa-circle-check', dirty: 'fa-pen', saving: 'fa-rotate', local: 'fa-cloud-arrow-down', error: 'fa-triangle-exclamation', new: 'fa-circle-check' }[state] || 'fa-circle';
    var i = $('i', saveEl); if (i) i.className = 'fa-solid ' + ic;
    saveTx.textContent = text;
  }

  /* ------------------------------------------------------------------ autosave (working copy) */
  var timer = null, firstChange = 0, lastSent = '', failures = 0, retryTimer = null;
  function local(f) {
    try { localStorage.setItem(LS, JSON.stringify({ fields: f, base: +RC.version || 0, at: new Date().toISOString() })); return true; } catch (e) { return false; }
  }
  function autosave(force) {
    clearTimeout(timer); timer = null;
    if (submitting || !checkDirty()) return;
    var f = fields(), key = fingerprint(f);
    if (key === lastSent && !force) return;
    var base = +(($('#f-base-version') || {}).value || RC.version || 0);
    local(f);
    status('saving', 'Saving your working copy…');
    api('autosave', { id: RC.id || 0, base_version: base, fields: f }).then(function (d) {
      if (d.ok && d.saved) {
        lastSent = key; failures = 0;
        status('dirty', 'Working copy saved ' + timeOf(d.at) + ' · press Save to update the story');
      } else if (d.ok && d.reason === 'throttled') {
        later(true);
      } else {
        throw new Error(d.error || 'not saved');
      }
    }).catch(function () {
      failures++;
      status('local', navigator.onLine === false ? 'Offline: your changes are kept on this device' : 'Could not reach the server: your changes are kept on this device');
      clearTimeout(retryTimer);
      retryTimer = setTimeout(function () { autosave(true); }, Math.min(120000, 5000 * Math.pow(2, failures - 1)));   // safe retry with back-off
    });
  }
  function later(soon) {
    if (!checkDirty()) { if (RC.id) status('saved', 'All changes saved'); return; }
    status('dirty', 'Unsaved changes');
    var now = Date.now();
    if (!firstChange) firstChange = now;
    clearTimeout(timer);
    // debounced: 3 s after the last change, but never more than 20 s of typing without a copy
    timer = setTimeout(function () { firstChange = 0; autosave(); }, soon ? 4500 : (now - firstChange > 20000 ? 0 : 3000));
  }
  form.addEventListener('input', function () { later(); });
  form.addEventListener('change', function () { later(); });
  document.addEventListener('richtext-change', function () { later(); });
  window.addEventListener('online', function () { if (dirty) autosave(true); });
  form.addEventListener('submit', function () {
    submitting = true;
    try { local(fields()); sessionStorage.setItem('rc-submitted', LS); } catch (e) {}
  });
  window.addEventListener('beforeunload', function (e) {
    if (submitting || !checkDirty()) return;
    local(fields());
    e.preventDefault(); e.returnValue = '';
  });

  /* ------------------------------------------------------------------ recovery */
  var KEEP = ['base_version', 'resolved_rev', 'orig_push', 'orig_live', 'authors[]', 'primary_author', 'content', '_csrf'];
  function applyFields(f, base) {
    var missing = [];
    Object.keys(f).forEach(function (name) {
      if (KEEP.indexOf(name) !== -1) return;
      var els = $$('[name="' + name.replace(/"/g, '\\"') + '"]', form);
      if (!els.length) { missing.push(name); return; }
      var val = f[name];
      els.forEach(function (el) {
        if (el.type === 'checkbox' || el.type === 'radio') {
          el.checked = Array.isArray(val) ? val.indexOf(el.value) !== -1 : String(val) === el.value;
        } else if (el.tagName === 'SELECT' && el.multiple) {
          $$('option', el).forEach(function (o) { o.selected = Array.isArray(val) && val.indexOf(o.value) !== -1; });
        } else {
          el.value = Array.isArray(val) ? val[0] : val;
        }
        el.dispatchEvent(new Event('input', { bubbles: true }));
        el.dispatchEvent(new Event('change', { bubbles: true }));
      });
    });
    // checkboxes that were not ticked in the working copy are absent from it
    $$('input[type=checkbox]', form).forEach(function (cb) { if (cb.name && !(cb.name in f) && KEEP.indexOf(cb.name) === -1) cb.checked = false; });
    if (f['authors[]'] && Picker.set) Picker.set(f['authors[]'], f.primary_author);
    if (typeof f.content === 'string' && ta) { if (ta.ridhuSetHtml) ta.ridhuSetHtml(f.content); else ta.value = f.content; }
    var bv = $('#f-base-version'); if (bv && base) bv.value = base;      // the save merges with anything newer
    RC.unsaved = true; dirty = true; later();
    return missing;
  }
  function recovery() {
    var box = $('#cbRecover');
    var loc = null;
    try { loc = JSON.parse(localStorage.getItem(LS) || 'null'); } catch (e) {}
    var submitted = null; try { submitted = sessionStorage.getItem('rc-submitted'); sessionStorage.removeItem('rc-submitted'); } catch (e) {}
    if (RC.saved && submitted === LS) { try { localStorage.removeItem(LS); } catch (e) {} loc = null; }   // that save went through
    var server = box ? { at: box.getAttribute('data-updated'), base: +box.getAttribute('data-base') } : null;
    var cur = fingerprint(fields());
    function differs(f) { return f && fingerprint(f) !== cur; }
    var pick = function (src) {
      if (!box) {   // only a device copy: build the notice
        box = document.createElement('div');
        box.className = 'alert alert-warning cb-recover'; box.id = 'cbRecover'; box.setAttribute('role', 'region'); box.setAttribute('aria-label', 'Unsaved work');
        box.innerHTML = '<p><strong>Unsaved changes found.</strong> <span class="cb-recover-t"></span></p><div class="btn-group"><button type="button" class="btn sm" data-recover="restore"><i class="fa-solid fa-rotate-left" aria-hidden="true"></i>Restore them</button><button type="button" class="btn ghost sm" data-recover="discard">Discard</button></div>';
        var bar = $('#collabBar'); bar.parentNode.insertBefore(box, bar.nextSibling);
      }
      var stale = src.base && RC.id && src.base < RC.version;
      $('.cb-recover-t', box).textContent = 'From ' + new Date(src.at).toLocaleString() + (src.where === 'device' ? ' (kept on this device)' : '') + '.'
        + (stale ? ' The story was saved by someone else since (version ' + src.base + ' → ' + RC.version + '); restoring keeps both: your save will be merged with the newer version.' : '');
      box.hidden = false;
      box.addEventListener('click', function (e) {
        var b = e.target.closest('[data-recover]'); if (!b) return;
        if (b.getAttribute('data-recover') === 'restore') {
          var miss = applyFields(src.fields, src.base);
          box.hidden = true;
          notice('Your unsaved changes are back in the form. Press Save to keep them.'
            + (miss.length ? ' Some rows could not be put back automatically (' + esc(miss.slice(0, 6).join(', ')) + (miss.length > 6 ? '…' : '') + '); add them again by hand.' : ''), miss.length ? 'warning' : 'info', !!miss.length);
        } else {
          try { localStorage.removeItem(LS); } catch (x) {}
          api('draft_discard', { id: RC.id || 0 });
          box.hidden = true;
        }
      });
    };
    var useLocal = function () { if (loc && differs(loc.fields)) pick({ fields: loc.fields, base: loc.base, at: loc.at, where: 'device' }); };
    if (server) {
      api('draft', { id: RC.id || 0 }, 'GET').then(function (d) {
        var dr = d && d.draft;
        var localNewer = loc && dr && new Date(loc.at) > new Date(dr.at) && differs(loc.fields);
        if (localNewer) return useLocal();
        if (dr && differs(dr.fields)) return pick({ fields: dr.fields, base: dr.base_version, at: dr.at, where: 'server' });
        if (box) box.hidden = true;
        useLocal();
      }).catch(useLocal);
    } else {
      useLocal();
    }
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

  /* team filter (assignment) */
  $$('.as-filter').forEach(function (inp) {
    inp.addEventListener('input', function () {
      var q = inp.value.trim().toLowerCase();
      $$('.as-person', inp.parentNode).forEach(function (p) { p.hidden = q !== '' && p.getAttribute('data-name').indexOf(q) === -1; });
    });
  });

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
  function paragraphs() {
    var root = $('.ck-editor__editable');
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
    if (s && $('.ck-editor__editable') && $('.ck-editor__editable').contains(window.getSelection().anchorNode)) { $('#clFrom').value = s.slice(0, 2000); }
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
      var want = an.getAttribute('data-anchor').slice(0, 60), root = $('.ck-editor__editable');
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
    if (RC.unsaved) { dirty = true; status('dirty', 'Not saved yet: fix the problems shown above, then Save'); }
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
