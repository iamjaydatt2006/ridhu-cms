# Push notifications

Browser notifications (Web Push) for readers who allow them on the website. Admin → **Push Notifications**
(permission “Push notifications”; Icons & branding and Settings: administrators only).

| Tab | What it does |
|---|---|
| Overview | Active subscribers, 30-day results, what is waiting (approval, scheduled), cron status, latest stories |
| Compose | New notification: template, story (fills placeholders), title, message, icon, large image, badge, destination, up to two buttons, click behaviour, priority, time to keep, language, direction, tag, stay-on-screen, silent, metadata, audience, send now / schedule / draft, test send, live previews, summary before sending |
| History | Every notification with recipients, accepted, failed, expired, shown, clicks; filters and date range; detail page with live progress, push-service answers, results by browser and device; approve, edit, send now, cancel, retry failed, duplicate, delete |
| Subscribers | Totals, browsers, devices, 30-day growth; search, filters, CSV export, groups, test devices, stop / re-activate / delete records |
| Templates | Reusable notifications with placeholders; one default per type |
| Icons & branding | Default icon (192×192 PNG), fallback icon, badge (96×96 white mask), default large image (JPEG ≤ 1350 px), website-icon fallback |
| Settings | On / off, defaults, automatic article notifications, manual approval, website prompt, delivery rate, retention, VAPID |

## How it works

```
reader clicks "Turn on" ─▶ browser permission ─▶ PushManager.subscribe(VAPID public key) ─▶ POST /api/v1/push/subscribe
                                                                                                │ push_subscriptions
composer / article publish ─▶ push_notifications (draft | pending_approval | scheduled | queued)
cron every minute (tools/cron.php) ─▶ App\Push\Sender: scheduled → queued → push_deliveries (one row per subscriber)
   ─▶ encrypt each message for its subscriber (RFC 8291, aes128gcm) + VAPID JWT (RFC 8292, ES256)
   ─▶ POST to the browser vendor's push service (FCM, Mozilla, Apple, WNS) ─▶ 201 accepted | 404/410 expired | 400/403 invalid | 429/5xx retry
service worker (sw.js) ─▶ showNotification(...) ─▶ POST /api/v1/push/event {shown} ─▶ click ─▶ {click} ─▶ opens the destination
```

* **Sending is server-side.** Cron sends scheduled notifications and retries; “Send now” and article notifications
  start right after the response (`fastcgi_finish_request`), and without cron page views keep the queue moving.
* **Once only.** `push_deliveries` has a unique (notification, subscription) key; an article has a unique
  `dedupe_key` (`article:<id>`) and `articles.push_sent_at`; a file lock allows one sender at a time; a notification
  being sent is claimed with `locked_until`, so a crashed run is resumed, never repeated.
* **Retries.** 429, 5xx and network errors: up to 4 attempts (1, 5, 15 minutes later; `Retry-After` respected).
  404 / 410 mark the subscription *expired*; 400 / 401 / 403 and broken keys mark it *invalid*.
* **Rate limit.** `push_rate_per_minute` deliveries per minute, `push_concurrency` parallel requests.
* **Retention.** Daily: delivery logs, old history and records of unsubscribed / expired / invalid subscriptions.

## Nobody in the audience

* The summary before sending fetches the count again when it opens. With 0 active subscribers, "Send now" is
  disabled and the dialog says that nobody would receive it; a scheduled notification may still be saved (it goes to
  whoever matches at that time).
* The server refuses "Send now" to an audience of 0 as well, so no notification record and no "Sending…" message are
  made.
* A notification that reaches nobody at send time (for example a scheduled one) is recorded as **Failed** with
  "Not sent: no active subscriber matched the audience at send time", never as Sent, and has no sending time.

## The summary dialog

A native `<dialog>` opened with `showModal()` (the shared `.dlg` component, see `docs/ADMIN-UI.md`): centred in the
viewport at every size, the page behind is inert and does not scroll, Tab stays inside, Escape closes, focus returns to
"Review and send". It lists the title, message, destination, audience, subscriber count, time, and how it is delivered.
The dialog used to open in the top-left corner: the admin's CSS reset (`* { margin: 0 }`) removed the browser's own
`margin: auto` that centres a modal dialog.

