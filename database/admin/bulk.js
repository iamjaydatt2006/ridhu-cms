/*
 * Bulk selection and actions for admin lists (see includes/bulk.php, bulk-api.php, src/Bulk/).
 *
 * Selection lives in sessionStorage per section, so it survives pagination, sorting and filtering. Rows carry
 * their state tokens (data-states); an action is offered when at least one selected record has a token it applies
 * to. "Select all matching" selects every record matching the current filters on the server (minus rows the user
 * unticks); changing the filters ends that mode. Ids that no longer exist are dropped when the page loads.
 * Jobs run on the server in batches; this script only starts them, shows progress and the per-record report.
 */
(function () {
  'use strict';
  var cfgEl = document.querySelector('script[data-bulk-config]');
  var bar = document.querySelector('[data-bulk-bar]');
  if (!cfgEl || !bar) { return; }
  var cfg = JSON.parse(cfgEl.textContent);
  var KEY = 'ridhu-bulk:' + cfg.resource;
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
  // rows hidden by an in-page filter (e.g. the Messages search) are not part of "this page"
  var boxes = function () { return $$('input.bulk-check').filter(function (b) { return !b.closest('[hidden]'); }); };
  var heads = function () { return $$('input.bulk-all'); };
  var num = function (n) { return Number(n || 0).toLocaleString(); };
  var noun = function (n) { return n === 1 ? cfg.one : cfg.many; };

  function el(tag, attrs, kids) {
    var n = document.createElement(tag);
    Object.keys(attrs || {}).forEach(function (k) {
      if (k === 'text') { n.textContent = attrs[k]; } else if (k === 'cls') { n.className = attrs[k]; } else if (attrs[k] !== null && attrs[k] !== undefined && attrs[k] !== false) { n.setAttribute(k, attrs[k] === true ? '' : attrs[k]); }
    });
    (kids || []).forEach(function (c) { if (c) { n.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); } });
    return n;
  }
  function icon(name) { return el('i', { cls: 'fa-solid ' + name, 'aria-hidden': 'true' }); }

  // ---------------------------------------------------------------- state
  var st;
  try { st = JSON.parse(sessionStorage.getItem(KEY) || 'null'); } catch (e) { st = null; }
  if (!st || typeof st !== 'object') { st = {}; }
  st.ids = st.ids && typeof st.ids === 'object' ? st.ids : {};      // id => state tokens
  st.exclude = st.exclude && typeof st.exclude === 'object' ? st.exclude : {};
  var allStates = null;                                              // server counts for "all matching"
  var notice = '';
  if (st.all && st.sig !== cfg.sig) {                                // filters changed: "all matching" referred to another list
    st.all = false; st.exclude = {};
    notice = 'The filters changed, so “all matching” was cleared. Rows you ticked one by one stay selected.';
  }
  function save() { try { sessionStorage.setItem(KEY, JSON.stringify(st)); } catch (e) {} }
  function count() { return st.all ? Math.max(0, cfg.total - Object.keys(st.exclude).length) : Object.keys(st.ids).length; }
  function onPage() { return boxes().map(function (b) { return b.value; }); }

  // phones: card layouts hide the table header, so offer "select all on this page" above the list as well
  $$('input.bulk-all').forEach(function (h) {
    var table = h.closest('table');
    if (!table || !table.classList.contains('tbl-cards')) { return; }
    var wrap = table.closest('.tbl-wrap') || table;
    var lab = el('label', { cls: 'bulk-mall' }, [el('input', { type: 'checkbox', cls: 'bulk-all' }), 'Select all on this page']);
    wrap.parentNode.insertBefore(lab, wrap);
  });

  // tick the boxes from the stored selection
  boxes().forEach(function (b) {
    var known = st.ids[b.value];
    if (known) { st.ids[b.value] = (b.getAttribute('data-states') || '').split(' '); }     // fresher states from this page
    b.checked = st.all ? !st.exclude[b.value] : !!known;
    row(b);
  });
  save();

  function row(b) { var tr = b.closest('tr, li, .bulk-row'); if (tr) { tr.classList.toggle('bulk-on', b.checked); } }

  // ---------------------------------------------------------------- API
  function api(data) {
    var fd = new FormData();
    Object.keys(data).forEach(function (k) { fd.append(k, typeof data[k] === 'object' ? JSON.stringify(data[k]) : data[k]); });
    return fetch(cfg.api, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF': cfg.csrf, 'Accept': 'application/json' } })
      .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'The server answered with an unexpected response (HTTP ' + r.status + ').' }; }); })
      .catch(function () { return { ok: false, error: 'The connection to the server was lost.' }; });
  }
  function selection() {
    return st.all ? { all: true, filters: cfg.filters, exclude: Object.keys(st.exclude).map(Number) } : { ids: Object.keys(st.ids).map(Number) };
  }

  // drop ids that no longer exist (deleted elsewhere, or no longer visible to this user) and learn their states
  function refresh() {
    var away = Object.keys(st.ids).filter(function (id) { return onPage().indexOf(id) < 0; });
    if (!away.length && !st.all) { return Promise.resolve(); }
    return api({ action: 'summary', resource: cfg.resource, filters: cfg.filters, ids: away }).then(function (d) {
      if (!d.ok) { return; }
      var gone = 0;
      away.forEach(function (id) { if (d.known[id]) { st.ids[id] = d.known[id]; } else { delete st.ids[id]; gone++; } });
      if (st.all) { cfg.total = d.count; allStates = d.states; }
      if (gone) { notice = gone + ' selected ' + noun(gone) + ' no longer exist' + (gone === 1 ? 's' : '') + ' and ' + (gone === 1 ? 'was' : 'were') + ' removed from the selection.'; }
      save();
    });
  }

  // ---------------------------------------------------------------- which actions apply
  function stateCounts() {
    if (st.all && allStates) { return allStates; }
    var c = {};
    Object.keys(st.ids).forEach(function (id) { (st.ids[id] || []).forEach(function (t) { c[t] = (c[t] || 0) + 1; }); });
    return c;
  }
  /** how many selected records an action applies to (null = unknown, e.g. "all matching" before the summary) */
  function applies(a) {
    if (!a.when.length) { return count(); }
    if (st.all && !allStates) { return null; }
    var c = stateCounts(), n = 0;
    if (!st.all) {
      Object.keys(st.ids).forEach(function (id) { if ((st.ids[id] || []).some(function (t) { return a.when.indexOf(t) >= 0; })) { n++; } });
      return n;
    }
    // all matching: upper bound from the token counts (tokens of one kind are exclusive per record, e.g. statuses)
    a.when.forEach(function (t) { n += c[t] || 0; });
    return Math.min(n, count());
  }

  // ---------------------------------------------------------------- toolbar
  var GROUPS = { status: 'Status', edit: 'Edit', flags: 'Options', trash: 'Delete', export: 'Export', other: 'More' };
  function render() {
    var n = count();
    bar.hidden = n === 0 && !notice;
    bar.textContent = '';
    if (notice) {
      bar.appendChild(el('p', { cls: 'bulk-note', role: 'status' }, [icon('fa-circle-info'), notice]));
    }
    if (n === 0) { syncHeads(); return; }
    var head = el('div', { cls: 'bulk-sel' });
    head.appendChild(el('strong', { cls: 'bulk-count', 'aria-live': 'polite', text: num(n) + ' ' + noun(n) + ' selected' }));
    var pageIds = onPage();
    var pageAll = pageIds.length > 0 && pageIds.every(function (id) { return st.all ? !st.exclude[id] : !!st.ids[id]; });
    if (!st.all) {
      var off = Object.keys(st.ids).filter(function (id) { return pageIds.indexOf(id) < 0; }).length;
      if (off) { head.appendChild(el('span', { cls: 'bulk-sub', text: num(off) + ' on other pages or outside these filters' })); }
      if (pageAll && cfg.total > pageIds.length && cfg.total <= cfg.max) {
        head.appendChild(el('button', { type: 'button', cls: 'bulk-link', 'data-bulk-all-matching': true, text: 'Select all ' + num(cfg.total) + ' matching ' + noun(cfg.total) }));
      }
    } else {
      head.appendChild(el('span', { cls: 'bulk-sub', text: 'All ' + noun(2) + ' matching the current filters' }));
      head.appendChild(el('button', { type: 'button', cls: 'bulk-link', 'data-bulk-page-only': true, text: 'Select only this page' }));
    }
    head.appendChild(el('button', { type: 'button', cls: 'bulk-link', 'data-bulk-clear': true }, [icon('fa-xmark'), 'Clear selection']));
    bar.appendChild(head);

    var acts = el('div', { cls: 'bulk-acts', role: 'toolbar', 'aria-label': 'Actions for the selected ' + cfg.many });
    var lastGroup = null;
    cfg.actions.forEach(function (a) {
      var k = applies(a);
      if (k === 0) { return; }
      if (lastGroup !== null && a.group !== lastGroup) { acts.appendChild(el('span', { cls: 'bulk-sep', 'aria-hidden': 'true' })); }
      lastGroup = a.group;
      var b = el('button', { type: 'button', cls: 'btn sm ' + (a.danger ? 'danger' : 'ghost'), 'data-bulk-action': a.key, title: k !== null && k < n ? a.label + ' (applies to ' + num(k) + ' of ' + num(n) + ')' : a.label }, [icon(a.icon), a.label]);
      if (k !== null && k < n) { b.appendChild(el('span', { cls: 'bulk-k', text: num(k) })); }
      acts.appendChild(b);
    });
    bar.appendChild(acts);
    syncHeads();
  }
  function syncHeads() {
    var b = boxes(), on = b.filter(function (x) { return x.checked; }).length;
    heads().forEach(function (h) { h.checked = b.length > 0 && on === b.length; h.indeterminate = on > 0 && on < b.length; h.disabled = b.length === 0; });
  }

  function setBox(b, on) {
    b.checked = on;
    if (st.all) { if (on) { delete st.exclude[b.value]; } else { st.exclude[b.value] = 1; } }
    else if (on) { st.ids[b.value] = (b.getAttribute('data-states') || '').split(' '); }
    else { delete st.ids[b.value]; }
    row(b);
  }
  var last = null;
  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('input.bulk-check');
    if (!b) { return; }
    if (e.shiftKey && last && last !== b) {                         // shift-click: the range in between
      var list = boxes(), i = list.indexOf(last), j = list.indexOf(b);
      list.slice(Math.min(i, j), Math.max(i, j) + 1).forEach(function (x) { setBox(x, b.checked); });
    }
    last = b;
  });
  document.addEventListener('change', function (e) {
    if (e.target.matches('input.bulk-check')) { setBox(e.target, e.target.checked); notice = ''; save(); render(); }
    if (e.target.matches('input.bulk-all')) {
      var on = e.target.checked;
      boxes().forEach(function (b) { setBox(b, on); });
      if (!on && st.all) { st.all = false; st.exclude = {}; }
      notice = ''; save(); render();
    }
  });
  bar.addEventListener('click', function (e) {
    var t = e.target.closest('button');
    if (!t) { return; }
    if (t.hasAttribute('data-bulk-clear')) { st = { ids: {}, exclude: {} }; notice = ''; boxes().forEach(function (b) { b.checked = false; row(b); }); save(); render(); return; }
    if (t.hasAttribute('data-bulk-all-matching')) {
      st.all = true; st.sig = cfg.sig; st.exclude = {}; save(); render();
      api({ action: 'summary', resource: cfg.resource, filters: cfg.filters, ids: [] }).then(function (d) { if (d.ok) { cfg.total = d.count; allStates = d.states; render(); } });
      return;
    }
    if (t.hasAttribute('data-bulk-page-only')) {
      st.all = false; st.exclude = {}; st.ids = {};
      boxes().forEach(function (b) { setBox(b, true); }); save(); render(); return;
    }
    var key = t.getAttribute('data-bulk-action');
    var a = cfg.actions.filter(function (x) { return x.key === key; })[0];
    if (a) { start(a); }
  });

  // ---------------------------------------------------------------- dialogs
  var dlg = el('dialog', { cls: 'bulk-dlg' });   // named by its heading once it has one (openDlg)
  (document.querySelector('.content') || document.body).appendChild(dlg);   // inside .content: the admin form styles apply
  function openDlg(build) {
    dlg.textContent = '';
    var box = el('div', { cls: 'bulk-dlg-box' });
    build(box);
    dlg.appendChild(box);
    if (box.querySelector('#bulkDlgH')) { dlg.setAttribute('aria-labelledby', 'bulkDlgH'); } else { dlg.removeAttribute('aria-labelledby'); }
    if (typeof dlg.showModal === 'function') { if (!dlg.open) { dlg.showModal(); } } else { dlg.setAttribute('open', ''); }
    var f = box.querySelector('input:not([type=hidden]), select, textarea, button.btn:not(.ghost)');
    if (f) { f.focus(); }
  }
  function closeDlg() { if (dlg.open) { dlg.close(); } }

  function start(a) {
    if (a.key === 'export') { return exportCsv(); }
    var n = count(), k = applies(a);
    if (!a.params.length && !a.confirm && !a.typed) { return run(a, {}); }
    openDlg(function (box) {
      var form = el('form', { method: 'dialog', cls: 'bulk-form', novalidate: true });
      form.appendChild(el('h2', { cls: 'bulk-dlg-h', id: 'bulkDlgH' }, [icon(a.icon), a.label]));
      form.appendChild(el('p', { cls: 'bulk-dlg-n', text: num(n) + ' ' + noun(n) + ' selected' + (k !== null && k < n ? '; this applies to ' + num(k) + '. The others are left unchanged and listed in the report.' : '.') }));
      if (a.confirm) { form.appendChild(el('p', { cls: a.danger ? 'bulk-warn' : 'bulk-info', text: a.confirm })); }
      a.params.forEach(function (p) {
        var id = 'bulkP_' + p.name, input;
        if (p.type === 'select') {
          input = el('select', { id: id, name: p.name, required: p.required });
          input.appendChild(el('option', { value: '', text: 'Choose…' }));
          (p.options || []).forEach(function (o) { input.appendChild(el('option', { value: o[0], text: o[1] })); });
        } else {
          input = el('input', { id: id, name: p.name, required: p.required, type: p.type === 'datetime' ? 'datetime-local' : (p.type === 'number' ? 'number' : 'text'),
            min: p.min, max: p.type === 'number' ? p.max : null, maxlength: p.type === 'text' && p.max ? p.max : null, autocomplete: 'off' });
          if (p.type === 'number') { input.value = '0'; }
        }
        var lab = el('label', { cls: 'f-label', 'for': id }, [p.label + (p.required ? '' : ' (optional)'), input]);
        form.appendChild(lab);
        if (p.hint) { form.appendChild(el('p', { cls: 'hint', text: p.hint })); }
      });
      var typed = null;
      if (a.typed) {
        typed = el('input', { id: 'bulkTyped', type: 'text', autocomplete: 'off', spellcheck: 'false', autocapitalize: 'characters' });
        form.appendChild(el('label', { cls: 'f-label', 'for': 'bulkTyped' }, ['Type DELETE to confirm', typed]));
      }
      var err = el('p', { cls: 'bulk-err', role: 'alert' });
      form.appendChild(err);
      var go = el('button', { type: 'submit', cls: 'btn' + (a.danger ? ' danger-solid' : '') }, [icon(a.icon), a.label + ' ' + num(k === null ? n : k) + ' ' + noun(k === null ? n : k)]);
      if (typed) { go.disabled = true; typed.addEventListener('input', function () { go.disabled = typed.value.trim() !== 'DELETE'; }); }
      form.appendChild(el('div', { cls: 'bulk-dlg-act' }, [el('button', { type: 'button', cls: 'btn ghost', 'data-close': true, text: 'Cancel' }), go]));
      form.addEventListener('submit', function (ev) {
        ev.preventDefault();
        if (typed && typed.value.trim() !== 'DELETE') { err.textContent = 'Type DELETE to confirm.'; return; }
        var params = {}, missing = null;
        a.params.forEach(function (p) {
          var v = form.elements[p.name].value.trim();
          if (p.required && v === '' && !missing) { missing = p.label; }
          params[p.name] = v;
        });
        if (missing) { err.textContent = missing + ' is required.'; form.elements[a.params.filter(function (p) { return p.label === missing; })[0].name].focus(); return; }
        run(a, params, err);
      });
      form.querySelector('[data-close]').addEventListener('click', closeDlg);
      box.appendChild(form);
    });
  }

  function exportCsv() {
    var f = el('form', { method: 'post', action: cfg.api, hidden: true });
    [['action', 'export'], ['resource', cfg.resource], ['selection', JSON.stringify(selection())], ['_csrf', cfg.csrf]].forEach(function (p) {
      f.appendChild(el('input', { type: 'hidden', name: p[0], value: p[1] }));
    });
    document.body.appendChild(f);
    f.submit();
    setTimeout(function () { f.remove(); }, 1000);
  }

  // ---------------------------------------------------------------- jobs
  function run(a, params, errEl) {
    var started = function (d) {
      if (!d.ok) {
        if (errEl) { errEl.textContent = d.error; } else { openDlg(function (box) { report(box, a, null, d.error); }); }
        return;
      }
      progress(a, d);
    };
    if (errEl) { errEl.textContent = ''; }
    api({ action: 'start', resource: cfg.resource, bulk_action: a.key, params: params, selection: selection() }).then(started);
  }

  function progress(a, job) {
    var cancelled = false;
    openDlg(function (box) {
      box.appendChild(el('h2', { cls: 'bulk-dlg-h', id: 'bulkDlgH' }, [icon(a.icon), a.label + ': ' + num(job.total) + ' ' + noun(job.total)]));
      box.appendChild(el('progress', { cls: 'bulk-prog', max: job.total, value: 0, 'aria-label': 'Progress' }));
      box.appendChild(el('p', { cls: 'bulk-live', role: 'status', 'aria-live': 'polite', text: 'Starting…' }));
      var stop = el('button', { type: 'button', cls: 'btn ghost' }, [icon('fa-stop'), 'Stop']);
      stop.addEventListener('click', function () { cancelled = true; stop.disabled = true; stop.textContent = 'Stopping…'; });
      box.appendChild(el('div', { cls: 'bulk-dlg-act' }, [stop]));
    });
    dlg.addEventListener('cancel', function block(e) { if (!dlg.querySelector('.bulk-done')) { e.preventDefault(); } });
    var tries = 0;
    var step = function () {
      api({ action: cancelled ? 'cancel' : 'run', job: job.id }).then(function (d) {
        if (!d.ok) {
          if (++tries < 4) { return setTimeout(step, 1500 * tries); }     // a dropped request: the job is on the server, try again
          return openDlg(function (box) { report(box, a, null, d.error + ' The job (#' + job.id + ') is kept on the server; already processed records stay changed.'); });
        }
        tries = 0;
        var p = dlg.querySelector('.bulk-prog'), live = dlg.querySelector('.bulk-live');
        if (p) { p.value = d.done; }
        if (live) { live.textContent = num(d.done) + ' of ' + num(d.total) + ' processed · ' + num(d.succeeded) + ' done · ' + num(d.failed) + ' failed · ' + num(d.skipped) + ' skipped'; }
        if (d.status === 'done' || d.status === 'cancelled') { finished(a, d); return; }
        setTimeout(step, d.busy ? 800 : 0);
      });
    };
    step();
  }

  function finished(a, d) {
    // the selection keeps what still needs attention: records that failed or were skipped
    var keep = {};
    (d.items || []).forEach(function (i) { if (i.status !== 'cancelled') { keep[i.id] = st.ids[i.id] || []; } });
    st = { ids: keep, exclude: {} };
    save();
    openDlg(function (box) { report(box, a, d, null); });
  }

  function report(box, a, d, error) {
    box.appendChild(el('h2', { cls: 'bulk-dlg-h bulk-done', id: 'bulkDlgH' }, [icon(error || (d && d.failed) ? 'fa-triangle-exclamation' : 'fa-circle-check'), a.label + (d && d.status === 'cancelled' ? ': stopped' : ': finished')]));
    if (error) {
      box.appendChild(el('p', { cls: 'bulk-warn', role: 'alert', text: error }));
    } else {
      box.appendChild(el('ul', { cls: 'bulk-counts' }, [
        el('li', { cls: 'ok' }, [el('strong', { text: num(d.succeeded) }), ' done']),
        el('li', { cls: d.failed ? 'bad' : '' }, [el('strong', { text: num(d.failed) }), ' failed']),
        el('li', {}, [el('strong', { text: num(d.skipped) }), ' skipped or not processed'])
      ]));
      if (d.items && d.items.length) {
        var list = el('ol', { cls: 'bulk-report' });
        d.items.forEach(function (i) { list.appendChild(el('li', { cls: 'is-' + i.status }, [el('span', { cls: 'pill ' + (i.status === 'failed' ? 'p-rej' : 'p-draft'), text: i.status }), ' ', i.message])); });
        box.appendChild(list);
        if (d.failed + d.skipped > d.items.length) { box.appendChild(el('p', { cls: 'hint', text: 'The first ' + num(d.items.length) + ' are listed. All of them are in the activity log summary and stay selected.' })); }
        else { box.appendChild(el('p', { cls: 'hint', text: 'These records stay selected so you can deal with them.' })); }
      }
    }
    var acts = [];
    if (d && d.failed > 0) {
      var retry = el('button', { type: 'button', cls: 'btn ghost' }, [icon('fa-rotate-right'), 'Retry ' + num(d.failed) + ' failed']);
      retry.addEventListener('click', function () {
        retry.disabled = true;
        api({ action: 'retry', job: d.id }).then(function (j) { if (j.ok) { progress(a, j); } else { retry.disabled = false; box.appendChild(el('p', { cls: 'bulk-err', role: 'alert', text: j.error })); } });
      });
      acts.push(retry);
    }
    var done = el('button', { type: 'button', cls: 'btn' }, ['Close']);
    done.addEventListener('click', closeDlg);
    acts.push(done);
    box.appendChild(el('div', { cls: 'bulk-dlg-act' }, acts));
    dlg.addEventListener('close', function once() { dlg.removeEventListener('close', once); if (d) { location.reload(); } });
  }

  render();
  refresh().then(render);
})();
