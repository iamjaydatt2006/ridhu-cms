# Backup & Restore

*Admin → System → Backup & Restore* (administrators only) creates full backups of the site, imports backups made
elsewhere, and restores them with a recovery snapshot and automatic rollback. The same services are available on the
command line (`tools/backup.php`) and run on a schedule from `tools/cron.php`.

Code: `src/Backup/` (`Manager`, `DatabaseDump`, `Catalog`, `Archive`, `Validator`, `Restore`, `Scheduler`, `Lock`,
`Paths`), `database/admin/backups.php`, `backups-api.php`, `backups.js`. Tests: `tools/backup-test.php`.

## Backup types (contents)

| Type | Parts | Download name |
|---|---|---|
| Full website | database, uploaded media, Media Trash, website defaults, application files | `ridhu-full-backup-2026-11-20-143000.zip` |
| Database only | database | `ridhu-database-backup-…zip` |
| Files only | uploaded media, Media Trash, application files | `ridhu-files-backup-…zip` |
| Custom | any of the five parts | `ridhu-custom-backup-…zip` |

Full backups made before format 3 hold the first four parts; they are still listed and restored as full backups.

Recovery snapshots (before a restore, before an update) are always full. A restore can replace everything in a backup,
only its database, or only its files. The site's tables are found from the CMS code (every `CREATE TABLE` in
`database/install.sql`, `database/migrations/` and every PHP file under `src/`, at any depth), so tables of new modules and
future updates are included without a list to maintain.

## Application files (code)

Full backups also hold the application: everything in the website folder (code, templates, admin, CSS, JavaScript,
fonts, icons, vendored libraries, `.htaccess` files, docs, tools) except what is server-specific or runtime data:

- `config/` (database credentials; the website defaults travel as data, see below), `storage/` (caches, sessions, logs,
  backups, the ffmpeg binary, Media Trash, which is its own part), `assets/uploads/` (its own part);
- `.git`, `node_modules` of the development tools, `dist/`, `reference/`, editor folders;
- generated error pages (`errors/*.html`), database dumps (`*.sql` except `database/install.sql` and the demo data),
  archives, logs, keys, `.env` files.

`Catalog::applicationSkip()` is the one rule: the backup uses it to choose files, and the validator uses it to refuse an
archive whose `application/` entries reach into any of these places (`application/config/config.php`,
`application/storage/…`, `application/.git/…`).

**Code is only installed from a backup made by this installation.** Each backup is signed with an HMAC-SHA256 over its
backup id, parts and checksum list, using a key that only this server has (`storage/backups/installation.key`, 0600,
never in a backup, never shown). A restore writes application files only when the signature is valid. An archive that was
modified, or that comes from another installation, restores its content (database, media, defaults), but its code is not
installed. The report says so, and asking for its application files explicitly is refused. Downloading a backup and
uploading it again on the same server keeps the signature valid.

To install the code of a backup from elsewhere (disaster recovery on a new server, after installing the CMS), use the
command line, which needs shell access anyway: `php tools/backup.php restore ID --yes --trust-application`.

The restore writes code file by file. It first makes a complete copy of every file it will change or remove (each copy
written to a temporary name and renamed, so a copy is never partial). Then it replaces each file atomically (a temporary
file in the same folder, then `rename()`) and invalidates OPcache. It also removes application files that are not in the
backup, so the code returns to exactly the backed-up state. Files that are identical are not touched. If anything fails,
or the process is killed, the rollback puts back every saved copy and deletes added files. It then checks each file
against its SHA-256 from before.

If the backup was made by another CMS version and its code is restored, the database migrations of the running version
are not applied; the restored code runs its own on the next request.

## Credentials (secret settings)

Settings whose names look like credentials (`secret`, `private`, `token`, `password`, `api_key`, `…_key`; for example
`vapid_private`, `push_event_secret`, `ga_api_secret`, `youtube_api_key`) are handled separately:

