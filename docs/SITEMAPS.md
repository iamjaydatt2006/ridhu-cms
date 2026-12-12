# Sitemaps, feeds and robots.txt

Everything here is generated from the live database. Nothing is a static file in the web root.
Managed in **Admin → SEO Management** (right: *SEO management*; robots.txt editing is admin-only).

| File | Role |
|---|---|
| `src/Sitemap.php` | One engine for every sitemap file: planning, splitting, streaming XML |
| `src/SeoConfig.php` | Central configuration: production URL, hostname, HTTPS, publisher, indexing policy, intervals |
| `src/SitemapStore.php` | Cache, change tracking ("dirty" sections and article ranges), locking, retry, atomic writes, manifest |
| `src/SeoLog.php` | audit trail (`seo_log` table, no screen) |
| `src/Feed.php` | RSS 2.0, Atom 1.0, JSON Feed 1.1 and `<link rel="alternate">` tags |
| `src/RobotsTxt.php` | robots.txt default, validation, history |
| `src/SeoValidator.php` | Checks every sitemap and feed (dashboard, CLI, cron, CI) |
| `sitemap.php`, `feed.php`, `robots.php` | HTTP endpoints (headers, 304, 404/500) |
| `sitemap-xsl.php`, `sitemap-view.php` | `/sitemap.xsl` stylesheet and the `/sitemap/` HTML view |
| `tools/cron.php`, `tools/sitemap-validate.php` | Scheduled jobs, CLI validation |

## Sitemap files

| URL | Contents |
|---|---|
| `/sitemap.xml` | Index of every non-empty file below, with `lastmod` |
| `/post-sitemap-{k}.xml` | Articles. File *k* holds article ids (*k*−1)×N+1 … *k*×N (N = *URLs per file*); `/post-sitemap.xml` redirects to the first file |
| `/page-sitemap.xml` | Home, static pages, the `/live/` index and the web story index (never the `/article/`, `/category/` or `/tag/` listings) |
| `/category-sitemap.xml` | Active categories that clear the thin threshold (`seo_index_category_min`), page 1 only |
| — | *No tag sitemap: every tag archive is `noindex, follow`, so listing one would contradict the page itself. An old `/tag-sitemap.xml` answers 404.* |
| `/author-sitemap.xml` | Active authors with published stories |
| `/story-sitemap.xml` | Web stories |
| `/image-sitemap.xml` | Lead image and images in the text of each article (numbered like the article files when it needs more than one) |
| `/video-sitemap.xml` | Video stories with a YouTube link (thumbnail, title, description, player URL) |
| `/news-sitemap.xml` | Google News: stories first published in the last 48 hours, max 1,000 |

A section without URLs has no file and is not in the index. Older addresses (`/sitemap-pages.xml`, `/sitemap-articles-1.xml`, `/sitemap-index.xml`…) answer with a 301 to the new ones.

### Rules

