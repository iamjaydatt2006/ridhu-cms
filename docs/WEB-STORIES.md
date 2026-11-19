# Web Stories

Every story is a real **AMP Web Story**: a standalone `<amp-story>` document at its own address,
`/web-stories/{slug}`, generated from the story's pages. There is no JavaScript slideshow.

**Admin → Web Stories**: All Stories, Create Story, Published, Scheduled, Draft, Archived, Story Categories,
Story Tags, Story Analytics, Story SEO Settings. Each row can be edited, previewed, checked, duplicated,
published, unpublished, archived, restored or deleted, depending on its status and your permissions.

## Addresses

| Address | What it is |
|---|---|
| `/web-stories/{slug}` | the AMP story. New stories get `{title-words}-{id}`; the address does not change on edits |
| `/web-story/{slug}` | old address: 301 to the new one |
| an earlier slug | if an editor changes a published slug, the old one answers 301 (`story_redirects`) |
| `/web-stories/` | discovery: featured, trending, latest, categories, tags, pagination |
| `/web-stories/category/{slug}/`, `/web-stories/tag/{slug}/` | archives (404 when the category or tag has no stories) |
| `/feed/web-stories.xml` `.atom` `.json`, `/feed/web-stories/{category}.xml` | story feeds |

A deleted public story answers 410 Gone. Drafts, scheduled and archived stories answer 404 to the public;
editors open them with `?preview=1` (noindex, not counted as a view).

## Editor

Left: page thumbnails (click to open, drag to reorder, or Move up/down, Duplicate, Delete, Add page from a
template). Centre: a 9:16 canvas; add Text, Image, Shape or Video, drag to move, drag the handles to resize,
arrow keys nudge (Shift for bigger steps), Delete removes, Ctrl+D duplicates, `[` and `]` change the layer.
Right: properties of the page (background colour, photo with focal point, or video with poster and captions;
time before moving on; sound; page button) or of the selected element (text, size, weight, colour, box,
heading; photo, alt text, caption, credit, fit, focal point; shape and colour; video, poster, captions;
position, size, rotation, opacity; entrance animation with length and delay; link). Top: Undo, Redo (also
Ctrl+Z / Ctrl+Shift+Z), Preview page (plays the animations), Preview story (saves and opens the real AMP
page), Save (no page reload), Publish.

Page templates: Blank, Cover, Title and text, Photo and caption, Photo and text, Quote, Number, Video, Call
to action. Story templates (colour accent and label): Photo Story, Breaking News, Election Results, Sports,
Explainer, Entertainment, Business, Event Coverage, Special Report.

Positions are stored in percent of a 9:16 page and text size in percent of the page width, so the layout is
the same at every size. The server cleans every value (unknown element types dropped, numbers clamped,
colours and addresses checked) and the AMP page escapes all text. No HTML, script or style typed into the
editor reaches the story.

Stories made with the earlier editor still work; they open in this editor as element pages.

## The AMP document

`<!doctype html>`, `<html amp lang>`, the AMP boilerplate, `v0.js`, `amp-story-1.0.js` (and `amp-video`,
`amp-analytics` only when used), one `<style amp-custom>` (one class per distinct style, well under AMP's
75,000-byte limit), `<amp-story standalone title publisher publisher-logo-src poster-portrait-src
[poster-square-src] [poster-landscape-src]>`, `amp-story-page` (unique ids), `amp-story-grid-layer`,
`amp-img`, `amp-video`, `amp-story-page-outlink` for page buttons and a closing page with related articles.

**`amp-story-bookend` is not used.** It was removed from AMP; the official validator rejects its script
(tested). The closing page and page outlinks replace it.

Elements sit in a `9:16` layer (`aspect-ratio="9:16"`), and text is sized in container units, so a story keeps
its proportions on every screen. Desktop shows AMP's centred single panel with previous/next buttons;
phones show it full screen.

## Media

* Images: Media library upload (real JPEG/PNG/GIF/WebP checked by bytes, 2 MB, duplicates reused, alt text,
  caption and credit stored). Poster and logo sizes are checked: logo 1:1 ≥ 96 px, portrait 3:4 ≥ 640x853,
  square 1:1 ≥ 640, landscape 4:3 ≥ 853x640. External images cannot be measured and show "Not tested".
* Videos: MP4 (H.264) or WebM (VP8/VP9/AV1), checked by bytes and with ffprobe, at most 60 s and 30 MB (and
  the server's upload limit), remuxed for streaming with ffmpeg (no re-encoding) and given a poster frame.
  Needs ffmpeg on the server; without it, use https:// addresses.
* Captions: WebVTT, at most 200 KB, script tags removed.
* AMP needs https:// for video and caption addresses. On a plain-http development site those cannot validate;
  the report says so.
* WebP: uploads are re-encoded to WebP when PHP's GD has WebP support. AVIF is not produced.

## Publishing

Publish and Schedule first run the story report (below, without the live checks) and stop on any error:
required fields, poster, logo, alt text, media files present, links and addresses safe, the official AMP
validator (when it can run), required amp-story attributes, structured data and meta tags. After publishing,
sitemaps and feeds are marked for rebuild and the home page cache is cleared. Scheduling uses the server
(`Workflow::tick()` on requests and `tools/cron.php`), never the browser.

`modified_at` (sitemap `lastmod`, `dateModified`) moves only when something a reader or crawler sees changes
(content hash); views and saving without changes do not move it.

## Report

Admin → story → Checks → *Run full report*: every check shows Valid, Warning, Error, Not applicable or Not
tested, with a fix. The full report also requests the public page (status, robots), the story sitemap and
the story feed, and checks external media and links. "Not tested" is never counted as passed.

Google's Rich Results Test is not run from the CMS (it has no API for this); paste the address into
https://search.google.com/test/rich-results. Passing these checks does not guarantee that Google indexes a
story or shows it in a search feature.

## Structured data and meta

One `NewsArticle` in the site's shared graph (one Organization with logo, one WebSite, one WebPage): headline,
description, image (portrait, square and landscape posters), author (the story's author as a Person),
publisher, `datePublished`, `dateModified`, `mainEntityOfPage`, `inLanguage`, `articleSection`, `keywords`
(tags). No BreadcrumbList on the story (none is visible). Meta: title, description, canonical, robots,
Open Graph, Twitter Card, author, `lang`. Published stories are indexable unless an editor ticks "do not index"
(the report warns) or indexing is switched off in Story SEO Settings.

## Analytics

Measured: views (each request of the story page from this site; previews and AMP-cache copies are not counted).
Computed and labelled as such: views per day, views per story by month. Not measured here: depth, taps, time;
those are in Google Analytics when a Measurement ID is set (event `story_page_view`).

## Commands

```
node tools/amp/validate.mjs https://example.com/web-stories/slug   # official AMP validator
node tools/a11y/schema-check.mjs URL --expect=NewsArticle          # schema.org vocabulary
php tools/ci-seed.php --yes                                         # test data for CI only
```
