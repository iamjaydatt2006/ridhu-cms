/* Web story editor: a list of pages, a preview of the selected page, and the fields of that page.
 * The pages are kept as one JSON list in #se-json; the server checks and cleans every field again on save. */
(function () {
  'use strict';
  var root = document.getElementById('se');
  if (!root) { return; }
  var cfg = JSON.parse(root.dataset.cfg || '{}');
  var form = document.getElementById('se-form');
  var out = document.getElementById('se-json');
  var listEl = document.getElementById('se-pages');
  var prev = document.getElementById('se-prev');
  var fields = document.getElementById('se-fields');
  var countEl = document.getElementById('se-count');
  var atWrap = document.getElementById('se-at-wrap');
  var pages = [];
  var sel = 0;
  try { pages = JSON.parse(out.value) || []; } catch (e) { pages = []; }
  var live = root.dataset.live === '1';

  var MEDIA = { 'se-bg': 'bg', 'se-poster': 'bg_poster', 'se-img': 'image' };
  function uid() { return 'page-' + Math.random().toString(36).slice(2, 8); }
  function blank() {
    var d = new Date(); var pad = function (n) { return String(n).padStart(2, '0'); };
    return { id: uid(), layout: 'bottom', bg_type: 'image', bg: '', bg_alt: '', bg_poster: '', bg_color: '#111111', heading: '', body: '', caption: '', source: '', image: '', image_alt: '',
      cta_label: '', cta_url: '', anim: '', audio: '', advance: 0, captions: '', at: live ? d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()) + 'T' + pad(d.getHours()) + ':' + pad(d.getMinutes()) : '' };
  }
  function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
  function label(p, i) { return p.heading || p.body.slice(0, 40) || (p.bg_type === 'video' ? 'Video page' : 'Page ' + (i + 1)); }
  function bgThumb(p) { return p.bg_type === 'image' ? p.bg : p.bg_type === 'video' ? p.bg_poster : ''; }

  function renderList() {
    listEl.innerHTML = '';
    pages.forEach(function (p, i) {
      var li = document.createElement('li');
      var b = document.createElement('button');
      b.type = 'button'; b.className = 'se-thumb' + (i === sel ? ' is-sel' : '');
      if (i === sel) { b.setAttribute('aria-current', 'true'); }
      var t = bgThumb(p);
      b.innerHTML = '<span class="se-n"><span class="sr-only">Page </span>' + (i + 1) + '</span>' + (t ? '<img src="' + esc(t) + '" alt="" loading="lazy">' : '<span class="se-img" style="background:' + esc(p.bg_color || '#111') + '"></span>') +
        '<span class="se-t">' + esc(label(p, i)) + '</span>';
      b.addEventListener('click', function () { select(i); });
      li.appendChild(b); listEl.appendChild(li);
    });
    countEl.textContent = pages.length + (pages.length === 1 ? ' page' : ' pages') + ' (maximum ' + cfg.max + ')';
  }

  function renderPreview() {
    var p = pages[sel];
    if (!p) { prev.innerHTML = '<p class="se-empty">Add a page to begin.</p>'; return; }
    var bg = '';
    if (p.bg_type === 'image' && p.bg) { bg = '<img class="se-bgimg" src="' + esc(p.bg) + '" alt="">'; }
    else if (p.bg_type === 'video') { bg = p.bg_poster ? '<img class="se-bgimg" src="' + esc(p.bg_poster) + '" alt=""><span class="se-vid">Video</span>' : '<span class="se-vid">Video: add a poster</span>'; }
    var h = '<div class="se-bg" style="background:' + esc(p.bg_type === 'color' ? p.bg_color : '#111') + '">' + bg + '</div>';
    if (p.layout !== 'photo' && (p.heading || p.body || p.image || (sel === 0 && cfg.kicker))) {
      h += '<div class="se-lay se-lay-' + esc(p.layout) + '"><div class="se-panel' + (p.layout === 'quote' ? ' se-quote' : '') + '">' +
        (sel === 0 && cfg.kicker ? '<span class="se-kick" style="background:' + esc(cfg.accent) + '">' + esc(cfg.kicker) + '</span>' : '') +
        (p.heading ? '<div class="se-h">' + esc(p.heading) + '</div>' : '') +
        (p.image ? '<img class="se-fg" src="' + esc(p.image) + '" alt="">' : '') + (p.caption ? '<div class="se-cap">' + esc(p.caption) + '</div>' : '') +
        (p.body ? '<div class="se-p">' + esc(p.body).replace(/\n/g, '<br>') + '</div>' : '') + (p.source ? '<div class="se-src">' + esc(p.source) + '</div>' : '') + '</div></div>';
    }
    if (p.cta_label && p.cta_url) { h += '<div class="se-cta">' + esc(p.cta_label) + '</div>'; }
    prev.innerHTML = h;
  }

  function fill() {
    var p = pages[sel];
    document.getElementById('se-n').textContent = p ? sel + 1 : '–';
    fields.hidden = !p;
    if (!p) { return; }
    Array.prototype.forEach.call(fields.querySelectorAll('[data-k]'), function (el) { var v = p[el.dataset.k]; el.value = v == null ? '' : v; });
    Object.keys(MEDIA).forEach(function (id) { document.getElementById(id).value = p[MEDIA[id]] || ''; });
    Array.prototype.forEach.call(fields.querySelectorAll('input[name=se_bgt]'), function (r) { r.checked = r.value === p.bg_type; });
    syncBg();
    atWrap.hidden = document.getElementById('se-live').value === 'off';
    var c = document.getElementById('se-cnt'); c.textContent = p.body.length + ' / 400 characters';
  }
  function syncBg() {
    var p = pages[sel]; if (!p) { return; }
    Array.prototype.forEach.call(fields.querySelectorAll('[data-show]'), function (el) { el.hidden = el.dataset.show.split(',').indexOf(p.bg_type) < 0; });
  }
  function select(i) { sel = Math.max(0, Math.min(pages.length - 1, i)); renderList(); fill(); renderPreview(); }
  function all() { renderList(); fill(); renderPreview(); }

  fields.addEventListener('input', function (e) {
    var p = pages[sel]; if (!p) { return; }
    var el = e.target;
    var k = el.dataset && el.dataset.k;
    if (el.id && MEDIA[el.id]) { k = MEDIA[el.id]; }
    if (el.name === 'se_bgt') { return; }
    if (!k) { return; }
    p[k] = k === 'advance' ? Math.max(0, Math.min(60, parseInt(el.value, 10) || 0)) : el.value;
    if (k === 'body') { document.getElementById('se-cnt').textContent = p.body.length + ' / 400 characters'; }
    renderPreview();
    if (['heading', 'body', 'bg', 'bg_poster', 'bg_color'].indexOf(k) >= 0) { renderList(); }
  });
  fields.addEventListener('change', function (e) {
    var p = pages[sel]; if (!p) { return; }
    if (e.target.name === 'se_bgt') { p.bg_type = e.target.value; syncBg(); renderPreview(); renderList(); }
  });

  document.getElementById('se-add').addEventListener('click', function () {
    if (pages.length >= cfg.max) { alert('A story can have at most ' + cfg.max + ' pages.'); return; }
    pages.splice(sel + 1, 0, blank()); select(sel + 1);
    var h = fields.querySelector('[data-k=heading]'); if (h) { h.focus(); }
  });
  document.getElementById('se-dup').addEventListener('click', function () {
    var p = pages[sel]; if (!p || pages.length >= cfg.max) { return; }
    var c = JSON.parse(JSON.stringify(p)); c.id = uid(); pages.splice(sel + 1, 0, c); select(sel + 1);
  });
  document.getElementById('se-del').addEventListener('click', function () {
    if (!pages[sel] || !confirm('Delete page ' + (sel + 1) + '?')) { return; }
    pages.splice(sel, 1); select(Math.min(sel, pages.length - 1)); if (!pages.length) { all(); }
  });
  document.getElementById('se-up').addEventListener('click', function () { if (sel > 0) { var t = pages[sel]; pages[sel] = pages[sel - 1]; pages[sel - 1] = t; select(sel - 1); } });
  document.getElementById('se-down').addEventListener('click', function () { if (sel < pages.length - 1) { var t = pages[sel]; pages[sel] = pages[sel + 1]; pages[sel + 1] = t; select(sel + 1); } });
  document.getElementById('se-live').addEventListener('change', function () { live = this.value !== 'off'; atWrap.hidden = !live; });
  var tpl = form.querySelector('select[name=template]');
  function applyTpl() { var t = (cfg.templates || {})[tpl.value]; if (t) { cfg.accent = t.accent; cfg.kicker = t.kicker; } renderPreview(); }
  if (tpl) { tpl.addEventListener('change', applyTpl); applyTpl(); }

  form.addEventListener('submit', function () { out.value = JSON.stringify(pages); });
  if (!pages.length) { pages.push(blank()); }
  var err = document.getElementById('se-errors'); if (err) { err.focus(); }
  all();
})();
