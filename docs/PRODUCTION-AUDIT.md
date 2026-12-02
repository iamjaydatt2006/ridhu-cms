# Production audit (release 1.9.0)

What was reported on the production site (Ridhu CMS 1.7.0 on Hostinger), what the cause was, and what 1.9.0 changes. The
findings come from the code, a production backup of 1 December (CMS 1.6.0, 93 stories) loaded into a local copy, and the
CI runs. Nothing here was measured on the production server itself; items marked **REQUIRES PRODUCTION VERIFICATION** can
only be confirmed there.

## Error log: "404" entries for pages that work

**Cause.** Up to 1.8.1 an entry was written when the CMS *decided* to send an error page, not from the status the visitor
finally got. The addresses in the report were checked against the backup:

| Address | Answer now (backup copy) | Meaning |
|---|---|---|
| `/tag/project-granite` | 200 | The tag has a published story now. When the entry was written it had none: a tag page with no published story is a 404. |
| `/feed/tag/uttar-pradesh-police.xml` | 200 | Same, for the tag feed. |
| `/tag/zakir-naik`, `/feed/tag/sakshi-mishra.xml`, `/category/rate` | 404 | Genuine: no such tag or category. |
| `/article/cyclone-akvan-landfall-odisha-deep-depression-1795195343` | 404 | Genuine: the story was deleted. |
| `/sitemap.xml`, `/news-sitemap.xml` | 200 | Logged as **403** (24 and 10 times). The CMS never answers 403 there: the host's firewall did. |
| `/config.js`, `/secrets.json` | 404 | Scanners. They stay 404 and are no longer logged. |

**Change.**
- The log is written once, when the request ends (`ErrorPages::recordFinal`, registered last in `includes/bootstrap.php`), from
  `http_response_code()`. A page that answered 2xx or 3xx is never an entry.
- A 2xx for an address with an open 404/410 entry marks the entry **resolved** (a file marker, so no database write on the
  hit path; the cron writes the queue). The row is kept: the history is not rewritten.
- *Error Pages → Error log* shows the current status, the kind of address (content, feed, sitemap, file, scanner, admin,
  script) and open/resolved, with filters. The summary counts open entries only. *Check selected again* asks the site what
  each address answers now; the cron rechecks up to 20 open entries an hour. The checks use the User-Agent
  `RidhuStatusCheck/1.0` and are never logged.
- Addresses keep Hindi (Unicode) letters; they were stripped before.
- Scanner requests for secrets and configuration files (`/secrets.json`, `/config.js`, `credentials.yml`, `id_rsa`,
  `web.config`, …) are a cheap 404 before the application starts, with no entry. They are never redirected.
- If a front server hands `.xml` / `.txt` / `.json` addresses to the `ErrorDocument` (404.php) without applying the rewrite
  rules, 404.php now answers sitemaps, feeds, `robots.txt`, `ads.txt` and the IndexNow key with their scripts
  (`App\FallbackRoute`, header `X-Ridhu-Route: fallback`).

The 403 answers for the sitemaps come from Hostinger's firewall or CDN. **REQUIRES PRODUCTION VERIFICATION**: open the
sitemap from outside and look for `X-Ridhu-Cache` or `X-Ridhu-Route` in the answer. Without either, the request did not
reach PHP. hPanel → Security (or the CDN settings) decides whether crawlers are blocked.

Migration `202612070001_error_log_status` adds four NULL columns (`kind`, `current_code`, `checked_at`, `resolved_at`) and one
index. Existing rows keep every value.

## Trusted proxy (103.181.101.122)

`103.181.101.122` is in APNIC's block 103.181.100.0–103.181.101.255, registered to "VASANT ENGINEERING STORES" (India). It is
not a CDN or a Hostinger range. A forwarded header carrying it on an administrator's request almost certainly comes from
the administrator's own network (an office or ISP proxy), not from a proxy in front of the site. **Do not add it.**
Trusting an address that is not in front of the site lets anyone connecting from it choose the client address the CMS sees.

The 1.8.1 warning that suggested adding a trusted proxy looked at the administrator's own request headers. That made it a
false positive. It now uses evidence: the number of distinct connecting addresses over 24 hours (stored as salted hashes in
the request statistics). The warning appears only when 200 or more requests came from 3 or fewer addresses.

*Hosting & Server → Trusted proxies* edits the list (`config/trusted-proxies.php`, mode 0640, written atomically), with
*Load Cloudflare ranges* (fetched from cloudflare.com) and *Clear*. The rules:
- Ranges wider than /8 (IPv4) or /16 (IPv6) are refused.
- `X-Forwarded-For` is read from the right, and only when the connecting address is in a listed range.
- `CF-Connecting-IP` is read only for ranges loaded as Cloudflare's.
- `app.trusted_proxies` in `config/config.php` still works and is added to the list.

## Cron: "Missed cron tick" and `SQLSTATE[HY000] [2002] No such file or directory`

With `db.host = localhost`, PHP connects through a Unix socket. The command-line PHP that cron runs can use another
`php.ini` than the web server and look for the socket in another place. It then fails with 2002 "No such file or
directory", the cron never starts, and the Reliability page reports missed ticks.

