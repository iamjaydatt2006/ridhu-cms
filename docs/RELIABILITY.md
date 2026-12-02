# Reliability

How the site stays up on shared hosting, what each failure looks like, and how to recover. Admin → System →
**Reliability & Jobs** shows the live state of everything below.

## What was found, and what is only suspected

No production logs, hosting resource graphs or database were available while this was written. Everything marked
*reproduced* was measured on a local copy (MySQL 8.4, PHP 8.3, 21,000 stories). Everything marked *inferred* follows from
the code and from how Hostinger shared hosting limits processes; check it against hPanel → Metrics (CPU, entry
processes, I/O) for the times of the 503s.

| # | Finding | Evidence | Effect |
|---|---|---|---|
| 1 | The daily **site crawl** requested up to 5,000 pages (plus every image, script and stylesheet) back to back, without pause, from cron. A crawl took 30 s for 1,189 pages, about 40 requests a second, each a full PHP request on the same site. | reproduced | On a host with a few PHP workers and an entry-process limit this is a self-inflicted load spike: visitors get 503/508 while it runs. |
| 2 | The crawl result was saved only after it finished. A crawl killed by a time or resource limit saved nothing, so **the next minute's cron tick started it again**. The same held for the SEO validation. | code | A crash loop: every minute another crawl, until the limit stopped letting any finish. |
| 3 | One lock covered the whole cron run, including the crawl, backups and update installs. While it was held, **every later tick returned "another cron run is still working"** and did nothing: no scheduled publishing, no push, no media jobs. | code + reproduced | Missed ticks. Nothing recorded that a tick had been missed or why. |
| 4 | A web cron run could do all of this inside one HTTP request (`set_time_limit(600)`), holding a PHP worker for minutes, and the first step of a run (`Workflow::publishDue`) was not isolated: one failing notification aborted the run. | code | Worker exhaustion, silent skipped steps. |
| 5 | **Every anonymous request created a PHP session file** and sent `Set-Cookie` and `Cache-Control: no-store, no-cache` (the page header writes a CSRF token). The crawler and every robot made thousands of files: 1,205 session files after one local crawl. | reproduced | Inode and I/O quota use on shared hosting; no page can be cached by the web server or a CDN. |
| 6 | Opening the database failed immediately with a 503 on the first "too many connections" or refused connection, without a retry and without a timeout, and the 503 was **not logged anywhere** (no reference, no count). | code | A busy moment of the database server became a visible 503; nobody could tell afterwards how many. |
| 7 | `seo_crawl_last` is a `seo_*` setting, so saving it marked **every sitemap for a rebuild**. | code | A full sitemap rebuild after every crawl. |
| 8 | Category pages counted their stories with a query that scans the whole `articles` table (40 ms at 21,000 stories, growing with the table), on every page view and every crawler page-through. The authors list scanned it too (77 ms). The SEO Audit page loaded the full text of 1,000 stories on each view (about 1.5 s; tens of MB with real article sizes). | reproduced | CPU time per request on the busiest pages. |
| 9 | An expired cache entry was rebuilt by every request that arrived during the rebuild. | code | Pile-up behind an expensive page bundle when it expires. |
| 10 | PHP's default `session.gc_maxlifetime` is 24 minutes. A long editing session without a save could lose the session on the server. | code | Unexpected sign-out, then "session expired". |

**Authentication.** The sign-in code was sound: a wrong password and an unknown account take equal time, throttling is
per IP address, CSRF is checked. Three real weaknesses: (a) a database error while signing in, or an error in the
throttle check, could surface as "incorrect password" or as a bare 500, depending on the step; (b) an expired form and a
missing session cookie produced the same message; (c) when the site sits behind a proxy or CDN and
`app.trusted_proxies` is empty, **all visitors share one address**, so a few failed attempts by anyone lock everybody out
for five minutes. (c) depends on the Hostinger CDN setting and cannot be confirmed without production; the Reliability
page warns when it sees proxy headers and an empty list.

**Missed jobs and failed publishing.** The CMS has no social-media publishing. Its scheduled jobs are: publishing
scheduled stories, live updates and web stories, push notifications, media jobs, backups, update checks, sitemaps and the
crawl. The message "Jobs tick missed … Pack and hero are ready for the next tick, nothing posted" comes from a different
system that is not in this repository, so its failure could not be investigated here. What this repository now provides is
the queue and publishing contract such a system needs (below); a connector for Instagram, X or Facebook is still to be
written against its API, with that platform's credentials.

