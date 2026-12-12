# CMS updates (Admin → System → Updates)

Ridhu CMS installs its own updates from the official GitHub Releases of
[`iamjaydatt2006/ridhu-cms`](https://github.com/iamjaydatt2006/ridhu-cms/releases). Administrators only.

The code is in `src/Update/` (`Checker`, `Releases`, `Package`, `Updater`, `Version`, `Config`, `Markdown`), the page
is `admin/updates.php` with its API `admin/updates-api.php`, migrations are `src/Migrations.php` and
`database/migrations/`.

## Where updates come from

- The source is fixed in the code (`App\Cms::REPOSITORY`). No setting or request can change it. Downloads go over
  HTTPS to GitHub hosts only (`api.github.com`, `github.com`, `objects.githubusercontent.com`,
  `release-assets.githubusercontent.com`, `codeload.github.com`), and every redirect hop is checked.
- A release can be installed when it is published (not a draft), its tag is a version (`vX.Y.Z`), and it has the
  assets `ridhu-cms-vX.Y.Z.zip`, `ridhu-cms-vX.Y.Z.zip.sha256` and `release.json`. Pre-releases are offered only
  on the beta channel. Branches and commits are never installed.
- Versions are compared as semantic versions (`1.10.0` > `1.9.2`, `1.3.0-beta.1` < `1.3.0`). An update is never
  offered or installed when it is not newer than the installed version (no downgrades).
- The installed version has one source: `App\Cms::VERSION` in `src/Cms.php`.

## Checking

- **Automatic:** `tools/cron.php` checks every 6 hours by default (1, 3, 6, 12 or 24 hours in the settings). Without
  a cron job, nothing is checked in the background, and the Updates page says so.
- **Manual:** the "Check again" button, at most once every 30 seconds. One check runs at a time (file lock in
  `storage/updates/`).
- The release list is cached with GitHub's ETag, so an unchanged list costs no rate limit. Rate limits (HTTP
  403/429), downtime and timeouts are shown on the page. After a rate limit, the next check waits for GitHub's reset
  time. Pages never wait for GitHub: they read the result of the last check (setting `update_status`).

## Notifications