- **Eligible articles** (`Sitemap::ELIGIBLE`, also used by the feeds): `status = published`, publish time reached, not `noindex`, no canonical to another URL. Drafts, pending, approved, scheduled, rejected, archived, trashed and deleted stories never appear. Old slugs are only redirects and are never listed.
- **Never listed:** tag archives (there is no tag sitemap), the `/article/`, `/category/` and `/tag/` directory listings, paginated (`?page=2+`) URLs, search results, login and utility pages, and anything the page itself marks `noindex`. A sitemap URL always matches the robots value of the page it names.
- **URLs** come from `Seo::canonical()` on `Seo::origin()`: absolute, production domain, no tracking parameters. On a public domain a development address is never used.
- **`lastmod`** is `articles.modified_at`, which changes only with editorial edits (text, headline, image, category, author). Views, likes, comments and logins do not change it. Format ISO 8601 with the site offset, e.g. `2026-11-18T10:30:00+05:30`.
- **`changefreq` / `priority`** are not written; Google ignores them and the protocol makes them optional. The stylesheet shows them only if present.
- **Images:** `image:loc` for every image, plus `image:caption`, `image:title` and `image:license` only when the database holds them (the lead image caption, an inline `<figcaption>` or `title`, the media library's title/caption/source URL). Google stopped using those three tags in August 2022 and reads only `image:loc`; other engines may still use them. Data URIs, tracking pixels (≤2 px), non-http schemes and local files that no longer exist are skipped; at most 20 images per page.
- **Google News:** publication name (Admin → SEO → Google News, else the publisher name, else the site name), language (`site_lang`), the original publication time and the headline. When no story is newer than 48 hours, the newest story is listed so the file stays schema-valid; validation shows this as a warning.

### Splitting and scale

- *URLs per file* is 10,000 by default (500–50,000; the protocol allows 50,000 URLs and 50 MB). The image sitemap uses at most 2,000 per file. Writing stops with an error before a file passes 50 MB; the previous file keeps being served.
- Article-based files are **fixed id ranges**: a story always lives in the same file, so a URL can never appear twice and ordering is deterministic. Ranges without eligible stories get no file (numbers can skip, e.g. `post-sitemap-1.xml`, `post-sitemap-3.xml`). One grouped query (`GROUP BY FLOOR((id-1)/N)`) returns every file's URL count and `lastmod` for the index.
- Rows are read in batches of 1,000 with keyset pagination (`id > last`) and written with `XMLWriter` straight to disk, so memory use does not grow with the site.
- **Regenerate** deletes cached files that left the plan (e.g. `post-sitemap-9.xml` after many deletions); requests for them then return 404.

### Caching and freshness

- Generated files live in `storage/cache/seo/{host}/` (one folder per domain, so a staging host never shares files with production).
- **Incremental:** a story change (`SitemapStore::dirtyArticle()`: create, update, status, categories, delete, every workflow action, scheduled publishing) marks only that story's article / image / video file, plus Google News, feeds, the index and the small page/category/author files. Other article files stay cached. Categories, tags, authors, pages, web stories and media deletions mark their own sections; settings that appear in the output (site URL, name, language, logo, any `seo_*` option) mark everything.
- A request serves the cached file only when its generation started after its sections' last change and it is younger than the rebuild interval (Sitemap Manager, default 6 hours); otherwise it regenerates it. One generator runs at a time per file (`flock`), others wait and reuse the result.
- **Failures:** a failed generation is retried once (with a database reconnect). If it fails again, the previous file keeps being served, the error is stored in the manifest, shown on the SEO Overview and written to the activity log, and the next request or cron run tries again.
- Files are written to a temporary name and renamed into place, so a crawler never receives half-written XML.
- Responses send `Content-Type: application/xml; charset=UTF-8`, `ETag`, `Last-Modified` and answer `If-None-Match` / `If-Modified-Since` with 304. Unknown files get a plain-text 404, generation failures a 500 (logged).

## Central configuration

Admin → SEO → **Canonical URL settings** (`SeoConfig`): production URL (the `site_url` setting, also used by `base_url()`), preferred hostname (as entered / www / without www), HTTPS in canonicals, an optional 301 redirect of other hosts and http:// to that origin (never for `/admin/`, `/api/` or development hosts; it can only be switched on from the production address), publisher name and logo (structured data, feeds), default language. **Indexing controls**: the category thin threshold, author and web story indexing (a noindex page type is never put in a sitemap), which optional sitemaps are published. **Sitemap Manager**: URLs per file, rebuild interval. **Feeds**: items, full text, copyright, editor addresses. **Google News**: on/off, publication name. Every generator reads these through `SeoConfig` / `Seo::origin()`; no production URL is written in code.

## Activity log

`seo_log` (kept 90 days, written by cron and the admin; no screen lists it, read it with SQL): generation retries and failures, validation results, robots.txt changes (with the previous text), settings changes (before/after), manual regeneration and cache clearing, scheduled publishing, cron runs that did work, broken sitemap URLs.

## Stylesheet and HTML view

- Every sitemap starts with `<?xml-stylesheet type="text/xsl" href="/sitemap.xsl"?>`. `/sitemap.xsl` (XSLT 1.0, `application/xslt+xml`) shows the header (logo, site, type, generation time, file and URL counts) and a responsive table for indexes, URL sets and the image, video and news extensions. It only formats the XML.
- Two processing instructions carry presentation data that the protocol has no element for: `<?ridhu-generated …?>`, `<?ridhu-type …?>` and, inside each index entry, `<?ridhu-count …?>`. They are ignored by crawlers and by the XSD.
- **Chrome 158 (17 November 2026) removed XSLT**, and Firefox and Safari plan the same ([Chrome developer docs](https://developer.chrome.com/docs/web-platform/deprecating-xslt)). Those browsers show the raw XML; its header comment links to **`/sitemap/`**, an HTML view rendered on the server from the same cached files (`?file=post-sitemap.xml`, 500 rows per page, `noindex`). Search engines are not affected.

## Feeds

| URL | Format |
|---|---|
| `/feed.xml` (also `/feed`, `/rss.xml`, `/feed/rss.xml`) | RSS 2.0 |
| `/atom.xml` | Atom 1.0 |
| `/feed.json` | JSON Feed 1.1 |
| `/feed/category/{slug}.xml`, `/feed/author/{username}.xml`, `/feed/tag/{slug}.xml` | Section feeds; `.atom` and `.json` work too |

- One query (`Feed::items`) for every format, the newest *Stories per feed* (default 30) eligible stories.
- Item ids / guids are tag URIs from the article id and the brand domain, e.g. `tag:example.com,2026:article-7`: stable when a headline or URL changes, unique per story. (Earlier feeds used the URL as guid; readers see the items once as new after the switch.)
- Dates: `pubDate` / `published` / `date_published` are the original publication time; `updated` / `date_modified` the editorial time.
- Summary always; full sanitised text (`content:encoded`, Atom `content`, `content_html`) only when *Full story text* is on. Local lead images are RSS enclosures with their real size and type; all lead images are `media:content` / `image`.
- Optional channel data: copyright (`{{year}}`, `{{site_name}}`), managingEditor and webMaster (`email (Name)`; these become public).
- Autodiscovery: every page has one RSS, one Atom and one JSON Feed `<link rel="alternate">`; category, author and tag pages add their own RSS feed. The old `/feed/{category}` address redirects to `/feed/category/{category}.xml`.

## robots.txt

- Served by `robots.php` from the setting `robots_txt`, or the generated default when it is empty. Nothing is written to the web root.
- `{{origin}}` and `{{sitemap}}` are replaced with the production URLs when served, so the file follows the domain.
- The editor (CodeMirror 6 with line numbers and highlighting) validates while you type: unknown directives, rules before a User-agent, paths not starting with `/` or `*`, relative or foreign Sitemap URLs, duplicates, Allow/Disallow conflicts, `Disallow: /`, rules that block `/article/`, `/category/` and other paths the news site needs, and the 500 KiB limit. Errors block saving; warnings need a confirmation tick.
- Each save stores the previous version in `robots_history` (who, when, note; last 50 kept) and writes an `error_log` line. *Restore* and *Reset to default* are versioned too. Line endings follow the existing file.
- Development hosts always get `Disallow: /`; the admin preview shows the production version.

## Validation

`SeoValidator` (Admin → SEO → Validation, `php tools/sitemap-validate.php`, daily from cron, and in CI). Errors, warnings and passed checks are listed separately, each problem with a recommended fix. A check that cannot run is reported as an error, never as a pass.

- Sitemaps: well-formed XML, root element and namespace, the sitemaps.org XSD (`tools/xsd/`, with extension elements checked `lax`), absolute production URLs ≤ 2,048 characters, ISO 8601 `lastmod`, no future dates, duplicates within and across files, every planned file in the index and no extra references, 50,000 URL / 50 MB limits; image entries and URLs; video thumbnail/title/description/player; news name, ISO 639 language, publication date and title.
- RSS: `rss version="2.0"`, channel title/link/description, item title or description, link, unique guid, RFC 822 `pubDate`.
- Atom: namespace, feed id/title/updated, entry id/title/updated, unique ids, RFC 3339 dates.
- JSON Feed: valid JSON, version 1.1 URL, title and items, item id/content, URLs and dates.
- robots.txt: the editor's syntax checks, the sitemap index line, and an evaluation (longest match, Allow wins ties) that `/article/`, `/category/` and `/sitemap.xml` are not blocked.
- Canonical consistency: the 20 newest stories must appear with the same URL in the article sitemap and the RSS feed; from cron/CLI the pages' own `<link rel="canonical">` is compared too.
- Story metadata (warnings): no lead image, lead image without alt text, no summary, headline over 110 or under 20 characters.
- Broken URLs: cron `--check-links=N` (results in the activity log).

## Cron

```
* * * * * php /path/to/site/tools/cron.php >/dev/null 2>&1
```

Each run publishes due scheduled stories, rebuilds stale sitemap and feed files, and validates once a day. `--check-links=50` also requests 50 random sitemap URLs on the live site and logs any that do not answer 200.

## Search Console

There is no Search Console API connection. Submit `sitemap.xml` (and `news-sitemap.xml` for Google News) once in Search Console → Sitemaps; Google rereads them using `lastmod`. Admin → SEO → Search engine tools has copy buttons and direct links.

## Diagnostics and hosts that answer .xml themselves

*SEO → Sitemap Manager → Diagnostics* (`App\SitemapDiagnostics`) checks what a crawler gets:
- **The public address:** `<origin>/sitemap.xml` is requested over HTTP (cURL or PHP streams). The check reports the
  status, the redirects followed, the content type, and whether the CMS answered (the response has an
  `X-Ridhu-Sitemap: generated` header) or a static copy did. It also checks the XML and that the first listed file
  is reachable.
- **Every generated file, read in-process:** the number of pages, duplicates, invalid URLs, URLs on another host,
  http on an https site, missing lastmod, and the 50,000-URL / 50 MB limits. The image, video and news sitemaps
  repeat article URLs by design; they are validated but not counted as duplicates.
- **robots.txt:** it must have a `Sitemap: <origin>/sitemap.xml` line. On a development address it blocks
  everything on purpose, and the check says so.
- **The server:** the software, whether `.htaccess` has the sitemap rule, whether `mod_rewrite` is loaded where PHP
  can tell, and the nginx instructions when nginx is in front.

Each problem comes with what to do. When the server cannot request its own address, the diagnostics say so instead of
reporting success. The file checks still run.

**Front servers.** On many cPanel hosts, nginx (or LiteSpeed caching, or a CDN) answers `.xml` and `.txt` requests
itself. When no file exists, it shows its own 404 page, and Apache and `.htaccess` never see the request. The symptom:
every page works, but `/sitemap.xml` and `/robots.txt` show the host's 404. *Turn on static copies*
(`App\SitemapStatic`) writes these files into the website folder:
- `sitemap.xml` and every file it lists;
- `sitemap.xsl`;
- `robots.txt` (on the live domain only).

Cron refreshes them, and only files that changed are rewritten. Copies that are no longer needed are deleted, and a
file the CMS did not write (a hand-made robots.txt) is never replaced. Where Apache, nginx (INSTALL.md §6) or
`router.php` do route these addresses, the rewrite runs first, so the generated answer still wins. The copies are
listed in `.gitignore`. `/sitemap.php` itself redirects to `/sitemap.xml`, so the sitemap has only one address.