## What changed

**Cron (`src/Cron.php`).** Two phases with two locks. The *fast* phase (publishing, live updates, web stories, deadline
reminders, push, the job queue, media jobs) runs on every tick and takes about a second. The *heavy* phase (backup,
updates, retention, sitemaps, validation, crawl) runs under its own lock; a tick that finds it busy skips it. Every step
is isolated. Each tick is recorded in `cron_ticks` (start, end, jobs run and failed, gap since the previous tick, and a
reason when the gap means a tick was missed). A tick that never finished is marked `aborted` by the next one. Heavy work
stamps its attempt first (`cron_crawl_attempt`, `cron_validate_attempt`): a killed crawl is tried again after six hours,
validation after one hour. The crawl runs from the command line only (set the setting `cron_web_crawl` to `1` to allow it
from the web cron), is paced at 250 ms per request, stops after five consecutive failures, and fetches at most 2,000
pages per run.

**Job queue (`src/Jobs/`, tables `jobs`, `job_attempts`, `cron_ticks`, `service_circuits`).**

- States: `pending`, `scheduled`, `processing`, `completed`, `failed`, `retry_pending`, `cancelled`, `dead_letter`.
- A job stores type, article id, `scheduled_at` (never changed), `available_at` (next run), first start, start,
  completion, attempts, last error and code, duration, worker id, and why it was late.
- **Claim** is one conditional `UPDATE ... WHERE status IN (...)`: of two workers racing for a job exactly one wins. The
  claim carries a lease; completion and failure are guarded by worker and attempt number, so a worker that finished after
  its lease was taken over cannot overwrite the new owner.
- **Missed tick recovery.** A job is due by its time, not by a particular tick, so the next fast phase runs everything
  that is overdue and writes the reason on the job. `processing` jobs whose lease expired (the worker was killed) go back
  to `retry_pending` with "verify first".
- **Retries.** Transient failures wait 60 s, 120 s, 240 s … (cap 1 h, ±20 % jitter), or the service's `Retry-After`.
  After the last attempt the job is `dead_letter`. Permanent failures (rejected content, missing image, expired token,
  no connector) are `failed` at once. Both keep their payload and can be retried by hand in the admin.
- **Circuit breaker** per service: five transient failures in a row pause that service for 2 minutes, doubling up to 1 hour,
  then one probe job decides. Other services keep running. Rejected content and token errors do not trip it.

**Publishing contract (`src/Jobs/Social/`).** A connector implements `Platform` and is registered with
`Platforms::register()`. `Publisher::enqueue($articleId, $platform, $payload)` queues one post under the key
`social:{platform}:{article}:{variant}`, so queuing twice creates one job. The caption and image reference live in the job,
so a retry never regenerates them. Before the request leaves, the job is flagged *verify first*. A timeout or a crash
leaves the flag, and the next attempt looks the post up before it posts again. If the platform cannot be searched and has
no idempotency key, the job stops as `failed / manual_check` for a person to check the account; it never guesses. A job is
`completed` only when the platform returned a post id; the id and URL are saved on the job.

**Errors (`src/AppErrors.php`, `src/ErrorPages.php`).** `AppErrors::event()` records operational events (database,
auth, cron, job, slow request, ...) next to the existing exception records, with a reference, severity, category, status
and a request id (header `X-Request-Id`, kept if the caller sent one). Passwords, tokens, `Authorization` headers and any
context value stored under a secret-looking name are redacted. The log rotates at 1 MB and keeps three old files. The 503
page for an unreachable database now shows its reference and answers JSON for AJAX clients. Requests slower than
`app.slow_request_ms` (default 3000) are logged.

**Database (`src/Database.php`).** Connect timeout (5 s), up to three connection attempts for transient errors (too many
connections, refused, lost), and a retry of a read after a dropped connection and of a statement chosen as a deadlock
victim (outside transactions only). A wrong password is not retried.

**Sign-in (`src/Auth.php`, `admin/login.php`).** `Auth::login()` returns `ok`, `invalid`, `throttled` or `unavailable`.
A database error is never counted as a wrong password and shows "the server is busy, your password was not counted"
with HTTP 503 and a reference. An expired or missing session and an old form token have separate messages. Throttling is
unchanged: six failures per address in five minutes, HTTP 429 with `Retry-After`.

