# SEO engine

Ridhu CMS generates all search and social metadata in one place: [`src/Seo.php`](../src/Seo.php). Page controllers describe what a page is. The engine decides how that is expressed, and the shared header prints it with `App\Seo::head($meta)`. Nothing is hand-written per template and nothing is invented: every value comes from the database, [`config/brand.php`](../config/brand.php) or *Admin → Site Settings*. When a value is unknown, the property is left out.

| File | Role |
|---|---|
| `src/Seo.php` | Page contexts (`forHome`, `forArticle`, `forCategory`, `forTag`, `forAuthor`, `forStatic`, `forSearch`, `forStories`, `forStory`, `forError`), meta tags, Open Graph, X cards and the JSON-LD graph |
| `src/SeoAudit.php` | Editorial checks shown in the article editor (warnings, not a score) |
| `src/Sitemap.php` | Every XML sitemap: index, sections, image, video, Google News (see [SITEMAPS.md](SITEMAPS.md)) |
| `src/Feed.php` | RSS 2.0, Atom and JSON Feed |
| `src/Articles.php` | Permanent slugs, editorial `modified_at`, 301 redirects, duplicate detection |
| `src/Media.php` | Upload validation, descriptive file names, duplicate uploads (SHA-1), image metadata |
| `src/RobotsTxt.php`, `robots.php` | `/robots.txt`: default or admin-edited, validated, versioned (development hosts disallow all) |
| `tools/seo-validate.php` | Crawls a running site and validates the actual output |

## Pages

