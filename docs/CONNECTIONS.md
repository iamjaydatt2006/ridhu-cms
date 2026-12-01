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
