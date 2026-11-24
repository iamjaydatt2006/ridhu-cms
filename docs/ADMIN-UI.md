# Admin interface: shared components

One stylesheet (`admin/admin.css`, sections §1–§9) and shared scripts (`admin/a11y.js`, `admin/admin.js`). Use these
pieces instead of page-specific CSS or inline styles.

## Tokens (§1)

| Group | Tokens |
|---|---|
| Spacing (4 px scale) | `--sp-1` 4 · `--sp-2` 8 · `--sp-3` 12 · `--sp-4` 16 · `--sp-5` 20 · `--sp-6` 24 · `--sp-7` 32 · `--sp-8` 40 |
| Controls | `--ctl` 36 px (inputs, buttons), `--ctl-sm` 28 px, `--tap` 36 px icon buttons (44 px on touch screens) |
| Layout | `--sidebar` 248 px, `--topbar` 56 px, `--page-x` page side padding, `--content-max` (the "fixed width" preference) |
| Dialogs | `--dlg-w` 560 px, `--dlg-w-sm` 420 px, `--dlg-w-lg` 760 px |
| Forms | `--form-col` 220 px: narrowest column of a `.fields` grid |
| Layers | `--z-raised` 5 · `--z-sticky` 20 · `--z-topbar` 30 · `--z-dropdown` 40 · `--z-menu` 50 · `--z-drawer` 60 · `--z-fullscreen` 1000 · `--z-overlay` 1100 · `--z-toast` 1200 |

Breakpoints: sidebar becomes a drawer at ≤ 1024 px; ≤ 860 px inbox shows one panel (opening a message is a browser-history step, so Back returns to the list; the message header itself follows its panel's width with a container query); ≤ 768 px forms stack; ≤ 575 /
480 px compact. Content grids use `minmax(0, …)` so long words never push the page sideways.

## Dialogs

Every modal is a native `<dialog>` opened with `showModal()`: the browser makes the rest of the page inert, keeps Tab
inside and closes on Escape. The base rules (§2) centre every dialog in the viewport (`position: fixed; inset: 0;
margin: auto`), cap it at the viewport size and lock the page scroll while one is open (`html:has(dialog[open])`).

```html
<dialog class="dlg [dlg-sm|dlg-lg]" aria-labelledby="x-h">
  <div class="dlg-box">
    <h2 class="dlg-h" id="x-h">Title</h2>
    <div class="dlg-body">… scrolls when taller than the screen …</div>
    <div class="dlg-act"><button class="btn ghost">Cancel</button><button class="btn">OK</button></div>
  </div>
</dialog>
```

* `RidhuDialog.show(dlg)` opens it and returns focus to the opener when it closes.
* `RidhuDialog.confirm({title, text, ok, cancel, danger})` → `Promise<boolean>`: the shared confirmation. With
  `danger`, Cancel has the focus so Enter never deletes.
* `data-confirm="…"` on a form, submit button or link uses `RidhuDialog.confirm` (falls back to `confirm()` without
  the script); add `data-danger` (form) or the `danger` class (button) for destructive actions and `data-confirm-ok`
  for the button label.
* Body-level modals that are not native `<dialog>`s (the Media Library picker `.media-modal`, the editor's image, video
  and gallery dialogs `.ed-dialog`) are opened with `RidhuDialog.open(el, {labelledby, focus, onClose})` and closed
  with `RidhuDialog.close(el)` (`database/admin/a11y.js`). It keeps one stack of open dialogs:
  * **Layer**: the order of opening. Each open dialog gets `--dlg-layer` (its place in the stack × 2), and the CSS is
    `z-index: calc(var(--z-overlay) + var(--dlg-layer))`. A dialog opened from another is always in front, whatever
    the types. No dialog type has a fixed rank. The element is moved to the end of `<body>`, outside every stacking
    context of the page and the editor (Jodit's toolbar, full screen, transforms).
  * **Inert**: every other child of `<body>` is `inert`, the top dialog never is (a dialog kept in the page, like the
    picker, could be made inert while hidden by a dialog opened earlier: that made the Media Library unusable).
    Closing the top dialog makes the one below active again.
  * **Focus**: moves to `focus` (a selector), `[autofocus]` or the first control; Tab and Shift+Tab wrap inside the
    top dialog; focus that escapes is brought back; on close it returns to the control that opened the dialog.
  * **Keys**: Escape closes the top dialog only.
  * **Scroll**: `html:has(.media-modal.open, .ed-dialog)` hides the page's overflow.
  * Opening an open dialog again does not add a second entry (a double click).
  Native `<dialog>`s (`RidhuDialog.confirm`, `.dlg`) use the browser's top layer, which is above these.
* Their form fields share the admin's field styles: the `.content` rules also apply to `.ed-dialog`, `.media-modal`
  and `.dlg`, which are outside `.content`.

Root cause fixed here: the reset `* { margin: 0 }` removed the browser's `margin: auto` from `<dialog>`, so dialogs
without their own `margin: auto` (the push summary) opened in the top-left corner.

## Tables

* Column helpers: `.col-num` (counts) and `.col-fit` (dates, actions) shrink to their content so the title column
  (`td:has(.t-title)`) gets the width; `.nowrap` keeps a cell on one line; `th.col-sn` / `td.cell-sn` (row counter) is
  hidden between 1025 and 1365 px. A sortable header can show an icon (`$sortTh(col, label, icon)` in articles.php):
  the label stays in `.th-lbl` for screen readers and becomes the button text in the phone "Sort by" strip.
* Between 1025 and 1439 px table cells use 12 px side padding (16 px elsewhere). A list that is still wider than its
  panel scrolls inside `.tbl-wrap`; the page itself never scrolls sideways.

## Forms

* Required fields: `required` on the control is enough. admin.js adds the red `*` (`.req`, hidden from screen
  readers, which announce "required" from the attribute) to its label when the label has none.

* `.field` (label, control, `.hint`, `.f-err`), `.form-stack` (vertical), `.row` (two columns).
* `.fields`: responsive grid; as many columns of at least `--form-col` as fit, one on phones. `.span-all` = full row.
* Team picker: `admin/includes/team-picker.php` (`team_picker($id, $staff, $teamRole)`), see NEWSROOM-COLLABORATION.md.

## Lists

* `.tabs` / `.inbox-tabs`: links or buttons; current = `aria-current="page"`, `aria-pressed` or `.on`; they scroll
  sideways on small screens.
* `.seg`: segmented control (one definition), current = `.on`, `aria-current`, `aria-pressed` or `aria-selected`.
* `admin_pager_bar($pg, $base, $noun, $sizes)`: "Showing x–y of n", rows per page, numbered pager; keeps the query.
* Tables in `.tbl-wrap` scroll sideways on narrow screens instead of overlapping their buttons.

## Tests

* `node tools/a11y/responsive.mjs BASE --user=… --pass=… --widths=…`: sideways scroll, overflowing elements, tiny text,
  console errors.
* `node tools/a11y/ui-flows.mjs BASE --user=… --pass=… --db=… --yes`: the push summary dialog at 8 widths (centred,
  inside the viewport, scroll lock, focus in and back, Tab trap, Escape), Messages, Assignments and the featured image
  upload and the editorial teams dropdown (keyboard, touch, colours, saving, server validation) in a real browser,
  with database checks.
