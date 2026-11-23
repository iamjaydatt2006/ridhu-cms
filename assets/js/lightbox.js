/* ==========================================================================
   RIDHU CMS — Gallery lightbox (assets/js/lightbox.js)
   Loaded by main.js only on pages with a gallery: galleries written in the editor (figure.gallery) and Media
   Library galleries (figure.mg: [gallery id=N] in a story, /gallery/{slug}).

   Each photo becomes a button that opens it large in a modal <dialog>: previous / next (buttons, arrow keys,
   Home / End, swiping), the photo's caption and credit, "3 of 8", Escape or the close button or a click beside the
   photo to close; focus returns to the photo that opened it. The largest copy in the photo's srcset is shown, and
   the neighbours are fetched in advance. Without JavaScript the gallery is a plain grid of photos.
   ========================================================================== */
(function () {
  'use strict';
  var GROUPS = 'figure.gallery, figure.mg';
  var groups = Array.prototype.slice.call(document.querySelectorAll(GROUPS));
  if (!groups.length || typeof HTMLDialogElement !== 'function') return;

  function photosOf(g) {
    return Array.prototype.slice.call(g.matches('figure.gallery') ? g.querySelectorAll(':scope > figure img') : g.querySelectorAll('.mg-item img'));
  }
  function largest(img) {
    var best = img.currentSrc || img.getAttribute('src'), bw = 0;
    (img.getAttribute('srcset') || '').split(',').forEach(function (c) {
      var p = c.trim().split(/\s+/), w = parseInt(p[1], 10);
      if (p[0] && /w$/.test(p[1] || '') && w > bw) { bw = w; best = p[0]; }
    });
    return best;
  }
  function captionOf(img) {
    var f = img.closest('figure'), c = f && f.querySelector(':scope > figcaption');
    return c ? c.innerHTML : '';
  }

  var dlg = document.createElement('dialog');
  dlg.className = 'lbx';
  dlg.setAttribute('aria-labelledby', 'lbxCount');
  dlg.innerHTML = '<div class="lbx-bar"><p class="lbx-count" id="lbxCount"></p>'
    + '<button type="button" class="lbx-btn lbx-x" aria-label="Close" title="Close (Esc)"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg></button></div>'
    + '<div class="lbx-stage"><button type="button" class="lbx-btn lbx-prev" aria-label="Previous photo" title="Previous (←)"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15 5l-7 7 7 7"/></svg></button>'
    + '<figure class="lbx-fig"><img class="lbx-img" alt=""><figcaption class="lbx-cap"></figcaption></figure>'
    + '<button type="button" class="lbx-btn lbx-next" aria-label="Next photo" title="Next (→)"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 5l7 7-7 7"/></svg></button></div>';
  document.body.appendChild(dlg);
  var q = function (s) { return dlg.querySelector(s); };
  var big = q('.lbx-img'), cap = q('.lbx-cap'), count = q('.lbx-count'), prev = q('.lbx-prev'), next = q('.lbx-next');
  var list = [], at = 0, opener = null;

  function show(i) {
    at = Math.max(0, Math.min(list.length - 1, i));
    var img = list[at];
    big.removeAttribute('src');
    big.alt = img.getAttribute('alt') || '';
    if (img.getAttribute('width')) { big.width = +img.getAttribute('width'); big.height = +img.getAttribute('height'); } else { big.removeAttribute('width'); big.removeAttribute('height'); }
    big.src = largest(img);
    cap.innerHTML = captionOf(img);
    cap.hidden = !cap.textContent.trim();
    count.textContent = list.length > 1 ? 'Photo ' + (at + 1) + ' of ' + list.length : 'Photo';
    var had = document.activeElement;
    prev.disabled = at === 0; next.disabled = at === list.length - 1;
    if (had && had.disabled) (had === prev ? next : prev).focus();   // a button that just got disabled keeps no focus
    prev.hidden = next.hidden = list.length < 2;
    [at - 1, at + 1].forEach(function (n) { if (list[n]) { var pre = new Image(); pre.src = largest(list[n]); } });
  }
  function open(photos, i, from) {
    list = photos; opener = from;
    dlg.showModal();
    show(i);
    (list.length > 1 ? (next.disabled ? prev : next) : q('.lbx-x')).focus();
  }
  function close() { if (dlg.open) dlg.close(); }
  dlg.addEventListener('close', function () { big.removeAttribute('src'); if (opener && document.contains(opener)) opener.focus(); });
  q('.lbx-x').addEventListener('click', close);
  prev.addEventListener('click', function () { show(at - 1); if (prev.disabled) next.focus(); });
  next.addEventListener('click', function () { show(at + 1); if (next.disabled) prev.focus(); });
  // a click anywhere but on the photo, its caption or a button closes the lightbox
  dlg.addEventListener('click', function (e) { if (!e.target.closest('.lbx-img, .lbx-cap, button')) close(); });
  document.addEventListener('keydown', function (e) {
    if (!dlg.open) return;
    var k = e.key;
    if (k === 'ArrowLeft' || k === 'ArrowRight' || k === 'Home' || k === 'End') {
      e.preventDefault();
      show(k === 'ArrowLeft' ? at - 1 : k === 'ArrowRight' ? at + 1 : k === 'Home' ? 0 : list.length - 1);
    }
  });
  // swipe: a mostly horizontal move of 40 px or more
  var x0 = null, y0 = 0;
  q('.lbx-stage').addEventListener('pointerdown', function (e) { if (e.pointerType !== 'mouse') { x0 = e.clientX; y0 = e.clientY; } });
  q('.lbx-stage').addEventListener('pointerup', function (e) {
    if (x0 === null) return;
    var dx = e.clientX - x0, dy = e.clientY - y0; x0 = null;
    if (Math.abs(dx) >= 40 && Math.abs(dx) > Math.abs(dy) * 1.5) show(at + (dx < 0 ? 1 : -1));
  });
  q('.lbx-stage').addEventListener('pointercancel', function () { x0 = null; });

  groups.forEach(function (g) {
    var photos = photosOf(g);
    photos.forEach(function (img, i) {
      if (img.closest('a, button')) return;                     // a photo that is already a link stays a link
      var b = document.createElement('button');
      b.type = 'button'; b.className = 'lbx-open';
      b.setAttribute('aria-haspopup', 'dialog');
      var alt = (img.getAttribute('alt') || '').trim();
      b.setAttribute('aria-label', 'Open photo ' + (i + 1) + ' of ' + photos.length + (alt ? ': ' + alt : ''));
      img.parentNode.insertBefore(b, img);
      b.appendChild(img);
      b.addEventListener('click', function () { open(photos, i, b); });
    });
  });
})();
