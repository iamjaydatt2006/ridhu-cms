/* Ridhu CMS — service worker. Its only job is browser push notifications (no offline caching). */
'use strict';

self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (e) => e.waitUntil(self.clients.claim()));

// A push arrives: show it. Payload = {title, body, url, icon, tag} (encrypted by the server).
self.addEventListener('push', (event) => {
  let d = {};
  try { d = event.data ? event.data.json() : {}; } catch (_) { d = {}; }
  const title = d.title || self.location.hostname;   // the server always sends the site's own title
  const opts = {
    body: d.body || 'ताज़ा ख़बर पढ़ें',
    icon: d.icon || '/assets/img/favicon-192.png',
    badge: '/assets/img/favicon-192.png',
    tag: d.tag || undefined,
    lang: 'hi',
    data: { url: d.url || '/' },
  };
  event.waitUntil(self.registration.showNotification(title, opts));
});

// Tap on the notification: open (or focus) the story.
self.addEventListener('notificationclick', (event) => {
  event.notification.close();
  const url = (event.notification.data && event.notification.data.url) || '/';
  event.waitUntil(
    self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((list) => {
      for (const c of list) {
        if (c.url === url && 'focus' in c) return c.focus();
      }
      return self.clients.openWindow(url);
    })
  );
});

// The browser rotated the subscription: subscribe again and tell the server.
self.addEventListener('pushsubscriptionchange', (event) => {
  event.waitUntil((async () => {
    try {
      const base = new URL('/api/v1/push/', self.location.origin).href;
      const key = (await (await fetch(base + 'key')).json()).data.key;
      const pad = '='.repeat((4 - (key.length % 4)) % 4);
      const raw = atob((key + pad).replace(/-/g, '+').replace(/_/g, '/'));
      const appKey = Uint8Array.from(raw, (ch) => ch.charCodeAt(0));
      const sub = await self.registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: appKey });
      await fetch(base + 'subscribe', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(sub.toJSON()) });
    } catch (_) { /* tried; the reader can switch it on again from the site */ }
  })());
});