- **Unencrypted backups** (default *Leave them out*): the rows are kept, their values are empty. The manifest lists the
  key names, never values. A restore keeps the values of the server being restored, so credentials are never blanked.
- **Encrypted backups** always carry them, inside the AES-256 archive.
- *Include them* (Automatic backups → Credentials) puts them into unencrypted backups too.

Restoring an unencrypted backup onto a server that has none of these values (a fresh install) leaves them empty: the
restore says which ones, the API keys must be entered again, and a new push key means readers allow notifications
again. **To move a site or recover a lost server, use an encrypted backup.**

## Moving a site to another server or address

The preflight compares the backup's address (host and port) with this server's. When they differ, the restore offers
*Keep this server's address settings and credentials* (on by default): `site_url`, `seo_host_pref`, `seo_redirect_host`,
`seo_force_https` and every credential keep this server's values (an empty credential here takes the backup's value).
Unticked, they come from the backup and the result reminds you to check them. `config/config.php` (database credentials,
base URL) is never part of a backup.

## Verification report

*Verify* (and `tools/backup.php verify ID`) reports each check on its own; a backup counts as verified only when all
pass:

| Check | What is done |
|---|---|
| Archive valid | ZIP structure, entry names, manifest |
| Checksums valid | SHA-256 of every entry |
| Database dump valid | the dump read line by line: header, only `CREATE TABLE` / `INSERT` with plain values, end marker |
| Files complete | per area, file count and bytes equal the manifest |
| Metadata consistent | manifest, checksum list and the dump's table headers agree |
| Test restore | the dump loaded into isolated `_vt_` tables (never renamed into place, always dropped); row counts compared |
| Backup restorable | CMS version, PHP extensions, disk space, writable folders |

A new backup gets the same report from its creation (the test restore is run by *Verify*). The report is stored with
the backup and shown in *Details*.

## Failure reports

A failed restore records the stage it stopped at, the reason, the stages completed before it, the recovery result
(*Nothing had been changed yet* / *Rolled back* / *Rollback incomplete*), the recovery snapshot and what to do next. It
is shown after the attempt and in *Details*. A failed backup records the stage in its history entry.

Before a restore the preflight also refuses a backup without an active administrator account (nobody could sign in
afterwards), and shows the PHP limits that matter (memory, time limit, upload size: uploads are sent in parts, so
`upload_max_filesize` does not apply).

## What a backup contains

| Part | Source | In the archive |
|---|---|---|
| Database | every table the CMS creates (listed by the `CREATE TABLE` statements in `database/install.sql` and `src/`) | `database/database.sql` |
| Uploaded media | `assets/uploads/` (media library, image sizes, videos, documents, ads, brand images) | `files/uploads/…` |
| Media Trash | `storage/media-trash/` (deleted files still inside their retention period) | `files/media-trash/…` |
| Website defaults | `config/brand.php`, stored as data | `configuration/brand.json` |
| Application files | the website folder without runtime data and secrets (see *Application files*) | `application/…` |
| Environment summary | base URL, timezone, locale, site identity (no credentials) | `configuration/settings.json` |
| Integrity | SHA-256 of every entry; size, mode and time of every file | `integrity/checksums.sha256`, `integrity/inventory.tsv` |

Website identity is recorded in the manifest (`website`): name, title, tagline, description, URL and domain, and
whether the logo, light logo, favicon, social image and site icons are in the backup. A small copy of the favicon
(at most 48 KB, PNG, JPEG, WebP, GIF or ICO) is embedded as a data URI, so the dashboard can show which site a backup
belongs to, even for an imported backup. The logo and favicon files themselves are uploads, so they travel in
`files/uploads/` and are restored with the media.

All settings, SEO configuration, menus, appearance, users (with password hashes), comments, messages and API keys saved in
Settings are database rows, so they are in the dump. **Treat backups as confidential.** Use encryption for any backup that
leaves the server.

