# Archives: /article/, /category/, /tag/

| URL | File | What it lists |
|---|---|---|
| `/article/` | `article-archive.php` | every published article (featured block, search, section, tag, author, period, featured/breaking, sort) |
| `/category/` | `category-archive.php` | every active category: published count (incl. sub-categories, same as the category page), latest article, order |
| `/tag/` | `tag-archive.php` | every tag used by a published article: popular cloud, trending (articles in the last 14 days), recently used, A–Z, search, sort |

Queries: `src/Archive.php` (prepared statements, id as the last sort key, no per-row queries).
SEO: `Seo::forArchive()` — CollectionPage + ItemList + BreadcrumbList, self-referencing canonical per page.

## URL rules (router.php and .htaccess)

- `/article`, `/category`, `/tag` → 301 to the directory with a trailing slash; the directories resolve before the detail routes.
- `/article/x/`, `/category/x/`, `/tag/x/` → 301 to the address without the slash (the canonical one).
- Duplicate slashes → 301 to the single-slash address.
- `?page=1` → 301 to the clean URL; `?page=0`, `?page=abc` or a page past the end → 404.
- Empty, default or invalid filter parameters → 301 to the same view without them (campaign parameters are left alone).
- Filtered and searched views are `noindex, follow`; numbered pages are indexable.
- A tag that no published article uses is a 404. Renamed categories and renamed/merged tags keep their old address as a 301 (`taxonomy_redirects`).

## Load More

`load_more()` + `assets/js/main.js`: fetches `?page=N&partial=1`, skips items whose `data-key` is already on the page,
shows placeholders while loading, the number left, and "Try again" on errors. The numbered pager stays in the HTML
(crawlable `<a href>` links) and is shown again when everything is loaded or JavaScript is off.

## Settings

Admin → Settings → Content: articles / categories / tags per page (defaults 12 / 12 / 24) and the category order
(`active`, `name`, `count`, `position`).

## Audit tool

`php tools/site-crawl.php http://127.0.0.1:8099` follows every internal link from the home page, the archives,
robots.txt and the sitemaps, checks every image, stylesheet and script, and reports non-200 pages, redirect chains,
loops and canonical mismatches.
