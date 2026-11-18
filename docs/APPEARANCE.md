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
| Typography | body and headline fonts, text size, headline weight, article text size |
| Layout | page width, right-column width |
| Theme colours | brand, button, icon, headline, body text, page background, lines |

Colours are plain hex values. A dark menu bar, header or footer switches its text to light colours automatically. There are no shadow, gradient or rounded-corner options, by design.

## Where it is stored

Options are ordinary settings (`ap_*` keys plus existing ones such as `site_name` and `brand_color`), read through `App\Appearance::get()`. CSS custom properties come from `Appearance::css()` in the page head. Menus are rows in `nav_items` (`App\Nav`).
