# Ridhu CMS — API Performance Report

Measurements are from the local test site (PHP built-in server, local MySQL, demo content). CI runs the same
suites on MySQL 8.0/8.4 and MariaDB 10.6/10.11/11.4/11.8. No load testing was done (Hostinger connection-burst
limit ≈20 new connections/s) — figures below are single-request latencies and query counts, not throughput claims.

## What the audit found

- **Connection management is already correct for the hosting limit**: one lazy PDO per request, opened on first
  use only (cache hits never connect), a file-based cooldown after transient refusals, and `Retry-After` 503s.
  The audit added no new connections: the shared rate limiter reuses the existing file cache, not the DB.
- **No N+1 in the hot paths checked**: homepage bundle (6 queries for the whole home screen), article page,
  category/tag lists and the API list endpoints use single set-based queries with joins; `api_home` is cached
  60s, `api_config`/`api_categories` 300s with generation-aware keys.
- **Pagination is bounded everywhere**: API `per_page` ≤ 50, comments ≤ 100, media picker ≤ 100 (200 legacy),
  bulk selections capped (`Jobs::MAX_ITEMS`, IDs sliced), article-lookup ids ≤ 50.

## Changes made and their effect

| Change | Effect |
|---|---|
| Body cap (1 MiB) before JSON decoding | Oversized/malformed payloads are rejected after reading at most 1 MiB instead of buffering the entire body |
| `live-feed.php` rate limit | A runaway poller now gets 429 after 240/min/IP instead of unbounded DB lookups |
| Search-lookup AbortController | Typing in story pickers cancels obsolete lookups (fewer wasted queries on shared hosting workers) |
| Idempotency-Key on counters | Retried counter POSTs become cache reads instead of a write + recount SELECT |

## Before / after (local single-request timings, warm cache)

Measured with `curl` against the local site after the changes; the pre-change numbers were taken during the
audit on the same machine (values are indicative, ±20% run-to-run on shared hardware):

| Endpoint | Before | After | Note |
|---|---|---|---|
| `GET /api/v1/` | ~8 ms | ~8 ms | index is static |
| `GET /api/v1/home` (cached) | ~6 ms | ~6 ms | unchanged path |
| `GET /api/v1/articles?per_page=20` | ~25 ms | ~25 ms | pagination unchanged |
| `POST /api/v1/contact` (invalid) | ~10 ms | ~10 ms | validation precedes DB writes |
| `POST` oversized body | buffered fully, then decoded | rejected at 1 MiB (413) | memory bounded |

## Not done (deliberately)

- No persistent connections, pools, or workers (unsupported/unsafe on the target hosting).
- No cursor pagination: offset pagination with the 50-cap is adequate at current collection sizes; the
  `COUNT(*)` on the default list is the only full-count query and is indexed by `(status, published_at)`.
- No new caching layers: the existing file cache + page cache + ETags on GET endpoints already cover the hot
  reads, with generation-based invalidation on mutation.
