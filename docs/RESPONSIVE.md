# Responsive layout

How the public site and the admin adapt to screen size, and how that is tested. The site stylesheet is
`assets/css/site.css`, the admin one `database/admin/admin.css` (see [ADMIN-UI.md](ADMIN-UI.md) for its components).

## Layout system

| | Public site (`site.css` §tokens) | Admin (`admin.css` §1) |
|---|---|---|
| Container | `.wrap`: `max-width: var(--wrap)` (1200 px), centred | `.content`: full width beside the sidebar; centred and capped at 1920 px on screens ≥ 2200 px; 1280 px with the "Fixed content width" preference |
| Side padding | `--pad: clamp(16px, 2.5vw, 32px)` | `--page-x`: 24 px, 16 px ≤ 768 px |
| Spacing scale | `--sp-1` … `--sp-10` (4, 8, 12, 16, 20, 24, 32, 40, 48, 64 px) | the same scale |
| Type | fluid headings (`--fs-h1: clamp(28px … 36px)` …), article text `clamp(17px … 18px)`, nothing under 12 px | fixed UI sizes 12–28 px |
| Safe areas | `viewport-fit=cover`; `.wrap`, the bottom bar and the share bar keep clear of notches (`env(safe-area-inset-*)`) | sidebar, top bar and content keep clear of notches |

Grids use `minmax(0, 1fr)` columns and flex items `min-width: 0`, so long words and URLs wrap (`overflow-wrap:
anywhere` on headings, table cells, message bodies) instead of pushing the page sideways. No page relies on
`overflow-x: hidden` on `html` or `body` to hide overflow.

## Breakpoints (content-driven)

Public: 1200 (four to three columns), 1024 (section bar → drawer), 900 (sidebar under the article), 768 (phone
header, bottom navigation bar), 575 / 480 (one column, compact cards). Admin: 1024 (sidebar → icon rail; drawer
below), 860 (inbox: one panel at a time), 768 (forms stack, tables become cards), 575 / 480 (compact).

Touch is detected with `(pointer: coarse)`, not with the width: on touch screens form controls are 44 px and 16 px
text (no iOS zoom), and every link or button is at least 24 x 24 px (WCAG 2.2 "target size, minimum"); headline links
get vertical padding that enlarges what a finger hits without moving the text.

## Tables

| Strategy | Used for |
|---|---|
| Card rows (`table.tbl-cards`) under 768 px: each row a card, each cell labelled with its column (`data-label`, set by `admin.js`), the first cell is the card's heading; the header becomes a "Sort by" strip of the sortable columns | articles, live blogs, categories, tags, pages, assignments, web stories, revisions, error pages, comments, reporters, author articles, backups, push history and subscribers |
| Horizontal scrolling inside the panel (`.tbl-wrap`) | wide data grids that must keep their columns: permissions matrix, notification preferences, push delivery details, SEO reports |
| Media Library list → cards | `media.php?view=list` |

Sorting, filters, pagination and bulk selection work the same in every mode.

## Menus and dialogs

Dialogs are native `<dialog>` elements, centred in the viewport at every size, never wider or taller than the
screen (the content scrolls inside), with the page behind locked. Drop-down menus (admin account and notifications,
the public "More" menu) are capped to the space below their button and scroll inside, so they fit a phone held
sideways. The admin sidebar is a drawer below 1024 px (backdrop, Escape, Tab stays inside, focus returns, the page
does not scroll); the public sections open in a drawer below 1024 px.

## Tests

```bash
cd tools/a11y && npm ci
node layout-audit.mjs --selftest                               # the audit detects each kind of fault
node layout-audit.mjs http://127.0.0.1:8188 --user=… --pass=… --pages-file=/tmp/pages.json [--shard=0/3] [--stream=f.jsonl]
node overlay-check.mjs http://127.0.0.1:8188 --user=… --pass=…    # every menu and dialog opened on phones, tablets, desktop
node responsive-behaviour.mjs http://127.0.0.1:8188 --user=… --pass=…   # drawers, rail, picker, bulk bar
node responsive.mjs http://127.0.0.1:8188 --user=… --pass=…      # the shorter fixed page list (CI)
```

`layout-audit.mjs` finds the pages itself: the public templates from the site's own links (home, search with and
without results, 404, sitemap page, live blogs, web stories, article / category / tag / author pages, every static
page) and every admin screen by crawling the admin (links that change data are skipped). Each page is opened at
320, 360, 375, 390, 414, 480, 540, 600, 768, 820, 900, 991, 1024, 1280, 1366, 1440, 1600, 1920 and 2560 px, four
landscape sizes (667 x 375, 844 x 390, 915 x 412, 1180 x 820) and at 200 % zoom (640 x 450 at device scale 2), with
touch emulation up to 1024 px. It reports sideways scrolling and the elements that cause it, overlapping controls,
headings and images, text cut off without an ellipsis, touch targets under 24 px, text under 12 px, stretched or
overflowing media, console errors and failed requests.

Not counted as errors: media the AMP story runtime could not fetch from another host (the CI seed story points at
`example.com` images, like failed requests to other hosts, which are never counted), and on AMP story pages the
overlap, clipping and target checks (the runtime draws its own controls). A failed request for a file on the site
itself is always reported.
