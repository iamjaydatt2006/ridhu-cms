# Ridhu CMS — API Reliability Report

## Root causes found and fixed

| # | Finding | Fix | Evidence |
|---|---|---|---|
| R1 | `api/index.php::api_input()` read the whole body unbounded (`file_get_contents('php://input')`) before any size check — a multi-MB JSON body was buffered and decoded on every POST | `App\Api\Json::rawBody()` bounds reads at 1 MiB (413 `payload_too_large` before decoding); multipart form uploads bypass `php://input` as before | `tools/api-test.php`: oversized body → 413 |
| R2 | `live-feed.php` polling endpoint had **no rate limit** (unlike its sibling `/api/v1/live/{id}` at 240/min/IP) | `App\Api\RateLimit` 240/min/IP + `Access-Control-Allow-Origin: *` (credential-less) | code inspection; unit-tested limiter |
| R3 | Public counters (`view/like/unlike/share`) double-counted on client retries | Optional `Idempotency-Key` (scoped action+story+IP+key, 10-min stored result, `idempotent_replay:true`); no key = unchanged behaviour | `tools/api-test.php` replay check |
| R4 | Five separate rate-limiter implementations (cache ×2 shapes, session ×2) | One implementation `App\Api\RateLimit`; Retry-After from oldest hit everywhere | unit checks in `tools/api-test.php` |
| R5 | Two admin story-search inputs fired overlapping lookups with no cancellation | `AbortController` cancels the previous request (`admin/article-kit.js`, `admin/appearance.js`) | `node --check` |

## Already sound (verified, unchanged)

- **DB layer**: one PDO per request (`src/Database.php`), request-scoped SELECT memoization dropped on writes,
  bounded retry/cooldown for transient codes (2002/2006/2013/1040/1203/1205/1213/1226/1290), writes never
  blindly retried (commit-uncertain writes surface 503), 503 + `Retry-After` on connect failure, stale page
  cache served before the error page. No connections are created in loops; the pre-bootstrap cron token check
  avoids opening a connection for unauthenticated cron hits entirely.
- **Idempotency elsewhere**: live-admin saves (unique `(article_id, client_token)`), push receipts (HMAC token
  + once-only `IS NULL` update), newsletter upsert, collab draft revision checks (409), navigation menu
  revisions (409), backup/update job locks + chunked-upload offsets.
- **Error handling**: public API maps transient DB errors to 503 (logged via `AppErrors::event`), everything
  else to a redacted 500 with a reference code; permission/validation paths return 4xx, never 200-on-failure
  and never 500-for-validation. Admin bulk API catches `Throwable` → logged 500 envelope.
- **Observability**: every response carries `meta.request_id` (and `X-Request-Id` on the wire); uncaught errors
  are recorded (redacted, rotated 1 MB ×3) and readable in Admin → System → Reliability; slow requests are
  logged once at shutdown. Secrets are redacted from log lines by key name and value pattern.

## Limitations / not verified

- No load testing was performed (per hosting constraints); connection-burst behaviour is reasoned from the
  existing cooldown design and covered by `tools/reliability-test.php` in CI, not re-measured here.
- MariaDB/MySQL behaviour is verified by CI's `database-matrix` job and locally only against the one configured
  test database (see API_PERFORMANCE_REPORT.md for what was run locally vs in CI).
