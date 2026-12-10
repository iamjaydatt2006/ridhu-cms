# Ridhu CMS — API Architecture

How the API layer is organized after the 2026 audit refactor, and where new endpoints belong.

## Layers (existing structure kept — no forced reorganization)

Ridhu CMS is a file-based PHP application: each endpoint is a PHP file that bootstraps, authorizes, delegates
to a service in `src/`, and emits its response. That shape is preserved. New shared infrastructure lives in
`src/Api/`:

| Layer | Where | Responsibility |
|---|---|---|
| Routing | `api/index.php` dispatch table; `router.php` (pretty URLs); one file per admin `-api.php` | Resolve endpoint + method; 404/405 with `Allow` |
| Middleware (inline, per endpoint) | `admin/includes/guard.php` (session+role), `csrf_verify()`, `Auth::requirePermission()`, `App\Api\RateLimit` | AuthN/Z, CSRF, rate limiting — in that order, before business logic |
| Controllers (thin) | `api/index.php` `api_*()` functions; admin `-api.php` action switches | Read/validate input, call one service, shape the legacy envelope |
| Services | `src/Articles.php`, `src/Comments.php`, `src/Push/*`, `src/LiveBlogs.php`, `src/Media.php`, `src/Bulk/*`, `src/Collab/*`, `src/Backup/*`, `src/Update/*` | All business rules + authorization-dependent filtering |
| Repositories / DB | `src/Database.php` (single PDO singleton per request), `src/Cache.php` | Prepared statements only; request-scoped memoization; bounded reconnect/cooldown for the Hostinger connection-burst limit |
| Core (new) | `src/Api/Json.php`, `src/Api/RateLimit.php` | Bounded body reading, JSON/form decoding, legacy envelopes, one rate limiter |

`App\Database::isTransient()` + bounded cooldown already handle SQLSTATE 2002/2006/2013/1040/1205/1213 etc.:
reads may be answered 503 with `Retry-After`; writes are never blindly retried. One connection per PHP request
(no persistent pooling — unsafe/unavailable on shared PHP-FPM hosting).

## Response contracts (backward compatible)

- **Public API v1**: `{"ok":true,"data":…,"meta":{"request_id":…}}` /
  `{"ok":false,"error":{"code":…,"message":…},"meta":…}`. Unchanged from before the refactor apart from the
  added `meta.request_id` (already present) — consumers that read `data`/`error.code` are unaffected.
- **Session/admin AJAX**: `{ok:true,…}` / `{ok:false,error|message}` per endpoint (each documented in its file
  header). `App\Api\Json::ok()/fail()` emits the same shapes plus `meta.request_id`; new endpoints should use it.
- **Non-JSON**: HTML/XML/RSS/text/image/ZIP/binary endpoints keep their exact content types and streaming;
  nothing forces JSON onto them.

Status codes: 200/201/202/204 (success family preserved per endpoint), 400 validation-syntax, 401/403
auth, 404 missing, 405 + `Allow`, 409 conflict (navigation revisions, live push), 413 payload too large,
415 media type, 419 CSRF (legacy convention kept), 422 semantic validation, 429 + `Retry-After`, 503 transient
DB, 500 unexpected (redacted reference, logged server-side).

## Adding an endpoint

1. Public read/write → handler in `api/index.php` (+ index listing). Use `api_input()` (bounded), `api_rate_limit()`.
2. Admin AJAX → `admin/<name>-api.php` starting from `guard.php`, `Auth::requirePermission(...)`, CSRF check,
   then delegate to a service in `src/`. Use `App\Api\Json::ok()/fail()` for responses.
3. Add the caller in the matching JS with debounce/AbortController for search-as-you-type.
4. Document it in `API_INVENTORY.md` and `docs/api/openapi.yaml`; cover it in `tools/api-test.php`.
