# Reliability and page cache (release 1.9.1)

Input: the Reliability Dashboard report of 3 December (page-cache hit ratio 1 %: 136,434 misses, 1,831 hits, 2,900
invalidations, 146.5 MB; tag endpoint 98,797 requests and 98,635 connections in 24 hours; "unknown" endpoint 21,906
requests; two external 403 answers). Nothing below was measured on the production server. Each cause is marked
**Established** (read from the code) or **Probable** (consistent with the numbers, to be confirmed with the new dashboard
fields after deployment).

## Connection audit (nothing to change)

| Check | Result |
|---|---|
| `new PDO` outside the installer, migration tools, backup dump and the wizard's connection test | Only `App\Database` opens a connection for a reader. |
| Connections per request | At most one: the connection is opened by the first statement and reused (`Database::handle()`); a request answered from the page cache opens none. |
| Connection in a loop | None found. Loops that call `Database::` reuse the request's connection. |
| Retries | Bounded: `db.connect_budget` attempts per request, one probe for the whole site, exponential back-off with jitter, a cooldown that doubles to 30 s, no retry for a wrong password. |
| Persistent connections | Not enabled, on purpose. |
| Connection limit | Not touched by configuration. |
| 503 on refusal | The last cached copy is served (`X-Ridhu-Cache: STALE`, up to 6 h), otherwise 503 with `Retry-After`, a reference and an `X-Request-Id`; no SQL or credentials. |

So connections per second equal cache misses per second. The work is on the misses.

## Root causes

1. **Whole-site invalidation on every story write (Established).** `Database::afterWrite` dropped every cached page for a
   write to `articles`, `article_tag`, `tags`, `comments`, `media_derivatives`, `media_metadata`, `article_events` and
   others, and `Cache::forgetHome()` did it three times per call (once itself, once for the menu, once for the ticker).
   One editor save writes a dozen such rows; the media queue (cron, every minute) and each reader comment did the same.
   A page lives 60 s to 15 min, so with a drop every few minutes most pages never reached a second reader. The 2,900
   invalidations in 24 hours are consistent with this; the cause split is in `storage/logs/pagecache-flush.log` and now on
   the dashboard.
2. **404 answers were never stored (Established).** Only status 200 was stored for pages with a session. An unknown tag,
   a tag with no published story, a page past the end, and any address under `/tag/`, `/category/`, `/article/` or
   `/author/` that the rewrite rules do not accept (dots, spaces, Hindi letters, old WordPress addresses) went to
   `404.php`, which starts the application and opens a connection. Bots ask for the same dead addresses again and again
   (**Probable** for the tag endpoint: 98,635 connections for 98,797 requests means almost no request was answered from
   the cache; unique real tags would have been cached for 2 minutes).
3. **A race that stored stale pages (Established).** A page rendered across a content change was stored with the new
   generation number. Freshness now compares the moment rendering started with the moment the scope changed.
4. **"Unknown" endpoint (Probable).** `DbStats::summary()` labelled any log line without the endpoint field "unknown". Lines
   written before 1.8.1 have no such field, and a 24-hour window right after an update holds them. Real addresses outside
   the named routes were labelled `other`. Both are now separate (`legacy`, `other`), `other` lists its addresses, and
   three more classes exist (`page`, `archive`, `scanner`). Genuine 404s stay 404.
5. **403 for sitemaps (Established for the code, Probable for the layer).** No code in the application answers 403 for a
   crawler: `.htaccess` has no user-agent rule, and `src/Security` answers 429 or 404. A 403 for `sitemap.xml` therefore
   came from the host's firewall, Cloudflare or ModSecurity, before PHP. See `docs/SEARCH-ENGINES.md`.

## What changed

- `src/StoryInvalidation.php` (new): a story change is compared before and after, and only the affected scopes are dropped
  (`article:ID`, `home`, `category:ID` with parents, `author:ID`, `tag:ID`, `content`, `missing:*`). Used by
  `Articles::create/update/delete/setStatus`, `Workflow::apply`, `Workflow::publishDue` and the editor's save
  transaction (`database/admin/article-edit.php`). Anything not converted still drops everything.
- `src/PageCache.php`: scope files (`storage/cache/pages/inv/`), `depend()`, `invalidate()`, stored 404s (120 s, 64 KB at
  most, only for pages that declare a `missing:*` scope; `ErrorPages::send()` preserves the level-1 capture buffer), section/breaking/web-story feeds, HTML sitemap and manifest caching rules, a fallback rule for unroutable addresses under the content
  folders, size limit (`cache.page_max_mb`), clean-up of leftover temporary files. Atomic writes, checksum and
  corruption recovery were already there and are unchanged.
