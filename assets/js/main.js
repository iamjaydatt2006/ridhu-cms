/* ==========================================================================
   RIDHU CMS — Front-end interactions (assets/js/main.js)
   Vanilla JS, no dependencies. Progressive-enhancement friendly.
   ========================================================================== */
(function () {
  'use strict';

  /* ----------  Helpers  ---------- */
  const $  = (s, c = document) => c.querySelector(s);
  const $$ = (s, c = document) => Array.from(c.querySelectorAll(s));
  const on = (el, ev, fn) => el && el.addEventListener(ev, fn);

  // The site has a single light theme; clear any dark-mode choice saved by an older version.
  try { localStorage.removeItem('top-theme'); } catch (e) {}

  /* ----------  2. Language switcher dropdown  ---------- */
  const langBtn = $('#langBtn'), langMenu = $('#langMenu');
  const setLangExpanded = (open) => { if (langBtn) langBtn.setAttribute('aria-expanded', open ? 'true' : 'false'); };
  on(langBtn, 'click', (e) => { e.stopPropagation(); const open = langMenu.classList.toggle('open'); setLangExpanded(open); });
  on(document, 'click', () => { if (langMenu) { langMenu.classList.remove('open'); setLangExpanded(false); } });
  // Edition links navigate to the other edition's site; close the menu, then let the link follow.
  $$('#langMenu a').forEach((a) => on(a, 'click', () => { langMenu.classList.remove('open'); setLangExpanded(false); }));

  /* ----------  Sticky side columns taller than the window  ----------
     The right column follows the reader (position: sticky). When it is taller than the window its lower widgets
     would stay out of view until the end of the page; with its height known (--side-h), CSS sticks it by its
     bottom edge instead (top: min(…, 100vh − height)). Without this script the column simply sticks at the top. */
  if ('ResizeObserver' in window) {
    const sides = $$('.hm-side, .dyn-side-col');
    if (sides.length) {
      const ro = new ResizeObserver((entries) => entries.forEach((en) => en.target.style.setProperty('--side-h', Math.ceil(en.target.getBoundingClientRect().height) + 'px')));
      sides.forEach((el) => ro.observe(el));
    }
  }

  /* ----------  3. Section drawer (masthead ☰, nav ☰, bottom-nav Menu)  ---------- */
  const drawer = $('#drawer'), overlay = $('#drawerOverlay');
  const drawerBtns = $$('#hamburger, .js-open-drawer');
  let lastFocus = null;
  const setExpanded = (open) => drawerBtns.forEach((b) => b.setAttribute('aria-expanded', open ? 'true' : 'false'));
  // Modal while open: the rest of the page is inert, so Tab stays inside and screen readers
  // read only the drawer; Escape or Close returns focus to the button that opened it.
  const outside = () => Array.from(document.body.children).filter((c) => c !== drawer && c !== overlay && c.tagName !== 'SCRIPT');
  const openDrawer = () => {
    if (!drawer) return;
    lastFocus = document.activeElement;
    drawer.classList.add('open'); overlay && overlay.classList.add('open');
    drawer.setAttribute('role', 'dialog'); drawer.setAttribute('aria-modal', 'true');
    outside().forEach((c) => { c.inert = true; });
    document.body.style.overflow = 'hidden'; setExpanded(true);
    const first = $('#drawerClose'); first && first.focus();
  };
  const closeDrawer = () => {
    if (!drawer || !drawer.classList.contains('open')) return;
    drawer.classList.remove('open'); overlay && overlay.classList.remove('open');
    outside().forEach((c) => { c.inert = false; });
    document.body.style.overflow = ''; setExpanded(false);
    if (lastFocus && lastFocus.focus) lastFocus.focus();
  };
  setExpanded(false);
  drawerBtns.forEach((b) => on(b, 'click', openDrawer));
  // menu items with the "Open the menu drawer" action (Admin → Navigation; e.g. "Menu" in the phone bottom bar);
  // href="#drawer" is the no-JS fallback
  $$('[data-nav-action="drawer"]').forEach((a) => on(a, 'click', (e) => { e.preventDefault(); openDrawer(); }));
  // drawer sub-menus: the button beside a link shows or hides its items
  $$('.dn-toggle').forEach((b) => on(b, 'click', () => {
    const sub = document.getElementById(b.getAttribute('aria-controls') || '');
    if (!sub) return;
    const open = b.getAttribute('aria-expanded') !== 'true';
    b.setAttribute('aria-expanded', open ? 'true' : 'false');
    sub.hidden = !open;
  }));
  // nested drop-downs of the main menu open to the left when there is no room on the right
  $$('.tp-menu .drop-item').forEach((li) => {
    const place = () => {
      const sub = li.querySelector(':scope > .drop');
      if (!sub) return;
      li.classList.remove('flip');
      const r = li.getBoundingClientRect();
      if (r.right + Math.max(sub.offsetWidth, 208) > document.documentElement.clientWidth - 8) li.classList.add('flip');
    };
    on(li, 'mouseenter', place);
    on(li, 'focusin', place);
  });
  on($('#drawerClose'), 'click', closeDrawer);
  on(overlay, 'click', closeDrawer);
  on(document, 'keydown', (e) => { if (e.key === 'Escape') closeDrawer(); });

  /* ----------  4. Sticky nav logo + back-to-top  ---------- */
  const toTop = $('#toTop');
  const tpNav = $('.tp-nav');
  function onScroll() {
    const y = window.scrollY;
    if (toTop) toTop.classList.toggle('show', y > 500);
    // reveal the compact logo inside the sticky nav once the top brand row scrolls away
    if (tpNav) tpNav.classList.toggle('show-logo', tpNav.getBoundingClientRect().top <= 0 && y > 0);
  }
  on(window, 'scroll', onScroll, { passive: true });
  on(toTop, 'click', () => window.scrollTo({ top: 0 }));
  onScroll();


  /* ----------  6. Search: header icons are plain links to /search; bottom-nav button fallback  ---------- */
  $$('button.bn-search').forEach((b) => on(b, 'click', () => { window.location.href = '/search'; }));
  // Real search forms (e.g. the search page) submit natively to their action.

  /* ----------  8b. Trending Videos — click-to-play YouTube  ---------- */
  $$('.tv-card[data-yt]').forEach((card) => {
    const thumb = $('.tv-thumb', card);
    on(thumb, 'click', () => {
      const id = card.getAttribute('data-yt');
      if (!id || thumb.querySelector('iframe')) return;
      if (!/^[A-Za-z0-9_-]{6,20}$/.test(id)) return;   // a YouTube video id only; never markup
      const f = document.createElement('iframe');
      f.src = 'https://www.youtube-nocookie.com/embed/' + id + '?autoplay=1&rel=0';
      f.title = 'YouTube video player';
      f.allow = 'accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share';
      f.allowFullscreen = true;
      thumb.replaceChildren(f);
    });
  });

  /* ----------  8. Copy-link share button  ---------- */
  $$('.js-copy').forEach((b) => on(b, 'click', async (e) => {
    e.preventDefault();
    try {
      await navigator.clipboard.writeText(window.location.href);
      const old = b.getAttribute('title');
      b.setAttribute('title', 'Link copied!');
      b.style.background = '#16a34a';
      setTimeout(() => { b.setAttribute('title', old || ''); b.style.background = ''; }, 1500);
    } catch (err) { alert('Link: ' + window.location.href); }
  }));

  /* ----------  9b. Share buttons: copy link (Clipboard API, then a selection fallback) + the device's share sheet  ---------- */
  const say = (msg) => {                                           // one polite live region for share messages
    let r = document.getElementById('cs-live');
    if (!r) { r = document.createElement('span'); r.id = 'cs-live'; r.className = 'sr-only'; r.setAttribute('role', 'status'); r.setAttribute('aria-live', 'polite'); document.body.appendChild(r); }
    r.textContent = ''; setTimeout(() => { r.textContent = msg; }, 30);
  };
  const copyText = async (text) => {
    try { if (navigator.clipboard && window.isSecureContext) { await navigator.clipboard.writeText(text); return true; } } catch (err) { /* fall back */ }
    const t = document.createElement('textarea');
    t.value = text; t.setAttribute('readonly', ''); t.style.cssText = 'position:fixed;top:0;left:0;opacity:0;pointer-events:none';
    document.body.appendChild(t); t.select();
    let ok = false;
    try { ok = document.execCommand('copy'); } catch (err) { ok = false; }
    t.remove();
    return ok;
  };
  const copied = (b) => {
    b.classList.add('copied'); b.setAttribute('data-tip', 'Copied!');
    say('Link copied to the clipboard.');
    clearTimeout(b._cpT); b._cpT = setTimeout(() => { b.classList.remove('copied'); b.removeAttribute('data-tip'); }, 1800);
  };
  const copyLink = async (b, url) => {
    if (await copyText(url)) { copied(b); } else { window.prompt('Copy this link:', url); }
  };
  $$('.cs-cp').forEach((b) => on(b, 'click', (e) => {
    e.preventDefault(); e.stopPropagation();
    copyLink(b, b.getAttribute('data-share-url') || window.location.href);
  }));
  if (!navigator.share) {                                          // no share sheet here: say what the button does
    $$('.cs-sh').forEach((b) => { b.setAttribute('title', 'Copy link to share'); b.setAttribute('aria-label', 'Copy link to share'); });
  }
  $$('.cs-sh').forEach((b) => on(b, 'click', (e) => {
    e.preventDefault(); e.stopPropagation();
    const url = b.getAttribute('data-share-url') || window.location.href;
    const title = b.getAttribute('data-share-title') || document.title;
    if (navigator.share) {
      navigator.share({ title: title, url: url }).catch(() => {});  // closing the share sheet is not an error
    } else {
      copyLink(b, url);                                            // no share sheet (most desktops): the link is copied instead
    }
  }));

  /* ----------  9c. Share-count tracking — ping share.php once per article per session  ---------- */
  (function(){
    const shareUrl = (document.querySelector('meta[name="share-url"]') || {}).content || '/share.php';
    const csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
    const pinged = {};
    $$('.card-share[data-id]').forEach((box) => {
      const id = box.getAttribute('data-id');
      if (!id || id === '0') return;
      $$('.cs', box).forEach((btn) => on(btn, 'click', () => {
        if (pinged[id]) return;
        pinged[id] = true;
        try {
          fetch(shareUrl, { method: 'POST', credentials: 'same-origin', keepalive: true,
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: 'id=' + encodeURIComponent(id) + '&_csrf=' + encodeURIComponent(csrf) });
        } catch (e) {}
      }));
    });
  })();

  /* ----------  10. Live clock in topbar (Hindi date)  ---------- */
  const dateEl = $('#liveDate');
  if (dateEl) {
    try {
      const now = new Date();
      const fmt = new Intl.DateTimeFormat('en-IN', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
      dateEl.textContent = fmt.format(now);
    } catch (e) { /* keep server-rendered fallback */ }
  }
  // English edition date (News-style header): "Thursday, 17 September 2026"
  const tpDate = $('#tpDate');
  if (tpDate) {
    try {
      tpDate.textContent = new Intl.DateTimeFormat('en-IN', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' }).format(new Date());
    } catch (e) { /* keep fallback text */ }
  }

  /* ----------  12. Mobile menu strip — horizontal scroll arrows (every main-menu bar)  ---------- */
  $$('.tp-menu').forEach((catMenu) => {
    const catWrap = catMenu.parentElement;
    if (!catWrap) return;
    const mkArrow = (dir, glyph) => {
      const b = document.createElement('button');
      b.type = 'button';
      b.className = 'tp-nav-arrow tp-nav-arrow-' + dir;
      b.setAttribute('aria-label', dir === 'left' ? 'Scroll the menu left' : 'Scroll the menu right');
      b.innerHTML = glyph;
      return b;
    };
    /* Font Awesome chevron-left / chevron-right (same set as icon() in helpers.php) */
    const chev = (vb, d) => '<svg class="icon" viewBox="' + vb + '" aria-hidden="true" focusable="false"><path d="' + d + '"/></svg>';
    const aL = mkArrow('left', chev('0 0 320 512', 'M9.4 233.4c-12.5 12.5-12.5 32.8 0 45.3l192 192c12.5 12.5 32.8 12.5 45.3 0s12.5-32.8 0-45.3L77.3 256 246.6 86.6c12.5-12.5 12.5-32.8 0-45.3s-32.8-12.5-45.3 0l-192 192z'));
    const aR = mkArrow('right', chev('0 0 320 512', 'M310.6 233.4c12.5 12.5 12.5 32.8 0 45.3l-192 192c-12.5 12.5-32.8 12.5-45.3 0s-12.5-32.8 0-45.3L242.7 256 73.4 86.6c-12.5-12.5-12.5-32.8 0-45.3s32.8-12.5 45.3 0l192 192z'));
    catWrap.insertBefore(aL, catMenu);
    catWrap.insertBefore(aR, catMenu.nextSibling);
    const STEP = 180;
    const sync = () => {
      const visible = catMenu.offsetParent !== null;   // another device's copy of the menu is hidden
      const max = catMenu.scrollWidth - catMenu.clientWidth - 2;
      aL.classList.toggle('show', visible && catMenu.scrollLeft > 2);
      aR.classList.toggle('show', visible && catMenu.scrollLeft < max);
    };
    on(aL, 'click', () => catMenu.scrollBy({ left: -STEP }));
    on(aR, 'click', () => catMenu.scrollBy({ left: STEP }));
    on(catMenu, 'scroll', sync, { passive: true });
    on(window, 'resize', sync);
    on(window, 'load', sync);
    // bring the active item into view (centre it in the scroll strip)
    const activeCat = catMenu.querySelector(':scope > li > a.active');
    if (activeCat) {
      catMenu.scrollLeft += activeCat.getBoundingClientRect().left - catMenu.getBoundingClientRect().left
        - catMenu.clientWidth / 2 + activeCat.offsetWidth / 2;
    }
    sync();
  });

  /* ----------  13. Like (AJAX toggle) + comment link  ---------- */
  const csrfTok = ($('meta[name="csrf-token"]') || {}).content || '';
  const likeUrl = ($('meta[name="like-url"]') || {}).content || '/like.php';
  function numShort(n) {
    n = +n || 0;
    if (n >= 1e6) return (n / 1e6).toFixed(n % 1e6 ? 1 : 0).replace(/\.0$/, '') + 'M';
    if (n >= 1e3) return (n / 1e3).toFixed(n % 1e3 ? 1 : 0).replace(/\.0$/, '') + 'k';
    return '' + n;
  }
  $$('.cs-like').forEach((btn) => on(btn, 'click', async (e) => {
    e.preventDefault(); e.stopPropagation();
    if (btn.dataset.busy) return;
    btn.dataset.busy = '1';
    try {
      const res = await fetch(likeUrl, {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: 'id=' + encodeURIComponent(btn.getAttribute('data-id')) + '&_csrf=' + encodeURIComponent(csrfTok)
      });
      const data = await res.json();
      if (data && data.ok) {
        btn.classList.toggle('liked', !!data.liked);
        const n = btn.querySelector('.n');
        if (n) n.textContent = numShort(data.likes);
        btn.setAttribute('title', Number(data.likes).toLocaleString('en-IN') + ' likes');
      }
    } catch (err) { /* network error — leave UI unchanged */ }
    finally { delete btn.dataset.busy; }
  }));

  /* rotating ad sliders — fade through multiple ads in one placement */
  document.querySelectorAll('.ad-slider').forEach((slider) => {
    const slides = slider.querySelectorAll('.ad-slide');
    if (slides.length < 2) return;
    let i = 0;
    setInterval(() => {
      slides[i].classList.remove('active');
      i = (i + 1) % slides.length;
      slides[i].classList.add('active');
    }, 5000);
  });

  /* ---- Main menu: sub-menus open with their caret button (click, tap, Enter / Space), close with Escape or a click
     elsewhere; one open at a time. Hover keeps opening them with a mouse (site.css). ---- */
  (function(){
    var btns = [].slice.call(document.querySelectorAll('.tp-menu .mi-tg'));
    if (!btns.length) return;
    function close(except){
      btns.forEach(function(b){ if (b !== except && b.getAttribute('aria-expanded') === 'true') { b.setAttribute('aria-expanded', 'false'); b.parentNode.classList.remove('open'); } });
    }
    btns.forEach(function(b){
      b.addEventListener('click', function(e){
        e.stopPropagation();
        var open = b.getAttribute('aria-expanded') !== 'true';
        close(b);
        b.setAttribute('aria-expanded', open ? 'true' : 'false');
        b.parentNode.classList.toggle('open', open);
        if (open) {                            // a drop-down that would run past the window's right edge opens to the left
          var d = b.parentNode.querySelector(':scope > .drop');
          if (d) { d.style.left = ''; d.style.right = ''; if (d.getBoundingClientRect().right > document.documentElement.clientWidth - 8) { d.style.left = 'auto'; d.style.right = '0'; } }
        }
      });
      b.parentNode.addEventListener('keydown', function(e){
        if (e.key === 'Escape' && b.getAttribute('aria-expanded') === 'true') { close(); b.focus(); }
      });
      b.parentNode.addEventListener('focusout', function(e){
        if (!b.parentNode.contains(e.relatedTarget)) { b.setAttribute('aria-expanded', 'false'); b.parentNode.classList.remove('open'); }
      });
    });
    document.addEventListener('click', function(){ close(); });
  })();

  /* ---- Main menu: items that don't fit in the bar (or beyond the menu's "visible items", data-max) move into "More" ---- */
  [].slice.call(document.querySelectorAll('ul.tp-menu[data-fit]')).forEach(function fitMenu(ul){
    var more = ul.querySelector(':scope > .tp-more'), drop = more && more.querySelector(':scope > .drop');
    if (!more || !drop) return;
    var items = [].slice.call(ul.querySelectorAll(':scope > li.mi'));
    var max = parseInt(ul.getAttribute('data-max') || '0', 10) || 0;
    var nav = ul.closest('.tp-nav'), right = nav && nav.querySelector('.tp-nav-right');
    var mobile = window.matchMedia('(max-width:768px)');   // = site.css nav breakpoint
    function limit(){
      return right && right.offsetParent !== null ? right.getBoundingClientRect().left - 12 : ul.parentNode.getBoundingClientRect().right;
    }
    function shown(li){ return li.offsetParent !== null || getComputedStyle(li).display !== 'none'; }
    function fits(){
      var last = more.hidden ? (items.filter(function(li){ return li.parentNode === ul && shown(li); }).pop() || ul.lastElementChild) : more;
      return last.getBoundingClientRect().right <= limit();
    }
    function run(){
      items.forEach(function(li){ ul.insertBefore(li, more); });   // everything back in the bar, in order
      more.hidden = true;
      if (mobile.matches || ul.offsetParent === null) return;   // phones: the bar scrolls sideways; a hidden copy: nothing to fit
      var inBar = items.filter(shown);
      if (max > 0 && inBar.length > max) {                       // the admin's number of visible items
        inBar.slice(max).forEach(function(li){ drop.appendChild(li); });
        inBar = inBar.slice(0, max);
        more.hidden = false;
      }
      if (!fits()) {
        more.hidden = false;
        while (inBar.length && !fits()) { drop.insertBefore(inBar.pop(), drop.firstChild); }
      }
      more.classList.toggle('has-active', !!drop.querySelector('a.active'));
    }
    var raf = 0;
    function queue(){ cancelAnimationFrame(raf); raf = requestAnimationFrame(run); }
    run();
    window.addEventListener('resize', queue);
    if (document.fonts && document.fonts.ready) document.fonts.ready.then(queue);
    if (nav && window.MutationObserver) new MutationObserver(queue).observe(nav, { attributes: true, attributeFilter: ['class'] });
    var mb = more.querySelector('.tp-more-btn');
    function setOpen(v){
      more.classList.toggle('open', v); mb.setAttribute('aria-expanded', v ? 'true' : 'false');
      if (v && drop) {                       // never taller than the space below the button (short landscape screens)
        var top = mb.getBoundingClientRect().bottom;
        drop.style.setProperty('--drop-max', Math.max(160, Math.round(window.innerHeight - top - 12)) + 'px');
      }
    }
    mb.addEventListener('click', function(e){ e.stopPropagation(); setOpen(!more.classList.contains('open')); });
    document.addEventListener('click', function(e){ if (!more.contains(e.target)) setOpen(false); });
    more.addEventListener('keydown', function(e){ if (e.key === 'Escape') { setOpen(false); mb.focus(); } });
  });


  /* Load More: progressive enhancement over the numbered pager (which stays in the HTML for
     crawlers and no-JS readers). Fetches ?partial=1, skips items already on the page (data-key),
     shows placeholders while loading, says how many are left, and offers a retry on errors. */
  document.querySelectorAll('[data-load-more]').forEach(function (box) {
    var btn = box.querySelector('button'), status = box.querySelector('.lm-status'), label = btn.querySelector('.lm-tx');
    var feed = box.parentNode.querySelector('[data-feed]'), pager = box.parentNode.querySelector('.dyn-pager');
    if (!feed || !window.fetch) return;
    box.hidden = false; box.setAttribute('data-ready', '');
    if (pager) pager.hidden = true;
    var page = parseInt(btn.getAttribute('data-page'), 10), pages = parseInt(btn.getAttribute('data-pages'), 10), busy = false;
    var noun = btn.getAttribute('data-noun') || 'stories', total = parseInt(btn.getAttribute('data-total') || '0', 10);
    function keys() { var s = {}; feed.querySelectorAll('[data-key]').forEach(function (n) { s[n.getAttribute('data-key')] = 1; }); return s; }
    function idle() {
      var shown = feed.children.length, left = total > 0 ? Math.max(0, total - shown) : 0;
      label.textContent = 'Load more ' + noun + (left > 0 ? ' (' + left.toLocaleString() + ' left)' : '');
    }
    idle();
    btn.addEventListener('click', function () {
      if (busy) return;
      busy = true; btn.setAttribute('aria-busy', 'true'); btn.disabled = true; label.textContent = 'Loading…';
      status.classList.remove('is-error'); status.textContent = '';
      var skel = [];
      for (var i = 0; i < 3; i++) { var sk = document.createElement('div'); sk.className = 'skel'; sk.setAttribute('aria-hidden', 'true'); feed.appendChild(sk); skel.push(sk); }
      var url = new URL(btn.getAttribute('data-next'), location.href);
      url.searchParams.set('page', String(page + 1));
      url.searchParams.set('partial', '1');
      fetch(url.toString(), { headers: { 'X-Requested-With': 'fetch' }, credentials: 'same-origin' })
        .then(function (r) { if (!r.ok) throw new Error(r.status); return r.text(); })
        .then(function (html) {
          skel.forEach(function (x) { x.remove(); });
          var tpl = document.createElement('template'); tpl.innerHTML = html.trim();
          var have = keys(), added = [];
          Array.prototype.slice.call(tpl.content.children).forEach(function (n) {
            var k = n.getAttribute('data-key');
            if (k && have[k]) return;   /* never show an item twice */
            feed.appendChild(n); added.push(n);
          });
          page += 1;
          status.textContent = added.length + ' more ' + noun + ' loaded. Page ' + page + ' of ' + pages + '.';
          var link = added[0] && (added[0].querySelector('h2 a[href], h3 a[href]') || added[0].querySelector('a[href]'));
          if (link) link.focus({ preventScroll: true });
          if (page >= pages) { box.remove(); if (pager) pager.hidden = false; return; }
          idle();
        })
        .catch(function () {
          skel.forEach(function (x) { x.remove(); });
          label.textContent = 'Try again';
          status.textContent = 'Could not load more ' + noun + '. Check your connection and try again.';
          status.classList.remove('sr-only'); status.classList.add('is-error');
        })
        .then(function () { busy = false; btn.disabled = false; btn.removeAttribute('aria-busy'); });
    });
  });

  /* Reading progress bar on article pages */
  (function () {
    var bar = document.querySelector('.read-progress span'), body = document.querySelector('[data-article-body]');
    if (!bar || !body) return;
    var raf = 0;
    function draw() {
      raf = 0;
      var r = body.getBoundingClientRect(), total = r.height - window.innerHeight * 0.6;
      var p = total > 0 ? Math.min(1, Math.max(0, -r.top / total)) : 1;
      bar.style.transform = 'scaleX(' + p.toFixed(3) + ')';
    }
    window.addEventListener('scroll', function () { if (!raf) raf = requestAnimationFrame(draw); }, { passive: true });
    window.addEventListener('resize', draw);
    draw();
  })();


  /* Breaking ticker: moving content needs a pause control (WCAG 2.2.2). The choice is remembered. */
  (function () {
    const box = document.querySelector('.bv-breaking'), btn = box && box.querySelector('.bv-br-pause');
    if (!btn) return;
    const reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    let paused = reduced;
    try { if (localStorage.getItem('btn-ticker-paused') === '1') paused = true; } catch (e) {}
    const apply = () => {
      box.classList.toggle('is-paused', paused);
      btn.setAttribute('aria-pressed', paused ? 'true' : 'false');
      btn.setAttribute('aria-label', paused ? 'Play the headline ticker' : 'Pause the headline ticker');
      btn.title = paused ? 'Play' : 'Pause';
    };
    btn.hidden = reduced;              // nothing moves for reduced-motion users (the list scrolls instead)
    btn.addEventListener('click', () => { paused = !paused; try { localStorage.setItem('btn-ticker-paused', paused ? '1' : '0'); } catch (e) {} apply(); });
    apply();
  })();

  /* Rich content (story text, pages, live updates): an image that cannot load keeps its box and shows its
     description (typography.css img.is-broken); galleries get the lightbox (assets/js/lightbox.js, loaded only
     when the page has one) */
  (function (me) {
    const broken = (img) => { if (img.getAttribute('src')) img.classList.add('is-broken'); };
    $$(':is(.dyn-article-body, .page-body, .prose) img').forEach((img) => {
      if (img.complete && img.naturalWidth === 0 && img.currentSrc) broken(img);
      else img.addEventListener('error', () => broken(img), { once: true });
    });
    // the lightbox is this site's own script: any other address in the attribute is ignored
    const own = (value) => {
      try { if (!String(value || '').trim()) return ''; const u = new URL(String(value), location.href); return u.origin === location.origin ? encodeURI(u.href).replace(/%25([0-9A-F]{2})/gi, '%$1') : ''; } catch (e) { return ''; }
    };
    const src = own(me && me.getAttribute('data-lightbox'));
    if (src && $('figure.gallery img, figure.mg img')) {
      const s = document.createElement('script'); s.src = src; s.defer = true; document.head.appendChild(s);
    }
  })(document.currentScript);

  /* Card pictures (16:9 and story frames): one that cannot load is hidden, so the card shows its neutral frame instead
     of the browser's broken-image icon. Load errors do not bubble: one capturing listener covers images added later. */
  (function () {
    const gone = (img) => { if (img.getAttribute('src')) img.classList.add('is-gone'); };
    document.addEventListener('error', (e) => { const t = e.target; if (t && t.tagName === 'IMG' && t.closest('.media-frame')) gone(t); }, true);
    $$('.media-frame img').forEach((img) => { if (img.complete && img.naturalWidth === 0 && img.currentSrc) gone(img); });
  })();

  /* Breaking ticker: close for this visit (comes back when the headlines change) */
  (function () {
    const wrap = document.getElementById('bv-ticker'), x = wrap && wrap.querySelector('.bv-br-close');
    if (!x) return;
    x.addEventListener('click', () => {
      try { sessionStorage.setItem('rt-ticker-closed', wrap.getAttribute('data-sig')); } catch (e) {}
      const next = document.getElementById('main-content');
      wrap.hidden = true;
      if (next) { next.setAttribute('tabindex', '-1'); next.focus({ preventScroll: true }); }
    });
  })();

  /* ----------  Home top band: side columns as long as the centre  ----------
     The server fills the left and right columns to about the centre's height from estimates, and adds a few more
     stories hidden (data-spare). Once the fonts are in, each side column that stands beside the centre shows spares,
     one at a time, while it stays shorter than the centre; a spare that would make it longer stays hidden. A story
     that already appears elsewhere on the page is never shown twice. Stacked layouts (phones) keep the spares hidden. */
  (function () {
    const band = $('.hm-top');
    const centre = band && $('.hm-centre', band);
    if (!centre || !$('[data-spare]', band)) return;
    const contentBottom = (col) => {
      const kids = $$(':scope > *', col).filter((k) => !k.hidden && k.offsetParent !== null);
      let b = col.getBoundingClientRect().top;
      kids.forEach((k) => { b = Math.max(b, k.getBoundingClientRect().bottom); });
      // the last visible list item, inside a widget, is the real end of a column
      const items = $$('[data-spare], li, article', col).filter((k) => !k.hidden && k.offsetParent !== null);
      if (items.length) b = Math.max(...items.map((k) => k.getBoundingClientRect().bottom));
      return b;
    };
    const hrefOf = (el) => { const a = $('h3 a, a:not(.kicker)', el); return a ? a.getAttribute('href') : ''; };
    const balance = () => {
      const spares = $$('[data-spare]', band);
      spares.forEach((s) => { s.hidden = true; });
      const centreTop = centre.getBoundingClientRect().top;
      const target = contentBottom(centre);
      ['.hm-right', '.hm-left'].forEach((sel) => {
        const col = $(sel, band);
        if (!col || Math.abs(col.getBoundingClientRect().top - centreTop) > 4) return;   // not beside the centre
        for (const s of $$('[data-spare]', col)) {
          const href = hrefOf(s);
          const shown = href !== '' && $$('a[href="' + CSS.escape(href) + '"]').some((a) => !a.closest('[data-spare]') && a.offsetParent !== null);
          if (shown) continue;
          s.hidden = false;
          if (contentBottom(col) > target + 2) { s.hidden = true; break; }
        }
      });
    };
    let t = 0;
    const later = () => { clearTimeout(t); t = setTimeout(balance, 120); };
    (document.fonts && document.fonts.ready ? document.fonts.ready : Promise.resolve()).then(balance);
    window.addEventListener('load', balance);
    window.addEventListener('resize', later);
  })();

})();
