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

## Numbered pagination only

Listings (homepage sections do not paginate), category/tag/author/search archives and the article archive navigate
with server-side numbered pages (`?page=N`). There is no Load More, infinite scroll or fragment loading: a leftover
`?partial=1` request redirects (301) to the equivalent numbered page. The same rule covers the live-blog timeline
(`?page=N`) and top-level comments (`?cpage=N`).

## Settings

Admin → Settings → Content: articles / categories / tags per page (defaults 12 / 12 / 24) and the category order
(`active`, `name`, `count`, `position`).

## Audit tool

`php tools/site-crawl.php http://127.0.0.1:8099` follows every internal link from the home page, the archives,
robots.txt and the sitemaps, checks every image, stylesheet and script, and reports non-200 pages, redirect chains,
loops and canonical mismatches.
