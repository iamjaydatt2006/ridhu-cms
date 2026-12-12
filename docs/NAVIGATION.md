# Navigation (Admin → Navigation)

Every menu on the website comes from the database. Templates contain no links of their own. They ask for a
**location** (`App\Nav::location()`) and render it with `App\NavView`. Adding, removing, reordering or redesigning
a menu never needs a code change.

## Concepts

| | |
|---|---|
| **Menu** | A named list of items: any number of items, nested to any depth. It can be enabled or disabled, renamed, duplicated and deleted. *Items in the desktop bar* (0 = as many as fit) sends the rest into **More**. |
| **Item** | A link to a **category**, a **CMS page**, an **article**, an **address on this site** (`/…`), an **external link** (`https://`, `mailto:`, `tel:`) or an **action** (*open the menu drawer*, *open search*). Options: label, new tab, Font Awesome icon, description, CSS classes, which screens it appears on (all, tablets and desktops, desktops only, phones and tablets, phones only), and shown or hidden. |
| **Location** | A place on the site that shows one menu. Each location can show one menu on all devices, or a different one on desktop (≥ 1025 px), tablet (769–1024 px) and phone (≤ 768 px). |

Category, page and article items store the **id** of their target, not a URL. Their address and name (when the label
is left blank) follow renames and new slugs. While the target is unavailable (category inactive or deleted, page or
article not published), the item and its sub-items are not shown. The editor marks the item *Not shown* and says why.

### Built-in locations

| Location | Where | Default menu (from the navigation readers had before) |
|---|---|---|
| Primary header | the bar under the masthead (a scrolling strip on phones) | Main menu: Home + the menu categories and their sub-categories (or the existing header items) |
| Secondary navigation | the row under the main menu, labelled with the menu's name | Trending (the former *Settings → Trending hashtags*) |
| Breaking news navigation | a row under the breaking news ticker | nothing |
| Utility navigation / Utility: account | the bar above the masthead / its right end | Web Stories, RSS / Sign In |
| Menu drawer | the side menu (☰), with expandable sub-menus | Home, Search, archives, categories, Web Stories |
| Phone bottom bar | fixed at the bottom on phones (icon + short label) | Home, About, Stories, Contact, Menu (opens the drawer) |
| Footer categories / Footer navigation / Footer legal | the footer columns and the bottom bar | the existing footer links |
| Footer contact & support | links in the contact column, above the contact details | Contact Us, Advertise, RSS Feed (added by the newsroom migration below) |

### Newsroom structure (migration `202612020001_newsroom_ia`)

On a site whose menus are still the defaults, this migration groups the navigation into the newsroom's sections. It
changes navigation data only: categories are not re-parented, so every category archive keeps its address and its
stories.

| Where | After the migration |
|---|---|
| Main menu | Home, India (Politics, Law & Justice), Cities (Chhatrapati Sambhajinagar, Bareilly, Mumbai, Other cities), World, Business, Technology, Sports, Entertainment, Education & Career (Jobs), Auto. *Items in the desktop bar* = 9: Home and eight sections, the rest under **More**. |
| Menu drawer | the main menu (one list of sections everywhere), then the location **Explore** (end of the drawer) with Search and the archives |
| Footer | **Editorial & Newsroom** (About Us, Editorial Policy, Corrections Policy, Editorial Team, Our Authors, Web Stories), **Important Categories** (the main sections and the archives), **Legal & Policies** (a footer-column location with the legal links, which no longer repeat in the bottom bar), **Contact & Support** (the contact column with the *Footer contact & support* links) |

Each step runs only while its menu is unchanged since the navigation migration. The category steps also need the
sections to cover every category that the menu shows. A site with other categories keeps its automatic list. Only
existing, active categories are used. A drop-down entry needs at least one published story, so empty categories
(One UI, Samsung, Android, General) are left out.

Because the main menu now lists its sections one by one, a new category does not appear in the bar by itself. Add it
in Admin → Navigation, or add the item *All menu categories* to bring back the automatic list.

The migration also creates the pages **Editorial Policy**, **Corrections Policy** and **Editorial Team** as
*drafts* (Admin → Pages, at `/page/{slug}`). Their footer links appear once an editor has reviewed and published
them. The texts describe only what this CMS does (review and publishing rights, bylines, dates, the corrections log).
The Editorial Team page contains `{{newsroom_team}}`, which lists the Editor-in-Chief (Site Settings) and the public
authors with published stories. Once published, the pages are also given in the Organization structured data
(`publishingPrinciples`, `correctionsPolicy`, `masthead`).

Rollback: `php tools/newsroom-ia-rollback.php` (dry run), then `--yes`. It saves the current menus to
`storage/newsroom-ia-rollback-*.json` and restores the menus, assignments and footer titles that the migration
changed, with the same item ids, from the setting `nav_ia_snapshot`. The pages are kept.

### Your own locations

