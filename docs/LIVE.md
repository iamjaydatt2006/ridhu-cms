# Live blogs

A live blog is an article with `type = live_blog`, so it keeps the article's address, category, tags,
SEO fields, workflow, sitemap and feed entries. Its updates live in their own table.

**Admin → News → Live Blogs** lists every live blog with six numbers (live blogs, live now, scheduled, completed,
published updates, live blogs updated in the last 24 hours), search (title or ID), status and creation-date filters,
sorting, pagination and bulk actions (Go Live, Pause, End Coverage, Move to Trash, Export CSV). Settings (admins)
holds the site-wide refresh interval, page size and structured-data limit.

**Live updates** (`admin/live-updates.php?id=N`) has the *Quick update* box (type, heading, plain text, important,
optional image and schedule; sent with fetch, no page reload; Ctrl+Enter), the full editor for formatting, embeds and
sources, the update list (pin, move up / down, publish, unpublish, send push, delete; also without a reload), the
coverage buttons (Go live / Pause / End coverage / Reopen), the structured-data preview and a *standalone HTML
snippet* (a static copy of the published updates with self-contained JSON-LD). The Quick update box also sits at
the bottom of the live blog's editor.

### Coverage states

| Admin label | Stored state | Readers see |
|---|---|---|
| Draft | the live blog itself is not published (article status) | nothing |
| Scheduled | `upcoming` | "Upcoming" / "Coverage starts …"; goes live by itself at *Coverage starts* (cron or page requests) |
| Live | `live` | LIVE badge, automatic checks |
| Paused | `paused` | "Paused", checks continue |
| Completed | `ended` | "Coverage ended at …"; `coverage_end` is recorded and printed as `coverageEndTime` |

Coverage never ends by itself, however long nobody writes an update. Reopening clears the end time.

### Editor settings (Live coverage section of the live blog's editor)

The Type field (“Live Blog”) turns a story into a live blog. Coverage title (heading above the updates) and
description (under it, and the LiveBlogPosting `description`), status, start, expected end, actual end, default
order (newest or oldest first), reader refresh interval, *Quick updates publish immediately* (off: “Save draft” is
the default button), *push notification for each important or breaking update*, LIVE badge, location, language,
team and related stories.

## Data

| Table | Holds |
|---|---|
| `live_blogs` | one row per live blog: coverage title and description, start, expected end, actual end, state (`upcoming`, `live`, `paused`, `ended`), refresh interval, default order, quick-update default (`auto_publish`), push for important updates (`notify`), location, language, team, related story ids, revision counter `rev` |
| `live_updates` | the updates: type, heading, text, photo (alt, caption, credit), video, source link, important, pinned, status (`draft`, `pending`, `scheduled`, `published`, `deleted`), `published_at`, `sort_key` (display position), `modified_at`, `rev`, `client_token` (unique per live blog: one quick-update submission creates one update), `push_id` |

Migrations: `live_v1` creates the tables, `live_v2` adds the columns above and the indexes (`src/Upgrade.php`;
fresh installs and upgrades run the same steps, each checks first). `sort_key` starts as the publish time in
milliseconds; *Move up / down* swaps it with the neighbour, never touching publish times.

`published_at` is written once, when an update first goes public (or the time it was scheduled for).
An edit never changes it; it sets `modified_at`. Deleted updates stay in the table with status `deleted`.

## How readers get updates

Every public change (publish, edit, pin, unpublish, delete, coverage state) raises `live_blogs.rev`
inside a transaction and stamps the update with it. The page asks `live-feed.php?id=N&rev=R`; the
answer lists only updates added or changed after R and ids to remove, and is empty (HTTP 304 when
unchanged) otherwise. The script checks at the blog's interval (default 30 s, 10–600), waits twice as
long after each failure up to 5 minutes, pauses while the tab is hidden, stops when coverage ends,
never inserts the same update twice, and shows "N new updates available" instead of moving the page when the
reader has scrolled away. A *Refresh* button checks at once. Moved updates are re-placed on readers' pages.

The timeline (`includes/partials/live-feed.php`, `assets/js/live.js`): vertical line with markers, pinned updates
first and highlighted, relative times refreshed every 30 s (“Just now”, “5 minutes ago”, “3 hours ago”, older than a
day “20 November 2026, 10:30 AM”, site timezone) with the clock time beside them, *Jump to latest*, newest / oldest
first, *Headlines only* (collapse / expand), *Copy link* and *Share* (the browser's share sheet where it exists).
Opening `…#update-N` loads earlier pages until the update is there, scrolls it clear of the sticky header and
highlights it. Without JavaScript the page works as a normal article with a "Load earlier updates" link.

### JSON

- `live-feed.php?id=N&rev=R` (the page's own feed, rendered HTML) and `live-feed.php?id=N&order=&offset=` (more).
- `GET /api/v1/live/{id}` (apps, partners): coverage, state, revision, last update time, `latest` and
  `updates` (newest first; `page`, `per_page` up to 50) as data: id, `#update-N` url, type, headline, html, text,
  image, video, source, important, pinned, author, published, modified. 240 requests a minute per IP.
- Both return published live blogs and published updates only; anything else is 404 or absent.
- Admin: `admin/live-api.php` (signed-in, `live` permission and the live blog's team, CSRF header, 60 changes a
  minute per person).

### Push notifications

*Send push* on a published update (needs `live_publish` and Push permissions) creates one notification for it:
title “LIVE: <story title>”, the update's heading or text, link to `#update-N`, tag `live-<story id>` so newer
updates replace older ones on the device, dedupe key `live-update:<id>` (a second one is refused). With *push for
important updates* on, an important or breaking update creates its notification when it goes public (publish now,
approval or schedule). Push → Settings → manual approval holds them in Push → History. Source: “Live blog”.

## Workflow and permissions

`live` (open live blogs and write updates as drafts or for approval) and `live_publish` (publish,
schedule, edit published updates, pin, unpublish, delete) are in Admin → People → Permissions.
Reporters can write on a live blog only if they are its author or on its editorial team.
Scheduled updates are published by `Workflow::tick()` on page requests and by `tools/cron.php`.
Nothing becomes public without someone holding `live_publish` choosing Publish or Schedule.

Tests: `php tools/live-test.php --yes [--base=http://127.0.0.1:8099]` (creates and removes its own live blogs).

## Structured data

The live blog page prints one `LiveBlogPosting` (instead of `NewsArticle`) inside the site's existing
`@graph`, with `coverageStartTime`, `coverageEndTime`, `inLanguage` and `liveBlogUpdate`: one
`BlogPosting` per published update (newest 50 by default) with `@id` = page URL + `#update-ID`,
`datePublished`, `dateModified`, `headline` (the start of the text when an update has no heading), `articleBody`,
`author` and `image`. The coverage description, when set, is the `description`. `publisher` points at the site's
Organization node (name, URL and logo ImageObject from Settings); BreadcrumbList and Organization stay in the graph.
Drafts, scheduled, pending and deleted updates are never included. The blog's `dateModified` is never
older than its newest update. Individual updates have no pages of their own, so they are not in the sitemap.

Check it: Admin → Live Updates → *Structured data preview*, or
`node tools/a11y/schema-check.mjs URL --expect=LiveBlogPosting` (checks every type and property against
the schema.org vocabulary). Valid markup does not guarantee a Google rich result.