## What the numbers mean

* **Accepted for delivery**: the push service answered 2xx. It delivers when the device is online, within the
  time to keep (TTL).
* **Shown**: the reader's service worker displayed it and told the server. **Clicks**: the reader clicked it or a
  button. Both are best-effort receipts (they fail when the device is offline right after, or a blocker stops the
  request), so they are lower bounds. Whether a reader *read* a notification cannot be measured.

## Automatic article notifications

Settings → *Automatic article notifications*: every new story, Breaking stories only, or off; optional manual approval
(they wait in History). Each story has its own choice in the editor (site setting / send / do not send) and optional
custom title and message. Templates: “Breaking news” for stories marked Breaking, “Scheduled article” when a story
goes live on schedule, otherwise “New article”. Drafts, bulk publishing and stories published more than 6 hours
earlier (republishing) are never announced (unless Breaking or set to “Send”).

Placeholders: `{site_name}` `{article_title}` `{article_url}` `{article_image}` `{author_name}` `{category_name}`
`{publish_date}` `{excerpt}`.

## Browser support (what the previews show)

| | Chrome / Edge Windows | Chrome macOS | Firefox desktop | Chrome Android | Firefox Android | Safari iOS 16.4+ |
|---|---|---|---|---|---|---|
| Icon | ✓ | right side | ✓ | ✓ | ✓ | Home Screen icon |
| Large image | ✓ | – | – | ✓ (expanded) | – | – |
| Buttons (2) | ✓ | under Options | – | ✓ | ✓ | – |
| Badge | – | – | – | ✓ | ✓ | – |
| Stay on screen | ✓ | ✓ | – | – | – | – |

There is no “sound” option in browsers: *Silent* turns the system sound and vibration off; custom sounds are not
supported. iPhone and iPad only deliver to readers who added the site to their Home Screen.

## Keys and security

* VAPID private key: `settings.vapid_private` (generated on first use) or `push.vapid_private` in
  `config/config.php`, which takes precedence. Never sent to a browser, never shown in the admin. Replacing it
  (Settings → Replace the VAPID keys) invalidates every subscription; returning readers are re-subscribed.
* Subscription endpoints and keys (`p256dh`, `auth`) never leave the server: the admin, CSV export and API return
  neither. Only endpoints of the known push services are accepted.
* Admin pages: permission checks, CSRF tokens on every form and AJAX call, validated input, escaped output.
  Public API: rate-limited; receipts carry an HMAC token per delivery.
* Encryption uses OpenSSL (ECDH P-256, HKDF-SHA256, AES-128-GCM, ECDSA) in `App\WebPush`; `tools/push-test.php`
  decrypts every test message, verifies the VAPID signature, and with `--python` cross-checks with the independent
  `http_ece` library.

## Tests

`php tools/push-test.php --yes [--base=http://127.0.0.1:8099] [--python]` — runs a fake push service on
127.0.0.1:8096 and covers subscription, classification, API, validation, placeholders, templates, encryption,
VAPID, delivery outcomes, retries, expiry, invalid keys, targeting, groups, scheduling, cancelling, duplicate
prevention, article automation (draft, publish, republish, skip, breaking, approval, schedule) and retention.
It refuses to run on a database with real subscribers and removes everything it created. CI runs it.

`node tools/a11y/push-real.mjs http://127.0.0.1:8188 --user=… --pass=… --db=… --root=… --yes [--firefox=/path/to/firefox]`
tests real delivery through Google FCM (Chrome) and Mozilla autopush (Firefox); it needs internet access. A browser
subscribes through the site's API (stored once), "Send now" is answered 201 by both push services, each service worker
shows the notification and sends the "shown" receipt, a scheduled notification is sent by `tools/cron.php` with no
admin page open (and only once), an unsubscribed endpoint is rejected by the push service and marked expired, and
without permission nothing is stored. It refuses to run when the database already has active subscribers.
