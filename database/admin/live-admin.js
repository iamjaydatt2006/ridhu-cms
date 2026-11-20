/* Live blog admin: Quick update and update actions without a page reload (live-api.php).
 * Without JavaScript the same forms post to live-updates.php. Each Quick update submission carries a one-time
 * token, so a double click or a retried request never creates two updates; buttons are disabled while sending. */
(function () {
  'use strict';
  var API = 'live-api.php';
  var CSRF = (document.querySelector('meta[name="admin-csrf"]') || {}).content || '';

  function token() {
    var b = new Uint8Array(16);
    (window.crypto || window.msCrypto).getRandomValues(b);
    return Array.prototype.map.call(b, function (x) { return ('0' + x.toString(16)).slice(-2); }).join('');
  }
  function post(data) {
    return fetch(API, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF': CSRF, Accept: 'application/json' },
      body: JSON.stringify(data)
    }).then(function (res) {
      return res.json().catch(function () { return { ok: false, error: 'Unexpected answer from the server (HTTP ' + res.status + ').' }; });
    }, function () { return { ok: false, error: 'Network error. Check the connection and try again.' }; });
  }
  function busy(form, on) {
    form.setAttribute('aria-busy', on ? 'true' : 'false');
    form.querySelectorAll('button').forEach(function (b) { b.disabled = on; });
  }
  function status(text) {
    var s = document.querySelector('[data-lu-status]');
    if (s) { s.textContent = ''; setTimeout(function () { s.textContent = text; }, 30); }
  }
  /* Put a fresh list on the page (Live updates page) */
  function showList(html, count) {
    var wrap = document.querySelector('[data-lu-wrap]');
    if (wrap && typeof html === 'string') { wrap.innerHTML = html; }
    var c = document.querySelector('[data-lu-count]');
    if (c && wrap) { var l = wrap.querySelector('[data-lu-list]'); if (l) { c.textContent = l.getAttribute('data-count'); } }
    var p = document.querySelector('[data-lu-published]');
    if (p && typeof count === 'number') { p.textContent = count; }
  }

  /* ---------- Quick update ---------- */
  document.querySelectorAll('form[data-live-quick]').forEach(function (form) {
    var msg = form.querySelector('[data-lq-msg]');
    var tok = form.querySelector('[data-lq-token]');
    var sched = form.querySelector('[data-lq-sched]');
    var sending = false;
    function say(text, bad) { msg.textContent = text; msg.classList.toggle('is-bad', !!bad); msg.classList.toggle('is-ok', !bad && !!text); }

    form.addEventListener('keydown', function (e) {
      if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') {
        e.preventDefault();
        var p = form.querySelector('[data-primary]');
        if (p) { form.requestSubmit ? form.requestSubmit(p) : p.click(); }
      }
    });
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      if (sending) { return; }                       // second click while the first is on its way
      var op = (e.submitter && e.submitter.value) || (form.querySelector('[data-primary]') || {}).value || 'draft';
      if (op === 'schedule' && sched && !sched.value) {
        var d = sched.closest('details'); if (d) { d.open = true; }
        sched.focus();
        say('Choose the date and time to publish it.', true);
        return;
      }
      var fd = new FormData(form);
      var data = { action: 'save', op: op };
      fd.forEach(function (v, k) { if (k !== '_csrf' && k !== 'quick' && k !== 'op') { data[k] = v; } });
      data.is_important = fd.get('is_important') ? 1 : 0;
      if (!String(data.heading || '').trim() && !String(data.body || '').trim() && !String(data.image || '').trim()) {
        say('Write a heading or some text first.', true);
        form.querySelector('textarea[name=body]').focus();
        return;
      }
      sending = true; busy(form, true); say('Saving…');
      post(data).then(function (r) {
        sending = false; busy(form, false);
        if (!r.ok) { say(r.error || 'Could not save the update.', true); return; }   // same token: a retry cannot duplicate
        say(r.message);
        status(r.message);
        form.reset();
        tok.value = token();                          // the next update is a new submission
        showList(r.list, r.published);
        form.querySelector('textarea[name=body]').focus();
      });
    });
  });

  /* ---------- update actions (pin, move, publish, unpublish, push, delete) ---------- */
  var wrap = document.querySelector('[data-lu-wrap]');
  if (wrap) {
    // delegated on the wrapper, so it runs before the admin's page-wide double-submit guard
    wrap.addEventListener('submit', function (e) {
      var form = e.target.closest('form[data-lu-op]');
      if (!form || e.defaultPrevented) { return; }
      e.preventDefault();
      if (form.getAttribute('aria-busy') === 'true') { return; }
      var op = e.submitter && e.submitter.value;
      if (!op) { return; }
      var uid = form.querySelector('[name=uid]').value;
      var art = form.querySelector('[name=article_id]').value;
      busy(form, true);
      post({ action: 'op', op: op, uid: uid, article_id: art }).then(function (r) {
        if (!r.ok) { busy(form, false); status(r.error); window.alert(r.error); return; }
        showList(r.list, r.published);
        status(r.message);
        // keep keyboard focus on the moved / changed update
        var li = document.getElementById('lu-' + uid);
        var again = li && li.querySelector('button[value="' + op + '"]');
        if (again) { again.focus(); } else if (li) { li.setAttribute('tabindex', '-1'); li.focus(); }
      });
    });
  }

  /* ---------- copy buttons (snippet) ---------- */
  document.querySelectorAll('[data-copy]').forEach(function (b) {
    b.addEventListener('click', function () {
      var t = document.querySelector(b.getAttribute('data-copy'));
      if (!t) { return; }
      var done = function () { var o = b.innerHTML; b.textContent = 'Copied'; setTimeout(function () { b.innerHTML = o; }, 1800); };
      if (navigator.clipboard) { navigator.clipboard.writeText(t.value).then(done, function () { t.select(); }); } else { t.select(); document.execCommand('copy'); done(); }
    });
  });
})();
