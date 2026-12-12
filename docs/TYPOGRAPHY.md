# Typography of rich content

Story text, live-blog updates and static pages are written in the editor ([EDITOR.md](EDITOR.md)), stored as sanitised HTML and shown by one stylesheet, `assets/css/typography.css`. The same stylesheet styles the editor's text area, so a story looks the same while it is written, in the preview and when it is published.

## The pipeline

| Step | Where | What happens |
|---|---|---|
| Writing | `database/admin/editor.js` | Jodit or HTML source. The text area has the class `rt-content` and the site's fonts and typography. |
| Saving | `App\Html::forStorage()` | HTML Purifier with the article allow-list (elements, attributes, CSS properties, fonts, URL schemes). Trusted iframes, native media and oEmbed are rebuilt from checked values. Idempotent: storing twice changes nothing. |
| Showing | `App\Html::clean()` | The same sanitising, then (render only): oEmbed becomes the player; each table is wrapped in `<div class="table-wrap" role="region" tabindex="0" aria-label="Table: caption">`; `pre` becomes focusable; images get loading, decoding, size and `srcset` (see below); empty paragraphs are dropped. Cached by content hash and `DEFINITION_REV`. |
| Page | `article.php` (also the draft preview), `page_body()`, `App\LiveView` | Inside `.dyn-article-body`, `.page-body` or `.prose`. |
| Style | `assets/css/typography.css` | Loaded after `site.css` on every public page, and by the admin pages with the editor. |
| Behaviour | `assets/js/main.js`, `assets/js/lightbox.js` | Broken images keep a box. Galleries open in the lightbox (loaded only on pages with a gallery). |

Nothing else styles content: `site.css` keeps element defaults for the rest of the site and has no rule for the content containers.

## Tokens

All tokens are defined on the content containers as `--ty-*`. They fall back to the site's tokens (fonts, headline weight, text size and text colour are fixed by the theme) and to site.css's defaults where those are not defined, as in the admin. `App\Appearance::contentCss()` passes the Appearance choices to the editor.

