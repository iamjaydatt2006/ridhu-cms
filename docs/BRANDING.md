# Website identity, CMS branding and demo content

Ridhu CMS has no brand of its own built into the code. Three things are kept apart:

| What | Where it comes from | Who changes it |
|---|---|---|
| **The website** (name, tagline, description, logo, light logo, favicon, share image, colours, contact details, social links, publisher type, language) | *Admin → Settings* and *Admin → SEO*; defaults in `config/brand.php` (neutral) | the site's administrator, no code |
| **The CMS product** (“Ridhu CMS” in the admin sidebar, page titles, admin footer, login page) | *Admin → Settings → Branding & Credits → CMS Name*, else `config('cms.name')` in `config/config.php` (white-label), else “Ridhu CMS” | the site's administrator, or whoever deploys the CMS |
| **The footer credit** (“Developed by Jaydatt Khodave · Ridhu CMS” in the bottom bar) | *Admin → Settings → Branding & Credits*: Developed By Text, Developer Name, CMS Name (plain text, at most 80 characters each; empty = the default). Shown or hidden in *Appearance → Footer* | the site's administrator |
| **The demo site** “Blue Tick News” (stories, categories, ads, users, branding) | `database/demo/` and `assets/demo/` only | loaded only when *Install demo content* is ticked |

## How values resolve

`setting($key)` returns, in order: the value saved in *Admin → Settings* → the default identity → the caller's fallback.
The default identity is `config/brand.php`, overlaid by `database/demo/identity.php` **unless the install profile is
`clean`** (`App\Settings::brandAll()`):

- `install_profile = clean`: written by `database/install.sql`. A fresh install. The demo identity is never read, and the
  demo-history steps in `App\Upgrade` (rebrands, seeded stories, house ads, menus, colours) never run.
- `install_profile = demo`: written by `database/demo/demo.sql`.
- no profile: installations made before profiles existed. They are treated like demo installs, so they keep looking
  exactly as before; anything saved in Settings still wins.

The defaults of the credit are `App\Cms::CREDIT_DEFAULTS`; `credits()` returns the three values in effect. The package name (`ridhu-cms`) and the repository never change with them.

Helpers: `site_name()`, `site_domain()` (the configured domain, else the host of `app.base_url`), `site_logo()` / `site_logo_html()`
(empty when no logo is set: the site name is shown as a text wordmark), `cms_name()`, `brand_asset()` for icons.
`App\SeoConfig::orgType()` gives the publisher type for structured data (`Organization` by default,
`NewsMediaOrganization` for a news publisher); news wording in titles (“Latest News”) follows it.

## What a fresh install contains

`install.sql`: the schema, one administrator (no usable password until the installer or you set one), one category
“General”, seven starter pages (About, Privacy, Terms, Cookies, Disclaimer, Advertise, Contact) clearly marked as
templates and using `{{site_name}}` / `{{contact_email}}` placeholders, and four settings. Neutral icons and a neutral share
image are in `assets/img/`. CI installs through `install.php` on an empty database and runs `tools/brand-check.php`, which
crawls the public site, feeds, sitemaps, manifest, API, error pages and every admin page for any trace of the demo.

## Watermark

*Admin → Assets → Media Settings → Watermark* (off by default): the site's own logo (normal or light) and/or a text, a
position, opacity, size and a minimum image width. It is drawn on the optimised copy and the responsive sizes by whichever
image engine renders them (Imagick, GD, ffmpeg); the original upload is never changed, so switching it off and
re-optimising removes it. Text needs a text renderer and a font on the server (Media Settings shows whether it can be
drawn). Web story videos can be watermarked too; that re-encodes them with ffmpeg and falls back to the plain video if it
fails. Images edited in the image editor are saved without a watermark.

## Remaining references to the demo brand (intentional)

| Place | Why it stays |
|---|---|
| `database/demo/demo.sql`, `database/demo/identity.php`, `assets/demo/*`, `assets/uploads/ads/*` | the demo site itself |
| `database/seed/*.json` | demo stories and pages; read only by demo-history upgrade steps |
| `src/Upgrade.php` (steps gated by `demoSite()`, e.g. `rebrand_blueticknews_2026_11`) | history of the demo database; never runs on a clean install, keeps old demo installs upgradable |
| `install.php`, `INSTALL.md`, `README.md`, this file | describe what the demo option installs |
| `.github/workflows/ci.yml` (`--host=blueticknews.com`) | the SEO job runs against the demo data, whose domain that is |
| `tools/brand-check.php` | the words it searches for |
| `docs/screenshots/home.jpg` | screenshot of the demo site, labelled as such |

