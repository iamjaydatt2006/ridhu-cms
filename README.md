# Ridhu CMS

Ridhu CMS is a news and content management system written in plain PHP 8 and MySQL, with no framework and no build step. It runs a full editorial website (home page, sections, articles, web stories, search, feeds) and a newsroom admin panel with roles, a review workflow, media library, ads, comments, contact messages and browser push notifications. A JSON API serves the same content to mobile apps.

Ridhu CMS carries no website brand of its own. A fresh install is a neutral, empty site: its name, logo, colours, contact details and social links are set in *Admin → Settings* (defaults in [`config/brand.php`](config/brand.php)), and the CMS's own product name is separate (`config('cms.name')`). An optional demo site, the sample news portal "Blue Tick News", can be installed for evaluation; it lives entirely in `database/demo/` and `assets/demo/`. See [docs/BRANDING.md](docs/BRANDING.md).

![Home page of the demo site](docs/screenshots/home.jpg)

*Screenshot: the optional demo content.*

## Contents

- [Features](#features)
- [Technology stack](#technology-stack)
- [Screenshots](#screenshots)
- [Project structure](#project-structure)
- [Installation](#installation)
- [Configuration](#configuration)
- [Development](#development)
- [Deployment](#deployment)
- [Security](#security)
- [Contributing](#contributing)
- [License](#license)

## Features

**Public website**

- Editorial home page: lead story, headline rows, "Just In" timeline, category blocks, numbered "Most Read" and a web stories rail
- Category pages with sub-categories, tag pages, author pages and full-text search, with numbered pagination and a *Load more* button (the pager stays in the HTML for crawlers and no-JS readers)
- Article pages with a header (categories, headline, summary, author avatar, published/updated time, reading time, share), reading progress bar, table of contents, related and latest stories, previous/next story, likes and moderated reader comments
- Web Stories: a full-screen, swipeable photo story player and an index page
- About, Contact (with a spam honeypot and rate limit), Advertise and legal pages, all editable in the admin
- Breaking-news ticker and trending-topics bar
- Ad placements (header, homepage, article top and middle, sidebar, footer) with rotating multi-image ads, start/end dates and admin-only ad code
- SEO engine ([docs/SEO.md](docs/SEO.md)): one service generates titles, descriptions, robots, canonicals, Open Graph, X cards and a connected JSON-LD graph (NewsArticle, Person, Organization, WebSite, WebPage, BreadcrumbList, ImageObject, VideoObject); editorial `dateModified`; permanent timestamped URLs with 301s; IndexNow pings
- Sitemaps and feeds ([docs/SITEMAPS.md](docs/SITEMAPS.md)): a sitemap index with article (auto-split), page, category, tag, author, web story, image, video and Google News sitemaps, styled with `/sitemap.xsl` plus an HTML view at `/sitemap/`; RSS 2.0, Atom and JSON Feed for the site and every category, author and tag; all rebuilt from the database when content changes, cached, validated against the official schemas
- Web push notifications (VAPID, implemented in PHP with no third-party service), PWA manifest and service worker
- Responsive editorial layout, one stylesheet ([`assets/css/site.css`](assets/css/site.css)) built on design tokens; no shadows or gradients

**Admin panel** (`/admin/`)

- Dashboard: story, view, comment and message stats, a 14-day publishing chart, top categories, most read and a "needs attention" list
- Articles: an editor in sections (basic info, content, featured image, SEO and social, advanced, publication, category and tags, author); title and summary counters; slug validation with a URL preview; CKEditor 5 with headings, lists, links, images, tables, code blocks, alignment, find and replace and word/character/reading-time counts; an **HTML source mode** (CodeMirror: syntax highlighting, line numbers, formatting, find and replace, full screen) that warns before the visual editor would drop markup
- Bulk actions ([docs/BULK.md](docs/BULK.md)): select rows, pages or every matching record in the admin lists; status, category, author, tag, feature, comment and delete actions run as server-side batch jobs with a per-record report and retry
- Backup & Restore ([docs/BACKUPS.md](docs/BACKUPS.md)): verified full backups (database, media, configuration) with optional AES-256, import with full integrity and safety checks, staged restore with a recovery snapshot and automatic rollback, schedules and retention
- Editorial workflow ([docs/EDITORIAL.md](docs/EDITORIAL.md)): draft, pending review, approved, scheduled, published, archived and rejected (with a reason); permission-checked actions, history, unsaved-change preview and scheduled publishing
- Appearance ([docs/APPEARANCE.md](docs/APPEARANCE.md)): branding, header layout, menus (drop-downs, internal, external and category links), homepage sections (order, visibility, story count, automatic or hand-picked), footer columns and newsletter, typography, layout and theme colours, edited as a draft with a live preview, publish, reset and undo
- Categories (nested), tags (rename and merge), web story editor, static pages
- Comments moderation, a contact-message inbox, and push notifications: composer with previews, templates, scheduling, audience targeting, subscriber management, history and click analytics, automatic article notifications with approval (see [docs/PUSH.md](docs/PUSH.md))
- Media library with drag-and-drop upload; ad management
- Users and reporters, plus a per-role permissions matrix (admin, editor, reporter, author)
- SEO Management: dashboard, sitemap files and regeneration, a robots.txt editor with validation, history and rollback, feed and Google News settings, canonical and indexing checks, validation reports and Search Console guidance
- Site settings: branding colours and logos, contact details, social links, analytics IDs, YouTube / Live TV
- Collapsible sidebar groups, an icon-only rail mode, compact tables and a fixed-width option, saved per browser
- Self-hosted Font Awesome 6 icons; works on screens from 320px up

**REST API** (`/api/v1/`): read endpoints for config, categories, home, articles, search, tags, web stories, videos, pages and ads, plus rate-limited write endpoints for views, likes, comments, contact and push subscriptions. See [API.md](API.md).

**Installer**: [`install.php`](install.php) checks requirements, tests the database connection, imports the schema and sample content, writes `config/config.php` and creates the admin account.

## Technology stack

| Layer | Used |
|---|---|
| Language | PHP 8.1+ (`declare(strict_types=1)`, PSR-4 style autoloader for `App\` → `src/`) |
| Database | MySQL 5.7+ / MariaDB 10.4+ via PDO (native prepared statements, utf8mb4) |
| Web server | Apache with `mod_rewrite` (`.htaccess` included) or Nginx; PHP's built-in server for development |
| Front end | Plain HTML, CSS and JavaScript, with no framework and no bundler |
| Editor | CKEditor 5 (vendored in `assets/vendor/ckeditor5`) |
| Icons | Font Awesome Free 6.7.2, the one icon set for the whole CMS. Admin: self-hosted webfont in `assets/vendor/fontawesome`. Public site: the same glyphs inlined as SVG by `icon()` in `includes/helpers.php` (no font download) |
| Fonts | Website: Montserrat (interface) and Faustina (headlines and article text), Google Fonts, configurable in Appearance; admin: Inter. Web stories keep Inter (designed text frames) |
| PHP extensions | `pdo_mysql`, `mbstring`, `openssl` (web push encryption and signing), `curl` (web push delivery), `dom`/`libxml` (HTML sanitiser) |

There is no Composer or npm dependency to install.

## Screenshots

| Admin dashboard | Push notifications |
|---|---|
| ![Admin dashboard](docs/screenshots/admin-dashboard.jpg) | ![Push notifications](docs/screenshots/admin-push.jpg) |

| Article on a phone |
|---|
| <img src="docs/screenshots/article-mobile.jpg" alt="Article page on a phone" width="300"> |

## Project structure

```
├── index.php, article.php, category.php, …   Public page controllers (one file per page type)
├── router.php                                 Clean URLs for PHP's built-in dev server (Apache uses .htaccess)
├── install.php                                Web installer
├── api/index.php                              REST API v1 (see API.md)
├── src/                                       Domain classes: Articles, Auth, Permissions, WebPush, Html (sanitiser), …
│   └── Upgrade.php                            Idempotent schema upgrades, run on every request
├── includes/
│   ├── bootstrap.php                          Config, autoloader, DB, session, security headers
│   ├── helpers.php                            Escaping, URLs, SEO, icons, pager, ads, share buttons
│   └── partials/                              Header, footer, cards, comments, home sections
├── database/
│   ├── install.sql                            Schema + neutral starter data (used by install.php)
│   ├── demo/                                  Optional demo site: demo.sql, identity.php
│   ├── seed/                                  Demo stories and pages (JSON), loaded only for demo installs
│   └── admin/                                 Admin panel source; deploy it to /admin/
├── config/
│   ├── brand.php                              Neutral default website identity (Admin → Settings overrides it)
│   └── config.sample.php                      Template for config/config.php (not committed)
├── assets/
│   ├── css/site.css                           Public design system
│   ├── js/main.js, js/push.js                 Public interactions, push opt-in
│   ├── img/                                   Logos, favicons, Open Graph image
│   ├── uploads/                               Uploaded media (sample ad banners included)
│   └── vendor/                                CKEditor 5, Font Awesome
├── storage/cache/                             File cache (must be writable)
└── docs/screenshots/                          README images
```

The admin panel code lives in `database/admin/` and expects to be served from `/admin/` (it includes `../includes/bootstrap.php`). Copy or symlink it there; see [Deployment](#deployment).

## Installation

**Requirements:** PHP 8.1 or newer with the extensions listed above, MySQL 5.7+ or MariaDB 10.4+, and Apache with `mod_rewrite` or Nginx.

```bash
git clone https://github.com/iamjaydatt2006/ridhu-cms.git
cd ridhu-cms
ln -s database/admin admin          # the admin panel is served from /admin/
```

### Option A: web installer

1. Create an empty MySQL database and user.
2. Point the web server at the project folder and open `https://your-site/install.php`.
3. Enter the database details, site URL and an admin username and password.
4. Delete `install.php` and `database/install.sql` from the server afterwards (the installer reminds you).

The sample data's other user accounts are imported **locked** (their password hash is the placeholder `!disabled`). Set their passwords in *Admin → People*, or delete them.

### Option B: manual

```bash
mysql -u root -p -e "CREATE DATABASE ridhu CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
mysql -u root -p ridhu < database/install.sql
cp config/config.sample.php config/config.php    # then edit it (see below)
```

Then set the admin password with PHP's `password_hash()`:

```bash
php -r 'echo password_hash("choose-a-strong-password", PASSWORD_BCRYPT), "\n";'
mysql -u root -p ridhu -e "UPDATE users SET password_hash='<paste hash>' WHERE username='admin'"
```

[INSTALL.md](INSTALL.md) covers Nginx and other details.

## Configuration

Ridhu CMS does not read environment variables or a `.env` file. Server-specific settings live in **`config/config.php`**, a PHP array copied from [`config/config.sample.php`](config/config.sample.php). It is listed in `.gitignore`; never commit it.

| Key | Meaning |
|---|---|
| `db.host`, `db.port` | Database server (`127.0.0.1`, `3306`) |
| `db.name`, `db.user`, `db.pass` | Database name and credentials |
| `db.charset` | Keep `utf8mb4` |
| `app.name` | Fallback site name |
| `app.debug` | `true` only for local development. It is ignored on non-local hosts anyway |
| `app.base_url` | Absolute site URL without a trailing slash; `''` auto-detects |
| `app.timezone` | PHP and MySQL session time zone, e.g. `Asia/Kolkata` |
| `app.locale` | Open Graph locale, e.g. `en` |
| `cms.name` | Product name shown in the admin, on the login page and in the installer (default `Ridhu CMS`) |

For local testing you can add `config/config.local.php` (also git-ignored). If it exists, it is loaded instead of `config.php`.

**Website identity** (name, domain, tagline, editor, contact details, brand colours, logos, social links, publisher type) is set in *Admin → Settings* and *Admin → SEO*. [`config/brand.php`](config/brand.php) only holds the neutral defaults for a new site; with no logo, the site name is shown as a text wordmark. Details: [docs/BRANDING.md](docs/BRANDING.md).

**Runtime settings** stored in the database and edited in the admin include analytics IDs, site verification codes, the YouTube API key and channel, push mode, trending tags and the IndexNow key. VAPID keys for web push are generated automatically on first use.

## Development

```bash
php -S 127.0.0.1:8099 router.php
```

Open http://127.0.0.1:8099 for the site and http://127.0.0.1:8099/admin/ for the admin panel. `router.php` reproduces the `.htaccess` clean URLs and blocks access to `src/`, `config/`, `database/` and dump files.

Schema changes go in `src/Upgrade.php`, which runs idempotent migrations at bootstrap, so existing sites upgrade without manual SQL.

Checks that CI runs and you can run locally:

```bash
git ls-files -z '*.php' | xargs -0 -n1 php -l > /dev/null && echo "PHP OK"
git ls-files '*.js' ':!assets/vendor/**' | xargs -n1 node --check && echo "JS OK"
php tools/seo-validate.php http://127.0.0.1:8099 --host=example.com   # SEO output (see docs/SEO.md)
php tools/brand-check.php http://127.0.0.1:8099 USER PASS   # a clean install shows no demo branding
php tools/image-test.php                                       # image engines, fallbacks, watermark
php tools/sanitizer-test.php                                                 # XSS payloads + allowed HTML
php tools/sitemap-validate.php                                               # sitemaps (XSD) and feeds
```

Other tools: `php tools/cron.php` publishes scheduled stories (run it every minute from cron for exact times; page requests also do it, at most once a minute), and `php tools/resanitize.php [--apply]` re-cleans stored HTML after the allow-list changes (dry run by default, JSON backup before writing).

PHP dependencies (HTML Purifier) are committed in `lib/vendor/` so shared hosts need no Composer. To update them: `composer update --no-dev`.

## Deployment

**cPanel Git Version Control:** the repository includes `.cpanel.yml`; see [DEPLOYMENT.md](DEPLOYMENT.md) for cloning, the first release, updates, backups and rollback. Deployments copy only changed files and never touch configuration, uploads or storage.

Manual upload:

1. Upload the project to the web root, **without** `config/config.php` from your machine.
2. Make the admin available at `/admin/`: upload `database/admin/` to `admin/` in the web root, or create a symlink there.
3. Create `config/config.php` on the server with production credentials, and `app.debug => false`.
4. Make `storage/cache/` and `assets/uploads/` writable by the web server.
5. Apache: the bundled `.htaccess` provides clean URLs, the canonical-host redirect, security headers and blocks for `src/`, `includes/`, `database/`, `config/`, `storage/`, `lib/` and `tools/`. For Nginx, use the rules in [INSTALL.md](INSTALL.md).
6. Serve the site over HTTPS. Web push and secure session cookies require it, and HSTS is sent automatically on HTTPS.
7. Run `https://your-domain/install.php` (see [INSTALL.md](INSTALL.md)), then delete `install.php`. Keep `database/install.sql`: web access to it is blocked and Backup & Restore uses it.

## Security

- **SQL:** all database access goes through PDO prepared statements with native binding.
- **Passwords:** bcrypt (`password_hash`), rehashed automatically when the cost changes.
- **Logins:** brute-force throttling via the `login_attempts` table.
- **Sessions:** HTTP-only, `SameSite=Lax`, `Secure` on HTTPS, regenerated on login.
- **CSRF:** a token on every state-changing form and AJAX request.
- **Editor HTML:** sanitised with [HTML Purifier](http://htmlpurifier.org/) by `App\Html` before it is stored and again when it is displayed (allow-listed elements, attributes, URL schemes and CSS properties; trusted embed providers are rebuilt separately). `tools/sanitizer-test.php` runs a set of XSS payloads in CI.
- **Security headers:** Content-Security-Policy, X-Frame-Options, Referrer-Policy, Permissions-Policy and X-Content-Type-Options from `includes/bootstrap.php`.
- **Errors:** debug output is never shown on non-local hosts, and errors are logged instead.
- **Spam:** honeypot fields and rate limits on contact, comment and API write endpoints.

Keep `config/config.php`, database dumps and `storage/` out of version control and out of the public web root's reach (the bundled rules deny them). To report a vulnerability, see [SECURITY.md](SECURITY.md).

## Contributing

Bug reports and pull requests are welcome. Please read [CONTRIBUTING.md](CONTRIBUTING.md) first. Changes are tracked in [CHANGELOG.md](CHANGELOG.md).

## License

No open-source license has been chosen yet, so all rights are reserved by the author. You may read the code on GitHub, but copying, modifying or redistributing it requires the owner's permission. A license file will be added if that changes.
