/* Ridhu CMS — Push notification admin pages (composer, templates, branding, history, subscribers).
 * Everything works without this file; it adds live previews, counts, template and story filling, the audience count,
 * the summary before sending, live sending progress and "use this browser as a test device". No dependencies. */
(function () {
  'use strict';
  var $ = function (s, r) { return (r || document).querySelector(s); };
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
  var CSRF = ($('meta[name="admin-csrf"]') || {}).content || '';
  function api(action, body) {
    if (!body) return fetch('push-api.php?action=' + encodeURIComponent(action) + (arguments[2] || ''), { credentials: 'same-origin' }).then(function (r) { return r.json(); });
    body.action = action;
    return fetch('push-api.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF': CSRF }, body: JSON.stringify(body) }).then(function (r) { return r.json(); });
  }
  function el(tag, cls, text) { var e = document.createElement(tag); if (cls) e.className = cls; if (text !== undefined) e.textContent = text; return e; }
  function debounce(fn, ms) { var t; return function () { clearTimeout(t); t = setTimeout(fn, ms); }; }

  /* ---------------------------------------------------------------- character counts, thumbnails */
  $$('[data-count-for]').forEach(function (c) {
    var i = document.getElementById(c.getAttribute('data-count-for'));
    var rec = +c.getAttribute('data-rec'), max = +c.getAttribute('data-max');
    function upd() {
      var n = Array.from ? Array.from(i.value).length : i.value.length;
      c.textContent = n + ' / ' + rec + (n > rec ? ' (may be cut off)' : '');
      c.classList.toggle('over', n > rec);
    }
    i.addEventListener('input', upd); upd();
  });
  function absUrl(u) { if (!u) return ''; try { return new URL(u, location.origin).href; } catch (e) { return ''; } }
  $$('input[data-thumb]').forEach(function (i) {
    var t = $(i.getAttribute('data-thumb'));
    function upd() { var v = i.value.trim(); if (!t) return; if (v && v.indexOf('{') < 0) { t.style.backgroundImage = 'url("' + absUrl(v).replace(/"/g, '%22') + '")'; t.classList.add('has'); } else { t.style.backgroundImage = ''; t.classList.remove('has'); } }
    i.addEventListener('input', upd); i.addEventListener('change', upd); upd();
  });

  /* ---------------------------------------------------------------- placeholders: insert at the last text field */
  var lastField = null;
  $$('[data-push-composer] input:not([type=hidden]), [data-push-composer] textarea').forEach(function (f) { f.addEventListener('focus', function () { lastField = f; }); });
  $$('[data-insert]').forEach(function (b) {
    b.addEventListener('click', function () {
      var f = lastField || $('#pf-title'); if (!f) return;
      var v = b.getAttribute('data-insert'), s = f.selectionStart || f.value.length, e = f.selectionEnd || s;
      f.value = f.value.slice(0, s) + v + f.value.slice(e);
      f.focus(); f.setSelectionRange(s + v.length, s + v.length);
      f.dispatchEvent(new Event('input', { bubbles: true }));
    });
  });

  /* ---------------------------------------------------------------- previews */
  var pv = $('[data-push-preview]');
  var form = $('[data-push-composer]');
  var SAMPLE = {
    '{site_name}': pv ? pv.getAttribute('data-site') : '', '{article_title}': 'Monsoon reaches the coast two days early, weather office says',
    '{article_url}': pv ? pv.getAttribute('data-url') : '/', '{article_image}': '', '{author_name}': 'Staff reporter', '{category_name}': 'Nation',
    '{publish_date}': new Date().toLocaleString(), '{excerpt}': 'Heavy rain is expected in the coastal districts over the next 48 hours.'
  };
  var ctx = null;                                                          // a chosen story's values
  function fill(v) {
    var c = ctx || SAMPLE;
    return String(v || '').replace(/\{[a-z_]+\}/g, function (m) { return c[m] !== undefined ? c[m] : (SAMPLE[m] || ''); }).trim();
  }
  function val(name) {
    if (!form) return '';
    var f = form.querySelector('[name="' + name + '"]') || form.querySelector('[data-push-field="' + name + '"]');
    if (!f) return '';
    return f.type === 'checkbox' ? (f.checked ? '1' : '') : f.value;
  }
  function data() {
    var d = {
      title: fill(val('title')) || (pv && pv.getAttribute('data-title')) || '', body: fill(val('body')),
      icon: fill(val('icon')) || (pv && pv.getAttribute('data-icon')) || '', image: fill(val('image')) || (pv && pv.getAttribute('data-image')) || '',
      badge: fill(val('badge')) || (pv && pv.getAttribute('data-badge')) || '', url: fill(val('url')) || (pv && pv.getAttribute('data-url')) || '',
      ri: val('options[require_interaction]'), actions: []
    };
    if (form && form.hasAttribute('data-branding')) {                   // branding page: show the chosen source images
      d.icon = val('icon_src') || d.icon; d.image = val('image_src') || d.image; d.badge = val('badge_src') || d.badge;
    }
    for (var i = 0; i < 2; i++) { var t = fill(val('actions[' + i + '][title]')); if (t) d.actions.push(t); }
    return d;
  }
  var NOTES = {
    'chrome-win': 'Windows shows the large image and up to two buttons. The text is cut after about 2 lines.',
    'chrome-mac': 'macOS shows the browser icon; the site icon appears on the right. Buttons are under “Options”; no large image.',
    'edge': 'Like Chrome on Windows: large image and buttons are shown.',
    'firefox': 'Firefox desktop shows no large image and no buttons; the badge is not used.',
    'android': 'Android shows the badge in the status bar, the icon on the right, the image when expanded and the buttons.',
    'firefox-android': 'Firefox for Android shows the icon and buttons; the large image is not shown.',
    'safari': 'Only for readers who added the site to their Home Screen (iOS 16.4+). The Home Screen icon is used; no image, no buttons.'
  };
  function render() {
    if (!pv) return;
    var stage = $('[data-pv-stage]', pv), kind = stage.getAttribute('data-pv-stage');
    var d = data(), host = pv.getAttribute('data-host');
    stage.textContent = '';
    stage.className = 'push-pv-stage pv-' + kind;
    var card = el('div', 'pv-card');
    var head = el('div', 'pv-head');
    var app = { 'chrome-win': 'Google Chrome', 'chrome-mac': 'Google Chrome', edge: 'Microsoft Edge', firefox: 'Firefox', android: 'Chrome', 'firefox-android': 'Firefox', safari: pv.getAttribute('data-site') }[kind];
    if (kind === 'android' || kind === 'firefox-android') {
      var b = el('span', 'pv-badge'); if (d.badge) { b.style.backgroundImage = 'url("' + absUrl(d.badge) + '")'; b.classList.add('has'); }
      head.appendChild(b); head.appendChild(el('span', 'pv-app', app + ' · ' + host + ' · now'));
    } else if (kind === 'safari') {
      head.appendChild(el('span', 'pv-app', app)); head.appendChild(el('span', 'pv-time', 'now'));
    } else {
      head.appendChild(el('span', 'pv-app', app)); head.appendChild(el('span', 'pv-time', kind === 'chrome-mac' ? 'now' : ''));
    }
    card.appendChild(head);
    var row = el('div', 'pv-row');
    var ic = el('span', 'pv-icon'); if (d.icon) { ic.style.backgroundImage = 'url("' + absUrl(d.icon) + '")'; ic.classList.add('has'); }
    var tx = el('div', 'pv-text');
    tx.appendChild(el('b', 'pv-title', d.title || 'Title'));
    if (kind === 'chrome-mac' || kind === 'firefox') tx.appendChild(el('span', 'pv-host', host));
    if (d.body) tx.appendChild(el('span', 'pv-body', d.body));
    if (kind === 'chrome-win' || kind === 'edge') tx.appendChild(el('span', 'pv-host', host));
    if (kind === 'android' || kind === 'firefox-android' || kind === 'chrome-mac') { row.appendChild(tx); row.appendChild(ic); } else { row.appendChild(ic); row.appendChild(tx); }
    card.appendChild(row);
    var imgOk = kind === 'chrome-win' || kind === 'edge' || kind === 'android';
    if (imgOk && d.image) { var im = el('span', 'pv-image'); im.style.backgroundImage = 'url("' + absUrl(d.image) + '")'; card.appendChild(im); }
    var actOk = kind === 'chrome-win' || kind === 'edge' || kind === 'android' || kind === 'firefox-android';
    if (actOk && d.actions.length) { var ac = el('div', 'pv-actions'); d.actions.forEach(function (a) { ac.appendChild(el('span', 'pv-btn', a)); }); card.appendChild(ac); }
    if (kind === 'chrome-mac' && d.actions.length) { card.appendChild(el('div', 'pv-actions', '')).appendChild(el('span', 'pv-btn', 'Options')); }
    stage.appendChild(card);
    var note = $('[data-pv-note]', pv);
    if (note) note.textContent = NOTES[kind] + (d.ri && (kind === 'chrome-win' || kind === 'edge' || kind === 'chrome-mac') ? ' Stays on screen until the reader acts.' : '') + (!ctx && /\{[a-z_]+\}/.test(val('title') + val('body')) ? ' Placeholders show a sample story.' : '');
  }
  if (pv) {
    $$('.push-pv-tab', pv).forEach(function (t) {
      t.addEventListener('click', function () {
        $$('.push-pv-tab', pv).forEach(function (o) { o.setAttribute('aria-selected', o === t ? 'true' : 'false'); });
        $('[data-pv-stage]', pv).setAttribute('data-pv-stage', t.getAttribute('data-pv'));
        render();
      });
    });
    if (form) { form.addEventListener('input', render); form.addEventListener('change', render); }
    render();
  }

  /* ---------------------------------------------------------------- template and story */
  var tplSel = $('#c-template');
  if (tplSel && form) {
    var tpls = []; try { tpls = JSON.parse(tplSel.getAttribute('data-templates') || '[]'); } catch (e) { tpls = []; }
    tplSel.addEventListener('change', function () {
      var t = tpls.filter(function (x) { return String(x.id) === tplSel.value; })[0];
      if (!t) return;
      if ((val('title') || val('body')) && !confirm('Replace the current text with the template “' + t.name + '”?')) return;
      var set = function (n, v) { var f = form.querySelector('[name="' + n + '"]'); if (!f) return; if (f.type === 'checkbox') f.checked = !!v; else f.value = v == null ? '' : v; f.dispatchEvent(new Event('input', { bubbles: true })); };
      ['title', 'body', 'icon', 'badge', 'image', 'url'].forEach(function (k) { set(k, t[k]); });
      for (var i = 0; i < 2; i++) { var a = (t.actions || [])[i] || {}; set('actions[' + i + '][title]', a.title || ''); set('actions[' + i + '][url]', a.url || ''); }
      var o = t.options || {};
      ['click', 'urgency', 'ttl', 'lang', 'dir', 'tag'].forEach(function (k) { if (o[k] !== undefined) set('options[' + k + ']', o[k]); });
      ['require_interaction', 'renotify', 'silent'].forEach(function (k) { set('options[' + k + ']', o[k]); });
      render();
    });
  }
  var artIn = $('#c-article'), artId = $('#c-article-id'), artList = $('#c-article-list');
  if (artIn && artId) {
    var found = {};
    var search = debounce(function () {
      api('articles', null, '&q=' + encodeURIComponent(artIn.value.trim())).then(function (r) {
        if (!r.ok) return;
        artList.textContent = ''; found = {};
        r.items.forEach(function (it) { var label = it.title + ' (#' + it.id + ', ' + it.status + ')'; found[label] = it.id; var o = document.createElement('option'); o.value = label; artList.appendChild(o); });
      });
    }, 250);
    function choose(id) {
      api('context', null, '&id=' + id).then(function (r) {
        if (!r.ok) return;
        ctx = r.context; artId.value = r.id;
        var help = $('#c-article-help'); if (help) help.textContent = 'Selected: #' + r.id + ' (' + r.status + '). Placeholders use this story.';
        render();
      });
    }
    artIn.addEventListener('input', function () {
      if (found[artIn.value]) { choose(found[artIn.value]); return; }
      if (artIn.value.trim() === '') { artId.value = '0'; ctx = null; render(); }
      search();
    });
    if (+artId.value > 0) choose(+artId.value);
  }

  /* ---------------------------------------------------------------- audience, schedule, summary */
  var countEl = $('[data-aud-count]');
  function audience() {
    var all = form && (form.querySelector('[name="audience_mode"]:checked') || {}).value !== 'filter';
    if (all) return {};
    var pick = function (n) { return $$('[name="aud[' + n + '][]"]:checked', form).map(function (c) { return c.value; }); };
    return { devices: pick('devices'), browsers: pick('browsers'), groups: pick('groups'), test: !!(form.querySelector('[name="aud[test]"]:checked')) };
  }
  var lastCount = null;
  var updCount = debounce(function () {
    if (!countEl) return;
    api('audience', { audience: audience() }).then(function (r) {
      if (!r.ok) return;
      lastCount = r;
      countEl.textContent = r.count.toLocaleString() + ' subscriber' + (r.count === 1 ? '' : 's') + ' will receive it (' + r.label + ').';
    });
  }, 200);
  if (form && countEl) {
    $$('[data-aud-mode]', form).forEach(function (r) { r.addEventListener('change', function () { var f = $('[data-aud-filters]', form); if (f) f.hidden = audience().devices === undefined; updCount(); }); });
    $$('[name^="aud["]', form).forEach(function (c) { c.addEventListener('change', updCount); });
    updCount();
  }
  $$('[data-when]').forEach(function (r) {
    r.addEventListener('change', function () {
      var later = form.querySelector('[name="when"]:checked').value === 'later';
      var box = $('[data-when-later]'); if (box) box.hidden = !later;
      var l = $('[data-send-label]'); if (l) l.textContent = later ? 'Review and schedule' : 'Review and send';
    });
  });
  var dlg = $('#push-summary');
  var sendBtn = $('[data-push-summary]');
  if (dlg && sendBtn && typeof dlg.showModal === 'function') {
    var okBtn = $('[data-summary-ok]', dlg), state = $('[data-summary-state]', dlg), sending = false;
    var rate = +(form.getAttribute('data-rate') || 0);
    sendBtn.addEventListener('click', function (e) {
      e.preventDefault();
      if (!val('title').trim()) { var t = $('#pf-title'); t.setAttribute('aria-invalid', 'true'); t.focus(); return; }
      var later = form.querySelector('[name="when"]:checked').value === 'later';
      var at = val('scheduled_at');
      if (later && !at) { var a = $('#c-at'); a.setAttribute('aria-invalid', 'true'); a.focus(); return; }
      var d = data(), list = $('[data-summary]', dlg);
      list.textContent = '';
      var add = function (k, v) { var dd = el('dd', '', v); list.appendChild(el('dt', '', k)); list.appendChild(dd); return dd; };
      add('Title', d.title); add('Message', d.body || '–'); add('Opens', d.url || location.origin + '/');
      var audDd = add('Audience', 'Counting…');
      var subDd = add('Subscribers', 'Counting…');
      add('When', later ? new Date(at).toLocaleString() + ' (site time zone)' : 'Immediately, after you confirm');
      add('Delivery', (later ? 'Sent by the server at that time (cron), ' : 'Sent by the server, ') + (rate ? 'at most ' + rate.toLocaleString() + ' per minute' : 'in batches') + '. You can close this page.');
      if (d.image) add('Image', 'yes (Chrome, Edge)');
      if (d.actions.length) add('Buttons', d.actions.join(' · '));
      $('span', okBtn).textContent = later ? 'Schedule' : 'Send now';
      okBtn.disabled = true; state.textContent = 'Counting the subscribers who will receive it…'; state.className = 'dlg-note';
      RidhuDialog.show(dlg);
      /* the count is always fetched again here: the summary never shows a stale or missing number */
      api('audience', { audience: audience() }).then(function (r) {
        if (!dlg.open) return;
        if (!r || !r.ok) throw new Error('count');
        lastCount = r;
        audDd.textContent = r.label;
        subDd.textContent = r.count.toLocaleString() + ' active subscriber' + (r.count === 1 ? '' : 's');
        if (r.count === 0 && !later) {
          state.className = 'dlg-warn';
          state.textContent = 'Nobody will receive this notification: no active subscriber matches the audience. Change the audience, schedule it for later or save it as a draft.';
          okBtn.disabled = true;
          $('[data-summary-cancel]', dlg).focus();
        } else if (r.count === 0) {
          state.className = 'dlg-warn';
          state.textContent = 'No active subscriber matches the audience right now. At the scheduled time it goes to whoever matches then; if nobody does, it is recorded as not sent.';
          okBtn.disabled = false;
        } else {
          state.textContent = (later ? 'It will be sent to the subscribers who match at that time (now ' : 'It goes to ') + r.count.toLocaleString() + ' browser' + (r.count === 1 ? '' : 's') + (later ? ').' : '. Delivery results appear in History.');
          okBtn.disabled = false;
        }
      }).catch(function () {
        if (!dlg.open) return;
        state.className = 'dlg-warn'; subDd.textContent = 'unknown';
        state.textContent = 'The number of subscribers could not be checked. Close this and try again.';
        okBtn.disabled = true;
      });
    });
    $('[data-summary-cancel]', dlg).addEventListener('click', function () { dlg.close(); });
    okBtn.addEventListener('click', function () {
      if (sending || okBtn.disabled) return;                          // one submission only
      sending = true; okBtn.disabled = true; sendBtn.disabled = false;
      dlg.close();
      sendBtn.removeAttribute('data-confirm');                          // confirmed here already
      if (form.requestSubmit) form.requestSubmit(sendBtn); else { var h = el('input'); h.type = 'hidden'; h.name = 'action'; h.value = 'send'; form.appendChild(h); form.submit(); }
      sendBtn.disabled = true;
    });
  }

  /* ---------------------------------------------------------------- live progress (history detail) */
  var prog = $('[data-push-progress]');
  if (prog && prog.getAttribute('data-push-progress')) {
    var id = prog.getAttribute('data-push-progress'), tries = 0;
    var tick = function () {
      api('status', { id: id }).then(function (r) {
        if (!r.ok) return;
        ['total', 'delivered', 'failed', 'expired', 'shown', 'clicks', 'pending'].forEach(function (k) { var s = prog.querySelector('[data-k="' + k + '"]'); if (s) s.textContent = (+r[k]).toLocaleString(); });
        if (r.status === 'queued' || r.status === 'sending') { if (++tries < 200) setTimeout(tick, 3000); } else { location.reload(); }
      });
    };
    setTimeout(tick, 2000);
  }

  /* ---------------------------------------------------------------- subscribers: select all, this browser as a test device */
  $$('[data-check-all]').forEach(function (c) {
    c.addEventListener('change', function () { $$('input[name="ids[]"]', c.closest('form')).forEach(function (x) { x.checked = c.checked; }); });
  });
  var mk = $('[data-make-test]'), mkStatus = $('[data-make-test-status]');
  if (mk && 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window) {
    mk.hidden = false;
    var say = function (t) { if (mkStatus) mkStatus.textContent = t; };
    mk.addEventListener('click', function () {
      mk.disabled = true; say('Asking the browser for permission…');
      var base = location.origin + (location.pathname.split('/admin/')[0] || '');
      var toKey = function (b64) { var raw = atob((b64 + '='.repeat((4 - b64.length % 4) % 4)).replace(/-/g, '+').replace(/_/g, '/')); return Uint8Array.from(raw, function (ch) { return ch.charCodeAt(0); }); };
      Notification.requestPermission().then(function (p) {
        if (p !== 'granted') throw new Error(p === 'denied' ? 'Notifications are blocked for this site in this browser. Allow them in the site settings, then try again.' : 'Permission was not given.');
        return Promise.all([fetch(base + '/api/v1/push/key').then(function (r) { return r.json(); }), navigator.serviceWorker.register(base + '/sw.js').then(function () { return navigator.serviceWorker.ready; })]);
      }).then(function (r) {
        var key = r[0].data.key, reg = r[1];
        return reg.pushManager.getSubscription().then(function (s) { return s || reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: toKey(key) }); });
      }).then(function (sub) {
        var j = sub.toJSON(); j.lang = document.documentElement.lang || '';
        return fetch(base + '/api/v1/push/subscribe', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(j) }).then(function (r) {
          if (!r.ok) throw new Error('The subscription was not accepted (HTTP ' + r.status + ').');
          return api('mark_test', { endpoint: sub.endpoint });
        });
      }).then(function (r) {
        if (!r.ok) throw new Error(r.error || 'Could not mark this browser.');
        say('This browser is now a test device. Reloading…'); setTimeout(function () { location.reload(); }, 800);
      }).catch(function (e) { say(e.message || String(e)); mk.disabled = false; });
    });
  }
})();