Not included:

- `config/config.php` / `config.local.php` / `install.lock`: database credentials are specific to each server. A restored
  site keeps the credentials of the installation it is restored into.
- `storage/` (caches, sessions, logs, other backups, the ffmpeg binary), generated error pages (`errors/*.html`): they
  are rebuilt.
- The backup history itself (tables `backups` and `backup_restores`): a restore must not rewrite the list it restores from.
- Tables of other applications that share the database.
- Server control files (`.htaccess`, `.user.ini`, `web.config`, `index.html`, `.gitkeep`) inside the upload folders, and
  symbolic links anywhere (listed in the manifest under `files.skipped` / `application.skipped`). The application's own
  `.htaccess` files are part of the application files.

The CMS has no separate themes or plugins folder: templates, styles and modules are application files, and their
settings are database rows.

## Archive format (format version 3)

Version 3 adds:
- `application/…`, the application files;
- `integrity/inventory.tsv`, one line per file: size, mode, modification time and entry, compared with the ZIP entry sizes;
- `integrity.installation` and `integrity.signature`;
- `website` (identity);
- `created_by` (id, username, name, role; or the scheduler or restore that made it);
- `contents` (row counts of articles, pages, categories, tags, their links, users, comments, media, menus, redirects,
  web stories, live blogs, revisions, advertisements and settings, plus media, application and total file counts, all
  taken from the backed-up rows);
- `facts`, read inside the same database snapshot: accounts per role, active administrators, stories per status, broken
  links (article-category, article-tag, author, main category) and media references with missing files;
- `database.table_sha256`, the SHA-256 of every table's rows as written to the dump, in primary-key order.

Version 2 added `scope` (`name`, `label`, `parts`, `not_included`) and `secrets` (`policy`: withheld / included-encrypted /
included / none, `keys`: names only) to the manifest. A backup without a database has no `database/database.sql` and
`database.included = false`. The reader rejects anything outside the declared scope. Version 1 archives (no scope) are
read as full backups.

A standard ZIP file:

```
manifest.json                   description of the backup (never encrypted, holds no data)
database/database.sql           the dump
configuration/settings.json     environment summary
configuration/brand.json        website defaults (config/brand.php values)
files/uploads/…                 assets/uploads
files/media-trash/…             storage/media-trash
application/…                   application files (format 3)
integrity/inventory.tsv         "<size>\t<mode>\t<mtime>\t<entry>" for every file (format 3)
integrity/checksums.sha256      "<sha256>  <entry>" for every entry except manifest.json and this file
integrity/password-check        encrypted backups only: a known text, to tell a wrong password from damage
```

### manifest.json

| Key | Meaning |
|---|---|
| `format`, `format_version` | `ridhu-cms-backup`, `3` |
| `backup_id`, `name`, `type` | random id, name, manual / scheduled / pre-restore / pre-update |
| `product`, `cms.name`, `cms.version` | `ridhu-cms`, the CMS name and version (`App\Cms::VERSION`) |
| `created_at`, `timezone` | ISO 8601 time with offset, PHP timezone |
| `site` | name, URL, install profile |
| `website` | name, title, tagline, description, URL, domain, logo / favicon / site icons included, favicon data URI |
| `created_by` | the administrator who made it, or the schedule / restore / command line |
| `contents`, `facts` | counts per content type; roles, statuses, broken links, media references (see above) |
| `application` | included, files, bytes, skipped entries, restore rule |
| `php` | PHP version, required extensions |
| `database` | engine, server version, charset, dump format, file, bytes, sha256, rows per table, applied migrations |
| `components` | per part: description, files, bytes (database: tables, rows) |
| `files` | count, bytes, counts by kind (images, videos, audio, documents, other), skipped entries |
| `encryption` | enabled, method, password-check entry |
| `integrity` | algorithm, checksum list, its SHA-256, number of entries, inventory, installation id, signature |
| `compatibility`, `contains`, `excludes` | human-readable notes |

