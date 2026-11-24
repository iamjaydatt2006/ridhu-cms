<?php

declare(strict_types=1);

namespace App;

/**
 * Editorial SEO checks for an article (shown in the article editor). These are warnings and
 * recommendations based on Google's documented guidance — not a score and not a ranking promise.
 *
 * Each finding: ['level' => 'error'|'warn'|'info', 'field' => form field, 'msg' => text].
 */
final class SeoAudit
{
    /**
     * @param array $a article fields as saved/submitted (title, slug, content, meta_title, …)
     * @param ?array $dupIndex Articles::duplicateIndex() when many articles are checked (one query instead of one each)
     */
    public static function article(array $a, int $id = 0, ?array $dupIndex = null): array
    {
        $f   = [];
        $add = static function (string $level, string $field, string $msg) use (&$f): void {
            $f[] = ['level' => $level, 'field' => $field, 'msg' => $msg];
        };

        $title    = Seo::plain((string) ($a['title'] ?? ''));
        $seoTitle = Seo::plain((string) (($a['meta_title'] ?? '') ?: $title));
        $full     = Seo::title($seoTitle);
        $desc     = Seo::description((string) ($a['meta_desc'] ?? ''), (string) ($a['subtitle'] ?? ''), (string) ($a['content'] ?? ''));
        $text     = Seo::plain((string) ($a['content'] ?? ''));
        $status   = (string) ($a['status'] ?? 'draft');

        // ---- title / headline
        if ($title === '') {
            $add('error', 'title', 'Headline is missing.');
        } elseif (mb_strlen($title) > Seo::HEADLINE_MAX) {
            $add('warn', 'title', 'Headline is ' . mb_strlen($title) . ' characters; structured data uses the first ' . Seo::HEADLINE_MAX . '. Consider a shorter SEO title.');
        }
        if (mb_strlen($full) > Seo::TITLE_MAX + 15) {
            $add('info', 'meta_title', 'Search title is ' . mb_strlen($full) . ' characters with the site name; Google may shorten it (about ' . Seo::TITLE_MAX . ' fit).');
        }
        // ---- description
        if (trim((string) ($a['meta_desc'] ?? '')) === '') {
            $add('info', 'meta_desc', 'No meta description — the summary or the opening text is used.');
        } elseif (mb_strlen((string) $a['meta_desc']) < 70) {
            $add('warn', 'meta_desc', 'Meta description is short (' . mb_strlen((string) $a['meta_desc']) . ' characters). 120–160 describe a story better.');
        } elseif (mb_strlen((string) $a['meta_desc']) > Seo::DESC_MAX) {
            $add('info', 'meta_desc', 'Meta description is ' . mb_strlen((string) $a['meta_desc']) . ' characters; it is trimmed to about ' . Seo::DESC_MAX . '.');
        }
        if ($desc === '') {
            $add('error', 'meta_desc', 'No description can be generated (no summary or text).');
        }
        // ---- body
        $words = $text === '' ? 0 : count(preg_split('/\s+/u', $text) ?: []);
        if ($words === 0) {
            $add('error', 'content', 'Article text is empty.');
        } elseif ($words < 150) {
            $add('warn', 'content', 'Only ' . $words . ' words. Short items are fine for breaking news, but add detail as the story develops.');
        }
        if (preg_match('/<h1[\s>]/i', (string) ($a['content'] ?? ''))) {
            $add('warn', 'content', 'The text contains an H1 heading. The headline is already the page H1 — use H2/H3 inside the article.');
        }
        // ---- image
        $img = trim((string) ($a['featured_image'] ?? ''));
        if ($img === '') {
            $add('warn', 'featured_image', 'No featured image. News results, Discover and social previews need a large representative image.');
        } else {
            $dims = seo_img_dims(str_starts_with($img, 'http') || str_starts_with($img, '/') ? $img : '/' . $img);
            if ($dims !== null && $dims[0] < 1200) {
                $add('info', 'featured_image', 'Featured image is ' . $dims[0] . 'px wide. Google Discover recommends at least 1200px.');
            }
            if (trim((string) ($a['image_alt'] ?? '')) === '' && trim((string) (Media::forUrl((string) ($a['featured_image'] ?? ''))['alt'] ?? '')) === '') {   // the library's alt text counts
                $add('warn', 'image_alt', 'No alt text for the featured image — the caption or headline is used. Describe what the photo shows.');
            }
            if (trim((string) ($a['image_credit'] ?? '')) === '') {
                $add('info', 'image_credit', 'No image credit (photographer / agency).');
            }
        }
        // ---- people / taxonomy / dates
        if ((int) ($a['author_id'] ?? 0) <= 0) {
            $add('error', 'author_id', 'No author selected.');
        }
        if ((int) ($a['category_id'] ?? 0) <= 0) {
            $add('error', 'category_id', 'No category selected.');
        }
        if ($status === 'published' && trim((string) ($a['published_at'] ?? '')) === '') {
            $add('warn', 'published_at', 'Published without a publication time — it is set to the save time.');
        }
        if ($status === 'published' && ($t = strtotime((string) ($a['published_at'] ?? ''))) && $t > time() + 60) {
            $add('warn', 'published_at', 'Publication time is in the future: the story stays hidden until then. Use "Scheduled" to make that explicit.');
        }
        // ---- URL / canonical / robots
        $slug = (string) ($a['slug'] ?? '');
        if ($slug !== '' && !preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug)) {
            $add('error', 'slug', 'The URL slug may only contain lowercase letters, digits and single hyphens.');
        }
        $cu = trim((string) ($a['canonical_url'] ?? ''));
        if ($cu !== '') {
            if (!preg_match('#^https://[^\s"<>]+$#i', $cu) || Seo::isLocalHost((string) parse_url($cu, PHP_URL_HOST))) {
                $add('error', 'canonical_url', 'Canonical URL must be a full https:// address on a public domain.');
            } else {
                $add('info', 'canonical_url', 'A custom canonical points search engines to ' . parse_url($cu, PHP_URL_HOST) . '. Use it only for republished/syndicated stories; the story is then left out of the sitemaps.');
            }
        }
        if (($a['robots'] ?? '') === 'noindex' && $status === 'published') {
            $add('warn', 'robots', 'This story is set to "noindex": it will not appear in search results or the sitemaps.');
        }
        // ---- focus keyword (editorial aid only)
        $kw = mb_strtolower(trim((string) ($a['focus_keyword'] ?? '')));
        if ($kw !== '') {
            $opening = mb_strtolower(mb_substr($text, 0, 400));
            $missing = [];
            if (!str_contains(mb_strtolower($seoTitle), $kw)) { $missing[] = 'the title'; }
            if (!str_contains(mb_strtolower($desc), $kw))     { $missing[] = 'the description'; }
            if (!str_contains($opening, $kw))                 { $missing[] = 'the opening paragraph'; }
            if ($missing !== []) {
                $add('info', 'focus_keyword', 'Focus phrase “' . $kw . '” does not appear in ' . implode(', ', $missing) . '. Use it only where it reads naturally.');
            }
        }
        // ---- duplicates
        foreach (Articles::duplicates($title, (string) ($a['content'] ?? ''), $id, trim((string) ($a['meta_desc'] ?? '')), $dupIndex) as $d) {
            $add($d['reason'] === 'same meta description' ? 'warn' : 'warn', 'title',
                'Possible duplicate of #' . $d['id'] . ' “' . Seo::trim($d['title'], 70) . '” (' . $d['status'] . '): ' . $d['reason'] . '.');
        }
        return $f;
    }
}