**Sessions (`includes/bootstrap.php`).** Robots and command-line clients get no session on public pages (no file, no
cookie). `session.gc_maxlifetime` is raised to `app.session_idle_seconds` (default 28,800). `session_release()` is
available for read-only endpoints; the admin crawl button now releases the session while it works.

**Cache (`src/Cache.php`).** `remember()` rebuilds an expired entry in one request (an exclusive lock on a `.lock` file);
the others get the previous value for a grace period, or wait up to 3 s. Cache failure falls back to running the callback.
Category story counts are cached for 60 s under a `home_data_` key, which is dropped whenever a story changes; the
breaking-news ticker is dropped with the homepage bundle too. The SEO Audit result is cached for 5 minutes, under the same
prefix, and holds only the columns it displays.

**Database indexes (migration `202612050002`).** `articles (category_id, status, published_at)` and
`articles (author_id, status, published_at)`. Measured on 21,000 stories: category count 40 → 4 ms, authors list
77 → 29 ms, deep category page 44 → 23 ms. The category count query is rewritten as two index-friendly branches.

**Scheduled publishing (`src/Workflow.php`).** The follow-ups of a published story (sitemap, newsroom hook, IndexNow,
push) are isolated: one failing no longer stops the other stories due in the same run.

## Settings

| Where | Key | Default | Meaning |
|---|---|---|---|
| `config/config.php` `app` | `slow_request_ms` | 3000 | log requests slower than this (0 = off) |
| `config/config.php` `app` | `session_idle_seconds` | 28800 | server-side idle lifetime of a session |
| `config/config.php` `app` | `trusted_proxies` | `[]` | proxy / CDN address ranges (needed behind a CDN); also *Admin → Hosting & Server → Trusted proxies* (`config/trusted-proxies.php`) |
| `config/config.php` `db` | `connect_attempts`, `connect_timeout` | 3, 5 | database connection retries and timeout (s) |
| Settings table | `cron_web_crawl` | off | `1` lets the web cron start the site crawl |
| Settings table | `cron_interval_seconds` | 60 | expected seconds between ticks (a tick is "missed" after 2.5 times this) |

## Hostinger and shared hosting

Use the command-line cron job (hPanel → Advanced → Cron Jobs, every minute, see `HOSTINGER_CRON_SETUP.md`):
`/usr/bin/php /home/USER/domains/DOMAIN/public_html/tools/cron.php --quiet`. It has no PHP time limit and is the only
way backups, automatic updates and the crawl are guaranteed to run. The web cron (`cron.php?token=`) stays as a
fallback. Nothing here needs root, Redis, a persistent process or a queue server; everything is in MySQL/MariaDB and
files in `storage/`. The 503 responses that come from Hostinger itself (entry-process or CPU limits reached) cannot be
produced or prevented by the application. The changes above lower the load the application puts on those limits.

## Operating it

- **Is cron alive?** Reliability & Jobs → Cron execution. "Last good tick" older than a few minutes means the cron job is
  not running; scheduled stories and queued jobs wait and are caught up by the next tick, nothing is lost.
- **A job failed.** Reliability & Jobs → Background jobs: the last error and code are shown. `auth` means reconnect the
  account, then **Retry**. `manual_check` means look at the platform: retry only if the post is not there, otherwise
  cancel. A retried job that may already have posted looks it up first.
- **A service is paused.** External services shows why and until when; "Try again now" closes the circuit.
- **An error reference.** Visitors and administrators see a reference such as `D398D080`. Error Pages → Application
  errors → Find by reference shows the record, with the request id that also appears in the server's access log.
- **Sessions or logins are rejected for everyone.** Check Sign-in & sessions on the Reliability page for the proxy warning,
  and add the proxy's ranges in *Hosting & Server → Trusted proxies* (only for a proxy or CDN in front of the site, never your own network's proxy). Clear the lock by waiting five minutes, or `DELETE FROM login_attempts`.
- **Roll back.** The migrations only add tables and two indexes. To go back to the old code, restore the files; the new
  tables are ignored by it. To drop the indexes: `ALTER TABLE articles DROP KEY idx_cat_status_pub, DROP KEY idx_author_status_pub`.
  Take a backup first (Admin → Backup & Restore); the update installer does this itself.