### Database dump (dump format 1)

Written by `DatabaseDump::export()`, not `mysqldump`, so it works where shell commands are disabled.

- A separate connection runs `START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY`, so every table comes from the same point in time
  while the site keeps working. Each table's row count is checked inside the snapshot.
- Rows are streamed (unbuffered), so memory use stays flat for any table size.
- One statement per line: `CREATE TABLE` (from `SHOW CREATE TABLE`), then `INSERT INTO … VALUES …` batches of about 1 MB.
  Generated columns are skipped. Columns with expression defaults (`DEFAULT CURRENT_TIMESTAMP`) are included.
- The file has a header line `-- ridhu-cms-dump 1`, a `-- table … rows N` line for each table, and ends with `-- end N tables`.

### Encryption

Encryption is optional. It uses AES-256 per entry (WinZip AE-2, via libzip), so 7-Zip and most archivers open the files
with the password. The password has at least 10 characters and is stored nowhere. Without it a backup cannot be restored
(the restore and verify steps refuse to run), and it cannot be recovered. Entry names and the manifest stay readable;
contents do not. Scheduled backups are not encrypted, because their password would have to be stored on the same server.

## Creating a backup

1. One job at a time: an OS file lock (`storage/backups/.lock`) plus a state file.
2. The free disk space is checked against an estimate of the dump plus the archive.
3. The database snapshot is exported.
4. Every file is listed with its SHA-256. Files that change while the archive is written make the archive fail; it is never half-written.
5. The checksums, manifest and ZIP are written into a private work folder.
6. The finished archive is opened again and checked exactly like an uploaded one: structure, manifest, every SHA-256.
7. Only then is it moved into `storage/backups/archives/` under a random name and listed as *Completed · Verified*.

Any failure marks the backup *Failed* and deletes everything it wrote. If the process is killed, the record stays
*running* until its heartbeat is 10 minutes old. Then the next page view, cron run or `tools/backup.php recover` marks it
*Failed (interrupted)* and removes its temporary files. A partial archive is never published.

Progress stages shown in the admin: Preparing database backup, Exporting database, Collecting media files, Generating
checksums, Creating ZIP archive, Verifying archive, Backup completed.

## Importing a backup

*Import backup ZIP* (drag and drop or choose the file) uploads it in chunks; the progress shows the bytes the server
confirmed, the speed and the time left. A lost connection is retried with back-off; an upload interrupted by a reload or
a closed tab continues from the server's last byte when the same file is chosen again (same session). It uploads the file in chunks (each below `post_max_size`, so `upload_max_filesize` does not limit it) into
`storage/backups/incoming/`. The archive is then checked as untrusted input:

- It must be a ZIP whose structure is consistent (`ZipArchive::CHECKCONS`).
- Entry names are rejected for any of these: `..`, absolute paths, drive letters, backslashes, control characters, invalid
  UTF-8, empty path segments, duplicates, names outside the layout above, symbolic links or special files.
- Executable or server control files are rejected anywhere in the upload folders. Every dot-separated part of a name is
  checked, so `shell.php.jpg` is refused. Application entries (`application/…`) may be code, but never anything under
  `config/`, `storage/`, `assets/uploads/`, `.git` or `node_modules`, and never a dump, key or archive. They are only ever
  written by a restore of a backup signed by this installation.
- File inventory (format 3): every file is listed with its size, and each size must match its ZIP entry.
- ZIP bombs: an entry over 10 MB that expands more than 200×, more than 500,000 entries, or a total unpacked size above the
  limit (`backup_max_unpacked_gb`, 50 GB). While unpacking, an entry that is larger than declared is refused.
- The manifest must have the right format, product, format version, required keys and valid table names.
- The checksum list must match the manifest's hash. Every entry is listed exactly once, nothing is extra or missing, the file
  count matches, and every SHA-256 is verified.
