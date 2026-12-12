# Hosting requirements

Ridhu CMS runs on standard PHP and MySQL hosting: Hostinger (Single, Premium, Business, Cloud and VPS), cPanel and
Plesk hosts, LiteSpeed and Apache servers, and a plain VPS. It needs no SSH, Composer, Node.js, Redis or root
access. Everything is set up in the browser. After installation, **Admin → Hosting & Server** checks the server you
are on and explains how to fix each problem in your control panel.

Guides for Hostinger:

- [HOSTINGER_INSTALLATION.md](HOSTINGER_INSTALLATION.md): a new site, from the ZIP file to the first login.
- [HOSTINGER_CRON_SETUP.md](HOSTINGER_CRON_SETUP.md): scheduled tasks.
- [HOSTINGER_EMAIL_SETUP.md](HOSTINGER_EMAIL_SETUP.md): outgoing email (SMTP).
- [HOSTINGER_MIGRATION.md](HOSTINGER_MIGRATION.md): moving an existing site to Hostinger.

## PHP

| | Required | Recommended |
|---|---|---|
| Version | 8.1 | 8.2 or newer (tested on 8.3 and 8.5) |
| `memory_limit` | 128M | 256M or more (large photos are decoded in memory) |
| `upload_max_filesize` / `post_max_size` | 8M | 64M (`post_max_size` at least as large) |
| `max_execution_time` | 30 | 300 (backups, restores and updates) |
| `max_input_vars` | 1000 | 3000 (large menus and settings pages) |

Extensions:

| Extension | | Used for |
|---|---|---|
| `pdo_mysql`, `mbstring`, `json`, `ctype`, `session`, `fileinfo` | required | database, text, sign-in, upload checks |
| `gd` or `imagick` | required (one of them) | resizing images, WebP copies (Imagick is used first, GD is the fallback) |
| `zip` | required for backups and updates | Backup & Restore, CMS updates |
| `openssl` | required for HTTPS requests | SMTP over SSL/TLS, push notifications, update downloads, encrypted backups |
| `sodium` | recommended | verifying the signature of CMS updates |
| `curl` | recommended | push notifications, IndexNow, the command-line site crawl (update checks fall back to PHP streams) |
| `exif`, `dom`, `intl` | recommended | photo orientation, sitemap checks, text handling |

Functions that shared hosts often disable are optional. The CMS checks for each one before using it:

| Disabled function | Effect |
|---|---|
| `proc_open` | No video uploads for web stories, and no ffmpeg image engine. Photos are processed with GD or Imagick, and web stories can use video addresses. |
| `set_time_limit` | Long jobs keep the host's `max_execution_time`. Add the command-line cron job: it has no time limit. |
| `mail` | Set up SMTP (Admin → Hosting & Server → Email). |
| `fastcgi_finish_request` | The web cron and the password-reset page answer after their work instead of before it. |
| `exec`, `shell_exec`, `system`, `passthru`, `popen`, `escapeshellarg` | Not used by the website. |

## Database

MySQL 8.0 or newer, or MariaDB 10.6 or newer, is recommended. The minimum is MySQL 5.7 or MariaDB 10.4. The
database must use InnoDB with utf8mb4. The user needs all privileges on the database (create, alter, drop, index,
references, lock tables). The installer creates the tables in an existing, empty database. Create that database and
its user in your control panel first.

The same release runs on MySQL and on MariaDB, and a site can move from one to the other with its data intact (see
[docs/DATABASE_COMPATIBILITY.md](docs/DATABASE_COMPATIBILITY.md): supported versions, what is converted, the migration
tool and its verification, and the limitations).

## Web server

- **Apache 2.4 or LiteSpeed** with `.htaccess` files allowed (`AllowOverride All`). Hostinger and cPanel hosts work
  this way. `mod_rewrite` is required for clean URLs. `mod_headers`, `mod_expires`, `mod_deflate` and `mod_filter`
  are used when present.
- The `.htaccess` rules work with and without `mod_access_compat`: every `Order`/`Deny` line is inside an
  `<IfModule>` block. There are no `php_value` lines that would break PHP-FPM or LiteSpeed. PHP settings belong in
  the control panel or in a `.user.ini` file.
- **nginx** does not read `.htaccess`. Translate the rules of the root `.htaccess` and deny `config/`, `storage/`,
  `src/`, `includes/`, `lib/`, `tools/`, `database/`, `docs/` and any PHP file below `assets/uploads/`. See INSTALL.md.
- Install the CMS at the **root of a domain or subdomain** (for example `public_html`, or the folder of an
  add-on domain). Installing it in a subfolder of another site is not supported.
- HTTPS with a valid certificate. The free SSL certificate of Hostinger or cPanel is enough.

## Files and folders

PHP must be able to write to `config/` (the installer and the email settings), `storage/` (cache, backups,
updates, and sessions when the host's session folder cannot be used), `assets/uploads/` and `errors/`. Use 755 for
folders and 644 for files. The installer and the CMS write `config/config.php` and `config/mail.php` with mode 640.
Never use 777.

Plan for disk space: about twice the size of the database and uploads for a full backup, and the same again while
an update runs. The diagnostics page shows what a backup needs on your site.

## Scheduled tasks

Add a cron job that runs every minute. It publishes scheduled stories, sends push notifications, makes scheduled
backups, checks for updates and refreshes sitemaps. Without cron, page visits still publish scheduled stories. See
[HOSTINGER_CRON_SETUP.md](HOSTINGER_CRON_SETUP.md).

## Hosting types

| Hosting | Notes |
|---|---|
| Hostinger Single / Premium / Business / Cloud | Supported. Single plans allow 2 cron jobs; Ridhu CMS needs 1. |
| Hostinger VPS, any VPS | Supported with Apache or LiteSpeed. Use the nginx notes for nginx. |
| cPanel hosting | Supported. Git deployment with `.cpanel.yml` is optional (DEPLOYMENT.md). |
| Plesk | Supported with Apache in front (the default). |
| Hosts without command-line cron | Use the web cron address (Admin → Hosting & Server) with an external cron service. |
