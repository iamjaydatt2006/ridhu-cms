# SEO engine

Ridhu CMS generates all search and social metadata in one place: [`src/Seo.php`](../src/Seo.php). Page controllers describe what a page is. The engine decides how that is expressed, and the shared header prints it with `App\Seo::head($meta)`. Nothing is hand-written per template and nothing is invented: every value comes from the database, [`config/brand.php`](../config/brand.php) or *Admin → Site Settings*. When a value is unknown, the property is left out.

| File | Role |
|---|---|
| `src/Seo.php` | Page contexts (`forHome`, `forArticle`, `forCategory`, `forTag`, `forAuthor`, `forStatic`, `forSearch`, `forStories`, `forStory`, `forError`), meta tags, Open Graph, X cards and the JSON-LD graph |
| `src/SeoAudit.php` | Editorial checks shown in the article editor (warnings, not a score) |
| `src/Sitemap.php` | Sitemap index, sitemap parts, Google News sitemap |
| `src/Articles.php` | Permanent slugs, editorial `modified_at`, 301 redirects, duplicate detection |
| `src/Media.php` | Upload validation, descriptive file names, duplicate uploads (SHA-1), image metadata |
| `robots.php` | `/robots.txt` (sitemap URLs follow the configured domain; development hosts disallow all) |
| `tools/seo-validate.php` | Crawls a running site and validates the actual output |

## Pages

| Page | Robots | Canonical | Schema (one `@graph`) |
|---|---|---|---|
| Home | index | `/` | NewsMediaOrganization, WebSite, WebPage |
| Article | index (or `noindex` if set in the editor; previews `noindex, nofollow`) | permanent article URL, or the editor's canonical for syndicated stories | + NewsArticle, Person/Organization (author), ImageObject, VideoObject (YouTube only), BreadcrumbList |
| Category | index; `noindex` when empty | self, `?page=N` from page 2 | CollectionPage, ItemList, BreadcrumbList |
| Tag | index only with ≥ `Seo::TAG_MIN_ARTICLES` (2) stories | self, `?page=N` | CollectionPage, ItemList, BreadcrumbList |
| Author | index; `noindex` without stories | self, `?page=N` | ProfilePage, Person (or Organization for desk accounts), ItemList |
| About / Contact / policy pages | index | self | AboutPage / ContactPage / WebPage, BreadcrumbList |
| Search | `noindex, follow` (crawlable on purpose so the tag is seen) | `/search` | SearchResultsPage |
| Web stories index / story | index | self | CollectionPage + ItemList / Article |
| 404 | `noindex, follow` | none | none |
| Admin, login | `noindex, nofollow` (meta + `X-Robots-Tag` header) | none | none |

Indexable pages use `index, follow, max-snippet:-1, max-image-preview:large, max-video-preview:-1`. The large image preview is needed for Discover-style previews.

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
- **File names** are `{descriptive-words}-{unix timestamp}.webp`, taken from the headline (featured image, CKEditor) or the alt text or original name (media library). Camera prefixes such as `IMG_` are stripped.
- **Duplicate uploads** (identical bytes, SHA-1) reuse the existing file.
- **Alt text** for the lead image is the editor's alt text, then the caption when it says more than the headline, then the headline. Nothing is generated about what an image shows.
- **Captions** that only repeat the headline are not shown, and the image credit is shown as "Photo: …".
- **Markup.** The lead image has `width`/`height`, `fetchpriority="high"` and no lazy loading. Other images are lazy.
- **AVIF is not produced**, because the PHP builds tested here have no AVIF encoder.

## Sitemaps

`/sitemap.xml` is an index of the parts below. Each part is cached for 5 minutes.

| Part | Contents |
|---|---|
| `/sitemap-pages.xml` | home, static pages, web-story index |
| `/sitemap-categories.xml` | categories with published stories |
| `/sitemap-articles-{n}.xml` | 5,000 per file, with image entries |
| `/sitemap-authors.xml` | authors with stories |
| `/sitemap-tags.xml` | tags with ≥ 2 stories |
| `/sitemap-stories.xml` | published web stories |

Empty parts are left out of the index.

- **Only indexable, self-canonical, published URLs** are listed. Stories set to noindex or given an external canonical are excluded.
- **`changefreq` and `priority`** are omitted, because Google ignores them.
- **`/news-sitemap.xml`** lists stories from the last 48 hours (max 1,000) in the site language. If nothing is that recent it lists the 5 newest, because Search Console reports an error for an empty news sitemap.

## Editor

*Article editor → Search & social* has three tabs:

- **Search:** SEO title, meta description, focus phrase, and live Google desktop and mobile previews.
- **Social:** Facebook/WhatsApp and X title, description and image, with previews.
- **Indexing:** a noindex switch, a canonical URL for syndicated stories, and the permanent URL, first publication and last editorial update.

Alt text and image credit are in the Media panel. Leave fields blank to let the engine generate them. Auto-generated values are no longer stored, so they follow headline changes.

`SeoAudit` lists problems with the saved version as errors, warnings and suggestions: missing or long headline, short or missing description, thin text, H1 inside the text, missing or small image, missing alt text or credit, missing author or category, a future publication time, an invalid slug or canonical, noindex on a published story, the focus phrase not used, and possible duplicates. It does not produce a score or promise rankings.

## Validation

```bash
php tools/seo-validate.php http://127.0.0.1:8099 --host=blueticknews.com   # simulate the production host locally
php tools/seo-validate.php https://blueticknews.com --max=200              # the live site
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
