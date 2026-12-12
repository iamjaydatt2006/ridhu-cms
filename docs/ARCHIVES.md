# Archives: /article/, /category/, /tag/

| URL | File | What it lists |
|---|---|---|
| `/article/` | `article-archive.php` | every published article (search, section, tag, author, period, featured/breaking, sort) |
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

## Pagination

Every public list (`/article/`, categories, tags, authors, search, live blogs, web stories, the category, tag and author
directories) pages through `App\Pagination` (`src/Pagination.php`), the only place that computes the page count, the
offset and the shown range:

- `Pagination::request($total, $perPage, $url)` reads `?page=`, answers `?page=1` with a 301 to the clean address and a
  page that is malformed or past the end with a 404 (never a copy of another page), and returns the page, the number of
  pages and the offset for the list's query.
- `$pg->nav($noun, $label)` is the one pagination block: "Showing 13–24 of 678 articles · page 2 of 57" and the
  numbered links (`pager()`): plain `<a href>` anchors with `rel="prev"`/`rel="next"`, usable without JavaScript, crawlable.
- The list queries order by the publication time with the row id as the last key, so consecutive pages never share or
  skip a story while the list is unchanged. The count and the list use the same conditions.
- Every listed item carries `data-key` (`a<id>` for an article), so the shown ids can be compared, also on the live site.

There is no Load More or infinite scrolling on public lists: appending the next page in the browser repeated stories
whenever one was published between two loads, and the numbered pager then repeated what was already shown.
`tools/pagination-test.php` walks every page of every list against a fixture and checks that each eligible story is
listed exactly once, in order (CI runs it on every database of the matrix).

**Cache.** Pages are stored per address (path and page number; filtered views are not stored). A list without its own
scope depends on `content`; category, tag and author pages depend on their own scope. A story change drops all pages of
the lists it is on at once, so two pages of one list never come from different moments.

## Settings

Admin → Settings → Content: articles / categories / tags per page (defaults 12 / 12 / 24) and the category order
(`active`, `name`, `count`, `position`).

## Audit tool

`php tools/site-crawl.php http://127.0.0.1:8099` follows every internal link from the home page, the archives,
robots.txt and the sitemaps, checks every image, stylesheet and script, and reports non-200 pages, redirect chains,
loops and canonical mismatches.
