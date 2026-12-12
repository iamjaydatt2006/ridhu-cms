# Changelog

This project follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased]

## [1.10.5] - 2026-12-12

Sitemaps say `noindex, follow`; the page cache reports what it did (`HIT`, `STALE`, `MISS`, `BYPASS`) and no longer
stores a page as fresh when its content changed during the render. Every image has a real alt text, story pages use the
site's full width, and Admin → Reliability is reorganised for every screen size.

### Changed

- **Sitemaps send `X-Robots-Tag: noindex, follow`** (was `noindex`) on every sitemap answer: the index, the section, news
  and image files, the stylesheet and a missing sitemap, for GET and HEAD, generated or served from the file. One value in
  one place (`SitemapFast::ROBOTS`), so a response never carries two.
- **`X-Ridhu-Cache` says what really happened.** An expired page handed out while another request rebuilds it is now
  `STALE` (it said `HIT`). A cacheable page rendered for one visitor (signed in, a preview, a flash message) says `BYPASS`
  (it had no header). The view of a story served as the previous copy is still counted.
- **Cached HTML without a session sends `Cache-Control: private, no-cache`** (it sent none, so a shared cache could keep a
  page with a form token). Pages with a session keep PHP's `no-store`.

- **Admin → Reliability is organised and responsive:** a summary row (overall state, database answer time, page
  cache hit ratio, server errors, last cron tick, jobs that need attention; each links to its section), section links,
  label / value lists instead of long run-on lines and two-column tables, the detailed tables (requests by kind,
  unknown addresses, crawlers, per hour, slow statements, recent ticks, latest jobs) in collapsible blocks, every
  table as stacked cards on phones, long SQL and paths wrapping instead of widening the page, and "Why the whole
  cache was emptied" on its own line. No reading, action or permission changed.

### Fixed

- **A page could be stored as fresh with content from before an edit**: when a story or a setting was saved while the page
  was rendering, the copy was stored under the new generation. It now keeps the generation its render started under.
- **Two cache flushes at the same moment could count as one** (read and write of `pages/generation` were not under one
  lock; in a test, 20 processes flushing 200 times each moved it by 65 instead of 4,000). The next request could then accept
  a page rendered between the two changes. The generation now moves under a lock and is renamed into place.
- **Images without alt text** (site audits such as Ahrefs reported them): story thumbnails on every card and list
  (home, categories, tags, authors, search, archive, related and sidebar stories, live blogs, category cards), Web
  Stories covers, author pictures, the navigation logo and story-text images had `alt=""` or, for story-text images
  without an alt, HTMLPurifier's default: the file name. Now, without anything stored changing:
  - a story's picture is described by the editor's Image alt text, else by its headline (`card_image_alt`); card
    image links stay `aria-hidden` and out of the tab order, so screen readers do not read it twice;
  - pictures in story and page text: the editor's alt, else the figure's caption, else the headline or page title,
    with "(image 2)", "(image 3)" for further pictures so no two share a description (`Html::fillAlt`; the
    sanitiser no longer writes file names, `Attr.DefaultImageAlt`);
  - Web Story slides: the editor's alt, else the slide's heading, else the story title and slide number; images
    marked decorative keep `alt=""` (`StoryAmp::slideAlt`);
  - author pictures carry the person's name, logos the site name, live-update pictures their caption or heading,
    video thumbnails the video title. Error-page illustrations stay decorative (`alt=""`).
- **Story pages were narrower than the home page** (≈ 977 px against ≈ 1182 px at 1920 px): a 1136 px cap on the
  story grid. Story pages, and static pages, now use the one site frame (`.wrap`) like the header, home, lists and
  footer; the story column and the sidebar fill it. The story text keeps its reading measure inside the column
  (`--ty-measure`, 804 px, in `typography.css`, the same token as the editor's text column).

### Tests

- `tools/image-alt-test.php` (new, in CI after the seeded live blog and web story): every image in the
  server-rendered HTML of every page kind has a real alt text (not empty, not a file name or address).
- `tools/a11y/article-layout.mjs`: the story layout spans the header's frame and has the same outer edges as the home
  page at every width from 992 px (it used to assert a 1200 px maximum).
- `tools/reliability-test.php`: one `X-Robots-Tag: noindex, follow` on every sitemap (GET and HEAD, generated and from
  the file); `STALE`, `MISS` and `HIT` around an expired page; `BYPASS` for a signed-in administrator; a
  `Sec-Purpose: prefetch` request gets the normal 200; the `Cache-Control` of cached pages; a change during a render;
  12 processes flushing at once. The concurrent page-write check now counts writers 10 and 11 (it failed about one
  run in six when one of them wrote last).

### Documentation

- `docs/ERRORS.md`: the `503` with `cf-speculation-refused` comes from Cloudflare Speed Brain refusing a prefetch it has
  not cached, never from the site; how to turn it off, and why *Cache Everything* must not be used for HTML.

## [1.10.4] - 2026-12-12

Fixes from the first production run of 1.10.3 (a reinstall followed by a backup import).

### Fixed

- **The cron job logged a refused database login every minute while the site was being reinstalled**
  (`Access denied for user 'root'@'127.0.0.1'`): without `config/config.php` the command line fell back to the sample
  configuration. `tools/cron.php` now ends with exit code 0 and a short note until the installer has written the
  configuration.
- **Tables restored from a MySQL 8 dump kept `utf8mb4_0900_ai_ci`** on MariaDB 11.4+ (which accepts it), next to the
  CMS's `utf8mb4_unicode_ci`, so comparisons between them could fail with "Illegal mix of collations" (seen on the
  push tables after an import). A restore or import now gives the CMS's own tables its collation
  (`DbCompat::normalizeCollation`), and the cron job converts tables that already differ, at most once an hour and
  only when a verified database backup of the last 24 hours exists (`DbCompat::convertCollation`, shared with
  `tools/db-collation.php --fix`). Admin → Hosting & Server says so.

## [1.10.3] - 2026-12-12

Updates no longer fail on Hostinger when a file write is interrupted, run outside the web server when a cron job
works, and prove every unpacked file before anything on the site changes. Every page has one address, and
canonicals, redirects and sitemaps agree on it, also in a subfolder.

This release also contains everything in 1.10.2, which was tagged but not published (its release build stopped at
a test that compared per-server settings; the test is fixed).

**Upgrading from 1.10.1 or earlier on Hostinger (LiteSpeed):** the update is unpacked by the updater of the
version you have installed. If it stops with "Could not write … while unpacking", start it again (the interruption
is random), or update by hand (README, "To update by hand"). From 1.10.3 on, interrupted writes are retried, and with
a command-line cron job the update runs outside the web server.

### Fixed

