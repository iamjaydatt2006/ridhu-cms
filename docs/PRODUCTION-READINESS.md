# Production readiness: status of every area

Status words: **VERIFIED PASS** (a test I ran or a check I read, named in the evidence column), **VERIFIED FAIL**,
**NOT TESTED**, **NOT IMPLEMENTED** (the feature does not exist in this repository), **BLOCKED BY HOSTING**,
**REQUIRES PRODUCTION VERIFICATION** (cannot be shown outside Hostinger).

"Local" means a copy on a development machine against MySQL 8.4.13 or MariaDB 11.8.3 started with the shared-host collation
settings. Pull request #1 (branch `reliability-hardening`) ran the full CI workflow on GitHub-hosted runners: run 46658049690, 25 jobs
passed (PHP 8.1 to 8.5 syntax, PHPStan, JavaScript, gitleaks, CodeQL, package build and fresh install, Apache with mod_php and
PHP-FPM, upgrade from the previous release, the six-database matrix, Chrome admin flows, layout on every page, SEO output). The
three release-publishing jobs only run on a tag and were skipped. No release has been created.

## Environment (what the CMS reports about its host)

Admin → System → Hosting & Server shows, read from the running server, never assumed: PHP version and SAPI, OPcache,
web server and panel, every needed PHP extension, memory, time, upload and POST limits, database engine (MySQL or MariaDB)
and version against the support policy (`DbCompat`: MySQL 8.0+, MariaDB 10.6+; 5.7 and 10.4 accepted, untested), database
character set, the session collation, every table and column collation that differs from `utf8mb4_unicode_ci`, the database
time zone, **database limits** (`wait_timeout`, `max_allowed_packet`, connection limit, storage engine, connections replaced
by this request; new), folders and permissions, cron capability and last run, e-mail, image engines (Imagick, GD, FFmpeg),
free disk space, security checks and, on request, rewrite rules and HTTPS from outside. `tools/db-collation.php` reports and,
only after a verified backup, converts legacy collations. The actual Hostinger values are **REQUIRES PRODUCTION VERIFICATION**:
open that page on the live site and keep the report.

## Checklist

