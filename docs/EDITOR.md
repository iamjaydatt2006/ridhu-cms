# Rich-text editor

Every rich-text field in the admin (story text, live-blog updates, static pages) uses one component,
`database/admin/editor.js` (served as `admin/editor.js`). It has two modes:

- **Visual**: [Jodit](https://github.com/xdan/jodit) 4.21.0 (MIT).
- **HTML source**: [CodeMirror 6](https://codemirror.net/) (MIT), bundled with Ridhu's own setup.

It replaced CKEditor 5 and CodeMirror 5 after release 1.3.0. Stored HTML and the database structure are unchanged.

## Files

| Path | What it is |
|---|---|
| `database/admin/editor.js` | The component. It turns every `<textarea data-richtext>` into an editor. |
| `database/admin/includes/foot.php` | Loads the vendor files and `editor.js`, and passes `RIDHU_EDITOR`: the server's allowed elements, attributes and iframe hosts, the upload address, the accepted file types and the size limit. |
| `database/admin/admin.css` | The editor's frame, dialogs and media blocks (search for "rich-text editor"). The text itself uses the site's typography: `assets/css/typography.css` ([TYPOGRAPHY.md](TYPOGRAPHY.md)), loaded by `includes/head.php` with the site's fonts; the editing area has the class `rt-content`. |
| `assets/vendor/jodit/` | Jodit's own English build, unchanged, with its licence. |
| `assets/vendor/codemirror6/ridhu-codemirror.min.js` | CodeMirror 6 with HTML and robots.txt support. It exposes `window.RidhuCodeMirror`. `LICENSE` holds the licences of every package inside. |
| `assets/vendor/js-beautify/` | Used by "Format" in HTML source. |
| `tools/editor-build/` | Builds the two vendor folders from pinned npm packages. It is not shipped. |

CodeMirror 6 is also the code editor for robots.txt (*SEO → robots.txt*) and custom code (*Integrations → Head / Body / Footer code*).

## One canonical HTML

The editor of the active mode holds the latest text, and `ta.ridhuGetHtml()` reads it from there. The textarea, which is what the form submits, is updated on every change and again on submit. Switching modes moves the text explicitly:

- **Visual → source**: the visual HTML, formatted for reading. If nothing was edited in the visual editor since the last switch, the source comes back exactly as it was left, so whitespace does not churn.
- **Source → visual**: if the source is unchanged, the visual editor is shown as it was. Otherwise the HTML is made inert first (see Security) and loaded. Markup that the visual editor would drop is listed before switching, with two choices: "Keep editing HTML" or "Convert and switch". The check counts tags as written in the source, so markup that the browser's own parser drops (a `<td>` outside a table) is reported too.
- A story whose stored HTML the visual editor would change opens in HTML source, unchanged, with a notice.
- Markup that exists only for the visual editor, such as `contenteditable="false"` on media blocks and Jodit's `data-jodit-*` attributes, is added on the way in and removed on the way out. It is never stored.
- Switching modes fires `richtext-change`. The mode (`content_mode`) and the form of the text are part of the autosaved working copy.
- Opening a field never rewrites its text. The textarea keeps the stored HTML until something is edited, so saving an untouched field stores exactly what was there.
- A textarea with `data-mode="html"` opens in HTML source with its exact text, without firing `richtext-change`. Pages use this to reopen in the mode they were saved in (`pages.editor_mode`).
- A textarea inside a `<label>` is moved after the label (which gets `for`). Otherwise a click anywhere in the editor activated the label's first button, the "Visual" tab, and HTML source switched back to the visual editor on every click. This was the cause of the Pages source-mode bug.

Contract used by `collab.js` (autosave), `article-kit.js` and `article-edit.php`:

- On the textarea: `ridhuGetHtml()`, `ridhuSetHtml(html)`, `ridhuInsertHtml(html)`, `ridhuMode()` (`visual` or `source`), `ridhuEditable()` (the visual editing element, or `null` in source mode) and `ridhuReady`.
- Events: `richtext-ready`, `richtext-change`, `richtext-blur` and `richtext-count` (`{words, characters}`).
- The hidden field `<name>_mode` is `visual` or `html`.

## Visual toolbar

Undo and redo; paragraph, Heading 2 to 6, quote and code block (no Heading 1: the headline is the page's only level-one heading; a level-one heading in stored text is shown as level two); font (only the fonts the site allows); size; bold, italic, underline, strikethrough, subscript, superscript, inline code and highlight (`<mark>`); text and background colour; remove formatting; bulleted and numbered lists (with marker styles); outdent and indent; alignment; line spacing; quotation; horizontal line; link (with new tab and nofollow); image; gallery; video or embed; table; special characters; find and replace (Ctrl+H). The mode tabs and Full screen sit above the toolbar.

On screens under 768 px the toolbar is one compact row and the other buttons are in the "…" menu. Jodit's menus open inside the screen. On touch screens the buttons are at least 44 × 44 px.

The toolbar sticks under the admin header while the page scrolls. In full screen it stays at the top and only the text scrolls. Escape leaves full screen.

## HTML source

Syntax highlighting, matching tags and brackets, automatic closing tags, autocompletion of elements and attributes, indentation, line numbers, active line, folding, search and replace (Ctrl+F; the panel sits at the top), multiple cursors (Ctrl+D selects the next occurrence; Ctrl+click adds a cursor; Alt+drag selects a rectangle), and diagnostics in the gutter. The diagnostics cover unclosed or mismatched tags, plus anything the server will remove when the story is saved: script, event handlers, `javascript:` links, untrusted iframes, and elements or attributes outside the allow-list.

Tools: Format, Find, Replace, Undo, Redo, Copy all, Select all, Wrap (on or off), Line numbers (on or off), Full screen, and Visual editor (return).

## Images and media

The **Image** dialog takes an image from the Media Library, an upload or an address:

- **Uploads** go to `media-upload.php` with the session's CSRF token. The dialog shows the progress and offers Cancel. The type, extension and size are checked before sending, and again on the server. Only one upload runs at a time, and Insert waits for it. An image that is already in the library is reused.
- **Fields**: alternative text (required unless "Decorative"), caption, credit, title, position and width.
- **Editing**: double-click an image, or click it and use the pencil in its toolbar.

The **Gallery** dialog collects photos from the Media Library or uploads (several at once, with progress and Cancel). Each photo has alternative text (required unless "Decorative"), a caption and a credit; photos can be moved up, down or removed. The layout is a grid of 1–4 columns (photos cropped to one shape) or masonry (each photo in its own shape), with an optional caption for the whole gallery. Double-click a gallery to edit it. A gallery saved in *Media → Galleries* is placed with `[gallery id=N]` on its own line.

The **Video or embed** dialog takes a link or embed code, or a video file:

- **Links**: YouTube (including Shorts), Vimeo, Dailymotion, X, Instagram, TikTok, Facebook, Spotify and Google Maps are recognised as they are typed, with the provider's name and, where there is one, a preview picture. Another https address is accepted with a notice that it will be shown as a link.
- **Files**: an MP4, WebM or Ogg file (an upload, with progress and Cancel, or an address), an optional second format for browsers that cannot play the first, a poster image, Repeat and Muted. The file plays in the dialog before it is inserted.
- **Both**: width (full, 75 % or 50 %) and a caption.
- **Editing**: double-click a video or embed to change it, or use **Remove** in the dialog.
- After a video, image, table or other block at the end of the text, an empty paragraph is kept below it, so the cursor never gets stuck inside or after the block. Trailing empty paragraphs are not stored.

Stored markup (the same classes CKEditor wrote, so existing stories and the public CSS keep working):

| Choice | Stored HTML |
|---|---|
| Image, centred | `<figure class="image"><img …><figcaption>Caption <span class="credit">Credit</span></figcaption></figure>` |
| Left, text wraps | `figure.image.image-style-align-left` |
| Right, text wraps | `figure.image.image-style-side` |
| Width 25–75 % | `figure.image.image_resized` with `style="width:50%"` |
| Full width | `figure.image.image_resized` with `style="width:100%"` |
| In the line of text | a bare `<img>` |
| Link or embed code | `<figure class="media"><oembed url="…"></oembed></figure>` (the site renders the player), with an optional `<figcaption>` |
| Video file | `<figure class="media"><video controls preload="metadata" poster="…"><source src="…" type="video/mp4"><source src="…" type="video/webm"></video><figcaption>…</figcaption></figure>` |
| Video width 75 % or 50 % | `figure.media.media-w75` or `figure.media.media-w50` |
| Gallery | `<figure class="gallery gallery-cols-3 [gallery-masonry]"><figure><img …><figcaption>Caption <span class="credit">Credit</span></figcaption></figure>… <figcaption>Gallery caption</figcaption></figure>` |

## What is stored: the server decides

`App\Html::forStorage()` sanitises every save and `App\Html::clean()` every render, with HTML Purifier and the site's allow-list. Inline styles are reduced to `text-align`, `width`, `height`, `list-style-type`, `margin-left` (indent), `color`, `background-color`, `font-size`, `font-family` and `line-height`. Each value is validated: colours, lengths, and font names (only those in `Html::ALLOWED_FONTS`). Positioning, `url()`, `expression()` and every other property are removed. HTML comments are kept, except conditional comments (`<!--[if …]>`). An embed's width class and caption are kept when it is stored and rendered.

## Security

- Before HTML enters the visual editor, which is a live DOM inside the admin, `inert()` removes script, object, embed, form, base, meta and link elements, every `on…` attribute, `srcdoc`, `javascript:`, `vbscript:` and `data:` addresses (apart from `data:` images), and iframes from hosts outside the allow-list. Nothing in a story can run in the admin. The server sanitiser remains the authority on what is stored and shown.
- `b` and `i` are kept as written (Jodit's replacement by `strong` and `em` is turned off), so opening and saving a story changes no tag. The only normalisation a save makes is the `<tbody>` every browser adds to a table written without one.
- The admin's own table enhancements (sort buttons, screen-reader captions, card labels in `admin.js`) skip tables inside the editor, which are story content.
- Pasted HTML is cleaned by Jodit (`insert_clear_html`). Uploads use the existing permission check (`media`) and CSRF header. Neither library needs `'unsafe-eval'` in the Content Security Policy.
- The site's CSP (`App\Integrations\Csp`, public and admin) now also allows map embeds in `frame-src` (`https://www.google.com/maps/`, `https://maps.google.com`, `https://www.bing.com/maps/`), which the sanitiser already accepted.

## Building and updating the editor

```
cd tools/editor-build
npm ci            # exact versions from package-lock.json
npm run build     # writes assets/vendor/jodit and assets/vendor/codemirror6
```

The build is deterministic. CI audits the packages (`npm audit`), rebuilds, and fails if the committed files differ from a fresh build. To update, change the version in `package.json`, run `npm install`, `npm run build` and `node tools/a11y/editor.mjs …`, then commit `package.json`, `package-lock.json` and both vendor folders.

## Tests

`tools/a11y/editor.mjs` runs in real Chrome with database checks, and runs in CI (browser-flows job). It changes test data, so it needs `--yes` and a test database. It covers:

- every toolbar function;
- every source-mode feature and tool;
- the typography fixture (`tools/fixtures/typography.html`) round-tripping without loss, without added wrappers and without whitespace churn, five times;
- the lost-markup warning; event handlers never running;
- the image dialog: validation, upload progress, cancel, duplicates, Media Library, every position, editing;
- video and embeds;
- autosave from typing in both modes and from switching modes;
- Update, the public page and reload;
- 320, 390, 768, 1024, 1440 and 1920 px: no sideways scrolling, sticky toolbar, "…" menu, touch sizes, header menus above the toolbar;
- full screen;
- live updates, pages, robots.txt and Integrations.

```
SITE_ROOT=/path/to/site node tools/a11y/editor.mjs http://127.0.0.1:8099 --user=… --pass=… --db=TEST_DB --mysql="mysql -h127.0.0.1 -uroot" --yes
```

`tools/a11y/autosave.mjs` (autosave and recovery), `tools/a11y/pages.mjs` (Pages, including source mode and video editing; see [PAGES.md](PAGES.md)) and `tools/sanitizer-test.php` (allow-list, attacks, idempotent storage) cover the rest. `tools/render-snapshot.php` compares how every stored story, page and live update renders before and after a change.

## Migration and rollback

- **Migration**: none is needed. Stored HTML uses the same markup as before, and no table or setting changes. The render snapshot of the existing content showed no visible change. A one-click update removes the old `assets/vendor/ckeditor5` and `assets/vendor/codemirror` files if an earlier one-click update installed them and they are unchanged. Otherwise delete those two folders by hand; nothing loads them any more, so leaving them is harmless.
- **Rollback**: install the previous release (1.3.0) from its ZIP, or `git revert` the editor commit. Stories saved with the new editor stay valid for CKEditor. The only new markup is inline colour, font, size, line-height and indent styles; the previous sanitiser removes those when it renders, and the text stays.

## Known limits

- Jodit writes a quotation as `<blockquote>text</blockquote>` without an inner `<p>`. Both forms are valid and render the same.
- Line spacing has no "Default" entry. Remove formatting resets it.
- Font sizes are not capped by the server, only validated as lengths.
- Plugin objects (`<object>`, `<embed>`) are never shown in the visual editor. The server turns them into a trusted host's iframe or removes them.
- Typing `</` in HTML source completes the closing tag, as in most code editors. Type the opening tag and the text, and the closing tag is already there.
