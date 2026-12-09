# Production reliability fixes — 1.9.1

What was reported from production (theridhutimes.com, 1.9.0 on PHP 8.3.37 / MariaDB 12.3.4 /
LiteSpeed / Hostinger Business behind Cloudflare), what was measured locally against disposable
MariaDB copies seeded from `database/install.sql` + demo data (scaled to 10,066 articles /
10,660 article-tag links), and what changed. Status words: FIXED (code changed and verified),
PARTIALLY FIXED, NOT FIXED, INFRASTRUCTURE ISSUE (the fix belongs to the hosting/CDN layer),
REQUIRES PRODUCTION VERIFICATION (only the live site can prove it).

**How 1.9.1 was built.** Two 1.9.1 lines existed: `fix/prod-reliability-1.9.1` (dependency-bucket
page-cache invalidation) and `reliability-1.9.1` (scope-timestamp invalidation, stored 404s,
`StoryInvalidation`, expanded DbStats — also see `docs/RELIABILITY-1.9.1.md`). The release takes the
union: the remote line as base (its design is finer-grained — per-page scope files, negative caching,
editor-write wrapping), the merged SEO indexing policy from `main`, plus the local line's unique fixes
(tag JOIN + covering index, slug maps, unparsed-write logging, CF-Ray recording, scoped fragment
forgetting, wider CI matrix). Nothing from either line was dropped.

## H1 — Page cache 0% hit ratio → FIXED (code), REQUIRES PRODUCTION VERIFICATION (hit ratio)

**Cause found in code.** `PageCache::flush()` moved one global generation; every cached page
recorded it, so any flush staled all ~2,975 pages at once. Production flushed 3,011 times in 24 h
(one every ~29 s) — no page lived long enough to be served twice.

**Fix.** Scope-based invalidation (remote line): each cached page records the scopes it depends on
(`PageCache::depend()`, `story:` scopes) and renders are compared against per-scope change files
(`storage/cache/pages/inv/`); `invalidate()` bumps only affected scopes. `StoryInvalidation` wraps
editor writes: drafts drop nothing, public edits drop that story + home + its categories/authors/tags
+ archive scope + the stored-404 scopes it may now answer; hiding/removing/breaking stories still
drop everything (other pages link to them). `Cache::forget()` now maps known fragments (nav, ticker,
home_data, stories) to their scope instead of a global flush; unknown keys still flush globally.
`flush()` remains for schema/restore/upgrade and unparsed writes. Freshness is judged from when the
render started, so a page that finished after a change cannot be stored as fresh.

**Proof.** Local probe (union branch): cold home then warm HIT with 0 SQL / 0 connections; unknown-tag
404 is stored and then served as a HIT (120 s negative entries); `Cache::forget('nav_v2')` leaves
pages HIT (scope `nav` only). Reliability suite asserts the scoped contract (229 checks).

## H2 — `write:unparsed` (2,478/day) → FIXED

**Cause found.** `Comments.php:157` runs a `WITH RECURSIVE … SELECT` on every article view. The
1.9.0 classifier did not recognise `WITH`, so every article view flushed the whole site. It also
missed schema-qualified/aliased tables, `DELETE x FROM …`, leading comments, and the counter-only
UPDATE test used `stripos()===0`, missing leading whitespace.

**Fix.** The remote line's `isReadStatement()` walks past CTEs quote-aware and only trusts a final
`SELECT`. The union adds `Database::noteUnparsedWrite()` — anything still unclassified logs caller +
redacted truncated statement to `storage/logs/unparsed-writes.log` before the safe global flush, and
the classifier now understands qualified/aliased/multi-alias shapes and leading comments.

## H3 — Excessive `Cache::forget` flushes (`web_stories` 230, `nav_v2` 43, `content` 40…) → FIXED

