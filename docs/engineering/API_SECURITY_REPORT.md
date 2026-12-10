# Ridhu CMS — API Security Report

## Verified controls (unchanged, re-checked during the audit)

- **SQL injection**: all queries go through `App\Database` prepared statements with native prepares; the few
  interpolated fragments are server-side allow-lists (placement/type/status enumerations) or `(int)`-cast id
  lists (`media-list.php`, `article-lookup.php` ids are `array_map('intval')` + sliced). LIKE terms escape
  `%_\\` (`addcslashes`) in search/tags/lookup/push pickers.
- **Authentication/authorization**: admin endpoints start from `guard.php` (strict-mode session, role check)
  and then `requirePermission()`/object-level checks (bulk job ownership, collab story access, live-blog team
  membership, article-lookup publish/verify filtering). Backups/updates are administrator-only and their
  internal self-requests require the running job's lock token compared with `hash_equals`.
- **CSRF**: every state-changing session/admin POST verifies the token (`X-CSRF` header or `_csrf`); failures
  answer 419 and nothing is written. The stateless public API and cron use rate limits / shared-secret token
  instead (no cookies are used there, so classic CSRF does not apply).
- **Uploads**: `Media::storeUpload()` validates by content (real MIME from bytes, dimension/size caps),
  untrusted filename/MIME are ignored; featured-image upload additionally allow-lists extensions server-side
  and re-checks the stored type is an image. `media-file.php` resolves paths from the DB and confines
  `realpath()` to the uploads/trash roots before streaming.
- **XSS/output**: JSON endpoints set `application/json` (+ `nosniff` where present), error messages never
  include SQL, paths, or stack traces; `AppErrors::redact()` strips passwords/tokens from logs; HTML content
  goes through the sanitiser (`src/Html.php`, covered by `tools/sanitizer-test.php`).
- **Rate limiting**: per-IP (public API writes + live reads), per-user (admin live), per-session (like/share/
  SEO analyzer), plus cron's 30s start throttle. All now share `App\Api\RateLimit` semantics.
- **Mass assignment / open redirects**: services pick explicit fields (e.g. `featured_meta` only the sent
  fields), newsletter redirects are constrained to the site host, `media-file` download names are sanitized
  of quotes/CRLF.
- **Webhook/push receipts**: `push/event` requires the HMAC token minted into the encrypted payload
  (`hash_equals`), and counts each delivery once.

## Changes made in this audit

| # | Issue | Fix |
|---|---|---|
| S1 | Public API accepted unbounded JSON bodies (memory/CPU exhaustion before any other check) | 1 MiB cap → 413 before decoding (`App\Api\Json::rawBody`) |
| S2 | `live-feed.php` had no abuse limit at all | 240/min/IP → 429 (`App\Api\RateLimit`) |
| S3 | CORS preflight on `live-feed.php` could not succeed cross-origin (no `Access-Control-Allow-Origin`); the endpoint is credential-less like the API | Added `Access-Control-Allow-Origin: *` |
| S4 | Rate-limit windows were per-endpoint re-implementations with inconsistent stores | Consolidated behind `App\Api\RateLimit` |

## Remaining risks (documented, not hidden)

- **CORS `*` on the public API** is intentional for a credential-less public API; it must never be combined
  with credentials — the API sets no cookies (`NO_SESSION`) and JS callers use `credentials:'omit'`.
- **`seo-analyzer-api.php` keeps a session-based limiter** (per-session buckets by design); equivalent limits,
  different store. Migrating it is optional polish, not a vulnerability.
- **Legacy CSRF status 419** (Laravel-style) is a site convention consumed by all JS; changing it would break
  every admin screen for no security gain.
- File-cache rate limiting is eventually consistent across PHP workers (each hit rewrites the window file);
  on single-host shared hosting this is the same store the previous implementations used. It is a brake on
  abuse, not a security boundary — authorization never depends on it.
- No penetration test was performed; coverage here is code-inspection + the existing CI suites (sanitiser
  XSS payloads, gitleaks secret scan, composer/npm audits, installer/backup abuse cases).
