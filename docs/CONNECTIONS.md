# Database connections and the page cache

Hostinger Unlimited Web Hosting allows **20 new MySQL connections per second for the whole plan**. A connection
refused because of that limit shows up as `SQLSTATE[HY000] [2002] Operation not permitted`, and every page that needed
the connection answers 503.

## What was found

| Finding | Evidence |
|---|---|
| One PHP request opens exactly one connection. There is no second connection per request on public pages: `App\Database` is the only code that opens one, once per request (`new PDO` appears elsewhere only in the installer, `tools/db-migrate`, the backup dump and the wizard's connection test, none of which run for a reader). | Source audit; `tools/reliability-test.php` counts connections of a request. |
| So the number of connections per second equals the number of PHP requests per second, and **every public page was rendered by PHP and the database for every request**, however often the same page was asked for. 22 to 60 requests a second from crawlers and link previews are 22 to 60 connections. | Architecture: no response cache existed (only data caches inside a rendering request). |
| The sitemap answered from a file on disk but still started the application and opened a connection first. | `sitemap.php` called `bootstrap.php`. |
| After a refusal, every request retried 3 times (this site's own 1.7.0 retry loop), so a refused burst made up to three times as many connection attempts as requests. | `Database::open()` in 1.7.0. |
| The site's own daily crawl and probes of nonexistent URLs each cost a connection (the probes were fixed in 1.7.0; the crawl is paced). | 1.7.0 notes. |

A request-level singleton cannot reduce connections across requests; only answering requests without the database can.

## What changed in 1.8.0

**1. The page cache (`src/PageCache.php`).** Public pages are stored as files after they are rendered and answered
from the file for the next readers, **before the database is configured**: a cache hit opens no connection at all.
Cached: the home page, stories, categories, tags, authors, web stories, live blogs, static pages, `robots.txt`, feeds.
Not cached: search, admin, API, forms, previews, any request with other query parameters, any signed-in visitor, any
visitor with a flash message, a like or a comment cookie. Time to live per type (home 60 s, story 5 min, category and
tag 2 min, live blog 20 s, static pages 15 min). The cache is dropped when content changes. Every
statement that changes data, whether it goes through `App\Database` or through the raw connection a module uses for its
own transactions, reports itself (`DbConnection`, `DbStatement`); a write to any table drops the cached pages unless the
table is on a short list of tables no reader sees (logs, queues, statistics, drafts, notifications, private messages) or
the write only changes counters (views, likes, comment counts). A table added later is therefore safe by default. Table
swaps (a restore) and migrations drop everything; settings decide themselves (the system's own bookkeeping keys do not
count); a comment drops just its story. While a restore or an update holds the site, the cache neither answers nor stores. A page that expired is rebuilt by one request while the others get the previous copy.
  A page stored at the end of its render keeps the generation its render started under, so a change saved during the render
  leaves it stale. `flush()` moves the generation under a lock (`pages/generation.lock`) and renames the new value into place.
- **`X-Ridhu-Cache`.** `HIT`: a fresh stored copy. `STALE`: the previous copy, given out while another request rebuilds an
  expired page or while the database refuses connections. `MISS`: rendered now and stored. `BYPASS`: a cacheable address
  rendered for this visitor alone (signed in, a preview, a flash message, their own like or comment); it is never stored.
  `SITEMAP`: a sitemap answered from its file. No header: an address the cache never handles (search, forms, admin, API,
  unknown parameters) or an answer it does not store (a redirect, an error).
- **`Cache-Control`.** A page with a session gets PHP's `no-store`; one without (robots, monitors) gets
  `private, no-cache`. Both pages carry a per-visitor form token, so no shared cache (a CDN rule, a proxy) may keep them.
- **Per-visitor values.** The CSRF token is the only per-visitor value in these pages. It is a placeholder in the stored file and
  each visitor receives their own token (tested: two visitors, two tokens; the cached token works for its visitor and for
  nobody else).
- **Views.** A cached reading is counted in a file (`storage/cache/views.buf`) and added to the story by cron every minute
  (`ViewBuffer`), once per visitor and story, never for robots.

**2. Graceful degradation.** When the database refuses a connection, the visitor gets the last cached copy of the page
(`X-Ridhu-Cache: STALE`, up to 6 hours old) instead of a 503. A page that is not cached answers 503 with `Retry-After`,
a reference and no SQL, credentials or paths.

**3. Connection lifecycle (`src/Database.php`).** The connection is opened on the first statement (a request that needs none
opens none). Retries are bounded (`db.connect_attempts`, 3), use exponential backoff with jitter (`db.connect_retry_ms`
150 ms, 500 ms for "Operation not permitted"), only for transient errors; a wrong password is tried once. After a
refusal a **cooldown** (1 s, doubling to 30 s, plus jitter, in `storage/cache/db-cooldown.json`) makes the next requests
fail fast instead of each trying again, so a refused burst no longer multiplies the attempts. A successful connection
ends it. Identical `SELECT`s in one web request are sent once (never inside a transaction, never for locking reads, RAND,
SLEEP or LAST_INSERT_ID; any write forgets them; cron and the command line never use it).

**4. Sitemaps (`src/SitemapFast.php`).** A fresh sitemap file is sent without starting the application: same URLs, headers,
ETag and 304 answers as before. Fresh means: younger than the regeneration interval recorded with the file and no content
change since its generation started. Otherwise `sitemap.php` regenerates it once, exactly as before.

**5. Request limits (`src/Security/RateLimit.php`).** Per address, in small files (no database): pages that were not
cached 180 a minute, searches 20 a minute (`security.page_rate`, `security.search_rate`, 0 turns one off). Over the limit
the answer is 429 with `Retry-After`. Nobody is limited when the address cannot be trusted (loopback, private, or behind
a proxy that is not in `app.trusted_proxies`), and a search engine is never limited: only an address that is over the
limit is looked up, and it counts as a crawler only when its reverse DNS name is in the engine's domain **and** that name
resolves back to the same address (Google, Bing, Yahoo, Baidu, Yandex, Apple). The User-Agent is never trusted.

**6. Diagnostics (admin only: System → Reliability & Jobs → "Database connections and page cache").** From small log files
(`storage/logs/dbstats-*.log`, one line per request, 48 hourly files kept, `slow-queries.log` cut at 256 KB; SQL text only,
never values): requests, connections opened and the most in one second, attempts, refusals, average connect time,
statements and average time, slow statements (over `db.slow_ms`, 300), cache hit ratio, pages answered without the
database, pages served stale, 503s, the cooldown state, the last successful connection, the page cache size and
generation, recent connection errors. It opens no connection of its own.

## Settings (`config/config.php`, all optional)

| Key | Default | Meaning |
|---|---|---|
| `db.connect_attempts` | 3 | tries for a refused connection |
| `db.connect_retry_ms` | 150 | first back-off step (500 for "Operation not permitted") |
| `db.slow_ms` | 300 | statements slower than this are listed |
| `db.request_memo` | true | identical SELECTs in one request are sent once |
| `cache.pages` | true | the page cache; `false` switches it off |
| `cache.page_ttl` | per type | one time to live (seconds) for every cached page |
| `cache.page_stale_seconds` | 60 | how long the previous copy is given while one request rebuilds |
| `cache.page_emergency_seconds` | 21600 | how old a copy may be and still be shown when the database refuses connections |
| `security.page_rate` / `search_rate` | 180 / 20 | requests per minute and address |

## Limits you should know

- The application cannot keep a traffic spike under 20 connections per second: a spike of requests for pages that are NOT in
  the cache (new stories nobody has requested yet, many different search queries) still costs one connection each. It can
  make the common case (the same pages asked for again and again) free, and degrade to a cached page or a quick 503
  with `Retry-After` when the limit is hit.
- A cached page can be up to its time to live out of date (60 s for the home page) unless something changed, which drops it.
  Time-ago labels ("5 minutes ago") are rendered when the page is stored.
- Ads, trending lists and "most read" are as old as the cached page.
- Only the site's own host (and its `www.` form) is cached; the first host served is remembered when `app.base_url` is not set.

## Deploy

1. Back up (Admin → Backup & Restore). No database change in this release: nothing to migrate.
2. Update through Admin → System → Updates, or extract the ZIP over the site (keep `config/`, `storage/`, `assets/uploads/`).
3. Make sure `storage/cache/` and `storage/logs/` are writable (Hosting & Server shows it). If the cache folder is not
   writable the site simply renders every page as before.
4. Open Reliability & Jobs after an hour: connections per hour should be far below requests per hour.

## Roll back

Restore the previous release's files. Nothing in the database changed. `storage/cache/pages/` and the `dbstats` logs are
ignored by the old code and can be deleted. To turn the cache off without rolling back: `'cache' => ['pages' => false]`
in `config/config.php`.

---

# 1.8.1: what the production figures mean, and the remaining connection sources

## "143 active connections, threshold 75" is two different numbers

There is no connection threshold in the CMS configuration. The Health check of 1.7.0 and 1.8.0 read two values live from the
database server and printed them as "143 of 75 connections in use":

| Value | What it really is |
|---|---|
| 143 | `Threads_connected`: every session on the **whole database server**, of **every account** that shares it. On shared hosting that is mostly other customers. |
| 75 | `max_user_connections`: the limit the server reports for **this account's simultaneous sessions**. |

Measured on a real server with an account without the PROCESS privilege (as on shared hosting), while another account held 30
sessions: `Threads_connected` = 31, `max_user_connections` = 75, this account's own sessions
(`information_schema.PROCESSLIST` for its user) = 1. The account could not have had 143 sessions: the server refuses the 76th.
The comparison was a defect of the diagnostic, not evidence of a leak. Health and Reliability & Jobs now show this
account's open sessions (live) against its limit, and the server-wide figure separately, labelled as such.

No connection leak was found: one connection per PHP request, never persistent (`PDO::ATTR_PERSISTENT` is now set to
false explicitly), released when the request ends. The other places that open a PDO are the installer, the migration
tool and the backup dump (a second, unbuffered connection so that large tables stream without filling memory; only during
a backup, closed when the dump ends).

The real limit that refuses connections is the plan's **20 new connections per second** (`[2002] Operation not
permitted`). That is about the rate of new connections, which is what the rest of this section reduces.

## Connection lifecycle (1.8.1)

```
 web request
   │
   ├─ probe of a non-existent file (wp-admin, .env …) ───────────────▶ 404, no database
   ├─ blocked address / over the rate limit ─────────────────────────▶ 429, no database
   ├─ fresh sitemap file ────────────────────────────────────────────▶ file, no database
   ├─ page in the page cache (public pages, robots.txt, feeds,
   │   ads.txt, favicon.ico, live refresh; tracking parameters ignored) ▶ file, no database
   │
   ▼ needs the database
 Database::configure()  (nothing opened yet)
   │ first statement
   ▼
 cooldown running? ── yes ─▶ older cached copy (STALE) or 503 + Retry-After, no attempt
   │ no
   ▼
 attempt 1 (budget: 2 attempts per request in total)
   ├─ success ─▶ one connection for the whole request ─▶ closed when the request ends
   └─ refused (transient)
        ├─ cooldown already running or another request holds the probe lock ─▶ give up (no retry)
        └─ took the probe lock: start the cooldown, wait 75–225 ms (300–900 ms for "not permitted"), attempt 2
              ├─ success ─▶ cooldown removed for everybody
              └─ refused ─▶ cooldown doubles (to 30 s) ─▶ STALE copy or 503

 command line (tools/cron.php)
   connect at start (fails fast if the database is down: exit 1, next minute tries again)
   └─ every cron step: ensureAlive() (a connection idle > 3 s is tested with SELECT 1 and replaced before use)
      ├─ long work without the database (site crawl): Database::release() first, reconnect on the next statement
      ├─ budget: 6 attempts per minute per process; no cooldown (visitors' failures never stop cron)
      └─ database unreachable: the remaining steps are skipped, the tick is recorded, nothing queued is lost
```

## Retries: before and after

| | 1.7.0 / 1.8.0 | 1.8.1 |
|---|---|---|
| Attempts per connection | 3 | 2 (`db.connect_attempts`) |
| Who retries after a refusal | every request | one request for the whole site (file lock), the others give up at once |
| Requests during a refusal | 1.7.0: each tried 3 times; 1.8.0: cooldown after the first failure was written | no attempt while the cooldown runs |
| Retries from helpers (reconnect after a dropped connection, a cron step's reconnect) | each could start another 3 attempts | all share the per-process budget: 2 per web request, 6 per minute per command-line process |
| Burst of 12 refused web requests (test) | up to 36 attempts | at most 13; 2 to 3 in the CI runs on six database servers |
| Wrong password, unknown database | 1 attempt | 1 attempt |
| Transactions | re-run only if the connection died before COMMIT; never after | unchanged |

## Remaining sources of connections that 1.8.0 still opened, now answered from files

| Request | Why it mattered |
|---|---|
| `?fbclid=…`, `?utm_source=…`, `?gclid=…` on any public page | Every visitor from Facebook, a newsletter or an ad has a different value, so every one was a cache miss and a connection. The parameters are removed before rendering (the browser keeps them for analytics) and the page is cached under its clean address. |
| `/favicon.ico` | Asked for by every browser and crawler; it read the setting that says where the icon is. |
| `/ads.txt` | Fetched regularly by ad crawlers, also when it answers 404. |
| `live-feed.php` | Every open live-blog page asks for changes every 30 s: 300 readers were 10 connections a second during live coverage. Readers on the same revision share one cached answer for 10 s; a new update drops it at once. |
| Every hit of an old address with a redirect | `UPDATE redirects SET hits = hits + 1` emptied the whole page cache each time, so a crawler following old links made every reader miss. Hit counters no longer count as a content change. |

Every emptying of the page cache is now recorded with its cause (`storage/logs/pagecache-flush.log`, shown in Reliability &
Jobs). If it happens often, that list names the table whose write did it.

## The CLI "server has gone away" of 1 December, 22:05:22 IST

That time is 16:35 UTC; release 1.7.0, which tests an idle connection before every cron step, was published at 16:27 UTC
the same day, so the site was almost certainly running 1.6.x, which had no reconnection. The error record's **CMS** field (now
shown next to each database error in Reliability & Jobs) tells which version raised it. In 1.7.0 and later, a cron
connection idle for more than 3 s is tested and replaced before use (tested with `wait_timeout = 2` and a 3-second job, and
a real server restart in CI), and 1.8.1 also releases the connection before the site crawl.

## The other warnings (investigated separately)

- **PHP errors (247 in 24 h).** I cannot see production's records. Reliability & Jobs now groups the records by cause (class,
  file and line, message), so 247 records show as their few causes with counts. Errors raised by the database layer that were
  counted as "php" (a `RuntimeException` from the connection manager, text with `SQLSTATE[`) are now counted as "database".
- **Search-engine access (403).** Answers 403 for `/`, `/sitemap.xml` and `/robots.txt` come from the web server or
  Hostinger's bot protection before PHP runs (the CMS never answers 403 there). They cost no database connection and are not
  the cause of the refusals.
- **Trusted proxy.** The warning appears when a request carries `X-Forwarded-For` or `CF-Connecting-IP` while
  `app.trusted_proxies` is empty. Then the CMS sees the proxy's address for every visitor: sign-in throttling is shared
  by everybody behind it, and the request limits switch themselves off (they never block a shared address). It has no
  effect on database connections. Set the proxy's address ranges only from the host's or CDN's documentation.

## Edits made outside the CMS

A change written straight into the database (phpMyAdmin, an SQL import) does not pass through the CMS, so the page cache
cannot know about it: the old page is shown until its time to live ends (at most 15 minutes, 60 s for the home page). Press
**System → Cache Management → Clear page and data cache** after such an edit. In 1.8.0 that button did not clear the
cached pages; it does from 1.8.1.

## New settings (all optional)

| Key | Default | Meaning |
|---|---|---|
| `db.connect_attempts` | 2 | attempts per connection (was 3) |
| `db.connect_budget` | 2 | attempts per web request, in total |
| `db.cli_connect_budget` | 6 | attempts per minute per command-line process |
| `db.cooldown_max` | 30 | longest cooldown, seconds |
