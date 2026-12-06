<?php

declare(strict_types=1);

namespace App;

/**
 * Public archives: /article/ (every published article), /category/ (category directory) and /tag/
 * (tag directory). Every filter is validated here, so the pages only pass raw $_GET in. Lists are
 * ordered with the row id as the last sort key, so offset pages never repeat or skip a row.
 * Only published articles whose publication time has passed are counted or shown.
 */
final class Archive
{
    public const SORTS = ['new' => 'Newest first', 'old' => 'Oldest first', 'updated' => 'Recently updated'];
    public const PERIODS = ['day' => 'Last 24 hours', 'week' => 'Last 7 days', 'month' => 'Last 30 days', 'year' => 'Last 12 months'];
    public const SHOWS = ['featured' => 'Featured only', 'breaking' => 'Breaking news only'];
    public const CATEGORY_ORDERS = ['active' => 'Most recently active', 'name' => 'Name A–Z', 'count' => 'Most articles', 'position' => 'Menu order'];
    public const TAG_SORTS = ['popular' => 'Most used', 'name' => 'Name A–Z', 'recent' => 'Recently used'];

    private const PUB = "a.status = 'published' AND a.published_at <= NOW()";

    private const COLS = "a.id, a.title, a.slug, a.subtitle, LEFT(a.content, 2000) AS content, a.featured_image, a.image_alt, a.type,
                          a.is_breaking, a.is_featured, a.published_at, a.modified_at, a.reading_time,
                          c.name AS category_name, c.slug AS category_slug, u.name AS author_name, u.username AS author_username";

    /** Page size from a setting, within 4–60. */
    public static function perPage(string $key, int $default): int
    {
        $v = (int) (Settings::raw($key) ?? 0);
        return $v >= 4 && $v <= 60 ? $v : $default;
    }

    // ================================================================== articles