`Cache::forget()`/`forgetHome()` called the global `PageCache::flush()`. Now: known fragments
invalidate their scope; story changes go through `StoryInvalidation` (scoped); `forgetHome()` remains
only for genuinely sitewide changes (failed story block, unpublish/delete/breaking change, bulk,
settings of collab, sitemap rebuilds, restore paths).

## H4 — Tag traffic shape (106,222 req/day, ~11.9 SQL each) → PARTIALLY FIXED + REQUIRES PRODUCTION VERIFICATION

Whether most tag traffic is crawlers cannot be decided from code; it needs the production
User-Agent/ASN summary for `/tag/` (owner export) before any crawler policy changes. What is true
regardless: with scoped invalidation the pages are served from cache (0 SQL) on repeat requests, and
stored 404s answer unknown tags without a connection. **No application-level crawler throttling was
added**; Googlebot/Bingbot are never throttled in app code (verified crawlers are exempt in
`Security\RateLimit` via reverse+forward DNS — `Security\Crawlers`).

## WP-D — Tag-page cost → FIXED

`Articles::byTag()`/`countByTag()` used `a.id IN (SELECT … FROM article_tag …)`; at 10k articles the
optimizer ignored the tag index and scanned by category (EXPLAIN verified locally). Rewritten as
JOINs driven from `article_tag` (`fromTag()`, bounded by the tag's own rows) over a new covering index
`idx_at_tag_article (tag_id, article_id)` (in `install.sql`; idempotent migration
`202612090001_tag_index`). Unknown tag: bySlug → taxonomy redirect check → stored 404 (measured:
6 queries cold, then HIT).

## WP-E — Whole-site query audit → FIXED (measured items)

Cold-render statement counts (local, DbStats): home 58→32, tag page 15→9 (4 content queries),
unknown-tag 404 10→6 then stored, unknown-path 404 8→4. Sources removed: 17× per-slug category
lookups and 3× per-slug page lookups (request-scoped slug maps in `Pages::bySlug` /
`Categories::findBySlug`, cleared by `Database::afterWrite` on writes to those tables); uncached
error-page popular/trending lists (now `Cache::remember` 60 s). Warm pages: 0 queries /
0 connections. Category listing additionally uses the remote line's index-friendly UNION form.

## WP-C — Connection pressure / 503s → FIXED (mechanism), REQUIRES PRODUCTION VERIFICATION (counts)

The 1.9.0 connection policy was already sound and is unchanged: non-persistent PDO, at most
`db.connect_budget` (2) attempts per web request, one site-wide probe under a file lock, doubling
cooldown (1 s → `db.cooldown_max`), socket fallback for CLI `localhost`. Verified locally by
simulation on the union branch: wrong credentials → 503 + `Retry-After`; DB stopped → cached pages
serve stale (200), first uncached request 1 attempt → 503, next requests 0 attempts (cooldown,
instant 503); DB restart → next request reconnects and clears the cooldown. The production pressure
came from render frequency (H1–H3), which scoped invalidation + stored 404s remove; the 24 h
connection counter must be re-checked after deploy.

## WP-F — HTTP status correctness → FIXED (verified)

`tools/http-status-check.php` against the local site: 19/19 (200 home, 404 unknown
story/category/tag/author/web-story/address, 410 deleted, 405/501/414/400/401/415, static
500/502/503/504). The remote line additionally fixed HEAD/ETag/Content-Length semantics (`http_etag_matches()`
across feeds, sitemaps, favicon, robots, PageCache), API 405+`Allow`, 400 on malformed JSON, API
503+`Retry-After`, and canonical 1-hop 301s. The CMS sends 403 only for real authorization decisions
and correct probe answers (`/.git/config`, `/database/install.sql`, `/composer.json`, WordPress/
admin-tool probes) — those correct 403/404 answers are unchanged; nothing was bypassed.

## WP-G — 403 / security triage → INFRASTRUCTURE ISSUE (home/robots/sitemap 403s) + REQUIRES PRODUCTION VERIFICATION

H6 verdict: the 30× 403 on `/`, `/robots.txt`, `/sitemap.xml` (last 2026-12-08 04:20:31) never
reached PHP — the CMS would have written an error-log entry with a request id; instead the owner
saw them only in server/CDN logs. PHP never runs for those responses, so no application fix exists;
they came from Hostinger/ModSecurity/Imunify/Cloudflare in front of the site. Owner checklist:
hPanel Security events and Imunify360 logs at those timestamps; allow verified Googlebot/Bingbot;
confirm Cloudflare SSL = Full (strict), Always Use HTTPS, no duplicate www redirect, Verified Bots
category (no broad skip). CMS-side preparation done: error events now record `CF-Ray` and error
responses echo `X-Request-Id`/`X-CF-Ray`, so the next occurrence can be matched to a Cloudflare
Security Event by id. Trusted proxies: confirm Cloudflare ranges are loaded (Admin → Hosting &
Server → Trusted proxies); until they are, probe blocking and rate limits stay inert by design
(`Probes::canBlock` refuses to block behind an untrusted proxy) — correct, but the owner should
load the ranges for the blocking to activate. Delete `install.php` from the live site if present.

Probe accounting (owner data: wordpress 382, dotfiles 1,019, admin-tools 112, dumps 807, secrets
184, other-cms 17, 0 blocked since Dec 2) matches H5: with trusted proxies unset, `canBlock` is
false for proxied requests, so probes are answered cheaply but never blocked. Loading Cloudflare
ranges (above) activates blocking for direct scanner IPs; edge IPs remain unblockable by design.

**CodeQL:** all 21 alerts are `fixed` (none open) — verified via the GitHub API at audit time.
Dependabot and secret-scanning: no alerts.

## WP-H — Error logging → FIXED (CF-Ray) ; classification unchanged by design

`AppErrors` already redacts (secret-looking context keys, DB password in messages, 1,000-char cap),
rotates at 1 MB, and records the final status actually sent. 1.9.1 adds `cf_ray` to every record and
`X-Request-Id`/`X-CF-Ray` response headers (404/500/503 paths). DB-free error paths (503 unavailable,
standalone 5xx, static `/errors/*.html`) verified unchanged.

## WP-I — Cron → verified, locks tightened by the remote line

Fast/heavy phases have separate non-blocking `flock`s; `Jobs\Ticks` records start/end/gap and flags
missed ticks (locally observed: a 1,380 s gap recorded as missed). The remote line adds a lock-guarded
schedule tick, cron-health gating of the visitor-triggered fallback, `Cache::prune()` in the cache
step, and releases the DB connection before outbound HEAD link checks. Verified locally: kill -9
mid-run → next run starts immediately (lock released by the OS); overlapping runs do not corrupt
state; overdue jobs are picked up by time, not by tick. Owner check: cron uses the PHP 8.3 binary
(hPanel → Cron Jobs → PHP version) — the CLI `2002` socket failure is already handled by the socket
fallback and logged to `storage/logs/cli-connect-failures.log` with the PHP binary path.

## Before / after (local disposable MariaDB 11.8, 10,066 articles, union branch)

| Request | Before (1.9.0) | After (1.9.1 union) |
|---|---|---|
| Home, cold | 58 SQL / 1 conn | 32 SQL / 1 conn |
| Home/article/category/tag, warm | 0 / 0 when it survived — production flushed every ~29 s, so ~never | 0 / 0, and pages survive unrelated writes |
| Tag page, cold | 15 SQL (IN-subquery scans by category) | 9 SQL (4 content), JOIN bounded by tag rows |
| Unknown tag 404 | 10 SQL every time | 6 SQL cold, then stored 404 HIT (0 SQL, still 404) |
| Unknown path 404 | 8 SQL | 4 SQL cold (extras cached 60 s) |
| One `Cache::forget('nav_v2')` | every page MISS | pages stay HIT (scope `nav` only) |
| Article view (WITH RECURSIVE read) | global flush (`write:unparsed`) | no flush |
| DB down, cached page | 200 stale | 200 stale (unchanged) |
| DB down, uncached | 503 after ≤2 attempts, then cooldown 0 attempts | unchanged |
| HEAD / ETag / Content-Length | partial support | supported across feeds, sitemaps, favicon, robots, PageCache |

Production hit-ratio and connection counters can only be proven on theridhutimes.com after deploy
(Admin → System → Reliability & Jobs, 24 h window). Expected: flush-log causes become
`scoped:story` / `write:<table>` lines; `write:unparsed` should fall to ~0 — check
`storage/logs/unparsed-writes.log` for any remaining shapes.

## Deploy / rollback

1. Fresh backup (Admin → Backup & Restore, or hPanel snapshot) — required before upgrade.
2. Update via Admin → System → Updates, or extract the 1.9.1 ZIP over the site keeping `config/`,
   `storage/`, `assets/uploads/`. Delete `install.php` if present.
3. Migrations are additive and idempotent: `idx_articles_status_created`,
   `idx_articles_type_status_pub` (articles), `idx_at_tag_article` (article_tag). Online ALTERs,
   seconds at this table size.
4. Rollback: restore previous files (or the backup). Added indexes are ignored by older code;
   `storage/cache/pages/inv/` and bucket files are harmless cache folders.
5. Post-deploy checks (24 h / 72 h): Reliability page — cache hit ratio, `pagecache-flush.log`
   causes, DB-error count, cron ticks; `unparsed-writes.log` empty; Cloudflare Security Events for
   any new home/robots 403 (match `CF-Ray`).

## Tests

Local (this machine, disposable MariaDB 11.8 + `php -S` workers, 10,066 articles):
`tools/reliability-test.php` 345/345 (main copy) and 353/353 (pristine CI-sequence copy run under
the production ini settings `output_buffering=4096`, `implicit_flush=Off`),
`tools/seo-indexing-test.php` 140/140, `tools/http-status-check.php` 19/19,
`tools/sitemap-validate.php` OK (0 errors), `tools/live-test.php` 98/98,
`tools/authors-test.php` 64/64, `tools/collab-test.php` 183/184 (one failure is a synthetic-seed
artifact: the 10,000 seeded articles have no author-credit rows — demo articles pass; not a code
regression), failure simulations (wrong credentials, DB down/restart, cron kill-9, CLI localhost
socket), cold/warm query measurements via `tools/perf-probe.php`.

**CI-only defect found and fixed during release verification.** On a bare local php.ini
(`output_buffering=0`) stored 404s worked, but CI (setup-php's production ini) failed all four
stored-404 checks in every database cell: `ErrorPages::send()` kept the capture buffer by assuming
it was output-buffer level 1, and with `output_buffering` on, PHP's own buffer sits beneath
PageCache's — cleaning down to level 1 popped and discarded the capture handler itself, so the 404
rendered but was never stored. `send()` now keeps the buffer whose handler is `PageCache::capture`
(found by name via `ob_get_status()`). The same run exposed a second latent defect: the memoised
cache generation never expires inside long-lived `php -S` workers, so a worker could serve pages
stored before another process's `flush()`; `generation()` now reads the generation file per call.

CI (`.github/workflows/ci.yml`): PHP 8.1–8.5 lint, PHPStan, MySQL 8.0/8.4 + MariaDB
10.6/10.11/11.4/11.8 database matrix (PHP 8.1 cell added in 1.9.1), package/manifest
verification, `tools/explain-hot-queries.php`. MySQL 5.7 and MariaDB 10.4/10.5 remain
accepted-but-untested (declared in `docs/DATABASE_COMPATIBILITY.md`); MariaDB 12.x is not in CI — the
version parser already handles it and production runs 12.3.4.
