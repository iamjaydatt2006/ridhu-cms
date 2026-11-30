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
- [Requirements](#requirements)
- [Installation](#installation)
- [Configuration](#configuration)
- [Updates and database migrations](#updates-and-database-migrations)
- [Cron](#cron)
- [Backup and restoration](#backup-and-restoration)
- [Development](#development)
- [Deployment](#deployment)
- [Troubleshooting](#troubleshooting)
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
- Articles: an editor in sections (basic info, content, featured image, SEO and social, advanced, publication, category and tags, author); title and summary counters; slug validation with a URL preview; a visual editor (Jodit) with headings, inline styles, colour, font, size, line spacing, lists, indent, alignment, quotes, links, images from the Media Library with caption, credit, position and width, galleries (opened in a lightbox), video and embeds, tables, special characters, find and replace and word/character/reading-time counts; an **HTML source mode** (CodeMirror 6: syntax highlighting, matching tags, auto-closing, autocompletion, diagnostics, folding, multiple cursors, formatting, find and replace, full screen) that warns before the visual editor would drop markup ([docs/EDITOR.md](docs/EDITOR.md)); one typography system for story text, pages and live updates, shared by the editor ([docs/TYPOGRAPHY.md](docs/TYPOGRAPHY.md))
- Bulk actions ([docs/BULK.md](docs/BULK.md)): select rows, pages or every matching record in the admin lists; status, category, author, tag, feature, comment and delete actions run as server-side batch jobs with a per-record report and retry
- One-click CMS updates from GitHub Releases ([docs/UPDATES.md](docs/UPDATES.md)): update checks and notices, release notes, verified backup, checksum and signature checks, maintenance mode, versioned database migrations, post-update verification, automatic rollback and history
- Backup & Restore ([docs/BACKUPS.md](docs/BACKUPS.md)): verified full backups (database, media, configuration) with optional AES-256, import with full integrity and safety checks, staged restore with a recovery snapshot and automatic rollback, schedules and retention
- Editorial workflow ([docs/EDITORIAL.md](docs/EDITORIAL.md)): draft, pending review, approved, scheduled, published, archived and rejected (with a reason); permission-checked actions, history, unsaved-change preview and scheduled publishing
- Appearance ([docs/APPEARANCE.md](docs/APPEARANCE.md)): branding, header layout, menus (drop-downs, internal, external and category links), homepage sections (order, visibility, story count, automatic or hand-picked), footer columns and newsletter, typography, layout and theme colours, edited as a draft with a live preview, publish, reset and undo
- Categories (nested), tags (rename and merge), web story editor
- Pages ([docs/PAGES.md](docs/PAGES.md)): any number of pages at `/page/{slug}` plus the built-in About, Contact, Advertise and legal pages; draft, publish, schedule, preview, duplicate and delete; search, status tabs and pagination; excerpt, featured image, author, SEO and social fields; slug changes with automatic redirects; autosave with recovery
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
| Web server | Apache or LiteSpeed with `mod_rewrite` (`.htaccess` included); PHP's built-in server for development. Nginx needs hand-written rules (see Requirements) |
| Front end | Plain HTML, CSS and JavaScript, with no framework and no bundler |
| Editor | Jodit 4 (visual) and CodeMirror 6 (HTML source), MIT licensed, built from pinned npm packages by `tools/editor-build` into `assets/vendor/jodit` and `assets/vendor/codemirror6` (the built files are committed) |
| Icons | Font Awesome Free 6.7.2, the one icon set for the whole CMS. Admin: self-hosted webfont in `assets/vendor/fontawesome`. Public site: the same glyphs inlined as SVG by `icon()` in `includes/helpers.php` (no font download) |
| Fonts | Website: Montserrat (interface) and Faustina (headlines and article text), Google Fonts, configurable in Appearance; admin: Inter. Web stories keep Inter (designed text frames) |
| PHP extensions | See [Requirements](#requirements) |

There is no Composer or npm dependency to install: HTML Purifier, the only PHP library, is committed in `lib/vendor/`; the editor (Jodit, CodeMirror 6, js-beautify) and Font Awesome are in `assets/vendor/`. The Node packages under `tools/` are build and test tools only and are not part of a release.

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
│   └── vendor/                                Jodit, CodeMirror 6, js-beautify, Font Awesome
├── storage/cache/                             File cache (must be writable)
└── docs/screenshots/                          README images
```

The admin panel code lives in `database/admin/` and expects to be served from `/admin/` (it includes `../includes/bootstrap.php`). Copy or symlink it there; see [Deployment](#deployment).

## Requirements

What CI and the test environment actually run (the release is verified there):

| | Verified | Notes |
|---|---|---|
| PHP | 8.3 (all tests); 8.1, 8.2, 8.3 (syntax of every file) | 8.1 is the minimum (`never` return types, `array_is_list`); the installer refuses older versions |
| Database | MySQL 8.0 (CI), MySQL 8.4 (development) | MariaDB 10.4+ and MySQL 5.7 are expected to work (no MySQL-8-only SQL is used) but are not tested |
| Web server | Apache with `mod_rewrite` / `.htaccess` (cPanel, LiteSpeed), PHP built-in server (tests) | Nginx: the example in [INSTALL.md](INSTALL.md) is partial and untested; every rule of `.htaccess` has to be translated, including the deny rules |

PHP extensions:

| Required | Why |
|---|---|
| `pdo_mysql` | database |
| `mbstring` | text handling everywhere |
| `fileinfo` | upload type detection (the installer refuses to continue without it) |
| `gd` or `imagick` | image optimisation (one of them; Imagick is preferred, both are used when present) |
| `ctype`, `json` | always on in standard builds |

| Optional | Without it |
|---|---|
| `curl` | HTTP requests fall back to PHP streams (needs `allow_url_fopen`) |
| `zip` (`ZipArchive`) | Backup & Restore and media ZIP downloads are unavailable |
| `openssl` | Web Push (encryption and signing) and encrypted backups are unavailable; the installer warns |
| `dom` / `libxml` | sitemap validation and the SEO analyzer are limited |
| `exif` | photo orientation and camera data are not read |
| `imagick` with AVIF, or `gd` with AVIF | AVIF uploads and AVIF copies are skipped (WebP still works) |
| `proc_open` + `ffmpeg` | web story video processing and the ffmpeg image fallback |

Hosting: HTTPS (Web Push and secure cookies need it), a cron job every minute, `storage/` and `assets/uploads/` writable by PHP, `upload_max_filesize` / `post_max_size` at least as large as the upload limit you set in Media Settings (default 10 MB).

## Installation

### From a release (recommended for shared hosting)

Hostinger, cPanel and other shared hosting: no SSH, Composer or Node.js needed. Step-by-step guides:
[HOSTING_REQUIREMENTS.md](HOSTING_REQUIREMENTS.md), [HOSTINGER_INSTALLATION.md](HOSTINGER_INSTALLATION.md),
[HOSTINGER_CRON_SETUP.md](HOSTINGER_CRON_SETUP.md), [HOSTINGER_EMAIL_SETUP.md](HOSTINGER_EMAIL_SETUP.md) and
[HOSTINGER_MIGRATION.md](HOSTINGER_MIGRATION.md). After installing, Admin → Hosting & Server checks the server.

1. Download `ridhu-cms-vX.Y.Z.zip` from the [GitHub Releases](https://github.com/iamjaydatt2006/ridhu-cms/releases) page and check it against the `.sha256` file.
2. Create an empty MySQL database and a user with all privileges on it (cPanel → MySQL Databases).
3. Upload the ZIP to the web root (for example `public_html`) and extract it there. It contains the admin panel in `admin/`, the installer, `.htaccess` and empty `storage/` and `assets/uploads/` folders; no configuration.
4. Open `https://your-domain/install.php` and follow the steps: requirements, database, site details, administrator account. Leave *Install demo content* off for a real site (an empty site with your name); turn it on only to evaluate with sample content.
5. Delete `install.php` afterwards (the installer reminds you). **Keep `database/install.sql`**: web access to it is blocked, and Backup & Restore uses it.
6. Add the [cron job](#cron), and set SMTP in `config/config.php` if you want to reply to contact messages by email.

### From the repository

```bash
git clone https://github.com/iamjaydatt2006/ridhu-cms.git
cd ridhu-cms
bash tools/package.sh        # builds dist/ridhu-cms-….zip from the last commit, the same file a release has
```

or deploy with cPanel Git Version Control (`.cpanel.yml`, see [DEPLOYMENT.md](DEPLOYMENT.md)). The admin source is `database/admin/`; the package and the deployment copy it to `admin/`. For development a symlink is enough: `ln -s database/admin admin`.

### Manual database setup (no installer)

`database/install.sql` **drops and recreates every table**: use it only on a new, empty database.

```bash
mysql -u root -p -e "CREATE DATABASE ridhu CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
mysql -u root -p ridhu < database/install.sql
cp config/config.sample.php config/config.php    # then edit it (see below)
php -r 'echo password_hash("choose-a-strong-password", PASSWORD_BCRYPT), "\n";'
mysql -u root -p ridhu -e "UPDATE users SET password_hash='<paste hash>' WHERE username='admin'"
```

The remaining tables are created by the migrations on the first request. `install.php` stays closed once `config/config.php` exists; delete it anyway.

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

`app.trusted_proxies` (optional): a list of proxy IP addresses or CIDR ranges in front of the site, for example Cloudflare's published ranges. Only when a request comes from one of them are `CF-Connecting-IP` / `X-Forwarded-For` used as the visitor's address (login throttling, rate limits, comment and contact logs). Without it, the connecting address is used, so behind a proxy every visitor shares the proxy's address for those limits.

`mail` (optional): SMTP for replies to contact messages (`host`, `port`, `encryption` ssl/tls/none, `username`, `password`, `from_email`, `from_name`; example in `config.sample.php`). Without it PHP `mail()` is used, which cannot confirm delivery. The password stays in this file: it is not stored in the database, not shown in the admin and not included in backups.

For local testing you can add `config/config.local.php` (also git-ignored). If it exists, it is loaded instead of `config.php`. Never upload it.

**Website identity** (name, domain, tagline, editor, contact details, brand colours, logos, social links, publisher type) is set in *Admin → Settings* and *Admin → SEO*. [`config/brand.php`](config/brand.php) only holds the neutral defaults for a new site; with no logo, the site name is shown as a text wordmark. Details: [docs/BRANDING.md](docs/BRANDING.md).

**Runtime settings** stored in the database and edited in the admin include analytics IDs, site verification codes, the YouTube API key and channel, push mode, trending tags and the IndexNow key. VAPID keys for web push are generated automatically on first use.

## Updates and database migrations

There are no manual migration steps. `src/Upgrade.php` runs on the first request after new code arrives:

- every step is guarded by a flag in `settings`, adds tables, columns or indexes only (`IF NOT EXISTS`, column checks) and never drops user data;
- every step has its own error handling: a step that fails is logged (`[Upgrade] step … failed`) and retried on the next request without blocking the others;
- a MySQL named lock lets one request at a time run them; when a run completes without failures, later requests skip the checks entirely;
- the demo-content steps run only on demo installs (install profile "demo", or an old install that still carries the demo name); a site with its own name in Settings, or with no name saved, is never rebranded or re-seeded.
- after those steps, versioned migrations in `database/migrations/YYYYMMDDNNNN_name.php` run once each, in order, and are recorded in the `schema_migrations` table ([docs/UPDATES.md](docs/UPDATES.md#database-migrations)).

One-click updates: *Admin → System → Updates* checks the official GitHub Releases (every 6 hours from the cron job, or "Check again"), shows the release notes and installs a new version with a verified full backup first, SHA-256 (and signature) checks, maintenance mode, the new version's database migrations, a check of the installed site and automatic rollback on any failure. Details in [docs/UPDATES.md](docs/UPDATES.md).

To update by hand: take a backup (*Admin → System → Backup & Restore*), upload the new release over the old files (keep `config/`, `storage/` and `assets/uploads/`; do not upload `install.php` again on an installed site, or delete it afterwards) or pull with cPanel Git, then open any page. Check *Admin → System → Health* and the PHP error log for `[Upgrade]` lines.

To roll back: upload the previous release's files again and restore the backup taken before the update (*Backup & Restore → Restore*, which takes its own safety snapshot first). Migrations only add tables, columns, indexes and settings, so older code also runs on an upgraded database; the release notes list each migration and how to undo it by hand where that matters (1.2.0: `org_address_v1` only saves the Country setting).

## Cron

Run `tools/cron.php` every minute (hPanel → Advanced → Cron Jobs, cPanel → Cron Jobs). Admin → Hosting & Server shows
the exact command for your server, and a secret web cron address (`cron.php?token=…`) for hosts without command-line
cron. See [HOSTINGER_CRON_SETUP.md](HOSTINGER_CRON_SETUP.md).

```
* * * * * /usr/local/bin/php /home/ACCOUNT/public_html/tools/cron.php >/dev/null 2>&1
```

It publishes scheduled stories, sends queued and scheduled push notifications (with retries), rebuilds and validates sitemaps and feeds, runs media optimisation jobs and cleans the media Trash, runs due scheduled backups (and rolls back a crashed restore), and sends assignment deadline reminders. Without cron, page requests do part of this work at most once a minute, but scheduled notifications and backups then depend on traffic.

## Backup and restoration

*Admin → System → Backup & Restore* (administrators): full, database-only, files-only or custom backups, optional encryption, schedules, download, import, verified restore with an automatic recovery snapshot and rollback. From the command line: `php tools/backup.php`. Details, including moving a site to a new server, in [docs/BACKUPS.md](docs/BACKUPS.md).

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

**Release ZIP:** see [Installation](#installation). The package is built by `tools/package.sh` from a commit (never from a working folder) and refuses to include `config/config.php`, `config/config.local.php` or `config/install.lock`.

Checklist for production: `app.debug => false`, HTTPS, the cron job, writable `storage/` and `assets/uploads/`, `install.php` deleted after installing, `app.trusted_proxies` if a proxy or CDN is in front.

## Troubleshooting

| Symptom | Cause and fix |
|---|---|
| "500" or a blank page right after uploading | PHP older than 8.1 or a missing required extension: open `install.php` (requirements check) or the PHP error log |
| Clean URLs answer 404 | `.htaccess` was not uploaded (hidden file) or `mod_rewrite` / `AllowOverride` is off |
| The installer says "already installed" | `config/install.lock` exists: you uploaded your local `config/`. Remove it only on a site that is not installed |
| Scheduled stories or notifications are late | the cron job is missing or uses the wrong PHP binary; *Admin → Push → Overview* shows the last cron run |
| Uploads fail above a few MB | the server's `upload_max_filesize` / `post_max_size` is lower than the Media Settings limit; the upload field shows the real limit |
| Push notifications do not arrive | the site must be HTTPS; check *Push → History* for each push service's answer; subscriptions that expired are marked automatically |
| Replies to messages are "not sent" | SMTP settings in `config/config.php` → `mail`; the message shows the SMTP server's own answer |
| Every visitor is locked out of sign-in at once | the site is behind a proxy: set `app.trusted_proxies` |
| A migration problem after an update | the PHP error log shows `[Upgrade] step NAME failed` with the reason; it is retried on every request until it succeeds |

## Security

- **SQL:** all database access goes through PDO prepared statements with native binding.
- **Passwords:** bcrypt (`password_hash`), rehashed automatically when the cost changes.
- **Logins:** brute-force throttling per IP address via the `login_attempts` table (behind a proxy, set `app.trusted_proxies`).
- **Sessions:** HTTP-only, `SameSite=Lax`, `Secure` on HTTPS (also behind a TLS proxy), strict mode (no adopted session ids), regenerated on login.
- **Uploads:** the file type is read from the bytes, not the name; damaged images are refused; PHP never runs in `assets/uploads/`.
- **Secrets:** database, SMTP and (optionally) VAPID keys live in `config/config.php`; secret settings are masked in backups unless the backup is encrypted, and pages cannot print them (`{{setting:…}}` only allows public keys).
- **CSRF:** a token on every state-changing form and AJAX request.
- **Editor HTML:** sanitised with [HTML Purifier](http://htmlpurifier.org/) by `App\Html` before it is stored and again when it is displayed (allow-listed elements, attributes, URL schemes and CSS properties; trusted embed providers are rebuilt separately). `tools/sanitizer-test.php` runs a set of XSS payloads in CI.
- **Security headers:** Content-Security-Policy, X-Frame-Options, Referrer-Policy, Permissions-Policy and X-Content-Type-Options from `includes/bootstrap.php`.
- **Errors:** debug output is shown only to requests from this machine or the local network with a local host name, and only when `app.debug` is on; otherwise errors are logged.
- **Spam:** honeypot fields and rate limits on contact, comment and API write endpoints.

Keep `config/config.php`, database dumps and `storage/` out of version control and out of the public web root's reach (the bundled rules deny them). To report a vulnerability, see [SECURITY.md](SECURITY.md).

## Contributing

Bug reports and pull requests are welcome. Please read [CONTRIBUTING.md](CONTRIBUTING.md) first. Changes are tracked in [CHANGELOG.md](CHANGELOG.md).

## License

No open-source license has been chosen yet, so all rights are reserved by the author. You may read the code on GitHub, but copying, modifying or redistributing it requires the owner's permission. A license file will be added if that changes.