## Branding colours

*Admin → Settings → Branding* has five independent colours (`App\Theme`). Each colour is written as its own CSS variable,
and `assets/css/site.css` §19 maps each variable to its elements.

| Setting | Variable | Used for |
|---|---|---|
| Primary brand colour | `--color-primary` (also `--brand`) | links, tags, category labels, active states, highlights |
| Button colour | `--color-button` | every button: primary, submit, search, subscribe, load more, outline buttons, back to top |
| Icon colour | `--color-icon` | social, share, contact and small meta icons |
| Footer colour | `--color-footer` | footer background |
| Heading text colour | `--color-heading` (also `--heading`) | headings and news titles |

- **Independent colours:** no colour is taken from another one. Button and Icon can be set to follow the primary brand
  colour, but only when *Same as primary brand colour* is ticked; this is stored as the value `primary`.
- **Default value:** an empty field uses the default from the site identity (`config/brand.php`, or the demo identity).
- **Derived shades:** the hover and active shades of buttons come from the button colour only. The text colour on
  buttons is picked for contrast. Outline buttons use the button colour, darkened if needed to reach 4.5:1 on white.
- **Footer text:** the footer text and line colours are chosen to stay readable on the footer background. The logo for
  dark backgrounds is shown when that background is dark.
- **Appearance override:** a *Footer background* set in *Admin → Appearance* takes precedence over the Footer colour.
- **Editing:** the picker and the HEX field stay in sync, and a preview updates as you edit. Each colour has *Reset to
  default*, and *Reset all colours to default* clears all five.
- **Caches:** saving clears the page cache, so every page shows the new colours at once.

## Website icon (favicons and app icons)

*Admin → Settings → Branding → Website icon* takes one square image, 512×512 recommended (PNG, WebP or JPEG). Before
anything is generated, the server checks the real file contents: the format matches the MIME type, the image is not
animated, it is between 192 and 4096 pixels, and transparency is detected. A non-square or smaller image is accepted
with a warning. The page shows a preview and the checks first. *Generate icons* then builds the set (`App\SiteIcon`):

| File | Size |
|---|---|
| `favicon.ico` | 16, 32 and 48 px (PNG-compressed entries) |
| `favicon-16x16.png`, `favicon-32x32.png`, `favicon-48x48.png` | 16, 32, 48 |
| `apple-touch-icon.png` | 180 (always opaque: white behind a transparent logo, as iOS would otherwise show black) |
| `android-chrome-192x192.png`, `android-chrome-512x512.png` | 192, 512 |
| `mstile-150x150.png` + `browserconfig.xml` | 150, Windows tile in the primary colour |
| `site.webmanifest` | the web app manifest (`/manifest.php` serves the same, always current) |

- **Options:** *Fit* is contain (the whole image) or cover (fills the square, trims the sides). *Background* is
  transparent, white or a colour. *Padding* is 0–20 %. The image is never distorted. With a background and at least
  10 % padding, the icon is also declared `maskable` for Android.
- **Engines:** decoding goes through `ImageEngine` (Imagick, GD or ffmpeg, whichever reads the format). Resizing and
  composing use Imagick with Lanczos when available, else GD with stepwise halving.
- **Safety:** every file is read back and checked before the set is used: dimensions, PNG type, and the ICO directory.
  A set is built in a temporary folder and moved into place, and only then is the previous set deleted, so a failed
  generation never touches the working icons. The same image with the same options does not create a duplicate set.
- **Cache busting:** each set lives in `assets/uploads/site-icon/<date>-<hash>/`. A new icon has new URLs, so browsers
  never keep the old one. `/favicon.ico` is served by `favicon.php`; see the rewrite rules in `.htaccess`, `router.php`
  and INSTALL.md (nginx).
- **Where it is used:**
  - the icon tags on the website, admin, sign-in page and web stories (`SiteIcon::tags()`);
  - `theme-color` and the tile colour, from the primary brand colour;
  - the manifest and the feed and API icons;
  - the admin sidebar, in place of the site name's initial.
- **Regenerate and remove:** *Regenerate* rebuilds the set from the stored source with new options. *Remove custom
  icon* returns to the bundled default icon, and the sidebar shows the first letter of the site name again.
- **Earlier uploads:** an icon uploaded with the earlier single *Favicon* field was converted to a set automatically.

No Safari pinned-tab SVG is generated: tracing a raster logo into a monochrome vector does not give a reliable result.
Current Safari versions use the favicon and the Apple touch icon instead.

Tests: `php tools/site-icon-test.php --yes` (also run in CI, where Imagick is installed).
