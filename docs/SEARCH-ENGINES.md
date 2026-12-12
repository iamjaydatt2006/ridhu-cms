# Search-engine access (robots.txt, sitemaps, Googlebot, Bingbot)

The canonical address is `https://theridhutimes.com/` (no `www`). `.htaccess` answers 301 from `www.` and from `http://`.

## What the application does

- `robots.txt`, `sitemap.xml`, the sitemaps it lists and `news-sitemap.xml` are answered by PHP (`robots.php`, `sitemap.php`) or from
  a file (`SitemapFast`). Both set `X-Request-Id`, and the page cache adds `X-Ridhu-Cache`.
- Every sitemap answer (index, sections, news, the stylesheet, a missing sitemap; GET and HEAD) sends one
  `X-Robots-Tag: noindex, follow` (`SitemapFast::ROBOTS`): the file is not a search result, and the URLs it lists are followed.
- No rule in `.htaccess` or in `src/Security` refuses a crawler by User-Agent. The application answers 429 to an address that sends
  too many uncached requests, and never to a verified search-engine address (reverse DNS in the engine's domain that resolves back to
  the same address).
- A request for a sitemap that reached PHP is counted by *Reliability → Search-engine access*. An answer that did not reach PHP cannot be.

## The two 403 incidents

A 403 for `/sitemap.xml` and `/news-sitemap.xml` was reported by an external check. Applications on this code never answer 403 for
those addresses, so the answer came from a layer in front of PHP: Hostinger's firewall (ModSecurity, "bad bot" or rate rules), Cloudflare
(WAF, Bot Fight Mode, rate limiting), or both. To find which:

1. From outside the host: `php tools/crawler-access-check.php https://theridhutimes.com`. The `layer` column says `application` when the
   answer has `X-Request-Id`, `cloudflare` for a `cf-ray` header and no application header, `host/other` otherwise.
2. A `403` from `cloudflare` or `host/other` for `googlebot` or `bingbot` only is expected from a firewall that verifies crawlers by
   address: this test does not come from Google's or Microsoft's ranges. Check the layer's own log for the real crawler instead:
   Cloudflare → Security → Events (filter path `/sitemap`), hPanel → Security → firewall log.
3. A `403` for the plain `visitor` too means the rule is not about crawlers: look for rate limits or country rules on those paths.

## Settings that keep security and let crawlers in (to be made by the site owner, not in this repository)

- Cloudflare: a WAF custom rule that **skips** managed rules and rate limiting only for `(http.request.uri.path in {"/robots.txt" "/sitemap.xml" "/news-sitemap.xml"} or starts_with(http.request.uri.path, "/sitemap")) and cf.client.bot` (Verified Bots). Do not turn Bot Fight Mode off for the whole site.
- Cloudflare SSL mode **Full (strict)**; Flexible mode produces redirect loops and challenges on a site that redirects to HTTPS.
- Do not cache HTML at Cloudflare unless a cache rule bypasses `/admin/` and any request with a session cookie: the application sends `Cache-Control: no-store` for signed-in pages and keeps its own page cache.
- Hostinger: if hPanel's firewall log shows the sitemap paths, add an allow rule for those paths only.

## Checks after a change

`php tools/crawler-access-check.php https://theridhutimes.com` exits 0 when the visitor gets 200 for robots.txt, the sitemap index and each
sitemap it lists. Search Console → Sitemaps and Bing Webmaster Tools → Sitemaps show the fetch status from the engines themselves.