- **The 1.10.1 update failed while unpacking** ("Could not write src/ImageEngine.php … fwrite failed: unlink(…): No
  such file or directory"). The update ran in a LiteSpeed web request after the answer was sent. LiteSpeed's PHP
  installs its SIGPIPE and SIGUSR1 handlers without `SA_RESTART` (`sapi/litespeed/lsapilib.c`), so a signal stops a
  file write half-way on a filesystem that can be interrupted (EINTR). PHP 8.3 reports every failed write with a
  notice except EINTR, which `fwrite()` returns as `false` with nothing written. `Fs::writeAll()` treated that as
  fatal, and the message showed an earlier, unrelated warning (the retry's own `unlink()` of the half-written file).
  - Interrupted writes are retried with the same bound as stalled ones; a write refused with an error (full disk,
    quota, I/O, permission) still fails at once and names that error.
  - Every write of the update, backup and restore code goes through that one path: `Fs::copyVerified()` streams
    through `writeAll()` instead of `copy()` (which reports a failed write without a cause), `Fs::putFile()` instead
    of `file_put_contents()`; `rename()`, `mkdir()` and `unlink()` are retried when interrupted (`Fs::move()`,
    `Fs::remove()`, `Fs::ensureDir()`). The rollback copies, the file installation and the rollback itself used
    `copy()`, so an interruption there could also stop an update or a rollback.
  - Each method clears PHP's last error before its own calls, so a message never shows an earlier warning.
- **Pages answered 500 for a moment during an update** ("Call to undefined method App\Theme::fontLink()", three tag
  pages while updating from 1.9.4 to 1.10.0). Requests that passed the maintenance check just before it was switched
  on kept running the old code while the new files were written. The updater now waits for them (the database
  sessions of this account that are busy or ran a query in the last 3 s; at most 30 s) before writing any file.
- **A second runner could fail a running update:** `Updater::run()` checked "queued" and then took the lock, and a
  runner that lost the lock marked the job failed. A job is now claimed with one `UPDATE … WHERE status = 'queued'`.
- **Cron-installed updates checked the command-line PHP** instead of the website's: the requirements are now also
  checked against the PHP version and extensions the site reports.
- **Pages answered at two addresses, and canonicals did not match them.** `/web-stories/tag/x` and
  `/web-stories/tag/x/` (also Web Stories categories, `/gallery/x`, `/page/x`, `/live/x/`, `/author/x`, `/search/`,
  `/sitemap`) all answered 200, and the Web Stories category and tag lists named the slash form as their canonical.
  Every route now has one preferred form, kept in one table (`App\Url::preferred`): listing folders end with a slash
  (`/article/`, `/category/`, `/tag/`, `/live/`, `/author/`, `/web-stories/`, `/sitemap/`), single pages do not
  (`/article/x`, `/tag/x`, `/web-stories/x`, `/web-stories/tag/x`, `/gallery/x`, `/page/x`, `/search`), author
  profiles keep theirs (`/author/x/`), as they were published. The other form answers one 301 to it with the query
  string unchanged, and every canonical, `og:url` and sitemap address uses it.
- **Redirects left a site installed in a subfolder.** Every `.htaccess` redirect went to the domain root (`/$1/`,
  `/web-stories/`, `/author/`, `/about-us.php`, duplicate slashes), and the base address detected without a configured
  Site URL had no folder. `.htaccess` now finds the folder it is in (`RIDHU_BASE`) and redirects inside it, the base
  address includes the installation folder (from the server's document root, never from request headers), and its
  scheme trusts forwarded headers only from a trusted proxy (`app.trusted_proxies`).
- **A wrong host and a wrong slash took two redirects:** the https / host rules (also the block written by
  `tools/deploy/cpanel-deploy.sh`, and the one an update keeps on the server) now go straight to the preferred address.
- **The installation folder could be doubled or lost in absolute URLs:** `Seo::abs()` prefixed the folder to a path
  that already held it (`/cms/cms/...`), and a development base URL re-pointed at the real domain lost it.
- **A second canonical from custom `<head>` code** (Settings → Integrations): saving one is refused, and canonical
  tags in code saved earlier are left out of the page.
- **Error pages of a subfolder install** pointed at the domain root; the CMS now writes the folder into the
  `ErrorDocument` paths (first request, and every update keeps them).

### Changed

- **One page width for the whole site:** every public page, the sign-in pages and the installer use the shared frame
  (`--wrap`, alias `--site-max`); author profiles sit in it with a readable bio width. Story pages keep their reading
  width (1136 px above 1200 px). Unused selectors (the media picker and slide editor of earlier versions, the
  Appearance header layouts, the footer newsletter and others) and comments about the removed Appearance page are
  removed from `site.css`, `admin.css` and `auth.css`; content classes stored stories can use are kept.
- **Where an update runs:** with a working command-line cron job (a completed tick in the last 150 s), "Update now"
  hands the update to it (normally within a minute); there no web server can stop, time-limit or signal the process.
  Without one, or when the cron job has not started it within 120 s, the web request runs it as before. The update log
  says where it ran.
- **Extraction is proved:** after unpacking, every file is checked on disk against the release (present, SHA-256, and
  no extra file) before maintenance mode starts; progress is shown per 100 files. A package using one path as a file
  and as a folder is refused.
- **Leftovers are removed:** `Updater::sweep()` (cron and the Updates page, never while a job holds the lock) removes
  work folders of finished or unknown jobs and release-asset downloads older than an hour. `Paths::rmTree()` reports
  whether the folder is gone.

### Tests

- `tools/update-package-test.php` (new, in CI on every database of the matrix): package path conflicts, traversal and
  links; extraction into nested folders, over a file or against a folder in the way, with interrupted writes; files
  missing, altered or added afterwards; the website PHP check; the sweep; the hand-over rules.
- `tools/infrastructure-test.php` (now in CI on PHP 8.1 to 8.5): interrupted and refused writes, copies, whole-file
  writes, moves, deletes and folders, with each failure naming its own cause.
- `tools/update-test.php`: a request held open across the maintenance switch; the update run by the cron job; a
  second start while it waits; the web request taking over a job the cron job did not start.
- `tools/canonical-test.php` (new, in CI on the development server with a live blog and a web story, on Apache at the
  domain root and on Apache in a subfolder): one self-referencing canonical per page of every route type, `og:url`,
  one 301 per wrong slash with the query unchanged, no chains or loops, `/index.php`, duplicate slashes, sitemap
  addresses, a forged Host header.
- `tools/url-test.php` (new, in CI on PHP 8.1 to 8.5): the preferred form of every route, routes at a domain root, in
  a subfolder and in a nested folder.

## [1.10.2] - 2026-12-12

Fewer requests reach the database after an edit, and a failing upgrade step no longer slows every request.

### Fixed

- **Every publish emptied the whole page cache.** `SitemapStore::dirty()`, called on each publish, edit, scheduled
  publication and upload, ran `Cache::forgetHome()`, which also flushes every cached page. The pages a change affects
  are already dropped by the write itself (`Database::afterWrite`, `StoryInvalidation` for a story), so the global flush
  only sent readers' requests back to PHP and the database, the load that produces 503s on shared hosting. It now
  drops the home data caches only (`Cache::dropHomeData()`); one publish drops only that story's pages.
- **A failing upgrade step re-ran on every request.** Until every step succeeded, each request ran all steps and the
  migrations under a named lock (other requests waited for it while holding a database connection) and flushed the
  page cache each time. A failed run is now retried after 120 seconds (`upgrade_failed_signature`,
  `upgrade_failed_at`), and the upgrade flush happens once per code version (`upgrade_flushed_signature`).
- **The Hindi demo content step failed on new installs** (`Unknown column 'version'`): it ran before the migration that
  adds `pages.version`. It now runs after the migrations.
- **Broken links in the demo content:** `/contact-us`, `/cookie-policy` and `/disclaimer` returned 404; they point to the
  `.php` addresses the site serves.
- **`tools/reliability-test.php` failed one check when run on its own** on a site with no backup yet: the restore-lock
  check could not create `storage/backups/lock.json`, and its FAIL line was discarded with the page-cache output
  buffer. The test creates the folder and reports after closing the buffer.

## [1.10.1] - 2026-12-12

Public lists no longer repeat or skip stories from one page to the next, and every list pages the same way.

### Fixed

- **Load More repeated stories.** Every public list appended the next page in the browser (`?partial=1`). Only `/article/`
  cards carried the id the script used to skip duplicates, so category, tag, author and search lists appended repeated
  stories; when a story was published between two loads the offsets moved by one and the boundary story appeared twice;
  and the numbered pager came back under a list that already held page 2 and later. Load More is removed from every
  public list (`load_more()`, `feed_partial()`, the script in `assets/js/main.js` and its styles). Lists use the numbered
  pages: plain links that work without JavaScript and can be crawled. Load more for live-blog updates, comment replies
  and the admin media picker is unchanged.
- **Search and Web Stories repeated their last page** under any higher page number (`/search?q=x&page=99`), and
  `/search` did not redirect `?page=1`. A page past the end now answers 404 and `?page=1` answers 301, as on every
  other list.
- **`/article/` showed the featured stories twice on page 1**, in the Featured block and again in the list. The block is
  removed; featured stories keep their Featured label in the list.

- **Two advertisement banners in a row.** On the home page the banner "above web stories" was shown when there were no
  web stories, directly above the footer banner (with an empty block between them). The same pattern existed elsewhere:
  "between sections" banners after the last section, the second home sidebar box with no widget between the two boxes,
  "below the photo" on stories without a photo (right under the banner below the headline), the banner above a story
  right under the header banner, the banner below the navigation right above the header banner when no ticker separates
  them, and sidebar banners stacked on each other or above the footer banner. An advertisement tied to a part of the
  page is now shown only when that part is, and a banner is left out when nothing would separate it from another.
  `App\Integrations\Render::ad()` shows a placement once per page (in-article units, repeated on purpose, excepted);
  `ad_shown()` / `ad_available()` let templates check a neighbouring placement. No change to AdSense, custom ads,
  tracking or device targeting; no extra query or script. `tools/ads-test.php` (new, in CI) switches on every placement
  and checks every page type.

### Changed

- **One pagination engine:** `App\Pagination` (`src/Pagination.php`) computes the page count, offset and shown range
  for every list (the admin lists use the same arithmetic) and guards the address (`?page=1` 301; malformed or past
  the end 404). `$pg->nav()` is the one pagination block (summary and numbered links) of every public list, which
  replaces ten copies of the same calculation. Every listed item carries `data-key`, so the ids shown can be compared.

### Verified

Production, before the fix (read-only requests): freshly rendered pages of `/article/` (1–3), `/category/city`
(1–3), `/tag/supreme-court` (1–2) and an author (1–2) share no story; the duplicates came from the layers above, not
from the SQL. `tools/pagination-test.php` (new, in CI on every database of the matrix) walks every page of every list
against a fixture with tied publication times and checks that each eligible story is listed exactly once, in order;
that "?page=1" answers 301 and malformed or out-of-range pages 404; that there is no Load More; and that the page cache
follows story changes. No database change.

## [1.10.0] - 2026-12-12

A simpler admin panel. Three features were removed completely and the sidebar was regrouped. No content, account or
setting was deleted, and no table was dropped.

### Removed

- **Error log management.** The *Error log*, *Application errors* and *HTTP status checks* tabs of *Error Pages*, the
  *Activity Logs* tab of *System*, the *SEO Activity Logs* tab of *SEO* and the error panels of *Reliability*. The database
  error log (`error_log_entries`: a row on every 4xx/5xx, the hourly re-check, retention and limits) is no longer written,
  which also removes a database write from every error response. **Kept:** PHP error reporting, `AppErrors` records with
  reference codes (`storage/logs/app-errors.log`, shown on the 500 page), PHP's `error_log`, the error counts in *System
  Health* and *Reliability*, the security-probe blocker and its *Security events* tab, and the `seo_log` audit trail (written,
  pruned after 90 days, no screen). `tools/http-status-check.php` stays as a command-line tool.
- **Appearance** (header layout, homepage sections, footer columns, typography, page width, theme colours, draft, preview,
  publish and undo). The site renders its default design: layout, fonts and footer titles are fixed in the templates. Branding
  (name, logo, tagline, icon, brand colours, footer colour, credits) stays in *Site Settings*. The footer newsletter form,
  which could only be switched on in Appearance, is removed with `newsletter.php`.
- **SEO Analyzer** (scores, the live panel in the article editor, reports, history, its API, `src/Analyzer/`) and the **SEO
  Audit** dashboard with its daily site-crawl cron step. `tools/site-crawl.php` stays for the command line and CI.
- Unused code: `Settings::overlay()`, `Articles::byIds()`, the `?ap_preview=` robots rule and about 120 lines of admin CSS.

### Kept

Meta titles and descriptions, canonical URLs, Open Graph and Twitter cards, XML sitemaps, robots.txt management, JSON-LD
(NewsArticle, breadcrumbs), indexing controls, the redirect manager, the Structured Data page, and the SEO fields and
editorial SEO checks of the article editor.

### Changed

- **Sidebar:** groups Main, News, Engagement, Media, People, SEO, Website, System. *Pages* moved to News; Media is one item
  (library, galleries, trash and settings are its tabs); SEO has three items (SEO & Sitemaps, Redirects, Structured Data);
  *Navigation* is now *Menus*; *Cache Management* is a tab of *System Health*.
- **The permission `appearance` is now `menus`** ("Menus"). Migration `202612120001_menus_permission` renames it in the
  saved role permissions, so roles that could edit the menus still can.

### Testing

- `tools/test-env.sh` and `tools/test-env.conf`: one test environment with one fixed port per service (website 8099,
  MariaDB 3306, MySQL 3307, fake SMTP 2526). It serves an isolated copy of the working tree, so restore and backup tests
  can no longer change the developer's files, and can run any suite on MariaDB, MySQL or both in turn. `tools/ports-check.sh`
  lists every workflow line that uses another port; the workflows move to the assigned ports in the next release.
- `tools/admin-routes-test.php` (CI): sign-in, every sidebar link, removed routes answer 404, authorization and the
  permission migration.

### Upgrade

1. Take a backup (*Admin → Backup & Restore*), then update from *Admin → Updates* or upload the ZIP over the old files
   (keep `config/`, `storage/` and `assets/uploads/`).
2. The migration runs on the first request. No table or row is dropped.
3. Stored `ap_*` and `appearance_*` settings stay in the `settings` table and are ignored. The footer column titles are now
   "Editorial & Newsroom", "Important Categories" and "Contact & Support", and the copyright line is
   "© year site name. All rights reserved.".
4. Optional clean-up after the backup (never run automatically): `DROP TABLE seo_reports, error_log_entries;` and
   `DELETE FROM settings WHERE setting_key LIKE 'ap\_%' OR setting_key LIKE 'appearance\_%';`
5. Rollback: restore the pre-update backup. The migration only rewrites the one `role_permissions` setting.

## [1.9.4] - 2026-12-10

Centralized the update/backup/restore filesystem layer in `App\Infrastructure\Fs` and
`App\Infrastructure\Storage` so every update, backup, restore, install and standalone-DB path
shares one checked implementation instead of its own copy. Before this release there were
three separate copies of the write-all loop (archive extraction, database dump, standalone
migration) plus unchecked single-`fwrite()` writers in the journal, installed-record, lock
state, sitemap manifest and Http download paths, and ad-hoc `mkdir`/`copy`/`rename` calls
whose failures were silent or mislabelled. Now:

- `Fs::writeAll()` is the only write loop (partial writes retried with backoff, a permanent
  stall fails bounded instead of hanging). `Fs::putFile()` proves the byte count before a
  file is trusted; `Fs::putAtomic()`/`putJson()` write to a temp file and rename, so readers
  never see a half-written journal, lock state, installed record or manifest.
- `Fs::copyVerified()` (SHA-256 + size proof after copying) and `Fs::copyAtomic()` (copy to a
  temp file in the destination folder, then rename — the previous file survives a failed
  copy) replace every raw `copy()` in the updater and restore engine. Notably,
  `Restore::applyApplication()` previously deployed application files with a bare `copy()`
  and no verification; rollback copies in the restore engine are verified too, and control
  files (`journal.json`, `backup.json`, …) now raise an error instead of silently proceeding.
- `Fs::ensureDir()` reports the real filesystem error (`mkdir` errno) instead of a generic
  failure, and extraction errors name both the entry and the cause. `Fs::inside()` guards
  recursive deletes so a backup area can never delete outside its folder.
- `Storage` gives the diagnostics one home: `free()` (honouring the legacy test override),
  `info()`, `fits()` (space checks that quote both numbers), and `probe()` — a write/readback
  test in the target folder, which sees per-account quotas and inode limits that
  `disk_free_space()` cannot. The updater's requirements stage and the backup validator use
  these instead of byte-count-only checks.

The update state machine, backup engine, restore engine and their journals are unchanged in
behaviour — this is the reliability layer underneath them, not a rewrite. Verified locally:
new `tools/infrastructure-test.php` (29 checks, including the stalled-write reproduction of
the 1.9.0 extraction failure), backup-test 342/342, update-test 224/224, lint clean on all
tracked files. No database changes, no migrations.

**Sites still on 1.9.0:** the installed (old) extractor still runs the extract stage, so
update directly to 1.9.4 would fail the same way until it is replaced. Replace exactly two
files on the site with the ones from this release (checksum-verified):
`src/Infrastructure/Fs.php` (new folder — the extractor delegates to it) and
`src/Backup/Archive.php`. Then retry *Admin → System → Updates*. The alternative remains a
manual install: extract `ridhu-cms-v1.9.4.zip` over the site keeping `config/`, `storage/`
and `assets/uploads/`, and delete `install.php`. **Sites on 1.9.1/1.9.2/1.9.3 update to 1.9.4
directly by one-click.**

## [1.9.3] - 2026-12-10

Hardened follow-up to 1.9.2's extraction fix. Two facts from the field shaped it: an update's
requirements and extract stages always run under the *installed* code (the new version's code only
takes over after the apply stage), so 1.9.2 alone cannot repair a 1.9.0 site whose old extractor
is the one failing; and that old extractor reported any short write as "The disk is full" without
naming the file. Extraction write failures now name the entry, and `Package::extract()` retries a
write-side failure once on a fresh destination (a checksum mismatch is never retried — that means
corrupt data). The remaining single-call writers in the update/install paths check their byte
counts before renaming: the update journal, the merged `.htaccess` staging write, the
installed-file record (`storage/updates/installed.json`), and the installer's pre-install backup
dump (`InstallDb::backup()` now loops with bounded retries like `Archive::writeAll()`). The
updater's `copy()` deployment paths already verified each file's SHA-256 after copying, so a short
copy aborts the update instead of deploying a corrupt file; that behaviour is unchanged.

**Sites still on 1.9.0:** their installed extractor is the failing stage, so one-click updates to
1.9.2/1.9.3 fail identically until it is replaced. Replace only `src/Backup/Archive.php` on the
site with the file from this release (checksum-verified), then retry *Admin → System → Updates* —
the patched extractor retries short writes and names the entry on failure. The alternative is a
manual install: extract `ridhu-cms-v1.9.3.zip` over the site keeping `config/`, `storage/` and
`assets/uploads/`, and delete `install.php`. Sites already on 1.9.2 update to 1.9.3 directly by
one-click. No database changes, no migrations (the 1.9.1 index migrations remain
additive/idempotent). Rollback: put the previous files back.

### Fixed
- **Extraction failures name the entry that could not be written** instead of a bare "disk full"
  (a bare message sent a real administrator chasing disk space on a server with terabytes free).
- **One whole-entry retry on a fresh destination** in `Package::extract()` for write-side failures
  only; a checksum mismatch still fails on the first attempt.
- **Journal and merged-`.htaccess` writes verify their byte count** before rename, so a torn
  write can never be mistaken for a complete record by crash recovery; the installed-file record
  never renames a partial file either (a failure there is logged as a warning, since the update
  itself is already verified and applied by then).
- **Installer backup dump loops on short writes** with bounded no-progress retries.

## [1.9.2] - 2026-12-09

One-click updates could fail at the extract stage with "The disk is full", although the server had
terabytes free and the backup before it verified. Root cause: the streaming writers compared a
single `fwrite()` result with the full buffer length. PHP's `fwrite()` is allowed to write fewer
bytes than asked (an interrupted write, some network and FUSE mounts), and can also return 0 with
no progress for a transient stall, so one short call aborted the whole update. The fix is one
shared writer, `Archive::writeAll()`, which keeps writing until every byte is out and retries a
no-progress write a few times before failing; the package extractor, the database dump, the
db-migrate export, the chunked backup upload, the stream downloader and the ffmpeg gunzip all use
it now. The requirements stage of the updater also proves a real write+readback in
`storage/updates` before anything is downloaded or changed, because `disk_free_space()` reports the
filesystem, not a per-account quota or inode limit.

Sites on 1.9.0 install 1.9.2 directly (*Admin → System → Updates*); sites that already took 1.9.1
by ZIP extraction update to 1.9.2 the same way. No database changes, no migrations. Rollback: put
the previous files back.

### Fixed
- **Updater falsely reported "The disk is full" while unpacking.** `Archive::extract()` (and the
  dump/upload/download writers) treated one short `fwrite()` as ENOSPC. All streaming writes now
  go through `Archive::writeAll()`: partial writes are completed, no-progress writes are retried
  (bounded), and a genuinely full disk or exceeded quota still fails with a precise message.
- **Requirements check now proves writability**, not just free space: a probe file is written and
  read back in the update work folder before the backup, so quota/inode problems surface at stage 1
  with the real cause named instead of a misleading late failure.
- Extraction failures now say "Could not write while unpacking (the disk is full, the account quota
  is reached, or the filesystem refused the write)" instead of blaming the disk alone.

## [1.9.1] - 2026-12-09

Reliability, HTTP correctness, and page-cache release. See `docs/RELIABILITY-1.9.1.md` and `docs/PRODUCTION-FIXES-1.9.1.md` for root causes, measurements to take after deployment, and the verification checklist. Includes additive database migrations `database/migrations/202612070002_reliability_query_indexes.php` (adds `idx_articles_status_created (status, created_at, id)` and `idx_articles_type_status_pub (type, status, published_at, id)` on `articles`) and `database/migrations/202612090001_tag_index.php` (adds `idx_at_tag_article (tag_id, article_id)` on `article_tag`). Upgrade like 1.9.0 (*Admin → System → Updates*, or extract the ZIP over the site and keep `config/`, `storage/` and `assets/uploads/`). Rollback: put the previous files back; added indexes are backward-compatible and `storage/cache/pages/inv/` is a cache folder.

### Fixed (Audit & End-to-End Verification)
- **PageCache spurious flushes**: `Database::afterWrite()` now treats `WITH [RECURSIVE] ... SELECT` CTEs (such as `Comments::VIS`) as reads and ignores `media_trash`, `media_folders`, `media_categories`, and `media_category_map` mutations; `WebStories::publishDue()` checks for due scheduled stories before running an `UPDATE`.
- **Stored 404 PageCache capture**: `ErrorPages::send()` preserves `PageCache`'s level-1 output buffer when caching a 404 response instead of destroying it before rendering.
- **Canonical redirects & subdomain installs**: Removed hardcoded `CANONICAL_HOST` from `.cpanel.yml`; `.htaccess`, `index.php`, `router.php`, and `SeoConfig::enforce()` perform 1-hop 301 canonicalization for `/index.php`, `/web-stories/{slug}/`, and non-preferred hosts while preserving query strings and subfolder/subdomain installs; direct HTTP requests to `500.php` return 404 and `router.php` `/team` returns cleanly.
- **HTTP semantics & ETag/HEAD support**: Added `http_etag_matches()` supporting weak `W/"..."` and multi-value `If-None-Match` headers across feeds, sitemaps, `favicon.php`, `robots.php`, `ads-txt.php`, `verify-file.php`, `indexnow-key.php`, `manifest.php`, `SitemapFast`, and `PageCache`; fixed `HEAD` body suppression, `Content-Length`, `Allow` headers, and `NO_SESSION` crawler/session hygiene.
- **API v1 reliability**: `api/index.php` defines `RIDHU_API`, handles `HEAD`, returns `405` + `Allow` on wrong HTTP methods, returns `400 invalid_json` on malformed JSON bodies, returns `503` + `Retry-After` on transient DB failures, includes `meta.request_id`, caches `api_home`/`api_config`/`api_categories`, and paginates `api_tags()` in SQL.
- **Database, cron, and PHP 8.3 stability**: Added `Database::isConfigured()`, `Cache::remember()` lock-ownership tracking (`$acquired`), `Cache::prune()`, exclusive locking and worker handoff (`litespeed_finish_request()`) in `Workflow::tick()`, connection release before HTTP checks in `ErrorPages::recheck()` and `Cron::checkLinks()`, SQL `UNION` optimization in `Articles::byCategory()`, `DbStats::classify()` routes for `/authors.php`/`/ads-txt.php`/`/500.php`, and safe array handling for `_csrf` tokens without PHP 8.3 deprecation/type warnings.

### Fixed
- **A story edit emptied the whole page cache, several times per save.** Every write to `articles`, `article_tag` or `tags`
  made every cached page stale (and one editor save is a dozen such writes), and so did each comment, each media-queue
  tick and each workflow bookkeeping row. Pages are now dropped by scope: an edit drops that story, its home page, its
  categories (and their parents), authors and tags; a draft saved or sent for review drops nothing; unpublishing, deleting
  or changing a breaking story still drops everything (other pages link to it). Comments, `article_events`,
  `article_collaborators`, `media_metadata`, `media_derivatives` and the media queue's progress columns no longer drop pages.
- **Addresses that answer 404 were never cached**, so every request for an unknown tag, category, story or author, or for an
  address no route serves (a dot, a space or Hindi letters in the name, an old WordPress address), rendered a page and opened
  a database connection. The 404 is now stored for up to 120 s and stays a 404.
- A page that finished rendering after a content change could be stored as fresh; freshness now compares the moment the
  rendering started.
- Temporary files left by an interrupted cache write were never removed.

### Fixed (union additions)
- **Tag listings scanned by category.** `Articles::byTag()`/`countByTag()` used `a.id IN (SELECT …)`; at 10k articles the optimizer ignored the tag index. They are now JOINs driven from `article_tag`, backed by `idx_at_tag_article (tag_id, article_id)`.
- **Per-slug lookups on every cold render.** `Seo::organization()` resolves three standards pages by slug and the homepage seventeen categories by slug; `Pages::bySlug` and `Categories::findBySlug` now load one request-scoped map (cleared by any write to their table). Measured: cold home 58→32 queries, cold tag page 15→9.
- **Unparsed writes were silent.** Anything the write classifier cannot place now logs caller + redacted statement to `storage/logs/unparsed-writes.log` before the safe global flush; qualified/aliased/`DELETE x FROM` shapes and leading comments are understood.
- **Fragment forgets flushed the site.** `Cache::forget('nav_v2')` (menu/ticker/home bundles) now invalidates only its scope; unknown keys still flush globally.
- **Error events carried no Cloudflare correlation.** Every `AppErrors` record now stores `cf_ray`, and error responses (404/500/503) echo `X-Request-Id`/`X-CF-Ray`. Error-page popular/trending lists are cached 60 s, so a 404 costs a handful of queries.
- **SEO indexing policy (merged from main).** One authoritative robots resolver: page 2+ everywhere `noindex, follow`; tag archives and directory listings `noindex, follow`; homepage, articles, live blogs, Web Stories and category page 1s indexable; sitemaps list only valid indexable canonical URLs.

### Added
- Scoped invalidation (`App\StoryInvalidation`, `PageCache::invalidate()`, `PageCache::depend()`).
- `tools/perf-probe.php`: per-URL-type SQL/connection/status measurement against a running copy.
- `cache.page_max_mb` (default 256): above it, the oldest cached pages are removed by the cron.
- *Reliability*: whole-cache and scoped invalidations counted apart, HTTP 500/503 rate, slow requests (1.5 s and over),
  the addresses behind "other" requests, Googlebot and Bingbot answers by kind of address. Request statistics gain two
  fields (time taken, crawler class); older lines still read.
- Request classes `page`, `archive`, `scanner` and `legacy` (log lines from before addresses were classified, which were
  shown as "unknown").
- `tools/crawler-access-check.php` (robots.txt and sitemaps as a visitor, Googlebot and Bingbot, from outside the host),
  `tools/explain-hot-queries.php` (EXPLAIN of the tag, category, story and comment queries; run by CI).

## [1.9.0] - 2026-12-02

Production audit: see `docs/PRODUCTION-AUDIT.md` for each reported problem, its cause and what changed. One additive
migration (four NULL columns and one index on `error_log_entries`).

**Upgrading.** From 1.7.x or 1.8.x: *Admin → System → Updates → Update now*, or extract the ZIP over the site (keep `config/`,
`storage/` and `assets/uploads/`). Back up first. Rollback: restore the backup or the previous files; the new columns are
ignored by older code.

### Fixed
- **The error log recorded statuses the visitor never got.** It is now written once, when the request ends, from the status
  actually sent. A page that answered 200 is never an entry, and genuine 404s are still logged. When an address that was a
  404 answers 200 again (for example a tag that has a published story since), its entry is marked resolved; history is kept.
- Logged addresses kept no Hindi (Unicode) letters.
- **The command-line cron could not connect with `db.host = localhost`** (`SQLSTATE[HY000] [2002] No such file or directory`:
  the command-line PHP looks for the MySQL socket elsewhere), so ticks were missed. It now tries the web server's socket,
  then TCP 127.0.0.1, and records each failure with the PHP binary on the Reliability page.
- **A false "behind a proxy" warning** came from the administrator's own request headers (for example 103.181.101.122, an
  office network address, not a CDN). The check now uses the number of distinct connecting addresses over 24 hours.
- A media job for a file moved to the Trash failed three times and stayed "failed". It is now skipped as done; Health
  counts failed jobs only for files still in the library.
- Sitemaps, feeds, `robots.txt` and `ads.txt` are answered by their scripts when a front server sends them to the
  `ErrorDocument` without applying the rewrite rules.
- Database errors in the collaboration, navigation and media endpoints were shown to the browser; `collab-api` *leave*
  accepted GET; a posted `_csrf[]` array caused a 500 instead of 419.

### Added
- *Error Pages → Error log*: the current status, kind of address, open or resolved, filters, *Check selected again*, and an
  hourly recheck by the cron. The summary counts open entries only.
- Scanner requests for secrets and configuration files (`/secrets.json`, `/config.js`, `id_rsa`, `web.config` …) are a cheap
  404 with no log entry.
- *Hosting & Server → Trusted proxies*: edit the list, load Cloudflare's ranges, clear; ranges wider than /8 (IPv4) or /16
  (IPv6) are refused, and `CF-Connecting-IP` is read only for Cloudflare ranges.
- *Settings → Branding & Credits*: Developed By Text, Developer Name and CMS Name for the footer credit
  ("Developed by Jaydatt Khodave · Ridhu CMS") and the admin. Plain text, at most 80 characters each, escaped; empty fields use the defaults.
- *Reliability*: connectivity, server version, working and idle sessions, client hosts, account and server limits shown
  separately ("Not available on this hosting environment." where the host denies them), the last connection failure,
  the final HTTP statuses, and the command-line connection failures.

### Changed
- A repeated update check reuses the manifest already read for the same release (one conditional request to GitHub instead
  of two downloads).

### Known limitations
- The 403 answers for `/sitemap.xml` and `/news-sitemap.xml` come from the host's firewall, not from the CMS.
  REQUIRES PRODUCTION VERIFICATION.
- The API items listed under "Known and not changed" in `docs/PRODUCTION-AUDIT.md`.

## [1.8.1] - 2026-12-02

Connection saturation follow-up: see the 1.8.1 section of `docs/CONNECTIONS.md` (what the production figures mean, the
connection lifecycle, retries before and after). No database migration.

**Upgrading.** From 1.8.0: *Admin → System → Updates → Update now*, or extract the ZIP over the site (keep `config/`,
`storage/` and `assets/uploads/`). Nothing to change in the database or the configuration. Back up first.

### Fixed
- **Misleading connection figure.** Health compared `Threads_connected` (every session of every account on the shared
  database server) with `max_user_connections` (this account's limit) and could report "143 of 75 connections in use". It now
  shows this account's open sessions against its limit, and the server-wide count separately.
- **Retry amplification.** A refused connection was retried by every request (3 attempts each), and helpers that reconnect
  could start further attempts. Now one request in the whole site retries (a file lock), everybody else gives up at once and
  is answered from the page cache or with 503 and `Retry-After`, and every process has an attempt budget (2 per web request,
  6 a minute per command-line process). A burst of 12 refused requests made 2 to 3 attempts in the CI runs (at most 13 are possible; 1.8.0 could make 36).
- **Visitors from shared links missed the cache.** `?fbclid=`, `?utm_…`, `?gclid=` and similar click identifiers made every
  visitor a cache miss and a database connection. They are removed before rendering; the page is cached under its clean address.
- **Every hit of an old address with a redirect emptied the whole page cache** (its hit counter counted as a content change).
- `/favicon.ico`, `/ads.txt` and the live-blog refresh (every open live page, every 30 seconds) each opened a connection;
  they are now answered from the page cache, and a new live update still shows at once.
- Errors raised by the database layer were counted as PHP errors.
- **An uploaded featured image could stay "processing".** The upload queued an optimisation job and the editor then
  optimised the image itself; a background job run could optimise it again. Optimisation now claims the image first (one
  conditional update) and a queued job skips an image the editor already optimised.
- *System → Cache Management → Clear page and data cache* did not clear the cached pages of 1.8.0; it does now. Use it after
  editing the database outside the CMS (phpMyAdmin): such edits cannot reach the page cache by themselves.

### Added
- Reliability & Jobs: this account's live sessions; attempts, successes, failures and retries counted separately (with the
  most per second); requests, cache answers, connections and failures by endpoint; statements per request; why and how often
  the page cache was emptied; recorded errors grouped by cause with the CMS version that raised them.
- The command-line cron closes its connection before the site crawl instead of letting it idle out.

### Known limitations
- Pages not yet cached and searches still cost one connection each; a spike of those can still reach the plan's limit of
  20 new connections per second. Whether 1.8.x keeps production under it is REQUIRES PRODUCTION VERIFICATION: compare
  "the most attempts in one second" in Reliability & Jobs with Hostinger's figures.

## [1.8.0] - 2026-12-01

Fewer database connections: see `docs/CONNECTIONS.md` for the findings, the settings, deployment and rollback. No database
migration in this release.

**Upgrading.** From 1.7.x: *Admin → System → Updates → Update now*, or extract the ZIP over the site (keep `config/`,
`storage/` and `assets/uploads/`). Nothing has to be changed in the database or the configuration. Back up first.

### Fixed
- **HTTP 503 and `SQLSTATE[HY000] [2002] Operation not permitted` under Hostinger's limit of 20 new database connections per
  second.** Every public page was rendered, with a database connection, for every request, so crawlers and link previews
  (22 to 60 requests a second) used up the limit. Public pages are now cached as files and answered **before the database is
  opened**: a cached page needs no connection. Search, admin, forms, signed-in visitors and previews are never cached.
- After a refused connection every request retried three times, multiplying the attempts. Retries now back off with jitter,
  and a cooldown (1 s doubling to 30 s) makes the following requests fail fast instead of trying again.
- When the database refuses connections a visitor sees the last cached copy of the page (up to 6 hours old) instead of a 503;
  an uncached page answers 503 with `Retry-After`, a reference and no SQL, credentials or file paths.
- Sitemap requests started the application and opened a connection only to find the file on disk still good; a fresh
  sitemap is now sent straight from its file (same URLs, headers, ETag and 304 answers).

### Added
- **Page cache** (`src/PageCache.php`) with automatic invalidation on every content change (stories, categories, tags, pages,
  menus, advertisements, authors, settings, upgrades; a comment drops its story), a per-page rebuild lock with
  stale-while-revalidate, per-visitor CSRF tokens put into cached pages, atomic checksummed files and a safe fallback
  when the folder cannot be written. Views of cached pages are counted and added by cron.
- The database layer opens its connection on the first statement, remembers identical `SELECT`s within a web request, and
  records connection statistics.
- Request limits per address without the database: 180 uncached pages and 20 searches a minute; search-engine crawlers
  are recognised by reverse DNS confirmed by forward DNS, never by User-Agent.
- *Reliability & Jobs → Database connections and page cache*: connections opened and the most in one second, refusals,
  connection time, slow statements (text only), cache hit ratio, cooldown, last successful connection, recent connection errors.

### Known limitations
- Requests for pages that are not cached still cost one connection each; a spike of those can reach the plan's limit.
- A cached page can be as old as its time to live (the home page 60 s) unless content changes; "time ago" labels are
  rendered when the page is stored.
- Verified on MySQL and MariaDB in CI; the effect on your hosting plan's connection count is REQUIRES PRODUCTION VERIFICATION.

## [1.7.0] - 2026-12-01

Reliability release: see `docs/RELIABILITY.md` for the findings, settings and operation, and `docs/PRODUCTION-READINESS.md`
for what was verified and what was not.

**Upgrading.** From 1.6.x: *Admin → System → Updates → Update now*, or extract the ZIP over the site (keep `config/`,
`storage/` and `assets/uploads/`). Four migrations run on the first request after the update: four new tables (job queue,
job attempts, cron tick log, service circuit breakers), two indexes on `articles` (building them reads the table once:
seconds for tens of thousands of stories) and four columns on `error_log_entries`. All are additive and safe to run twice;
nothing existing is changed, converted or removed, and no setting needs changing. Back up first (*Backup & Restore*); the
update installer does this itself. To go back, restore the previous release's files: the old code ignores the new tables
and columns. Behind a proxy or CDN, add its address ranges to `app.trusted_proxies` in `config/config.php` (the
*Reliability & Jobs* page tells you when this is needed).

### Fixed
- **A PNG, JPEG or WebP whose metadata mentions `<svg>` was treated as an SVG** (the first kilobyte was searched for the
  text before the file signature was checked). The file signature now decides; real SVGs (with or without XML
  declaration, comments, doctype or byte-order mark) are still recognised.
- **Updater: maintenance mode ended a few milliseconds after the update was reported as completed**, so a page reload at that
  moment could meet the 503 page (CI caught it as an intermittent failure of the update test). Maintenance mode now ends and
  the work folder is removed first; an update whose process stopped in the last moments is recognised as finished.
- The SEO Audit page no longer raises PHP warnings when the saved crawl record is incomplete.
- **Cron could load the site until it answered 503, and could miss ticks.** The daily site crawl requested up to 5,000
  pages with no pause, and a crawl that was killed was started again every minute. It is now paced (250 ms), limited to
  2,000 pages, stops when the site stops answering, runs from the command line only, and its attempt is recorded first.
  Slow work (backups, updates, sitemaps, crawl) has its own lock, so it no longer makes the next tick do nothing. Every
  cron step is isolated; one failing step or notification no longer stops the others.
- **A busy database turned into a visible 503 with no trace.** Connections time out after 5 s, retry up to three times for
  "too many connections" and similar errors, and a failed connection is recorded with a reference shown on the 503 page.
- **Sign-in:** a database error is no longer reported (or counted) as a wrong password; an expired session and an old
  form have their own messages.
- Robots no longer create a session file and cookie on every public request; sessions last 8 hours idle instead of 24
  minutes (`app.session_idle_seconds`).
- Saving the crawl result no longer marks every sitemap for a rebuild.
- Category pages, the authors list and the SEO Audit page no longer scan the whole story table or load every story's text
  on each view (new indexes, cached counts, cached audit).
- An expired cache entry is rebuilt by one request while the others are served the previous value.

- **MySQL error 2006 "server has gone away" in cron** (reference 9E218658): a run that was busy for longer than the
  server's `wait_timeout` (the site crawl, validation, an HTTP call) found its connection closed at its next write. The
  connection is now tested before use after it has been idle, and replaced when dead; reads are repeated after a loss,
  writes only when they are idempotent, any other write that may have been applied is never repeated
  (`DatabaseOutcomeUnknown`). Cron tests the connection before every step.
- Probes for software the site does not run (`/wp-admin/install.php`, `.env`, phpMyAdmin, dumps) cost a PHP start, a
  database connection, a themed page and a log row each. They now get a short 404 before the application starts, are
  counted in *Error Pages → Security events*, and an address that sends 15 of them in 10 minutes is refused for 15
  minutes (never behind an untrusted proxy, never permanently).
- The error log no longer fills with `/no-such-page-xxxxxx` (the site's own crawler checking 404s) or `/.well-known/` paths;
  it is capped at 5,000 rows, keeps severity and request id (and, for 401/403/429, address and browser name), and
  "Remove entries older than N days" and "Clear log" delete in batches.

### Added
- *Hosting & Server* reports the database limits that matter to the connection layer (`wait_timeout`,
  `max_allowed_packet`, connection limit, storage engine).
- **Admin → System → Reliability & Jobs**: component health (PHP, database, queries, cron, jobs, publishing, media storage,
  SMTP, cache, updates, sign-in), the cron tick history with missed and aborted ticks, the job list with retry and
  cancel, paused external services, and 24-hour counts of 500/503 responses, database failures, slow requests and failed
  jobs.
- A database-backed job queue (`App\Jobs`): atomic claims, leases, retries with exponential backoff, dead letters, manual
  retry, missed-tick recovery, per-service circuit breakers, and a publishing job that verifies the result before it posts
  again (the CMS ships no social-network connector; see `docs/RELIABILITY.md`).
- Structured application events with references, severities, categories and a request id (`X-Request-Id`), secret
  redaction and log rotation; slow requests are logged (`app.slow_request_ms`).
- `tools/reliability-test.php` (113 checks), run in CI on every database of the matrix.

### Known limitations
- The CMS has **no social-network publishing**: no Instagram, Facebook, X, Threads or YouTube connector, OAuth flow or token
  store. The job queue and the verify-before-repost publishing contract (`App\Jobs\Social`) are in place and tested with a
  fake platform; a connector for a real platform still has to be written with that platform's credentials.
- Web-server and host-level answers (entry-process or CPU limits, Hostinger's bot protection returning 403) happen before
  the CMS runs and cannot be logged or prevented by it.
- Verified on MySQL 8.0 / 8.4 and MariaDB 10.6 / 10.11 / 11.4 / 11.8 in CI. Behaviour on the production host itself is not
  something CI can show: see *Hosting & Server* after the update.

## [1.6.1] - 2026-12-01

A bug-fix release for sites whose database server gives sessions a different collation than the client character set
(seen on Hostinger with MariaDB 11.8). No setting changes, no migration.

**Upgrading.** From 1.6.0: *Admin → System → Updates → Update now*, or extract the ZIP over the site (keep `config/`,
`storage/` and `assets/uploads/`). Nothing has to be done in the database.

### Fixed
- **Article editor: HTTP 500 “Illegal mix of collations (utf8mb4_general_ci,COERCIBLE) and (utf8mb4_unicode_ci,
  COERCIBLE) for operation '<>'”** (error 1267) on every existing story. Servers configured with
  `collation-server=utf8mb4_unicode_ci` and `skip-character-set-client-handshake` (common on shared hosting) give a
  session `collation_connection = utf8mb4_unicode_ci` while its client character set keeps the default
  `utf8mb4_general_ci`. MariaDB then gives string literals the first and bound parameters the second, so comparing the
  two fails. The duplicate check of the SEO audit compared parameters with `''` (`:h <> ''`).
  - Every connection of the CMS (site, installer, backups, migration tool) now sets
    `SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci`, the collation of every CMS table, after connecting.
  - The duplicate query no longer compares parameters in SQL: the text-hash and description conditions are added
    only when there is something to compare. Matching is unchanged (the columns' case- and accent-insensitive
    collation); a match that differs only in accents or case is named as such.
  - The media job queue had the same pattern (`IF(:s2 = 'failed', …)`) and failed for every background image job on
    those servers.
- The article editor no longer depends on the SEO checks: if they fail, the error is recorded with a reference
  (*Error Pages → Application errors*), the SEO panel says so, and the story still opens, saves and publishes. The
  duplicate check before saving a new story no longer blocks the save when it cannot run.

### Added
- *Admin → Hosting & Server*: **Database connection collation** (the session's character sets and collation, and a
  live parameter-vs-literal comparison) and **Table and column collations** (Ridhu CMS tables or text columns that use
  another collation, which can fail in comparisons between columns).
- `tools/db-collation.php`: reports those tables and columns; `--fix --backup=ID` converts them to
  `utf8mb4_unicode_ci` only after checking that backup #ID is a completed, verified database backup of the last 24
  hours. One `ALTER TABLE … CONVERT TO` per table keeps rows, indexes, unique and foreign keys; a table that cannot be
  converted (a unique key that would collide) is left unchanged and named. Undo: restore that backup.
- `tools/collation-test.php` in the CI database matrix (MySQL 8.0 / 8.4, MariaDB 10.6 / 10.11 / 11.4 / 11.8): a
  database user without SUPER, a shared-host session collation (`init_connect`), legacy `utf8mb4_general_ci` tables;
  reproduces the error first on MariaDB, then checks the session, duplicate detection in ten cases, the SEO audit,
  the media queue, the editor over HTTP for existing and new stories, the failure isolation and `db-collation.php`.
  The published-package verification also installs and edits with that session collation.

## [1.6.0] - 2026-12-01

Fixes for problems seen on a live site (theridhutimes.com), and better diagnostics.

**Upgrading from 1.5.0 or older: read this first.** Since 1.5.0 was published, the update check of installed sites can
fail with "Data too long for column 'setting_value'": the list of releases the check keeps grew past the 64 KB the
settings column held. The release notes on GitHub have been shortened so the check of 1.5.0 and older works again; if
*Admin → System → Updates → Check now* still reports an error, install 1.6.0 by hand (back up, extract the ZIP over the
site, keep `config/`, `storage/` and `assets/uploads/`). From 1.6.0 on the column holds 16 MB and the copy is bounded.

### Fixed
- **Update check and one-click updates failed** ("Data too long for column 'setting_value'", HTTP 500 from *Check now*,
  failing cron runs): `settings.setting_value` is MEDIUMTEXT (migration `202612040001_settings_mediumtext`, widening
  only), the cached release list keeps at most 6,000 characters of notes per release, and a failure to cache it no
  longer stops the check. Release notes published by CI are at most 5,000 characters with a link to CHANGELOG.md.
- **Web cron**: `cron.php` without its token answers **403 before the application starts** (no database connection,
  no upgrade steps), so a missing token can never produce a 503 or load the database. With the token, a database
  outage still answers 503 (correct for a server error). *Admin → Hosting & Server → Web cron without token* now
  retries once and says who answered: the CMS (it marks its answers with `X-Ridhu-Cron`), or the web server / CDN
  in front of it (for example a host limit on requests a server sends to itself) with what to do.
- **Home page, empty area under the right-hand column** ("Just In"): the columns were filled from height estimates,
  which can be off by one item with real fonts. A few more stories that no section of the page uses are sent hidden;
  the browser shows them one at a time while the column is shorter than the centre. No story is shown twice; without
  JavaScript the page is as before.
- **Separator under the last item of a list** ("Just In", Most Read, rank lists, archive lists, related lists,
  author pages): one rule removes the bottom border of the last shown item of every single-column story list.
- **Main menu**: items with sub-items (for example *Cities*) now show a drop-down indicator; items without sub-items
  show none. The indicator is a button (click, tap, Enter / Space; Escape and a click elsewhere close it;
  `aria-expanded`, `aria-controls`), the link still opens the section page, and it follows the menu's data in
  *Admin → Navigation*. Phones keep the section drawer.
- **Admin, Site Settings used about half of a wide screen**: the page had a fixed 920 px width. The settings grid now
  takes as many columns as fit (4 on a 1920 px screen, 2 on a tablet, 1 on a phone). Single-column forms share one
  readable width (`.panel-narrow`) instead of 720–920 px caps written into each page; help pages a reading width.
- **Update confirmation dialog**: padded, its body scrolls on short screens, the buttons stay visible (phones in
  landscape included).
- Manual upgrades (ZIP extracted over the site): the opcode cache is cleared once when new code is detected, so old
  and new files cannot be mixed for the first requests ("Call to undefined method" right after an upgrade).
- Article Experience: key points stored in an unexpected shape no longer raise a PHP warning in the editor.

### Added
- **Application errors** (*Admin → System → Error Pages → Application errors*): every uncaught exception or fatal
  error gets a reference code. Visitors see only the code on the 500 page; a signed-in administrator sees the error,
  the file and line and the call stack on the error page itself. Records are in `storage/logs/app-errors.log`
  (never served over the web; passwords, tokens and the database password are redacted; query values are not kept).
- `tools/ops-test.php` (CI, every database of the matrix): web cron answers, error records and redaction, large
  settings, release-notes size, menu indicators, the home band's spares and duplicates.

### Known limitations
- The HTTP 500 reported on `admin/article-edit.php?id=154` could not be reproduced: every article of a copy of a real
  database, every status, type and role, broken or missing related data (drafts, revisions, credits, extras, live
  blogs), 128 MB memory, MySQL 8.4 and MariaDB 10.11, and an upgrade from 1.4.3 all open the editor. With 1.6.0 the
  next occurrence shows its cause and a reference to an administrator.

## [1.5.0] - 2026-11-30

A feature release: MySQL and MariaDB portability, a recoverable installer, hosting compatibility work for Hostinger
and cPanel, navigation menus, password recovery by email, and fixes to Backup & Restore.

**Compatibility.** PHP 8.1 minimum (8.2 or newer recommended; CI runs 8.1 to 8.5). Databases: MySQL 8.0 and 8.4,
MariaDB 10.6, 10.11, 11.4 and 11.8 are each tested in CI with the full installation, the CMS's database layer,
the site's end-to-end flows, Backup & Restore, and migration to and from the other kind of server. MySQL 5.7 and
MariaDB 10.4 / 10.5 are still accepted but not tested. Apache with mod_php and with PHP-FPM is tested; LiteSpeed
reads the same `.htaccess` rules but is not part of the automated tests, and no test ran on a real Hostinger or cPanel
account. See DATABASE_COMPATIBILITY.md and HOSTING_REQUIREMENTS.md in the package.

**Installing.** Create a database and a user in hPanel (Databases » Management) or cPanel (MySQL Databases), upload
the ZIP to `public_html`, extract it, and open `https://your-domain/install.php` (HOSTINGER_INSTALLATION.md, INSTALL.md).
If an earlier attempt stopped at *Saving configuration*, open `install.php` again with the same database: it offers
**Resume installation**, which keeps the tables and the administrator and only saves the configuration.

**Upgrading.** From 1.4.x: *Admin → System → Updates → Update now* (signature and checksums are checked, a full backup
is made first, and a failure rolls back). By hand: make a backup in *Backup & Restore*, then extract this package over
the old files, keeping `config/`, `assets/uploads/` and `storage/`. The first page view runs the new migrations
(`202611300001_draft_closed_keys`, `202612010001_navigation_menus`, `202612020001_newsroom_ia`,
`202612030001_password_resets`); they only add tables and columns.

**Known limitations.** Hostinger, cPanel and LiteSpeed were not tested on real hosting accounts. `tools/db-migrate.php`
needs a command line; without SSH, move a site with *Backup & Restore* (which converts between MySQL and MariaDB too).
Views, stored routines, events and spatial columns are not migrated (Ridhu CMS uses none).

### Fixed
- **Installer: "Saving configuration" failed with "An unexpected error stopped this step", and the retry then said
  "The database already contains 16 Ridhu CMS tables".** The configuration step published `config/config.php` with
  `link()`; hosts such as Hostinger list it in `disable_functions`, and PHP 8 throws an `Error` for a disabled function
  (the `@` operator does not suppress it). The tables and the administrator were already created, so the retry found
  16 tables and refused to continue. The step now uses only `file_put_contents`, `rename` and `unlink`, and the
  installer no longer treats existing tables as an error.

### Added
- **MySQL and MariaDB compatibility** (docs/DATABASE_COMPATIBILITY.md). One release runs on MySQL 8.0+ and MariaDB 10.6+
  (MySQL 5.7 and MariaDB 10.4/10.5 are accepted but untested). `App\DbCompat` detects the server kind and version
  (installer step 2, Admin → Hosting & Server) and converts what differs between the servers (collations, executable
  comments, engine options, definers) with a note for every change. Admin → Backup & Restore applies the same
  conversion when a backup from the other kind of server is restored.
- **`tools/db-migrate.php`** (`App\DbMigrate`): check, export, import, copy and compare between MySQL and MariaDB in
  either direction. Backs up the source first (consistent snapshot, validated), never changes the source, refuses to
  touch existing destination tables without `--replace` and the typed database name, rolls back on failure, and reports
  success only after row counts, order-independent content hashes, columns, indexes, foreign keys (definitions and
  orphans), character sets and auto-increment values all match. `tools/db-migrate-test.php` tests every direction;
  CI job `database-compat` runs it on MySQL 8.0 + MariaDB 10.6 and MySQL 8.4 + MariaDB 11.4.
- **Installer recovery.** `install.php` inspects the database (`App\InstallDb`): Ridhu CMS tables versus other
  applications' tables, missing tables, columns and indexes, the administrator, site content and the installed
  version. It offers **Resume** (default, non-destructive), **Repair** (verified backup, then only additions) and
  **Fresh installation** (verified backup, confirmation, drops only Ridhu CMS tables). Progress is stored in the
  database (`settings.install_state`), steps are repeatable without duplicates (database lock per step), and an
  installation whose configuration was saved can be finished without form data.
- **Configuration manager** (`App\InstallConfig`): validates the values, checks the folder first (before any table
  is created), writes atomically, checks the file as PHP, reads it back, connects with it, and reports the cause of a
  failure (permissions, disabled function, open_basedir, disk, existing file) with the fix, and whether a retry is safe.
- Installer tests: `tools/install-recovery-test.php`, `tools/install-resume-test.php` (the exact failure: 16 tables
  and the administrator created, *Saving configuration* fails, a new session resumes; tables, rows, the administrator
  and an unrelated table are checked unchanged afterwards).

### Release engineering
- CI job `database-matrix`: MySQL 8.0 / 8.4 and MariaDB 10.6 / 10.11 / 11.4 / 11.8 on PHP 8.2 to 8.4, each with a
  partner server of the other kind. Every entry installs through the wizard and runs `tools/db-integration-test.php`
  (schema, indexes, migrations, utf8mb4, CRUD, transactions, foreign keys, JSON text, FULLTEXT, export and import),
  `tools/site-test.php`, `tools/package-smoke-test.php`, both installer recovery tests, `tools/db-migrate-test.php`,
  `tools/backup-test.php`, and `tools/cross-restore-test.sh` in both directions. It replaces the jobs
  `installer-recovery` and `database-compat`.
- Releases are published as pre-releases (installed sites ignore them), then `.github/workflows/release-verify.yml`
  downloads the published ZIP from its public URL, checks its SHA-256, installs it on Apache + PHP-FPM against MySQL
  8.0 / 8.4 and MariaDB 10.11 / 11.8 with a database user limited to one database, publishes a story through the
  editor, uploads an image, makes a backup, damages the site and restores it (`tools/package-smoke-test.php`,
  `tools/package-restore-test.sh`). Only then does the `promote` job mark the release as the latest stable release.
- The package also carries HOSTING_REQUIREMENTS.md, the Hostinger guides, BACKUPS.md, UPDATES.md and
  DATABASE_COMPATIBILITY.md.
- `App\Backup\DatabaseDump::export` stops on a failed write (disk full, over quota) instead of reporting a short
  export as complete.
- **Hosting compatibility (Hostinger, cPanel, LiteSpeed, Apache, plain PHP hosting)**, no SSH needed
  (HOSTING_REQUIREMENTS.md, HOSTINGER_*.md):
  - **Admin → Hosting & Server**: every requirement and limit of this server with Pass / Warning / Fail and how to fix
    it in hPanel or cPanel. Web server checks request the site like a visitor: URL rewriting, private folders and
    files, scripts in uploads, directory listings, HTTP → HTTPS, the certificate, and whether the site reaches itself.
    `tools/hosting-test.php` tests all of it end to end.
  - **Web cron** `cron.php?token=…` (secret token, 403 without it, at most one run every 30 s, never overlapping the
    command-line cron, answers at once). The scheduled jobs moved to `App\Cron`; `tools/cron.php` runs the same jobs.
    A web run with a short PHP time limit leaves the scheduled backup, automatic update install and site crawl to the
    command-line cron and says so.
  - **SMTP settings in the admin** (`config/mail.php`, mode 640, outside the database and backups, never shown again)
    with a test email. Newsroom and backup notifications now use SMTP too (they used PHP `mail()`).
  - **Password recovery by email** (admin/forgot-password.php): single-use links valid for one hour, only the
    token's SHA-256 stored, the same answer for unknown accounts, at most 3 links an hour per account and 5 requests
    per IP, a confirmation email. Migration `202612030001_password_resets` adds one table.
  - The installer sets up `admin/` from `database/admin/` when a source ZIP was uploaded, and gives hPanel or cPanel
    directions (PHP version, extensions, options, databases, SSL) for the host it runs on. It also checks json, ctype,
    session, sodium and the time limit.
- **Admin → Navigation**: every menu of the website is managed in the CMS (docs/NAVIGATION.md). Admins can create,
  rename, duplicate, disable and delete any number of menus, with items nested to any depth. Items link to
  categories, CMS pages and articles (by id, so names and addresses follow renames), addresses on the site, external
  links or actions. Item options: new tab, Font Awesome icon, description, CSS classes, device visibility, shown or
  hidden. **Locations** show a menu in the header bar, the secondary row, the breaking-news row, the utility bar, the
  drawer, the phone bottom bar and the footer columns, on all devices or per device (desktop, tablet, phone). Admins
  can add their own locations (a row under the menu or above the footer, a footer column, the end of the drawer). The
  editor offers drag and drop (mouse and touch), full keyboard control, inline renaming, a live desktop and phone
  preview, save or cancel, conflict protection and an unsaved-changes warning.
- The main menu bar supports nested drop-downs at any depth (opening to the left near the screen edge) and a
  configurable number of visible items before **More**. The drawer has expandable sub-menus.
- **Newsroom structure** (migration `202612020001_newsroom_ia`, docs/NAVIGATION.md): the main menu groups the
  sections (India, Cities, World, Business, Technology, Sports, Entertainment, Education & Career, Auto, related
  categories as drop-downs, Home + 8 on desktop). The drawer shows the same menu, followed by an *Explore* list. The
  footer has five columns: About, Editorial & Newsroom, Important Categories, Legal & Policies, Contact & Support. It
  applies only to unchanged default menus whose categories are all covered, and categories are not re-parented. A
  snapshot is kept; `tools/newsroom-ia-rollback.php` restores it.
- Pages **Editorial Policy**, **Corrections Policy** and **Editorial Team** are created as drafts for editors to
  review and publish. `{{newsroom_team}}` lists the Editor-in-Chief and the public authors with published stories.
  Published pages are linked from the Organization structured data (`publishingPrinciples`, `correctionsPolicy`,
  `masthead`).
- Footer location **Footer contact & support** (links in the contact column).
- Homepage block **More Beats**: the smaller categories in a compact grid (lead story and two headlines each).
- Appearance → Homepage → web stories *shown from* (default 4): the Visual Stories strip needs that many published
  stories.
- `tools/author-audit.php`: a read-only check of bylines. It flags placeholder or fictional names, account roles used
  as job titles, renamed accounts, public profiles without stories, bio, photo or designation, and bylines without a
  public profile.

### Changed
- No navigation is defined in templates any more: the header bar, drawer, phone bottom bar, utility bar, trending
  row and footer columns render from Admin → Navigation (`App\Nav`, `App\NavView`). *Appearance → Navigation* and
  *Settings → Trending hashtags* moved there. The existing menus, the built-in defaults and the trending topics are
  migrated with the same addresses.
- The current page is marked (`aria-current`) in the drawer and the footer too.
- Card images whose headline is the link text have `alt=""`; the editor's own alt text is kept when it adds
  something. The image links stay out of the tab order. The breaking-news ticker copy is `inert` and stops moving
  with *reduce motion*.

### Fixed
- Shared hosting:
  - A fresh upload without `config/config.php` opens `install.php` instead of trying the sample database. When
    install.php is missing too, a short "not configured" page is shown.
  - HTTPS is detected behind a TLS proxy or CDN (X-Forwarded-Proto, X-Forwarded-SSL, CF-Visitor) for generated links,
    the session cookie and HSTS.
  - Sessions fall back to `storage/sessions` when the host's session folder is not writable.
  - The deny files that older versions wrote for `storage/backups` and `storage/updates` (a bare `Deny from all`) made
    Apache 2.4 without mod_access_compat answer 500. They are rewritten with guarded syntax, once, on upgrade.
  - `src/` and `includes/` have their own deny files. The root `.htaccess` also refuses `docs/`, `reference/`,
    `vendor/`, `node_modules/` and `dist/`.
  - Compression rules are guarded by `mod_filter`. WebP, AVIF and font types are declared, with longer cache lifetimes.
  - The uploads deny file covers more script types, works on Apache 2.2 / 2.4 / LiteSpeed, and also guards
    `mod_php8`.
  - Image processing raises `memory_limit` to 512M only when it is lower; it never lowers a host's higher limit.
  - Story video uploads no longer fail with a fatal error when the fileinfo extension is missing.
  - After new files are uploaded by hand, a visitor's request takes the automatic pre-update backup only when PHP
    allows 300 seconds or more, and only once. It is never retried on every request.
  - The admin's cron hints show the full PHP path for the host.
- PHP 8.5: no deprecated `curl_close()` / `imagedestroy()` calls (they do nothing since PHP 8.0).
- Accessibility (admin): checkbox lists in Appearance → Homepage (More Beats) and Navigation keep 24 px touch
  targets. Navigation tree items are named by their visible text and show a focus ring on the item.
- The main menu marked a category with an external sub-link as the current page on pages that are not category
  pages (About, Contact, Search …).

### Database
- Migration `202612010001_navigation_menus`: tables `nav_menus`, `nav_locations`, `nav_assignments`; new columns on
  `nav_items` (menu, page and article links, icon, description, CSS class, visibility). Additive; the previous menu
  rows are kept in `nav_v1_snapshot`, and `tools/nav-rollback.php` puts them back.

### Fixed
- Public site, empty areas beside the stories: the homepage top band gave each column a fixed number of stories
  (6 rows, 6 briefs, 10 *Just In* lines), and the right columns of the homepage, section and story pages held only
  *Most Read*, so the left and right columns ended 400–2,000 px before the centre. Columns are now filled to about the
  same height from estimated item heights (`App\Layout\Fit`, `App\Layout\Picker`), and side columns get editorial
  widgets from real stories (`App\Layout\Widgets`: Most Read, Trending News, Latest Updates, Popular Articles,
  Editor's Picks; a widget is shown only with at least three stories). See docs/LAYOUT.md.
- No story appears twice on a page: homepage category blocks continue with stories the top band does not show, and
  side widgets skip the page's own stories. Web Story rows no longer repeat the same posters (homepage *Trending*,
  `/web-stories/` *Featured* / *Trending* when they would be the whole catalogue).
- The homepage cache was never cleared when a story changed: invalidation removed `home_data_v1` while the page used
  `home_data_v5_…`. `Cache::forgetHome()` now removes every homepage bundle.
- A sticky side column taller than the window hid its last widgets until the end of the page; it now sticks by its
  bottom edge.
- Tablet (769–1024 px): the left headlines run in a full-width row under the lead and *Just In* instead of lengthening
  the centre column beside a short right column.

### Fixed
- Article editor, *Unsaved new stories* on Add New: stories that had been saved, submitted or published kept being
  listed. Cause: the first autosave of a new story sent while the tab was hidden or closing created a copy whose key the
  page never learned, so the next autosave made a second copy and Save only removed that one. The page now issues the
  key up front (the first autosave, the closing-tab save and Save use the same key), and an autosave arriving after the
  copy was saved or discarded is refused (`410 gone`) instead of creating a new copy. Leftovers from earlier versions
  whose headline became one of your stories are moved into that story's history.

### Changed
- *Unsaved new stories* is a compact, collapsed one-line panel, shown only when there is something to recover, with
  *Continue*, *History* and *Discard* per story and *Discard all*; both ask first and delete the autosaved copy for good
  (never a saved story). Empty copies are not listed.

### Database
- Migration `202611300001_draft_closed_keys`: new table `article_draft_closed` (additive; nothing else changes).

## [1.4.3] - 2026-11-28

A maintenance release. No new features, no database change, no migration, no setting change.

**Compatibility.** Unchanged from 1.4.2: PHP 8.1 minimum, MySQL 8.0 tested, the same PHP extensions (`sodium` to check
release signatures).

**Upgrading.** From 1.4.2: *Admin → System → Updates → Update now* (the package's signature is checked). From 1.3.x,
1.4.0 or 1.4.1: the same, with the SHA-256 check only, since those versions have no release key yet. By hand: back
up, replace the files with this package (keep `config/`, `assets/uploads/` and `storage/`).

### Changed
- Footer credit: “Developed by Jaydatt Khodave” is plain text (no link).

### Release engineering
- `tools/update-test.php`: the test copy's servers check file timestamps on every request (`opcache.revalidate_freq=0`).
  After a reset between scenarios, a server process could still run the previous scenario's code, so the browser
  update test failed now and then with *Update now* disabled. Live sites are not affected: the updater clears OPcache
  for the files it replaces.
- `tools/a11y/updates-ui.mjs`: the progress check also counts the stages the page marks as finished while the update
  runs; on a fast runner every stage before *apply* could finish between two samples.
- CI: the runner image's unused `packages.microsoft.com` source is removed before `apt-get update`; a 403 from it
  failed the Apache job.

## [1.4.2] - 2026-11-27

Signed releases. From this version on, one-click updates install only packages signed by the publisher. No new
features, no database change, no migration, no setting change.

**Compatibility.** Unchanged from 1.4.1: PHP 8.1 minimum, MySQL 8.0 tested, the same PHP extensions. Checking a
signature needs PHP's `sodium` extension (bundled with PHP since 7.2 and enabled on almost every host); without it,
Admin → Updates refuses signed updates with a message saying so.

**Upgrading.** From 1.3.x, 1.4.0 or 1.4.1: *Admin → System → Updates → Update now*. These versions have no release key
yet, so they install 1.4.2 with the SHA-256 check, as before; every later update is also checked against the signature.
By hand: back up, replace the files with this package (keep `config/`, `assets/uploads/` and `storage/`).

### Security
- Update packages are signed. `App\Cms::RELEASE_PUBLIC_KEY` now holds the release public key (Ed25519), and tag builds
  attach `ridhu-cms-vX.Y.Z.zip.sig`, made from the `RELEASE_SIGNING_KEY` secret. From this release on, *Admin → System →
  Updates* refuses a package without a valid signature, before anything is changed. Sites on 1.4.1 or older install
  this release with the SHA-256 check, as before ([docs/UPDATES.md](docs/UPDATES.md#publishing-a-release)).
- `tools/update-test.php` signs its test packages with a throwaway key and adds a `signature` scenario (no `.sig`,
  and a signature from another key, are both refused); a successful update reports the signature as verified.
- `tools/a11y/updates-ui.mjs`: when *Update now* stays disabled, the failure names the reason (status, progress, alerts).

## [1.4.1] - 2026-11-25

A security release: fixes for the 17 open CodeQL code-scanning alerts (JavaScript, all rated High: 13 in admin scripts,
3 in public scripts including the installer, 1 in a browser test tool). No new features, no database change, no
migration, no setting change; stored stories and pages are not modified.

**Compatibility.** Unchanged from 1.4.0: PHP 8.1 minimum (every file is checked on 8.1, 8.2 and 8.3, all tests run on
8.3), MySQL 8.0 tested, the same PHP extensions. One new vendored browser file: DOMPurify 3.5.0
(`assets/vendor/dompurify`, MPL-2.0 or Apache-2.0), loaded only by the admin rich-text editor.

**Upgrading.** From 1.3.x or 1.4.0: *Admin → System → Updates → Update now* (a verified backup is made first, the package
is checked against its SHA-256 and `release.json`, and a failed update is rolled back). By hand: back up, replace the
files with this package (keep `config/`, `assets/uploads/` and `storage/`).

**Known limitations.** As in 1.4.0: between 1025 and about 1270 px wide, with the admin sidebar open, the 12-column
*All News* list scrolls inside its box; the AMP Web Story player (Google's runtime) has controls without accessible names.

### Security
- Admin editor: every HTML string the visual and source editors, the comments drawer and the key-points helper turn into
  elements now goes through DOMPurify (new vendored `assets/vendor/dompurify`, built by `tools/editor-build`) instead of
  a hand-written filter. HTML comments are found by scanning, not by a replace that could leave `<!--` behind.
- Addresses read from a field or attribute (image previews in the admin, the media editor, the lightbox script, the
  installer's summary link) are accepted only as http(s) (same origin for scripts and redirects) and percent-encoded once;
  the click-to-load embed scripts are limited to the three platform scripts the server writes.
- Homepage sections (Appearance): story ids and the limit read from stored JSON are whole numbers before they reach markup.
- `tools/a11y/updates-ui.mjs` escapes every regular-expression metacharacter, the backslash included.
- New `tools/js-security-test.mjs` (run in CI) checks these helpers against hostile input.
- If DOMPurify does not load, the rich-text editor does not start and the plain text area stays usable (as when Jodit
  is missing); the server still sanitises every save (`App\Html::forStorage`).

## [1.4.0] - 2026-11-24

A new content editor (Jodit for visual editing, CodeMirror 6 for HTML source), a full Pages module, a redesigned media
insertion system, one typography system for the site and the editor, and a site-wide design, accessibility and
performance audit. Backward-compatible: one additive migration (`202611260001_pages_cms`); no table, column or setting
is removed, and existing stories and pages keep their HTML exactly.

**Compatibility** (as verified, see [README → Requirements](README.md#requirements)): PHP 8.1 minimum; all tests run
on PHP 8.3 and every file is checked on 8.1, 8.2 and 8.3. Required extensions `pdo_mysql`, `mbstring`, `fileinfo`,
`gd` or `imagick`; `zip` for Backup & Restore and for one-click updates. MySQL 8.0 is tested (MariaDB 10.4+ and MySQL
5.7 are expected to work but are not tested). Apache or LiteSpeed with `mod_rewrite` and `.htaccess`, with mod_php or
PHP-FPM (both tested in CI).

**Upgrading.** From 1.3.x: *Admin → System → Updates → Update now* (a verified backup is made first, the package is
checked against its SHA-256 and `release.json`, and a failed update is rolled back). From 1.2.x or by hand: back up,
replace the files with this package (keep `config/`, `assets/uploads/` and `storage/`), then open the site once: the
migration runs on the first request. **Fresh install:** upload the ZIP's contents and open `/install.php`
([INSTALL.md](INSTALL.md)).

**Known limitations.** Between 1025 and about 1270 px wide, with the admin sidebar open, the 12-column *All News* list
scrolls inside its box. The AMP Web Story player (Google's runtime) has controls without accessible names.

### Security

- Responses no longer carry `X-Powered-By` (the exact PHP version), from PHP and from `.htaccess`.

### Release engineering

- Static analysis in CI: PHPStan 2.3.7 (checksum verified) at level 0 over `src/`, `includes/`, the admin, the API and
  the public pages (`phpstan.neon.dist`); the release waits for it. Fixed what it found: an IDE attribute naming a class
  that does not exist, template variables declared on one docblock line (only the first was read), the backup
  inspector's documented result missing keys it returns, and unused closure captures.
- CI: the CMS update browser test reloads the Updates page until *Update now* is enabled (the previous scenario's
  update could still be releasing its lock), and says why when it never is, instead of timing out after 10 s.
- CI, fixed on the way to this release: the branding check follows admin forwards (`pages.php?edit=about-us` now
  forwards to the page's id); the editor test's gallery step works with a single library image; the backup test's
  copies of an archive are always distinct (they collided 1 time in 64 and the second import was refused as a
  duplicate). The media, source-editor and Pages suites now run in CI, the first two in Chrome and Firefox.
- Story headlines: every line fills the column in every browser (`text-wrap: wrap`). With `pretty`, some Chrome
  versions ended the first line early at 414–480 px, leaving a gap beside the headline.

### Added

- Pages as a full content type ([docs/PAGES.md](docs/PAGES.md)). Any number of your own pages at `/page/{slug}`,
  besides the seven built-in pages, which keep their addresses.
  - Draft, published and scheduled (published with a future date), Publish / Unpublish, Preview of the unsaved
    form, Duplicate, and Delete with a confirmation.
  - The list has status tabs with counts, search and pagination.
  - Fields: excerpt, featured image, author, publication time, SEO title, meta description, canonical address,
    noindex, and social title, description and image. They feed the page's SEO tags, JSON-LD and the page sitemap.
  - Addresses are made from the title, can be edited, and are unique. Renaming a public page adds a 301 redirect;
    deleting one makes its address answer 410.
  - Saves are validated on the server and run in a transaction with a version check, so a second editor's save is
    never overwritten. After any error the form keeps the text.
  - Autosave keeps a private working copy that does not change the page. It has a saving / saved / error state,
    retries, a copy on the device when offline, a warning before leaving, and Restore or Discard on reopening.
  - Migration `202611260001_pages_cms.php` adds the columns and the `page_autosaves` table. Existing pages stay
    published with their text and modified times.
- Video dialog: recognises the provider as you type and shows a preview. It also takes a second video format,
  Repeat, Muted, width (full, 75 %, 50 %) and a caption, which the server keeps for embeds too. Double-click a
  video or embed to edit it, or remove it. Ogg video (`.ogv`) can be uploaded.
- `tools/a11y/pages.mjs`, an end-to-end test of Pages in Chrome (94 checks), added to CI.
- Media insertion: a redesigned Insert Image dialog and Media Library picker ([docs/EDITOR.md](docs/EDITOR.md)).
  - The image dialog has a header with a close button, a large preview (empty, loading, broken), Media Library,
    Upload image, the address and Clear, then Accessibility, Details and Layout groups. Two columns from 768 px.
  - Width presets (small, medium, large, full) and a custom width in percent or pixels; existing widths are kept.
  - The Media Library picker has search, a format filter, "Load more", names and sizes, a marked selection that is
    confirmed with "Use this image", several images for galleries, arrow keys, and loading, empty and error states
    with Try again. `media-list.php` takes `q`, `format`, `page` and `per`.
  - HTML source mode has Image and Video tools that insert at the cursor.
  - `tools/a11y/media-dialogs.mjs` (108 checks in Chrome, 107 in Firefox), added to CI.
- HTML source editor ([docs/EDITOR.md](docs/EDITOR.md#html-source)):
  - A new look: monospace text at 13.5 / 1.65, a separated gutter, indentation guides, active line, a clear cursor,
    and highlighting for elements, attributes, values, comments, the DOCTYPE, entities, CSS and JavaScript (AA
    contrast). Wrapped lines continue under their own indentation.
  - Find & Replace panel with a match count, previous / next, match case, whole words, regular expressions, Replace,
    Replace all and Clear.
  - The tools in groups, icons only in a narrow editor; Undo and Redo disabled when there is nothing to undo or redo.
  - Shortcuts: Ctrl+H (replace), Ctrl+Shift+F (format), Ctrl+S (the page's own save button, also in the visual editor).
  - Format is one undoable change that keeps the cursor on the same character, and refuses (changing nothing) when
    the result would change anything but invisible whitespace, or when the formatter fails.
  - `tools/a11y/source-editor.mjs` (98 checks in Chrome, 97 in Firefox), added to CI.

### Changed

- The rich-text editor (story text, live-blog updates, static pages) is now Jodit 4.21 for visual editing and
  CodeMirror 6 for HTML source. It replaces CKEditor 5 and CodeMirror 5. Stored HTML and the database are
  unchanged, and existing stories open as before. See [docs/EDITOR.md](docs/EDITOR.md).
  - Visual toolbar: headings 1–6, font (the site's fonts only), size, bold, italic, underline, strikethrough,
    sub/superscript, inline code, highlight, text and background colour, remove formatting, lists with marker
    styles, indent, alignment, line spacing, quotation, horizontal line, links (new tab, nofollow), tables, special
    characters, and find and replace.
  - Image dialog: Media Library, uploads with progress and Cancel, type and size checks before sending, duplicate
    detection, required alternative text (or "decorative"), caption, credit, title, position and width. Edit an
    image by double-clicking it or with the pencil in its toolbar.
  - Video or embed dialog: links and embed code become the stored media embed; video files become `<video>`.
  - HTML source (CodeMirror 6): highlighting, matching tags, auto-closing, autocompletion, folding, multiple
    cursors, diagnostics (structure, and what the server will remove), and the tools Format, Find, Replace,
    Undo, Redo, Copy all, Select all, Wrap, Line numbers and Full screen.
  - Switching modes keeps one canonical HTML. Text not edited since the last switch comes back exactly as it was,
    and markup the visual editor would drop is listed before it switches. Scripts, event handlers and
    `javascript:` links never run in the admin. Switching modes is autosaved.
  - Phones: one compact toolbar row with a "…" menu, menus inside the screen, 44 px touch targets, and the
    toolbar sticks under the header. Full screen keeps the toolbar at the top while the text scrolls.
  - robots.txt (*SEO*) and custom code (*Integrations*) use CodeMirror 6 too.
- Editor files are built from pinned npm packages (`tools/editor-build`, not shipped). CI audits them and checks
  that the committed files match a fresh build.
- Article HTML allow-list: HTML5 text elements (`mark`, `del`/`ins` with dates, `small`, `abbr`, `cite`, `q`,
  `dfn`, `time`, `data`, `kbd`, `samp`, `var`, `bdi`/`bdo`, `ruby`, `wbr`), description lists, `details` and
  `summary`, sectioning elements, `col`/`colgroup`, list numbering (`start`, `type`, `reversed`, `value`),
  `lang`/`dir`, and native `video`, `audio`, `picture`, `source` and `track` with checked addresses. Inline styles
  may now hold text colour, highlight colour, font (the site's fonts), size, line height and indent; every
  value is validated. Plugin objects become a trusted host's iframe or are removed.
- Rendering: tables are wrapped in a labelled, keyboard-scrollable region; code blocks can be scrolled with the
  keyboard; images get lazy loading, asynchronous decoding and their size; embedded frames get a title, a sandbox
  and their aspect ratio.
- Typography of rich content ([docs/TYPOGRAPHY.md](docs/TYPOGRAPHY.md)): one stylesheet, `assets/css/typography.css`,
  for story text, live updates and static pages, also used by the editor's text area, so the editor, the preview and
  the published story look the same. Its tokens (fonts, sizes, weights, line heights, spacing) follow Appearance.
  Every HTML5 text element, lists (nested markers, letters, roman numerals, long numbers), description lists,
  quotations with attribution, code, rules, `details`, sections and notes are styled. Images never overflow and are
  never enlarged, side images stack on phones, and blocks clear floated images. Tables fill the width and scroll
  inside their box. Frames keep their ratio, maps have a usable height, YouTube Shorts are vertical.
- Galleries: a Gallery button in the editor (Media Library or uploads, alternative text, caption and credit per
  photo, 1–4 columns or masonry, gallery caption, edit by double-clicking). Columns adapt to the screen. A lightbox
  for editor and Media Library galleries: previous / next with buttons, arrow keys, Home / End and swipes, Escape,
  captions and credits, focus returned.
- Images: the first image near the top is not lazy-loaded; `sizes` never makes a small image look larger than its
  file; a broken image keeps its box and shows its description.
- The editor no longer offers Heading 1 (the headline is the page's only h1), and keeps `b` and `i` as written.

### Fixed

- Site-wide audit (every public page type and admin screen at 16 widths, axe-core, keyboard, layout crawl of 217
  pages, every end-to-end suite):
  - Admin → All News: the 12-column list ran past its panel at 1280–1440 px (Date and Action cut off). Count columns
    have icon headers (names kept for screen readers, tooltips and the phone "Sort by" strip), fit-to-content columns,
    tighter cells on laptops, and the row counter goes first when space is tight. `.nowrap`, used in three lists, was
    never defined. On phones the search box now takes the full row.
  - Required fields: 13 admin screens (profile, categories, tags, reporters, redirects, media settings, ads,
    appearance, web stories, push groups …) did not mark them; every required field now shows the same red `*`.
  - Forms inside a padded panel (web story editor, live blogs, live updates, error pages) were indented twice; panel
    titles with an icon had no space after it; the editorial teams search button wrapped under its field.
  - Accessibility: the visual editor's text area is a labelled `textbox`; its placeholder has 5.3:1 contrast (was
    2.5:1); the slug field shows its focus ring; small web story elements stay 24 px touch targets in the editor;
    the collapsed sidebar's count badges use 12 px text. axe-core: 0 serious or critical findings.
  - Public site: a card picture that cannot load (stories, articles) shows the neutral frame instead of the browser's
    broken-image icon; the HTML sitemap's tables show a shadow where more columns scroll in.
  - Performance: Admin → SEO audit ran two queries per article (102 here, up to 2,000 on a large site): the duplicate
    check and the library alt texts are now loaded once (`Articles::duplicateIndex()`, `Media::prime()`), with the
    same findings.
  - CSS: rules defined twice with different values (`.p-sched`, `.char-count.over`, one exact duplicate) merged.
  - Tests: the backup test's stand-in server took port 8189 even when it was busy (the error scenarios then reached
    the other server and failed); its upload checks no longer fail on abandoned uploads of earlier runs; the update
    test takes `--port`; the analyzer test picks a regular article.
- HTML source: after a visit to the visual editor, Wrap and Line numbers came back on while their buttons still said
  "off" (a new document was built with the first settings). The settings now stay, and the buttons show the editor's
  state. Returning without visual edits also keeps the cursor, the undo history and the scroll position.
- HTML source: Ctrl+H did nothing, and Format put the cursor back at its old character offset, which after
  re-indenting is somewhere else in the text.
- The Media Library opened behind the Insert Image dialog. Its layer was lower (1100 against 1101), and after the
  first use it was also `inert`: the picker stays in the page, the image dialog made it inert while it was hidden, and
  opening it never undid that. Dialogs now stack in the order they are opened, the top one is never inert, Tab and
  Shift+Tab stay inside it, and Escape closes only the top one.
- Fields in the editor's dialogs and the Media Library had the browser's default look: the admin's field styles
  applied only inside the page content, and these dialogs are outside it.
- Typing in the visual editor and pressing Save straight away could save the text without the last words: the
  editor reported typing after a pause, and the form sent the unedited text. The form now compares the text itself.
- Admin → Pages: in HTML source, every click switched back to the visual editor. The editor sat inside a `<label>`,
  and a click in a label activates its first button, which was the "Visual" tab. The editor is now outside the
  label, and the editor component moves a textarea out of any label. A page edited in HTML source reopens in HTML
  source with its exact text, and opening a field no longer rewrites its HTML.
- Rich-text editor: after a video, image, table or similar block at the end of the text, the cursor could get stuck
  and typing did nothing. An empty paragraph is now kept below such a block (and not stored). Pictures from the
  Media Library are stored with a site address instead of the full host.
- HTML comments in the text were removed on save. They are now kept, apart from conditional comments.
- Story pages: a headline of two or more lines no longer leaves an empty area beside it. Headlines were set with
  balanced lines, which made both lines about half the column wide; the first line now fills the column (and the
  last line is still never a single word). Nothing else stood beside the headline: empty ad slots are not printed,
  and an AdSense slot that returns no ad now takes no space.
- Story pages on phones: tags were 44 px high and shared a row with the "Tags" label column, so most tags took a row
  of their own. Tags are now 32 px (a 24 px target with 8 px between tags), as wide as their names, and long names
  wrap inside the tag. Under 480 px the Source and Tags labels sit above their values, which get the full width.
- Phones and tablets: related-story pictures shrank inside their 16:9 frames (touch padding on the image link).
- Admin → Messages:
  - The message header follows its panel's width. A long subject no longer squeezes the sender and address into a
    narrow column beside the actions.
  - The list keeps its own height instead of stretching to the length of the open message, and is 280–440 px wide.
  - The message, its replies and the reply form share one reading measure.
  - The open message is marked across the whole row, check box included.
  - On phones, opening a message is a step in the browser history, so the phone's Back button returns to the list
    with that message still marked and focused, and Forward opens it again. "Inbox" is now "Back to messages", and
    the inbox-wide buttons (mark all read, delete read) are hidden while a message is open.
- Admin story editor: a very long tag name no longer widens the page.
- Map embeds (Google Maps, Bing Maps), which the sanitiser accepted, were blocked by the Content Security Policy.
- The admin's table enhancements (sort buttons, screen-reader captions) also changed tables inside the editor, and
  those changes would have been saved into the story.

### Removed

- `assets/vendor/ckeditor5` and `assets/vendor/codemirror` (CodeMirror 5).

## [1.3.0] - 2026-11-23

One-click CMS updates from GitHub Releases, versioned database migrations, author profiles, complete autosave in the
article editor, and layout fixes on phones. Backward-compatible: an existing 1.2.x site upgrades on the first request
after the files are replaced, or from *Admin → System → Updates* for later releases. Every migration is additive; no
table or setting is removed.

### Added

- One-click CMS updates (*Admin → System → Updates*, administrators; [docs/UPDATES.md](docs/UPDATES.md)):
  - Checks: official GitHub Releases of `iamjaydatt2006/ridhu-cms`, stable or beta channel, drafts and non-version
    tags ignored, semantic version comparison, ETag caching, rate-limit and downtime handling. Every 6 hours from
    `tools/cron.php` (configurable) and with "Check again" (at most every 30 s).
  - Notices: dashboard notice and menu badge. The Updates page shows the current and latest version, status, last
    and next check, and the release notes as safe Markdown.
  - Update now: requirements (PHP, extensions, database, upgrade path, disk space, file permissions), a verified full
    backup, download from GitHub hosts only, SHA-256 and optional Ed25519 signature, a package that must match its
    `release.json` exactly, safe extraction (no traversal, links, secrets or dumps), maintenance mode, atomic file
    replacement of changed files only, and the new version's migrations. Then a verification of the installed site
    (version, tables, configuration, files, home, article, web stories, live updates, sitemap, robots.txt, admin
    sign-in), the version recorded, and maintenance off.
  - Progress: real stages polled from the server. The job continues when the browser goes away and is shown again
    after a reload.
  - Rollback: any failure after the files changed puts every file back and, after migrations started, restores the
    database from the pre-update backup. An interrupted update is rolled back on the next request or by cron.
  - History (versions, who, when, duration, backup, migration and rollback status, errors, log) and settings
    (automatic checks, interval, channel, automatic installs of security / patch / minor releases, never major;
    notices).
  - Configuration, uploads, storage, credentials and site files are never written.
- Versioned database migrations: `database/migrations/YYYYMMDDNNNN_name.php`, applied in order once each and recorded
  in `schema_migrations`; they run after the flag-guarded `App\Upgrade` steps (the baseline) on every installation.
- Release packages carry `release.json` (version, channel, requirements, upgrade path, newest migration, the
  SHA-256 of every file; `tools/release-manifest.php`) and optionally a `.sig` (secret `RELEASE_SIGNING_KEY`). A
  version tag now publishes the GitHub Release with the package, checksum and manifest (CI job `release`; an
  existing release is never replaced).
- `tools/update-test.php`: the update system end to end on a disposable copy with a fake GitHub (checks, patch /
  minor / major, GitHub down, rate limit, invalid and corrupt packages, low disk, missing extension, permissions,
  failures in every stage with rollback, browser disconnect, concurrent starts, a killed process, the pages), and
  `tools/a11y/updates-ui.mjs` (the page in Chrome).

- Author directory `/author/` (`authors.php`): every public author with photo, name, designation, short bio, topics
  and published article count; search by name or designation; 24 per page; CollectionPage + ItemList structured
  data; searched views are noindex.
- Author profiles at `/author/{slug}/` with their own address, separate from the login name. A profile lists every
  published story credited to the person (primary author or a public byline role, so co-authors are included and
  internal roles such as photographer are not), newest first with `?page=N`, plus their web stories and the authors
  they write with. ProfilePage + Person (name, url, image, jobTitle, description, sameAs, knowsAbout), Open Graph
  `profile` with the photo, and breadcrumbs Home › Authors › name.
- Users → edit: profile address (made from the name, editable, unique, validated), "Public profile" and "Describe
  this person in structured data" switches. My Profile: the address. An old address answers a 301 to the new one.
- `tools/authors-test.php` (63 checks; in CI).
- Article editor autosave and draft recovery. Every field is autosaved, not only the text: headline, summary, text
  (CKEditor's document), SEO and social fields, canonical, robots, schema type, featured image with alt text, caption,
  credit and photographer, categories, tags, byline, assignment, teams, takeaways, corrections, switches, publication
  time and flags. Pressing Save draft is no longer needed to keep work.
  - Typing is debounced (1.5 s, at most 10 s of typing without a save); choices save at once; leaving a field or
    section, hiding or closing the tab, and a 10-second check send whatever the server has not confirmed.
  - New stories get their own server draft key (`?draft=KEY`), so a reload continues them and repeated autosaves
    never create a second copy; Add New lists your unsaved new stories. No story row exists until Save.
  - Pending changes are kept in IndexedDB (localStorage as a fallback) and removed only after the server confirmed
    that exact state. Offline, failed and session-expired saves are retried (a fresh CSRF token is fetched).
  - Status: Saving… · All changes saved with the time (only after the server confirmed the current state) · Unsaved
    changes · offline · Unable to save changes. Retrying... with Retry now · Recovered unsaved changes · read only.
  - Recovery compares the server copy and this device's copy by revision, never by clock; an older copy never
    replaces a newer one unless you choose it, and then the newer one is kept as a checkpoint.
  - Requests are ordered per tab (a late, older one is ignored) and a copy saved from another tab or device is never
    overwritten silently ("Keep this tab's version" / "Load the other version").
  - Autosave checkpoints (`article_draft_checkpoints`): every few minutes while editing, before a copy is discarded,
    replaced or recovered; 30 kept per person and story by default (Settings → Newsroom Collaboration), never the
    newest. History → Your autosaved copies lists, compares and loads them (only your own).
  - `beforeunload` asks only while a change is not confirmed by the server.
- `tools/a11y/autosave.mjs` (56 checks, in the CI browser-flows job).
- `tools/a11y/editor-toolbar.mjs` (117 checks, Chrome; in the CI browser-flows job): toolbar placement while scrolling
  through and past the editor at 320-1920 px, stacking under menus, drawer and media library, dropdowns inside the
  viewport, full screen, resize, and every formatting, link, list, table, embed, undo / redo and HTML-source function.
- CI:
  - an Apache job installs the release ZIP with mod_php and with PHP-FPM and checks pretty URLs, uploads, refused
    private files and scripts, and the admin sign-in;
  - an upgrade job installs the previous published release from its ZIP (checksum verified) with the demo content and
    upgrades it with the new package (`tools/upgrade-test.php`: rows, settings, credentials, uploads, config, stories,
    sign-in, migrations, the pre-update backup);
  - the layout job runs `tools/update-test.php`, `tools/a11y/bottom-nav.mjs` and `tools/a11y/article-layout.mjs`;
  - the GitHub Release is published only when every job has passed; actionlint (with shellcheck) findings fixed.

### Changed

- Bylines, feeds, live blogs, the author box, structured data and sitemaps link to `/author/{slug}/` through
  `author_url()`; an account without a public profile is named without a link and gets no Person URL. Author feeds use
  the address (`/feed/author/{slug}.xml`; the login-name feed URLs still answer).
- Author sitemap: public authors with published stories only; the page sitemap lists `/author/`.
- Accounts created without an address (install data, scripts) get one on the next request, as the migration does.
- Autosave API (`collab-api.php?action=autosave`): answers 200 saved / 200 stale / 409 conflict / 429 throttled /
  413 too large / 403 / 419 with `article_id`, `draft_key`, `rev`, `revision_id`, `saved_at` and `message` (a
  throttled save was `ok: true` before). Autosave needs the right to change the story (opening it was enough before).
- Discarding a working copy keeps its last state as a checkpoint.

### Fixed

- Story page, end of the story:
  - Source and Tags are now two separate bands. Each has a line above and below, and a band that follows another
    shares its line, so no line is doubled. The labels (SOURCE, TAGS) sit in one fixed column so the source name and
    the tags start at the same place. Tags wrap inside their band, and the Source label uses the same style as the
    Tags and Share labels. Before, only Source had a line above it, Tags had none, and the Share block's top line
    stood in as the line under Tags.
  - Phones and tablets (≤ 768 px): two lines 32 px apart between Related stories and Previous / Next. The last
    related story's separator and the Previous / Next block's own top line were both drawn; the block now uses the
    list's line.
  - `tools/a11y/article-layout.mjs` checks the story page at 14 widths (320 to 1920 px): the bands and lines, column
    widths, sidebar position, related images, Previous / Next cards, the comment form and overflow.
- Phones and tablets (≤ 768 px): a 3 px strip of white page background showed between the footer and the fixed
  bottom navigation bar. The page reserved 60 px for a 57 px bar (56 px links + 1 px border) and ignored the iPhone
  home-indicator area, so on notched phones the footer's last line could sit under the bar. The space is now the
  footer's own bottom padding, `--bnav-space` = bar height + border + `env(safe-area-inset-bottom)`, so the footer
  colour runs under the bar and its content ends exactly above it; the back-to-top button, push prompt, toast and
  reading-tools panel use the same value. The "Stories" item is now marked active on `/web-stories/` (it compared
  against the address with its trailing slash, which never matched). `tools/a11y/bottom-nav.mjs` checks it (9 widths,
  with and without a safe-area inset).
- Homepage "Visual Stories" showed the latest news articles whenever no web story was published (a fallback in
  `includes/partials/home/visual_stories.php`). It now shows published Web Stories only, from `web_stories` (drafts,
  pending, scheduled and archived stories are excluded by the query, and so are published stories with no page a
  reader can open yet), with each story's own cover and address; with none the section is not shown. Cards are 9:16,
  six to a row on desktop, four on tablets and a sideways-scrolling row on phones; titles get up to four lines.
- Article editor: after Preview (which opens in a new tab), Update, Save and every other button stayed disabled until
  the page was reloaded. The double-submit guard now ignores submissions into another window.
- Autosave stopped in a tab after Preview (the preview submission was taken for the real one).
- All new-story tabs of one person shared one working copy, and saving any new story deleted all of them.
- Restoring a working copy put the first value into every repeated field (all takeaways became the first one), lost
  added correction rows, and did not redraw categories, team and multi-select choices.
- Article editor (also Pages and live updates): with the cursor in the text, scrolling down pinned the CKEditor toolbar
  to the very top of the window (`position: fixed; top: 0`, layer 1000), over the admin header, the breadcrumbs and
  the account and notification menus; before it stuck, its first row slid under the header. CKEditor now gets the
  header height through its own `ui.viewportOffset` setting (recalculated on resize and in full screen), so the toolbar
  sticks directly under the header, stays aligned with the text area and leaves with the editor at its end. While
  stuck it sits in the admin's sticky layer, under the header menus, the mobile sidebar, dialogs and the media
  library. Link, image and table balloons also stay below the header.
- Phones: the editor toolbar is one row; buttons that do not fit are in CKEditor's "Show more items" menu (it wrapped
  to four rows, about 260 px, before).
- The text area's focus style drew two lines down each side (the border and a separate outline); it is one 2 px ring
  in the brand colour now.
- One editor per field, even if the editor script runs twice.

### Security

- Uploaded media on PHP-FPM / CGI hosts (most shared hosting): `assets/uploads/.htaccess` used `php_flag engine
  off`, a directive Apache only knows with mod_php, so every uploaded image could answer 500. It is now guarded by
  `<IfModule mod_php.c>`; scripts in the uploads folder are refused either way (`FilesMatch`). The new CI job runs the
  package on Apache with mod_php and with PHP-FPM and checks every rule.
- `release.json` (the file list of the installed release) is not served by Apache or the development router.

### Performance

- Advertisements: every active ad is read with one query per request instead of one query per ad slot (about a
  dozen per page). Measured on the demo copy: home page 48 → 15 queries, story page 45 → 34; the rendered ads are
  identical.

### Database migrations

- `authors_v1` (additive): `users.author_slug` (unique), `users.author_public`, `users.author_schema` and the table
  `author_slug_redirects`. Every account gets an address from its name. Reporters, authors and anyone with a public
  byline on a published story are public; other staff (for example administrators who never wrote) stay private
  until switched on. Login names that were public addresses before are kept as redirects to the new address.
  Rollback: older code ignores the new columns and table (they can be dropped by hand:
  `ALTER TABLE users DROP COLUMN author_slug, DROP COLUMN author_public, DROP COLUMN author_schema; DROP TABLE author_slug_redirects;`
  and `DELETE FROM settings WHERE setting_key = 'authors_v1';`).
- New tables (additive), created on the first request: `schema_migrations` (the record of versioned migrations) and,
  by the first migration files `202611250001_baseline` and `202611250002_cms_updates`, the update history
  `cms_updates` (not part of database backups, so a restore never erases the record of an update). The table list
  in Backup & Restore now also reads `database/migrations/*.php`. Rollback: older code ignores both tables.
- `collab_autosave_v1` (additive): `article_drafts` gets `draft_key`, `rev`, `client_id`, `client_seq`, `client_hash`
  and `checkpoint_at`, and a unique key on (`user_id`, `draft_key`); new table `article_draft_checkpoints`. New-story
  working copies made before get a draft key, so they stay recoverable. Nothing is dropped or rewritten; older code
  ignores the new columns.

### Upgrade from 1.2.x

1. Take a backup: Admin → System → Backup & Restore (the upgrade also makes one before the database changes).
2. Upload the new files over the old ones; keep `config/`, `storage/` and `assets/uploads/`. Delete `install.php`
   afterwards on an installed site.
3. Open any page: the upgrade steps and migrations run once (`authors_v1`, `collab_autosave_v1`, `schema_migrations`,
   `cms_updates`). Check Admin → System → Health and the PHP error log for `[Upgrade]` lines.
4. Run `tools/cron.php` from cron (every minute) so update checks run in the background.

From 1.3.0 on, later releases can be installed from *Admin → System → Updates*.

Rollback: restore the backup from step 1 (or the automatic "Before an update" backup) and upload the 1.2.0 files
again. 1.2.0 ignores the added columns and tables.

### Known issues

- Release packages are not signed yet (`App\Cms::RELEASE_PUBLIC_KEY` is empty): the one-click updater checks the
  SHA-256 published with each release, which proves the download is complete and unchanged, but not who published it.
- 1.2.0 cannot update itself: it has no updater. Upgrade it to 1.3.0 by replacing the files (above).
- The updater needs the site to reach its own address over HTTP (it runs the new version's migrations through a
  request); a host that blocks this is reported by the requirements check, and nothing is changed.
- Tested on PHP 8.1, 8.2 and 8.3 (syntax), PHP 8.1 and 8.3 at runtime, MySQL 8.0 / 8.4, Apache 2.4 (mod_php and
  PHP-FPM) and the PHP built-in server, in headless Chrome. Safari / iOS, Firefox, MariaDB, MySQL 5.7 and real cPanel /
  LiteSpeed hosting were not tested for this release.

## [1.2.0] - 2026-11-22

Organization address settings with structured data, a responsive pass over every public page and admin screen, and
fixes from the release audit. Backward-compatible: an existing site upgrades on the first request after the files are
replaced (one settings-only migration, below; no table changes, nothing removed).

### Added

- Site Settings → Organization Address: Street address, City / Locality, State / Region, Postal code and Country
  (ISO 3166-1 list, stored as e.g. `IN`), plus Legal name, Organization description, Organization logo (the
  publisher logo also used on SEO → Canonical) and a Customer support contact. The Organization entity on every page
  publishes them as `PostalAddress` (`streetAddress`, `addressLocality`, `addressRegion`, `postalCode`,
  `addressCountry`), plus `legalName`, `email`, `telephone` and a customer-support `ContactPoint`. Empty fields are
  left out; nothing is invented. A site with only the one-line office address keeps publishing it as before. The
  footer, contact page and `{{contact_address}}` show the separate fields when no one-line address is saved.
- Site Settings is organised into General, Organization Information, Contact Information, Organization Address, Social
  Media Profiles and SEO & Structured Data (with a live preview of the Organization JSON-LD and links to Google's Rich
  Results Test and the Schema.org Validator). Each field shows its own error beside it, in the browser and after the
  server check; rejected fields keep their saved value, the rest is saved. Postal codes are checked per country
  (India: 6-digit PIN), names accept any script, emails, phone numbers and links are checked.
- `/api` site info: `contact.postal_address` with the separate address fields.
- Installer requirements: an `openssl` check (warning: push notifications and encrypted backups need it).
- Test tools: `tools/a11y/layout-audit.mjs` (every public template and admin screen, found by itself, at 19 widths,
  four landscape sizes and 200% zoom: sideways overflow, overlap, clipped text, small tap targets, tiny text, media,
  console errors; `--selftest`), `tools/a11y/overlay-check.mjs` (every menu and dialog on phone, landscape, tablet and
  desktop), `tools/a11y/org-settings.mjs` (Site Settings → database → JSON-LD, 65 checks), and
  `tools/ci-seed.php --layout`. A CI `layout` job runs them on a demo install. Notes in `docs/RESPONSIVE.md`.

### Changed

- Responsive layout, 320 to 2560 px, landscape, touch and 200% zoom:
  - Page padding is fluid (`clamp`), and the public site and admin respect notches and rounded corners
    (`viewport-fit=cover` and safe-area insets).
  - Admin lists (articles, categories, tags, pages, live updates, assignments, revisions, web stories, error pages,
    push history and subscribers, author view) show each row as a card under 768 px, with a "Sort by" strip for the
    sortable columns. Wide matrices (permissions, notification settings, push details) keep sideways scrolling.
  - Touch screens: links and controls have at least a 24 px tap area (headline links, lists, labels above headlines,
    breadcrumbs, live-blog facts, sitemap and error-page links, bulk checkboxes), without moving any text.
- Demo-content migrations: an installation made before install profiles existed counts as the demo site only while it
  carries the demo name. Before, an empty site name was enough, so a real site that never saved a name could have had
  its categories, web stories and house ads rewritten by a demo-only step.
- The accessibility audit lists findings inside Google's AMP story runtime (its own buttons) as third-party; they are
  shown but do not fail the run.

### Fixed

- Push subscribers: the "Rows" selector and pager did nothing. The pager form sat inside the bulk-action form, and
  browsers drop a nested form; it now sits outside it. (No other admin screen nests forms; all 176 were checked.)
- Header "More" menu: Escape now closes it, and on short screens it is limited to the space below the button and
  scrolls instead of running off the screen. Admin account and notification menus fit a 375 px tall landscape phone.
- Bulk action dialog: it pointed `aria-labelledby` at a heading that did not exist until the dialog was filled; it is
  now named only when its heading exists.
- Story editor: two fields had the id `ax-audio` (the "Listen to this story" switch and the recorded-audio address),
  so the label of one named the other. The address field is now `ax-audio-url`.
- Web story editor: canvas text elements were named with only the first 40 characters of their text; the whole
  visible text is now part of the name (WCAG 2.5.3).
- `tools/desk-test.php` waits for the fake mail server instead of a fixed 0.4 s pause (flaky on slow machines).

### Security

- Host header: with no site URL configured, a `Host: 192.168.x.x` header from anywhere was trusted in generated links.
  A LAN address is now only taken from a request that comes from a private network.

### Performance

- No performance changes in this release.

### Database migrations

- `org_address_v1` (settings only): the structured data used to print `addressCountry: "IN"` for every office
  address. A site with an office address and no saved country gets `IN` saved as its Country, so the published data
  stays the same and can now be changed in Site Settings. Sites without an address are not touched. To undo it, clear
  Country in Site Settings (or `DELETE FROM settings WHERE setting_key = 'contact_country'`).

### Known Issues

- Very old install data (before 1.0.0) seeded demo accounts with a shared password whose hash is in the public git
  history. Current install data has no hashes. If your site was installed from that data, check that no account still
  uses it: `SELECT username FROM users WHERE password_hash LIKE '$2y$10$Q7S6v4A/K6lOPu1QD/o1g.%';` and set a new
  password for any account listed.
- Web story editor: on phones, a text element drawn on the canvas can be smaller than a 24 px touch target, because the
  canvas shows the story at its real proportions. Every element can also be selected from the Layers list.
- Google's AMP story runtime buttons (loaded from cdn.ampproject.org) have no accessible names; this is outside the
  CMS's code.
- Tested on PHP 8.3 with MySQL 8.0 / 8.4, Apache rewrite rules and the PHP built-in server, in headless Chrome. Safari
  and iOS, MariaDB and MySQL 5.7, and real cPanel hosting were not tested for this release.

## [1.1.0] - 2026-11-22

First tagged release. Everything since the 1.0.0 baseline of 2026-11-18. It is backward-compatible: existing sites
upgrade on the first request after the files are replaced (no manual SQL, no data removed). Upgrade steps and the
installation from the release ZIP are in README.md.

### Security

- Pages could print any setting: an editor with the "Pages" permission could put `{{setting:vapid_private}}` (or any
  API key, backup secret or the permission table) in a page body and read it on the public page. `{{setting:…}}` now
  only resolves public keys (site identity, contact details, social links, logos; never names that look secret).
- Login throttling could be reset: signing in to one's own account from an IP deleted every failure recorded from that
  IP, so an attacker with any account could keep guessing another account's password. Now only that account's own
  failures from that IP are cleared.
- Visitor IP behind a proxy or CDN: `app.trusted_proxies` (IPs / CIDR ranges) makes rate limits, login throttling
  and logs use `CF-Connecting-IP` / `X-Forwarded-For`, only for requests from those proxies. Without the setting
  nothing changes.
- Debug output can no longer be switched on with a forged `Host: localhost` header: it also requires a request from
  this machine or the local network (and `app.debug`).
- Sessions: strict mode (an unknown session id is never adopted), cookies only, and the `Secure` flag also behind a
  TLS-terminating proxy (`X-Forwarded-Proto: https`).
- `admin/includes/` (page fragments) refuses direct requests (`.htaccess`).
- The headline lookup used by pickers returned draft and trashed titles to any staff account; people without the
  publish or review right now get published headlines only.
- Test tools: puppeteer-core 25 (the 24.x dependency chain had published advisories: basic-ftp, extract-zip). These
  packages are only used by the tests under `tools/` and were never part of the site.

### Fixed (release audit)

- Database migrations: one failing step stopped every later step on every request (one try block around about 70
  steps). Each step now has its own error handling and is retried on the next request; a MySQL named lock lets only
  one request run them; a complete run records a signature so later requests skip the checks.
- The demo-content steps (rebranding, seeded stories, house ads, demo categories) could run on a real site installed
  before install profiles existed. They now run only on demo installs (profile "demo", or no profile and still the
  demo name); a site with its own name is never rebranded or re-seeded.
- New push tables are created with the same collation as every other table (`utf8mb4_unicode_ci`).
- Release package: third-party licence files in `assets/vendor` and `lib/vendor` were dropped by the `*.md`
  exclusion; README, CHANGELOG, INSTALL, DEPLOYMENT and SECURITY are now included (the `.htaccess` refuses `*.md`).
  The ZIP is named after the version (`ridhu-cms-v1.1.0.zip`), checked against `App\Cms::VERSION`, and has a
  `.sha256` file.
- `tools/migrate-down-workflow.sql`, referenced by the workflow migration, was ignored by `*.sql` and missing from
  the repository.
- Backup test 35 assumed the site had a logo and a favicon (it failed on a clean CI install); it now provides them.
- Messages that pointed to files that do not exist (`database/migrate_pages.php`, `tools/feeds-validate.php`, the
  AMP validator's `npm install` hint on deployed sites).

### Changed (CI)

- Every third-party action pinned to a commit SHA; minimum permissions (`contents: read`); one run per ref at a time;
  runs on release tags and on demand.
- New checks: workflow lint (actionlint), secret scan of the whole history (gitleaks), `composer validate` and
  `composer audit`, `lib/vendor` matches `composer.lock`, `npm audit` of the test tools, the browser flows
  (`tools/a11y/ui-flows.mjs`) and the desk services test, responsive layout at 10 widths, and a package job that
  builds the release ZIP, checks its contents and installs it with the web installer on PHP 8.1 and a clean
  database. The PHP server log now fails the job on fatal errors, warnings and parse errors (it only printed them).

### Known Issues

- Nginx: the example in INSTALL.md is partial and untested; Apache / LiteSpeed with `.htaccess` is the tested setup.
- Tested databases: MySQL 8.0 (CI) and 8.4. MariaDB and MySQL 5.7 are expected to work but were not tested.
- Real Web Push delivery was tested with Chrome (Google FCM) and Firefox (Mozilla) on Linux
  (`tools/a11y/push-real.mjs`); Safari / iOS and Android devices were not tested.
- AVIF and JPEG copies are generated and verified, but public pages still serve WebP (no `<picture>` markup yet).
- `database/install.sql` drops and recreates every table: use it only on an empty database (the web installer checks).
- The public API's view / like / share counters are rate-limited per IP but not de-duplicated per reader.
- About 20 older `confirm()` / `alert()` calls in admin scripts do not use the shared dialog yet.
- Migrations still run inside the first web request after an update (they are short on normal sites); a very
  large site may want to open one page right after uploading.

### Fixed (admin)

- **Every `<dialog>` opened in the top-left corner unless it set its own margin** (the push "Check before sending"
  summary did not). The admin reset `* { margin: 0 }` removed the browser's `margin: auto` that centres a modal dialog.
  One base rule now centres all dialogs, keeps them inside the viewport (content scrolls inside) and locks the page
  behind them. Push, Backups and bulk actions use it.
- **Push notifications to nobody looked successful.** "Send now" with 0 matching subscribers showed "Sending to 0
  subscriber(s)" and was recorded as Sent. Now the summary disables Send with an explanation, the server refuses it,
  and a notification that reaches nobody at send time is recorded as Failed ("Not sent: …") without a sending time.
- Damaged images (cut off during a transfer, valid header) were accepted and could fail later. They are refused on
  upload with the reason (`ImageEngine::integrity()`).
- Two conflicting `.seg` definitions; the later one hid the label of the current item in panel headers.
- **Editorial teams field showed a squashed native list with the system's orange highlight** (creating a live blog,
  or a story switched to a live blog). `multiselect.js` was only loaded when editing an existing live blog, and the
  global select style gave every `<select multiple>` a 36 px height and a dropdown arrow. The script now loads wherever
  the field is shown; the dropdown has the admin's colours only (light-blue hover, blue-tinted selected row with a
  check box, blue focus outline, grey disabled), an arrow button for touch and mouse, 44 px rows, opens upwards when
  there is no room below, and Tab / Enter / Escape / arrows / Home / End. Without JavaScript the native list box is a
  real list in the same colours (`option:checked` gradient replaces the system highlight).

### Changed (admin)

- **Assignments**: the form opens above the list at full width (field grid, team picker beside the instructions), a
  search (headline, reporter, editor), counts on every status tab, 10 / 20 / 50 / 100 rows, an Edit link, empty states.
- **Team picker** (Assignments and the editor): filter people and teams, Contributor or Reviewer (not both), "Add
  team" for a whole editorial team, a live count, selected rows marked, keyboard and screen-reader labels.
- **Messages**: server-side search, Unread / Read filters and pages (20 / 50 / 100, filters kept); a message has its
  own address (`?id=`); on phones the list and the message are separate screens with a Back button; replies are sent
  from the CMS by email (SMTP from `config/config.php` → `mail`, else PHP mail()) and recorded with the real result
  (`contact_message_replies`); confirmations use the shared dialog; "every matching message" in bulk actions follows
  the search.
- **Featured image**: drag and drop, real upload progress (percent and bytes), stages that match real server work
  (preparing, uploading, processing, optimising, saving, completed), cancel, retry from the failed stage, remove,
  preview with dimensions, sizes before and after, savings and copies (also after a reload), photographer and
  description saved in the Media Library, specific error messages.
- **Optimisation** also writes a full-size AVIF (when the server can and it is smaller) and a JPEG / PNG fallback,
  each verified before it is recorded (Media Settings: *Also make AVIF and JPEG / PNG copies*, *AVIF quality*).
- Push History: Created by and Audience columns.
- Shared pieces: `.dlg` dialog component, `RidhuDialog.show()` / `RidhuDialog.confirm()`, `data-confirm` through the
  shared dialog, `.fields` grid, one z-index scale (`--z-*`). See `docs/ADMIN-UI.md`.

### Added (tests)

- `tools/desk-test.php` (CI): mail over SMTP against `tools/fake-smtp.php` (refused recipient, wrong password,
  unreachable server, header injection, dot-stuffing), messages, assignment counts and search, image integrity and
  format copies, push to nobody.
- `tools/a11y/ui-flows.mjs`: the push dialog at 8 widths, Messages, Assignments, the featured image upload and the
  editorial teams dropdown in Chrome.
- `tools/a11y/push-real.mjs`: real delivery through Google FCM (Chrome) and Mozilla (Firefox), scheduled sending by
  cron, expired endpoints, permission denied.

### Changed (live blogs)

- **Live blogs have their own address, `/live/{slug}`.** The old `/article/{slug}` answers a 301. `/live/` of an
  ordinary article answers 404. `article_url()` follows the story's type, so every link, canonical tag, sitemap
  entry, feed and push link uses `/live/`. Breadcrumbs: Home › Live Updates › headline. The page shows the editorial
  teams and the coverage start and end; the two "Updated" lines are now one.
- **Editorial team was a list of user accounts.** The field offered staff accounts ("Auto Desk", "Business Desk")
  and stored their ids in `live_blogs.team`.
  - Teams are now their own records (`editorial_teams`, members, `live_blog_teams`), with a management page (create,
    edit, deactivate) and a searchable, accessible multi-select in the editor.
  - Teams are validated on the server: unknown or inactive teams can't be added, and duplicates are dropped.
  - Permissions use team membership, and reporters only see the live blogs of their teams in lists.
  - The migration turns the old values and the desk accounts into teams; the old column is left as it was.

### Added (live blogs)

- `/live/`, the Live Updates page: Currently live, Scheduled, Recently completed and All live blogs, with search,
  status filter, sorting, numbered pages, Load More and empty states. In the page sitemap.
- Admin list: Created column (sortable), teams under each title, "page X of Y" in every admin list summary.
- Settings:
  - default and completed order, site or reader time zone, update authors shown;
  - automatic start of scheduled coverage;
  - badge default and colour, push default;
  - Live Updates page title, description, page size and completed section.
  Validated before saving.
- `tools/live-blog-test.php` (89 checks, in CI); `tools/live-test.php` follows the new address (98 checks).

### Fixed (authors, profile pictures, sitemap, integrity)

- **Author details showed another person.** `admin/includes/head.php` set `$u` to the signed-in account, which
  overwrote the `$u` of `author-view.php`. The picture (read before the header) was the right person's, but the name,
  username, email, role, status, biography and social links were the viewer's. The header's variable is now
  `$adminMe`, and the page uses `$person`. The page shows every field of the account, statistics (published as
  primary or credited, in progress, views, last published) and each story's credit role. A missing or malformed id
  answers 404 / 400.
- **Profile pictures:** `avatar_url()` / `avatar_html()` are the only way a stored picture becomes a URL. They are
  used in People & Reporters, author details, the admin header, public author pages, bylines, the author box,
  structured data, the API and the collaboration panel. A missing, deleted or non-image file, or a path outside the
  uploads, shows the person's initial, never someone else's picture. Saving a profile (My Profile, Edit user) checks
  the picture with `Users::normaliseAvatar()` and stores it in one form.
- **Article counts:** People & Reporters counts published stories credited to the person, the same number as the
  author pages (it counted every status as primary author only).
- **Dead links:** push history and the activity log no longer link to deleted stories and media files. The Google
  Analytics guide is linked from Integrations → Analytics.
- **Fresh installs:** the new integrity migration runs after every schema migration, and one key can never stop the
  upgrade (caught by the installer test).

### Added

- Sitemap diagnostics, static copies for hosts whose front server answers `.xml` / `.txt` itself, an
  `X-Ridhu-Sitemap` header, and a `/sitemap.php` → `/sitemap.xml` redirect (docs/SITEMAPS.md). The XSL is a shared
  template (`includes/partials/sitemap-xsl.php`).
- Data integrity (`App\Integrity`, System → Health): missing foreign keys are added where no row breaks them:
  - article-category links (CASCADE);
  - web stories → authors / categories, media → article, comments → user, push → template (SET NULL).
  Broken rows are listed with a Repair button that removes only links to nothing or clears the reference, in a
  transaction. The page also checks primary-author credits, first byline positions, profile pictures, media
  references and join indexes.
- System → Health: website addresses (site address, canonical origin, installation folder, HTTPS detection, asset /
  upload / admin URLs), the PHP error log (recent entries, paths shortened), and the last sitemap diagnostics.
- The static error pages and `brand_asset()` respect a subfolder installation.
- `tools/site-test.php` (76 checks): authors, pictures, edits, bylines, the primary author, counts, sitemap and
  robots.txt (including another domain and a forged Host), routing and status codes, the article life cycle, upload
  validation and permissions. `tools/admin-link-audit.php`: every admin screen and tab, broken links, missing
  form / script / API targets, PHP warnings, slow pages. `tools/a11y/responsive.mjs`: 425 px and author details added.

### Added (backups: complete website and exact-state restore)

- Full backups hold the application files (code, templates, admin, CSS, JavaScript, fonts, vendored libraries,
  `.htaccess`). They leave out `config/`, `storage/`, uploads (their own part), `.git`, `node_modules`, build bundles,
  generated error pages, dumps, archives, logs and keys. A restore writes code only from a backup signed by this
  installation: an HMAC over the checksum list with `storage/backups/installation.key`. Other archives restore their
  content without their code; `tools/backup.php restore --trust-application` installs it on a new server. Code is
  written file by file with complete saved copies first, atomic replacement and OPcache invalidation, and files not in
  the backup are removed. The rollback puts back every file and checks its SHA-256.
- Backup format 3:
  - a file inventory (size, mode, time; sizes checked against the ZIP);
  - website identity (name, title, tagline, description, URL, logo, favicon and site icons included, favicon thumbnail);
  - creator details and counts per content type;
  - facts read inside the database snapshot (roles, statuses, broken links, media references);
  - a SHA-256 of every table's rows.
  Format 1 and 2 backups are still read and restored.
- Restore verification:
  - every table's content compared with the backup row by row (users and password hashes included);
  - relationships and accounts per role compared with the backup;
  - every media file the database refers to exists;
  - application files identical, with none extra;
  - the admin sign-in page answers.
- Restoration report per component (identity, branding, database, articles, pages, categories, tags, links, users,
  roles, comments, media, menus, SEO, settings, media files, defaults, application) and per verification, from the
  actual results. Shown after a restore, in the history and on the command line.
- Verified rollback: the tables with their row counts, every foreign key and every application file are checked
  afterwards, and the failure report includes the result.
- Importing an archive that is already in the history is refused.
- Dashboard: favicon and site per backup, Database / Media / Application chips, the creator from the manifest; details
  and the restore summary show identity, branding, creator, contents and the application files.
- Table discovery reads `CREATE TABLE` from every PHP file under `src/` at any depth and from `database/migrations/`.
- `tools/backup-test.php` groups 35 and 36; the older groups follow format 3 (application `.htaccess` files are
  allowed, the inventory catches a changed size, distinct copies are used for re-imports).

### Fixed (backup restore on hosts with cURL functions disabled)

- A restore failed in stage 5/6 and was rolled back with “Call to undefined function App\Backup\curl_exec()” on
  hosts that list `curl_exec` in `disable_functions` while `curl_init` stays available. The home page check
  only tested `curl_init`. It now uses `App\Http`, which picks cURL only when every function it needs can be called,
  falls back to PHP streams, and reports why when neither is available (the restore then completes with a warning).
- Verification also fails on a missing restored folder (it was skipped), checks the core tables, the entry files and
  a restored `config/brand.php` without HTTP, fails on a PHP error page, follows redirects on the site's own host and
  reports timeouts by name.
- Every other cURL caller (notifications, push, IndexNow, SEO analyzer, site crawler, YouTube, ffmpeg installer)
  checks the functions it uses and reports “cURL is not available” instead of a fatal error.
- Failed restores log the error's class, file and line, the stage, the recovery snapshot and the HTTP client.
- `tools/backup-test.php` group 34 (44 checks): cURL enabled, `curl_exec` disabled, all cURL disabled, no
  `allow_url_fopen`, timeouts, HTTP 500 and PHP error pages over both clients, redirects, a deleted file or folder
  before verification, a real database failure, a corrupted archive; each failure rolled back with the snapshot kept.
- `tools/analyzer-test.php`: the timeout check waits until its test server listens (it raced a 0.4 s sleep).

### Added (article experience)

- Admin → System → **Article Experience**: site switches for reading progress, reading time, word count, key takeaways,
  “Listen to this story”, text size, share, author box, corrections log, related stories, Read Also cards,
  WhatsApp / Telegram channel box, relative times and click-to-load embeds; channel box settings; breaking-ticker
  headlines with time windows and priority; ad placements off on every story. See docs/ARTICLE-EXPERIENCE.md.
- Article editor → **Article experience & engagement**: per-story overrides (site value shown), key takeaways (add,
  reorder, live preview, suggestions that need an editor's check), Read Also picker that inserts a card at the cursor,
  corrections & updates log, recorded audio, ad placements off, “Preview the article experience”.
- Story page: takeaways, speech player (Web Speech API, chunked, pause / resume / stop / speed, page-language voice,
  hidden where unsupported), A− / A+ / Reset (story text only, remembered without layout shift), author box from the
  author record, corrections log, Read Also cards, channel box, relative times with exact `datetime`, click-to-load
  YouTube / Vimeo / Dailymotion / X / Instagram / TikTok.
- NewsArticle `correction` (CorrectionComment) for visible corrections and clarifications.
- Ad placement “Above the related stories”; ad containers carry `.ad-slot-leaderboard`, `.ad-slot-in-article`,
  `.ad-slot-sidebar`, `.ad-slot-responsive`; previews show placeholders instead of ads.
- Migration `article_kit_v1`; `tools/article-kit-test.php` (65 checks, in CI).

### Changed (article experience)

- Breaking ticker: stories marked “Breaking” leave it after 24 hours (configurable), headlines can be scheduled, and
  readers can close it. Before, a story marked “Breaking” stayed in the bar forever.
- Reading time is counted from the story body on every page view.
- Phones: focused items stay clear of the bottom navigation bar (`scroll-padding-bottom`).

### Added (backup & restore v2)

- Backup types: full website, database only, files only, custom parts; descriptive download names
  (`ridhu-full-backup-2026-11-20-143000.zip`); restore everything in a backup, only its database or only its files.
- Credentials (API keys, tokens, private keys) left out of unencrypted backups by default and kept from the server on
  restore; carried inside encrypted backups. Moving a site: a backup from another address keeps this server's address
  settings and credentials unless the administrator chooses otherwise.
- Independent verification report: archive, checksums, dump readable, files complete, metadata, a test restore into
  isolated tables, restorable; stored with the backup and shown in Details.
- Failure reports (failed stage, completed stages, recovery result, next step); refusal of a backup without an active
  administrator; PHP limits in the preflight; warnings about credentials a fresh server lacks.
- Scheduling: time of day, weekday, month day, every N hours, contents; retention by age and total storage; CMS/email
  notifications to administrators about failures, low storage or every automatic backup.
- Import: drag and drop, real speed and time left, automatic retries, resume after an interruption or a reload.
- Dashboard: next automatic backup, failures in 30 days, storage against its limit, contents filter and column.
- Manifest format 2 (scope, secrets policy); format 1 archives are still read. Migration backup_v2 (columns of the
  backup tables only). tools/backup-test.php: 259 checks.

### Added (newsroom collaboration)

- Several authors per story: byline picker in the editor (search active staff, roles, drag-and-drop or arrow ordering,
  primary author, duplicates and suspended accounts refused); roles shown to readers set in System → Newsroom
  Collaboration. Public byline "By A, B and +N contributors" (expands to everyone), one author box per author, NewsArticle
  `author` with one Person per credited author in byline order, one `article:author` tag each; author pages, feeds and
  the author sitemap include co-credited stories.
- Assignments: reporter, team (contributors, reviewers), editor, priority, deadline, instructions and status that
  follows the workflow; News → Assignments desk; deadline reminders.
- Safe editing: story versions with locked, three-way merged saves (different fields and paragraphs combine; the same
  ones become a conflict that is kept and resolved field by field and paragraph by paragraph; a stale save never
  overwrites a newer version), private autosaved working copy on the server and the device with recovery, save status,
  presence (editing / reviewing / viewing), "updated by" notices.
- Revision history: every change with who, when, changed fields and their previous and new values; view, compare
  (word level), restore as a new version.
- Internal comments: general and paragraph comments, replies, resolve / reopen, @mentions, suggested edits applied on
  the server as new versions.
- Notifications: bell and Notifications page, per-event preferences for the CMS, email and browser push; de-duplicated,
  never for autosaves.
- Optional two-step approval; new rights Assignments and Bylines & credits (People → Permissions). See
  docs/NEWSROOM-COLLABORATION.md. Migration collab_v1; tools/collab-test.php.

### Changed (newsroom collaboration)

- Reporters and authors open the stories they work on (credited, on the team or assigned), not only their own.
- "Reject" is now "Request changes" (status label "Changes requested").
- Bulk edits, SEO Analyzer fixes and tag renames are recorded as revisions.

### Changed (story page layout)

- Listen to this story, rebuilt on the device's own speech engine (Web Speech API, no outside service): reads the
  headline, summary and visible story text once and in order (ads, captions, tables, Read Also cards, interface
  labels and hidden text left out; repeated paragraphs and sentences once), short sentence-based pieces with a pause
  between paragraphs, amounts / abbreviations / units in full; prefers an installed Indian English voice, voice list,
  speeds 0.75×–2× (remembered), Play / Pause / Resume / Stop with progress and status, one session per page, recovery
  after outside interruptions, a message where speech is not available. Fixes: a second click restarted the story;
  resume after a paragraph break re-read the finished piece; "₹1,200 crore" was read "1,200 rupees crore".
- Share buttons: seven equal squares that shrink to fit narrow phones instead of wrapping; Copy link shows
  "Copied!", is announced, and works without the Clipboard API; Share uses the device's share sheet, else copies the
  link (it used to open Facebook).
- Text size: the buttons show their limits on load (A− at 90 %, A+ at 130 %, Reset when not changed).
- Source line: several sources listed, web addresses as links (shortened for display, wrap on phones).
- The share block and the author box share one divider (no double line); the Listen row and the size buttons share a
  row on phones from 360px and stay beside the open player on tablets and desktops.
- The story column fills its grid track (layout width minus the sidebar and gap): the separate 760px limit on the
  story and the 720px limit on the text, source line, takeaways, corrections, channel box, contents and video embeds
  are gone, so everything lines up with the headline and the hero image. From 1200px: 836px story, 32px gap, 300px
  sidebar (was 760px + 108px of empty space); static pages keep their 720px reading measure.
- Story and section pages show the sidebar beside the content from 900px (was 769px); 900–1199px uses a 260px
  sidebar. Below 900px the story uses the full width and the sidebar widgets follow it in two columns on tablets,
  one on phones, with no empty space under short widgets. The sidebar is sticky only from 900px.
- Byline: the avatar stays level with the first line when the name and role wrap; the date dots are gone, so a
  wrapped date line no longer starts with a stray dot.
- About the author: the name and role sit beside the avatar, the bio, Covers and links below them; on phones the bio
  uses the full width. Bio excerpt 40 words; the “All stories by …” arrow stays with its text.
- Web Stories in a story: five cards fill the row on desktop, four on tablets, a swipeable row with the next card
  peeking on phones (scroll snap, no page scroll).
- Section headers (“Related stories”) move the “More … news” link to its own line instead of breaking the heading.
- Tables in story text keep a minimum cell width (7em) and scroll inside themselves instead of squeezing every column.

### Added (integrations & monetization)

- Admin → System → **Integrations & Monetization** (admins only): Overview with status, quick switches and **Test
  configuration** (checks settings and fetches the live homepage, newest story and /ads.txt); Google AdSense (loader
  once, account meta tag, Auto ads or units only, consent behaviour) with **ads.txt** editor, validation and publishing
  at /ads.txt; Google Analytics 4; Google Tag Manager (head script, noscript after `<body>`, dataLayer values);
  Search Console / Bing / Meta / Pinterest / Yandex verification tags and files; advertising rules; **custom code** for
  `<head>`, after `<body>` and before `</body>` with page, story, category, device and consent targeting, priority,
  script loading, versions; cookie consent banner with Google Consent Mode v2; advanced (emergency switch, previews,
  error pages, Content-Security-Policy hosts); activity log with before / after and restore. See docs/INTEGRATIONS.md.
- Ads: types (image, AdSense unit, custom HTML, third-party script, sandboxed iframe), devices, priority, reserved
  height, per-visit cap; new placements (below the navigation, above / below the headline, below the photo, after the
  story, sidebar top / bottom, category and tag pages, search page; footer ad on every page). “No ads on this story”.
- Migration `integrations_v1`; `tools/integrations-test.php` (111 checks, in CI).

### Changed (integrations & monetization)

- The Content-Security-Policy is built by `App\Integrations\Csp` (same base policy; public pages add the hosts of
  enabled integrations). Before, AdSense was blocked by the policy.
- Analytics, Google Ads tag and verification fields moved from Site Settings → Tracking & Analytics to Integrations
  (same settings keys, nothing lost).
- Ad changes (also bulk on / off and delete) are logged.

### Fixed (integrations & monetization)

- The in-article ad could be placed inside a quote or list item (it split the story at any `</p>`); it now goes only
  between two top-level paragraphs.

### Fixed (responsive layout)

- Media Library list view overflowed at 320px: the desktop `min-width:200px` of the name column outranked the card
  layout's `min-width:0`.
- Tags: the search box became 220px tall on phones (an inline flex basis inside a stacked `.page-actions`); stacked
  page actions can no longer grow vertically.
- Site icon file table stuck out of its panel at 320px (long file names now wrap).
- Smallest text size is 12px (`--fs-2xs` was 11px on the site and in the admin; sitemap page labels too).
- Card view of admin tables: the selection checkbox sits beside the row instead of on a row of its own; card labels no
  longer include screen-reader text such as "(sorted descending)"; the row-number cell is hidden.
- Comments and Live Blogs lists use the card view on phones (the comment text was cut off).
- Dashboard: two columns of numbers down to 320px.

### Added (responsive tests)

- `tools/a11y/responsive.mjs`: every page at 9 viewports (320×568 … 1920×1080) for sideways scrolling, elements
  outside the viewport, text under 12px and JS errors.
- `tools/a11y/responsive-behaviour.mjs`: admin drawer (backdrop, scroll lock, Escape, focus trap and return, closes
  after navigation), tablet icon rail, laptop rail, account menu and media picker inside the viewport, media cards
  keep their size when selected, bulk toolbars fit; public drawer and sticky header.

### Added (live blogs)

- News → Live Blogs: six numbers, search, status and date filters, sorting, pagination and bulk actions (Go Live,
  Pause, End Coverage, Trash, Export). Columns: Article, Status, Updates, Last updated, Created by, Actions.
- Quick update box (fetch, no reload, Ctrl+Enter, one update per submission even on double clicks or retries) on
  Live updates and in the live blog's editor; list actions without a reload; Move up / down; Send push per update;
  coverage buttons; standalone HTML snippet.
- Editor: coverage title and description, default order, quick-update default, push for important updates.
- Readers: relative times, Jump to latest, Refresh, Headlines only, Share, `#update-N` links that load, scroll to and
  highlight the update below the sticky header, "N new updates available".
- `GET /api/v1/live/{id}` (published updates only, rate-limited).
- Scheduled coverage goes live at its start time; coverage never ends by itself.
- LiveBlogPosting: coverage description as `description`, a headline for every update.
- Migration `live_v2` (columns `title`, `description`, `default_order`, `auto_publish`, `notify`, `sort_key`,
  `client_token`, `push_id`). Tests: `tools/live-test.php` (97 checks, in CI).

### Changed (live blogs)

- Admin coverage labels: Scheduled, Live, Paused, Completed (stored values unchanged; readers still see
  “Upcoming” and “Coverage ended”).

### Added (ffmpeg)

- Media Settings → Install ffmpeg: downloads pinned, SHA-256-verified static ffmpeg and ffprobe builds into
  `storage/bin` (for hosts without ffmpeg), tests them, and the image engine and web story video processing use them
  when the system has no copy. Remove button; problems (no Linux, no proc_open, no curl, no disk space) are explained.

### Fixed (Media Library)

- Selecting a file collapsed its card (and broke the row in list view): the selection class `.sel` was also the admin's
  form-control class, so a selected card became a 36 px tall "input". The state is now `.is-selected` and only draws a
  ring and a tint; the grid is identical with 0, 1 or all files selected.
- The grid and the dashboard's Recently uploaded touched the left edge of their panel: the list reset `ul[class]`
  out-ranked their padding. It now has element specificity (`ul:where([class])`), so component classes set their own
  padding and list style (the SEO analyzer's item lists show their bullets again).
- Media Library layout consolidated (one spacing scale, no duplicate rule blocks, no negative margins); equal card
  heights; card details show dimensions, size and date (format in the card header); tabs stay visible on phones.

### Added (Media Library)

- Selection kept across grid / list, thumbnail size and density switches; active-filter chips with result count and
  Reset; Usage column in list view and a compact row layout on tablets and phones; light / dark checkerboard for
  transparent images; Retry for failed uploads; the library updates in place after uploads; Copy URL works without HTTPS.
- `Media::count()`: the library page runs one COUNT and one page query instead of two of each.

### Fixed (media thumbnails)

- One shared thumbnail component (`.media-thumb` in admin.css) for the Media Library grid and list, Dashboard →
  Recently uploaded, the media picker, gallery covers and items, Media Trash and image-field previews: fixed box shape,
  12 px of inner space, the image centred with max-width / max-height and object-fit: contain (never cropped,
  stretched or enlarged), checkerboard for transparent images. Root cause of the cramped and clipped previews:
  `width/height: 100%` on an image inside an aspect-ratio grid box resolved to the image's own height, so square and
  tall images overflowed the box and lost their top and bottom spacing. Featured-image and Appearance previews show the
  whole image instead of a cropped background. Unused `.media-item` / `.wp-thumb` rules removed.

### Added (push notifications)

- Push Notifications rebuilt as a complete system (Admin → Push Notifications, see `docs/PUSH.md`): overview,
  composer with template and story placeholders, every notification option (icon, image, badge, two buttons, click
  behaviour, priority, TTL, language, direction, tag, stay on screen, silent, metadata), audience by device, browser,
  group or test devices, send now / schedule / draft / test, live previews for Chrome, Edge, Firefox, Android and
  Safari, and a summary before sending.
- Delivery queue (`App\Push\Sender`): cron-driven, rate-limited, parallel, one sender at a time, never twice
  (unique delivery rows), retries with back-off for 429 / 5xx, expired (404 / 410) and invalid (400 / 403) handling.
- History with recipients, accepted, failed, expired, shown and click receipts (HMAC-signed, counted once), filters,
  date range, live progress, approve, cancel, retry, duplicate.
- Subscribers: statistics, browsers, devices, growth, search, filters, CSV export without endpoints or keys, groups
  (topic-ready), test devices.
- Templates (six types, one default each), Icons & branding (generated icon, badge mask and image), Settings
  (prompt position / delay / page views / re-ask, footer on / off button, defaults, approval, rate, retention, VAPID
  subject, key replacement, test send).
- Automatic article notifications per story (site setting / send / do not send, custom text), Breaking and Scheduled
  templates, manual approval.
- Website: configurable invitation, reader's on / off button in the footer, permission states respected; service
  worker shows images, badges and buttons, follows the click behaviour and reports shown / clicked.
- `tools/push-test.php` (62 checks, fake push service, decryption and VAPID verification, optional `http_ece`
  cross-check); CI runs it.

### Fixed

- `install.php` no longer declares a global `go()` function, which clashed with the Swoole extension's `go()` on hosts
  that load it.

### Changed (sign-in and installer)

- Sign-in page redesigned with the website's design system (site.css tokens and components, Branding colours,
  interface and editorial fonts): logo, link back to the website, labelled fields with inline errors, show / hide
  password, Caps Lock hint, client-side checks, a loading button that blocks double submission, "signed out" notice,
  a separate message for too many attempts (with the wait time) and a friendly message for an expired form. The
  Font Awesome icons now load on this page (the eye icon was missing).
- Unknown accounts take as long to reject as wrong passwords (dummy bcrypt check); one message for both.
- Change password is its own form in My Profile: current password required (same per-IP throttle as sign-in),
  new password twice, strength meter and rule list; the session id is renewed.
- One password policy (`App\PasswordPolicy`) for the installer, Change password and Users: 10+ characters, three
  character types or a 16+ character passphrase, not common, not containing the username or e-mail name.
- `install.php` is a seven-step wizard (requirements with fixes, database with Test connection and cPanel prefix
  help, website, administrator, options and review, real installation stages, completion with security checks).
  Logic moved to `src/Installer.php`. CSRF on every form, separate SameSite=Strict installer session, no password
  ever written back into a page, database errors without driver text, no database created unless asked, existing
  CMS tables replaced only after typing the database name, `config/config.php` written atomically with mode 0640
  and never over an existing file, a stage lock against parallel runs, a CSP that allows no inline script.
- New `tools/install-test.php` (53 checks) drives the wizard end to end; CI uses it.

### Added (deployment)

- cPanel Git Version Control deployment: `.cpanel.yml` runs `tools/deploy/cpanel-deploy.sh`, which copies only
  changed files into the document root (atomic writes, backup of every replaced file, log and manifest in
  `~/.ridhu-deploy/`), never deletes anything, never writes `config/config.php`, `config/config.local.php` or the
  install lock, never overwrites uploads, storage or `config/brand.php`, deploys `install.php` and
  `database/install.sql` only until the site is installed, deploys `database/admin/` as `admin/`, and merges
  `.htaccess` (cPanel PHP handler blocks kept, canonical `https://www.` host). See `DEPLOYMENT.md`.

### Added (website icon)

- Settings → Branding → Website icon: one square image generates favicon.ico (16/32/48), PNG favicons, the Apple
  touch icon, Android and Windows tile icons, site.webmanifest and browserconfig.xml, with contain / cover, background
  and padding options, a checked preview before generating, a file list, regenerate and remove. Sets are versioned
  folders (cache busting), built and verified before they replace the current one. The icon is used on the website,
  admin, sign-in page, manifest, feeds and API, and replaces the site-name initial in the admin sidebar. `/favicon.ico`
  serves the current icon. See `docs/BRANDING.md`.

### Fixed (Media Library)

- Thumbnails show the whole image, centred, never cropped, stretched or enlarged (`object-fit: scale-down`) in the
  library grid and list, Recently uploaded, galleries and the image pickers; transparent images get a checkerboard.
  Grid cards have a selection row above the thumbnail (the checkbox no longer covers the image), even spacing and
  consistent heights on every screen size.

### Fixed (branding colours)

- Button, Icon and Footer colours had no effect. The theme wrote variables the stylesheet never used (`--btn`, `--icon`,
  `--footer-bg`), and buttons were hard-coded to black with a primary-colour hover. Each Branding colour now has its own
  variable (`--color-primary`, `--color-button`, `--color-icon`, `--color-footer`, `--color-heading`), applied to its own
  elements, with hover, active and focus shades derived from the button colour. Button and Icon no longer silently
  fall back to the primary colour; following it is an explicit option. The settings form has a synchronised picker and
  HEX field, a live preview, per-colour reset and reset all. Saving clears the page cache. See `docs/BRANDING.md`.

### Changed (typography)

- New website typography: Montserrat for the interface (logo 800, navigation 600, labels 700, metadata 400, buttons 600,
  footer) and Faustina for editorial text (headlines 700, article body 400). Centralised as `--font-ui` / `--font-editorial`
  with a role map in `site.css` §18; one Google Fonts request (variable fonts, only the weights used, `display=swap`) and
  metric-matched local fallbacks (no layout shift when the fonts arrive). Appearance → Typography now chooses the font
  of each role. Error pages and the sitemap pages follow; the admin and web stories keep Inter. See `docs/APPEARANCE.md`.

### Added (bulk actions)

- Checkbox selection and a bulk toolbar on All News, Comments, Categories, Tags, People, Ads and Messages: select rows,
  a page, or every record matching the filters; the selection survives pagination and filtering; only actions that fit
  the selection are offered. Jobs run on the server in batches with a per-record report (done, failed, skipped, each with
  its reason), retry of failures, cancel, activity log and CSV export. Section-specific actions, permission checks per
  record, one transaction per record, no duplicate processing. See `docs/BULK.md`.
- Stories have a Trash: *Move to Trash* (also the row button) and *Restore*; permanent deletion only from the Trash.
- Comments can be disabled per story (`articles.comments_closed`).

### Changed

- The comments list uses the shared bulk toolbar instead of its own "With selected" form.

### Added (Backup & Restore)

- *Admin → System → Backup & Restore*: full backups (database snapshot, uploaded media, Media Trash, website defaults) as a
  verified ZIP with a manifest and SHA-256 for every entry; optional AES-256 encryption; download, import (chunked upload,
  every check before it is listed), verify, details, delete, search and filters. Restores run in six stages: preflight,
  recovery snapshot, staging, an atomic table and folder swap under maintenance mode, verification and completion. Any
  failure, including a killed process, is rolled back from a journal. Scheduled backups with retention, a backup before CMS
  updates, `tools/backup.php` (CLI) and `tools/backup-test.php` (end-to-end tests, also in CI). See `docs/BACKUPS.md`.
- `App\Cms::VERSION` (1.1.0): the CMS version recorded in backups.

### Fixed (sitemap presentation)

- XML sitemap stylesheet and the /sitemap/ HTML view share one stylesheet and header (`sitemap_css()`, `sitemap_brand()`):
  the logo is shown when configured, otherwise the site name, never both; serial numbers no longer wrap one digit per line
  (a page-wide `overflow-wrap:anywhere` is now limited to URL cells); headings line up with their columns; dates stay whole;
  tables scroll inside their own box instead of widening the page; on phones URLs wrap within the screen. Links use the
  site's brand colour and the page language follows the site. The XML sitemaps themselves are unchanged.
- `tools/a11y/audit.mjs` kept only the part of a URL before a second "=".

### Changed (brand-independent CMS)

- No website brand is built into the CMS. A fresh install is neutral: name, logo, colours, contact details, social links and
  publisher type come from *Admin → Settings* / *SEO*; `config/brand.php` holds neutral defaults; with no logo the site name
  is shown as a text wordmark. The CMS product name (`cms.name`, default “Ridhu CMS”) is separate and shown in the admin,
  login page and installer. See `docs/BRANDING.md`.
- The Blue Tick News demo moved to `database/demo/` (`demo.sql`, `identity.php`) and `assets/demo/`; `install.sql` is schema
  plus neutral starter data. The installer offers *Install demo content* (off by default) and asks for the timezone.
  Demo-history upgrade steps run only on demo installs; existing installations keep their look unchanged.
- Structured data uses `Organization` unless the site is a news publisher; news wording in feed and tag titles follows it.
- Static 5xx pages are generated from the site identity (no longer committed) and refreshed when Settings are saved.

### Added

- Optional watermark for images and web story videos (logo and/or text, position, opacity, size), off by default.
- `tools/brand-check.php` and a CI job that installs through `install.php` and checks for any demo branding.

### Fixed

- The web installer could not import `install.sql` (a `;` inside a comment split a statement); comments are now skipped.
- Error pages used the default site name instead of the one saved in Settings; the manifest short name was a leftover
  “BV News”; the footer showed an empty Contact column without contact details.

### Removed

- `database/schema.sql` (outdated alternative schema with demo users) and the unused `site.webmanifest`.

### Fixed (image processing)

- Diagnostics report the image engines of the PHP that serves the site: Imagick, ImageMagick, GD with its real formats,
  ffmpeg, the active engine and WebP / AVIF output, with install commands for the detected system. A missing Imagick is a
  warning when GD or ffmpeg works, not a failure; a PHP that cannot load extensions is identified as such.
- The optimiser, responsive sizes and the image editor choose an output format an engine can really produce (WebP, else the
  original format); with no usable engine the upload is kept as is and marked *skipped* instead of *failed*.
- The installer accepts Imagick or GD (GD was required).
- Imagick runs with resource limits and a decoder fixed to the verified format; PNG uploads with a corrupt header are refused;
  brand images in Settings must pass a content check and a 4096 px limit.
- `tools/image-test.php`: real conversions per engine combination, run in CI with Imagick and ffmpeg.

### Fixed (site audit)

- Admin tables: sortable column headers no longer break the column layout (a `.th-sort` class clash with the media
  library turned every sortable `<th>` into a flex box). Sorting now uses a real button in each header, works with the
  keyboard and reports `aria-sort`; the media list's sort links use `.th-sort-link`. Every admin table has an accessible name.
- Category picker in the editor can be used with the keyboard (the checkboxes were `display:none`); the main-category star
  is named per category and no longer sits inside the checkbox label.
- Touch screens: 44 px targets for buttons, icon buttons, pagination, chips, footer, sub-nav and ticker links
  (one-line text links get a transparent 44 px hit area); form text is 16 px so iOS does not zoom on focus.
- Phone search fields on the search and 404 pages no longer collapse to 22 px.
- Markup errors from the W3C checker: `aria-label` on plain `span`/`div`, block elements inside `<span>` (author list,
  comment menu, media settings), fake tab widgets (messages filter, menu switcher), a label wrapping several controls
  (settings logos), a duplicate `id="content"` that broke the skip link on SEO Audit, a required select without a placeholder.
- Layout shift: ad images get their real size; a remote lead image holds a 16:9 box until it loads; `100dvh` fallbacks.
- YouTube click-to-play builds the iframe from a validated video id; the editor's word count parses HTML inertly.
- Footer "Web Stories" link points at `/web-stories/` instead of a redirect; `rel="noopener"` on two admin links.

### Added (SEO Analyzer)

- **SEO Analyzer** (Admin → SEO & Distribution, `docs/SEO.md`): on-page SEO and AI-readiness checks for a published URL
  (SSRF-safe fetcher), an unsaved article draft (live in the editor sidebar) or pasted HTML/Markdown; weighted scores,
  prioritised fixes with exact elements, four confirmed one-click fixes, saved reports with history, comparison, re-run and
  PDF/JSON export.
- `tools/analyzer-test.php` (run in CI).

### Fixed

- Google Fonts link in the public header used a bare `&` in an attribute.
- The editor's "Structured data" link opens the inspector for the article's address.

### Added (SEO round 3)

- Redirect manager, Structured Data inspector and SEO Audit pages (admin); daily site crawl with metadata and JSON-LD checks.
- Configurable robots.txt policies for search, AI search, user-fetch and training crawlers.
- Per-article schema type, author expertise and profiles in Person schema, copyright only for own reporting.
- Breaking news RSS/Atom/JSON feeds; H3 entries in the table of contents; article source shown on the page.

### Changed

- Tags and the source line are no longer generated from the headline; existing records are unchanged.

### Added (archives)

- `/article/`, `/category/` and `/tag/` directories (`docs/ARCHIVES.md`): database-driven, searchable and filterable, crawlable numbered pages with Load More on top, CollectionPage/ItemList structured data, listed in the page sitemap and linked from the footer and mobile menu.
- Category pages show the description and related categories; tag pages show related tags; both validate `?page`.
- URL hygiene: trailing-slash and duplicate-slash 301s, `?page=1` 301, out-of-range pages 404, tags without published articles 404, renamed categories and tags keep a 301.
- `tools/site-crawl.php`: internal link, asset and canonical audit.

### Added (admin dashboard and media library)

- **Dashboard**: real counts for articles (published, drafts, scheduled, pending verification), comments, media files and storage, web stories, authors and reporters; publishing activity, recent articles, comments, messages and uploads, quick actions, system health, storage breakdown.
- **Sidebar** regrouped (Main, News, Engagement, Assets, People, SEO & Distribution, System) with existing modules only; icon rail on tablets, off-canvas drawer with overlay on phones, Esc closes it.
- **System**: health checks, cache management, activity log (media + SEO events).
- **Media library** (`docs/MEDIA.md`): gallery and list views, filters, sorting, multi-select bulk actions, upload queue with progress and cancel, duplicate detection, verified WebP optimisation (Imagick / GD / ffmpeg), responsive sizes used in `srcset`, originals kept in a Trash with 24 h retention, usage protection, rights and licence metadata, image editor (crop, presets, rotate, flip, resize, save as new), galleries with `/gallery/{slug}` and `[gallery id=N]`, Media Settings, background jobs.
- Article lead images take alt text, caption, credit, creator, copyright and licence from the library when the article has none.

### Changed (web stories, second round)

- **Visual story editor**: page thumbnails with drag-and-drop, a 9:16 canvas with text, image, shape and video elements (drag, resize, keyboard nudging, layers), properties panel (focal point, captions, credit, animation length and delay, links, page timing, sound, page button), undo/redo, page preview with animations, save without reload, nine page templates. Old stories open as element pages.
- Story addresses are now `/web-stories/{title}-{id}`; `/web-story/{slug}` and changed slugs answer 301.
- Story tags, category and tag archives, trending stories, related articles on the closing page, story feeds (RSS, Atom, JSON, per category), image entries in the story sitemap, archived stories, duplicate.
- Video and caption uploads (bytes checked with finfo and ffprobe, H.264/VP8/VP9/AV1 only, 60 s, poster frame made with ffmpeg).
- Story report with Valid / Warning / Error / Not applicable / Not tested for fields, pages, media, the official AMP validator, amp-story markup, structured data, meta tags, HTTP status, indexability, sitemap, feed and links. Publish and Schedule run it first and stop on errors.
- `modified_at` changes only when visible content changes. Analytics separate measured views from computed averages.
- `amp-story-bookend` is not used: it is no longer part of AMP and the validator rejects it.

### Added (web stories)

- **Web Stories as real AMP stories** (`docs/WEB-STORIES.md`): each story is a valid `<amp-story>` page at `/web-story/{slug}` (checked with the official AMP validator), with portrait/square/landscape posters, publisher logo, photo/video/colour pages, animations, buttons, auto-advance, sound, live-story support, `NewsArticle` structured data, its own Content-Security-Policy, and a closing page. The 9 existing stories keep their content and now validate as AMP.
  - Admin → Web Stories: visual editor (page list, preview, per-page fields, reorder, duplicate), workflow with review/schedule/publish/archive, `web_stories_publish` permission, poster and logo size checks, AMP validator integration, story categories, analytics, settings.
  - `/web-stories/` discovery page (featured, latest, categories, pagination); posters on the home, article and category pages open in the official `amp-story-player`; 301 from `/web-story` and `/web-stories.php`.
  - Sitemap `lastmod` for stories now follows editorial changes (page views used to change it).
  - CI validates a seeded story and checks the structured data of a story and a live blog.

### Added (live blogs)

- **Live Coverage** (`docs/LIVE.md`): live blogs with their own updates (heading, text, photo with alt text, video, source link, type, important, pinned), a composer with preview, drafts, approval, scheduling, correction that keeps the original time, pin/unpin, unpublish and delete; coverage times and state; automatic refresh for readers (revision based, backoff, pause when hidden); newest/oldest views; `LiveBlogPosting` structured data from published updates only; structured data preview; `tools/a11y/schema-check.mjs` vocabulary checker; permissions `live` and `live_publish`.

### Added (error handling)

- **HTTP error system** (`docs/ERRORS.md`): pages for 400, 401, 403, 404, 405, 408, 410, 413, 414, 415, 422, 429, 500, 501, 502, 503 and 504, each sent with its real status code, `noindex`, no redirect, correct caching, `Retry-After` on 429/503 and `Allow` on 405. Themed page (search, popular and trending news, useful links) for not-found type errors; plain standalone page for server errors and the admin.
  - Detection: unknown method → 501, address over 2,048 characters → 414, broken UTF-8 query → 400, oversized POST → 413, deleted published story → 410, admin data request without a session → 401, missing permission → 403, database down → 503 (served without the database), uncaught exception → 500 (details only in the server log).
  - `/errors/500|502|503|504.html` fallback files for the web server, proxy or CDN; `.htaccess` `ErrorDocument` for every code; nginx/CDN instructions.
  - Admin → Settings → Error Pages: edit headings and texts, illustration upload, useful links, recommendation toggles, preview, restore defaults, publish fallback pages, error log (filter, search, sort, pagination, counts, redacted addresses, retention and cleanup), live HTTP status checks. `tools/http-status-check.php` runs the same checks (also in CI).

### Fixed

- **Comment delete and report dialogs showed on every article page**, stacked on top of each other over the footer, and Cancel did nothing. Cause: the CSS reset `dialog { display: block; }` overrode the browser rule that hides a closed `<dialog>`, so both closed dialogs rendered as page content; `.close()` on a dialog that was never opened does nothing, and their buttons sent requests with no comment selected. The reset no longer includes `dialog`, and the dialogs are rebuilt on one modal controller (states `closed`, `delete-confirmation`, `report-form`): opened only by a click, one at a time, fixed and centred with a backdrop, page scroll locked, Escape / Cancel / close button / backdrop click close it, focus kept inside and returned to the trigger, the selected comment quoted, one request per confirmation.
- Report explanations over 500 characters are refused instead of cut off; comment id 0 or non-numeric answers 400; reports and author deletions are written to the moderation log; signed-in staff with the Comments permission can delete any comment from the story page (logged).

### Added

- **Threaded comments** (`docs/COMMENTS.md`): replies to comments and replies (configurable depth), thread lines, collapse/expand with reply counts, "View more replies", Load more, sorting (newest, oldest, most liked), likes, reports with reasons, edit and delete of your own comment (soft delete keeps replies under a placeholder), copy link, character counter, per-field errors that keep the typed text, works without JavaScript.
  - Admin → Comments: All, Pending, Approved, Rejected, Spam, Reported and Deleted tabs; search (text, name, email, IP, story), story filter, sorting, pagination, bulk actions, edit, full conversation view, report review, moderation history.
  - Admin → Settings → Comments: on/off, guests, approval, replies and depth, likes, reports and auto-hide threshold, default order, page sizes, length limits, link limit, rate limit, edit window, delete, blocked words.
  - Spam protection: honeypot, timing check, per-person and per-IP rate limits, duplicate detection, link limit, blocked words, capitals and repeated-character checks.
  - schema.org `Comment` objects nested in the `NewsArticle` JSON-LD, built from the same rows as the page.
  - Existing comments kept; the table is extended in place on first request.

- **WCAG 2.2 Level AA accessibility implementation** (`docs/ACCESSIBILITY.md`):
  - Semantic landmarks on every page (`<main>`, `<header>`, `<nav aria-label>`, `<aside aria-label>`, `<footer>`, `<address>`); unique labels for advertisement asides.
  - Skip link on every public and admin page; one `<main id="main-content">` per page.
  - Per-field server-side form errors on the contact and comment forms (`aria-invalid`, `aria-describedby`, `role="alert"` per field).
  - `aria-required` on all required inputs.
  - Breaking news ticker pause/play button (`aria-pressed`), stopped automatically for `prefers-reduced-motion` users.
  - Web story player: `<main>`, slide `<section aria-roledescription="slide">`, pause/play button, keyboard arrow navigation, end screen made `inert` until reached.
  - Admin modal system (`database/admin/a11y.js`): focus trap, `inert` background, Escape to close, focus restore; used by all dialogs.
  - Scrolling regions without focusable children promoted to `role="region" tabindex="0"` with an auto-generated accessible name.
  - Sitemap HTML view: image links have `aria-label` with the filename.
  - CodeMirror textareas labelled with `aria-label`.
  - `RidhuA11y.announce()` for plain-text live-region announcements.
  - `@media (prefers-reduced-motion: reduce)` in both public and admin CSS; reading progress bar hidden; ticker static.
  - Mobile drawer is a `role="dialog" aria-modal="true"` region with an `inert` page background.
  - `tools/a11y/audit.mjs` (axe-core 4.14 and custom checks) and `tools/a11y/keyboard.mjs` (scripted keyboard and behaviour checks). Both run in CI against public pages.
  - Media library: editable alt text, title, caption and description for each image.
  - Form field borders raised from 1.56:1 to 3.45:1 contrast; solid admin focus ring.
  - Not done: screen reader testing, Lighthouse/WAVE, optional preferences panel. This is not a WCAG conformance claim; see `docs/ACCESSIBILITY.md`.

- **Footer redesign**: brand column (logo, about text, editorial identity line, bordered social buttons), category grid that adapts to width, company links, contact details with icons (mailto/tel, optional Google Maps link), editor and PRGI details, and a three-part bottom bar (copyright with the current year, legal links, developer credit). Four columns on desktop, two on tablets, one on phones with 40 px tap targets. Semantic `<footer>`, `<nav>`, `<section>`, `<address>`.
- Footer options in Appearance → Footer: show/hide the columns, identity line, text and link colours, credit visibility. Site Settings: Telegram and LinkedIn URLs, office Google Maps link; social and map URLs must be https.

### Changed

- The footer credit reads “Developed by Jaydatt Khodave” and links to https://jaydatt.pages.dev/.
- The default Company menu includes Privacy Policy, Terms of Use and Disclaimer.

- **Central SEO configuration** (`src/SeoConfig.php`): production URL, preferred hostname, HTTPS, optional canonical-host redirect, publisher name and logo, language, tag/author/web-story indexing policy, rebuild interval, feed limit; used by pages, sitemaps, feeds and robots.txt.
- **Incremental sitemaps**: article, image and video files are fixed id ranges (`post-sitemap-{k}.xml`); a story change rebuilds only its file. Retry with reconnect, stale-file fallback and error reporting; 50 MB guard.
- **Image sitemap metadata** from the database (caption, title, licence) and an Image Sitemap admin page.
- **SEO Activity Logs** (`seo_log`), validation with passed checks, recommended fixes, robots.txt blocking evaluation, canonical consistency and story metadata checks; sitemap downloads; selected-sitemap regeneration; cron lock against overlapping runs.

- **Sitemap system** (`docs/SITEMAPS.md`): `post-`, `page-`, `category-`, `tag-`, `author-`, `story-`, `image-`, `video-` and `news-sitemap.xml` under one index, from one engine; automatic splitting (configurable, cut by id, keyset batches, streamed with XMLWriter); per-host cache with change tracking, locking and atomic writes; ETag/304; old addresses redirect.
- **`/sitemap.xsl`** stylesheet (responsive, index/URL/image/video/news) and an **HTML view at `/sitemap/`** for browsers without XSLT (Chrome 158+).
- **Feeds**: RSS 2.0 (`/feed.xml`, `/rss.xml`, `/feed/rss.xml`), Atom (`/atom.xml`) and JSON Feed 1.1 (`/feed.json`) for the site and each category, author and tag; stable tag-URI ids; optional full text; autodiscovery links.
- **Admin → SEO Management**: dashboard, sitemap files, robots.txt editor (validation, warnings, history, rollback, download), feed and Google News settings, canonical and indexing pages, validation report, Search Console guidance. New right: *SEO management*.
- **Validation**: `App\SeoValidator` with the sitemaps.org XSD (`tools/xsd/`), feed checks, `tools/sitemap-validate.php`, CI steps; `tools/cron.php` refreshes files, validates daily and can check sitemap URLs (`--check-links`).

- **Editorial workflow** (`src/Workflow.php`, `docs/EDITORIAL.md`): statuses Draft, Pending review, Approved, Scheduled, Published, Archived and Rejected; actions save draft, preview, submit, approve, reject (reason required), schedule, publish, unpublish, archive and restore, each checked against the role's rights; an `article_events` history; scheduled stories go live on time from page requests or `tools/cron.php`. New stories start as drafts.
- **Preview of unsaved changes**: the editor's Preview shows the current form without saving it, to signed-in editors only.
- **HTML source mode** in the article editor (CodeMirror 5): syntax highlighting, line numbers, formatting, find and replace, full screen. Switching back warns when the visual editor would drop markup; stories with such markup open in source mode.
- **Editor**: CKEditor 5 v49 with underline, strikethrough, sub/superscript, inline code, code blocks, horizontal line, alignment, remove formatting, find and replace, word/character counts and reading time; sections with jump links; title and summary counters; slug validation and URL preview; image alt/caption suggestions.
- **Appearance** (`admin/appearance.php`, `src/Appearance.php`, `src/Nav.php`, `docs/APPEARANCE.md`): branding (incl. mobile logo), header layout and toggles, menu manager, homepage sections, footer columns and newsletter sign-up, typography, layout and theme colours, saved as a draft with live preview, publish, reset to defaults and undo. New right: *Website appearance*.
- **Ads**: article-top placement, start/end dates, ad code (admins only), Live/Scheduled/Expired status.
- **Article page**: new header with avatar and reading time, reading progress bar, previous/next story, sidebar thumbnails with category labels, latest news, middle-of-article ad.
- **Pagination**: one accessible pager (first/last, previous/next, ellipsis, disabled states) that keeps search, filters and sort; `paginate()` validates page and page size; *Load more* on category, tag, author and search pages; page-size selector and server-side search/role filter on People; stacked card rows for admin tables on phones.
- **Forms**: confirmations and double-submit protection for every admin form.

- **SEO engine** (`src/Seo.php`, documented in `docs/SEO.md`):
  - every page's title, description, robots, canonical, Open Graph and X metadata, plus one de-duplicated JSON-LD `@graph` (NewsArticle, Person/Organization author, NewsMediaOrganization, WebSite, WebPage/CollectionPage/ProfilePage/AboutPage/ContactPage/SearchResultsPage, BreadcrumbList, ImageObject, YouTube VideoObject, ItemList);
  - visible breadcrumbs generated from the same data as the BreadcrumbList;
  - a guard against development-host URLs in production output.
- **Sitemaps:**
  - a sitemap index with parts for pages, categories, articles (5,000 per file), authors, tags and stories, with editorial `lastmod`;
  - the Google News sitemap now uses the site language (it said `hi`);
  - `robots.txt` is generated by `robots.php` and disallows everything on development hosts.
- **Editor *Search & social* panel:**
  - SEO, Open Graph and X fields, focus phrase, noindex switch and syndication canonical;
  - live Google desktop/mobile, Facebook, WhatsApp and X previews;
  - `SeoAudit` warnings: missing or weak fields, thin text, H1 inside the text, image size, alt text, credit, future publication time, invalid URL or canonical, duplicates.
- **Image metadata:** alt text and credit for lead images. Captions that only repeat the headline are hidden.
- **Table of contents** for long stories (3 or more H2 sections, 600 or more words).
- **Share buttons:** Telegram and LinkedIn; share links use the canonical URL.
- **`tools/seo-validate.php`**, and a CI job that runs it against a fresh install.

### Changed

- Sitemap file names follow `{section}-sitemap.xml`; `/sitemap-pages.xml`, `/sitemap-articles-N.xml` and the other old names answer with a 301.
- The Google News sitemap lists only stories from the last 48 hours (the newest single story when there are none, so the file stays valid).
- Feed item guids are tag URIs instead of URLs; `/feed/{category}` redirects to `/feed/category/{category}.xml`.
- `robots.txt` comes from the database and can be edited in the admin.

- **Sanitising** uses HTML Purifier (`lib/vendor/`) with an explicit allow-list, before storing and on render; untrusted iframes and scripts are dropped, and links opening a new tab get `rel="noopener"`.
- **Ordering** of every list is deterministic (`published_at`, then `id`).
- **Breadcrumbs** render as "Home / Section / Story" (the list showed numbers).
- The "More" menu entry and the login help link are real controls (no `href="#"`).

- **New article URLs** are `{headline-words}-{unix timestamp}`, fixed at creation. A changed slug on a published story becomes a 301 redirect (no chains or loops), and existing URLs are unchanged.
- **Uploads** go through one `Media::storeUpload()`:
  - content-type checks (`getimagesize` plus `finfo`);
  - descriptive file names with a timestamp;
  - duplicate detection by SHA-1, with the original name, MIME type, title and credit recorded.
- **Auto-generated SEO values are no longer stored:** SEO title, meta description and image caption are generated when the page renders.

### Fixed

- **`dateModified` and sitemap `lastmod` followed page views and likes:** `updated_at` is `ON UPDATE CURRENT_TIMESTAMP`. A new `modified_at` column changes only on editorial edits. The migration back-fills it with the publication time.
- **Editing a story could shift its publication time** by up to 59 seconds, because the datetime field dropped seconds.
- **Clearing the slug field on edit changed the story's URL** without a redirect.
- **`database/install.sql` failed on MySQL 8:** it used MariaDB's `utf8mb4_uca1400_ai_ci` collation, which is now `utf8mb4_unicode_ci`.
- **Admin and login pages** now also send `X-Robots-Tag: noindex, nofollow`.

### Changed

- **All sections** (dashboard): rebuilt as a responsive grid of bordered groups. Fixed group headings that overlapped the item grids (a leftover negative margin), and grid lines that ran into empty columns. All items are 44px rows with aligned icons.
- **One icon family everywhere:** Font Awesome 6. The admin uses the self-hosted webfont. The public site's `icon()` and the share, follow and team icons now render Font Awesome glyphs as inline SVG, so visitors don't download an icon font.
- **Glyphs replaced** with Font Awesome icons: ▲ ▼ ★ × ✕ ✓ ▶ ← → ↗ in buttons, sorting, permissions, user status and help links.
- **Buttons:** primary admin actions now carry icons (save, upload, media, delete, search, approve, spam, sign in, and others).

## [1.0.0] - 2026-11-18

First public release of Ridhu CMS.

### Public site

- New editorial layout: utility bar, centred masthead, sticky section navigation, trending bar, three-column home page, and list-style category, search and tag pages.
- New design system in `assets/css/site.css`: tokens for colour, type, spacing and sizes; styles for every common HTML element; forms with visible labels and validation states; one outline icon set (`icon()`); a shared pager.
- Accessibility: one `<h1>` per page, labelled form fields, focus management in the mobile menu, and reduced-motion support.

### Admin panel

- New layout: a sidebar built from one navigation definition with Font Awesome icons, collapsible groups and an icon-only rail mode; a slide-in drawer on phones; breadcrumbs; an account menu with display preferences.
- Messages page rebuilt as a two-panel inbox (fixes overlapping rows) and Push Notifications page reorganised, with a live preview.
- One stylesheet (`database/admin/admin.css`) with design tokens, used by every admin page. Inline spacing and colours were moved onto the scale.

### Repository

- `README`, contributing and security guides, issue and pull request templates, and a CI workflow (PHP lint on 8.1–8.3, JS syntax, repository hygiene).
- `database/install.sql` no longer contains password hashes. Seeded accounts other than the installer's admin are locked until a password is set.
