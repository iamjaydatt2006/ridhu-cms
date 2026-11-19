# Web Stories

Every story is a real **AMP Web Story**: an `<amp-story>` document at its own address,
`/web-story/{slug}`, built from the story's pages. Nothing here is a JavaScript slideshow.

**Admin → Web Stories**: All Stories, Create Story, Published, Scheduled, Drafts, Story Categories,
Story Analytics, Story Settings.

## Public pages

| Address | What it is |
|---|---|
| `/web-story/{slug}` | the AMP story (`<html amp>`, `<amp-story standalone>`, one `<amp-story-page>` per page) |
| `/web-stories/` | discovery page: featured, latest (paged), categories. `/web-story`, `/web-stories` and `/web-stories.php` answer a 301 to it |
| home page, article pages, category pages | a row of posters. A click opens the story in the official `amp-story-player` in a dialog; without JavaScript the poster is a link to the story page |

## What the AMP page contains

Required `amp-story` attributes (`title`, `publisher`, `publisher-logo-src`, `poster-portrait-src`),
optional `poster-square-src`, `poster-landscape-src`, `supports-landscape`, `background-audio`, the AMP
boilerplate and runtime, `amp-video` / `amp-analytics` only when used. Pages: a background layer (photo,
video with poster and captions, or colour), a text layer (heading, text, photo with caption, credit),
an optional button (`amp-story-page-outlink`), an entrance animation (AMP presets), an auto-advance time
and page sound. Every page has a unique `id`. All text is escaped; there are no inline styles and no
scripts other than the AMP components. The story has its own Content-Security-Policy because the site-wide
one does not allow the AMP runtime.

Head: unique title and description, a self-referencing canonical, robots, Open Graph, Twitter Card, and one
`NewsArticle` in the site's shared structured-data graph (headline, description, poster image, author,
publisher, `datePublished`, `dateModified`, `inLanguage`). `datePublished` is the first publication time and
never changes; `dateModified` follows editorial edits (not page views).

## Live stories

Set a story to **Live** and each page can have a "Show from" time. Pages whose time has not come are left
out of the page; the viewer reloads the story every *n* seconds (AMP `live-story`, `data-poll-interval`,
at least 15 s) and appends pages that now appear (`data-sort-time` on every page). Set **Ended** to add
`live-story-disabled` and the closing page. This is separate from Live Coverage (live blogs): different
format, different structured data (a live story stays a `NewsArticle`).

## Workflow and permissions

Draft → In review → Scheduled or Published → Archived. `web_stories` lets a role write stories and send them
for review; `web_stories_publish` lets it publish, schedule, unpublish, archive and delete reviewed stories.
Reporters see their own stories only. Scheduled stories go live through `Workflow::tick()` and `tools/cron.php`.
Publishing is refused when the official validator reports errors. Deleting a public story makes its address
answer 410 Gone. Story changes are written to Admin → SEO → Activity Logs.

## Media rules checked in the editor

| Image | Rule |
|---|---|
| Publisher logo | square, at least 96 x 96 px |
| Portrait poster | 3:4, at least 640 x 853 px (required; the first photo is used if none is chosen) |
| Square poster | 1:1, at least 640 x 640 px |
| Landscape poster | 4:3, at least 853 x 640 px |

Uploaded images are measured. Images given as an external address cannot be measured and show as "not
tested". Every photo needs alternative text and every video a poster; a video without captions gets a warning.
Videos are `.mp4` / `.webm` files given by https address: this editor does not upload or inspect video files
(duration and dimensions are not checked). Uploads use the media library, which re-encodes images.

## Validation

* **AMP**: `node tools/amp/validate.mjs URL` runs the official `amphtml-validator` (needs `npm install` in
  `tools/amp` and internet access to cdn.ampproject.org). The editor and the list run it through the server when
  Node.js is installed; otherwise the story shows **Not tested**. CI validates a seeded story on every push.
* **Structured data**: `node tools/a11y/schema-check.mjs URL --expect=NewsArticle` checks every type and property
  against the schema.org vocabulary.
* Google's own "Web Stories" and "Rich Results" tests were not run; passing the AMP validator and the vocabulary
  check does not guarantee that Google shows a story.

## Sitemap

Published stories (status published, publication time reached) are in the `story` sitemap with `lastmod` from
`modified_at`; `/web-stories/` is in the page sitemap. Drafts, scheduled, archived and deleted stories are not.
There is no separate RSS feed for stories.

## Known limits

* The editor needs JavaScript. Page transitions between pages are not configurable (AMP has none per page).
* No video upload, no audio upload, no drag-and-drop reordering (buttons move pages).
* Story views are counted when the story page is requested from this site; views of a copy served by an AMP cache are not.