- Version: see *Compatibility* below.
- Password: a wrong password is reported as such.
- Restoring needs the PHP extensions, enough free disk space and writable folders.

A rejected file is deleted immediately. An archive whose checksum list is already in the history (the same backup
uploaded twice) is refused, and the existing entry is named. An accepted one is added to the history as *Imported*. An encrypted backup uploaded
without its password is kept as *Not verified*; its checksums are checked when the password is given. The summary (site,
date, CMS version, database engine, tables, rows, files by kind, sizes, encryption, checksums, disk space) is shown before a
restore can start. Importing never changes the site.

## Restoring

The restore dialog first runs every check again (preflight) and shows the same summary next to what it replaces. You then
have to type `RESTORE`. The restore runs in six stages:

1. **Preflight.** Structure, manifest, version, password and every checksum, disk space, extensions and folder permissions.
2. **Recovery snapshot.** A full, verified backup of the current site (type *Before a restore*). If it fails, the restore
   stops before anything is changed.
3. **Staging.** The dump is loaded into `_rs_*` tables. The importer accepts nothing but `CREATE TABLE` and `INSERT` lines for
   the tables listed in the manifest:
   - Values must be plain literals, so no sub-queries.
   - One statement per line; multi-statements are disabled.
   - No `CREATE … SELECT`, `DATA DIRECTORY`, `TABLESPACE` or unusual engines.
   - The end marker must match.

   Row counts are compared with the manifest. Files are unpacked into a staging folder on the same disk as their target,
   and every SHA-256 is checked while writing. Files are written with mode 0644; nothing from a backup is ever executed.
   `config/brand.php` is regenerated from `brand.json`: only scalar values are accepted, and they are written with
   `var_export`. Application files (signed backups only) are unpacked into the private work folder.
4. **Restoration.** The site switches to maintenance mode: every request answers 503 except the backup page and its API.
   - Live foreign keys are dropped, because constraint names are unique per database.
   - One atomic `RENAME TABLE` moves every live table to `_old_*` and every staged table into place.
   - The backup's foreign keys are added with their original names.
   - The folders are swapped with `rename()`; the CMS's own `.htaccess` files are kept.
   - The application files are written as described in *Application files*.
5. **Verification.** Any failure here rolls the restore back.
   - **Database:** the row counts of every table, and the content of every table except `settings` compared row by row
     with the SHA-256 the backup recorded. That covers users, password hashes, roles, relationships, dates, drafts and
     scheduled stories. `settings` is compared by row count, because withheld credentials and this server's address
     are written back.
   - **Relationships and accounts:** links that point to missing records, compared with the backup's own count, and
     accounts per role. The restore also refuses a backup with no active administrator.
   - **Files:** the SHA-256 of every restored media file and application file, every restored folder present and
     readable, and no extra files.
   - **Media links:** every `assets/uploads/` file the database refers to exists (media library, featured images,
     avatars, branding), with no more files missing than in the backup.
   - **The site works:** migrations for an older backup, queries on the core tables, the entry files and a restored
     `config/brand.php` loading, a request to the home page and one to the admin sign-in page.

   The home page request uses cURL when every cURL function it needs can be called, otherwise PHP's http/https
   streams (`allow_url_fopen`). Hosts often disable single functions such as `curl_exec` in `disable_functions`;
   the restore then uses streams. It sends the restore token (passes maintenance mode), waits at most 15 seconds,
   follows up to 3 redirects on the site's own host and never sends the token to another host.
   - A server error (HTTP 5xx) or a PHP error page fails the verification: the restore is rolled back.
   - No HTTP client at all, a timeout, a 4xx answer or no answer: the restore completes with a warning, because every
     other check passed and many hosts cannot request their own address. Open the site to check it.
   The restore log (history → details) records which client was used and its answer, e.g.
   `Home page check (stream): ok - answers HTTP 200`. An unexpected PHP error is logged with its class, file and
   line in the restore log, the activity log (with stage, recovery snapshot and HTTP client) and the PHP error log.
