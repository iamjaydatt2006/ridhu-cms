<?php

declare(strict_types=1);

namespace App;

/**
 * XML sitemaps (sitemaps.org 0.9 + Google image extension) and the Google News sitemap.
 *
 *  /sitemap.xml                     sitemap index (lists the parts below with their lastmod)
 *  /sitemap-pages.xml               home, static pages, web-story index
 *  /sitemap-categories.xml          categories that have published stories
 *  /sitemap-articles-{n}.xml        published, indexable, self-canonical articles (5,000 per file)
 *  /sitemap-authors.xml             authors with published stories
 *  /sitemap-tags.xml                tags with at least Seo::TAG_MIN_ARTICLES stories (same rule as the tag page robots)
 *  /sitemap-stories.xml             published web stories
 *  /news-sitemap.xml                Google News: articles from the last 48 hours (max 1,000)
 *
 * Only canonical, indexable, public URLs are listed; <lastmod> is the EDITORIAL modification time
 * (articles.modified_at), never a view/like counter update. changefreq/priority are omitted (Google ignores them).
 */
final class Sitemap
{
    public const PER_FILE = 5000;

    /** SQL condition for articles that may appear in sitemaps. */
    private const ELIGIBLE = "a.status = 'published' AND a.published_at <= NOW() AND (a.robots IS NULL OR a.robots <> 'noindex')
                              AND (a.canonical_url IS NULL OR a.canonical_url = '')";

    public static function articleCount(): int
    {
        return (int) Database::scalar('SELECT COUNT(*) FROM articles a WHERE ' . self::ELIGIBLE);
    }

    /** @return list<array{loc:string,lastmod:?string}> parts of the index */
    public static function index(): array
    {
        $o = Seo::origin();
        $parts = [];
        $parts[] = ['loc' => $o . '/sitemap-pages.xml', 'lastmod' => self::maxDate('SELECT MAX(updated_at) FROM pages')];
        $parts[] = ['loc' => $o . '/sitemap-categories.xml', 'lastmod' => self::maxDate('SELECT MAX(a.modified_at) FROM articles a WHERE ' . self::ELIGIBLE)];
        $files = max(1, (int) ceil(self::articleCount() / self::PER_FILE));
        for ($n = 1; $n <= $files; $n++) {
            $last = Database::scalar(
                'SELECT MAX(modified_at) FROM (SELECT a.modified_at FROM articles a WHERE ' . self::ELIGIBLE .
                ' ORDER BY a.published_at DESC, a.id DESC LIMIT ' . self::PER_FILE . ' OFFSET ' . (($n - 1) * self::PER_FILE) . ') x'
            );
            $parts[] = ['loc' => $o . '/sitemap-articles-' . $n . '.xml', 'lastmod' => Seo::iso($last ? (string) $last : null)];
        }
        foreach (['authors', 'tags', 'stories'] as $name) {            // empty parts are left out of the index
            $urls = self::part($name);
            if ($urls !== []) {
                $dates = array_filter(array_column($urls, 'lastmod'));
                $parts[] = ['loc' => $o . '/sitemap-' . $name . '.xml', 'lastmod' => $dates !== [] ? max($dates) : null];
            }
        }
        return $parts;
    }

    /** @return list<array{loc:string,lastmod:?string,images?:list<array{loc:string,title?:string,caption?:string}>}> */
    public static function part(string $name, int $n = 1): array
    {
        return match ($name) {
            'pages'      => self::pages(),
            'categories' => self::categories(),
            'articles'   => self::articles(max(1, $n)),
            'authors'    => self::authors(),
            'tags'       => self::tags(),
            'stories'    => self::stories(),
            default      => [],
        };
    }

    private static function pages(): array
    {
        $o   = Seo::origin();
        $out = [['loc' => $o . '/', 'lastmod' => self::maxDate('SELECT MAX(a.modified_at) FROM articles a WHERE ' . self::ELIGIBLE)]];
        $pages = [];
        foreach (Database::select('SELECT slug, updated_at FROM pages') as $p) {
            $pages[(string) $p['slug']] = (string) $p['updated_at'];
        }
        foreach (['about-us', 'contact-us', 'advertise', 'privacy-policy', 'terms-of-use', 'cookie-policy', 'disclaimer'] as $slug) {
            if (is_file(APP_ROOT . '/' . $slug . '.php')) {
                $out[] = ['loc' => $o . '/' . $slug . '.php', 'lastmod' => Seo::iso($pages[$slug] ?? null)];
            }
        }
        if (Database::scalar("SELECT 1 FROM web_stories WHERE status = 'published' LIMIT 1")) {
            $out[] = ['loc' => Seo::canonical('web-story'), 'lastmod' => null];
        }
        return $out;
    }

    private static function categories(): array
    {
        $rows = Database::select(
            'SELECT c.slug, MAX(a.modified_at) AS lastmod FROM categories c
               JOIN articles a ON (a.category_id = c.id OR a.id IN (SELECT article_id FROM article_category WHERE category_id = c.id))
              WHERE c.is_active = 1 AND ' . self::ELIGIBLE . ' GROUP BY c.id, c.slug ORDER BY c.position'
        );
        return array_map(static fn (array $r): array => ['loc' => Seo::canonical(category_url((string) $r['slug'])), 'lastmod' => Seo::iso((string) $r['lastmod'])], $rows);
    }

