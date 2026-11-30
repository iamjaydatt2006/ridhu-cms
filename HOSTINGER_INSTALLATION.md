# Installing Ridhu CMS on Hostinger

This guide sets up a new site on Hostinger web hosting (Single, Premium, Business or Cloud) using only hPanel and
the browser. No SSH, Composer or Node.js is needed. It takes about 15 minutes.

You need:
- a Hostinger hosting plan with your domain added as a website;
- the Ridhu CMS release ZIP, `ridhu-cms-<version>.zip`, from the GitHub release page. The release ZIP contains
  everything, including `admin/` and the bundled libraries. A "Source code" ZIP also works: the installer then sets
  up `admin/` itself.

hPanel menus move from time to time. The names below are the current ones. If a menu has moved, search hPanel for
its name.

## 1. Choose the PHP version and settings

1. In hPanel, open **Websites → Manage** for your domain. Then open **Advanced → PHP Configuration**.
2. **PHP versions:** choose **8.2 or newer** (8.3 recommended).
3. **PHP extensions:** make sure these are on: `pdo_mysql`, `mbstring`, `fileinfo`, `gd` (or `imagick`), `zip`,
   `openssl`, `curl`, `sodium`, `exif`, `intl`. Most are on by default.
4. **PHP options:** set `memory_limit` to 256M or more, `upload_max_filesize` and `post_max_size` to 64M,
   `max_execution_time` to 300 and `max_input_vars` to 3000. Save.

## 2. Create the database

1. Open **Databases → Management**.
2. Enter a database name, a username and a strong password, and create them. The user gets all privileges on the
   database.
3. Write down the full names as hPanel shows them, with the account prefix, for example `u123456789_ridhu` and
   `u123456789_admin`. Also write down the password. The database host is `localhost`.

The installer does not create databases, and it never changes tables that do not belong to Ridhu CMS.

## 3. Upload the files

1. Open **Files → File Manager** and go to `public_html`. On some plans this is
   `domains/your-domain.com/public_html`. Delete the default `default.php` file if it is there.
2. Upload `ridhu-cms-<version>.zip`, right-click it and choose **Extract** into `public_html`. The files must end up
   directly in `public_html` (`public_html/index.php`, `public_html/install.php`, `public_html/.htaccess` …). A GitHub
   "Source code" ZIP extracts into a folder such as `ridhu-cms-main/`. Move its contents up into `public_html`.
3. Make sure `.htaccess` was extracted. File Manager hides dotfiles unless you turn on **Show hidden files**. Without
   `.htaccess`, clean URLs such as `/article/…` answer 404, and private folders are not protected.
4. Delete the ZIP file.

Permissions are set correctly by the upload (folders 755, files 644). Do not use 777.

## 4. Turn on SSL

Open **Security → SSL** and install the free SSL certificate if it is not already active. Hostinger forces HTTPS once
the certificate is installed. Wait until `https://your-domain.com` opens without a warning.

## 5. Run the installer

Open `https://your-domain.com/`. A site that is not installed yet sends you to `install.php`. The wizard has seven
steps:

1. **Requirements:** PHP version, extensions, limits and writable folders. Fix anything marked *Failed*. The page
   names the hPanel menu for each fix. Warnings do not stop the installation.
2. **Database:** enter `localhost`, port `3306`, and the database name, username and password from step 2. *Test
   connection* checks that the user may create tables.
3. **Website:** the site name, address (keep `https://`), time zone and language.
4. **Administrator:** your username, email address and a strong password. The email address is used for password
   reset links.
5. **Options:** start empty, or with demo content.
6. **Install:** the tables are created, the administrator account is saved and `config/config.php` is written
   (mode 640, never overwritten). The installer then locks itself with `config/install.lock`. Each stage shows
   Pending, Running, Completed or Failed. A failed stage names the cause and the fix; press **Retry failed step**
   (finished stages are not repeated).
7. **Done:** delete `install.php` with the button, or in File Manager.

## 6. After installing

Sign in at `https://your-domain.com/admin/` and open **System → Hosting & Server**:

1. **Run web server checks.** This confirms that clean URLs work, that private folders (configuration, backups,
   code) cannot be read, that scripts cannot run from uploads, and that HTTPS redirects.
2. **Cron jobs.** Add the cron job shown there. See [HOSTINGER_CRON_SETUP.md](HOSTINGER_CRON_SETUP.md).
3. **Email (SMTP).** Enter your Hostinger mailbox and send a test email. See
   [HOSTINGER_EMAIL_SETUP.md](HOSTINGER_EMAIL_SETUP.md).
4. Set your logo and contact details in **Site Settings**, then make a first backup in **Backup & Restore**.

## Updating later

- From the admin: **System → Updates** downloads a signed release from GitHub, makes a full backup, installs the new
  files and runs the database migrations. If any step fails, it rolls back. It needs `zip`, `sodium` and enough time
  per request (max_execution_time 300), and the site must be able to reach its own address.
- By hand: make a backup in **Backup & Restore**, then extract the new release ZIP over the old files in File
  Manager. Do not delete `config/`, `storage/` or `assets/uploads/`. The release ZIP contains no configuration, so
  your settings are not overwritten. The next page visit runs the new database migrations once. They only add tables
  and columns, and never delete data.

## Troubleshooting

| Problem | What to do |
|---|---|
| Every page except the home page answers 404 | `.htaccess` is missing from `public_html`. Upload it again; turn on "Show hidden files" to see it. |
| "This website is not configured yet" | `config/config.php` and `install.php` are both missing. Upload `install.php` from the ZIP, or restore `config/config.php` from your backup. |
| "Saving configuration" failed, or the installer says the database already has Ridhu CMS tables | The first attempt was interrupted. Open `install.php` again, enter the same database details and keep **Resume installation** selected: the existing tables and the administrator are reused and only the configuration is saved. Choose *Fresh installation* only if the database holds nothing you need. If the error names `config/`, set that folder to 755 in File Manager. |
| The installer says a PHP function is disabled | Ask Hostinger support to allow it, or remove it from `disable_functions` in hPanel » Advanced » PHP Configuration » PHP options. The installer itself does not use `link()` or `symlink()`. |
| The installer says the database user is rejected | Use the full names with the `u123456789_` prefix, and the database password (not the hPanel password). The host is `localhost`. |
| "Not allowed to create tables" | In Databases → Management, check that the user belongs to this database. |
| A folder is "not writable" | In File Manager, set the folder to 755. |
| Redirect loop between `www` and the bare domain | The root `.htaccess` sends `www.` to the bare domain. Use the bare domain as the site address (Site Settings → Site URL), or edit the `# BEGIN canonical host` block. Do not also set a www redirect in hPanel. |
| HTTP 500 after changing PHP settings | Undo the last change in PHP Configuration. Ridhu CMS's `.htaccess` has no `php_value` lines, so a 500 there comes from a setting or from a `php_value` line added by hand. |
| Large backups or updates stop | Raise `max_execution_time` to 300 and add the command-line cron job. Interrupted jobs roll back automatically. |
