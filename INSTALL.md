# Ridhu CMS — Setup Guide

Ridhu CMS is a **PHP 8 + MySQL/MariaDB** application with a secure admin panel. Nothing in it is tied to one
website: the name, logo, colours and contact details of your site are set in *Admin → Settings*
(see [docs/BRANDING.md](docs/BRANDING.md)).

---

## 1. Requirements

Full list, PHP settings and hosting types: [HOSTING_REQUIREMENTS.md](HOSTING_REQUIREMENTS.md). Hostinger step by step:
[HOSTINGER_INSTALLATION.md](HOSTINGER_INSTALLATION.md).

- PHP **8.1+** with extensions: `pdo_mysql`, `mbstring`, `fileinfo`, and `imagick` or `gd` (required); `openssl`
  (push, encrypted backups), `zip` (backups), `curl`, `exif` and `dom` are recommended. The installer checks each one. Full list: README.md → Requirements
- MySQL **5.7+** or MariaDB **10.4+**
- Apache with `mod_rewrite` (for clean URLs) — or Nginx (see §6)

---

## 2. Install (recommended: the web installer)

Upload the files (or deploy them, see [DEPLOYMENT.md](DEPLOYMENT.md)), create a database and a database user
(cPanel » MySQL Databases; add the user to the database with All Privileges), then open
`https://your-domain/install.php`. The wizard has seven steps:

1. **Requirements**: PHP version, extensions, folder permissions, each marked Passed, Warning or Failed with how to
   fix it, and a *Check again* button. Failed items block the next step.
2. **Database**: host, port, name, user, password and *Test connection*. The installer never creates a database
   unless you tick *Create the database if it does not exist*. The database is inspected: Ridhu CMS tables are
   told apart from tables of other applications (never touched), and the installer says whether this is a new
   database, an **interrupted installation**, an **existing website** or a database that needs **repair**. You then
   choose how to continue (see *Recovering an installation* below). Nothing is replaced without a backup, a
   confirmation box and typing the database name.
3. **Website**: name, address (URL), timezone and content language.
4. **Administrator**: username, e-mail and a password that meets the rules shown (at least 10 characters, three of
   lower case / upper case / numbers / symbols or a 16+ character passphrase, not common, not containing the
   username or e-mail name), typed twice.
5. **Options and review**: *Install demo content* is off; turning it on (the sample news site “Blue Tick News” with
   its branding, categories, pages, ads and author desks) needs a second confirmation. All details are listed.
6. **Install**: six server stages run one by one, each showing the server's result: validating, connecting,
   importing the schema, creating the administrator, saving `config/config.php` (mode 0640, never over an existing
   file) and writing `config/install.lock`. A failed stage can be retried; finished stages are not repeated.
7. **Done**: the site address, an *Admin sign-in* button, security checks and a button to delete `install.php`.

### Recovering an installation

The progress of an installation is stored in the database (`settings.install_state`, no secrets), so a closed browser,
an expired session or a failed stage never forces a restart. Open `install.php` again, enter the same database and
the installer inspects it:

| Detected | Offered | What it does |
|---|---|---|
| New (no Ridhu CMS tables) | New installation | Creates the schema, the administrator, `config/config.php`, the lock. |
| Interrupted installation | **Resume** (default), Fresh installation | Reuses existing tables (no SQL repeated for them), creates only what is missing, updates the one administrator in place (never a second account), then saves the configuration. |
| Existing website (finished, or with content) | **Resume** (default), Fresh installation | Recovers a lost `config/config.php`. Content, accounts, passwords and settings are not changed. |
| Missing tables, columns or indexes | **Repair** (default), Fresh installation | Makes a verified backup, then adds only what is missing. Rows are never changed or deleted. |
| Any | Fresh installation | Needs a confirmation box and the database name typed. Makes a verified backup, drops and recreates only the Ridhu CMS tables listed on the page. Other tables are never touched. |

Backups made by the installer are SQL files in `storage/install-backups/` (random file names, web access denied,
never downloadable through the web; copy them with File Manager or SFTP). Later schema changes (new tables and columns
of newer versions) are applied by the CMS itself on the first page view after installing (`App\Migrations`).

If **Saving configuration** fails, the page names the cause (for example that `config/` is not writable and which
permission it has, a PHP function disabled by the host, a full disk), what to do and that retrying is safe. A run that
cannot save its configuration is stopped at the first stage, before any table is created. If the configuration was
saved but the last stage was interrupted, opening `install.php` offers **Finish installation**, which uses the saved
`config/config.php` and no form data.

The installer closes for good once `config/config.php`, `config/config.local.php` or `config/install.lock` exists.
Keep `database/install.sql` (web access is blocked; Backup & Restore uses it to recognise the CMS tables).
`php tools/install-test.php` tests the whole wizard against a fresh copy of the site; `tools/install-recovery-test.php`
and `tools/install-resume-test.php` test the recovery paths (CI runs all three, on MySQL and MariaDB).

## 3. Manual install

```bash
mysql -u root -p -e "CREATE DATABASE ridhu CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
mysql -u root -p ridhu < database/install.sql          # schema + neutral starter data
mysql -u root -p ridhu < database/demo/demo.sql        # optional: the demo site
cp config/config.sample.php config/config.php          # then edit db, base_url, timezone
```

The admin account in `install.sql` has no usable password. Set one:

```bash
php -r 'echo password_hash($argv[1], PASSWORD_DEFAULT), PHP_EOL;' 'your-new-password' \
  | xargs -I{} mysql -u root -p ridhu -e "UPDATE users SET password_hash='{}', email='you@example.com' WHERE id=1"
```

> `config/config.php` is blocked from the web by `config/.htaccess` and is not
> meant to be committed (it holds secrets).

---

## 4. Run it