    private static function articles(int $n): array
    {
        $rows = Database::select(
            'SELECT a.slug, a.title, a.featured_image, a.image_caption, a.modified_at, a.published_at FROM articles a WHERE ' . self::ELIGIBLE .
            ' ORDER BY a.published_at DESC, a.id DESC LIMIT ' . self::PER_FILE . ' OFFSET ' . (($n - 1) * self::PER_FILE)
        );
        $out = [];
        foreach ($rows as $r) {
            $u = ['loc' => Seo::canonical(article_url((string) $r['slug'])), 'lastmod' => Seo::iso((string) ($r['modified_at'] ?: $r['published_at']))];
            $img = trim((string) ($r['featured_image'] ?? ''));
            if ($img !== '' && !str_starts_with($img, 'data:')) {
                $u['images'] = [['loc' => Seo::abs($img)]];
            }
            $out[] = $u;
        }
        return $out;
    }

    private static function authors(): array
    {
        $rows = Database::select(
            "SELECT u.username, MAX(a.modified_at) AS lastmod FROM users u JOIN articles a ON a.author_id = u.id
              WHERE u.status = 'active' AND u.username <> '' AND " . self::ELIGIBLE . ' GROUP BY u.id, u.username'
        );
        return array_map(static fn (array $r): array => ['loc' => Seo::canonical(author_url((string) $r['username'])), 'lastmod' => Seo::iso((string) $r['lastmod'])], $rows);
    }

    private static function tags(): array
    {
        $rows = Database::select(
            'SELECT t.slug, MAX(a.modified_at) AS lastmod FROM tags t
               JOIN article_tag at ON at.tag_id = t.id JOIN articles a ON a.id = at.article_id
              WHERE ' . self::ELIGIBLE . ' GROUP BY t.id, t.slug HAVING COUNT(*) >= ' . Seo::TAG_MIN_ARTICLES . ' ORDER BY lastmod DESC LIMIT ' . self::PER_FILE
        );
        return array_map(static fn (array $r): array => ['loc' => Seo::canonical('tag/' . rawurlencode((string) $r['slug'])), 'lastmod' => Seo::iso((string) $r['lastmod'])], $rows);
    }

    private static function stories(): array
    {
        $rows = Database::select(
            "SELECT slug, cover_image, title, COALESCE(updated_at, published_at) AS lastmod FROM web_stories
              WHERE status = 'published' ORDER BY published_at DESC LIMIT " . self::PER_FILE
        );
        return array_map(static function (array $r): array {
            $u = ['loc' => Seo::canonical('web-story/' . rawurlencode((string) $r['slug'])), 'lastmod' => Seo::iso((string) $r['lastmod'])];
            if (!empty($r['cover_image'])) {
                $u['images'] = [['loc' => Seo::abs((string) $r['cover_image'])]];
            }
            return $u;
        }, $rows);
    }

    /**
     * Google News sitemap rows: stories published in the last 48 hours, newest first, max 1,000.
     * If nothing is that recent, the 5 newest stories are listed so the file is never an empty <urlset>
     * (Search Console reports an error for that); Google News ignores entries older than two days.
     */
    public static function news(): array
    {
        $sql = 'SELECT a.slug, a.title, a.published_at FROM articles a WHERE ' . self::ELIGIBLE;
        $rows = Database::select($sql . ' AND a.published_at >= NOW() - INTERVAL 2 DAY ORDER BY a.published_at DESC LIMIT 1000');
        if ($rows === []) {
            $rows = Database::select($sql . ' ORDER BY a.published_at DESC LIMIT 5');
        }
        return $rows;
    }

    private static function maxDate(string $sql): ?string
    {
        $v = Database::scalar($sql);
        return Seo::iso($v ? (string) $v : null);
    }

    /* ------------------------------------------------------------------ output */

    public static function x(string $s): string
    {
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    public static function renderIndex(): string
    {
        $o = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        foreach (self::index() as $p) {
            $o .= "  <sitemap>\n    <loc>" . self::x($p['loc']) . "</loc>\n" . ($p['lastmod'] ? '    <lastmod>' . $p['lastmod'] . "</lastmod>\n" : '') . "  </sitemap>\n";
        }
        return $o . "</sitemapindex>\n";
    }

    public static function renderUrls(array $urls): string
    {
        $o = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
           . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">' . "\n";
        $seen = [];
        foreach ($urls as $u) {
            if (isset($seen[$u['loc']])) {
                continue;                                   // no duplicate URLs
            }
            $seen[$u['loc']] = true;
            $o .= "  <url>\n    <loc>" . self::x($u['loc']) . "</loc>\n";
            if (!empty($u['lastmod'])) {
                $o .= '    <lastmod>' . $u['lastmod'] . "</lastmod>\n";
            }
            foreach ($u['images'] ?? [] as $img) {
                if (!empty($img['loc'])) {
                    $o .= '    <image:image><image:loc>' . self::x($img['loc']) . "</image:loc></image:image>\n";
                }
            }
            $o .= "  </url>\n";
        }
        return $o . "</urlset>\n";
    }

    public static function renderNews(): string
    {
        $site = self::x(Seo::siteName());
        $lang = Seo::lang();
        $o = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
           . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:news="http://www.google.com/schemas/sitemap-news/0.9">' . "\n";
        foreach (self::news() as $a) {
            $o .= "  <url>\n    <loc>" . self::x(Seo::canonical(article_url((string) $a['slug']))) . "</loc>\n"
                . "    <news:news>\n      <news:publication><news:name>" . $site . '</news:name><news:language>' . $lang . "</news:language></news:publication>\n"
                . '      <news:publication_date>' . Seo::iso((string) $a['published_at']) . "</news:publication_date>\n"
                . '      <news:title>' . self::x(Seo::plain((string) $a['title'])) . "</news:title>\n    </news:news>\n  </url>\n";
        }
        return $o . "</urlset>\n";
    }
}
