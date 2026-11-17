/* Blue Tick News — "Latest news alerts" (browser push). Polite: asks only after a couple of pages, never twice in a week. */
(function () {
  'use strict';
  var meta = function (n) { var m = document.querySelector('meta[name="' + n + '"]'); return m ? m.content : ''; };
  var API = meta('push-api');            // e.g. https://blueticknews.com/api/v1/push
  var SW = meta('push-sw');              // e.g. https://blueticknews.com/sw.js
  if (!API || !SW || !('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) return;
  if (location.pathname.indexOf('/admin') === 0) return;

  var store = {
    get: function (k) { try { return localStorage.getItem(k); } catch (e) { return null; } },
    set: function (k, v) { try { localStorage.setItem(k, v); } catch (e) { /* private mode */ } }
  };
  var DAY = 86400000;

  function toKey(b64) {
    var pad = '='.repeat((4 - (b64.length % 4)) % 4);
    var raw = atob((b64 + pad).replace(/-/g, '+').replace(/_/g, '/'));
    return Uint8Array.from(raw, function (c) { return c.charCodeAt(0); });
  }

  function subscribe() {
    return fetch(API + '/key').then(function (r) { return r.json(); }).then(function (d) {
      return navigator.serviceWorker.register(SW).then(function () { return navigator.serviceWorker.ready; }).then(function (reg) {
        return reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: toKey(d.data.key) });
      });
    }).then(function (sub) {
      return fetch(API + '/subscribe', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(sub.toJSON()) }).then(function (r) {
        if (!r.ok) { throw new Error('subscribe ' + r.status); }
      });
    });
  }

  function hide(el) { if (el && el.parentNode) el.parentNode.removeChild(el); }

  function toast(msg) {
    var t = document.createElement('div');
    t.className = 'push-toast'; t.setAttribute('role', 'status'); t.textContent = msg;
    document.body.appendChild(t);
    setTimeout(function () { hide(t); }, 3500);
  }

  function prompt() {
    var box = document.createElement('div');
    box.className = 'push-ask'; box.setAttribute('role', 'dialog'); box.setAttribute('aria-label', 'सूचनाएँ');
    box.innerHTML =
      '<div class="push-ask-ic" aria-hidden="true"><svg class="icon" viewBox="0 0 448 512" focusable="false"><path d="M224 0c-17.7 0-32 14.3-32 32l0 19.2C119 66 64 130.6 64 208l0 18.8c0 47-17.3 92.4-48.5 127.6l-7.4 8.3c-8.4 9.4-10.4 22.9-5.3 34.4S19.4 416 32 416l384 0c12.6 0 24-7.4 29.2-18.9s3.1-25-5.3-34.4l-7.4-8.3C401.3 319.2 384 273.9 384 226.8l0-18.8c0-77.4-55-142-128-156.8L256 32c0-17.7-14.3-32-32-32zm45.3 493.3c12-12 18.7-28.3 18.7-45.3l-64 0-64 0c0 17 6.7 33.3 18.7 45.3s28.3 18.7 45.3 18.7s33.3-6.7 45.3-18.7z"/></svg></div>' +
      '<div class="push-ask-tx"><b>ताज़ा और बड़ी ख़बरों की सूचना पाएँ</b><span>ब्रेकिंग न्यूज़ आते ही आपके ब्राउज़र में। कभी भी बंद कर सकते हैं।</span></div>' +
      '<div class="push-ask-bt"><button type="button" class="btn btn-primary btn-sm push-yes">चालू करें</button><button type="button" class="btn btn-secondary btn-sm push-no">अभी नहीं</button></div>';
    document.body.appendChild(box);
    box.querySelector('.push-no').addEventListener('click', function () { store.set('push_later', String(Date.now())); hide(box); });
    box.querySelector('.push-yes').addEventListener('click', function () {
      hide(box);
      Notification.requestPermission().then(function (p) {
        if (p !== 'granted') { store.set('push_later', String(Date.now())); return; }
        return subscribe().then(function () { store.set('push_on', '1'); toast('सूचनाएँ चालू हो गईं'); });
      }).catch(function () { toast('सूचनाएँ चालू नहीं हो सकीं'); });
    });
  }

  // already allowed earlier → quietly keep the subscription fresh, never ask again
  if (Notification.permission === 'granted') {
    if (store.get('push_on') === '1') { subscribe().catch(function () {}); }
    return;
  }
  if (Notification.permission === 'denied') return;

  var later = parseInt(store.get('push_later') || '0', 10);
  if (later && Date.now() - later < 7 * DAY) return;

  var views = parseInt(store.get('push_views') || '0', 10) + 1;
  store.set('push_views', String(views));
  if (views < 2) return;                                  // first visit: just read
  setTimeout(prompt, 8000);                               // second page onward: ask after a few seconds
})();
