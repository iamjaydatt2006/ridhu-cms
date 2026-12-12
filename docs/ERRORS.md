# Error pages

`App\ErrorPages` answers every error with its real HTTP status code, the right headers and a page.
Texts, illustrations and links are in **Admin → Error Pages** (admins only), together with the list of blocked scanner addresses.

| Code | Where it comes from in this application |
|---|---|
| 400 | Query string that is not valid UTF-8 (`ErrorPages::guardRequest`) |
| 401 | Admin JSON/POST request without a session (page views are sent to the sign-in form instead) |
| 403 | Signed-in user without the needed role or permission |
| 404 | Unknown address, story, category, tag, author or web story |
| 405 | A POST-only address opened with GET (sends `Allow`) |
| 408 | Raised by the web server only (`ErrorDocument`) |
| 410 | A published story that was deleted (`gone_urls` table) |
| 413 | POST larger than PHP's `post_max_size` |
| 414 | Address longer than 2,048 characters |
| 415 | API POST with a body type other than JSON or form data |
| 422 | API and comment validation (JSON responses) |
| 429 | API and comment rate limits (`Retry-After` sent) |
| 500 | Uncaught exception or fatal error (details go to the PHP error log only) |
| 501 | Method other than GET, HEAD, POST or OPTIONS |
| 502, 504 | Raised by a proxy, CDN or the web server, never by PHP |
| 503 | Database unreachable (`Retry-After` sent, served without the database) |

Headers on every error: `X-Robots-Tag: noindex`, no `Location`, `Cache-Control: no-cache` (4xx),
`no-store` (5xx and 429) or `public, max-age=3600` (410). Requests with `Accept: application/json`
or `X-Requested-With` get a JSON body instead of a page.

## Errors that happen before PHP runs

502, 503 and 504 (and 500 when PHP itself is broken) are produced by the web server, a reverse proxy
or a CDN. Application code cannot show a page for them, so plain HTML files are kept in `/errors/`
(`500.html`, `502.html`, `503.html`, `504.html`). They need neither PHP nor the database.
Admin → Error Pages → Options → *Publish fallback pages* rewrites them with your texts.

**Apache** — already configured in `.htaccess` (`ErrorDocument`). Note: `ErrorDocument` inside
`.htaccess` only applies to errors Apache raises for this site. A load balancer or CDN in front of
Apache shows its own page unless configured as below.

**nginx** (in the `server` block):

```nginx
error_page 500 /errors/500.html;
error_page 502 /errors/502.html;
error_page 503 /errors/503.html;
error_page 504 /errors/504.html;
location ^~ /errors/ { internal; }
fastcgi_intercept_errors off;   # keep PHP's own 4xx/5xx pages and status codes
```

**Cloudflare / other CDNs** — upload or point the provider's custom error pages (5xx / origin
unreachable) at the files above. This has to be done in the provider's dashboard.

**Cloudflare Speed Brain (`503` with `cf-speculation-refused`)** — Speed Brain adds a `Speculation-Rules` header and the
browser prefetches likely next pages with `Sec-Purpose: prefetch`. Cloudflare answers such a prefetch only from its own
cache and refuses the rest with `503`, `Content-Length: 0`, `Vary: sec-purpose` and
`cf-speculation-refused: prefetch refused: not eligible` ([Cloudflare docs](https://developers.cloudflare.com/speed/optimization/content/speed-brain/)).
That answer never reaches the site: it has no `X-Request-Id` or `X-Ridhu-Cache`, and the same request sent to the origin
gets the normal 200 page. The reader is not affected (the browser loads the page normally on the click), but the 503s show in
Cloudflare analytics and in uptime tools that send the header.

HTML pages are not cacheable at Cloudflare on purpose: each carries a per-visitor form token and they answer
`Cache-Control: private` (see `docs/CONNECTIONS.md`). Do not turn on *Cache Everything* for HTML to make prefetches
"eligible"; readers would get other readers' tokens and signed-in pages. To stop the refusals, turn Speed Brain off in the
Cloudflare dashboard (*Speed → Settings → Content Optimization → Speed Brain*). Leaving it on is harmless.

## Diagnostics

There is no error log screen. What is kept:

- Every uncaught exception and fatal error gets an 8-character reference. The 500 page shows it (visitors) and, to a signed-in
  administrator, the reason and the file and line. The full record is a JSON line in `storage/logs/app-errors.log`
  (denied to the web, rotated at 1 MB, database password and secrets redacted). Look a reference up with `grep REF storage/logs/app-errors.log`.
- PHP's own error log (`error_log`) receives one line per failure, as before.
- *Admin → System Health* and *Reliability & Jobs* show the error counts of the last day.
- The audit trail table `seo_log` records backups, updates, cron runs and settings changes (kept 90 days).
- Table `error_log_entries` of earlier versions is no longer written or read. It can be dropped after a backup:
  `DROP TABLE error_log_entries;`

## Checking

`php tools/http-status-check.php https://example.com` sends real requests and compares status
codes and headers (also run in CI). A request that gets
no answer is reported as "not tested", never as passed.