| Page | Robots | Canonical | Schema (one `@graph`) |
|---|---|---|---|
| Home | index | `/` | NewsMediaOrganization, WebSite, WebPage |
| Article | index (or `noindex` if set in the editor; previews `noindex, nofollow`) | permanent article URL, or the editor's canonical for syndicated stories | + NewsArticle, Person/Organization (author), ImageObject, VideoObject (YouTube only), BreadcrumbList |
| Category page 1 | index when it clears the minimum-stories threshold (`seo_index_category_min`, default 3); `noindex, follow` when empty or below it | self, `?page=N` from page 2 | CollectionPage, ItemList, BreadcrumbList |
| Tag (every tag page, every page) | `noindex, follow` | self, `?page=N` | CollectionPage, ItemList, BreadcrumbList |
| Author page 1 | index; `noindex` without stories or when author indexing is off | self, `?page=N` | ProfilePage, Person (or Organization for desk accounts), ItemList |
| `/live/` and `/web-stories/` page 1 | index (when the section's indexing switch is on) | self, `?page=N` | CollectionPage, ItemList |
| `/article/`, `/category/`, `/tag/` listings | `noindex, follow` (every page) | self, `?page=N` | CollectionPage, ItemList, BreadcrumbList |
| Any page 2+ (`?page=N`) | `noindex, follow` | self (never page 1) | — |
| About / Contact / policy pages | index | self | AboutPage / ContactPage / WebPage, BreadcrumbList |
| Search | `noindex, follow` (crawlable on purpose so the tag is seen) | `/search` | SearchResultsPage |
| Web story | index (or `noindex` if set in the editor; previews `noindex, nofollow`) | self, or the editor's canonical | Article |
| 404 | `noindex, follow` | none | none |
| Admin, login | `noindex, nofollow` (meta + `X-Robots-Tag` header) | none | none |

Indexable pages use `index, follow, max-snippet:-1, max-image-preview:large, max-video-preview:-1`. The large image preview is needed for Discover-style previews.

**One resolver.** `Seo::resolveRobots()` is the only code that decides the printed robots value. `Seo::normalize()` — called by the shared header for every page — applies it last, whatever a page builder proposed, so no template hand-writes, overrides or duplicates the tag (exactly one `<meta name="robots">` is emitted). In order it keeps previews private and never undoes an explicit `noindex`, makes every `?page=2+` URL `noindex, follow`, sends the `/article/`, `/category/`, `/tag/` listings and every `/tag/{slug}` archive to `noindex, follow`, and keeps `/search` and the login/utility routes out — everything else keeps the builder's decision. The resolver reads only the in-memory request URI: no extra query, connection, filesystem or network work. `?page=1`, `?page=0`, negative and non-numeric values do not trigger the pagination rule on their own.

**Entity IDs** are stable: `{origin}/#organization`, `{origin}/#website`, `{author-url}#person` (or `#organization` for desk accounts), `{article-url}#article`, `#webpage`, `#breadcrumb`, `#primaryimage`. Entities reference each other with `{"@id": …}`. The graph is de-duplicated by `@id`, so the publisher, website and breadcrumb appear exactly once.

**Breadcrumbs** are a single array (`$meta['breadcrumbs']`). It renders both the visible trail (`breadcrumb_html()`) and the BreadcrumbList, so the two cannot disagree. Pages without a visible breadcrumb, such as the story player, emit no BreadcrumbList.

**Production domain.** `Seo::origin()` uses the configured base URL. If that points at a development host while a real domain is being served, the brand domain from `config/brand.php` is used instead. Canonical URLs never contain tracking parameters (`utm_*`, `fbclid`, `gclid`, …).

## Dates

- **`published_at`** is set once, at first publication, and is never moved by an edit. The editor keeps the stored value when the submitted time matches it to the minute (browsers may drop seconds). Clearing the field keeps it too.
- **`modified_at`** is the editorial update time. It changes only when the text (compared by a whitespace- and punctuation-insensitive fingerprint), headline, summary, featured image, caption, alt text, category, author, video or type changes.
  - Views, likes, shares, comment counts, SEO-only fields, flags and tags never change it.
  - It feeds `dateModified`, `article:modified_time`, `og:updated_time` and the sitemap `lastmod`.
  - The visible "Updated" time appears when it is more than 10 minutes after publication.
- **`updated_at`** is kept for internal use only. It is `ON UPDATE CURRENT_TIMESTAMP`, so every counter write moves it, which is why it must not be used as a modification date. The migration back-filled `modified_at` with the publication time, because the real last-edit time of older stories cannot be recovered.
- **Time zone and format.** Stored times are in the site time zone (`app.timezone`; the MySQL session zone is aligned in `Database::connect()`). They are output as ISO 8601 with offset, e.g. `2026-11-18T03:30:00+05:30`.

## URLs

- **New stories** get `/article/{words-from-headline}-{unix timestamp}`. The timestamp is fixed at creation and is never regenerated on edit, and the `UNIQUE` index on `articles.slug` plus a uniqueness loop prevent collisions.
- **The article ID** remains the identity. The timestamp only keeps URLs unique, and an existing `-{digits}` suffix is preserved when an editor renames the slug.
- **Existing stories** keep their current slugs, so URLs that are already indexed do not break.
- **Changing a published story's slug** stores the old slug in `article_redirects`, and the old URL answers with a single 301 to the current URL. Every redirect points at the article ID, so there are no chains, and a slug that becomes live again is removed from the redirect table, so there are no loops.
- **Duplicate checks:**
  - creating a story with the same headline or the same text as an existing one is refused until the editor ticks "This is a separate story";
  - the editor also warns about duplicate meta descriptions.

## Images

- **Validation.** Uploads are checked for size (2 MB), for being a real upload, and for real content (`getimagesize` and `finfo` must agree on JPEG/PNG/GIF/WebP).
- **Processing.** Images are re-encoded to WebP where GD supports it, with metadata stripped, and 480 px and 800 px variants are written for `srcset`.
- **File names** are `{descriptive-words}-{unix timestamp}.webp`, taken from the headline (featured image, the article editor) or the alt text or original name (media library). Camera prefixes such as `IMG_` are stripped.
- **Duplicate uploads** (identical bytes, SHA-1) reuse the existing file.
- **Alt text** for the lead image is the editor's alt text, then the caption when it says more than the headline, then the headline. Nothing is generated about what an image shows.
- **Captions** that only repeat the headline are not shown, and the image credit is shown as "Photo: …".
- **Markup.** The lead image has `width`/`height`, `fetchpriority="high"` and no lazy loading. Other images are lazy.
- **AVIF is not produced**, because the PHP builds tested here have no AVIF encoder.

## Sitemaps and feeds

Sitemaps, feeds and robots.txt have their own document: [SITEMAPS.md](SITEMAPS.md). In short: `/sitemap.xml` indexes `post-`, `page-`, `category-`, `author-`, `story-`, `image-`, `video-` and `news-sitemap.xml` (there is no tag sitemap any more — tag archives are noindex); only indexable, self-canonical, published URLs are listed, never a paginated, tag, search or utility URL; `lastmod` is the editorial `modified_at`.

## Editor

*Article editor → Search & social* has three tabs:

- **Search:** SEO title, meta description, focus phrase, and live Google desktop and mobile previews.
- **Social:** Facebook/WhatsApp and X title, description and image, with previews.
- **Indexing:** a noindex switch, a canonical URL for syndicated stories, and the permanent URL, first publication and last editorial update.

Alt text and image credit are in the Media panel. Leave fields blank to let the engine generate them. Auto-generated values are no longer stored, so they follow headline changes.

`SeoAudit` lists problems with the saved version as errors, warnings and suggestions: missing or long headline, short or missing description, thin text, H1 inside the text, missing or small image, missing alt text or credit, missing author or category, a future publication time, an invalid slug or canonical, noindex on a published story, the focus phrase not used, and possible duplicates. It does not produce a score or promise rankings.

## Validation

```bash
php tools/seo-validate.php http://127.0.0.1:8099 --host=example.com   # simulate the production host locally
php tools/seo-validate.php https://example.com --max=200              # the live site
```

The validator checks:

- **Sitemaps:** XML well-formedness, namespaces, absolute public URLs, no duplicates, ISO `lastmod`, size limits, news tags.
- **Robots:** `robots.txt` lists the sitemaps.
- **Head tags:** exactly one title, description, robots tag, `og:*` and `twitter:*`; at most one canonical; canonical https and free of tracking parameters; `og:url` equal to the canonical.
- **JSON-LD:** one block with `@context`, known types only, no duplicate entities, no dangling `@id`, ISO dates, `dateModified` not before `datePublished`.
- **Articles:** NewsArticle has its required properties, a headline of at most 110 characters, and dates equal to the article meta tags.
- **Breadcrumbs:** the visible trail equals the BreadcrumbList.
- **Robots per page:** noindex on search and 404 pages.
- **Duplicates:** the same title or description used on several pages.

CI runs it against a fresh install on every push. External tools still need to be run on the public site: the Rich Results Test, the Schema.org validator, Search Console URL Inspection and PageSpeed Insights.

## Additions (SEO round 3)

- **Per-article structured-data type** (editor → Search & social → Advanced): NewsArticle (default), OpinionNewsArticle,
  AnalysisNewsArticle, ReportageNewsArticle, Article, BlogPosting (`articles.schema_type`). Live blogs stay LiveBlogPosting.
- **copyrightHolder / copyrightYear** are added only for own reporting: no outside source and no canonical elsewhere.
- **Author authority**: expertise (→ `knowsAbout`), website, LinkedIn, Instagram, YouTube (→ `sameAs`), shown on the author page with `rel="me"`.
- **Redirect manager** (`src/Redirects.php`, Admin → SEO & Distribution → Redirects): used only when an address would be a 404;
  refuses loops, admin/API paths and working pages; collapses chains; counts hits; checks targets.
- **Structured Data** (Admin): JSON-LD of any page with the built-in checks and links to Google's Rich Results Test and the Schema.org validator.
- **SEO Audit** (Admin): overview, per-article findings (`SeoAudit`), duplicate titles/descriptions, crawl diagnostics
  (`SiteCrawler` + `PageAudit`, also run daily by cron and by `tools/site-crawl.php --audit`).
- **robots.txt crawler policies**: search, AI search, user fetchers and training crawlers listed separately; each can follow the
  `*` rules, be allowed or be blocked. Allow groups repeat the `*` Disallow lines.
- **Breaking news feed**: `/feed/breaking.xml`, `.atom`, `.json` (advertised in every page head).
- Table of contents includes H3 sub-sections; the article source is shown under the story.
- Tags and the source line are no longer generated automatically (headline words had produced tags such as `as`, `on`, `to`).
- `tools/seo-validate.php` now uses `App\PageAudit`, the same checks the admin uses.

## SEO Analyzer

Admin → SEO & Distribution → SEO Analyzer (`database/admin/seo-analyzer.php`, services in `src/Analyzer/`). It checks real HTML
in three modes:

- **Published URL.** Pages of this site are read through `base_url()`; admin and API paths are refused. Other sites must
  resolve only to public IP addresses (private, loopback, link-local, CGNAT, mapped IPv6 and unique-local ranges are refused).
  The connection is pinned to the checked IP, only ports 80/443 and http(s) are allowed, credentials in the URL are refused,
  redirects are followed by hand (5 at most, loops reported), with a 10 s timeout and a 3 MiB limit.
- **Article draft.** The unsaved editor form is rendered with the same engine as the published page (`Seo::forArticle`,
  `Seo::head`, `Html::clean`, `article_toc`). The editor sidebar re-runs it 1.5 s after typing stops.
- **Pasted HTML or Markdown** (2 MB at most). Markdown uses a small safe subset: text is escaped and only http(s),
  root-relative and `#` links are kept.

Checks are grouped and weighted: keyword 15, structure 15, GEO/AI readiness 15, technical 15, structured data 15, links 10,
images 10, accessibility 5. Each check is PASS, WARNING, FAIL or NOT APPLICABLE and says what was checked, what was found, why
it matters and how to fix it. A pass scores 1, a warning 0.5, a fail 0, multiplied by the check's weight; N/A checks and empty
categories are left out, and missing information never passes. There is no keyword-density target: repetition is only flagged
when it is far above natural writing. Schema.org validity is reported separately from Google rich-result eligibility, and the
structured-data category also runs `App\PageAudit`. AI-crawler access is evaluated from robots.txt per bot (search and
training crawlers separately). Scores describe the page; they do not predict rankings or AI citations.

**Fixes.** Four one-click fixes, each previewed and applied only after confirmation, by administrators or roles with the
`publish` permission: a meta description taken from the article's own text, width/height read from local image files, unique
heading ids, and the lead image's alt text when the media library already has one. Nothing invents alt text, facts, authors
or sources, and fixes do not change the article's modified time.

**Reports.** "Save report" stores the result the server computed for the session (not one sent by the browser) in
`seo_reports` with the analyzer version, no copy of the page. Reports can be listed, searched, compared with an earlier report
of the same target, re-run, and exported as JSON or PDF. The PDF uses the built-in Helvetica font, so non-Latin text
(e.g. Hindi) is transliterated or dropped.

**Access.** URL and paste modes and reports need the `seo` permission; draft mode is open to anyone who can edit articles
(reporters only for their own stories). Requests need the CSRF token and are limited per session to 20 URL/paste and 90 draft
analyses a minute (HTTP 429).

**Tests.** `php tools/analyzer-test.php` (needs the dev server; also run in CI).