When a newer version is known (and notifications are on): a notice on the dashboard ("An updated version of Ridhu CMS
is available."), a badge on *System → Updates*, and on the Updates page the current and latest version, status, last
and next check, the release notes (rendered as safe Markdown: raw HTML is shown as text, and links are http(s)
only) and **Update now**.

## What "Update now" does

Each update is a job in the table `cms_updates`. The page polls it once or twice a second, so the progress shown is
the server's real stage and message, and during the backup it shows the backup's own progress. After a reload, the
page shows the running job again. Closing or reloading the page never stops an update.

**Where it runs.** When the command-line cron job works (a completed `tools/cron.php` tick in the last 150 seconds),
the update is handed to it and starts on its next tick, normally within a minute; the page says it is waiting for
the scheduled task. On the command line no web server can stop, time-limit or signal the process. Without a working
cron job, or when the cron job has not started it within 120 seconds (`Updater::CRON_PICKUP`), the update runs in the
web request instead: the answer goes back to the browser at once, then the server carries on. A job is claimed with
one database update (`status queued → running`), so the cron job and a web request never both run it. The update log
names where it ran (`Running in the scheduled task (command-line PHP …)` or `Running in the web server (PHP …)`).

1. **Requirements.** The release is still published. Its `release.json` is compatible with this server: PHP version,
   extensions, MySQL/MariaDB version, and whether this version may update to it directly (`upgrade_from`). There is
   enough free disk space for the backup and the package. Every file and folder the update writes is writable. The
   site can reach its own address, which is needed for step 8. When the cron job runs the update, the requirements
   are also checked against the PHP the website runs on (its version and extensions, reported by the site), since the
   command-line PHP can be another version.
2. **Backup.** A full backup (database, media, configuration, application code), verified and signed by this
   installation. It is listed under Backup & Restore as "Before an update". The newest verified full backup is never
   deleted by retention.
3. **Download.** The package is downloaded from GitHub. It is kept only if it arrives complete (length checked,
   300 MB cap).
4. **Verify.**
   - The SHA-256 must match the release's `.sha256`.
   - The Ed25519 signature must be valid when `App\Cms::RELEASE_PUBLIC_KEY` is set.
   - The package must match the published `release.json` exactly: every file listed with its hash, nothing more and
     nothing less, and the code version equal to the manifest.
   - These are refused: absolute paths, `..`, backslashes, control characters, links and device files, oversized or
     suspiciously compressed files, and configuration, secrets, dumps or site data inside the package.
5. **Extract.** The files are unpacked into `storage/updates/work/<id>/new` (a folder of this job only), with the
   progress shown per 100 files. Each file's hash is checked while it is written. A write that a signal interrupted
   (EINTR) is retried; a write the filesystem refuses (disk full, quota, permission) stops the update with that cause.
   Afterwards every file is checked again on disk: each listed file present with its hash, and no other file. A
   package that uses one path both as a file and as a folder is refused at step 4.
6. **Maintenance mode.** Visitors get the 503 maintenance page. The Updates and Backup pages, the sign-in page and
   the updater's own checks still get through. Requests that were already running when it started still run the old
   code, so the update waits until they have finished (the database sessions of this account that are busy or ran a
   query in the last 3 seconds; at most 30 seconds) before it writes any file.
7. **Install files.** Only files that differ are written. Each current file is saved first, then each new file is
   written to a temporary name and renamed into place. The files the rollback needs are written last.
8. **Database.** A request to the site runs the **new** version's upgrade steps and migrations, so the new files are
   what runs. It then clears the caches and writes the static error pages.
9. **Verify the installation.** These checks are critical (a failure rolls the update back):
   - the version that runs;
   - the core tables;
   - `config/config.php` unchanged;
   - every written file matches the package;
   - the home page, admin sign-in, an article page (which also checks pretty URLs), web stories and live updates.

   These only give warnings: the sitemap, `robots.txt`, and a media file.
10. **Done.** The version is recorded, maintenance mode is turned off, the temporary files are removed and the
    history row is completed. The page shows "Ridhu CMS has been successfully updated!" with the previous and current
    version, Backup: Verified, Database migrations: Successful and Installation verification: Passed.

Only one update, backup or restore runs at a time. The job is created under a database lock, so simultaneous clicks
create one update.

## What an update never touches

- `config/` (`config.php`, `config.local.php`, `install.lock`, and `brand.php` once it exists). Database
  credentials, SMTP, API keys and push keys live there or in the database, which updates do not replace.
- `storage/` (backups, logs, sessions, caches) and `assets/uploads/`. Only their `.htaccess` / `index.html`
  protection files are kept current.
- `install.php` on an installed site, the generated error pages, and site files such as `robots.txt`, `ads.txt`,
  sitemaps, `favicon.ico` and search-engine verification files. These are added only when missing.
- `.htaccess` is merged: the package's rules, with this server's cPanel-generated blocks and canonical-host block
  kept, the same as `tools/deploy/cpanel-deploy.sh`. Other hand-made changes to `.htaccess` are replaced. The old file
  is in the pre-update backup.
- Unknown files are never deleted. A file is removed only when the previous update installed it, the new version no
  longer has it, and nobody changed it since (`storage/updates/installed.json`).

## Failures and rollback

- **Before the files change** (requirements, backup, download, verification, extraction): the update stops, and
  nothing on the site has changed.
- **After the files changed:** every saved file is put back and checked against its earlier hash. If the migrations
  had started, the database is restored from the pre-update backup (Backup & Restore, database part, which takes its
  own safety snapshot first), and tables created by the failed migrations are removed. Then maintenance mode is
  turned off.
- **A process that dies mid-update** (server restart, PHP killed) leaves its lock state and journal. Maintenance
  stays on, and the next request (or the cron job, or "Roll back now") rolls the update back the same way. After 3
  failed attempts, the site stays in maintenance mode and the page asks for the pre-update backup to be restored in
  Backup & Restore.
- `cms_updates` is not part of database backups, so the record of a failed update survives the restore.
- **Leftovers:** when no update, backup or restore holds the lock, the cron job and the Updates page remove work
  folders of jobs that are no longer queued or running and release-asset downloads older than an hour
  (`Updater::sweep()`, only below `storage/updates/work` and `storage/updates/tmp`). The pre-update backups follow the
  backup retention (`backup_keep`, 7 of each automatic type by default); `installed.json` is kept.
- Error messages never show server paths or credentials. Details go to the update log on the page and to the PHP
  error log.

## Settings

| Setting | Default | Notes |
| --- | --- | --- |
| Check automatically | on | from the cron job |
| Check every | 6 hours | 1, 3, 6, 12 or 24 |
| Release channel | stable | beta also offers pre-releases |
| Install automatically | never | security releases only, patch, or minor + patch; never a major version, never a beta, never a version whose last attempt failed |
| Notices on the dashboard and in the menu | on | |

Not optional: the backup, maintenance mode, checksum and signature checks, package validation and automatic
rollback.

## Database migrations

The changes before 1.3 are the flag-guarded steps of `App\Upgrade` (the baseline). After them, `App\Migrations` runs
`database/migrations/YYYYMMDDNNNN_short_name.php` once each, in name order, and records them in `schema_migrations`
(name, batch, checksum, status, duration, error):

```php
<?php
declare(strict_types=1);
return [
    'description' => 'Author profile fields',
    'up' => static function (): void {
        // additive and idempotent: check before adding a column or table
        App\Database::execute('ALTER TABLE users ADD COLUMN …');
    },
];
```

The rules:

- Migrations are additive and can run twice safely.
- No `DROP` or `TRUNCATE` of tables that hold site data.
- No down migrations: a failed update is undone by restoring the pre-update backup.
- The first failing migration stops the run, and it is retried on the next run.

Migrations also run on the first request after files are uploaded by hand (FTP, cPanel Git).

## Publishing a release

1. Set `App\Cms::VERSION`, add the `CHANGELOG.md` section, commit.
2. Tag `vX.Y.Z` and push the tag.

CI then builds the package (`tools/package.sh`), checks it, installs it on a clean database and publishes the GitHub
Release with these assets:

- `ridhu-cms-vX.Y.Z.zip`
- `ridhu-cms-vX.Y.Z.zip.sha256`
- `release.json`
- `.zip.sig`, when the `RELEASE_SIGNING_KEY` secret is set

The release notes are the version's CHANGELOG section. An existing release is never replaced. `release.json`
(`tools/release-manifest.php`) has these fields: `name`, `version`, `tag`, `channel`, `security`, `requires` (PHP,
extensions, MySQL, MariaDB), `upgrade_from`, `migration`, `commit`, `built_at`, `unpacked_bytes`, and `files` (the
SHA-256 of every file). To mark a security release, set `RELEASE_SECURITY=1`. To limit direct upgrades, set
`RELEASE_UPGRADE_FROM='>=1.2.0'`.

**Signing.** Releases are signed from 1.4.2 on. The release workflow signs
`ridhu-cms-release:<sha256>:<zip name>` with the Ed25519 secret key in the repository secret `RELEASE_SIGNING_KEY`
(`tools/package.sh`, tag builds only) and attaches the `.zip.sig`. Every installation checks it against
`App\Cms::RELEASE_PUBLIC_KEY`, the public half, which ships in the code.

- A site checks updates against the key it already has. Sites on 1.4.1 or older have no key, so they install 1.4.2
  with the SHA-256 check only. From 1.4.2 on, a package without a valid signature is refused before anything changes.
- Keep an offline copy of the secret key. If it is lost, signed sites refuse every new package and must be updated
  by replacing the files by hand once (with a release that carries a new public key).
- To replace the key: publish one release, signed with the old key, that carries the new public key in
  `App\Cms::RELEASE_PUBLIC_KEY`; then change `RELEASE_SIGNING_KEY` to the new secret key before the next release.
- To create a key pair (the secret key goes only into the repository secret and the offline copy):
  `php -r '$k = sodium_crypto_sign_keypair(); echo bin2hex(sodium_crypto_sign_secretkey($k)), "\n", bin2hex(sodium_crypto_sign_publickey($k)), "\n";'`
- `tools/update-test.php` signs its test packages with a throwaway key made for each run, and checks that unsigned
  packages and packages signed with another key are refused.

## Hosting requirements and limits

- Shared hosting works: no root, SSH, Composer or shell commands are used.
- The web server must be able to write the website folder. The requirements check names any file or folder it
  cannot write.
- PHP needs `zip`, `json` and cURL or `allow_url_fopen`.
- The site must be able to reach its own address, because the new version's migrations run in a request to the site.
  If a host blocks this, the update stops at the requirements check and nothing changes.
- Free disk space is needed for the backup plus about three times the package size.
- A command-line cron job every minute is recommended ([HOSTINGER_CRON_SETUP.md](../HOSTINGER_CRON_SETUP.md)): the
  update then runs outside the web server. LiteSpeed's PHP installs signal handlers without `SA_RESTART`, so in a
  web request a signal can interrupt a file write half-way; this is how the 1.10.1 update failed on Hostinger
  ("Could not write src/ImageEngine.php while unpacking"). Interrupted writes are retried either way.
- Without the cron job, long updates need `max_execution_time` to be adjustable (`set_time_limit`) and the web
  server to keep running a request after the browser disconnects: PHP-FPM, LiteSpeed and Apache with mod_php do.
- With `opcache.validate_timestamps=0`, the updater resets OPcache through a request to the site after the files
  change. Automatic installs from the cron job run in the CLI, where OPcache is separate.
- A process killed during the few seconds the files are replaced can leave mixed files until the next request rolls
  them back. That rollback code is written last, so until then it is the old, consistent version.

## Tests

`php tools/update-test.php --yes` (add `--only=a,b` or `--keep`) builds a disposable copy of the working tree in
`/tmp` with its own database cloned from the dev database on 127.0.0.1:3307. It also starts a fake GitHub API and
builds packages of newer versions. Then it runs the scenarios over HTTP as an administrator:

- update checks: no update; drafts, pre-releases and non-version tags ignored; ETag; the beta channel;
- GitHub down, rate limit;
- patch, minor and major updates; cron does not install a major version; an automatic minor install;
- invalid packages (path traversal, a shipped `config/config.php`), checksum mismatch;
- low disk space, a missing extension, unwritable folders;
- failures during the backup, download (cut off), extraction, migration, file installation and verification;
- browser disconnect, three simultaneous starts, a process killed after the files changed;
- a request still running when maintenance mode starts (the files wait for it);
- the update handed to the cron job and run there, a second start while it waits, and the web request taking over a
  job the cron job did not start;
- the maintenance page during the update, the success page, the CSRF/token/sign-in checks, a browser run of the page
  (`tools/a11y/updates-ui.mjs`).

Each failure scenario checks the following:

- every site file is byte-identical to before;
- content rows, credentials and API keys are unchanged;
- no lock or maintenance mode is left behind;
- the message names no server path.

`php tools/update-package-test.php --yes` runs in an installed test copy without the network: path conflicts,
traversal and links in a package; extraction into nested folders, over a file already in the way, against a folder in
the way, with writes interrupted half-way (as on Hostinger); files missing, altered or added after unpacking; the
check against the website's PHP; the leftover sweep; and the hand-over rules. `tools/infrastructure-test.php` covers
the write layer (`App\Infrastructure\Fs`) with short, stalled, interrupted and refused writes. Both run in CI.

Fault switches (`storage/updates/test-faults.json`) exist only when the copy's config sets `update.test_mode`. They
are used for the faults a dev machine cannot produce for real: disk full, missing extension, backup, extraction or
write errors, a killed process.
