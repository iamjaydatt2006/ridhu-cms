# Appearance

**Settings → Appearance** (`admin/appearance.php`) changes how the public site looks. It needs the *Website appearance* right (admins always have it).

## Draft, preview, publish

Every change is saved to a draft (`appearance_draft` setting) a moment after you make it, and the preview on the right reloads. Readers keep seeing the published version until you press **Publish**. The preview is the real site with `?ap_preview=1`, which overlays the draft only for signed-in users with the right.

- **Discard draft** drops unpublished changes.
- **Reset to defaults** restores one section's defaults (Branding is never reset).
- **Undo last publish / reset** restores the values from before the last publish or reset.

## Sections

| Tab | Options |
|---|---|
| Branding | site name, tagline, description, logo, mobile logo, favicon, footer logo, footer text |
| Header | layout (centred, left, compact), height, top bar, trending topics, breaking ticker, header ad, header and menu colours |
| Navigation | the header menu (with one level of drop-downs), the footer *Sections* and *Company* columns, and the bottom-bar links; internal paths, external `https://` links or categories; reorder, hide, open in a new tab. Menus change immediately. An empty menu shows the built-in default; *Start from the current menu* copies it. |
| Homepage | top band, right column, web stories, and the category sections: layout, category, number of stories (3–12), automatic (newest) or hand-picked stories, title, visibility and order |
| Footer | footer on/off, which of the four columns show, column titles, editorial identity line, newsletter sign-up, copyright line (`{{year}}`, `{{site_name}}`), developer credit, background, text and link colours. Logo, about text, contact details, map link and social URLs come from Site Settings; categories and company links from Navigation. Sign-ups are stored in `newsletter_subscribers` and can be downloaded as CSV. |
| Typography | interface font and editorial font, text size, headline weight, article text size |
| Layout | page width, right-column width |
| Theme colours | brand, button, icon, headline, body text, page background, lines |

Colours are plain hex values. A dark menu bar, header or footer switches its text to light colours automatically. There are no shadow, gradient or rounded-corner options, by design.

## Where it is stored

Options are ordinary settings (`ap_*` keys plus existing ones such as `site_name` and `brand_color`), read through `App\Appearance::get()`. CSS custom properties come from `Appearance::css()` in the page head. Menus are rows in `nav_items` (`App\Nav`).

## Typography system

The website uses two font roles, defined as tokens in `assets/css/site.css`: `--font-ui` and `--font-editorial`. Section §18 of
the stylesheet assigns every element to one role.

| Element | Role | Default font | Weight |
|---|---|---|---|
| Logo / wordmark | interface | Montserrat | 800 |
| Homepage and article headlines, list headlines, breaking ticker, trending and related titles | editorial | Faustina | 700 (ticker 600) |
| Standfirst, article body, static pages | editorial | Faustina | 400 (bold 700, quotes italic) |
| Section and widget headings | interface | Montserrat | 700 |
| Navigation, menus, trending topics | interface | Montserrat | 600 (current item 700) |
| Category labels | interface | Montserrat | 700 |
| Metadata: author lines, dates, breadcrumbs, captions | interface | Montserrat | 400 |
| Buttons, forms, search, pagination | interface | Montserrat | 600 (buttons) |
| Footer | interface | Montserrat | 400 (headings 700) |

**Sizes.** H1–H3 use `clamp()` (28→36, 22→28 and 19→22 px). The article text is 18→19 px with a line height of 1.68,
inside the 720 px reading column. Small headlines in lists and sidebars are one step larger than the interface text
(17 and 15 px), because a serif reads smaller than a sans-serif at the same size. Headlines use `text-wrap: balance`.

**Fonts per site.** *Admin → Appearance → Typography* chooses the font for each role. Montserrat and Faustina are the
defaults. A site that still had Inter for both roles moved to the new pair; any other choice stays as it was. The
headline weight setting (600, 700 or 800) drives `--fw-headline`.

**Loading.**
- One Google Fonts stylesheet request covers both families, built by `App\Appearance::fontLink()`. Each family appears
  once, even if both roles use the same font. Only the weight ranges in use are requested: Montserrat 400–800, Faustina
  400–700 plus italic. The site gets variable fonts, about one woff2 file per family, with `display=swap` and preconnect
  hints.
- Faustina italic is downloaded only on pages that use it.
- Local fallbacks with matched metrics ("Montserrat Fallback" and "Faustina Fallback": Arial or Times New Roman, each
  regular and bold, scaled to the web fonts' widths and heights) keep line breaks the same while the fonts load.
  Measured layout shift on the home, article and category pages: 0–0.001.
- Devanagari text falls back to Noto Sans or Noto Serif Devanagari, then to the system fonts.

**Elsewhere.**
- Error pages use the site fonts.
- The sitemap pages use Montserrat.
- The admin keeps Inter, because the CMS branding is separate from the website.
- Web stories keep Inter: their text boxes are positioned and sized in the story editor, so changing the font would
  reflow existing stories.
- Icons are inline SVG and are not affected.

