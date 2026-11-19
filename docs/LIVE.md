# Live blogs

A live blog is an article with `type = live_blog`, so it keeps the article's address, category, tags,
SEO fields, workflow, sitemap and feed entries. Its updates live in their own table.

**Admin → Live Coverage**: All Live Blogs, Create Live Blog, Active / Scheduled / Completed Coverage,
Drafts, Live Updates (the composer), Categories, Live Blog Settings.

## Data

| Table | Holds |
|---|---|
| `live_blogs` | one row per live blog: coverage start, expected end, actual end, state (`upcoming`, `live`, `paused`, `ended`), refresh interval, location, language, team, related story ids, revision counter `rev` |
| `live_updates` | the updates: type, heading, text, photo (alt, caption, credit), video, source link, important, pinned, status (`draft`, `pending`, `scheduled`, `published`, `deleted`), `published_at`, `modified_at`, `rev` |

`published_at` is written once, when an update first goes public (or the time it was scheduled for).
An edit never changes it; it sets `modified_at`. Deleted updates stay in the table with status `deleted`.

## How readers get updates

Every public change (publish, edit, pin, unpublish, delete, coverage state) raises `live_blogs.rev`
inside a transaction and stamps the update with it. The page asks `live-feed.php?id=N&rev=R`; the
answer lists only updates added or changed after R and ids to remove, and is empty (HTTP 304 when
unchanged) otherwise. The script checks at the blog's interval (default 30 s, 10–600), waits twice as
long after each failure up to 5 minutes, pauses while the tab is hidden, stops when coverage ends,
never inserts the same update twice, and shows "N new updates" instead of moving the page when the
reader has scrolled away. Without JavaScript the page works as a normal article with a
"Load earlier updates" link.

## Workflow and permissions

`live` (open live blogs and write updates as drafts or for approval) and `live_publish` (publish,
schedule, edit published updates, pin, unpublish, delete) are in Admin → People → Permissions.
Reporters can write on a live blog only if they are its author or on its editorial team.
Scheduled updates are published by `Workflow::tick()` on page requests and by `tools/cron.php`.
Nothing becomes public without someone holding `live_publish` choosing Publish or Schedule.

## Structured data

The live blog page prints one `LiveBlogPosting` (instead of `NewsArticle`) inside the site's existing
`@graph`, with `coverageStartTime`, `coverageEndTime`, `inLanguage` and `liveBlogUpdate`: one
`BlogPosting` per published update (newest 50 by default) with `@id` = page URL + `#update-ID`,
`datePublished`, `dateModified`, `headline` and `articleBody` only when they exist, `author` and `image`.
Drafts, scheduled, pending and deleted updates are never included. The blog's `dateModified` is never
older than its newest update. Individual updates have no pages of their own, so they are not in the sitemap.

Check it: Admin → Live Updates → *Structured data preview*, or
`node tools/a11y/schema-check.mjs URL --expect=LiveBlogPosting` (checks every type and property against
the schema.org vocabulary). Valid markup does not guarantee a Google rich result.