6. **Completion.** Old tables and folders are removed, caches cleared, sitemaps marked for rebuilding, maintenance mode
   turned off, and the history and activity log updated.

The 14 steps of a professional restore map onto these stages:
- **1 Preflight:** file validation, archive integrity, the manifest, and the CMS and environment checks.
- **2 Recovery snapshot.**
- **3 Staging:** extraction into the isolated staging area.
- **4 Restoration:** database restoration, file restoration and configuration reconciliation (kept settings, `brand.php`).
- **5 Verification:** database and file system consistency, and the application integrity checks.
- **6 Completion:** cache and generated-data invalidation, finalization, and the report.

### Restoration report

Every completed restore stores a report (`backup_restores.report`). The success message on the backup page,
*Details → Restores of this backup* and `tools/backup.php restore` all show it:

```
RESTORATION COMPLETED SUCCESSFULLY

Website: The Ridhu Times
Backup ID: 6b861547c7457a89
Restoration date: 2026-11-21T22:38:23+05:30

RESTORED:
✓ Website identity: The Ridhu Times · Independent Journalism | …
✓ Logo and favicon: logo, favicon, light logo, social image, site icons
✓ Database: 70 tables, 881 rows
✓ Articles: 70 (70 published)
✓ Users: 21
✓ Roles and permissions: 2 admin, 19 author
…
✓ Application files: 911 application files: 1 written, 2 removed, 908 unchanged

VERIFICATION:
✓ Database content: 69 tables identical to the backup, row by row (SHA-256); settings: 183 rows
✓ Relationships: … every link points to an existing record
✓ User authentication data: 21 accounts …; usernames, password hashes, roles and status identical to the backup
✓ File integrity: 43 restored media files identical to the backup (SHA-256), none extra
✓ Media links: 8 media references checked: every file exists
✓ Application functionality: Home page answers HTTP 200; admin sign-in page answers HTTP 200 (curl)

Status: SUCCESS
```

Every line comes from the actual result: counts are read from the restored tables, a part that was not restored is
shown as `–` with the reason (*not chosen for this restore*, *not in this backup*, *not installed: the backup was made
by another installation*), and `!` marks a warning (for example, the home page could not be requested from the server
itself).

### Rollback

Before every change to the live site, the restore writes what it is about to do to a journal
(`storage/backups/journal/restore-<id>.json`). If any step fails, `Restore::rollback()` undoes exactly what the journal
lists, in reverse:

- files and folders are put back;
- foreign keys the restore added are removed;
- every table under a live name is moved aside and the `_old_*` tables return in one `RENAME`;
- the original foreign keys are re-created;
- application files are put back from their saved copies, and files the restore added are deleted;
- staging tables and folders are removed and maintenance mode is turned off.

The rollback is then checked, and the failure report records the result (`rollback_check`):
- every table that existed before the swap exists again, with its row count from the start of the maintenance window;
- every foreign key is back;
- every application file matches its SHA-256 from before.

A missing table, foreign key or file counts as an incomplete rollback: the site stays in maintenance mode. Rows that
other requests wrote in the meantime are listed but not treated as failures.

If the process itself dies (killed, server restart, time limit), the OS releases the lock and the journal stays. The next
web request, cron run, *Roll back now* on the backup page, or `php tools/backup.php recover` rolls it back the same way.
Until then the site stays in maintenance mode, so it is never served half-restored. If an automatic rollback fails three
times, the site stays in maintenance mode and the page explains the manual steps (see below).

Changes made to the site *during* a restore (after the snapshot) are replaced by the backup's content: they are in neither.
The recovery snapshot is the state at the moment the restore started.

### Compatibility

