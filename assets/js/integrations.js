/* Integrations & Monetization on public pages (App\Integrations\Render).
 *  - <template data-rt-run data-consent="analytics|advertising|functional" data-media="…" data-cap="N">: inert code that
 *    runs once its consent is given, the screen matches, and (for capped ads) it has not been shown N times this visit.
 *    Scripts are re-created so they execute, in order: an external script without async/defer is waited for.
 *  - The cookie banner (#rt-consent): Accept all / Reject optional / Customize; the choice is kept in localStorage
 *    ("rt_consent") and a first-party cookie, sent to Google Consent Mode, and can be changed under "Cookie preferences".
 *    Withdrawing a consent reloads the page, because scripts that already ran cannot be stopped. */
(function () {
  'use strict';
  var KEY = 'rt_consent';
  var box = document.getElementById('rt-consent');
  var C = window.RTConsent || { v: 1, state: null, has: function (k) { return k === 'necessary'; } };
  window.RTConsent = C;

  function allowed(t) {
    var c = t.getAttribute('data-consent');
    if (c && box && !C.has(c)) { return false; }               // without the banner nothing waits for consent
    var m = t.getAttribute('data-media');
    if (m && !(window.matchMedia && matchMedia(m).matches)) { return false; }
    var cap = parseInt(t.getAttribute('data-cap') || '0', 10);
    if (cap > 0) {
      var k = 'rt_cap_' + t.getAttribute('data-cap-key'), n = 0;
      try { n = parseInt(sessionStorage.getItem(k) || '0', 10); } catch (e) {}
      if (n >= cap) { return false; }
      try { sessionStorage.setItem(k, String(n + 1)); } catch (e) {}
    }
    return true;
  }

  /* Insert the template's nodes after it; scripts are re-created so the browser runs them, one after another. */
  function run(t) {
    t.setAttribute('data-rt-done', '1');
    var nodes = Array.prototype.slice.call(t.content.childNodes);
    var parent = t.parentNode, anchor = t.nextSibling;
    (function next(i) {
      if (i >= nodes.length) { return; }
      var n = nodes[i];
      if (n.nodeType === 1 && n.tagName === 'SCRIPT') {
        var s = document.createElement('script');
        for (var a = 0; a < n.attributes.length; a++) { s.setAttribute(n.attributes[a].name, n.attributes[a].value); }
        if (n.src) {
          var wait = !n.hasAttribute('async') && !n.hasAttribute('defer');
          if (wait) { s.async = false; s.onload = s.onerror = function () { next(i + 1); }; }
          s.src = n.src;
          parent.insertBefore(s, anchor);
          if (!wait) { next(i + 1); }
          return;
        }
        s.text = n.textContent;
        parent.insertBefore(s, anchor);
        next(i + 1);
        return;
      }
      parent.insertBefore(document.importNode(n, true), anchor);
      next(i + 1);
    })(0);
  }

  function runAll() {
    var ts = document.querySelectorAll('template[data-rt-run]:not([data-rt-done])');
    for (var i = 0; i < ts.length; i++) { if (allowed(ts[i])) { run(ts[i]); } }
  }

  runAll();
  if (!box) { return; }

  /* ---------------------------------------------------------------- banner */
  var v = parseInt(box.getAttribute('data-version'), 10) || 1;
  var prefs = document.getElementById('rtc-prefs');
  var saveBtn = box.querySelector('[data-rtc="save"]');
  var custom = box.querySelector('[data-rtc="custom"]');
  var opener = null;

  function g(b) { return b ? 'granted' : 'denied'; }
  function store(st) {
    var old = C.state;
    C.state = st;
    try { localStorage.setItem(KEY, JSON.stringify(st)); } catch (e) {}
    document.cookie = KEY + '=' + encodeURIComponent([st.v, st.analytics ? 1 : 0, st.advertising ? 1 : 0, st.functional ? 1 : 0].join('.'))
      + ';path=/;max-age=' + (180 * 86400) + ';SameSite=Lax' + (location.protocol === 'https:' ? ';Secure' : '');
    if (typeof window.gtag === 'function') {
      gtag('consent', 'update', { ad_storage: g(st.advertising), ad_user_data: g(st.advertising), ad_personalization: g(st.advertising),
        analytics_storage: g(st.analytics), functionality_storage: g(st.functional), personalization_storage: g(st.functional) });
    }
    var withdrawn = old && ['analytics', 'advertising', 'functional'].some(function (k) { return old[k] && !st[k]; });
    close();
    if (withdrawn) { location.reload(); return; }
    runAll();
  }
  function choice(all) {
    return { v: v, t: Date.now(), analytics: all, advertising: all, functional: all };
  }
  function show(withPrefs) {
    opener = document.activeElement;
    box.hidden = false;
    var st = C.state || {};
    ['analytics', 'advertising', 'functional'].forEach(function (k) { var i = prefs.querySelector('[name="' + k + '"]'); if (i) { i.checked = !!st[k]; } });
    togglePrefs(!!withPrefs);
    var f = box.querySelector(withPrefs ? '#rtc-prefs input:not([disabled])' : '[data-rtc="all"]');
    if (f) { f.focus(); }
  }
  function close() {
    box.hidden = true;
    if (opener && opener.focus && document.contains(opener)) { opener.focus(); }
  }
  function togglePrefs(on) {
    prefs.hidden = !on;
    saveBtn.hidden = !on;
    custom.setAttribute('aria-expanded', on ? 'true' : 'false');
  }

  box.addEventListener('click', function (e) {
    var b = e.target.closest('[data-rtc]');
    if (!b) { return; }
    var a = b.getAttribute('data-rtc');
    if (a === 'all') { store(choice(true)); }
    else if (a === 'reject') { store(choice(false)); }
    else if (a === 'custom') { togglePrefs(prefs.hidden); if (!prefs.hidden) { var f = prefs.querySelector('input:not([disabled])'); if (f) { f.focus(); } } }
    else if (a === 'save') {
      var st = choice(false);
      ['analytics', 'advertising', 'functional'].forEach(function (k) { var i = prefs.querySelector('[name="' + k + '"]'); st[k] = !!(i && i.checked); });
      store(st);
    }
  });
  box.addEventListener('keydown', function (e) { if (e.key === 'Escape' && C.state) { close(); } });   // only once a choice exists
  document.addEventListener('click', function (e) {
    if (e.target.closest('[data-rtc-open]')) { e.preventDefault(); show(true); }
  });

  if (!C.state) { show(false); }                              // first visit or a new consent version: ask
})();
