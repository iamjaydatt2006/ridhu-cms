/* Ridhu CMS — website push subscription (Web Push).
 *
 * Polite by design: the browser's permission question is only asked after the reader clicks the site's own
 * "Turn on" button. The invitation appears from the configured page view, after the configured delay, at the chosen
 * position; "Not now" hides it for the configured number of days; a reader who blocked notifications in the browser
 * is never asked again. The footer button turns notifications on or off at any time (unsubscribe included).
 * Settings: Admin → Push → Settings (rendered into #push-config). No subscription secret is stored in the page.
 */
(function () {
  'use strict';
  var meta = function (n) { var m = document.querySelector('meta[name="' + n + '"]'); return m ? m.content : ''; };
  var API = meta('push-api');
  var SW = meta('push-sw');
  var cfgEl = document.getElementById('push-config');
  var cfg = {};
  try { cfg = cfgEl ? JSON.parse(cfgEl.textContent) : {}; } catch (e) { cfg = {}; }
  var T = cfg.text || {};
  var toggle = document.querySelector('[data-push-toggle]');
  var supported = !!(API && SW && 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window && window.isSecureContext !== false);
  if (!supported || location.pathname.indexOf('/admin') === 0) return;

  var store = {
    get: function (k) { try { return localStorage.getItem(k); } catch (e) { return null; } },
    set: function (k, v) { try { localStorage.setItem(k, v); } catch (e) { /* private mode */ } },
    del: function (k) { try { localStorage.removeItem(k); } catch (e) { /* private mode */ } }
  };
  var DAY = 86400000;

  function toKey(b64) {
    var pad = '='.repeat((4 - (b64.length % 4)) % 4);
    var raw = atob((b64 + pad).replace(/-/g, '+').replace(/_/g, '/'));
    return Uint8Array.from(raw, function (c) { return c.charCodeAt(0); });
  }
  function post(path, body) {
    return fetch(API + path, { method: 'POST', headers: { 'Content-Type': 'application/json' }, credentials: 'omit', body: JSON.stringify(body) })
      .then(function (r) { if (!r.ok) throw new Error(path + ' ' + r.status); return r; });
  }
  function registration() {
    return navigator.serviceWorker.register(SW).then(function () { return navigator.serviceWorker.ready; });
  }
  function serverKey() {
    return fetch(API + '/key', { credentials: 'omit' }).then(function (r) { return r.json(); }).then(function (d) { return d.data.key; });
  }
  function current() {
    return registration().then(function (reg) { return reg.pushManager.getSubscription().then(function (s) { return { reg: reg, sub: s }; }); });
  }

  /* Was this subscription made with the current server key? (options.applicationServerKey, else what we stored) */
  function sameKey(sub, key) {
    var k = sub.options && sub.options.applicationServerKey;
    if (k && k.byteLength) {
      var a = new Uint8Array(k), b = toKey(key);
      if (a.length !== b.length) return false;
      for (var i = 0; i < a.length; i++) { if (a[i] !== b[i]) return false; }
      return true;
    }
    return store.get('push_key') === key;
  }

  /* Subscribe (or refresh), replacing a subscription made with an older server key. */
  function subscribe() {
    return Promise.all([serverKey(), current()]).then(function (r) {
      var key = r[0], reg = r[1].reg, sub = r[1].sub;
      var keep = sub && sameKey(sub, key) ? Promise.resolve(sub) : Promise.resolve(sub ? sub.unsubscribe() : null).then(function () {
        return reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: toKey(key) });
      });
      return keep.then(function (s) {
        var j = s.toJSON();
        j.lang = (document.documentElement.lang || navigator.language || '').slice(0, 12);
        return post('/subscribe', j).then(function () { store.set('push_key', key); store.set('push_on', '1'); return s; });
      });
    });
  }
  function unsubscribe() {
    return current().then(function (c) {
      if (!c.sub) return null;
      var ep = c.sub.endpoint;
      return c.sub.unsubscribe().then(function () { return post('/unsubscribe', { endpoint: ep }).catch(function () {}); });
    }).then(function () { store.set('push_on', '0'); store.set('push_later', String(Date.now())); });
  }

  function hide(el) { if (el && el.parentNode) el.parentNode.removeChild(el); }
  function toast(msg) {
    var t = document.createElement('div');
    t.className = 'push-toast'; t.setAttribute('role', 'status'); t.textContent = msg;
    document.body.appendChild(t);
    setTimeout(function () { hide(t); }, 4000);
  }

  function enable() {
    if (Notification.permission === 'denied') { toast(T.blocked || 'Notifications are blocked for this site.'); return Promise.resolve(false); }
    return Notification.requestPermission().then(function (p) {
      if (p !== 'granted') {
        store.set('push_later', String(Date.now()));
        if (p === 'denied') toast(T.blocked || 'Notifications are blocked for this site.');
        return false;
      }
      return subscribe().then(function () { toast(T.on || 'Notifications are on'); return true; });
    }).catch(function () { toast(T.fail || 'Notifications could not be turned on'); return false; });
  }

  /* ---- footer toggle ---- */
  function paint(on) {
    if (!toggle) return;
    var li = toggle.closest('li'); if (li) li.hidden = false;
    toggle.setAttribute('aria-pressed', on ? 'true' : 'false');
    var l = toggle.querySelector('[data-push-label]');
    if (l) l.textContent = on ? (T.toggle_off || 'Turn off notifications') : (T.toggle_on || 'Turn on notifications');
    toggle.title = Notification.permission === 'denied' ? (T.blocked || '') : '';
  }
  function state() {
    return Notification.permission === 'granted' ? current().then(function (c) { return !!c.sub; }).catch(function () { return false; }) : Promise.resolve(false);
  }
  if (toggle && cfg.toggle) {
    state().then(paint);
    toggle.addEventListener('click', function () {
      toggle.disabled = true;
      state().then(function (on) {
        return on ? unsubscribe().then(function () { toast(T.off || 'Notifications are off'); return false; }) : enable();
      }).then(paint, function () { paint(false); }).then(function () { toggle.disabled = false; });
    });
  }

  /* ---- invitation ---- */
  function prompt() {
    if (document.querySelector('.push-ask')) return;
    var box = document.createElement('div');
    box.className = 'push-ask push-ask--' + (cfg.position || 'bottom-left');
    box.setAttribute('role', 'dialog'); box.setAttribute('aria-labelledby', 'pushAskT'); box.setAttribute('aria-describedby', 'pushAskD');
    box.innerHTML =
      '<div class="push-ask-ic" aria-hidden="true"><svg class="icon" viewBox="0 0 448 512" focusable="false"><path d="M224 0c-17.7 0-32 14.3-32 32l0 19.2C119 66 64 130.6 64 208l0 18.8c0 47-17.3 92.4-48.5 127.6l-7.4 8.3c-8.4 9.4-10.4 22.9-5.3 34.4S19.4 416 32 416l384 0c12.6 0 24-7.4 29.2-18.9s3.1-25-5.3-34.4l-7.4-8.3C401.3 319.2 384 273.9 384 226.8l0-18.8c0-77.4-55-142-128-156.8L256 32c0-17.7-14.3-32-32-32zm45.3 493.3c12-12 18.7-28.3 18.7-45.3l-64 0-64 0c0 17 6.7 33.3 18.7 45.3s28.3 18.7 45.3 18.7s33.3-6.7 45.3-18.7z"/></svg></div>' +
      '<div class="push-ask-tx"><b id="pushAskT"></b><span id="pushAskD"></span></div>' +
      '<div class="push-ask-bt"><button type="button" class="btn btn-secondary btn-sm push-no"></button><button type="button" class="btn btn-primary btn-sm push-yes"></button></div>';
    box.querySelector('#pushAskT').textContent = T.title || '';
    box.querySelector('#pushAskD').textContent = T.text || '';
    box.querySelector('.push-yes').textContent = T.allow || 'Turn on';
    box.querySelector('.push-no').textContent = T.deny || 'Not now';
    document.body.appendChild(box);
    var later = function () { store.set('push_later', String(Date.now())); hide(box); };
    box.querySelector('.push-no').addEventListener('click', later);
    box.addEventListener('keydown', function (e) { if (e.key === 'Escape') later(); });
    box.querySelector('.push-yes').addEventListener('click', function () { hide(box); enable().then(function (on) { paint(on); }); });
  }

  // Already allowed earlier: keep the subscription fresh (new server key, rotated endpoint); never ask again.
  if (Notification.permission === 'granted') {
    if (store.get('push_on') === '1') { subscribe().catch(function () {}); }
    return;
  }
  if (Notification.permission === 'denied' || !cfg.enabled) return;
  if (store.get('push_on') === '0') {                       // turned off by the reader: wait as after "Not now"
    var off = parseInt(store.get('push_later') || '0', 10);
    if (off && Date.now() - off < (cfg.reask || 14) * DAY) return;
  }
  var later = parseInt(store.get('push_later') || '0', 10);
  if (later && Date.now() - later < (cfg.reask || 14) * DAY) return;
  var views = parseInt(store.get('push_views') || '0', 10) + 1;
  store.set('push_views', String(views));
  if (views < (cfg.views || 2)) return;
  setTimeout(prompt, Math.max(0, (cfg.delay === undefined ? 8 : cfg.delay)) * 1000);
})();