- **Production:** point the web root at this folder. Apache reads the bundled
  `.htaccess` for clean URLs and security headers.
- **Local quick test:**
  ```bash
  php -S 127.0.0.1:8000 router.php
  ```
  Then open <http://127.0.0.1:8000/>.

---

## 5. Admin panel

Open `/admin/login.php`. The admin panel source is in `database/admin/`; serve it at
`/admin/` (copy it there, or `ln -s database/admin admin`). Sign in with the account
created by the installer (or the password set above). Sample accounts from the demo
content are locked until you give them a password in *Admin → People*.

What works today: secure login (bcrypt + session + CSRF + brute-force throttling),
dashboard with live stats, full **article management** (create / edit / publish /
schedule / delete), categories & authors, SEO fields, featured/trending/breaking
flags, plus categories, tags, comments, contact messages, push notifications,
media, ads, web stories, pages, users and permissions, and site settings.

---

## 6. Nginx (alternative to Apache)

If nginx only sits in front of Apache (cPanel with ea-nginx, Engintron, LiteSpeed cache) and you cannot change its
configuration, `/sitemap.xml` and `/robots.txt` may show the host's 404 page. Turn on *SEO → Sitemap Manager →
Static copies* (see docs/SITEMAPS.md). With your own nginx server, use the rules below.

> **Not tested, and not complete.** The tested servers are Apache / LiteSpeed with the bundled `.htaccess` and PHP's
> built-in server (`router.php`). The rules below cover the main routes only. Before going live on nginx, translate
> every rule of `.htaccess`, including `/tag/`, `/author/`, `/search`, `/web-stories`, `/web-story/`, `/gallery/`,
> `/api/v1/`, the feeds, `/ads.txt` and the verification files, and the deny rules: hidden files and `.git`,
> `*.sql`, `*.md`, `*.lock`, the folders `src/`, `includes/`, `database/`, `config/`, `storage/`, `lib/`,
> `tools/`, `admin/includes/`, and **no PHP execution under `assets/uploads/`**.

**Subfolder installs** (e.g. `https://example.com/news/`): set the site address to that URL in Settings (the
installer proposes the address it was opened at). `.htaccess` needs no change: its redirects find the folder they
are in, and the CMS points the `ErrorDocument` paths into the folder on the first request (and keeps them so on
every update). A domain root or a subdomain is recommended: robots.txt must be at the root of the host.

```nginx
location / {
    try_files $uri $uri/ /index.php?$query_string;
}
location ~ ^/article/(?<slug>[A-Za-z0-9_-]+)/?$ { rewrite ^ /article.php?slug=$slug last; }
location = /live { return 301 /live/; }
location = /live/ { rewrite ^ /live.php last; }
location ~ ^/live/(?<slug>[A-Za-z0-9_-]+)/?$ { rewrite ^ /article.php?slug=$slug&live=1 last; }
location ~ ^/category/(?<slug>[A-Za-z0-9_-]+)/?$ { rewrite ^ /category.php?slug=$slug last; }
# sitemaps, stylesheet, HTML view, robots.txt, feeds (see docs/SITEMAPS.md)
location ~ ^/(?<sm>(?:[a-z]+-)?sitemap(?:-[a-z0-9-]+)?\.xml)$ { rewrite ^ /sitemap.php?file=$sm last; }
location = /sitemap.xsl { rewrite ^ /sitemap-xsl.php last; }
location ~ ^/sitemap/?$ { rewrite ^ /sitemap-view.php last; }
location = /robots.txt { rewrite ^ /robots.php last; }
location = /favicon.ico { rewrite ^ /favicon.php last; }
location ~ ^/(?:feed|rss)(?:/rss)?(?:\.xml)?/?$ { rewrite ^ /feed.php?format=rss last; }
location ~ ^/(?:feed/)?atom\.xml$ { rewrite ^ /feed.php?format=atom last; }
location ~ ^/feed(?:/feed)?\.json$ { rewrite ^ /feed.php?format=json last; }
location ~ ^/feed/(?<t>category|author|tag)/(?<k>[A-Za-z0-9][A-Za-z0-9_.-]*?)\.(?<x>xml|atom|json)$ { rewrite ^ /feed.php?type=$t&key=$k&ext=$x last; }
location ~ /(config|src|includes|database|storage|lib|tools)/ { deny all; }
```

---

## 7. Architecture

```
config/        config.php (secrets) + sample + deny .htaccess
src/           App\ classes (PSR-4): Database, Auth, Articles, Categories,
               Comments, Settings, Users, Html  — all prepared statements
includes/      bootstrap.php, helpers.php (e/csrf/url/seo), partials/ (header,
               footer, card)
index.php      homepage      article.php   single story    category.php  listing
search.php     full-text     sitemap.php   dynamic XML     404.php
database/admin/ admin panel (served at /admin/): dashboard, articles, editor, …
               + includes/ (guard, head, foot) — reuses admin.css
database/      install.sql (schema + neutral starter data), demo/ (optional demo site)
```

## 8. Security summary

- **SQL injection:** every query uses PDO prepared statements (native, not emulated).
- **XSS:** all output escaped with `e()`; JSON-LD encoded with tag/amp hex escaping;
  editor HTML run through `App\Html::clean()`.
- **CSRF:** per-session token required on every POST (`csrf_field()` / `csrf_check()`).
- **Auth:** bcrypt hashing, session-ID regeneration on login, per-session
  brute-force lockout, role checks (`admin`/`editor`) on the panel.
- **Session:** `HttpOnly`, `SameSite=Lax`, `Secure` over HTTPS.
- **Headers:** `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`,
  `Permissions-Policy` (sent by PHP and `.htaccess`).
- **Secrets/source** blocked from the web via `.htaccess`.