## Tests

`php tools/reliability-test.php --yes [--base=URL --admin=USER --pass=PASSWORD]` (disposable copy, database name contains
`test`). It covers: claims by six concurrent processes, retries, backoff, dead letters, manual retry, missed-tick and
lost-worker recovery, publishing without duplicates (timeout after create, timeout before create, unverifiable platform,
platform idempotency key, failing lookup), expired tokens, rate limits, the circuit breaker, cron overlap and isolation,
database reconnection, sign-in outcomes with a failing database, cache stampede and stale serving, error redaction, and
over HTTP: repeated and concurrent public and admin requests, several tabs, robots without sessions, sign-in messages and
throttling, an upload during concurrent requests. It runs in CI on every database of the matrix (MySQL 8.0/8.4, MariaDB
10.6 to 11.8).

---

# Second pass: lost connections, bots, 404s

## MySQL error 2006 "server has gone away" (reference 9E218658)

**Cause (reproduced).** The stack ended in `Settings::set('seo_cron_last')`, the first write of the `finally` block of
`Cron::run()`, after the daily site crawl, the SEO validation or an HTTP call had kept the run busy elsewhere for minutes.
The cron run holds one connection and sent no query meanwhile. MySQL closes a connection that has been idle for
`wait_timeout` seconds (shared hosts commonly allow 30 to 60), so the next statement met a closed connection. With
`SET SESSION wait_timeout = 4` and a 6-second pause, the unmodified code fails with exactly this exception (plus PHP's
"Packets out of order" warning). No timeout was raised: that only moves the limit, and a restart or a connection kill
produces the same error.

**Fix (`src/Database.php`).**

| Situation | What happens |
|---|---|
| Connection idle for more than `db.ping_after` seconds (3) | A `SELECT 1` runs first. A dead connection is replaced before the statement is sent, so nothing of the statement was sent and any statement, a write included, is safe. |
| Connection already dead when the statement is prepared | Reconnect, then run it (nothing was sent). |
| Connection lost while a **read** runs | Reconnect and run it again. |
| Connection lost while a **write** runs | Not repeated. `DatabaseOutcomeUnknown` (a `PDOException`) is thrown after the connection is replaced; the caller verifies or reports. |
| The same, for a statement declared idempotent (`Database::execute($sql, $p, true)`: upserts of absolute values, as used by `Settings::set` and the error log) | Repeated once. |
| Deadlock or lock-wait timeout outside a transaction | The statement was rolled back: run again, up to twice. |
| `Database::transaction(fn)` | Re-run after a deadlock; re-run once if the connection died before COMMIT (the server rolled it back); a connection lost AT the COMMIT throws `DatabaseOutcomeUnknown`. |
| No connection can be made | Web: 503 page with a reference. Cron: the step fails, the remaining steps are skipped at once, the tick is recorded, nothing queued is lost. |

Every replaced connection and every lost write is recorded as a `database` event (Reliability & Jobs → Application).
Connections are not persistent (a persistent connection would be shared by unrelated requests and counts against
`max_user_connections` while idle). `Database::pdo()` also tests an idle connection first, so the 18 modules that run their
own transactions start on a connection that works. All transactions in the code roll back on failure; none holds a network
call. `src/Cron.php` tests the connection before every step and before its bookkeeping writes; `src/Jobs/Worker.php`
writes a job's result through the same layer: if the result cannot be saved after a successful post, the job stays
`processing` with "verify first" and is recovered by lookup, never posted twice.

## Bots, probes and 404s

- **`/wp-admin/install.php?step=1` (and the 403 entries).** The CMS has no WordPress files. Every such request used to cost a
  PHP start, a database connection, a redirect lookup, a themed page and a log write. Now `404.php` and `error.php` recognise
  probes (WordPress, `.env` and other dotfiles, database dumps and archives, phpMyAdmin and similar tools, web shells, other
  CMSs) **before the application loads** (`src/Security/Probes.php`): a 3-line plain 404 (or the 403 Apache chose), no session,
  no database, no log row. They are counted by kind and by address in `storage/logs/security-events.json` and shown in
  Error Pages → Security events. Fifteen probes from one address within ten minutes get HTTP 429 for 15 minutes (30, 60 for
  repeats; never permanent), only when the address is trustworthy: not private, and not behind a proxy that is missing from
  `app.trusted_proxies`. The User-Agent is never used. `.htaccess` already denies dotfiles, `src/`, `config/`, `storage/`,
  `database/`, SQL, logs and backups, and `storage/` has its own deny file; both were checked over HTTP.