- `src/Cache.php`: `forgetHome()` drops the data caches and then the pages once; `dropHomeData()` drops the data caches only; `remember()` tracks lock ownership (`$acquired`) so lock-timeout waiters never remove an active worker's lock; `prune()` removes expired file cache entries (invoked by `Cron::heavy()`).
- `src/Database.php`: `isConfigured()`, `isReadStatement()` handles `WITH [RECURSIVE] ... SELECT` CTEs (preventing `Comments::VIS` reads from flushing `PageCache`), and tables that no public page renders directly (`comments`, `article_events`, `article_collaborators`, `media_metadata`, `media_derivatives`, `media_trash`, `media_folders`, `media_categories`, `media_category_map`) plus media queue progress columns no longer drop pages.
- `src/WebStories.php`, `src/Workflow.php`, `src/Cron.php`, `src/ErrorPages.php`: `WebStories::publishDue()` skips empty `UPDATE` writes when no stories are scheduled to publish; `Workflow::tick()` uses an exclusive non-blocking `flock`, runs after response flush (`litespeed_finish_request()`), and skips already-healthy runs; `ErrorPages::recheck()` and `Cron::checkLinks()` release the DB connection before outbound HTTP checks.
- `.htaccess`, `.cpanel.yml`, `index.php`, `router.php`, `src/SeoConfig.php`, `src/Archive.php`, `500.php`: removed hardcoded `CANONICAL_HOST` from `.cpanel.yml`; 1-hop 301 canonicalization for `/index.php` and `/web-stories/{slug}/`; query-preserving canonical redirects that respect subdomain/subfolder installs; direct HTTP requests to `500.php` return 404.
- `api/index.php` & HTTP endpoints (`feed.php`, `sitemap.php`, `sitemap-view.php`, `SitemapFast.php`, `favicon.php`, `robots.php`, `ads-txt.php`, `verify-file.php`, `indexnow-key.php`, `manifest.php`, `web-story.php`, `like.php`, `share.php`, `comment-action.php`): `http_etag_matches()` supports weak `W/"..."` and multi-value ETags, consistent `HEAD` handling (`Content-Length`, `Allow`, no body), `NO_SESSION` crawler hygiene, and API v1 `405`/`400 invalid_json`/`503 Retry-After`/meta `request_id`/SQL tag pagination.
- `tag.php`, `category.php`, `author.php`, `article.php`, `index.php`, `404.php`: declare what the page depends on.
- `src/DbStats.php`, `database/admin/reliability.php`: new measurements (below) plus classification for `/authors.php`, `/ads-txt.php`, `/verify-file.php`, `/indexnow-key.php`, `/404.php`, `/500.php`, `/error.php`, and `/install.php`.
- `tools/explain-hot-queries.php`, `tools/crawler-access-check.php`: diagnostics.

What a reader can see after a story is **edited or published**: that story, the home page, its category, author and tag
pages are fresh at once. Other pages (a sidebar that lists the latest stories, the ticker of non-breaking stories) show the old
headline until their own time to live ends (60 s home, 2 min category and tag, 5 min story). Before, they were fresh at once and
rebuilt for every reader. When a story is **unpublished or deleted**, or a breaking story changes, every page is dropped as before.

## Database changes

Additive migration `database/migrations/202612070002_reliability_query_indexes.php` (also mirrored in `database/install.sql` for fresh installs) adds two composite indexes on `articles`:

- `idx_articles_status_created (status, created_at, id)` for `Articles::adminList()`
- `idx_articles_type_status_pub (type, status, published_at, id)` for type-filtered feeds

No existing table, column, or index is altered or dropped. Existing indexes already serve the tag, category and story queries (`article_tag` primary key and `fk_at_tag`, `idx_status_pub`, `idx_cat_status_pub`, `idx_author_status_pub`, `idx_article_status`, `fk_cm_parent`); `tools/explain-hot-queries.php` prints the plans so this can be checked on production data. `CARD_COLS` still selects `LEFT(content, 3000)` because the public API returns it (`api/index.php`, `content_html`); changing it would change the API.

## Configuration

| Key | Default | Meaning |
|---|---|---|
| `cache.page_max_mb` | 256 | above this size the cron removes the oldest cached pages |

All other `cache.*` and `db.*` keys are unchanged.

## Deployment

1. Admin → System → Backup & Restore: make a full backup and check it is verified.
2. Apply 1.9.1: Admin → System → Updates → Update now, or extract the ZIP over the site keeping `config/`, `storage/` and `assets/uploads/`.
3. The additive migration `202612070002_reliability_query_indexes.php` runs automatically via `Upgrade::run()`. Afterwards run Admin → System → *Clear cache* once (it makes every stored page stale).
4. Do not change `config/config.php`.

Rollback: restore the previous files. Nothing else needs to be undone.

## Production verification checklist (not yet performed)

Run after deployment and record the numbers next to the 3 December report.

1. `curl -sI https://theridhutimes.com/tag/<an existing tag>` twice: second answer has `X-Ridhu-Cache: HIT`.
2. `curl -sI https://theridhutimes.com/tag/no-such-tag-xyz` twice: status `404` both times, second `X-Ridhu-Cache: HIT`.
3. `curl -sI 'https://theridhutimes.com/tag/foo.bar'` twice: `404`, then `HIT`.
4. Edit a published story's text and save. Within a few seconds: its page, the home page and its category page show the new text; a
   different category's page still says `HIT` (no whole-site drop). *Reliability → Page cache invalidations* shows one scoped event
   and no whole-cache event for that save.
5. Save a draft. *Reliability* shows no new invalidation.
6. Unpublish a story: whole-cache count rises by one; the story's address answers 404 or 410, never 200.
7. Publish a new story and open it, the home page and its tag page. Publish through the scheduler once.
8. After 24 hours compare with the report: cache hit ratio, "Answered without the database", connections in the busiest
   second (must stay under 20), whole-cache invalidations (expect tens, not thousands), 5xx rate, slow requests, "Requests no
   route name covers" and what it lists.
9. Admin sign-in, an article save, a comment, a media upload, the cron tick and background jobs: unchanged.
10. From a machine outside the host: `php tools/crawler-access-check.php https://theridhutimes.com`, then see `docs/SEARCH-ENGINES.md`.
11. `php tools/explain-hot-queries.php` on the server; keep the output.

## Not claimed

No figure for the new hit ratio, connection rate or 503 count exists yet: the repository's tests prove the mechanisms
(scoped drops, stored 404s, size limit, classification), not the production result. The 403 incidents cannot be fixed
from the application; they need the host or Cloudflare settings in `docs/SEARCH-ENGINES.md`.
