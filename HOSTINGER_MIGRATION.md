# Moving an existing Ridhu CMS site to Hostinger

This moves a working site, with its stories, users, settings and uploads, from another host (or another Hostinger
account) to Hostinger, without SSH. Nothing on the old server is changed. Keep it running until the new site is
checked.

## Method 1: Backup & Restore (recommended)

### On the old site

1. Update the old site to the latest Ridhu CMS version (System → Updates). The new site will run the same version.
   A backup from a **newer** CMS version cannot be restored into an older one. An older backup of the same major
   version restores, and its database is then migrated.
2. Open **System → Backup & Restore** and create a **Full backup** with an **encryption password**. Only an encrypted
   backup carries the credential settings (API keys, the push notification key and similar). An unencrypted backup
   leaves them empty, and they must be entered again on the new site.
3. Download the backup ZIP and keep the password.

### On Hostinger

1. Install Ridhu CMS on Hostinger as a new, empty site ([HOSTINGER_INSTALLATION.md](HOSTINGER_INSTALLATION.md)), with
   the same version as the old site. During testing you can use Hostinger's temporary domain or a subdomain.
2. In the new admin, open **Backup & Restore**, choose **Import backup ZIP** and upload the file. The upload runs in small
   parts, so the PHP upload limit does not matter. The backup is verified before anything is changed.
3. Restore it with the encryption password.
   - Before the restore, the site takes a full recovery backup of itself, so the restore can be rolled back.
   - The database is imported into staging tables and swapped in at once.
   - The uploads are swapped the same way.
   - If any step fails, the restore rolls back.
4. When the backup's address differs from this server's, the restore offers **Keep this server's address settings
   and credentials**. Leave it ticked while you test on a temporary domain.
5. Sign in with an account from the old site: the restored users replace the installer's administrator.

What is restored: the database (stories, pages, users, settings, menus), `assets/uploads/`, the Media Trash and the
website defaults (`config/brand.php`, stored as data).

What is not restored:
- `config/config.php`: the new site keeps its own database details.
- `config/mail.php`: enter the SMTP settings again in Hosting & Server.
- The application code: a backup made by another installation never installs code through the browser. The new site
  runs the code of the package you installed.

### Switch the domain

1. Point the domain at Hostinger (nameservers, or an A record). Install the SSL certificate (Security → SSL).
2. In **Site Settings → Site URL**, set `https://your-domain.com`.
3. Open **System → Hosting & Server**, run the web server checks, add the cron job and set up SMTP.
4. Open **SEO → Sitemap** and rebuild the sitemaps.

If you kept the same domain and the same address format (`https`, with or without `www`), every story keeps its
address, so search engines see no change.

## Method 2: by hand (phpMyAdmin and File Manager)

Use this if the old site cannot run Backup & Restore.

1. On the old server, export the database with phpMyAdmin (Export → Custom → SQL, with "Add DROP TABLE" off) or the
   host's backup tool. Download `assets/uploads/` (and `config/brand.php` if you changed it).
2. On Hostinger:
   - Create a database (Databases → Management).
   - Upload the Ridhu CMS release ZIP and extract it in `public_html`.
   - Delete `install.php`: the installer would create new tables.
3. Import the SQL file into the new database with phpMyAdmin (Databases → Management → Enter phpMyAdmin → Import).
   phpMyAdmin accepts files up to about 256 MB. Split larger dumps or use Method 1.
4. Upload `assets/uploads/` into `public_html/assets/uploads/` (keep the `.htaccess` file that is already there).
5. Create `config/config.php`:
   - In File Manager, copy `config/config.sample.php` to `config/config.php`.
   - Edit the `db` block: host `localhost`, the database name, user and password from hPanel.
   - Edit `app.base_url`: `https://your-domain.com`, with `'debug' => false`.
   - Set the file's permission to 640.
   - Create an empty `config/install.lock` so the installer stays closed.
6. Open the site. The first request runs any pending database migrations: they only add tables and columns, and
   never delete data. Then continue with "Switch the domain" above.

## Checks after moving

- Admin → **Hosting & Server**: no item marked *Fail*.
- Open a story, a category, a tag, an author page, `/sitemap.xml` and `/robots.txt`.
- Upload an image in the Media Library (checks the folder permissions and the image engine).
- Request a password reset for your account (checks email).
- Make a new backup on Hostinger, and download it.

## If something goes wrong

- A restore that fails rolls back on its own. If it was interrupted (for example by the PHP time limit), the next
  page visit or cron run finishes the rollback. **Backup & Restore → Roll back now** does it at once.
- Raise `max_execution_time` to 300 (PHP Configuration → PHP options) for large sites, then try again.
- The old server still has the original site: nothing in this guide changes it.
