# Changelog

This project follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased]

### Changed

- **All sections** (dashboard): rebuilt as a responsive grid of bordered groups. Fixed group headings that overlapped the item grids (a leftover negative margin), and grid lines that ran into empty columns. All items are 44px rows with aligned icons.
- **One icon family everywhere:** Font Awesome 6. The admin uses the self-hosted webfont. The public site's `icon()` and the share, follow and team icons now render Font Awesome glyphs as inline SVG, so visitors don't download an icon font.
- **Glyphs replaced** with Font Awesome icons: ▲ ▼ ★ × ✕ ✓ ▶ ← → ↗ in buttons, sorting, permissions, user status and help links.
- **Buttons:** primary admin actions now carry icons (save, upload, media, delete, search, approve, spam, sign in, and others).

## [1.0.0] - 2026-11-18

First public release of Ridhu CMS.

### Public site

- New editorial layout: utility bar, centred masthead, sticky section navigation, trending bar, three-column home page, and list-style category, search and tag pages.
- New design system in `assets/css/site.css`: tokens for colour, type, spacing and sizes; styles for every common HTML element; forms with visible labels and validation states; one outline icon set (`icon()`); a shared pager.
- Accessibility: one `<h1>` per page, labelled form fields, focus management in the mobile menu, and reduced-motion support.

### Admin panel

- New layout: a sidebar built from one navigation definition with Font Awesome icons, collapsible groups and an icon-only rail mode; a slide-in drawer on phones; breadcrumbs; an account menu with display preferences.
- Messages page rebuilt as a two-panel inbox (fixes overlapping rows) and Push Notifications page reorganised, with a live preview.
- One stylesheet (`database/admin/admin.css`) with design tokens, used by every admin page. Inline spacing and colours were moved onto the scale.

### Repository

- `README`, contributing and security guides, issue and pull request templates, and a CI workflow (PHP lint on 8.1–8.3, JS syntax, repository hygiene).
- `database/install.sql` no longer contains password hashes. Seeded accounts other than the installer's admin are locked until a password is set.
