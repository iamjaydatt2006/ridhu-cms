<?php

declare(strict_types=1);

namespace App;

/**
 * XML sitemaps: one engine for every sitemap file (sitemaps.org 0.9 with the Google image,
 * video and news extensions).
 *
 *   /sitemap.xml                       index of every non-empty file below
 *   /post-sitemap.xml                  articles (post-sitemap-1.xml, -2.xml… when split)
 *   /page-sitemap.xml                  home, static pages, web story index
 *   /category-sitemap.xml              active categories with published stories
 *   /tag-sitemap.xml                   tags with at least SeoConfig::tagMin() stories
 *   /author-sitemap.xml                authors with published stories
 *   /story-sitemap.xml                 web stories
 *   /image-sitemap.xml                 article images (lead image + images in the text)
 *   /video-sitemap.xml                 video stories with a YouTube video
 *   /news-sitemap.xml                  Google News: stories from the last 48 hours, max 1,000
 *
 * Rules shared by every file:
 *  - only public, indexable, self-canonical URLs (ELIGIBLE), always on the production origin
 *    (Seo::origin() never returns a development host on a public domain);
 *  - <lastmod> is the editorial modification time (articles.modified_at), never a view or like
 *    counter; ISO 8601 with the site's offset;
 *  - changefreq and priority are omitted: Google ignores them, and the protocol makes them optional;
 *  - files are split at the configured size (default 10,000 URLs; protocol limit 50,000 URLs and
 *    50 MB), streamed with XMLWriter in batches, and cached by App\SitemapStore.
 */
final class Sitemap
{
    /** Protocol limits (sitemaps.org). */
    public const MAX_URLS  = 50000;
    public const MAX_BYTES = 52428800;

    /** Images per page in the image sitemap (Google accepts up to 1,000; more is rarely useful). */
    public const IMAGES_PER_PAGE = 20;

    /** Google News: recent window and file limit. */
    public const NEWS_HOURS = 48;
    public const NEWS_MAX   = 1000;

    private const BATCH = 1000;

    /** SQL condition for articles that may appear in sitemaps and feeds. */
    public const ELIGIBLE = "a.status = 'published' AND a.published_at <= NOW() AND (a.robots IS NULL OR a.robots <> 'noindex')
                             AND (a.canonical_url IS NULL OR a.canonical_url = '') AND a.slug <> ''";

    private const NS = [
        'sm'    => 'http://www.sitemaps.org/schemas/sitemap/0.9',
        'image' => 'http://www.google.com/schemas/sitemap-image/1.1',
        'video' => 'http://www.google.com/schemas/sitemap-video/1.1',
        'news'  => 'http://www.google.com/schemas/sitemap-news/0.9',
    ];

    /** section => [label, file base, dependent sections, description] */
    public const SECTIONS = [
        'post'     => ['Articles', 'post-sitemap', ['post'], 'Published articles'],
        'page'     => ['Pages', 'page-sitemap', ['page', 'post'], 'Home page and static pages'],
        'category' => ['Categories', 'category-sitemap', ['category', 'post'], 'Category pages'],
        'tag'      => ['Tags', 'tag-sitemap', ['tag', 'post'], 'Tag pages with enough stories to be indexed'],
        'author'   => ['Authors', 'author-sitemap', ['author', 'post'], 'Author profile pages'],
        'story'    => ['Web stories', 'story-sitemap', ['story'], 'Web stories'],
        'image'    => ['Images', 'image-sitemap', ['image', 'post'], 'Images in published articles'],
        'video'    => ['Videos', 'video-sitemap', ['video', 'post'], 'Video stories'],
        'news'     => ['Google News', 'news-sitemap', ['news', 'post'], 'Stories from the last 48 hours'],
    ];

    /* ================================================================== settings */

    public static function perFile(string $section = 'post'): int
    {
        $n = (int) SeoConfig::get('seo_sitemap_per_file');
        $n = max(500, min(self::MAX_URLS, $n ?: 10000));
        return $section === 'image' ? min($n, 2000) : $n;   // image entries are larger: keep files well under 50 MB
    }

    public static function enabled(string $section): bool
    {
        if (($section === 'author' && !SeoConfig::indexAuthors()) || ($section === 'story' && !SeoConfig::indexStories())) {
            return false;                                     // noindex pages never go into a sitemap
        }
        return match ($section) {
            'tag', 'author', 'story', 'image', 'video' => setting('seo_sm_' . $section, '1') !== '0',
            'news'  => setting('seo_sm_news', '1') !== '0',
            default => isset(self::SECTIONS[$section]),
        };
    }

