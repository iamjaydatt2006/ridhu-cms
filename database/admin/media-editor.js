/* Image editor: canvas preview of rotate → flip → crop → resize (the same order the server applies). */
(function(){
  'use strict';
  var root = document.getElementById('ie'); if (!root) return;
  var $ = function(id){ return document.getElementById(id); };
  var CSRF = (document.querySelector('meta[name="admin-csrf"]') || {}).content || '';
  var Q = (parseInt(root.getAttribute('data-quality'), 10) || 82) / 100;
  var canvas = $('ieCanvas'), ctx = canvas.getContext('2d'), prev = $('iePrev'), pctx = prev.getContext('2d');
  var img = new Image(), src = null;             /* src = oriented (rotated + flipped) full-size canvas */
  var st = { rot: 0, fh: false, fv: false, ratio: null, preset: 'free', crop: null, outW: 0, outH: 0, lock: true };
  var k = 1, drag = null, estTimer = null;
  var say = function(t){ if (window.RidhuA11y) RidhuA11y.announce(t); };
  var human = function(b){ return b >= 1048576 ? (b / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB'; };

  img.onload = function(){ $('ieLoading').hidden = true; $('ieOrig').src = img.src; build(); fullCrop(); };
  img.onerror = function(){ $('ieLoading').textContent = 'The image could not be loaded.'; };
  var imgUrl = (function (value) {                  /* the address the server wrote: http(s) only, resolved, percent-encoded once */
    var u;
    if (!String(value || '').trim()) return '';
    try { u = new URL(String(value), location.href); } catch (e) { return ''; }
    if (u.protocol !== 'https:' && u.protocol !== 'http:') return '';
    return encodeURI(u.href).replace(/%25([0-9A-F]{2})/gi, '%$1');
  })(root.getAttribute('data-src'));
  if (imgUrl) { img.src = imgUrl; } else { img.onerror(); }

  function build(){
    var sw = img.naturalWidth, sh = img.naturalHeight, turn = st.rot % 180 !== 0;
    src = document.createElement('canvas'); src.width = turn ? sh : sw; src.height = turn ? sw : sh;
    var x = src.getContext('2d');
    x.translate(src.width / 2, src.height / 2);
    x.scale(st.fh ? -1 : 1, st.fv ? -1 : 1);
    x.rotate(st.rot * Math.PI / 180);
    x.drawImage(img, -sw / 2, -sh / 2);
  }
  function W(){ return src.width; } function H(){ return src.height; }
  function fullCrop(){ st.crop = { x: 0, y: 0, w: W(), h: H() }; applyRatio(); }
  function applyRatio(){
    if (!st.ratio) { setOut(st.crop.w, st.crop.h); draw(); return; }
    var r = st.ratio, w = W(), h = Math.round(w / r);
    if (h > H()) { h = H(); w = Math.round(h * r); }
    st.crop = { x: Math.round((W() - w) / 2), y: Math.round((H() - h) / 2), w: w, h: h };
    setOut(w, h); draw();
  }
  function clampCrop(c){
    c.w = Math.max(1, Math.min(Math.round(c.w), W())); c.h = Math.max(1, Math.min(Math.round(c.h), H()));
    c.x = Math.max(0, Math.min(Math.round(c.x), W() - c.w)); c.y = Math.max(0, Math.min(Math.round(c.y), H() - c.h));
    return c;
  }
  function setOut(w, h){ st.outW = Math.max(1, Math.round(w)); st.outH = Math.max(1, Math.round(h)); }

  function draw(){
    if (!src) return;
    var wrap = $('ieWrap'), maxW = wrap.clientWidth || 600, maxH = Math.max(240, window.innerHeight * 0.6);
    k = Math.min(1, maxW / W(), maxH / H());
    canvas.width = Math.round(W() * k); canvas.height = Math.round(H() * k);
    ctx.drawImage(src, 0, 0, canvas.width, canvas.height);
    var c = st.crop, x = c.x * k, y = c.y * k, w = c.w * k, h = c.h * k;
    ctx.fillStyle = 'rgba(17,17,17,.55)';
    ctx.fillRect(0, 0, canvas.width, y); ctx.fillRect(0, y + h, canvas.width, canvas.height - y - h);
    ctx.fillRect(0, y, x, h); ctx.fillRect(x + w, y, canvas.width - x - w, h);
    ctx.strokeStyle = '#fff'; ctx.lineWidth = 1; ctx.strokeRect(x + .5, y + .5, w - 1, h - 1);
    ctx.strokeStyle = 'rgba(255,255,255,.5)'; ctx.beginPath();
    for (var i = 1; i < 3; i++) { ctx.moveTo(x + w * i / 3, y); ctx.lineTo(x + w * i / 3, y + h); ctx.moveTo(x, y + h * i / 3); ctx.lineTo(x + w, y + h * i / 3); }
    ctx.stroke();
    ctx.fillStyle = '#fff';
    [[x, y], [x + w, y], [x, y + h], [x + w, y + h]].forEach(function(p){ ctx.fillRect(p[0] - 4, p[1] - 4, 8, 8); });
    sync(); preview();
  }
  function sync(){
    var c = st.crop;
    $('cX').value = c.x; $('cY').value = c.y; $('cW').value = c.w; $('cH').value = c.h;
    $('cX').max = W() - 1; $('cY').max = H() - 1; $('cW').max = W(); $('cH').max = H();
    $('oW').value = st.outW; $('oH').value = st.outH; $('oW').max = c.w; $('oH').max = c.h;
    $('oPct').value = Math.round(st.outW / c.w * 100);
    $('ieCropInfo').textContent = 'Crop area ' + c.w + '×' + c.h + ' px at ' + c.x + ', ' + c.y + ' of a ' + W() + '×' + H() + ' image.';
    $('ieAfter').textContent = st.outW + '×' + st.outH + ' px';
  }
  function preview(){
    var c = st.crop, pw = st.outW, ph = st.outH;
    prev.width = pw; prev.height = ph;
    pctx.imageSmoothingQuality = 'high';
    pctx.drawImage(src, c.x, c.y, c.w, c.h, 0, 0, pw, ph);
    clearTimeout(estTimer);
    $('ieEst').textContent = 'Calculating…';
    estTimer = setTimeout(function(){
      if (!prev.toBlob) { $('ieEst').textContent = 'Not available in this browser'; return; }
      prev.toBlob(function(b){
        $('ieEst').textContent = b && b.type === 'image/webp' ? '≈ ' + human(b.size) + ' (WebP)' : 'Not available in this browser';
      }, 'image/webp', Q);
    }, 350);
  }

  /* toolbar */
  root.addEventListener('click', function(e){
    var b = e.target.closest('button'); if (!b || !src) return;
    var op = b.getAttribute('data-op'), r = b.getAttribute('data-ratio');
    if (op === 'rotl' || op === 'rotr') { st.rot = (st.rot + (op === 'rotr' ? 90 : 270)) % 360; build(); if (st.preset === 'orig') st.ratio = W() / H(); fullCrop(); say('Rotated. ' + W() + ' by ' + H() + ' pixels.'); }
    else if (op === 'fliph' || op === 'flipv') { st[op === 'fliph' ? 'fh' : 'fv'] = !st[op === 'fliph' ? 'fh' : 'fv']; b.setAttribute('aria-pressed', st[op === 'fliph' ? 'fh' : 'fv'] ? 'true' : 'false'); build(); draw(); say('Flipped.'); }
    else if (op === 'reset') { st.rot = 0; st.fh = st.fv = false; st.ratio = null; st.preset = 'free'; root.querySelectorAll('[data-op^=flip]').forEach(function(x){ x.setAttribute('aria-pressed', 'false'); }); pressRatio('free'); build(); fullCrop(); say('All changes reset.'); }
    else if (r) {
      st.preset = r; pressRatio(r);
      st.ratio = r === 'free' ? null : (r === 'orig' ? W() / H() : (function(p){ return +p[0] / +p[1]; })(r.split(':')));
      if (r === 'free') { fullCrop(); } else { applyRatio(); }
      say('Aspect ratio ' + b.textContent.trim());
    }
  });
  function pressRatio(r){ root.querySelectorAll('[data-ratio]').forEach(function(x){ x.setAttribute('aria-pressed', x.getAttribute('data-ratio') === r ? 'true' : 'false'); }); }

  /* crop fields */
  ['cX', 'cY', 'cW', 'cH'].forEach(function(id){
    $(id).addEventListener('change', function(){
      var c = { x: +$('cX').value, y: +$('cY').value, w: +$('cW').value, h: +$('cH').value };
      if (st.ratio) { if (id === 'cH') c.w = c.h * st.ratio; else c.h = c.w / st.ratio; }
      st.crop = clampCrop(c); setOut(st.crop.w, st.crop.h); draw();
    });
  });
  /* output size */
  $('oLock').addEventListener('click', function(){ st.lock = !st.lock; this.setAttribute('aria-pressed', st.lock ? 'true' : 'false'); this.querySelector('i').className = 'fa-solid ' + (st.lock ? 'fa-link' : 'fa-link-slash'); });
  function out(w, h, msg){
    var c = st.crop;
    if (w > c.w || h > c.h) { var f = Math.min(c.w / w, c.h / h); w = Math.floor(w * f); h = Math.floor(h * f); say('Limited to the crop size: images are not enlarged.'); }
    setOut(w, h); sync(); preview(); if (msg) say(msg);
  }
  $('oW').addEventListener('change', function(){ var w = Math.max(1, +this.value || 1); out(w, st.lock ? w * st.crop.h / st.crop.w : st.outH); });
  $('oH').addEventListener('change', function(){ var h = Math.max(1, +this.value || 1); out(st.lock ? h * st.crop.w / st.crop.h : st.outW, h); });
  $('oPct').addEventListener('change', function(){ var p = Math.max(1, Math.min(100, +this.value || 100)) / 100; out(st.crop.w * p, st.crop.h * p); });

  /* pointer: draw, move or resize the crop area */
  function pos(e){ var r = canvas.getBoundingClientRect(); return { x: (e.clientX - r.left) / k * (canvas.width / r.width), y: (e.clientY - r.top) / k * (canvas.height / r.height) }; }
  canvas.addEventListener('pointerdown', function(e){
    if (!src) return; canvas.setPointerCapture(e.pointerId);
    var p = pos(e), c = st.crop, tol = 12 / k;
    var corner = [['nw', c.x, c.y], ['ne', c.x + c.w, c.y], ['sw', c.x, c.y + c.h], ['se', c.x + c.w, c.y + c.h]].filter(function(q){ return Math.abs(p.x - q[1]) < tol && Math.abs(p.y - q[2]) < tol; })[0];
    if (corner) drag = { mode: corner[0], start: p, c0: Object.assign({}, c) };
    else if (p.x > c.x && p.x < c.x + c.w && p.y > c.y && p.y < c.y + c.h) drag = { mode: 'move', start: p, c0: Object.assign({}, c) };
    else drag = { mode: 'new', start: p, c0: { x: p.x, y: p.y, w: 1, h: 1 } };
  });
  canvas.addEventListener('pointermove', function(e){
    if (!drag) return;
    var p = pos(e), c0 = drag.c0, c, dx = p.x - drag.start.x, dy = p.y - drag.start.y;
    if (drag.mode === 'move') c = { x: c0.x + dx, y: c0.y + dy, w: c0.w, h: c0.h };
    else {
      var ax, ay;   /* fixed corner */
      if (drag.mode === 'new') { ax = drag.start.x; ay = drag.start.y; }
      else { ax = drag.mode.indexOf('w') >= 0 ? c0.x + c0.w : c0.x; ay = drag.mode.indexOf('n') >= 0 ? c0.y + c0.h : c0.y; }
      var w = Math.abs(p.x - ax), h = Math.abs(p.y - ay);
      if (st.ratio) { if (w / h > st.ratio) w = h * st.ratio; else h = w / st.ratio; }
      c = { x: p.x < ax ? ax - w : ax, y: p.y < ay ? ay - h : ay, w: Math.max(8, w), h: Math.max(8, h) };
    }
    st.crop = clampCrop(c); setOut(st.crop.w, st.crop.h); draw();
  });
  ['pointerup', 'pointercancel'].forEach(function(ev){ canvas.addEventListener(ev, function(){ if (drag) { drag = null; say('Crop area ' + st.crop.w + ' by ' + st.crop.h + ' pixels.'); } }); });
  canvas.addEventListener('keydown', function(e){
    var map = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] }, d = map[e.key]; if (!d || !src) return;
    e.preventDefault();
    var step = Math.max(1, Math.round(10 / k)), c = Object.assign({}, st.crop);
    if (e.shiftKey) { c.w += d[0] * step; c.h += d[1] * step; if (st.ratio) { if (d[0]) c.h = c.w / st.ratio; else c.w = c.h * st.ratio; } }
    else { c.x += d[0] * step; c.y += d[1] * step; }
    st.crop = clampCrop(c); setOut(st.crop.w, st.crop.h); draw();
  });
  window.addEventListener('resize', function(){ if (src) draw(); });

  /* before / after */
  function compare(after){
    $('iePrev').hidden = !after; $('ieOrig').hidden = after;
    $('ieShowAfter').setAttribute('aria-pressed', after ? 'true' : 'false'); $('ieShowBefore').setAttribute('aria-pressed', after ? 'false' : 'true');
    $('ieShowAfter').classList.toggle('on', after); $('ieShowBefore').classList.toggle('on', !after);
  }
  $('ieShowAfter').addEventListener('click', function(){ compare(true); });
  $('ieShowBefore').addEventListener('click', function(){ compare(false); });

  /* save */
  function save(mode){
    var c = st.crop, full = c.x === 0 && c.y === 0 && c.w === W() && c.h === H();
    var ops = { rotate: st.rot, flip_h: st.fh, flip_v: st.fv };
    if (!full) ops.crop = [c.x, c.y, c.w, c.h];
    if (st.outW !== c.w || st.outH !== c.h) { ops.width = st.outW; ops.height = st.outH; }
    if (full && !st.rot && !st.fh && !st.fv && !ops.width) { $('ieMsg').textContent = 'There are no changes to save.'; return; }
    if (mode === 'replace' && !confirm('Replace this file with the edited version? The current version goes to the Trash.')) return;
    var btns = [$('ieSaveNew'), $('ieReplace')]; btns.forEach(function(b){ b.disabled = true; });
    $('ieMsg').textContent = 'Saving…';
    var fd = new FormData(); fd.append('id', root.getAttribute('data-id')); fd.append('ops', JSON.stringify(ops)); fd.append('mode', mode); fd.append('_csrf', CSRF);
    fetch('media-api.php?action=edit', { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF': CSRF } })
      .then(function(r){ return r.json(); })
      .then(function(d){
        $('ieMsg').textContent = d.message || (d.ok ? 'Saved.' : 'Could not save.');
        if (d.ok && d.next) { setTimeout(function(){ location.href = d.next; }, 700); }
        else btns.forEach(function(b){ if (!b.hasAttribute('aria-describedby') || b.id !== 'ieReplace') b.disabled = false; });
      })
      .catch(function(){ $('ieMsg').textContent = 'Could not save. Check your connection and try again.'; btns.forEach(function(b){ b.disabled = false; }); });
  }
  $('ieSaveNew').addEventListener('click', function(){ save('new'); });
  $('ieReplace').addEventListener('click', function(){ save('replace'); });
})();