- **Families**: `--ty-font-text` (editorial serif), `--ty-font-head`, `--ty-font-ui` (h5, h6, captions, tables, attributions), `--ty-font-mono`.
- **Sizes**: `--ty-size` (fluid, 17–19 px), `--ty-h1`… `--ty-h6` (h1–h3 fluid with `clamp()`), `--ty-small`, `--ty-caption`, `--ty-table`, `--ty-code`, `--ty-quote`.
- **Weights and line heights**: `--ty-w-text`, `--ty-w-strong`, `--ty-w-head`, `--ty-w-ui`, `--ty-lh` (1.68), `--ty-lh-head`, `--ty-lh-tight`, `--ty-ls-head`, `--ty-ls-caps`.
- **Rhythm** (in em, so the reader's text-size control scales the spacing): `--ty-flow` (between blocks), `--ty-head-before`, `--ty-head-after`, `--ty-list-indent`, `--ty-list-gap`, `--ty-figure-space`, `--ty-float-gap`, `--ty-table-pad`, `--ty-code-pad`, `--ty-quote-pad`, `--ty-gallery-gap`. Under 576 px a few are smaller.
- **Colours**: `--ty-ink`, `--ty-strong-ink`, `--ty-head-ink`, `--ty-muted`, `--ty-line`, `--ty-line-2`, `--ty-fill`, `--ty-mark`, `--ty-link`.

The text column is the article column (804 px at desktop widths, at most about 86 characters a line). It does not grow on wider screens.

## Elements

- **Headings**: h2–h4 in the editorial font; h5 and h6 as labels in the interface font, h6 in capitals. Sizes descend at every width. A level-one heading in stored text is shown as level two, since the page headline is the only h1. Headings, rules, tables, code blocks, media and galleries start below a floated image.
- **Text**: `strong`/`b`, `em`/`i`, `u`, `s`, `del` (struck, muted), `ins` (underlined), `mark`, `small`, `big`, `sub`/`sup` (without changing the line height), `abbr[title]` (dotted), `cite`, `q` (curly quotes), `dfn`, `time`, `data`, `var`, `address`, `bdi`/`bdo`, `ruby`/`rt`/`rp`, `wbr`, `br`. Long words and URLs wrap.
- **Lists**: hanging indent with markers inside the column. Nested levels: disc → circle → square, 1 → a → i, unless the editor chose a style (`type`, `list-style-type`, `start`, `reversed`, `li value`). Lists with three-digit numbers get more room. Lists beside a floated image move clear of it. Classes for hand-written HTML: `list-alpha`, `list-roman`, `list-none`, `list-check`. Description lists show term and description side by side (stacked on phones).
- **Quotations**: a rule and italics; attribution with `<cite>` or `<footer>` inside the quotation; a nested quotation is smaller with a lighter rule. Social-post blockquotes are left to their platform.
- **Code**: inline code wraps; `pre` keeps whitespace and tabs, scrolls sideways inside its own box and can be scrolled with the keyboard.
- **Rules**: two rules in a row show as one.
- **Images**: the [image dialog](EDITOR.md#images-and-media) classes. A centred image is as wide as its file and never enlarged. A width of 25–100 % fills that width. A left or right image floats at most 46 % wide (each starts on a new line so text never runs in a narrow channel between two). Under 576 px side images stack full width. An image in the line of text stays inline. Captions are as wide as the image, credits in italics. A broken image keeps a box with its description.
- **Galleries**: `figure.gallery.gallery-cols-N` (N 1–4) is a grid of equal photos cropped to 4:3. `gallery-masonry` keeps each photo's shape. Columns on smaller screens: 4 → 3 under 768 px, → 2 under 600 px, everything but one column → 1 under 360 px. Media Library galleries (`[gallery id=N]`, `figure.mg`) keep their own layouts from site.css.
- **Lightbox**: each gallery photo is a button ("Open photo 2 of 5: description") that opens a modal dialog with the largest copy, caption and credit, and "Photo 2 of 5". Previous and next work with buttons, ←/→, Home/End and swipes. Escape, the close button or a click beside the photo closes it, and the focus returns to the photo. The page does not scroll behind it.
- **Video and audio**: full width with native controls; captions with `<track>`; no autoplay with sound (the sanitiser keeps `autoplay` only with `muted`).
- **Frames**: never wider than the text. Video frames keep their ratio (from their width and height, else 16:9). YouTube Shorts are vertical and at most 360 px wide. Maps are full width and at least 280 px high. Facebook posts are at most 500 px wide. Every frame is sandboxed, titled, lazy and limited to the trusted hosts (`App\Html::IFRAME_HOSTS`). Hand-written HTML can use `<div class="embed-responsive [embed-4x3 | embed-1x1 | embed-9x16]">`. `<object>` and `<embed>` become a trusted host's iframe or are removed.
- **Tables**: always 100 % of the text width. A table wider than that scrolls inside its labelled box, never the page. Columns keep at least 7 em, links and code in cells wrap. Captions sit above. Header row with a strong rule, row headers shaded, footer rows ruled. `colspan`, `rowspan`, `colgroup`/`col` and `headers`/`scope` are kept.
- **Other**: `details`/`summary` (keyboard-operable), `section`, `article`, `header`, `footer`, `nav` (plain blocks), `aside` (a shaded note). `main` is unwrapped and `dialog` is not allowed in content.

## Images and loading

`App\Html::prepare()` adds to every image:

- `loading="lazy"`, except the first image within the first 1,200 characters of the text, which may be in view at once (`loading="eager"`);
- `decoding="async"`;
- width and height from the file when the HTML has none, so nothing shifts while loading;
- `srcset` from the image's responsive copies, with `sizes` set to the text column, or to a column for gallery photos. An image narrower than its slot says so, so the browser never enlarges it. A `<source srcset>` without `sizes` gets the same treatment.

## Tests

- `tools/a11y/typography.mjs` (CI: browser-flows) stores `tools/fixtures/typography.html` as a real published story and draft, with a Media Library gallery and generated video, and checks every element at 320, 360, 375, 390, 414, 480, 600, 768, 1024, 1280, 1440, 1920 and 2560 px. It also checks the lightbox, the preview against the published page, the editor's typography against the site's, a save without changes, and every existing story at 390 and 1440 px. `--browser=firefox` runs it in Firefox.
- `tools/sanitizer-test.php` covers the allow-list and the attacks.
- `tools/render-snapshot.php --compare` covers how existing content renders before and after a change.
