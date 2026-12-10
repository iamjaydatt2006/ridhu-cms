/* Admin → Appearance: draft autosave + live preview, colour fields, homepage section editor, menu form. */
(function () {
  'use strict';
  var $ = function (s, r) { return (r || document).querySelector(s); };
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
  var AP = window.AP || {};
  var form = $('#apForm'), frame = $('#apFrame'), wrap = $('#apFrameWrap'), status = $('#apStatus');

  /* ---- preview frame: device widths, scaled to fit the panel ---- */
  var width = 1280;
  function fit() {
    if (!frame || !wrap) return;
    var avail = wrap.clientWidth, scale = Math.min(1, avail / width);
    frame.style.width = width + 'px';
    frame.style.height = Math.round(820 / scale) + 'px';
    frame.style.transform = 'scale(' + scale + ')';
    wrap.style.height = Math.round(820) + 'px';
  }
  $$('.ap-preview [data-w]').forEach(function (b) {
    b.addEventListener('click', function () {
      width = +b.getAttribute('data-w');
      $$('.ap-preview [data-w]').forEach(function (x) { x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
      fit();
    });
  });
  window.addEventListener('resize', fit);
  fit();
  if (frame) frame.addEventListener('load', function () {
    // Footer settings: show the footer straight away.
    if (frame.getAttribute('data-tab') === 'footer') {
      try { var d = frame.contentWindow.document; frame.contentWindow.scrollTo(0, d.body.scrollHeight); } catch (e) {}
    }
  });
  function reload() {
    if (!frame) return;
    try { var y = frame.contentWindow.scrollY; frame.addEventListener('load', function once() { frame.removeEventListener('load', once); try { frame.contentWindow.scrollTo(0, y); } catch (e) {} }); frame.contentWindow.location.reload(); }
    catch (e) { frame.src = frame.src; }
  }

  /* ---- draft autosave ---- */
  var timer = 0, busy = false, again = false;
  function say(msg, kind) { if (!status) return; status.textContent = msg; status.className = 'ap-status' + (kind ? ' is-' + kind : ''); }
  function save(thenReload) {
    if (!form) return Promise.resolve();
    if (busy) { again = true; return Promise.resolve(); }
    busy = true; say('Saving draft…');
    var fd = new FormData(form); fd.set('action', 'draft');
    return fetch(form.getAttribute('action') || location.href, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } })
      .then(function (r) { if (!r.ok) throw new Error(r.status); return r.json(); })
      .then(function (d) {
        if (!d.ok) { say(d.errors.join(' '), 'error'); return; }
        say('Draft saved. Not published yet.', 'ok');
        var bar = $('#apDraftBar'), n = $('#apDraftN'); if (bar && n) { n.textContent = d.draft; bar.hidden = d.draft === 0; }
        if (thenReload) reload();
      })
      .catch(function () { say('Could not save the draft. Check your connection and try again.', 'error'); })
      .then(function () { busy = false; if (again) { again = false; save(true); } });
  }
  if (form) {
    form.addEventListener('input', function (e) {
      if (e.target.type === 'range' || e.target.type === 'color' || e.target.tagName === 'SELECT' || e.target.type === 'checkbox') return;   // handled by change
      clearTimeout(timer); timer = setTimeout(function () { save(true); }, 900);
    });
    form.addEventListener('change', function () { clearTimeout(timer); timer = setTimeout(function () { save(true); }, 150); });
  }
  var refresh = $('#apRefresh');
  if (refresh) refresh.addEventListener('click', function () { clearTimeout(timer); save(true); });

  /* ---- colour fields: picker <-> hex text, clear = default ---- */
  $$('input[type=color][data-color-for]').forEach(function (pick) {
    var txt = document.getElementById(pick.getAttribute('data-color-for'));
    if (!txt) return;
    pick.addEventListener('input', function () { txt.value = pick.value; });
    pick.addEventListener('change', function () { txt.value = pick.value; txt.dispatchEvent(new Event('change', { bubbles: true })); });
    txt.addEventListener('input', function () { if (/^#[0-9a-f]{6}$/i.test(txt.value)) pick.value = txt.value; txt.setAttribute('aria-invalid', txt.value === '' || /^#[0-9a-f]{6}$/i.test(txt.value) ? 'false' : 'true'); });
  });
  $$('[data-color-clear]').forEach(function (b) {
    b.addEventListener('click', function () { var t = document.getElementById(b.getAttribute('data-color-clear')); if (t) { t.value = ''; t.dispatchEvent(new Event('change', { bubbles: true })); } });
  });

  /* ---- homepage sections editor (serialised into #apBlocks) ---- */
  var store = $('#apBlocks'), list = $('#blkList');
  if (store && list) {
    var blocks = [];
    try { blocks = JSON.parse(store.value) || []; } catch (e) { blocks = []; }
    var cats = (AP.categories || []).filter(function (c) { return c.top; });
    var TYPES = { lead: 'Lead story + headlines', grid3: 'Three pictures + headlines', pair: 'Two categories side by side', list: 'Headline list', beats: 'More Beats: several small sections, one card each' };
    function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
    function catSelect(val, i, n) {
      return '<select data-k="cat" data-n="' + n + '" aria-label="Category ' + (n + 1) + ' for section ' + (i + 1) + '"><option value="">Choose…</option>' + cats.map(function (c) {
        return '<option value="' + esc(c.slug) + '"' + (c.slug === val ? ' selected' : '') + '>' + esc(c.name) + '</option>';
      }).join('') + '</select>';
    }
    function commit(reloadNow) {
      store.value = JSON.stringify(blocks);
      store.dispatchEvent(new Event('change', { bubbles: true }));
      if (reloadNow !== false) render();
    }
    function render() {
      list.innerHTML = blocks.map(function (b, i) {
        b.cats = Array.isArray(b.cats) ? b.cats : []; b.ids = (Array.isArray(b.ids) ? b.ids : []).map(function (v) { return parseInt(v, 10); }).filter(function (v) { return v > 0; });   // story ids are whole numbers: anything else in the stored JSON is dropped
        var lim = parseInt(b.limit, 10) || 6;
        return '<li class="blk' + (b.visible ? '' : ' is-off') + '" data-i="' + i + '">' +
          '<div class="blk-head"><b>Section ' + (i + 1) + '</b>' +
          '<span class="row-act">' +
            '<button type="button" data-act="up" title="Move up" aria-label="Move section ' + (i + 1) + ' up"' + (i === 0 ? ' disabled' : '') + '><i class="fa-solid fa-arrow-up" aria-hidden="true"></i></button>' +
            '<button type="button" data-act="down" title="Move down" aria-label="Move section ' + (i + 1) + ' down"' + (i === blocks.length - 1 ? ' disabled' : '') + '><i class="fa-solid fa-arrow-down" aria-hidden="true"></i></button>' +
            '<button type="button" data-act="del" class="del" title="Remove" aria-label="Remove section ' + (i + 1) + '"><i class="fa-solid fa-trash" aria-hidden="true"></i></button>' +
          '</span></div>' +
          '<div class="blk-grid">' +
            '<label>Layout<select data-k="type">' + Object.keys(TYPES).map(function (t) { return '<option value="' + t + '"' + (b.type === t ? ' selected' : '') + '>' + TYPES[t] + '</option>'; }).join('') + '</select></label>' +
            (b.type === 'beats' ? '' : '<label>Category' + catSelect(b.cats[0] || '', i, 0) + '</label>') +
            (b.type === 'pair' ? '<label>Second category' + catSelect(b.cats[1] || '', i, 1) + '</label>' : '') +
            (b.type === 'beats'
              ? '<label>Stories per section<input type="number" min="2" max="6" data-k="limit" value="' + Math.max(2, Math.min(6, lim)) + '"></label>'
              : '<label>Stories<input type="number" min="3" max="12" data-k="limit" value="' + lim + '"></label>' +
                '<label>Stories come from<select data-k="source"><option value="auto"' + (b.source !== 'manual' ? ' selected' : '') + '>Automatic (newest)</option><option value="manual"' + (b.source === 'manual' ? ' selected' : '') + '>Manual (picked)</option></select></label>') +
            '<label>Title <small>(blank = ' + (b.type === 'beats' ? '“More Beats”' : 'category name') + ')</small><input data-k="title" maxlength="60" value="' + esc(b.title || '') + '"></label>' +
          '</div>' +
          (b.type === 'beats' ? '<fieldset class="blk-beats"><legend>Sections <small>(none ticked = every menu category without a section of its own)</small></legend>' + cats.map(function (c) {
              return '<label class="check"><input type="checkbox" data-k="beatcat" value="' + esc(c.slug) + '"' + (b.cats.indexOf(c.slug) >= 0 ? ' checked' : '') + '> ' + esc(c.name) + '</label>';
            }).join('') + '</fieldset>' : '') +
          '<label class="check"><input type="checkbox" data-k="visible"' + (b.visible ? ' checked' : '') + '> Show on the homepage</label>' +
          (b.source === 'manual' ? '<div class="blk-pick"><span class="f-label-above">Picked stories</span><ol class="blk-ids">' + b.ids.map(function (id, k) {
              return '<li><span data-title-for="' + id + '">#' + id + '</span><button type="button" data-act="rm-id" data-k2="' + k + '" aria-label="Remove story #' + id + '"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button></li>';
            }).join('') + '</ol><div class="blk-search"><input type="search" data-k="q" placeholder="Search a headline or type an id" aria-label="Find a story for section ' + (i + 1) + '"><ul class="blk-results" role="listbox"></ul></div></div>' : '') +
          '</li>';
      }).join('');
      // Show titles for picked ids.
      var ids = [].concat.apply([], blocks.map(function (b) { return b.source === 'manual' ? b.ids : []; }));
      if (ids.length) fetch('article-lookup.php?ids=' + ids.join(','), { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (d) {
        (d.items || []).forEach(function (it) { $$('[data-title-for="' + it.id + '"]', list).forEach(function (s) { s.textContent = it.title + (it.status !== 'published' ? ' (not published)' : ''); }); });
      }).catch(function () {});
    }
    list.addEventListener('change', function (e) {
      var li = e.target.closest('.blk'); if (!li) return;
      var b = blocks[+li.getAttribute('data-i')], k = e.target.getAttribute('data-k');
      if (k === 'type') { var was = b.type; b.type = e.target.value; if (b.type === 'beats') { b.cats = []; b.source = 'auto'; b.limit = 3; } else if (b.type !== 'pair') b.cats = was === 'beats' ? [] : b.cats.slice(0, 1); commit(); }
      else if (k === 'beatcat') { var v = e.target.value; b.cats = b.cats.filter(function (x) { return x !== v; }); if (e.target.checked) b.cats.push(v); commit(false); }
      else if (k === 'cat') { b.cats[+e.target.getAttribute('data-n')] = e.target.value; b.cats = b.cats.filter(Boolean); commit(false); }
      else if (k === 'limit') { b.limit = b.type === 'beats' ? Math.max(2, Math.min(6, parseInt(e.target.value, 10) || 3)) : Math.max(3, Math.min(12, parseInt(e.target.value, 10) || 6)); e.target.value = b.limit; commit(false); }
      else if (k === 'source') { b.source = e.target.value; commit(); }
      else if (k === 'visible') { b.visible = e.target.checked; li.classList.toggle('is-off', !b.visible); commit(false); }
      else if (k === 'title') { b.title = e.target.value.trim(); commit(false); }
      e.stopPropagation();
    });
    list.addEventListener('input', function (e) { if (e.target.getAttribute('data-k') !== 'q') e.stopPropagation(); });
    var qt = 0;
    list.addEventListener('input', function (e) {
      if (e.target.getAttribute('data-k') !== 'q') return;
      e.stopPropagation();
      var inp = e.target, res = inp.parentNode.querySelector('.blk-results'), q = inp.value.trim();
      clearTimeout(qt);
      if (q.length < 2) { res.innerHTML = ''; return; }
      qt = setTimeout(function () {
        if (window.__ridhuBlkCtl) { try { window.__ridhuBlkCtl.abort(); } catch (e) {} }
        var ctl = window.AbortController ? new AbortController() : null; window.__ridhuBlkCtl = ctl;
        fetch('article-lookup.php?q=' + encodeURIComponent(q), { credentials: 'same-origin', signal: ctl ? ctl.signal : undefined }).then(function (r) { return r.json(); }).then(function (d) {
          res.innerHTML = (d.items || []).map(function (it) { return '<li><button type="button" data-act="add-id" data-id="' + it.id + '">' + esc(it.title) + ' <small>#' + it.id + ' · ' + esc(it.date) + '</small></button></li>'; }).join('') || '<li class="muted">No published story found.</li>';
        }).catch(function () { res.innerHTML = '<li class="muted">Search failed. Try again.</li>'; });
      }, 300);
    }, true);
    list.addEventListener('click', function (e) {
      var btn = e.target.closest('button[data-act]'); if (!btn) return;
      var li = btn.closest('.blk'), i = +li.getAttribute('data-i'), act = btn.getAttribute('data-act');
      if (act === 'up' && i > 0) { var t = blocks[i - 1]; blocks[i - 1] = blocks[i]; blocks[i] = t; }
      else if (act === 'down' && i < blocks.length - 1) { var u = blocks[i + 1]; blocks[i + 1] = blocks[i]; blocks[i] = u; }
      else if (act === 'del') { if (!confirm('Remove section ' + (i + 1) + ' from the homepage?')) return; blocks.splice(i, 1); }
      else if (act === 'add-id') { var id = +btn.getAttribute('data-id'); if (blocks[i].ids.indexOf(id) < 0 && blocks[i].ids.length < 12) blocks[i].ids.push(id); }
      else if (act === 'rm-id') { blocks[i].ids.splice(+btn.getAttribute('data-k2'), 1); }
      commit();
    });
    var add = $('#blkAdd');
    if (add) add.addEventListener('click', function () {
      blocks.push({ type: 'grid3', cats: [], limit: 6, visible: true, source: 'auto', ids: [], title: '' });
      commit();
      var last = list.lastElementChild; if (last) { var s = last.querySelector('select[data-k=cat]'); if (s) s.focus(); }
    });
    render();
  }
})();