- Same CMS version: restored as is.
- Older version of the same major version: allowed with a warning. After the swap the normal migrations (`App\Upgrade`) bring
  the database up to date, the same as a code update.
- Newer CMS version, different major version, newer backup format, or no version: refused with an explanation. A newer
  database cannot be loaded into older code.
- A different database engine (MariaDB ↔ MySQL) gives a warning; the dump uses portable SQL.
- Nothing is skipped silently: an unknown table, file area or statement stops the restore.

When the backup format changes, `Archive::FORMAT_VERSION` increases and the reader keeps explicit support for every older
version it accepts.

## History, protection and retention

The history can be searched by name or `#id` and filtered by type and status. Each backup offers *Details* (manifest,
tables, contents, restores), *Download* (an id-based URL; the readable file name is only in the `Content-Disposition`
header), *Verify*, *Restore* and *Delete*.

A backup cannot be deleted while it is being created or restored, if it is the recovery snapshot of the last restore, or if
it is the latest verified backup made by this site (the last verified recovery point).

*Automatic backups* run from cron, never from the browser. Schedule: off, daily, weekly (weekday), monthly (day 1–28),
or every N hours, at a time of day (site time zone); contents full website or database only. A slot runs once (a failed
attempt is reported, not repeated in the same slot); a schedule that is switched on starts with its next slot.
Retention: keep the newest N automatic backups, optionally remove automatic ones older than N days and keep all backups
under N GB (oldest automatic first). Administrators get a CMS notification (and email, per their notification
preferences) about failures and low storage, or about every automatic backup. Run cron every minute:

```
* * * * * php /path/to/site/tools/cron.php >/dev/null 2>&1
```

Retention removes only older automatic backups (scheduled, before updates, before restores) and never a protected one.
Manual and imported backups are kept until deleted. With *Back up before the CMS updates its database* on, a full backup is
made the first time a new CMS version runs, before its migrations. Cron also removes temporary files older than 24 hours.

Never deleted automatically: manual and imported backups, the latest verified full backup (a newer partial backup is
not a full recovery point), the only verified backup, the recovery snapshot of the last restore.

Settings keys: `backup_schedule`, `backup_time`, `backup_weekday`, `backup_monthday`, `backup_every_hours`,
`backup_scope`, `backup_keep` (7), `backup_max_age_days` (0), `backup_max_storage_gb` (0), `backup_notify` (failures),
`backup_secrets` (withhold), `backup_before_update` (1), `backup_max_unpacked_gb` (50).

## Command line

```
php tools/backup.php list | status
php tools/backup.php create [--name="…"] [--encrypt] [--scope=full|database|files] [--parts=database,uploads,media-trash,configuration,application]
php tools/backup.php verify ID [--quick] | details ID | delete ID
php tools/backup.php import FILE.zip [--name="…"]
php tools/backup.php restore ID --yes [--parts=database] [--keep-env | --take-env] [--trust-application]
php tools/backup.php recover
php tools/backup.php tick
```

Passwords come from the environment variable `RIDHU_BACKUP_PASSWORD` or a prompt without echo, never from arguments.
`restore` prints the restoration report. `--trust-application` installs the application files of a backup that this
installation did not sign; it exists only on the command line.

## Security

- The page and API require an administrator. Other roles get 403, and requests without a session get 401 or a redirect to
  sign-in. Every action is a POST with the CSRF token. Nothing about backups is shown to anyone else.
- Files live in `storage/backups/` (0700 folders, 0600 archives) under random names. Apache is denied by the folder's own
  `.htaccess` and the root `.htaccess`, nginx by `location ~ /(config|src|includes|database|storage|lib|tools)/ { deny all; }`
  (see INSTALL.md), and the PHP development router refuses `storage/` and dot folders. If your server serves `storage/`
  any other way, block it.
- Error details are only returned to administrators. The activity log (*System → Activity Logs*) records each backup,
  download, verification, import, deletion, restore and rollback.

