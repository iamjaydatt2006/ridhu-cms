# Blue Tick News — PHP/MySQL Setup Guide

The site is now a dynamic **PHP 8 + MySQL/MariaDB** application with a secure
admin CMS. This guide gets it running locally and in production.

---

## 1. Requirements

- PHP **8.1+** with extensions: `pdo_mysql`, `mbstring`
- MySQL **5.7+** or MariaDB **10.4+**
- Apache with `mod_rewrite` (for clean URLs) — or Nginx (see §6)

---

## 2. Database

Create the database and load the schema + sample content:

```bash
mysql -u root -p < database/schema.sql
```

This creates a `blueticknews` database with 14 tables, 11 categories,
3 users and 12 sample articles.

---

## 3. Configuration

Copy the sample config and edit your credentials:

```bash
cp config/config.sample.php config/config.php
```

Edit `config/config.php`:

```php
'db' => [
    'host' => '127.0.0.1',
    'name' => 'blueticknews',
    'user' => 'YOUR_DB_USER',
    'pass' => 'YOUR_DB_PASSWORD',
],
'app' => [
    'debug'    => false,                      // MUST be false in production
    'base_url' => 'https://blueticknews.com',  // your real URL, no trailing slash
],
```

> `config/config.php` is blocked from the web by `config/.htaccess` and is not
> meant to be committed (it holds secrets).

---

## 4. Run it

- **Production:** point the web root at this folder. Apache reads the bundled
  `.htaccess` for clean URLs and security headers.
- **Local quick test:**
  ```bash
  php -S 127.0.0.1:8000
  ```
  Then open <http://127.0.0.1:8000/>. (The built-in server ignores `.htaccess`,
  so use `?slug=` URLs locally, e.g. `/article.php?slug=...`.)

---

## 5. Admin panel

Open `/admin/login.php`. The admin panel source is in `database/admin/`; serve it at
`/admin/` (copy it there, or `ln -s database/admin admin`).

- **Installed with `install.php` / `database/install.sql`:** log in with the admin
  username and password you chose in the installer. The other sample accounts are
  locked until you set a password for them in *Admin → People*.
- **Installed from `database/schema.sql` (demo data):** username `admin`, password
  `Admin@12345`. **⚠ Change it immediately** (and the seeded reporter accounts).

What works today: secure login (bcrypt + session + CSRF + brute-force throttling),
dashboard with live stats, full **article management** (create / edit / publish /
schedule / delete), categories & authors, SEO fields, featured/trending/breaking
flags, plus categories, tags, comments, contact messages, push notifications,
media, ads, web stories, pages, users and permissions, and site settings.

---

## 6. Nginx (alternative to Apache)

```nginx
location / {
    try_files $uri $uri/ /index.php?$query_string;
}
location ~ ^/article/(?<slug>[A-Za-z0-9_-]+)/?$ { rewrite ^ /article.php?slug=$slug last; }
location ~ ^/category/(?<slug>[A-Za-z0-9_-]+)/?$ { rewrite ^ /category.php?slug=$slug last; }
# sitemaps, stylesheet, HTML view, robots.txt, feeds (see docs/SITEMAPS.md)
location ~ ^/(?<sm>(?:[a-z]+-)?sitemap(?:-[a-z0-9-]+)?\.xml)$ { rewrite ^ /sitemap.php?file=$sm last; }
location = /sitemap.xsl { rewrite ^ /sitemap-xsl.php last; }
location ~ ^/sitemap/?$ { rewrite ^ /sitemap-view.php last; }
location = /robots.txt { rewrite ^ /robots.php last; }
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
database/      schema.sql (structure + English seed + working admin login)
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
