/* Web story editor: pages on the left, a 9:16 canvas in the middle, properties on the right.
 * The story is one JSON list of pages (version 2: a background plus elements with positions in percent).
 * The server cleans and checks every field again; this script never produces markup for the public page. */
(function () {
  'use strict';
  var root = document.getElementById('se');
  if (!root) { return; }
  var cfg = JSON.parse(root.dataset.cfg || '{}');
  var form = document.getElementById('se-form');
  var out = document.getElementById('se-json');
  var canvas = document.getElementById('se-canvas');
  var props = document.getElementById('se-props');
  var listEl = document.getElementById('se-pages');
  var msg = document.getElementById('se-msg');
  var warnEl = document.getElementById('se-warn');
  var CSRF = (document.querySelector('meta[name="admin-csrf"]') || {}).content || '';
  var H = 16 / 9;                                   // canvas height = 16/9 of its width
  var ANIM_CSS = { 'fade-in': 1, 'fly-in-bottom': 1, 'fly-in-left': 1, 'fly-in-right': 1, 'fly-in-top': 1, 'scale-fade-up': 1, 'pulse': 1 };

  var S = { pages: [], sel: 0, el: null, play: false, live: root.dataset.live === '1', dirty: false, id: cfg.id || 0 };
  var past = [], future = [], last = '';

  /* ---------- helpers ---------- */
  function uid(p) { return p + '-' + Math.random().toString(36).slice(2, 7); }
  function clamp(v, a, b) { v = parseFloat(v); if (isNaN(v)) { v = a; } return Math.max(a, Math.min(b, v)); }
  function r1(v) { return Math.round(v * 10) / 10; }
  function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
  function el(tag, attrs, kids) {
    var n = document.createElement(tag);
    Object.keys(attrs || {}).forEach(function (k) {
      if (k === 'class') { n.className = attrs[k]; } else if (k === 'text') { n.textContent = attrs[k]; } else if (k.indexOf('on') === 0) { n.addEventListener(k.slice(2), attrs[k]); }
      else if (attrs[k] !== false && attrs[k] != null) { n.setAttribute(k, attrs[k] === true ? '' : attrs[k]); }
    });
    (kids || []).forEach(function (c) { if (c) { n.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); } });
    return n;
  }
  function say(t, bad) { msg.textContent = t; msg.className = 'muted' + (bad ? ' se-bad' : ''); }
  function page() { return S.pages[S.sel]; }
  function selEl() { var p = page(); if (!p || !S.el) { return null; } for (var i = 0; i < p.elements.length; i++) { if (p.elements[i].id === S.el) { return p.elements[i]; } } return null; }

  /* ---------- model ---------- */
  function newPage(elements, bg) {
    return { v: 2, id: uid('page'), bg: Object.assign({ type: 'color', color: '#111111', src: '', alt: '', poster: '', captions: '', focal: [50, 50], decorative: false }, bg || {}),
      duration: 0, audio: '', cta: { label: '', url: '' }, at: nowLocal(), elements: elements || [] };
  }
  function nowLocal() {
    if (!S.live) { return ''; }
    var d = new Date(), p = function (n) { return String(n).padStart(2, '0'); };
    return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate()) + 'T' + p(d.getHours()) + ':' + p(d.getMinutes());
  }
  function newEl(type, o) {
    var base = { id: uid('el'), type: type, x: 10, y: 10, w: 50, h: 20, rot: 0, opacity: 1, anim: '', anim_dur: 0.6, anim_delay: 0, link: '' };
    var by = {
      text: { text: 'Your text', size: 6, weight: 600, color: '#ffffff', align: 'left', bg: '', bg_opacity: 0.78, heading: false, italic: false, upper: false },
      image: { src: '', alt: '', caption: '', credit: '', decorative: false, focal: [50, 50], fit: 'cover', radius: 0 },
      shape: { shape: 'rect', fill: '#1a3e8c', radius: 0 },
      video: { src: '', poster: '', captions: '', alt: '', loop: true }
    };
    return Object.assign(base, by[type], o || {});
  }
  function accent() { var t = cfg.templates && cfg.templates[(form.querySelector('select[name=template]') || {}).value]; return t ? t.accent : '#1a3e8c'; }

  var TEMPLATES = [
    ['Blank', function () { return newPage([]); }],
    ['Cover', function () { return newPage([
      newEl('shape', { x: 0, y: 55, w: 100, h: 45, fill: '#000000', opacity: 0.7 }),
      newEl('text', { text: 'Headline of the story', x: 6, y: 60, w: 88, h: 22, size: 9, weight: 700, heading: true, anim: 'fly-in-bottom' }),
      newEl('text', { text: 'A short line that tells readers what they will see.', x: 6, y: 83, w: 88, h: 10, size: 4.4, weight: 400 })], { type: 'image' }); }],
    ['Title and text', function () { return newPage([
      newEl('text', { text: 'Heading', x: 8, y: 12, w: 84, h: 12, size: 8, weight: 700, heading: true }),
      newEl('text', { text: 'Write two or three short sentences here.', x: 8, y: 28, w: 84, h: 40, size: 5, weight: 400 })], { type: 'color', color: accent() }); }],
    ['Photo and caption', function () { return newPage([
      newEl('text', { text: 'Caption for the photo', x: 5, y: 82, w: 90, h: 12, size: 4.6, weight: 400, bg: '#000000', bg_opacity: 0.72 })], { type: 'image' }); }],
    ['Photo and text', function () { return newPage([
      newEl('image', { x: 0, y: 0, w: 100, h: 52 }),
      newEl('text', { text: 'Heading', x: 6, y: 56, w: 88, h: 10, size: 7, weight: 700, heading: true }),
      newEl('text', { text: 'Text under the photo.', x: 6, y: 68, w: 88, h: 24, size: 4.8, weight: 400 })], { type: 'color', color: '#111111' }); }],
    ['Quote', function () { return newPage([
      newEl('shape', { x: 8, y: 26, w: 1.6, h: 40, fill: '#ffffff' }),
      newEl('text', { text: '“A quote that stays with the reader.”', x: 12, y: 26, w: 80, h: 32, size: 7, weight: 600, italic: false, anim: 'fade-in' }),
      newEl('text', { text: 'Name, role', x: 12, y: 60, w: 80, h: 6, size: 4, weight: 400, color: '#d4d4d4' })], { type: 'color', color: accent() }); }],
    ['Number', function () { return newPage([
      newEl('text', { text: '72%', x: 6, y: 25, w: 88, h: 24, size: 16, weight: 700, align: 'center', anim: 'scale-fade-up' }),
      newEl('text', { text: 'What the number means', x: 10, y: 52, w: 80, h: 14, size: 5.5, weight: 400, align: 'center' })], { type: 'color', color: accent() }); }],
    ['Video', function () { return newPage([
      newEl('text', { text: 'Watch', x: 6, y: 82, w: 88, h: 10, size: 6, weight: 700, bg: '#000000', bg_opacity: 0.72, heading: true })], { type: 'video' }); }],
    ['Call to action', function () { var p = newPage([
      newEl('text', { text: 'Read the full report', x: 8, y: 30, w: 84, h: 16, size: 8, weight: 700, heading: true, align: 'center' }),
      newEl('text', { text: 'Tap the button below to continue.', x: 10, y: 50, w: 80, h: 10, size: 4.6, weight: 400, align: 'center' })], { type: 'color', color: '#111111' }); p.cta = { label: 'Read more', url: '' }; return p; }]
  ];

  /* ---------- history ---------- */
  function snap() { return JSON.stringify({ p: S.pages, s: S.sel, e: S.el }); }
  function commit() {
    var now = snap();
    if (now === last) { return; }
    past.push(last); if (past.length > 100) { past.shift(); }
    future = []; last = now; S.dirty = true; buttons();
  }
  function restore(str) { var o = JSON.parse(str); S.pages = o.p; S.sel = Math.min(o.s, Math.max(0, o.p.length - 1)); S.el = o.e; }
  function undo() { if (!past.length) { return; } future.push(last); last = past.pop(); restore(last); S.dirty = true; all(); buttons(); say('Undone.'); }
  function redo() { if (!future.length) { return; } past.push(last); last = future.pop(); restore(last); S.dirty = true; all(); buttons(); say('Redone.'); }
  function buttons() { document.getElementById('se-undo').disabled = !past.length; document.getElementById('se-redo').disabled = !future.length; }
  var timer = 0;
  function later() { clearTimeout(timer); timer = setTimeout(commit, 500); }

  /* ---------- drawing a page (canvas, thumbnails) ---------- */
  function fontPx(e, W) { return (e.size / 100) * W; }
  function rgba(hex, a) { var n = parseInt(hex.slice(1), 16); return 'rgba(' + (n >> 16 & 255) + ',' + (n >> 8 & 255) + ',' + (n & 255) + ',' + a + ')'; }
  function drawEl(e, W, interactive) {
    var n = el('div', { class: 'se-e se-t-' + e.type + (interactive && e.id === S.el ? ' is-sel' : '') + (S.play && e.anim && ANIM_CSS[e.anim] ? ' se-a-' + e.anim : ''), 'data-id': e.id });
    var st = n.style;
    st.left = e.x + '%'; st.top = e.y + '%'; st.width = e.w + '%'; st.height = e.h + '%';
    if (e.rot) { st.transform = 'rotate(' + e.rot + 'deg)'; }
    if (e.opacity < 1) { st.opacity = e.opacity; }
    if (S.play && e.anim) { st.animationDuration = e.anim_dur + 's'; st.animationDelay = e.anim_delay + 's'; }
    if (e.type === 'text') {
      var t = el('div', { class: 'se-txt' });
      t.textContent = e.text;
      t.style.fontSize = fontPx(e, W) + 'px'; t.style.fontWeight = e.weight; t.style.color = e.color; t.style.textAlign = e.align;
      t.style.padding = (W * 0.015) + 'px';
      if (e.bg) { t.style.backgroundColor = rgba(e.bg, e.bg_opacity); }
      if (e.italic) { t.style.fontStyle = 'italic'; } if (e.upper) { t.style.textTransform = 'uppercase'; }
      n.appendChild(t);
    } else if (e.type === 'image') {
      if (e.src) { var im = el('img', { src: e.src, alt: '', draggable: 'false' }); im.style.objectFit = e.fit; im.style.objectPosition = e.focal[0] + '% ' + e.focal[1] + '%'; if (e.radius) { n.style.borderRadius = e.radius + '%'; } n.appendChild(im); }
      else { n.appendChild(el('span', { class: 'se-ph', text: 'Choose a photo' })); }
    } else if (e.type === 'shape') {
      st.backgroundColor = e.fill; if (e.shape === 'ellipse') { st.borderRadius = '50%'; } else if (e.radius) { st.borderRadius = e.radius + '%'; }
    } else if (e.type === 'video') {
      if (e.poster) { var pv = el('img', { src: e.poster, alt: '', draggable: 'false' }); n.appendChild(pv); }
      n.appendChild(el('span', { class: 'se-ph', text: e.src ? 'Video' : 'Choose a video' }));
    }
    return n;
  }
  function drawPage(host, p, W, interactive) {
    host.innerHTML = '';
    var bg = el('div', { class: 'se-bg' });
    if (p.bg.type === 'color') { bg.style.backgroundColor = p.bg.color; }
    else {
      bg.style.backgroundColor = '#111';
      var src = p.bg.type === 'image' ? p.bg.src : p.bg.poster;
      if (src) { var im = el('img', { src: src, alt: '', draggable: 'false' }); im.style.objectPosition = p.bg.focal[0] + '% ' + p.bg.focal[1] + '%'; bg.appendChild(im); }
      if (p.bg.type === 'video') { bg.appendChild(el('span', { class: 'se-ph', text: p.bg.src ? 'Video background' : 'Choose a video' })); }
    }
    host.appendChild(bg);
    p.elements.forEach(function (e) {
      var n = drawEl(e, W, interactive);
      if (interactive && !S.play) {
        n.tabIndex = 0; n.setAttribute('role', 'button');
        n.setAttribute('aria-label', e.type + (e.type === 'text' ? ': ' + String(e.text || '').replace(/\s+/g, ' ').trim() : '') + (e.id === S.el ? ' (selected)' : ''));   // the whole visible text is part of the name (WCAG 2.5.3)
        if (e.id === S.el) { addHandles(n); }
      }
      host.appendChild(n);
    });
    if (p.cta && p.cta.label && p.cta.url) { host.appendChild(el('div', { class: 'se-cta', text: p.cta.label })); }
  }
  function addHandles(n) {
    ['n', 'ne', 'e', 'se', 's', 'sw', 'w', 'nw'].forEach(function (d) { n.appendChild(el('span', { class: 'se-h se-h-' + d, 'data-h': d, 'aria-hidden': 'true' })); });
  }
  function canvasW() { return canvas.clientWidth || 300; }

  /* ---------- screens ---------- */
  function renderList() {
    listEl.innerHTML = '';
    S.pages.forEach(function (p, i) {
      var li = el('li', { class: 'se-pg' + (i === S.sel ? ' is-sel' : ''), draggable: 'true', 'data-i': i });
      var b = el('button', { type: 'button', class: 'se-thumb', onclick: function () { selectPage(i); } }, [
        el('span', { class: 'se-n' }, [el('span', { class: 'sr-only', text: 'Page ' }), String(i + 1)])]);
      if (i === S.sel) { b.setAttribute('aria-current', 'true'); }
      var mini = el('span', { class: 'se-mini' }); b.appendChild(mini);
      drawPage(mini, p, 54, false);
      b.appendChild(el('span', { class: 'sr-only', text: summary(p) }));
      li.appendChild(b);
      li.addEventListener('dragstart', function (ev) { ev.dataTransfer.setData('text/plain', String(i)); ev.dataTransfer.effectAllowed = 'move'; li.classList.add('is-drag'); });
      li.addEventListener('dragend', function () { li.classList.remove('is-drag'); });
      li.addEventListener('dragover', function (ev) { ev.preventDefault(); li.classList.add('is-over'); });
      li.addEventListener('dragleave', function () { li.classList.remove('is-over'); });
      li.addEventListener('drop', function (ev) {
        ev.preventDefault(); li.classList.remove('is-over');
        var from = parseInt(ev.dataTransfer.getData('text/plain'), 10), to = i;
        if (isNaN(from) || from === to) { return; }
        var m = S.pages.splice(from, 1)[0]; S.pages.splice(to, 0, m); S.sel = to; commit(); all(); say('Page moved to position ' + (to + 1) + '.');
      });
      listEl.appendChild(li);
    });
    document.getElementById('se-count').textContent = '(' + S.pages.length + ' of ' + cfg.max + ')';
  }
  function summary(p) { var t = p.elements.filter(function (e) { return e.type === 'text'; })[0]; return t ? t.text.slice(0, 40) : (p.bg.type === 'color' ? 'colour page' : p.bg.type + ' page'); }

  function renderCanvas() {
    var p = page();
    canvas.classList.toggle('is-play', S.play);
    if (!p) { canvas.innerHTML = '<p class="se-empty">Add a page to begin.</p>'; return; }
    drawPage(canvas, p, canvasW(), true);
    checkFit();
  }
  function checkFit() {
    var bad = [];
    Array.prototype.forEach.call(canvas.querySelectorAll('.se-t-text'), function (n) {
      var t = n.firstChild, over = t && t.scrollHeight > n.clientHeight + 2;
      n.classList.toggle('is-over', !!over);
      if (over) { bad.push(n.dataset.id); }
    });
    var p = page(), missing = 0;
    if (p) {
      p.elements.forEach(function (e) { if (e.type === 'image' && e.src && !e.alt && !e.decorative) { missing++; } });
      if (p.bg.type === 'image' && p.bg.src && !p.bg.alt && !p.bg.decorative) { missing++; }
    }
    var m = [];
    if (bad.length) { m.push(bad.length + ' text box' + (bad.length > 1 ? 'es are' : ' is') + ' too small: the text is cut off (red outline).'); }
    if (missing) { m.push(missing + ' photo' + (missing > 1 ? 's need' : ' needs') + ' alternative text.'); }
    warnEl.textContent = m.join(' ');
  }

  function all() { renderList(); renderCanvas(); renderProps(); }
  function selectPage(i) { S.sel = Math.max(0, Math.min(S.pages.length - 1, i)); S.el = null; S.play = false; document.getElementById('se-playpage').setAttribute('aria-pressed', 'false'); all(); }
  function selectEl(id) { S.el = id; renderCanvas(); renderProps(); }

  /* ---------- properties panel ---------- */
  function lab(text, input, cls) { return el('label', { class: 'f-label' + (cls ? ' ' + cls : '') }, [text, input]); }
  function inp(type, val, on, attrs) {
    var n = el('input', Object.assign({ type: type }, attrs || {})); n.value = val == null ? '' : val;
    n.addEventListener('input', function () { on(n.value, n); }); n.addEventListener('change', commit);
    return n;
  }
  function numF(label, get, set, min, max, step) {
    return lab(label, inp('number', get(), function (v) { if (v === '') { return; } set(clamp(v, min, max)); renderCanvasKeep(); later(); }, { min: min, max: max, step: step || 1 }), 'se-num');
  }
  function selectF(label, opts, get, set) {
    var s = el('select'); Object.keys(opts).forEach(function (k) { var o = el('option', { value: k, text: opts[k] }); if (String(get()) === k) { o.selected = true; } s.appendChild(o); });
    s.addEventListener('change', function () { set(s.value); renderCanvasKeep(); commit(); });
    return lab(label, s);
  }
  function checkF(label, get, set, rerender) {
    var c = el('input', { type: 'checkbox' }); c.checked = !!get();
    c.addEventListener('change', function () { set(c.checked); commit(); if (rerender) { all(); } else { renderCanvasKeep(); } });
    return el('label', { class: 'ep-check' }, [c, ' ' + label]);
  }
  function textF(label, get, set, attrs, multi) {
    var n = multi ? el('textarea', Object.assign({ rows: 3 }, attrs || {})) : el('input', Object.assign({ type: 'text' }, attrs || {}));
    n.value = get() || '';
    n.addEventListener('input', function () { set(n.value); renderCanvasKeep(); later(); }); n.addEventListener('change', commit);
    return lab(label, n);
  }
  function colorF(label, get, set) {
    var n = el('input', { type: 'color' }); n.value = get(); n.addEventListener('input', function () { set(n.value); renderCanvasKeep(); later(); }); n.addEventListener('change', commit);
    return lab(label, n, 'se-color');
  }
  function renderCanvasKeep() { var f = document.activeElement; renderCanvas(); renderThumb(); if (f && f !== document.body && document.contains(f)) { try { f.focus({ preventScroll: true }); } catch (x) {} } }
  function renderThumb() { var li = listEl.children[S.sel]; if (!li) { return; } var mini = li.querySelector('.se-mini'); if (mini) { drawPage(mini, page(), 54, false); } }

  function upload(kind, file, extra) {
    var fd = new FormData(); fd.append('file', file); fd.append('kind', kind); fd.append('_csrf', CSRF);
    Object.keys(extra || {}).forEach(function (k) { fd.append(k, extra[k]); });
    say('Uploading…');
    return fetch(cfg.mediaEndpoint, { method: 'POST', credentials: 'same-origin', headers: { 'X-CSRF': CSRF }, body: fd })
      .then(function (r) { return r.json().catch(function () { return { ok: false, error: { message: 'The server sent an unexpected answer.' } }; }); })
      .then(function (d) { if (!d.ok) { say(d.error && d.error.message || 'Upload failed.', true); throw new Error('upload'); } say((d.warnings && d.warnings.length ? d.warnings.join(' ') : 'Uploaded.'), !!(d.warnings && d.warnings.length)); return d; });
  }
  /* A media field: address, Media library, Upload. onSet(url, extra) runs after a choice. */
  function mediaF(label, kind, get, set, opt) {
    opt = opt || {};
    var input = el('input', { type: 'text', maxlength: '255', placeholder: kind === 'image' ? 'Pick or upload' : 'https://… or upload' }); input.value = get() || '';
    input.addEventListener('input', function () { set(input.value, {}); renderCanvasKeep(); later(); }); input.addEventListener('change', commit);
    var file = el('input', { type: 'file', accept: kind === 'video' ? 'video/mp4,video/webm' : kind === 'captions' ? '.vtt,text/vtt' : 'image/jpeg,image/png,image/gif,image/webp', hidden: true, 'aria-label': 'Upload ' + label });
    var row = el('div', { class: 'se-media' }, [input]);
    if (kind === 'image') {
      row.appendChild(el('button', { type: 'button', class: 'btn sm', onclick: function () { if (window.RidhuMediaPicker) { window.RidhuMediaPicker(function (url, alt) { input.value = url; set(url, { alt: alt || '' }); commit(); all(); }, { current: input.value }); } } }, [el('i', { class: 'fa-solid fa-images', 'aria-hidden': 'true' }), 'Media']));
    }
    row.appendChild(el('button', { type: 'button', class: 'btn sm ghost', onclick: function () { file.click(); } }, [el('i', { class: 'fa-solid fa-upload', 'aria-hidden': 'true' }), 'Upload']));
    file.addEventListener('change', function () {
      var f = file.files && file.files[0]; if (!f) { return; }
      upload(kind, f, opt.crop ? { crop: opt.crop } : {}).then(function (d) { input.value = d.url; set(d.url, d); commit(); all(); }).catch(function () {}).then(function () { file.value = ''; });
    });
    row.appendChild(file);
    return el('div', { class: 'f-label' }, [label, row]);
  }
  function focalF(get, set, srcGet) {
    var f = get();
    var box = el('div', { class: 'se-focal', role: 'group', 'aria-label': 'Focus point' });
    var pic = el('div', { class: 'se-focal-pic' });
    var src = srcGet();
    if (src) { pic.style.backgroundImage = 'url("' + src.replace(/"/g, '%22') + '")'; }
    var dot = el('span', { class: 'se-focal-dot' }); dot.style.left = f[0] + '%'; dot.style.top = f[1] + '%'; pic.appendChild(dot);
    pic.addEventListener('click', function (ev) { var r = pic.getBoundingClientRect(); var v = [Math.round((ev.clientX - r.left) / r.width * 100), Math.round((ev.clientY - r.top) / r.height * 100)]; set(v); commit(); renderProps(); renderCanvasKeep(); });
    box.appendChild(pic);
    box.appendChild(numF('Focus left to right (%)', function () { return get()[0]; }, function (v) { var a = get(); set([v, a[1]]); }, 0, 100));
    box.appendChild(numF('Focus top to bottom (%)', function () { return get()[1]; }, function (v) { var a = get(); set([a[0], v]); }, 0, 100));
    box.appendChild(el('p', { class: 'hint', text: 'The point that stays in view when the photo is cropped. Click the preview to set it.' }));
    return box;
  }

  function pageProps() {
    var p = page(), box = el('div', { class: 'se-pp' });
    box.appendChild(el('h3', { class: 'se-sub', text: 'Page ' + (S.sel + 1) + ' background' }));
    box.appendChild(selectF('Background', { color: 'Colour', image: 'Photo', video: 'Video' }, function () { return p.bg.type; }, function (v) { p.bg.type = v; commit(); all(); }));
    if (p.bg.type === 'color') { box.appendChild(colorF('Colour', function () { return p.bg.color; }, function (v) { p.bg.color = v; })); }
    if (p.bg.type === 'image') {
      box.appendChild(mediaF('Background photo', 'image', function () { return p.bg.src; }, function (u, d) { p.bg.src = u; if (d && d.alt && !p.bg.alt) { p.bg.alt = d.alt; } }, { crop: '9:16' }));
      box.appendChild(textF('Alternative text (what the photo shows)', function () { return p.bg.alt; }, function (v) { p.bg.alt = v; }, { maxlength: '255' }));
      box.appendChild(checkF('This photo is only decoration', function () { return p.bg.decorative; }, function (v) { p.bg.decorative = v; }));
      box.appendChild(focalF(function () { return p.bg.focal; }, function (v) { p.bg.focal = v; }, function () { return p.bg.src; }));
    }
    if (p.bg.type === 'video') {
      box.appendChild(mediaF('Background video (.mp4 or .webm)', 'video', function () { return p.bg.src; }, function (u, d) { p.bg.src = u; if (d && d.poster) { p.bg.poster = d.poster; } }));
      box.appendChild(mediaF('Video poster image', 'image', function () { return p.bg.poster; }, function (u) { p.bg.poster = u; }, { crop: '9:16' }));
      box.appendChild(mediaF('Captions (.vtt)', 'captions', function () { return p.bg.captions; }, function (u) { p.bg.captions = u; }));
      box.appendChild(textF('Description of the video', function () { return p.bg.alt; }, function (v) { p.bg.alt = v; }, { maxlength: '255' }));
    }
    box.appendChild(el('h3', { class: 'se-sub', text: 'Timing, sound and button' }));
    box.appendChild(numF('Move on by itself after (seconds, 0 = on tap)', function () { return p.duration; }, function (v) { p.duration = Math.round(v); }, 0, 60));
    box.appendChild(textF('Sound for this page (.mp3 address)', function () { return p.audio; }, function (v) { p.audio = v; }, { maxlength: '255' }));
    box.appendChild(textF('Page button label', function () { return p.cta.label; }, function (v) { p.cta.label = v; }, { maxlength: '40', placeholder: 'e.g. Read the report' }));
    box.appendChild(textF('Page button link', function () { return p.cta.url; }, function (v) { p.cta.url = v; }, { maxlength: '255', placeholder: 'https://…' }));
    if (S.live || document.getElementById('se-live') && document.getElementById('se-live').value !== 'off') {
      box.appendChild(lab('Show from (live story)', inp('datetime-local', p.at || '', function (v) { p.at = v; later(); })));
    }
    return box;
  }

  function elProps(e) {
    var box = el('div', { class: 'se-pp' });
    box.appendChild(el('h3', { class: 'se-sub', text: ({ text: 'Text', image: 'Image', shape: 'Shape', video: 'Video' })[e.type] + ' element' }));
    if (e.type === 'text') {
      box.appendChild(textF('Text', function () { return e.text; }, function (v) { e.text = v; }, { maxlength: '300', 'data-focus': 'text' }, true));
      box.appendChild(numF('Size (% of the page width)', function () { return e.size; }, function (v) { e.size = r1(v); }, cfg.textSize[0], cfg.textSize[1], 0.5));
      box.appendChild(selectF('Weight', { 400: 'Regular', 600: 'Semi-bold', 700: 'Bold' }, function () { return e.weight; }, function (v) { e.weight = parseInt(v, 10); }));
      box.appendChild(selectF('Alignment', { left: 'Left', center: 'Centre', right: 'Right' }, function () { return e.align; }, function (v) { e.align = v; }));
      box.appendChild(colorF('Text colour', function () { return e.color; }, function (v) { e.color = v; }));
      box.appendChild(checkF('Box background', function () { return !!e.bg; }, function (v) { e.bg = v ? (e.bg || '#000000') : ''; }, true));
      if (e.bg) {
        box.appendChild(colorF('Box colour', function () { return e.bg; }, function (v) { e.bg = v; }));
        box.appendChild(numF('Box opacity (0 to 1)', function () { return e.bg_opacity; }, function (v) { e.bg_opacity = Math.round(v * 100) / 100; }, 0, 1, 0.05));
      }
      box.appendChild(checkF('This is a heading', function () { return e.heading; }, function (v) { e.heading = v; }));
      box.appendChild(checkF('Italic', function () { return e.italic; }, function (v) { e.italic = v; }));
      box.appendChild(checkF('Capital letters', function () { return e.upper; }, function (v) { e.upper = v; }));
    } else if (e.type === 'image') {
      box.appendChild(mediaF('Photo', 'image', function () { return e.src; }, function (u, d) { e.src = u; if (d && d.alt && !e.alt) { e.alt = d.alt; } }));
      box.appendChild(textF('Alternative text (what the photo shows)', function () { return e.alt; }, function (v) { e.alt = v; }, { maxlength: '255' }));
      box.appendChild(checkF('This photo is only decoration', function () { return e.decorative; }, function (v) { e.decorative = v; }));
      box.appendChild(textF('Caption', function () { return e.caption; }, function (v) { e.caption = v; }, { maxlength: '200' }));
      box.appendChild(textF('Credit', function () { return e.credit; }, function (v) { e.credit = v; }, { maxlength: '160', placeholder: 'e.g. Photo: PTI' }));
      box.appendChild(selectF('Fit', { cover: 'Fill the box (crop)', contain: 'Show all of it' }, function () { return e.fit; }, function (v) { e.fit = v; }));
      box.appendChild(numF('Rounded corners (%)', function () { return e.radius; }, function (v) { e.radius = Math.round(v); }, 0, 50));
      box.appendChild(focalF(function () { return e.focal; }, function (v) { e.focal = v; }, function () { return e.src; }));
    } else if (e.type === 'shape') {
      box.appendChild(selectF('Shape', { rect: 'Rectangle', ellipse: 'Ellipse' }, function () { return e.shape; }, function (v) { e.shape = v; }));
      box.appendChild(colorF('Fill colour', function () { return e.fill; }, function (v) { e.fill = v; }));
      box.appendChild(numF('Rounded corners (%)', function () { return e.radius; }, function (v) { e.radius = Math.round(v); }, 0, 50));
    } else if (e.type === 'video') {
      box.appendChild(mediaF('Video (.mp4 or .webm)', 'video', function () { return e.src; }, function (u, d) { e.src = u; if (d && d.poster) { e.poster = d.poster; } }));
      box.appendChild(mediaF('Poster image', 'image', function () { return e.poster; }, function (u) { e.poster = u; }));
      box.appendChild(mediaF('Captions (.vtt)', 'captions', function () { return e.captions; }, function (u) { e.captions = u; }));
      box.appendChild(textF('Description of the video', function () { return e.alt; }, function (v) { e.alt = v; }, { maxlength: '255' }));
      box.appendChild(checkF('Repeat', function () { return e.loop; }, function (v) { e.loop = v; }));
    }
    box.appendChild(el('h3', { class: 'se-sub', text: 'Position and size' }));
    var g = el('div', { class: 'se-grid2' });
    [['Left (%)', 'x', -50, 150], ['Top (%)', 'y', -50, 150], ['Width (%)', 'w', 1, 200], ['Height (%)', 'h', 1, 200], ['Rotate (degrees)', 'rot', -180, 180]].forEach(function (f) {
      g.appendChild(numF(f[0], function () { return e[f[1]]; }, function (v) { e[f[1]] = f[1] === 'rot' ? Math.round(v) : r1(v); }, f[2], f[3], f[1] === 'rot' ? 1 : 0.5));
    });
    g.appendChild(numF('Opacity (0 to 1)', function () { return e.opacity; }, function (v) { e.opacity = Math.round(v * 100) / 100; }, 0, 1, 0.05));
    box.appendChild(g);
    box.appendChild(el('h3', { class: 'se-sub', text: 'Animation and link' }));
    box.appendChild(selectF('Entrance animation', cfg.anims, function () { return e.anim; }, function (v) { e.anim = v; }));
    if (e.anim) {
      box.appendChild(numF('Animation length (seconds)', function () { return e.anim_dur; }, function (v) { e.anim_dur = Math.round(v * 10) / 10; }, 0.2, 3, 0.1));
      box.appendChild(numF('Delay before it starts (seconds)', function () { return e.anim_delay; }, function (v) { e.anim_delay = Math.round(v * 10) / 10; }, 0, 5, 0.1));
    }
    box.appendChild(textF('Link when tapped (https://…)', function () { return e.link; }, function (v) { e.link = v; }, { maxlength: '255' }));
    var acts = el('div', { class: 'se-acts' }, [
      el('button', { type: 'button', class: 'btn sm ghost', onclick: function () { layer(1); } }, [el('i', { class: 'fa-solid fa-angles-up', 'aria-hidden': 'true' }), 'Bring forward']),
      el('button', { type: 'button', class: 'btn sm ghost', onclick: function () { layer(-1); } }, [el('i', { class: 'fa-solid fa-angles-down', 'aria-hidden': 'true' }), 'Send back']),
      el('button', { type: 'button', class: 'btn sm ghost', onclick: dupEl }, [el('i', { class: 'fa-solid fa-copy', 'aria-hidden': 'true' }), 'Duplicate']),
      el('button', { type: 'button', class: 'btn sm danger', onclick: delEl }, [el('i', { class: 'fa-solid fa-trash', 'aria-hidden': 'true' }), 'Delete element'])]);
    box.appendChild(acts);
    return box;
  }
  function renderProps() {
    props.innerHTML = '';
    var p = page(); if (!p) { return; }
    var e = selEl();
    var head = el('div', { class: 'se-tabs' }, [
      el('button', { type: 'button', class: 'btn sm' + (e ? ' ghost' : ''), 'aria-pressed': e ? 'false' : 'true', onclick: function () { S.el = null; renderCanvas(); renderProps(); } }, ['Page']),
      el('button', { type: 'button', class: 'btn sm' + (e ? '' : ' ghost'), 'aria-pressed': e ? 'true' : 'false', disabled: !e, text: 'Selected element' })]);
    props.appendChild(head);
    var layers = el('ol', { class: 'se-layers', 'aria-label': 'Elements on this page (front first)' });
    p.elements.slice().reverse().forEach(function (x) {
      var b = el('button', { type: 'button', class: 'se-layer' + (x.id === S.el ? ' is-sel' : ''), onclick: function () { selectEl(x.id); } }, [el('i', { class: 'fa-solid ' + ({ text: 'fa-font', image: 'fa-image', shape: 'fa-shapes', video: 'fa-film' })[x.type], 'aria-hidden': 'true' }), ' ' + x.type + (x.type === 'text' ? ': ' + x.text.slice(0, 22) : '')]);
      if (x.id === S.el) { b.setAttribute('aria-current', 'true'); }
      layers.appendChild(el('li', {}, [b]));
    });
    if (p.elements.length) { props.appendChild(layers); }
    props.appendChild(e ? elProps(e) : pageProps());
  }

  /* ---------- changing the page and its elements ---------- */
  function addEl(type) {
    var p = page(); if (!p) { return; }
    if (p.elements.length >= cfg.maxEl) { say('A page can have at most ' + cfg.maxEl + ' elements.', true); return; }
    var o = { text: { x: 8, y: 40, w: 84, h: 14 }, image: { x: 10, y: 20, w: 80, h: 40 }, shape: { x: 10, y: 70, w: 80, h: 12 }, video: { x: 10, y: 20, w: 80, h: 45 } }[type];
    var e = newEl(type, o); p.elements.push(e); S.el = e.id; commit(); all();
    if (type === 'text') { var t = props.querySelector('[data-focus=text]'); if (t) { t.focus(); t.select(); } }
  }
  function delEl() { var p = page(), e = selEl(); if (!e) { return; } p.elements = p.elements.filter(function (x) { return x.id !== e.id; }); S.el = null; commit(); all(); say('Element deleted.'); canvas.focus(); }
  function dupEl() { var p = page(), e = selEl(); if (!e || p.elements.length >= cfg.maxEl) { return; } var c = JSON.parse(JSON.stringify(e)); c.id = uid('el'); c.x = r1(c.x + 3); c.y = r1(c.y + 3); p.elements.push(c); S.el = c.id; commit(); all(); }
  function layer(d) {
    var p = page(), e = selEl(); if (!e) { return; }
    var i = p.elements.indexOf(e), j = i + d; if (j < 0 || j >= p.elements.length) { return; }
    p.elements.splice(i, 1); p.elements.splice(j, 0, e); commit(); all(); say(d > 0 ? 'Moved forward.' : 'Moved back.');
  }

  /* ---------- dragging and resizing on the canvas ---------- */
  var drag = null;
  canvas.addEventListener('pointerdown', function (ev) {
    if (S.play) { return; }
    var h = ev.target.closest('.se-h'), n = ev.target.closest('.se-e');
    if (!n) { if (S.el) { S.el = null; renderCanvas(); renderProps(); } return; }
    if (S.el !== n.dataset.id) { selectEl(n.dataset.id); n = canvas.querySelector('.se-e[data-id="' + n.dataset.id + '"]'); h = null; }
    var e = selEl(); if (!e) { return; }
    var r = canvas.getBoundingClientRect();
    drag = { e: e, h: h ? h.dataset.h : null, sx: ev.clientX, sy: ev.clientY, ox: e.x, oy: e.y, ow: e.w, oh: e.h, W: r.width, Hh: r.height, node: n };
    canvas.setPointerCapture(ev.pointerId); ev.preventDefault();
  });
  canvas.addEventListener('pointermove', function (ev) {
    if (!drag) { return; }
    var e = drag.e, dx = (ev.clientX - drag.sx) / drag.W * 100, dy = (ev.clientY - drag.sy) / drag.Hh * 100;
    if (!drag.h) {
      var x = drag.ox + dx, y = drag.oy + dy;
      if (Math.abs(x + e.w / 2 - 50) < 1.5) { x = 50 - e.w / 2; }                 // snap to the vertical centre line
      if (Math.abs(y + e.h / 2 - 50) < 1.5) { y = 50 - e.h / 2; }
      e.x = r1(x); e.y = r1(y);
    } else {
      var d = drag.h, x1 = drag.ox, y1 = drag.oy, x2 = drag.ox + drag.ow, y2 = drag.oy + drag.oh;
      if (d.indexOf('e') >= 0) { x2 = Math.max(x1 + 2, x2 + dx); }
      if (d.indexOf('w') >= 0) { x1 = Math.min(x2 - 2, x1 + dx); }
      if (d.indexOf('s') >= 0) { y2 = Math.max(y1 + 2, y2 + dy); }
      if (d.indexOf('n') >= 0) { y1 = Math.min(y2 - 2, y1 + dy); }
      e.x = r1(x1); e.y = r1(y1); e.w = r1(x2 - x1); e.h = r1(y2 - y1);
    }
    var st = drag.node.style; st.left = e.x + '%'; st.top = e.y + '%'; st.width = e.w + '%'; st.height = e.h + '%';
  });
  function endDrag() { if (!drag) { return; } drag = null; commit(); renderCanvas(); renderThumb(); renderProps(); }
  canvas.addEventListener('pointerup', endDrag);
  canvas.addEventListener('pointercancel', endDrag);
  canvas.addEventListener('dblclick', function (ev) { var n = ev.target.closest('.se-t-text'); if (n) { var t = props.querySelector('[data-focus=text]'); if (t) { t.focus(); t.select(); } } });
  canvas.addEventListener('focusin', function (ev) { var n = ev.target.closest && ev.target.closest('.se-e'); if (n && n.dataset.id !== S.el && !drag) { S.el = n.dataset.id; renderProps(); canvas.querySelectorAll('.se-e').forEach(function (x) { x.classList.toggle('is-sel', x.dataset.id === S.el); if (x.dataset.id === S.el && !x.querySelector('.se-h')) { addHandles(x); } else if (x.dataset.id !== S.el) { x.querySelectorAll('.se-h').forEach(function (hh) { hh.remove(); }); } }); } });

  document.addEventListener('keydown', function (ev) {
    var t = ev.target, typing = t && (t.tagName === 'INPUT' || t.tagName === 'TEXTAREA' || t.tagName === 'SELECT' || t.isContentEditable);
    var mod = ev.ctrlKey || ev.metaKey;
    if (mod && !ev.altKey && (ev.key === 'z' || ev.key === 'Z') && !typing) { ev.preventDefault(); ev.shiftKey ? redo() : undo(); return; }
    if (mod && (ev.key === 'y' || ev.key === 'Y') && !typing) { ev.preventDefault(); redo(); return; }
    if (mod && (ev.key === 's' || ev.key === 'S') && root.contains(t) || mod && (ev.key === 's' || ev.key === 'S') && !typing) { ev.preventDefault(); save(false); return; }
    if (typing || !canvas.contains(t) && t !== document.body) { return; }
    var e = selEl(); if (!e || S.play) { return; }
    var step = ev.shiftKey ? 2 : 0.5, moved = true;
    if (ev.key === 'ArrowLeft') { e.x = r1(e.x - step); } else if (ev.key === 'ArrowRight') { e.x = r1(e.x + step); }
    else if (ev.key === 'ArrowUp') { e.y = r1(e.y - step); } else if (ev.key === 'ArrowDown') { e.y = r1(e.y + step); }
    else if (ev.key === 'Delete' || ev.key === 'Backspace') { ev.preventDefault(); delEl(); return; }
    else if (mod && (ev.key === 'd' || ev.key === 'D')) { ev.preventDefault(); dupEl(); return; }
    else if (ev.key === ']') { layer(1); return; } else if (ev.key === '[') { layer(-1); return; }
    else { moved = false; }
    if (moved) { ev.preventDefault(); var n = canvas.querySelector('.se-e[data-id="' + e.id + '"]'); n.style.left = e.x + '%'; n.style.top = e.y + '%'; later(); }
  });

  /* ---------- page list actions ---------- */
  function addPage(i) { if (S.pages.length >= cfg.max) { say('A story can have at most ' + cfg.max + ' pages.', true); return; } var np = TEMPLATES[i][1](); S.pages.splice(S.sel + 1, 0, np); S.sel = S.sel + 1; S.el = null; commit(); all(); say('Page ' + (S.sel + 1) + ' added (' + TEMPLATES[i][0] + ').'); }
  var grid = document.getElementById('se-tpl-grid');
  TEMPLATES.forEach(function (t, i) { grid.appendChild(el('button', { type: 'button', class: 'btn sm ghost', text: t[0], onclick: function () { addPage(i); grid.parentNode.open = false; } })); });
  document.getElementById('se-dup').addEventListener('click', function () {
    var p = page(); if (!p || S.pages.length >= cfg.max) { return; }
    var c = JSON.parse(JSON.stringify(p)); c.id = uid('page'); c.elements.forEach(function (x) { x.id = uid('el'); });
    S.pages.splice(S.sel + 1, 0, c); S.sel++; S.el = null; commit(); all(); say('Page duplicated.');
  });
  document.getElementById('se-del').addEventListener('click', function () {
    if (!page() || !confirm('Delete page ' + (S.sel + 1) + '?')) { return; }
    S.pages.splice(S.sel, 1); S.sel = Math.max(0, S.sel - 1); S.el = null; commit(); all(); say('Page deleted.');
  });
  document.getElementById('se-up').addEventListener('click', function () { if (S.sel > 0) { var t = S.pages[S.sel]; S.pages[S.sel] = S.pages[S.sel - 1]; S.pages[S.sel - 1] = t; S.sel--; commit(); all(); say('Page moved up.'); } });
  document.getElementById('se-down').addEventListener('click', function () { if (S.sel < S.pages.length - 1) { var t = S.pages[S.sel]; S.pages[S.sel] = S.pages[S.sel + 1]; S.pages[S.sel + 1] = t; S.sel++; commit(); all(); say('Page moved down.'); } });
  Array.prototype.forEach.call(document.querySelectorAll('[data-add]'), function (b) { b.addEventListener('click', function () { addEl(b.dataset.add); }); });
  document.getElementById('se-undo').addEventListener('click', undo);
  document.getElementById('se-redo').addEventListener('click', redo);
  document.getElementById('se-playpage').addEventListener('click', function () { S.play = !S.play; S.el = S.play ? null : S.el; this.setAttribute('aria-pressed', S.play ? 'true' : 'false'); renderCanvas(); renderProps(); });

  /* ---------- saving ---------- */
  function build() { out.value = JSON.stringify(S.pages); }
  function save(thenOpen) {
    build();
    var fd = new FormData(form); fd.set('ajax', '1'); fd.set('op', 'save');
    var win = thenOpen ? window.open('', '_blank') : null;
    say('Saving…');
    return fetch(location.pathname + (S.id ? '?id=' + S.id : ''), { method: 'POST', credentials: 'same-origin', body: fd, headers: { 'X-Requested-With': 'fetch' } })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.ok) { say('Not saved: ' + (d.errors || []).join(' '), true); if (win) { win.close(); } return; }
        S.id = d.id; form.elements.id.value = d.id; S.dirty = false;
        if (!/[?&]id=/.test(location.search)) { history.replaceState(null, '', location.pathname + '?id=' + d.id); }
        say(d.message);
        if (win) { win.location.href = d.preview; }
      })
      .catch(function () { say('Could not save. Check your connection and try again.', true); if (win) { win.close(); } });
  }
  document.getElementById('se-save').addEventListener('click', function () { save(false); });
  document.getElementById('se-previewstory').addEventListener('click', function () { save(true); });
  form.addEventListener('submit', build);
  window.addEventListener('beforeunload', function (ev) { if (S.dirty) { ev.preventDefault(); ev.returnValue = ''; } });
  var tpl = form.querySelector('select[name=template]'); if (tpl) { tpl.addEventListener('change', renderCanvas); }
  var liveSel = document.getElementById('se-live'); if (liveSel) { liveSel.addEventListener('change', function () { S.live = liveSel.value !== 'off'; renderProps(); }); }
  if (window.ResizeObserver) { new ResizeObserver(function () { if (!drag) { renderCanvas(); } }).observe(canvas); }

  /* ---------- start ---------- */
  try { S.pages = JSON.parse(out.value) || []; } catch (x) { S.pages = []; }
  if (!S.pages.length) { S.pages.push(TEMPLATES[1][1]()); }
  last = snap(); S.dirty = false; buttons();
  var err = document.getElementById('se-errors'); if (err) { err.focus(); }
  all();
  window.__storyEditor = { state: S, commit: commit };   // used by the automated tests
})();
