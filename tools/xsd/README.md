Official sitemaps.org 0.9 schemas (https://www.sitemaps.org/schemas/sitemap/0.9/), used by
App\SeoValidator. One change: extension elements (image, video, news) are checked with
processContents="lax" instead of "strict", because their schemas are not bundled; the
validator checks those extensions itself.