Choose **Add a location** and pick where it appears. The options are a row under the main menu, a row above the
footer, an extra footer column, or the end of the menu drawer. A location can also be *not shown yet*. Your own
locations can be renamed, moved and deleted. The built-in ones cannot be deleted; assign *Nothing* to show nothing there.

## The editor

- **Menus** (left): select, create. **Locations** (left): choose the menu per location, optionally per device.
  Location changes are live at once.
- **Menu items**: add categories (optionally with their sub-categories as drop-downs), pages, articles (search)
  or custom links. The same target is never added twice at the same level.
- **Reorder and nest**: drag the handle (mouse, pen or touch). Drop on the upper or lower part of an item to place
  the dragged item before or after it, or on its middle to put it inside. Items never go into their own sub-items.
  Keyboard: arrow keys move between items, Right / Left open and close, **Alt + arrows** move the item (Alt + Right =
  into the item above, Alt + Left = out of its parent), **F2** renames, **Enter** opens the settings, **Delete**
  removes. Double-click a label to rename it.
- **Item settings** open under the selected item.
- **Live preview**: desktop bar with drop-downs, or the phone drawer, including unsaved changes.
- **Save menu** writes the working copy in one step; **Cancel changes** goes back to the saved menu. Leaving the
  page with unsaved changes asks first. When the menu was saved elsewhere in the meantime (another tab or person),
  the save is refused and nothing is overwritten.

Rights: the *Menus* permission (`menus`, Admin → Permissions). It was called `appearance` before 1.10.0; the migration `202612120001_menus_permission` renames it in the saved role permissions.

## Data

| Table | |
|---|---|
| `nav_menus` | id, slug, name, description, is_active, max_visible, rev (save conflicts), legacy_key (the v1 menu key) |
| `nav_locations` | id, slug, name, description, placement (`builtin` for the theme's own), is_system, position |
| `nav_assignments` | location_id + device (`all`, `desktop`, `tablet`, `mobile`) → menu_id |
| `nav_items` | (existing table, extended) menu_id, parent_id (any depth), position, type, label, url, category_id, page_id, article_id, icon, description, css_class, visibility, is_active, new_tab |

Foreign keys: items and assignments cascade with their menu; a deleted category, page or article leaves the item
without a target (`SET NULL`); a deleted parent removes its sub-items.

Migration `202612010001_navigation_menus` is additive. It creates three tables and adds columns; nothing is dropped.
On the first run it writes the navigation readers saw into menus, including the old built-in fallbacks (categories in
the header and footer, the default company and legal links, the drawer, the bottom bar, the utility links and the
trending topics). Existing menu rows keep their ids. Every address stays the same.

**Rollback**: the migration saves the old menu rows and the trending topics in the setting `nav_v1_snapshot`.
`php tools/nav-rollback.php --yes` exports the current menus to `storage/nav-rollback-*.json`, restores the old rows
with their ids, and empties the three new tables (the tables stay). Deploy the previous code version with it.

## Rendering and security

- `App\Nav::build()` reads the whole navigation with one query per table. The result is cached (`nav_v2`, 5 minutes)
  and cleared on every change to menus, locations, categories, pages and stories (`Nav::flush()`,
  `Cache::forgetHome()`). If the cache or the database fails, the site shows no menu instead of an error.
- `App\NavView` keeps the markup the theme's CSS and JavaScript use: `#tpMenu.tp-menu > li.mi`, `.drop.sub`
  (nested `.drop-item`), `.tp-more`, `.drawer-nav` (`.dn-toggle` / `.drawer-sub`), `.ft-links`, `.bottom-nav-list`.
  The current page gets `aria-current="page"`. In the main bar the current section (a category page, or a story in it)
  is marked as before. A location with menus per device prints each once, wrapped in `.nav-dev--desktop` etc. Item
  visibility uses `.nv-*` classes.
- Everything is validated on the server (`Nav::saveTree`). Link types are whitelisted. Internal paths must start with
  one `/` (no scheme, `//host`, spaces, quotes or angle brackets). External links accept `http(s)`, `mailto:` and
  `tel:` only, never `javascript:` or `data:`. Category, page and article ids must exist. Icons must be Font Awesome
  names (solid or `regular:`). CSS classes are limited to letters, digits, `-` and `_`, and the classes the site uses
  itself (`mi`, `drop`, `active` …) are refused. Labels and descriptions are plain text. The same target is refused
  twice at the same level, and loops are impossible.
- Output is escaped. Links that open a new tab get `rel="noopener"` (external ones also `noreferrer`) and an
  "opens in a new tab" note for screen readers.
- The JSON endpoint (`admin/navigation-api.php`) needs the menu right and the admin CSRF token for every change.
- Font Awesome is loaded on the public site only when a shown item uses an icon that the site's own SVG icon set
  does not have.

## Limits

- Practical safety limits against malformed requests: 2,000 items per menu, 40 levels.
- On phones the main bar is a scrolling strip without drop-downs (as before). Sub-items are reached through the
  drawer, which shows every level.
- Rows of links (utility bar, trending, legal links, your own rows) list sub-items after their parent, without
  drop-downs.