## Manual recovery

Use this if an automatic rollback reported *ROLLBACK INCOMPLETE*:

1. Keep the site in maintenance mode: leave `storage/backups/lock.json` in place.
2. Check `storage/backups/journal/restore-<id>.json` and the database for tables named `_old_*` (the previous site) and
   `_rs_*` (staged).
3. Restore the recovery snapshot listed in the restore history:
   `php tools/backup.php restore <snapshot id> --yes`. If the database is unusable, unpack the snapshot ZIP and load
   `database/database.sql` into an empty database with the `mysql` client, then copy `files/uploads/` to `assets/uploads/`.
4. Remove `storage/backups/lock.json` and the journal.

## Tests

`tools/backup-test.php` is destructive. Run it only in a disposable copy of the site with its own database:

```
php tools/backup-test.php --yes --base=http://127.0.0.1:8188 --user=admin --pass=… [--large]
```

The tests compare each table's contents and schema with plain SELECTs and `information_schema`, and each file's SHA-256,
before and after. They do not rely on the backup code to check itself. Covered:

- full backup and manifest;
- download integrity;
- large database and media (`--large`: about 140k extra rows and a 200 MB file, with `memory_limit=128M`; peak memory
  under 10 MB);
- chunked import over HTTP;
- restore with byte-identical results;
- invalid ZIPs, corrupted and malicious dumps, missing media, wrong password, insufficient disk space;
- backups killed at three stages and restores killed at four points mid-swap, then recovered;
- forced failures at all 11 restore steps plus a real permission failure, each rolled back to an identical site;
- unauthorized access;
- ZIP Slip, symlinks, executables, ZIP bombs, duplicates and injection attempts;
- version compatibility;
- protection and retention;
- `brand.json` code injection;
- database-only, files-only and custom backups and partial restores; format 1 archives and scope rules;
- credentials withheld, kept on restore, carried by encrypted backups; moving a site (address settings kept or taken);
- the verification report (a damaged dump whose checksums are valid fails the test restore);
- a backup without an active administrator; failure reports; scheduling (time, weekday, month day, interval),
  notifications, retention by age and storage; the admin API (scope, report, partial restore, duplicate requests,
  resumable upload);
- restoring without cURL (`curl_exec` disabled, all of cURL disabled, no `allow_url_fopen`), home page timeouts,
  errors and redirects;
- exact-state restore (group 35):
  - every table in the dump and every upload byte for byte in the archive;
  - the archive holds the application files but no credentials, `storage/` or `.git`;
  - the manifest has the identity, counts, inventory and signature;
  - after new articles, categories, tags, users, settings, branding and code changes, the restore brings back the
    identical state and removes everything newer;
  - the original password works again over HTTP and the later one does not, relationships and media links hold, the
    logo is served, and the administrator signs in;
- application code (group 36):
  - a modified archive restores its content but never its code; an explicit request for its code is refused;
  - `--trust-application` installs it, and the signed backup removes it again;
  - `application/` entries in `config/`, `storage/`, `.git`, `uploads/` or `*.sql` are rejected, and so is a size
    that differs from the inventory;
  - a duplicate import is refused;
  - a format 2 backup restores and leaves the code alone;
  - a failure after code was written, and processes killed while saving and after writing code, are all rolled back
    with the rollback check passing.

CI runs the suite on every push. Moving a site to a separately installed copy (installed with
`tools/install-test.php`, then `tools/backup.php import` and `restore`) was checked by hand: every table except
`seo_log` and `settings` was identical, the uploads were identical, and the old site's administrator could sign in.

Not covered by the automated tests: the database server becoming unreachable during a job, the 500,000-entry limit
(only the code path exists), MariaDB, and servers whose
`storage/` and `assets/` are on different disks. That last case uses dot-named staging folders next to the target, which
the code supports.