    /**
     * Normalised article filters (unknown or malformed values are dropped).
     * @return array{q:string,cat:string,tag:string,author:string,period:string,show:string,sort:string}
     */
    public static function articleFilters(array $in): array
    {
        $slug = static fn ($v): string => is_string($v) && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,119}$/', $v) ? $v : '';
        $q = is_string($in['q'] ?? null) ? trim((string) preg_replace('/\s+/u', ' ', strip_tags($in['q']))) : '';
        return [
            'q'      => mb_substr($q, 0, 100),
            'cat'    => $slug($in['cat'] ?? ''),
            'tag'    => $slug($in['tag'] ?? ''),
            'author' => $slug($in['author'] ?? ''),
            'period' => isset(self::PERIODS[$in['period'] ?? '']) ? (string) $in['period'] : '',
            'show'   => isset(self::SHOWS[$in['show'] ?? '']) ? (string) $in['show'] : '',
            'sort'   => isset(self::SORTS[$in['sort'] ?? '']) ? (string) $in['sort'] : 'new',
        ];
    }

    /** Filters that narrow the list (sort alone does not count). */
    public static function isFiltered(array $f): bool
    {
        return $f['q'] !== '' || $f['cat'] !== '' || $f['tag'] !== '' || $f['author'] !== '' || $f['period'] !== '' || $f['show'] !== '';
    }

    /** @return array{0:string,1:array<string,mixed>} WHERE clause and parameters */
    private static function articleWhere(array $f): array
    {
        $w = [self::PUB];
        $p = [];
        if ($f['q'] !== '') {
            $like = '%' . addcslashes($f['q'], '%_\\') . '%';
            $w[] = '(a.title LIKE :q1 OR a.subtitle LIKE :q2 OR u.name LIKE :q3' . (mb_strlen($f['q']) >= 3 ? ' OR MATCH(a.title, a.subtitle, a.content) AGAINST(:q4 IN NATURAL LANGUAGE MODE)' : '') . ')';
            $p += [':q1' => $like, ':q2' => $like, ':q3' => $like];
            if (mb_strlen($f['q']) >= 3) {
                $p[':q4'] = $f['q'];
            }
        }
        if ($f['cat'] !== '') {
            $w[] = "(a.category_id IN (SELECT id FROM categories WHERE is_active = 1 AND (slug = :c1 OR parent_id = (SELECT id FROM categories WHERE slug = :c2)))
                     OR a.id IN (SELECT ac.article_id FROM article_category ac JOIN categories x ON x.id = ac.category_id
                                  WHERE x.is_active = 1 AND (x.slug = :c3 OR x.parent_id = (SELECT id FROM categories WHERE slug = :c4))))";
            $p += [':c1' => $f['cat'], ':c2' => $f['cat'], ':c3' => $f['cat'], ':c4' => $f['cat']];
        }
        if ($f['tag'] !== '') {
            $w[] = 'a.id IN (SELECT at.article_id FROM article_tag at JOIN tags t ON t.id = at.tag_id WHERE t.slug = :tg)';
            $p[':tg'] = $f['tag'];
        }
        if ($f['author'] !== '') {
            $w[] = 'u.username = :au';
            $p[':au'] = $f['author'];
        }
        if ($f['period'] !== '') {
            $w[] = 'a.published_at >= DATE_SUB(NOW(), INTERVAL ' . ['day' => '1 DAY', 'week' => '7 DAY', 'month' => '30 DAY', 'year' => '12 MONTH'][$f['period']] . ')';
        }
        if ($f['show'] === 'featured') {
            $w[] = 'a.is_featured = 1';
        } elseif ($f['show'] === 'breaking') {
            $w[] = 'a.is_breaking = 1';
        }
        return [implode(' AND ', $w), $p];
    }

    public static function countArticles(array $f): int
    {
        [$w, $p] = self::articleWhere($f);
        return (int) Database::scalar("SELECT COUNT(*) FROM articles a JOIN categories c ON c.id = a.category_id JOIN users u ON u.id = a.author_id WHERE $w", $p);
    }

    public static function articles(array $f, int $limit, int $offset): array
    {
        [$w, $p] = self::articleWhere($f);
        $order = match ($f['sort']) {
            'old'     => 'a.published_at ASC, a.id ASC',
            'updated' => 'COALESCE(a.modified_at, a.published_at) DESC, a.id DESC',
            default   => 'a.published_at DESC, a.id DESC',
        };
        return Database::select("SELECT " . self::COLS . " FROM articles a JOIN categories c ON c.id = a.category_id JOIN users u ON u.id = a.author_id
                                  WHERE $w ORDER BY $order LIMIT " . max(1, $limit) . ' OFFSET ' . max(0, $offset), $p);
    }

    /** Featured stories for the top of the unfiltered archive. */
    public static function featured(int $limit = 3): array
    {
        return Database::select("SELECT " . self::COLS . " FROM articles a JOIN categories c ON c.id = a.category_id JOIN users u ON u.id = a.author_id
                                  WHERE " . self::PUB . " AND a.is_featured = 1 ORDER BY a.published_at DESC, a.id DESC LIMIT " . max(1, $limit));
    }

    /** Filter choices: only values that have published articles. */
    public static function filterOptions(): array
    {
        return Cache::remember('archive_opts_' . self::signature(), 300, static fn (): array => [
            'categories' => Database::select("SELECT c.slug, c.name, COUNT(DISTINCT a.id) n FROM categories c JOIN articles a ON a.category_id = c.id AND " . self::PUB . "
                                               WHERE c.is_active = 1 GROUP BY c.id, c.slug, c.name ORDER BY c.name"),
            'authors'    => Database::select("SELECT u.username, u.name, COUNT(*) n FROM users u JOIN articles a ON a.author_id = u.id AND " . self::PUB . "
                                               WHERE u.username IS NOT NULL AND u.username <> '' GROUP BY u.id, u.username, u.name ORDER BY u.name"),
            'tags'       => Database::select("SELECT t.slug, t.name, COUNT(*) n FROM tags t JOIN article_tag at ON at.tag_id = t.id JOIN articles a ON a.id = at.article_id AND " . self::PUB . "
                                               GROUP BY t.id, t.slug, t.name ORDER BY n DESC, t.name LIMIT 100"),
        ]);
    }

    /**
     * Cheap fingerprint of the published content, used in cache keys so cached archive blocks change
     * as soon as an article, category or tag changes (no manual invalidation needed).
     */
    public static function signature(): string
    {
        static $sig = null;
        return $sig ??= substr(sha1((string) json_encode(Database::selectOne(
            "SELECT (SELECT COUNT(*) FROM articles WHERE status = 'published') a, (SELECT MAX(COALESCE(modified_at, published_at)) FROM articles WHERE status = 'published') m,
                    (SELECT COUNT(*) FROM article_tag) t, (SELECT COUNT(*) FROM tags) tn, (SELECT CONCAT(COUNT(*), '-', COALESCE(SUM(is_active), 0), '-', COALESCE(MAX(id), 0)) FROM categories) c,
                    (SELECT COUNT(*) FROM articles WHERE status = 'published' AND published_at > NOW()) f"
        ))), 0, 16);
    }

    // ================================================================== categories

    /** Published-article test for a category and its sub-categories (primary or additional category). */
    private const IN_TREE = "(a.category_id IN (SELECT x.id FROM categories x WHERE x.id = c.id OR x.parent_id = c.id)
                              OR a.id IN (SELECT ac.article_id FROM article_category ac WHERE ac.category_id IN (SELECT x2.id FROM categories x2 WHERE x2.id = c.id OR x2.parent_id = c.id)))";

    public static function categoryOrder(string $requested = ''): string
    {
        if (isset(self::CATEGORY_ORDERS[$requested])) {
            return $requested;
        }
        $d = (string) (Settings::raw('archive_category_order') ?? '');
        return isset(self::CATEGORY_ORDERS[$d]) ? $d : 'active';
    }

    public static function countCategories(string $q = ''): int
    {
        return (int) Database::scalar('SELECT COUNT(*) FROM categories WHERE is_active = 1' . ($q !== '' ? ' AND name LIKE :q' : ''), $q !== '' ? [':q' => '%' . addcslashes($q, '%_\\') . '%'] : []);
    }

    /**
     * Active categories with their published count (including sub-categories, as on the category page),
     * the time of the latest article and that article. 2 queries for a whole page (no N+1).
     */
    public static function categories(string $order, int $limit, int $offset, string $q = ''): array
    {
        $sql = "SELECT c.id, c.name, c.slug, c.description, c.color, c.parent_id, c.position,
                       (SELECT COUNT(DISTINCT a.id) FROM articles a WHERE " . self::PUB . " AND " . self::IN_TREE . ") AS n,
                       (SELECT MAX(a.published_at) FROM articles a WHERE " . self::PUB . " AND " . self::IN_TREE . ") AS last_at,
                       (SELECT a.id FROM articles a WHERE " . self::PUB . " AND " . self::IN_TREE . " ORDER BY a.published_at DESC, a.id DESC LIMIT 1) AS last_id,
                       (SELECT a.id FROM articles a WHERE " . self::PUB . " AND " . self::IN_TREE . " AND a.featured_image IS NOT NULL AND a.featured_image <> ''
                         ORDER BY a.published_at DESC, a.id DESC LIMIT 1) AS img_id
                  FROM categories c WHERE c.is_active = 1" . ($q !== '' ? ' AND c.name LIKE :q' : '') . "
                 ORDER BY " . match ($order) {
                    'name'     => 'c.name ASC, c.id ASC',
                    'count'    => 'n DESC, c.name ASC, c.id ASC',
                    'position' => 'c.position ASC, c.name ASC, c.id ASC',
                    default    => '(n > 0) DESC, last_at DESC, c.name ASC, c.id ASC',
                 } . ' LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset);
        $rows = Database::select($sql, $q !== '' ? [':q' => '%' . addcslashes($q, '%_\\') . '%'] : []);
        $ids = array_values(array_unique(array_filter(array_merge(array_column($rows, 'last_id'), array_column($rows, 'img_id')))));
        $arts = [];
        if ($ids !== []) {
            foreach (Database::select("SELECT a.id, a.title, a.slug, a.featured_image, a.image_alt, a.published_at FROM articles a WHERE a.id IN (" . implode(',', array_map('intval', $ids)) . ')') as $a) {
                $arts[(int) $a['id']] = $a;
            }
        }
        foreach ($rows as &$r) {
            $r['latest'] = $arts[(int) $r['last_id']] ?? null;
            $r['image'] = $arts[(int) $r['img_id']] ?? null;
        }
        return $rows;
    }

    /** Parent, sibling and child categories of one category (active only). */
    public static function relatedCategories(array $cat, int $limit = 8): array
    {
        $pid = (int) ($cat['parent_id'] ?? 0);
        return Database::select(
            "SELECT c.id, c.name, c.slug FROM categories c WHERE c.is_active = 1 AND c.id <> :id
                AND (c.parent_id = :id2" . ($pid > 0 ? ' OR c.id = :pid OR c.parent_id = :pid2' : '') . ")
              ORDER BY (c.parent_id = :id3) DESC, c.position, c.name LIMIT " . max(1, $limit),
            [':id' => (int) $cat['id'], ':id2' => (int) $cat['id'], ':id3' => (int) $cat['id']] + ($pid > 0 ? [':pid' => $pid, ':pid2' => $pid] : [])
        ) ?: Database::select(
            // top-level category without children: the busiest other top-level categories
            "SELECT c.id, c.name, c.slug FROM categories c JOIN articles a ON a.category_id = c.id AND " . self::PUB . "
              WHERE c.is_active = 1 AND c.id <> :id AND c.parent_id IS NULL GROUP BY c.id, c.name, c.slug ORDER BY COUNT(*) DESC, c.name LIMIT " . max(1, $limit),
            [':id' => (int) $cat['id']]
        );
    }

    // ================================================================== tags

    /** @return array{q:string,letter:string,sort:string} */
    public static function tagFilters(array $in): array
    {
        $q = is_string($in['q'] ?? null) ? trim(strip_tags($in['q'])) : '';
        $l = is_string($in['letter'] ?? null) ? strtoupper($in['letter']) : '';
        return [
            'q' => mb_substr($q, 0, 60),
            'letter' => preg_match('/^[A-Z]$/', $l) || $l === '0' ? $l : '',
            'sort' => isset(self::TAG_SORTS[$in['sort'] ?? '']) ? (string) $in['sort'] : 'popular',
        ];
    }

    /** @return array{0:string,1:array} HAVING-free WHERE on tags */
    private static function tagWhere(array $f): array
    {
        $w = ['1 = 1'];
        $p = [];
        if ($f['q'] !== '') {
            $w[] = '(t.name LIKE :q OR t.slug LIKE :q2)';
            $p += [':q' => '%' . addcslashes($f['q'], '%_\\') . '%', ':q2' => '%' . addcslashes(slugify($f['q']), '%_\\') . '%'];
        }
        if ($f['letter'] === '0') {
            $w[] = "t.slug NOT REGEXP '^[a-z]'";
        } elseif ($f['letter'] !== '') {
            $w[] = 't.slug LIKE :l';
            $p[':l'] = strtolower($f['letter']) . '%';
        }
        return [implode(' AND ', $w), $p];
    }

    /** Tags used by at least one published article. */
    public static function countTags(array $f): int
    {
        [$w, $p] = self::tagWhere($f);
        return (int) Database::scalar("SELECT COUNT(DISTINCT t.id) FROM tags t JOIN article_tag at ON at.tag_id = t.id JOIN articles a ON a.id = at.article_id AND " . self::PUB . " WHERE $w", $p);
    }

    public static function tags(array $f, int $limit, int $offset): array
    {
        [$w, $p] = self::tagWhere($f);
        $order = match ($f['sort']) {
            'name'   => 't.name ASC, t.id ASC',
            'recent' => 'last_at DESC, t.id DESC',
            default  => 'n DESC, t.name ASC, t.id ASC',
        };
        $rows = Database::select(
            "SELECT t.id, t.name, t.slug, COUNT(*) AS n, MAX(a.published_at) AS last_at,
                    CAST(SUBSTRING_INDEX(GROUP_CONCAT(a.id ORDER BY a.published_at DESC, a.id DESC), ',', 1) AS UNSIGNED) AS last_id
               FROM tags t JOIN article_tag at ON at.tag_id = t.id JOIN articles a ON a.id = at.article_id AND " . self::PUB . "
              WHERE $w GROUP BY t.id, t.name, t.slug ORDER BY $order LIMIT " . max(1, $limit) . ' OFFSET ' . max(0, $offset),
            $p
        );
        $ids = array_values(array_filter(array_map('intval', array_column($rows, 'last_id'))));
        $arts = [];
        if ($ids !== []) {
            foreach (Database::select('SELECT id, title, slug, published_at FROM articles WHERE id IN (' . implode(',', $ids) . ')') as $a) {
                $arts[(int) $a['id']] = $a;
            }
        }
        foreach ($rows as &$r) {
            $r['latest'] = $arts[(int) $r['last_id']] ?? null;
        }
        return $rows;
    }

    /**
     * Tag cloud (most used), trending (most articles in the last 14 days, only tags that actually have
     * recent articles) and recently used. Cached for 5 minutes per content fingerprint.
     * @return array{cloud:list<array>,trending:list<array>,recent:list<array>}
     */
    public static function tagHighlights(): array
    {
        return Cache::remember('archive_tagx_' . self::signature(), 300, static function (): array {
            $base = "FROM tags t JOIN article_tag at ON at.tag_id = t.id JOIN articles a ON a.id = at.article_id AND " . self::PUB;
            return [
                'cloud'    => Database::select("SELECT t.name, t.slug, COUNT(*) n $base GROUP BY t.id, t.name, t.slug ORDER BY n DESC, t.name LIMIT 30"),
                'trending' => Database::select("SELECT t.name, t.slug, COUNT(*) n $base AND a.published_at >= DATE_SUB(NOW(), INTERVAL 14 DAY) GROUP BY t.id, t.name, t.slug ORDER BY n DESC, t.name LIMIT 10"),
                'recent'   => Database::select("SELECT t.name, t.slug, MAX(a.published_at) last_at $base GROUP BY t.id, t.name, t.slug ORDER BY last_at DESC, t.id DESC LIMIT 10"),
            ];
        });
    }

    /** First letters that have tags (for the A–Z bar), '0' = digits and other scripts. */
    public static function tagLetters(): array
    {
        $out = [];
        foreach (Database::select("SELECT DISTINCT UPPER(LEFT(t.slug, 1)) l FROM tags t JOIN article_tag at ON at.tag_id = t.id JOIN articles a ON a.id = at.article_id AND " . self::PUB) as $r) {
            $out[preg_match('/^[A-Z]$/', (string) $r['l']) ? (string) $r['l'] : '0'] = true;
        }
        ksort($out);
        return array_keys($out);
    }

    /** Tags that appear on the same published articles as this tag, most shared first. */
    public static function relatedTags(int $tagId, int $limit = 12): array
    {
        return Database::select(
            "SELECT t.name, t.slug, COUNT(*) n FROM article_tag me JOIN articles a ON a.id = me.article_id AND " . self::PUB . "
               JOIN article_tag o ON o.article_id = me.article_id AND o.tag_id <> me.tag_id JOIN tags t ON t.id = o.tag_id
              WHERE me.tag_id = :t GROUP BY t.id, t.name, t.slug ORDER BY n DESC, t.name LIMIT " . max(1, $limit),
            [':t' => $tagId]
        );
    }

    /**
     * One URL per view: empty, default, unknown or malformed parameters (as sent by a plain form submit,
     * e.g. "?q=&cat=&sort=new") answer 301 to the same view with only the meaningful parameters.
     * @param array<string,string> $query the validated parameters that change the view
     */
    public static function cleanQuery(string $base, array $query): void
    {
        if (($_GET['partial'] ?? '') === '1' || !in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
            return;
        }
        $have = $_GET;
        unset($have['page']);
        // campaign parameters (utm_*, gclid, fbclid…) are left alone: analytics needs them, canonical tags drop them
        $have = array_filter($have, static fn ($k): bool => !preg_match('/^(utm_[a-z]+|gclid|fbclid|msclkid|mc_[a-z]+|ref|igshid)$/i', (string) $k), ARRAY_FILTER_USE_KEY);
        $want = array_map('strval', $query);
        ksort($have);
        ksort($want);
        if ($have != $want) {
            $page = isset($_GET['page']) && is_string($_GET['page']) && preg_match('/^[1-9]\d{0,5}$/', $_GET['page']) ? (int) $_GET['page'] : 1;
            header('Location: ' . archive_page_url($base, $query, $page), true, 301);
            exit;
        }
    }

    // ================================================================== renamed categories and tags

    /** Remember an old slug so its address answers 301 to the current one. */
    public static function rememberSlug(string $type, string $oldSlug, int $targetId): void
    {
        if ($oldSlug === '' || !in_array($type, ['category', 'tag'], true)) {
            return;
        }
        Database::execute('INSERT INTO taxonomy_redirects (type, old_slug, target_id, created_at) VALUES (:t, :s, :id, NOW())
                           ON DUPLICATE KEY UPDATE target_id = VALUES(target_id)', [':t' => $type, ':s' => $oldSlug, ':id' => $targetId]);
        // redirects that pointed at the merged/renamed item follow it
        Database::execute('UPDATE taxonomy_redirects SET target_id = :n WHERE type = :t AND target_id = :o', [':n' => $targetId, ':t' => $type, ':o' => $targetId]);
    }

    /** Current URL for an old category/tag slug, or null (then the page is a real 404). */
    public static function movedTo(string $type, string $slug): ?string
    {
        try {
            $id = (int) Database::scalar('SELECT target_id FROM taxonomy_redirects WHERE type = :t AND old_slug = :s', [':t' => $type, ':s' => $slug]);
        } catch (\Throwable) {
            return null;
        }
        if ($id <= 0) {
            return null;
        }
        if ($type === 'category') {
            $c = Database::selectOne('SELECT slug FROM categories WHERE id = :id AND is_active = 1', [':id' => $id]);
            return $c !== null && $c['slug'] !== $slug ? category_url((string) $c['slug']) : null;
        }
        $t = Database::selectOne('SELECT slug FROM tags WHERE id = :id', [':id' => $id]);
        return $t !== null && $t['slug'] !== $slug ? tag_slug_url((string) $t['slug']) : null;
    }

    // ================================================================== pagination guard

    /**
     * The requested page number. "?page=1" answers 301 to the clean URL; a malformed page or one past the
     * end answers a real 404 (never a soft 404 or a redirect to page 1).
     * @param callable(int):string $url absolute or root-relative URL of a page (page 1 = clean URL)
     */
    public static function page(int $pages, callable $url): int
    {
        // the script file itself (/article-archive.php) is not a second address for the archive
        if (preg_match('#/[a-z]+-archive\.php$#', (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH))) {
            header('Location: ' . $url(isset($_GET['page']) && is_string($_GET['page']) && ctype_digit($_GET['page']) ? (int) $_GET['page'] : 1), true, 301);
            exit;
        }
        if (!isset($_GET['page'])) {
            return 1;
        }
        $raw = $_GET['page'];
        if (!is_string($raw) || !preg_match('/^[1-9]\d{0,5}$/', $raw) || (int) $raw > max(1, $pages)) {
            http_response_code(404);
            require APP_ROOT . '/404.php';
            exit;
        }
        if ($raw === '1' && ($_GET['partial'] ?? '') !== '1') {
            header('Location: ' . $url(1), true, 301);
            exit;
        }
        return (int) $raw;
    }
}
