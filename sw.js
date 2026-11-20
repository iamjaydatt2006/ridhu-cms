/* Ridhu CMS — service worker. Its only job is browser push notifications (no offline caching).
 *
 * Message (JSON, encrypted by the server, see App\Push\Payload::json):
 *   {v, id, d, k, title, body, icon, badge, image, url, tag, renotify, ri, silent, lang, dir, click, ts, actions[], meta}
 *   id = notification, d + k = this delivery and its receipt token (for "shown" and "clicked" counts only).
 */
'use strict';

const API = new URL('/api/v1/push/', self.location.origin).href;

self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (e) => e.waitUntil(self.clients.claim()));

/* Tell the server that the notification was shown / clicked. Best effort: never blocks or repeats. */
function receipt(d, type) {
  if (!d || !d.d || !d.k) return Promise.resolve();
  return fetch(API + 'event', {
    method: 'POST', headers: { 'Content-Type': 'application/json' }, credentials: 'omit', keepalive: true,
    body: JSON.stringify({ d: d.d, k: d.k, type: type }),
  }).catch(() => {});
}

self.addEventListener('push', (event) => {
  let d = {};
  try { d = event.data ? event.data.json() : {}; } catch (_) { d = { title: event.data ? event.data.text() : '' }; }
  const title = d.title || self.location.hostname;
  const opts = {
    body: d.body || '',
    icon: d.icon || '/assets/img/favicon-192.png',
    tag: d.tag || undefined,
    renotify: !!(d.renotify && d.tag),
    requireInteraction: !!d.ri,
    silent: !!d.silent,
    lang: d.lang || '',
    dir: d.dir || 'auto',
    timestamp: d.ts || Date.now(),
    data: { url: d.url || '/', click: d.click || 'focus', id: d.id || 0, d: d.d || 0, k: d.k || '', actions: {}, meta: d.meta || {} },
  };
  if (d.badge) opts.badge = d.badge;
  if (d.image) opts.image = d.image;
  if (Array.isArray(d.actions) && d.actions.length) {
    const max = (self.Notification && Notification.maxActions) || 2;
    opts.actions = d.actions.slice(0, max).map((a) => ({ action: a.action, title: a.title }));
    d.actions.forEach((a) => { opts.data.actions[a.action] = a.url; });
  }
  event.waitUntil(self.registration.showNotification(title, opts).then(() => receipt(d, 'shown')));
});

/* Click: what the notification asked for (focus an open tab, open a new one, the home page, or nothing). */
self.addEventListener('notificationclick', (event) => {
  const n = event.notification;
  const data = n.data || {};
  n.close();
  const target = (event.action && data.actions && data.actions[event.action]) || data.url || '/';
  const mode = event.action ? 'open' : (data.click || 'focus');
  const url = mode === 'home' ? '/' : target;
  event.waitUntil((async () => {
    await receipt(data, 'click');
    if (mode === 'none') return;
    const abs = new URL(url, self.location.origin).href;
    if (mode === 'focus' || mode === 'home') {
      const list = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
      for (const c of list) {
        if (c.url === abs && 'focus' in c) return c.focus();
      }
    }
    return self.clients.openWindow(abs);
  })());
});

/* The browser rotated the subscription: subscribe again with the server key and tell the server. */
self.addEventListener('pushsubscriptionchange', (event) => {
  event.waitUntil((async () => {
    try {
      const key = (await (await fetch(API + 'key', { credentials: 'omit' })).json()).data.key;
      const pad = '='.repeat((4 - (key.length % 4)) % 4);
      const raw = atob((key + pad).replace(/-/g, '+').replace(/_/g, '/'));
      const appKey = Uint8Array.from(raw, (ch) => ch.charCodeAt(0));
      const old = event.oldSubscription;
      const sub = event.newSubscription || await self.registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: appKey });
      await fetch(API + 'subscribe', { method: 'POST', headers: { 'Content-Type': 'application/json' }, credentials: 'omit', body: JSON.stringify(sub.toJSON()) });
      if (old && old.endpoint && old.endpoint !== sub.endpoint) {
        await fetch(API + 'unsubscribe', { method: 'POST', headers: { 'Content-Type': 'application/json' }, credentials: 'omit', body: JSON.stringify({ endpoint: old.endpoint }) });
      }
    } catch (_) { /* tried; the reader can switch it on again from the site */ }
  })());
});