| # | Area | Status | Evidence / what remains |
|---|---|---|---|
| 1 | MySQL 2006 "server has gone away" | VERIFIED PASS (local) | Reproduced with `wait_timeout`; idle test, reconnect, no blind write retry; 170 checks on MySQL 8.4 and MariaDB 11.8 including a real server restart. |
| 2 | MySQL 1267 "Illegal mix of collations" | VERIFIED PASS (local, MariaDB) | `tools/collation-test.php` 34 checks on MariaDB 11.8.3 started with `collation-server` + `skip-character-set-client-handshake`. No table is converted without a backup. Production tables: REQUIRES PRODUCTION VERIFICATION (Hosting & Server → Table and column collations). |
| 3 | Database integration, MySQL and MariaDB | VERIFIED PASS (local) | `tools/db-integration-test.php` 30 checks on both. CI matrix MySQL 8.0 / 8.4 and MariaDB 10.6 / 10.11 / 11.4 / 11.8: VERIFIED PASS (run 46658049690), including `reliability-test.php` (177 checks) on each. |
| 4 | Cron: atomic claims, missed ticks, retries, dead letter, overlap, isolation | VERIFIED PASS (local) | `tools/reliability-test.php`. |
| 5 | Cron endpoint security | VERIFIED PASS (local) | `cron.php` answers 403 without or with a wrong token, 405 for other methods, never 503 for authorisation; `tools/ops-test.php`. The secret is not logged. |
| 6 | HTTP 503 (application-caused) | VERIFIED PASS (local) | Database down: controlled 503 with reference, 200 again after restart. |
| 6b | HTTP 503 / 403 produced by Hostinger itself | BLOCKED BY HOSTING | Entry-process, CPU, I/O limits and Hostinger's bot protection act before PHP. Your backup's log shows 403 on `/`, `/sitemap.xml`, `/robots.txt`. Needs hPanel → Metrics and Security. The Reliability page now warns about it. |
| 7 | Authentication under database failure | VERIFIED PASS (local) | "unavailable" is not "incorrect password" and is not counted. |
| 8 | Routing: 404/301/410, probes, `.well-known` | VERIFIED PASS (local, partial) | Missing article/category/tag answer 404; changed slug answers 301; probes answered before the application starts. Unicode, spaces, apostrophes and very long slugs: NOT TESTED beyond what `tools/site-test.php` covers. |
| 9 | Public pages: home, article, category, tag, author, search, sitemap, feeds | VERIFIED PASS (local, 200s) | `site-test.php` 76 of 77 (the one failure is a `robots.txt` origin check, not investigated). Live Blogs, Web Stories, Live TV, comments, premium content: covered only by the existing CI tests. |
| 10 | Responsive layout (desktop to small mobile) | VERIFIED PASS (CI) | The CI jobs "Layout on every page" (phones to desktop, touch, menus, dialogs) and "Admin flows in Chrome" passed. Visual design judgement (spacing, full-width containers) was not reviewed by me. |
| 11 | Admin modules: every button, form, modal | NOT TESTED | Page loads were checked (200, no PHP errors) for about 20 pages; clicking through every control was not done. |
| 12 | Article editor: create, edit, publish, schedule, delete, revisions | VERIFIED PASS (partial) | Editor opens with a failing SEO audit; scheduled publishing catches up after a missed tick; side effects isolated. Auto-save, revisions, restore from trash: existing CI tests only. |
| 13 | PNG detected as SVG | VERIFIED PASS (detection); storage path runs in CI | Reproduced: a PNG whose metadata mentions `<svg` was treated as SVG. Fixed in `ImageEngine::probe` (signature first). Test added. Storage path and duplicate-name tests pass in CI on all six databases. |
| 14 | Duplicate file names | VERIFIED PASS (CI, all six databases) | Different pictures with one name get distinct files; the same picture is recognised with a plain message; "Replace" in the editor keeps the old version in the Trash. |
| 15 | Image metadata (alt, title, caption, description, credit, source URL, creator, copyright holder and notice, licence and URL, usage, attribution) | VERIFIED PASS (read) | All exist in `media` / `media_metadata` and the media item form. A separate "copyright URL" field does not exist (use the licence URL). |
| 16 | Image optimisation failure keeps the original | NOT TESTED by me | Existing `tools/image-test.php` in CI. |
| 17 | Social publishing: Instagram, Facebook, X, Threads, YouTube | NOT IMPLEMENTED | No connector, OAuth flow, token store or caption/image generator exists in the repository (only share links and a YouTube *reading* helper). I will not claim otherwise. What exists: the queue, idempotent verify-before-repost publishing contract and circuit breaker (`App\Jobs\Social`), tested with a fake platform. Connectors need each platform's app credentials and approval; YouTube Community posts have no public API. |
| 18 | Backup, restore, update | VERIFIED PASS (CI, existing tests) | Upgrade from the previous release preserved data, settings, media and accounts; package restore and install tests passed. I added no new backup/restore tests. |
| 19 | Error handling: references, request ids, rotation, aggregation, health dashboard | VERIFIED PASS (local) | Reliability page; error log capped, batched retention; admin actions tested over HTTP. |
| 20 | Performance: indexes, cache stampede, session load | VERIFIED PASS (local, 21,000 stories) | Numbers in `docs/RELIABILITY.md`. Production load: REQUIRES PRODUCTION VERIFICATION. |
| 21 | Article ⇄ cache, sitemap, feed synchronisation | VERIFIED PASS (partial) | Cache invalidation on change and sitemap/feed rebuild are tested; an outbox for social distribution does not apply (no social connectors). |
| 22 | Static analysis (PHPStan), PHP lint, JS syntax | VERIFIED PASS (CI) | PHPStan level 0, PHP 8.1 to 8.5 lint, JavaScript syntax, gitleaks, CodeQL. |
| 23 | GitHub Actions on this work | VERIFIED PASS | First run failed on two defects of mine (a PHP warning on a partial crawl record, and a changed `config.sample.php` that the upgrade check forbids); both fixed, second run green. |

## Security note

A `sudo` password appeared in the instructions. It was not used and nothing here needs it. Treat it as exposed and change it.
