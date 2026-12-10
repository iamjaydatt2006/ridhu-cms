# Ridhu CMS — API Migration Plan

The audit found a mature system whose main risks were **duplication of cross-cutting concerns** and a few
unbounded surfaces — not broken endpoints. The migration is therefore incremental and contract-preserving:
no endpoint URL, method, or response field was removed or renamed.

## Already done (this change)

1. **One rate limiter.** `api_rate_limit()` (file cache), `admin/live-api.php` (cache), `like.php`/`share.php`
   and `seo-analyzer-api.php` (session) each had their own sliding-window implementation. All cache/session
   variants now delegate to `App\Api\RateLimit` (public API + live-read + like/share + admin live migrated;
   the SEO analyzer's session limiter is documented as equivalent and left as-is because its buckets are
   per-session by design and it shares nothing else). Retry-After is now computed from the oldest hit.
2. **Bounded request bodies.** `App\Api\Json::rawBody()` caps JSON bodies at 1 MiB (413 before decoding) for
   the public API; collab (413) and navigation (4 MB) already had caps and were kept.
3. **Missing rate limit found and fixed.** `live-feed.php` (polling) had none; now 240/min/IP like
   `/api/v1/live/{id}`. It also gained `Access-Control-Allow-Origin: *` (it is credential-less, like the API).
4. **Idempotent public counters.** `POST /api/v1/articles/{id}/view|like|unlike|share` honours an optional
   `Idempotency-Key`: a replay within 10 minutes returns the stored result without recounting. No key → today's
   behaviour. Existing server-side idempotency kept: live-admin `client_token` (unique index), push-event
   token + `IS NULL` once-only update, newsletter `ON DUPLICATE KEY`, collab draft revisions, navigation
   revision conflicts (409), backup/update job locks.
5. **JS request cancellation.** `admin/article-kit.js` and `admin/appearance.js` story lookups now abort the
   previous in-flight request (navigation search already had sequence guarding; media/admin lists already abort).
6. **Tests + docs.** `tools/api-test.php` (unit + HTTP contract, skips are reported NOT VERIFIED), this plan,
   `API_INVENTORY.md`, `API_ARCHITECTURE.md`, `API_RELIABILITY_REPORT.md`, `API_PERFORMANCE_REPORT.md`,
   `API_SECURITY_REPORT.md`, `docs/api/openapi.yaml`, and a CI step (see below).

## Deliberately NOT done (would break contracts or add risk)

- Merging `like.php`/`share.php`/`comment-action.php` into `/api/v1/*`: the website flows are session+CSRF,
  the app flows are stateless+rate-limited; both already share the underlying services. Keeping both adapters
  is the backward-compatible choice.
- Renaming envelope fields (`ok`, `error` as string on some admin endpoints): JS consumers depend on them.
  `meta.request_id` was added alongside instead.
- Persistent DB connections or connection pools: unsafe on the target hosting (per-request PHP-FPM).
- A framework/controller directory restructure: the file-per-endpoint + service-layer shape already separates
  routing, authorization, business logic and persistence; moving files would risk the deployment model.

## CI changes

`tools/api-test.php` is added to the existing `seo` job (demo site, production-host config) right after the
site is seeded, so its HTTP checks run against a real server+database in CI rather than being skipped.
The `database-matrix` job (MySQL 8.0/8.4 × MariaDB 10.6/10.11/11.4/11.8, PHP 8.1–8.4) already installs through
the wizard and runs the full flow suites (`site-test`, `live-test`, `push-test`, `reliability-test`,
`collation-test`, `db-integration-test`) on both engines — unchanged.

## Future (optional, not required for release)

- Migrate `admin/seo-analyzer-api.php`'s session limiter onto `App\Api\RateLimit` with a session principal.
- ETag/conditional-GET on `GET /api/v1/articles` list responses (they are cached 60s server-side already).
- Cursor pagination for `/articles` if list sizes grow (current offset pagination is capped at 50/page).