    /* ================================================================== counting & planning */

    public static function count(string $section): int
    {
        $e = self::ELIGIBLE;
        return match ($section) {
            'post'     => (int) Database::scalar("SELECT COUNT(*) FROM articles a WHERE $e"),
            'page'     => count(self::pageRows()),
            'category' => (int) Database::scalar("SELECT COUNT(*) FROM categories c WHERE c.is_active = 1 AND EXISTS (
                              SELECT 1 FROM articles a WHERE $e AND (a.category_id = c.id OR a.id IN (SELECT article_id FROM article_category WHERE category_id = c.id)))"),
            'tag'      => (int) Database::scalar("SELECT COUNT(*) FROM (SELECT t.id FROM tags t JOIN article_tag x ON x.tag_id = t.id JOIN articles a ON a.id = x.article_id
                              WHERE $e AND t.slug <> '' GROUP BY t.id HAVING COUNT(*) >= " . SeoConfig::tagMin() . ') q'),
            'author'   => (int) Database::scalar('SELECT COUNT(*) FROM users u WHERE ' . Authors::eligibleSql() . " AND EXISTS (SELECT 1 FROM articles a WHERE $e AND (a.author_id = u.id OR EXISTS (SELECT 1 FROM article_authors aa WHERE aa.article_id = a.id AND aa.user_id = u.id AND aa.role IN (" . Collab\Credits::rolesIn() . '))))'),
            'story'    => (int) Database::scalar("SELECT COUNT(*) FROM web_stories WHERE status = 'published' AND (published_at IS NULL OR published_at <= NOW()) AND slug <> ''"),
            'image'    => (int) Database::scalar("SELECT COUNT(*) FROM articles a WHERE $e AND ((a.featured_image IS NOT NULL AND a.featured_image <> '') OR a.content LIKE '%<img%')"),
            'video'    => (int) Database::scalar("SELECT COUNT(*) FROM articles a WHERE $e AND a.type = 'video' AND a.video_url REGEXP 'youtu(\\\\.be|be\\\\.com)'"),
            'news'     => count(self::newsRows()),
            default    => 0,
        };
    }

    /** Article-based sections are cut into fixed article-id ranges, so a change touches one file. */
    public const RANGED = ['post', 'image', 'video'];

    /** Which numbered file of a ranged section holds an article id. */
    public static function chunkOf(string $section, int $id): int
    {
        return intdiv(max(1, $id) - 1, self::perFile($section)) + 1;
    }

    /**
     * Every sitemap file that currently exists, in index order, with URL count and lastmod.
     *
     * Ranged sections: file k holds article ids ((k-1)*per, k*per]. Membership is fixed by id,
     * so publishing, editing or removing one story changes exactly one file (plus the news,
     * index and small sections), and a URL can never be in two files. One grouped query
     * returns every file's count and lastmod. Ranges without eligible stories get no file.
     *
     * @return list<array{name:string,section:string,n:int,files:int,count:int,lastmod:?string}>
     */
    public static function plan(): array
    {
        static $plan = null;
        if ($plan !== null) {
            return $plan;
        }
        $plan = [];
        foreach (array_keys(self::SECTIONS) as $s) {
            if (!self::enabled($s)) {
                continue;
            }
            if (in_array($s, self::RANGED, true)) {
                $per  = self::perFile($s);
                $rows = Database::select(
                    'SELECT FLOOR((a.id - 1) / ' . $per . ') + 1 AS k, COUNT(*) AS c, MAX(COALESCE(a.modified_at, a.published_at)) AS lm
                       FROM articles a WHERE ' . self::ELIGIBLE . self::sectionWhere($s) . ' GROUP BY k ORDER BY k'
                );
                $numbered = $s === 'post' || count($rows) > 1 || (int) ($rows[0]['k'] ?? 1) !== 1;
                foreach ($rows as $r) {
                    $k = (int) $r['k'];
                    $plan[] = ['name' => self::SECTIONS[$s][1] . ($numbered ? '-' . $k : '') . '.xml', 'section' => $s, 'n' => $k,
                        'files' => count($rows), 'count' => (int) $r['c'], 'lastmod' => Seo::iso($r['lm'] ? (string) $r['lm'] : null)];
                }
                continue;
            }
            $c = self::count($s);
            if ($c === 0) {
                continue;                                    // no file for an empty section
            }
            $per   = $s === 'news' ? self::NEWS_MAX : self::perFile($s);
            $files = max(1, (int) ceil($c / $per));
            for ($n = 1; $n <= $files; $n++) {
                $plan[] = ['name' => self::SECTIONS[$s][1] . ($files > 1 ? '-' . $n : '') . '.xml', 'section' => $s, 'n' => $n, 'files' => $files,
                    'count' => min($per, $c - ($n - 1) * $per), 'lastmod' => null];
            }
        }
        return $plan;
    }

    /** Dirty-flag keys a file depends on: its section, and its own range for ranged sections. */
    public static function deps(array $f): array
    {
        $d = self::SECTIONS[$f['section']][2];
        if (in_array($f['section'], self::RANGED, true)) {
            $d[] = $f['section'] . '#' . $f['n'];
            $d = array_values(array_diff($d, ['post']));      // a ranged file follows its own range, not every article change
            $d[] = $f['section'];                             // …but a section-wide change (settings, regenerate) still applies
        }
        return array_values(array_unique($d));
    }

    /** Plan entry for a requested file name, or null. */
    public static function find(string $name): ?array
    {
        foreach (self::plan() as $f) {
            if ($f['name'] === $name) {
                return $f;
            }
        }
        return null;
    }

    public static function totalUrls(): int
    {
        return array_sum(array_column(array_filter(self::plan(), static fn (array $f): bool => $f['section'] !== 'image' && $f['section'] !== 'video' && $f['section'] !== 'news'), 'count'));
    }

    /* ================================================================== serving */

    /**
     * Path to the up-to-date cached file for a sitemap name ('sitemap.xml' = the index).
     * Returns null when no such file exists in the current plan.
     */
    public static function file(string $name, bool $force = false): ?string
    {
        if ($name === 'sitemap.xml') {
            return SitemapStore::get('sitemap.xml', ['index'], static fn (string $tmp): int => self::writeIndex($tmp), $force);
        }
        $f = self::find($name);
        if ($f === null) {
            return null;
        }
        return SitemapStore::get($name, self::deps($f), static fn (string $tmp): int => self::write($f['section'], $f['n'], $f['files'], $tmp), $force);
    }

    /** Regenerate files now (all, or one section). Removes files that left the plan. @return array<string,int> name => URL count */
    public static function regenerate(string $section = ''): array
    {
        $done = [];
        $keep = ['sitemap.xml'];
        foreach (self::plan() as $f) {
            $keep[] = $f['name'];
            if ($section === '' || $f['section'] === $section) {
                self::file($f['name'], true);
                $done[$f['name']] = $f['count'];
            }
        }
        self::file('sitemap.xml', true);
        SitemapStore::prune($keep);
        Settings::set('seo_sitemap_generated', date('c'));
        return $done;
    }

    /* ================================================================== XML output */

    private static function open(string $tmp, string $type, array $ns): \XMLWriter
    {
        $w = new \XMLWriter();
        if (!$w->openUri($tmp)) {
            throw new \RuntimeException('Cannot write ' . $tmp);
        }
        $w->setIndent(true);
        $w->setIndentString('  ');
        $w->startDocument('1.0', 'UTF-8');
        $w->writePi('xml-stylesheet', 'type="text/xsl" href="' . self::xslHref() . '"');
        $w->writeComment(' ' . Seo::siteName() . ' — ' . $type . ' sitemap. Human-readable view: ' . Seo::origin() . '/sitemap/ ');
        $w->writePi('ridhu-generated', (string) date(DATE_ATOM));
        $w->writePi('ridhu-type', $type);
        $w->startElement($type === 'index' ? 'sitemapindex' : 'urlset');
        $w->writeAttribute('xmlns', self::NS['sm']);
        foreach ($ns as $p) {
            $w->writeAttribute('xmlns:' . $p, self::NS[$p]);
        }
        return $w;
    }

    private static function close(\XMLWriter $w): void
    {
        $w->endElement();
        $w->endDocument();
        $w->flush();
    }

    /** Stop before a file passes the 50 MB protocol limit (the previous file keeps being served). */
    private static function guardSize(string $tmp): void
    {
        clearstatcache(true, $tmp);
        if (@filesize($tmp) > self::MAX_BYTES - 1048576) {
            throw new \RuntimeException('The file would exceed 50 MB. Lower “URLs per file” in SEO → Sitemap Manager.');
        }
    }

    /** XSL path on this origin (browsers only apply same-origin stylesheets). */
    public static function xslHref(): string
    {
        $path = (string) parse_url(base_url(), PHP_URL_PATH);
        return rtrim($path, '/') . '/sitemap.xsl';
    }

    private static function writeIndex(string $tmp): int
    {
        $plan = self::plan();
        $w = self::open($tmp, 'index', []);
        foreach ($plan as $f) {
            $w->startElement('sitemap');
            $w->writeElement('loc', Seo::origin() . '/' . $f['name']);
            if (($lm = self::lastmod($f)) !== null) {
                $w->writeElement('lastmod', $lm);
            }
            $w->writePi('ridhu-count', (string) $f['count']);
            $w->endElement();
        }
        self::close($w);
        return count($plan);
    }

    /** lastmod of one file = newest editorial change of its URLs. */
    private static function lastmod(array $f): ?string
    {
        if (in_array($f['section'], self::RANGED, true)) {
            return $f['lastmod'];                             // from the grouped plan query
        }
        $e = self::ELIGIBLE;
        $v = match ($f['section']) {
            'news'     => ($ids = array_map('intval', array_column(self::newsRows(), 'id'))) === [] ? null
                : Database::scalar('SELECT MAX(COALESCE(a.modified_at, a.published_at)) FROM articles a WHERE a.id IN (' . implode(',', $ids) . ')'),
            'page'     => max((string) Database::scalar('SELECT MAX(updated_at) FROM pages'), (string) Database::scalar("SELECT MAX(COALESCE(a.modified_at, a.published_at)) FROM articles a WHERE $e")),
            'story'    => Database::scalar("SELECT MAX(COALESCE(modified_at, published_at)) FROM web_stories WHERE status = 'published'"),
            default    => Database::scalar("SELECT MAX(COALESCE(a.modified_at, a.published_at)) FROM articles a WHERE $e"),
        };
        return Seo::iso($v ? (string) $v : null);
    }

    private static function sectionWhere(string $section): string
    {
        return match ($section) {
            'image' => " AND ((a.featured_image IS NOT NULL AND a.featured_image <> '') OR a.content LIKE '%<img%')",
            'video' => " AND a.type = 'video' AND a.video_url REGEXP 'youtu(\\\\.be|be\\\\.com)'",
            default => '',
        };
    }

    /** Article id range [lo, hi) of file k of a ranged section. @return array{0:int,1:int} */
    private static function idRange(string $section, int $k, int $files = 0): array
    {
        $per = self::perFile($section);
        return [($k - 1) * $per + 1, $k * $per + 1];
    }

    /** Stream article rows of one file in id order, BATCH rows at a time (keyset pagination). */
    private static function articleBatches(string $section, int $n, int $files, string $cols): \Generator
    {
        [$lo, $hi] = self::idRange($section, $n, $files);
        $where = self::ELIGIBLE . self::sectionWhere($section);
        $after = $lo - 1;
        while (true) {
            $p = [':after' => $after, ':hi' => $hi];
            $sql = "SELECT a.id, $cols FROM articles a WHERE $where AND a.id > :after AND a.id < :hi";
            $rows = Database::select($sql . ' ORDER BY a.id ASC LIMIT ' . self::BATCH, $p);
            if ($rows === []) {
                return;
            }
            foreach ($rows as $r) {
                yield $r;
            }
            $after = (int) end($rows)['id'];
            if (count($rows) < self::BATCH) {
                return;
            }
        }
    }

    /** Write one file of a section. Returns the number of <url> entries. */
    private static function write(string $section, int $n, int $files, string $tmp): int
    {
        $ns = match ($section) { 'image', 'story' => ['image'], 'video' => ['video'], 'news' => ['news'], default => [] };
        $w = self::open($tmp, $section, $ns);
        $count = 0;
        $seen  = [];
        $url = static function (string $loc, ?string $lastmod = null) use ($w, &$count, &$seen): bool {
            if ($loc === '' || isset($seen[$loc]) || !self::validUrl($loc)) {
                return false;                                 // no duplicates or invalid URLs
            }
            $seen[$loc] = true;
            $count++;
            $w->startElement('url');
            $w->writeElement('loc', $loc);
            if ($lastmod !== null) {
                $w->writeElement('lastmod', $lastmod);
            }
            return true;
        };
        $per    = self::perFile($section);
        $offset = ($n - 1) * $per;

        switch ($section) {
            case 'post':
                foreach (self::articleBatches('post', $n, $files, 'a.slug, a.modified_at, a.published_at') as $r) {
                    if ($url(Seo::canonical(article_url((string) $r['slug'])), Seo::iso((string) ($r['modified_at'] ?: $r['published_at'])))) {
                        $w->endElement();
                    }
                    if ($count % 500 === 0) { $w->flush(); self::guardSize($tmp); }
                }
                break;

            case 'image':
                // Read a batch, look its images up in the media library once, then write it.
                $flushBatch = static function (array $batch) use ($w, $url, &$count, $tmp): void {
                    $all = [];
                    foreach ($batch as $b) { foreach ($b[1] as $img) { $all[] = $img['loc']; } }
                    $meta = self::mediaMeta(array_values(array_unique($all)));
                    foreach ($batch as [$loc, $imgs]) {
                        if (!$url($loc)) {
                            continue;
                        }
                        foreach ($imgs as $img) {
                            $m = $meta[$img['loc']] ?? [];
                            $w->startElement('image:image');
                            $w->writeElement('image:loc', $img['loc']);
                            // Optional tags: Google ignores them since 2022, other engines may use them. Only stored values.
                            if (($c = ($img['caption'] ?? '') ?: ($m['caption'] ?? '')) !== '') { $w->writeElement('image:caption', $c); }
                            if (($t = ($img['title'] ?? '') ?: ($m['title'] ?? '')) !== '') { $w->writeElement('image:title', $t); }
                            if (($l = $m['license'] ?? '') !== '') { $w->writeElement('image:license', $l); }
                            $w->endElement();
                        }
                        $w->endElement();
                    }
                    $w->flush();
                    self::guardSize($tmp);
                };
                $batch = [];
                foreach (self::articleBatches('image', $n, $files, 'a.slug, a.featured_image, a.image_caption, a.content') as $r) {
                    $imgs = self::articleImages((string) $r['featured_image'], (string) $r['content'], (string) $r['image_caption']);
                    if ($imgs !== []) {
                        $batch[] = [Seo::canonical(article_url((string) $r['slug'])), $imgs];
                    }
                    if (count($batch) >= 200) { $flushBatch($batch); $batch = []; }
                }
                if ($batch !== []) { $flushBatch($batch); }
                break;

            case 'video':
                foreach (self::articleBatches('video', $n, $files, 'a.slug, a.title, a.subtitle, a.content, a.video_url, a.featured_image, a.published_at') as $r) {
                    if (!preg_match('#(?:youtube(?:-nocookie)?\.com/(?:watch\?(?:.*&)?v=|embed/|shorts/|live/)|youtu\.be/)([A-Za-z0-9_-]{11})#', (string) $r['video_url'], $m)) {
                        continue;
                    }
                    if (!$url(Seo::canonical(article_url((string) $r['slug'])))) {
                        continue;
                    }
                    $thumb = Seo::abs((string) $r['featured_image']) ?: 'https://i.ytimg.com/vi/' . $m[1] . '/hqdefault.jpg';
                    $desc  = Seo::trim(Seo::plain((string) ($r['subtitle'] ?: $r['content'])), 2048);
                    $w->startElement('video:video');
                    $w->writeElement('video:thumbnail_loc', $thumb);
                    $w->writeElement('video:title', Seo::trim(Seo::plain((string) $r['title']), 100));
                    $w->writeElement('video:description', $desc !== '' ? $desc : Seo::plain((string) $r['title']));
                    $w->writeElement('video:player_loc', 'https://www.youtube.com/embed/' . $m[1]);
                    if (($pd = Seo::iso((string) $r['published_at'])) !== null) {
                        $w->writeElement('video:publication_date', $pd);
                    }
                    $w->endElement();
                    $w->endElement();
                }
                break;

            case 'news':
                $name = SeoConfig::newsName();   // news name, else publisher name, else site name
                foreach (self::newsRows() as $r) {
                    if (!$url(Seo::canonical(article_url((string) $r['slug'])))) {
                        continue;
                    }
                    $w->startElement('news:news');
                    $w->startElement('news:publication');
                    $w->writeElement('news:name', $name);
                    $w->writeElement('news:language', Seo::lang());
                    $w->endElement();
                    $w->writeElement('news:publication_date', (string) Seo::iso((string) $r['published_at']));   // original time, never reset by edits
                    $w->writeElement('news:title', Seo::plain((string) $r['title']));
                    $w->endElement();
                    $w->endElement();
                }
                break;

            case 'page':
                foreach (array_slice(self::pageRows(), $offset, $per) as [$loc, $lm]) {
                    if ($url($loc, $lm)) { $w->endElement(); }
                }
                break;

            case 'category':
                $e = self::ELIGIBLE;
                foreach (Database::select("SELECT c.id, c.slug, (SELECT MAX(COALESCE(a.modified_at, a.published_at)) FROM articles a WHERE $e AND (a.category_id = c.id OR a.id IN (SELECT article_id FROM article_category WHERE category_id = c.id))) AS lm
                        FROM categories c WHERE c.is_active = 1 HAVING lm IS NOT NULL ORDER BY c.position, c.id LIMIT $per OFFSET $offset") as $r) {
                    if ($url(Seo::canonical(category_url((string) $r['slug'])), Seo::iso((string) $r['lm']))) { $w->endElement(); }
                }
                break;

            case 'tag':
                $e = self::ELIGIBLE;
                foreach (Database::select("SELECT t.id, t.slug, MAX(COALESCE(a.modified_at, a.published_at)) AS lm FROM tags t JOIN article_tag x ON x.tag_id = t.id JOIN articles a ON a.id = x.article_id
                        WHERE $e AND t.slug <> '' GROUP BY t.id, t.slug HAVING COUNT(*) >= " . SeoConfig::tagMin() . " ORDER BY t.id ASC LIMIT $per OFFSET $offset") as $r) {
                    if ($url(Seo::canonical('tag/' . rawurlencode((string) $r['slug'])), Seo::iso((string) $r['lm']))) { $w->endElement(); }
                }
                break;

            case 'author':
                $e = self::ELIGIBLE;
                // public authors only (App\Authors::eligibleSql: active staff, profile public) with a published story
                foreach (Database::select("SELECT u.id, u.author_slug, MAX(COALESCE(a.modified_at, a.published_at)) AS lm FROM users u JOIN articles a
                        ON (a.author_id = u.id OR EXISTS (SELECT 1 FROM article_authors aa WHERE aa.article_id = a.id AND aa.user_id = u.id AND aa.role IN (" . Collab\Credits::rolesIn() . ")))
                        WHERE " . Authors::eligibleSql() . " AND $e GROUP BY u.id, u.author_slug ORDER BY u.id ASC LIMIT $per OFFSET $offset") as $r) {
                    if ($url(Seo::canonical(Authors::url((string) $r['author_slug'])), Seo::iso((string) $r['lm']))) { $w->endElement(); }
                }
                break;

            case 'story':
                foreach (Database::select("SELECT id, slug, title, slides, poster_portrait, cover_image, COALESCE(modified_at, published_at) AS lm FROM web_stories
                        WHERE status = 'published' AND (published_at IS NULL OR published_at <= NOW()) AND slug <> '' ORDER BY id ASC LIMIT $per OFFSET $offset") as $r) {
                    if (!$url(Seo::canonical('web-stories/' . rawurlencode((string) $r['slug'])), Seo::iso((string) $r['lm']))) { continue; }
                    // the poster and every photo of the story, as image:image entries (at most 20)
                    $imgs = [];
                    $add = static function (string $u, string $cap) use (&$imgs): void {
                        $abs = WebStories::url($u);
                        if ($abs !== '' && self::validUrl($abs) && !isset($imgs[$abs]) && count($imgs) < 20) { $imgs[$abs] = $cap; }
                    };
                    $add((string) ($r['poster_portrait'] ?: $r['cover_image']), (string) $r['title']);
                    foreach (WebStories::pages(['slides' => (string) $r['slides'], 'title' => (string) $r['title']]) as $pg) {
                        if (WebStories::isV2($pg)) {
                            if ($pg['bg']['type'] === 'image') { $add($pg['bg']['src'], $pg['bg']['alt']); }
                            foreach ($pg['elements'] as $el) { if ($el['type'] === 'image') { $add($el['src'], trim($el['caption'] ?: $el['alt'])); } }
                        } elseif ($pg['bg_type'] === 'image') {
                            $add($pg['bg'], $pg['heading'] ?: $pg['bg_alt']);
                        }
                    }
                    foreach ($imgs as $loc => $cap) {
                        $w->startElement('image:image');
                        $w->writeElement('image:loc', $loc);
                        if ($cap !== '') { $w->writeElement('image:caption', mb_substr($cap, 0, 250)); }
                        $w->endElement();
                    }
                    $w->endElement();
                }
                break;
        }
        self::close($w);
        return $count;
    }

    /* ================================================================== section data */

    /** @return list<array{0:string,1:?string}> [loc, lastmod] for the page sitemap */
    private static function pageRows(): array
    {
        static $rows = null;
        if ($rows !== null) {
            return $rows;
        }
        $o = Seo::origin();
        $e = self::ELIGIBLE;
        $rows = [[$o . '/', Seo::iso(((string) Database::scalar("SELECT MAX(COALESCE(a.modified_at, a.published_at)) FROM articles a WHERE $e")) ?: null)]];
        $pages = [];
        foreach (Database::select('SELECT slug, updated_at FROM pages') as $p) {
            $pages[(string) $p['slug']] = (string) $p['updated_at'];
        }
        foreach (['about-us', 'contact-us', 'advertise', 'privacy-policy', 'terms-of-use', 'cookie-policy', 'disclaimer'] as $slug) {
            if (is_file(APP_ROOT . '/' . $slug . '.php')) {
                $rows[] = [$o . '/' . $slug . '.php', Seo::iso($pages[$slug] ?? null)];
            }
        }
        // pages made in Admin → Pages: published, due, indexable, at their own address (no other canonical)
        foreach (Database::select("SELECT slug, updated_at FROM pages WHERE is_system = 0 AND status = 'published' AND (published_at IS NULL OR published_at <= NOW())
                                     AND (robots IS NULL OR robots <> 'noindex') AND (canonical_url IS NULL OR canonical_url = '') ORDER BY slug") as $p) {
            $rows[] = [$o . '/page/' . rawurlencode((string) $p['slug']), Seo::iso((string) $p['updated_at'])];
        }
        // archive directories (only their first page: numbered pages are reached through their links)
        $lastPub = Seo::iso((string) Database::scalar("SELECT MAX(COALESCE(modified_at, published_at)) FROM articles WHERE status = 'published' AND published_at <= NOW()") ?: null);
        if ($lastPub !== null) {
            $rows[] = [Seo::canonical(articles_archive_url()), $lastPub];
            // /live/ (Live Updates) once a live blog is public; lastmod = the newest public update or live blog
            $liveLm = Database::scalar("SELECT MAX(GREATEST(COALESCE(a.modified_at, a.published_at), COALESCE((SELECT MAX(GREATEST(x.published_at, COALESCE(x.modified_at, x.published_at))) FROM live_updates x WHERE x.article_id = a.id AND x.status = 'published'), a.published_at)))
                FROM articles a WHERE " . LiveBlogs::PUBLIC_SQL);
            if ($liveLm) {
                $rows[] = [Seo::canonical(\live_url()), Seo::iso((string) $liveLm)];
            }
            $rows[] = [Seo::canonical(categories_url()), $lastPub];
            // /author/ (the directory) when at least one public author has a published story
            if (SeoConfig::indexAuthors() && Database::scalar('SELECT 1 FROM users u WHERE ' . Authors::eligibleSql() . " AND EXISTS (SELECT 1 FROM articles a WHERE a.status = 'published' AND a.published_at <= NOW() AND " . Collab\Credits::creditsSqlFor('u.id') . ') LIMIT 1')) {
                $rows[] = [Seo::canonical(Authors::directoryUrl()), $lastPub];
            }
            if (Database::scalar("SELECT 1 FROM article_tag at JOIN articles a ON a.id = at.article_id WHERE a.status = 'published' AND a.published_at <= NOW() LIMIT 1")) {
                $rows[] = [Seo::canonical(tags_url()), $lastPub];
            }
        }
        if (Database::scalar("SELECT 1 FROM web_stories WHERE status = 'published' LIMIT 1")) {
            $rows[] = [Seo::canonical('web-stories/'), Seo::iso((string) Database::scalar("SELECT MAX(COALESCE(modified_at, published_at)) FROM web_stories WHERE status = 'published'") ?: null)];
        }
        return $rows;
    }

    /**
     * Google News rows: stories first published in the last 48 hours, newest first, at most 1,000.
     * When none is that recent the newest single story is listed, because a <urlset> without any
     * <url> does not validate; Google News ignores entries older than two days.
     */
    public static function newsRows(): array
    {
        static $rows = null;
        if ($rows !== null) {
            return $rows;
        }
        $sql  = 'SELECT a.id, a.slug, a.title, a.published_at FROM articles a WHERE ' . self::ELIGIBLE;
        $rows = Database::select($sql . ' AND a.published_at >= NOW() - INTERVAL ' . self::NEWS_HOURS . ' HOUR ORDER BY a.published_at DESC, a.id DESC LIMIT ' . self::NEWS_MAX);
        if ($rows === []) {
            $rows = Database::select($sql . ' ORDER BY a.published_at DESC, a.id DESC LIMIT 1');
        }
        return $rows;
    }

    /**
     * Images of one article: the lead image, then images in the text. Only real image URLs:
     * no data: URIs, tracking pixels, other schemes, or local files that no longer exist.
     * Metadata comes only from the database: the lead image's stored caption, an inline image's
     * title attribute and <figcaption>, and the media library's title / caption / licence URL.
     * @return list<array{loc:string,title?:string,caption?:string,license?:string}>
     */
    public static function articleImages(string $featured, string $content, string $featuredCaption = ''): array
    {
        $cands = [['src' => $featured, 'caption' => trim($featuredCaption), 'title' => '']];
        if (stripos($content, '<img') !== false && preg_match_all('#(<figure\b[^>]*>)?\s*(?:<a\b[^>]*>\s*)?<img\b([^>]*)>(?:\s*</a>)?(?:\s*<figcaption[^>]*>(.*?)</figcaption>)?#is', $content, $m, PREG_SET_ORDER)) {
            foreach ($m as $hit) {
                $attrs = $hit[2];
                if (!preg_match('#\bsrc\s*=\s*("([^"]*)"|\'([^\']*)\')#i', $attrs, $sm)) {
                    continue;
                }
                // 1×1 / 0-size images are tracking pixels.
                if (preg_match('#\b(?:width|height)\s*=\s*["\']?\s*[0-2]\s*(?:px)?["\'\s>]#i', $attrs . ' ')) {
                    continue;
                }
                $title = preg_match('#\btitle\s*=\s*"([^"]*)"#i', $attrs, $tm) ? html_entity_decode($tm[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
                $cands[] = ['src' => html_entity_decode($sm[2] !== '' ? $sm[2] : ($sm[3] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                    'caption' => !empty($hit[1]) && isset($hit[3]) ? Seo::plain($hit[3]) : '', 'title' => trim($title)];
            }
        }
        $out    = [];
        $origin = Seo::origin();
        foreach ($cands as $c) {
            $src = trim($c['src']);
            if ($src === '' || preg_match('#^(data|blob|javascript):#i', $src)) {
                continue;
            }
            $abs = Seo::abs($src);
            if ($abs === '' || isset($out[$abs]) || !self::validUrl($abs) || preg_match('#(google-analytics|doubleclick|facebook\.com/tr|pixel|/beacon)#i', $abs)) {
                continue;
            }
            if (str_starts_with($abs, $origin . '/')) {   // a file on this site must exist (deleted media are left out)
                $path = (string) parse_url($abs, PHP_URL_PATH);
                if (!str_starts_with($path, '/assets/') || !is_file(APP_ROOT . rawurldecode($path))) {
                    continue;
                }
            }
            $out[$abs] = array_filter(['loc' => $abs, 'title' => mb_substr($c['title'], 0, 200), 'caption' => mb_substr($c['caption'], 0, 500)], static fn ($v): bool => $v !== '');
            if (count($out) >= self::IMAGES_PER_PAGE) {
                break;
            }
        }
        return array_values($out);
    }

    /**
     * Media-library metadata for a set of image URLs (one query per batch).
     * @param list<string> $urls absolute URLs
     * @return array<string,array{title:string,caption:string,license:string}>
     */
    private static function mediaMeta(array $urls): array
    {
        if ($urls === []) {
            return [];
        }
        $origin = Seo::origin();
        $keys = [];
        foreach ($urls as $u) {
            $keys[$u] = $u;
            if (str_starts_with($u, $origin . '/')) {
                $keys[substr($u, strlen($origin))] = $u;          // stored as /assets/uploads/…
            }
        }
        $in   = implode(',', array_fill(0, count($keys), '?'));
        $rows = Database::select("SELECT url, title, caption, source FROM media WHERE url IN ($in)", array_keys($keys));
        $out  = [];
        foreach ($rows as $r) {
            $abs = $keys[(string) $r['url']] ?? null;
            if ($abs !== null) {
                $out[$abs] = ['title' => trim((string) $r['title']), 'caption' => trim((string) $r['caption']),
                    'license' => preg_match('#^https?://\S+$#i', trim((string) $r['source'])) ? trim((string) $r['source']) : ''];
            }
        }
        return $out;
    }

    /** Absolute http(s) URL, at most 2,048 characters, no development host on a public domain. */
    public static function validUrl(string $u): bool
    {
        if (strlen($u) > 2048 || !preg_match('#^https?://[^\s<>"]+$#i', $u) || filter_var($u, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        return !(Seo::isLocalHost((string) parse_url($u, PHP_URL_HOST)) && !Seo::isLocalHost());
    }
}