- **Cloudflare.** List Cloudflare's ranges in `app.trusted_proxies`; the real address then comes from `CF-Connecting-IP`.
  A Cloudflare WAF rule on `(http.request.uri.path contains "/wp-admin" or contains "/wp-login")` with action Block stops
  them before they reach Hostinger at all.
- **`/no-such-page-xxxxxx`.** These are not bot traffic: they are the site's own crawler (`SiteCrawler`) checking that a
  missing page answers 404, once per crawl. Your backup's error log holds 402 such rows. They are no longer logged
  (the crawler's User-Agent is recognised), and the log is capped at 5,000 rows (`error_pages.max_entries`), oldest first.
- **`/.well-known/traffic-advice`.** It is Chrome's private prefetch proxy asking whether it may prefetch. Not required; a
  404 means "no advice". It is not created, and an unserved `/.well-known/` path is a plain 404 that is not logged. Real files
  there (`security.txt`, ACME challenges) are served as before (the development router now allows them too, as `.htaccess` does).
- **`/article/first-industry-built-pslv-rocket-launch-early-2027-isro-chief-1795578028`.** Checked in your latest backup
  (`database.sql`, 93 stories): the story exists (id 30), is published (2026-11-25 09:10:28), has exactly this slug, has no
  slug change or redirect, appears on the home page, in the sitemap and in its own canonical tag, and answers 200 with the
  unmodified code. The log in the same backup shows one 403 on 26 Nov and one 404 on 28 Nov for it, and none since. Not a
  routing or slug bug. A slug change does produce a 301 (`article_redirects`; tested). The other 404 in your log, the
  *cyclone-akvan* story, no longer exists in the database and is linked from nowhere on the site: an outside link or an old
  search result to deleted content.
- **403 on the home page, `/sitemap.xml`, `/robots.txt`.** The same backup's log has 78, 24 and 6 such answers (referrer:
  your own site). The CMS never answers 403 for these. They come from the web server, Hostinger's bot or AI-crawler
  protection or a firewall, before the CMS runs (only Apache's `ErrorDocument 403` reaches `error.php`). Error Pages → Error log
  now keeps the robot name for 401/403/429 entries and the Reliability page warns when these URLs were refused in the last 7
  days. If the robot is Googlebot or Bingbot, allow it in hPanel → Security. This is the most likely visible face of the
  intermittent failures, together with real 503s.

## Telling the 503s apart

| What you see | Source |
|---|---|
| Response header `X-Error-Ref` or `X-Request-Id` present, themed or "Temporarily unavailable" page with a reference | The application: database unreachable (event `database` in Application errors), or a restore in progress. |
| The plain host page ("Service Unavailable", no `X-Request-Id`) | The web server or Hostinger: entry-process, CPU or I/O limit, PHP not started. hPanel → Metrics at that minute shows it; the application cannot log it. |
| 403 on `/` or the sitemap with no `X-Request-Id` | Host firewall or bot protection (see above). |
| 502/504 | Upstream (proxy, CDN, PHP timeout). |

The site never answers 200 for a failure and never hides a 503.

## Tests of this pass

`tools/reliability-test.php` now has 165 checks (170 with the restart test), including: a 2-second `wait_timeout` with a
3-second job, a connection killed before, during and at the end of statements and transactions, a whole cron run under a
2-second idle timeout, probes, blocking and unblocking, capped and batched log retention, and over HTTP: ten probes at once,
40 simultaneous probes, `.well-known`, missing URLs, a slug redirect, the admin prune and clear actions with and without the
CSRF token. `--restart-cmd='…'` restarts the real database server while a worker loops and the home page is polled: no
change applied twice, none lost, only 200 and 503 over HTTP, working again afterwards.

Results on real servers: MySQL 8.4.13 and MariaDB 11.8.3 (started with `collation-server=utf8mb4_unicode_ci` and
`skip-character-set-client-handshake`, the shared-host setting behind error 1267): all checks pass on both; the existing
`db-integration-test` (30) on both; `collation-test` (34) on MariaDB; `ops-test` (29) and `site-test` on MySQL.
