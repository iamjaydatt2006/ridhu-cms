# Page layout: column balance and story distribution

The public pages place columns side by side: the homepage top band (left headlines · lead and story rows · ad and
*Just In*), the homepage category blocks beside a right column, and story and section pages beside a sidebar. Each
column used to get a fixed number of stories (6 rows, 6 briefs, 10 *Just In* lines, 6–8 *Most Read*). Items of
different kinds have very different heights (a story row with a picture and a standfirst is about 135 px, a headline
line about 85 px), so the columns never ended together and left empty areas of 400–2,000 px.

## How it works now

* **`App\Layout\Fit`** estimates the rendered height of each listing item from its headline (word-wrapped at the
  column's width and font size) and its parts (picture, standfirst, section label). The constants are the sizes of
  `assets/css/site.css` on the desktop layout (container 1136 px: left 206 px, centre 566 px, side 300 px).
* **`App\Layout\Picker`** hands out a page's stories in reading order. Every story appears once per page. `fill()`
  takes stories while they fit a height budget, so a column ends within about half an item of its neighbour.
* **`App\Layout\Widgets`** builds the side widgets from real stories only: *Most Read* (views, last 7 days),
  *Trending News* (stories marked trending), *Latest Updates*, *Popular Articles* (shares, comments, likes; last 30
  days) and *Editor's Picks* (stories marked featured). Widgets are added until the side column is about as tall as the
  main column. A widget is shown only with at least 3 stories that the page does not already show, and at most 8. The
  candidate lists are read in one cached bundle per minute.
* **`includes/partials/side-widgets.php`** renders the widgets for the homepage rail (`home`) and for story and
  section pages (`dyn`).

Where it is used:

| Page | Main column | Side column |
|---|---|---|
| Home, top band | lead + up to 6 story rows (fewer when there are few stories) | left: briefs up to the centre's height; right: box ad + *Just In* up to the same height |
| Home, category blocks | blocks continue with stories not shown above (hand-picked blocks keep the editor's choice); an empty block is left out | widgets up to the blocks' height, box ads |
| Category | the page's stories | widgets without those stories, Live TV, videos, ads |
| Story, live blog | the story (its text and pictures; a live blog's updates on this page) | Related, then widgets without this story, its related stories or the previous / next story |

## Empty areas collapse

* A top-band column with nothing to show is not printed (`hm-top--no-left`, `hm-top--no-right`), and the other
  columns take its room. The homepage right column is left out (`hm-layout--full`) when it has neither widgets nor ads.
* Advertisement wrappers are printed only when the placement returns an ad. Unfilled AdSense units and ads limited to
  other devices are hidden by CSS (`site.css` §ads).
* Web Story rows never repeat posters: the homepage *Trending* row lists only stories the first row does not show.
  On `/web-stories/`, the *Featured* and *Trending* rows are shown only when they are not the whole catalogue.
* The side columns follow the reader (`position: sticky`). A column taller than the window sticks by its bottom edge
  (`--side-h`, set by `assets/js/main.js`), so its last widgets are reachable before the end of the page.

## Responsive

* ≥ 1025 px: three-column top band; blocks + 300 px rail.
* 769–1024 px: centre + right side by side; the left briefs run in a full-width row under both (as many per line as
  fit, the pictured brief spanning two lines).
* ≤ 768 px: one column. Briefs one per line on phones; widgets follow the content.

## Recalibrating

After a change to fonts, column widths or item markup, measure the items again (for example with Puppeteer: height,
headline length and line count of `.hm-left .brief`, `.story-row`, `.timeline li`, `.rank-list li`, `.dyn-card`) and
update the constants in `src/Layout/Fit.php`. Columns stay balanced as long as an estimate is within about one line.