**Change.** In that case the command-line process tries the socket the web requests use (remembered in
`storage/cache/db-socket.json`), then TCP to 127.0.0.1 on the same port. Each failed command-line connection is written to
`storage/logs/cli-connect-failures.log` with the PHP binary and version, and *Reliability* lists them.

**REQUIRES PRODUCTION VERIFICATION.** Check the cron job in hPanel: type PHP, path from *Hosting & Server → Cron jobs*,
every minute. If 2002 continues, set `db.host` to `127.0.0.1` in `config/config.php`, or pick the PHP binary of the same
version as the website (`/opt/alt/php83/usr/bin/php`).

## "55 of 75" database connections

The figure is this database user's open sessions (`information_schema.PROCESSLIST`) against `max_user_connections`. The
1.8.1 fix made it compare like with like. *Reliability* now shows connectivity, the server version, working and idle
sessions (and how many have been idle for over a minute), client hosts, the account limit and the whole server separately.
Each figure says "Not available on this hosting environment." when the host denies it. The page also shows the last
connection failure in 24 hours and the final HTTP status of the requests.

Sessions idle for a long time are not this site's PHP requests, which close their connection when they end. They come from
something else using the same database user (another application, phpMyAdmin, a stuck process). **REQUIRES PRODUCTION
VERIFICATION**: compare "idle for over a minute" on the production Reliability page.

## The failed media job

Job 124 (`optimize`, media 100) failed with "The file is not in the library (or is in the Trash)". The image was trashed
before the job ran. Such jobs are now completed as skipped. Health counts failed jobs only for files that are still in the
library and lists the others separately.

## `POST /admin/updates-api.php` taking 6 seconds

A manual *Check now* asks GitHub for the release list (a conditional request with the stored ETag), then downloads the
newer release's `release.json` through GitHub's redirect to its file host. The 6 seconds were network time to GitHub. The
check closes the session first, so other admin pages are not blocked. 1.9.0 reuses the manifest read by the previous check
for the same release, PHP version and CMS version, so a repeated check is one request (usually a 304). The first check
after a new release still downloads it. The production site runs 1.7.0, so the saving applies only after the update.

## PHP errors (247)

Up to 1.8.0, errors raised by the database layer were counted as PHP errors; 1.8.1 fixed that. The remaining records are
grouped by cause on *Reliability → Recorded errors* with the CMS version that raised them. **REQUIRES PRODUCTION
VERIFICATION**: after updating, check which groups still appear with CMS 1.9.0 (older ones are history).

## API endpoints

All admin endpoints (`admin/*-api.php`) need a signed-in user with the right permission, check the method (405), and check
the CSRF token (`X-CSRF` header or `_csrf` field, 419) on state changes. Their JSON shapes are unchanged in 1.9.0: the admin
scripts and integrations rely on them. Most admin endpoints use `{ok, error}`; the media endpoints use `{ok, message}`; the
public API (`/api/v1/…`) uses `{ok, data, meta}` or `{ok, error: {code, message}}`.

Fixed in 1.9.0:
- Database errors inside the collaboration, navigation and media endpoints were returned to the browser as the error text
  (SQL and table names). They are now logged and answered with a generic message and 503.
- `collab-api.php?action=leave` accepted GET. It now requires POST, like every other change.
- A posted `_csrf[]` array caused a 500 (type error). It is now a failed check (419).

Known and not changed (they need a product decision):
- Likes and shares through the public API are limited per address (60 a minute), not per reader. A script can inflate them.
- A newsletter address that unsubscribed can be subscribed again by anyone who knows it.
- `cron.php` accepts the token in the query string (it then appears in access logs), and HEAD requests run it. Prefer the
  `X-Cron-Token` header with an external cron service.
- Restoring a backup asks for the CSRF token and the word RESTORE, not the administrator's password again.
- When a session ends, some admin scripts (navigation, collaboration, push) receive an HTML page instead of JSON and show a
  generic error. Reloading the page signs in again.
- Sending a forwarded-address header from an untrusted address keeps an address from being blocked for probing (a probe is
  still answered 404). Blocking such an address could block every visitor of an unlisted CDN.

## Branding & Credits

*Admin → Settings → Branding & Credits* has three fields: Developed By Text (default "Developed by"), Developer Name
("Jaydatt Khodave") and CMS Name ("Ridhu CMS", else `config('cms.name')`). The footer renders "Developed by Jaydatt Khodave
· Ridhu CMS". Each field is plain text: tags and `<` `>` are refused, the limit is 80 characters, and the output is escaped.
Saving a field replaces the cached pages. No template contains the names any more. The repository and package name
(`ridhu-cms`) are unchanged.

## Before updating, and rollback

1. *Admin → Backup & Restore → Create backup* (database and files), then download it. The updater makes its own backup as
   well.
2. Update from *System → Updates*, or extract the ZIP over the site (keep `config/`, `storage/`, `assets/uploads/`).
3. Rollback: restore that backup, or put back the 1.8.1 files. The migration only adds NULL columns and an index, which the
   older code ignores. To remove them (not needed):
   `ALTER TABLE error_log_entries DROP KEY idx_err_resolved, DROP COLUMN resolved_at, DROP COLUMN checked_at, DROP COLUMN current_code, DROP COLUMN kind;`
   Delete `config/trusted-proxies.php` to trust no proxy.

Nothing in this release deletes log history, resets the database or clears records on its own.
