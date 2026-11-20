# Ridhu CMS — App REST API (v1)

JSON API for the Android / iOS app. Same data as the website, read live from the database.

- **Base URL:** `https://example.com/api/v1/`
- **List of endpoints:** `GET /api/v1/` (always up to date)
- **Format:** every response is
  - success: `{"ok": true, "data": …, "meta": {…}}`
  - error: `{"ok": false, "error": {"code": "not_found", "message": "…"}}` with a matching HTTP status
- **Auth:** none needed. Read endpoints are public; write endpoints are rate-limited per IP.
- **Caching:** GET responses carry `Cache-Control` and an `ETag`. Send the ETag back as
  `If-None-Match` and you get `304 Not Modified` (no body) when nothing changed.
- **Images & links** are absolute URLs. Story `content_html` is cleaned HTML for a WebView
  (relative links/images already made absolute).
- **Language:** Hindi (`hi`). Dates are ISO 8601 (`2026-10-10T09:30:00+05:30`), plus a Hindi `time_ago`.

## Read

| Method & path | What it returns |
|---|---|
| `GET /config` | Site name, logos (`logo`, `logo_light`, `icon`), colours, contact, social links, live-TV video id, trending tags |
| `GET /categories` | Menu categories `[{id, name, slug, color, url}]` |
| `GET /home` | Home screen in one call: `breaking`, `top`, `latest`, `trending`, `most_read`, `videos`, `categories` (5 stories per category block), `web_stories` |
| `GET /articles` | Story list. Query: `category=<slug>`, `tag=<slug>`, `type=article\|video\|photo`, `list=latest\|featured\|trending\|breaking\|most_read`, `page`, `per_page` (max 50) |
| `GET /articles/{slug or id}` | Full story: card fields + `content_html`, `tags`, author bio, `related` |
| `GET /articles/{id}/comments` | Approved comments |
| `GET /search?q=` | Search (min 2 chars), paginated |
| `GET /tags?q=` | Popular tags with story counts |
| `GET /web-stories` | Web stories `[{slug, title, sub, cover, url}]` |
| `GET /web-stories/{slug}` | One story with `slides: [{image, heading, body, source}]` |
| `GET /videos` | `live_video_id` (when live), YouTube channel info and latest videos `[{id, title, thumb, published_at, url, seconds, is_short, playable}]` — `is_short` = up to 60 s (Shorts feed), `playable=false` = embedding disabled |
| `GET /pages/{slug}` | `about-us`, `contact-us`, `advertise`, `privacy-policy`, `terms-of-use`, `cookie-policy`, `disclaimer` |
| `GET /push/key` | Public VAPID key for browser push (`{key}`, base64url) |
| `GET /ads?placement=` | Active ads for a slot, e.g. `header_leaderboard`, `sidebar_300x250` |

**Story card fields:** `id, slug, title, subtitle, image, image_caption, type, video_url,
category {name, slug, color}, author {name, avatar}, source, published_at, time_ago,
reading_time, views, likes, comments, is_breaking, is_featured, is_trending, url`.

**Paginated lists** return `meta: {page, per_page, total, pages}`.

## Write (no login, rate-limited)

Send JSON (`Content-Type: application/json`) or form fields.

| Method & path | Body | Limit |
|---|---|---|
| `POST /articles/{id}/view` | — | 60 / min |
| `POST /articles/{id}/like` and `/unlike` | — (store the liked state in the app) | 60 / min |
| `POST /articles/{id}/share` | — | 60 / min |
| `POST /articles/{id}/comments` | `{name, email, body}` → `status: pending\|approved` | 5 / 10 min |
| `POST /contact` | `{name, email, subject, body}` | 3 / 10 min |
| `POST /push/subscribe` | `{endpoint, keys:{p256dh, auth}, expirationTime?, lang?}` — a browser Push subscription (only real browser push services are accepted; 403 when push is switched off) | 20 / 10 min |
| `POST /push/unsubscribe` | `{endpoint}` — the subscription is kept as *unsubscribed* and never sent to again | 20 / 10 min |
| `POST /push/event` | `{d, k, type: shown \| click}` — receipt from the service worker; `d` and `k` come from the encrypted message (forged tokens: 422; counted once) | 120 / 10 min |

Too many requests → HTTP `429` with `error.code = "rate_limited"`. Validation errors → `422`.

## Examples

```
GET https://example.com/api/v1/home
GET https://example.com/api/v1/articles?category=sports&page=2&per_page=20
GET https://example.com/api/v1/articles/jodhapur-men-barish-se-skul-band
POST https://example.com/api/v1/articles/42/comments
     {"name": "राम", "email": "ram@example.com", "body": "बहुत अच्छी खबर"}
```

**Live TV:** play `live_video_id` (or the
`videos` list) with the YouTube player.
