# Accessibility

Target: WCAG 2.2 Level AA for the public site and the admin panel.

**This project is not certified or declared WCAG compliant.** Automated tools find a minority of
accessibility problems. The sections below separate what was checked by a tool, what was checked by a
script that drives a real browser, and what has not been checked at all.

## What was tested

### 1. Automatic: axe-core (`tools/a11y/audit.mjs`)

axe-core 4.14.1 in Chrome, rules `wcag2a`, `wcag2aa`, `wcag21a`, `wcag21aa`, `wcag22aa`, `best-practice`,
plus custom checks (exactly one `<main>`, heading order, skip link present, visible focus indicator, form
field border contrast of at least 3:1).

- Public site: 18 templates at 1280 px and 390 px.
- Admin: 37 templates at 1280 px and 390 px (needs a login, so it runs locally only).
- Last local run: 0 serious or critical axe findings, 0 custom findings, 0 JavaScript errors.

Run it:

```
cd tools/a11y && npm ci
node audit.mjs http://127.0.0.1:8099 --only=public
node audit.mjs http://127.0.0.1:8099 --only=admin --user=NAME --pass=PASSWORD
```

CI runs the public audit and the keyboard script on every push (job `seo`).

### 2. Scripted browser behaviour (`tools/a11y/keyboard.mjs`)

These drive real key presses in Chrome and assert the result:

- The skip link is the first Tab stop and moves focus to `#main-content`.
- Tab moves through the home page (about 100 stops) without a keyboard trap.
- The mobile drawer opens as a modal dialog, keeps Tab inside, and Escape returns focus to the menu button.
- The ticker pause button works with the keyboard and sets `aria-pressed`.
- Pagination has a labelled `<nav>` and `aria-current` on the current page.
- The contact form puts `aria-invalid` only on the wrong field, links the message with `aria-describedby`, and keeps typed values.
- No horizontal scrolling at 320 px, nor at 640 px wide (the equivalent of 200% zoom of a 1280 px window).
- WCAG 1.4.12 text-spacing override produces no clipped headings, meta lines or paragraphs.
- No duplicate ids and no dangling `aria-controls`, `aria-labelledby` or `aria-describedby` on public pages and 8 admin pages.
- Admin: skip link, sidebar `aria-expanded` and `aria-controls`.
- Media details dialog (only when the media library has an image): role, name, focus inside, background inert, Tab trapped, Escape restores focus.

The media metadata save (alt, title, caption, description) and the admin table captions were checked by
one-off scripts during development. Those scripts are not part of the repository.

### 3. Contrast values (computed against white)

| Token | Value | Ratio |
|---|---|---|
| `--ink` | `#111111` | 18.88:1 |
| `--muted` | `#555555` | 7.5:1 |
| `--faint` | `#6b6b6b` | 5.33:1 |
| brand | `#1a3e8c` | 9.94:1 |
| `--control-border` (inputs, selects, textareas) | `#8a8a8a` | 3.45:1 |

Light theme only. Brand colour can be changed in Site Settings → Branding, and the ratio is then the editor's responsibility.

## Problems the audit found and fixed

- Form field borders were `#cfcfcf` on white, 1.56:1. WCAG 1.4.11 needs 3:1. All fields now use `--control-border`.
- The admin focus ring was a faint 28% tint of the brand colour. It is now solid.
- Admin placeholder text and sitemap page greys were below 4.5:1.
- Several advertisement slots shared the same landmark name.
- The mobile drawer, admin dialogs and the editor's embed dialog had no focus management. They now share one pattern.
- The breaking ticker moved with no way to pause it.
- The web story player had no landmark, no slide semantics and no pause control.
- Admin tables had no `<caption>`. The comment and contact forms reported errors in one place only.
- The ticker pause button was partly overlapped by its container (target size, 2.5.8).
- The comments heading opened with `<h2>` and closed with `</h3>`.

## Design choices

- Native elements first. ARIA is used where HTML has no equivalent (dialog state, `aria-pressed`, `aria-current`, live regions).
- Dialogs use `role="dialog"`, `aria-modal`, an `inert` background, Escape to close and focus restore (`database/admin/a11y.js`, `assets/js/main.js`). Native `<dialog>` was not used because the existing markup is div-based.
- `.visually-hidden` (alias of `.sr-only`) exists in both stylesheets.
- `prefers-reduced-motion` stops the ticker and the story auto-advance and removes transitions.
- Image metadata (alt, title, caption, description) is editable in Media → image details and saved through `Media::updateMeta()`.
- The optional accessibility-preferences panel was **not built**. Browser and OS settings (zoom, reduced motion, contrast) already work with the site.

## Known limitations

- **Admin table captions and scroll-region labels are added by JavaScript** (`admin.js`). Without JavaScript they are missing.
- Jodit and CodeMirror 6 internals are excluded from the custom checks. Their wrappers, labels, touch sizes and keyboard use are tested by `tools/a11y/editor.mjs`.
- Editors can still publish images without alt text. The CMS now has a field and a hint, but does not block it.
- Captions, transcripts or audio description for video that editors embed are not provided or enforced.

## Not verified

None of the following was done. Treat them as open work before claiming conformance.

- **No screen reader testing.** NVDA, JAWS, VoiceOver and TalkBack were not run. Announcement behaviour of live regions, dialogs and the story player is unconfirmed.
- Lighthouse, WAVE and the W3C HTML validator were not run.
- Real browser zoom to 400% and OS-level text scaling were not tried. Only viewport widths were emulated.
- Voice control, switch access and Windows High Contrast / forced-colors mode.
- Firefox and Safari. Only Chrome was used.
- Each admin screen by hand, and every state of each screen (errors, empty tables, long text, all editor tools).
- Dark mode. The site has none.
- Content written by editors (alt text quality, heading structure inside articles, link text).

## Manual checklist for a release

1. Tab through the page. Focus must always be visible and in a logical order.
2. Open and close the menu drawer and each dialog by keyboard. Focus must return to the trigger.
3. Submit each form empty. Each message must be reachable and announced.
4. Zoom to 400% at 1280 px wide. Nothing may need two-direction scrolling.
5. Run a screen reader over the home page, an article, the contact form and the web story player.
