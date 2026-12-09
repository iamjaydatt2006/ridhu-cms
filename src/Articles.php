<?php

declare(strict_types=1);

namespace App;

/**
 * Read access to published articles for the public site.
 *
 * LIMIT/OFFSET values are cast to int and inlined (safe — never user strings);
 * everything else is bound as a prepared-statement parameter.
 */
final class Articles
{
    /** Columns used by listing cards (no heavy `content`). */
    private const CARD_COLS =
        "a.id, a.title, a.slug, a.subtitle, LEFT(a.content, 3000) AS content, a.featured_image, a.image_caption, a.image_alt,
         a.type, a.is_breaking, a.is_featured, a.is_trending,
         a.views, a.likes, a.comment_count, a.reading_time,
         a.video_url, a.source, a.published_at,
         c.name AS category_name, c.slug AS category_slug, c.color AS category_color,
         u.name AS author_name, u.avatar AS author_avatar, u.designation AS author_designation";

    private static function from(): string
    {
        return "FROM articles a
                JOIN categories c ON c.id = a.category_id
                JOIN users u      ON u.id = a.author_id
                WHERE a.status = 'published' AND a.published_at <= NOW()";
    }

    public static function latest(int $limit = 12, int $offset = 0): array
    {
        return Database::select(
            "SELECT " . self::CARD_COLS . " " . self::from() .
            " ORDER BY a.published_at DESC, a.id DESC LIMIT " . max(0, $limit) . " OFFSET " . max(0, $offset)
        );
    }

    /**
     * Previous (older) and next (newer) published stories relative to one article,
     * ordered by publish time with id as the tie-breaker so the chain is stable.
     * @return array{prev:?array,next:?array}
     */
    public static function adjacent(int $id, string $publishedAt): array
    {
        $cols = 'SELECT a.id, a.title, a.slug, a.featured_image, a.published_at, c.name AS category_name ';
        $prev = Database::selectOne(
            $cols . self::from() . ' AND (a.published_at < :p1 OR (a.published_at = :p2 AND a.id < :id1)) AND a.id <> :id2
              ORDER BY a.published_at DESC, a.id DESC LIMIT 1',
            [':p1' => $publishedAt, ':p2' => $publishedAt, ':id1' => $id, ':id2' => $id]
        );
        $next = Database::selectOne(
            $cols . self::from() . ' AND (a.published_at > :p1 OR (a.published_at = :p2 AND a.id > :id1)) AND a.id <> :id2
              ORDER BY a.published_at ASC, a.id ASC LIMIT 1',
            [':p1' => $publishedAt, ':p2' => $publishedAt, ':id1' => $id, ':id2' => $id]
        );
        return ['prev' => $prev, 'next' => $next];
    }

    /** Published stories by id, in the order given (homepage sections with hand-picked stories). */
    public static function byIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0)));
        if ($ids === []) {
            return [];
        }
        $rows = Database::select(
            'SELECT ' . self::CARD_COLS . ' ' . self::from() . ' AND a.id IN (' . implode(',', $ids) . ')'
        );
        $pos = array_flip($ids);
        usort($rows, static fn (array $a, array $b): int => $pos[(int) $a['id']] <=> $pos[(int) $b['id']]);
        return $rows;
    }

    public static function featured(int $limit = 5): array
    {
        return Database::select(
            "SELECT " . self::CARD_COLS . " " . self::from() .
            " AND a.is_featured = 1 ORDER BY a.published_at DESC, a.id DESC LIMIT " . max(0, $limit)
        );
    }

    public static function trending(int $limit = 6): array
    {
        return Database::select(
            "SELECT " . self::CARD_COLS . " " . self::from() .
            " AND a.is_trending = 1 ORDER BY a.published_at DESC, a.id DESC LIMIT " . max(0, $limit)
        );
    }

    public static function breaking(int $limit = 6): array
    {
        return Database::select(
            "SELECT " . self::CARD_COLS . " " . self::from() .   // full card: the app API shows these as cards
            " AND a.is_breaking = 1 ORDER BY a.published_at DESC, a.id DESC LIMIT " . max(0, $limit)
        );
    }

    /** Most-viewed published articles from the last 7 days (incl. content for snippets). */
    public static function mostRead(int $limit = 5): array
    {
        $rows = Database::select(
            "SELECT " . self::CARD_COLS . " " . self::from() .
            " AND a.published_at > (NOW() - INTERVAL 7 DAY)
              ORDER BY a.views DESC, a.published_at DESC, a.id DESC LIMIT " . max(0, $limit)
        );
        // Degrade gracefully: nothing published in the last 7 days → fall back to all-time most-viewed,
        // so the "Most Read" widget never silently vanishes on article/category pages.
        if ($rows === []) {
            $rows = Database::select(
                "SELECT " . self::CARD_COLS . " " . self::from() .
                " ORDER BY a.views DESC, a.published_at DESC, a.id DESC LIMIT " . max(0, $limit)
            );
        }
        return $rows;
    }

    /**
     * Stories readers engaged with most in the last 30 days (shares, comments, likes; views are "Most Read"). Only
     * stories with at least one interaction: an empty list when nobody shared, liked or commented.
     */
    public static function popular(int $limit = 10): array
    {
        return Database::select(
            "SELECT " . self::CARD_COLS . " " . self::from() .
            " AND a.published_at > (NOW() - INTERVAL 30 DAY) AND (a.shares + a.likes + a.comment_count) > 0
              ORDER BY (a.shares * 2 + a.comment_count * 3 + a.likes) DESC, a.views DESC, a.published_at DESC, a.id DESC LIMIT " . max(0, $limit)
        );
    }

    public static function byType(string $type, int $limit = 6): array
    {
        return Database::select(
            "SELECT " . self::CARD_COLS . " " . self::from() .
            " AND a.type = :type ORDER BY a.published_at DESC, a.id DESC LIMIT " . max(0, $limit),
            [':type' => $type]
        );
    }

    /**
     * Stories of a category. $withChildren (default) also lists its sub-categories' stories — what a
     * category page shows; the home page passes false so a block holds only the category's own stories.
     */
    public static function byCategory(int $categoryId, int $limit = 12, int $offset = 0, bool $withChildren = true): array
    {
        if (!$withChildren) {
            return Database::select(
                "SELECT " . self::CARD_COLS . " " . self::from() .
                " AND (a.category_id = :cid
                       OR a.id IN (SELECT article_id FROM article_category WHERE category_id = :cid2))
                  ORDER BY a.published_at DESC, a.id DESC LIMIT " . max(0, $limit) . " OFFSET " . max(0, $offset),
                [':cid' => $categoryId, ':cid2' => $categoryId]
            );
        }
        return Database::select(
            "SELECT " . self::CARD_COLS . " " . self::from() .
            " AND " . self::inCategoryTreeUnion() . "
              ORDER BY a.published_at DESC, a.id DESC LIMIT " . max(0, $limit) . " OFFSET " . max(0, $offset),
            self::categoryTreeParams($categoryId)
        );
    }

    /** Index-friendly UNION over primary and additional category assignments (avoids OR table scan). */
    private static function inCategoryTreeUnion(): string
    {
        return "a.id IN (
                    SELECT a2.id FROM articles a2
                     WHERE a2.status = 'published' AND a2.published_at <= NOW()
                       AND a2.category_id IN (SELECT id FROM categories WHERE id = :cid OR parent_id = :cidp)
                    UNION
                    SELECT ac.article_id FROM article_category ac
                     WHERE ac.category_id IN (SELECT id FROM categories WHERE id = :cid2 OR parent_id = :cid2p)
                )";
    }

    /** @return array<string,int> */
    private static function categoryTreeParams(int $categoryId): array
    {
        return [':cid' => $categoryId, ':cidp' => $categoryId, ':cid2' => $categoryId, ':cid2p' => $categoryId];
    }

    /** Published articles that publicly credit a given author (primary or co-author; the public author page). */
    public static function byAuthor(int $authorId, int $limit = 12, int $offset = 0): array
    {
        return Database::select(
            "SELECT " . self::CARD_COLS . " " . self::from() .
            " AND " . Collab\Credits::creditsSql($authorId) . " ORDER BY a.published_at DESC, a.id DESC LIMIT " . max(0, $limit) . " OFFSET " . max(0, $offset)
        );
    }

    public static function countByAuthor(int $authorId): int
    {
        return (int) Database::scalar(
            "SELECT COUNT(*) FROM articles a
              WHERE a.status = 'published' AND a.published_at <= NOW() AND " . Collab\Credits::creditsSql($authorId)
        );
    }

    /**
     * Stories of a category and its sub-categories. Two index-friendly branches (primary category, additional
     * category) instead of one OR over two subqueries, which scanned the whole table; the number is cached for a
     * minute under a "home_data_" key, so it is dropped with the homepage cache whenever a story changes (every
     * category page and every crawler page-through asked for it before).
     */
    /**
     * Published, due stories of a category and its sub-categories (the tree) — the same population
     * category.php lists. Read-only; used by the SEO thin-category rule and the category sitemap.
     */
    public static function countPublishedByCategory(int $categoryId): int
    {
        return (int) Database::scalar(
            "SELECT COUNT(*) FROM (
                SELECT a.id FROM articles a
                 WHERE a.status = 'published' AND a.published_at <= NOW()
                   AND a.category_id IN (SELECT id FROM categories WHERE id = :cid OR parent_id = :cidp)
                UNION
                SELECT a.id FROM article_category ac JOIN articles a ON a.id = ac.article_id
                 WHERE a.status = 'published' AND a.published_at <= NOW()
                   AND ac.category_id IN (SELECT id FROM categories WHERE id = :cid2 OR parent_id = :cid2p)
             ) t",
            self::categoryTreeParams($categoryId)
        );
    }

    public static function countByCategory(int $categoryId): int
    {
        return (int) Cache::remember('home_data_catcount_' . $categoryId, 60, static fn (): int => (int) Database::scalar(
            "SELECT COUNT(*) FROM (
                SELECT a.id FROM articles a
                 WHERE a.status = 'published' AND a.published_at <= NOW()
                   AND a.category_id IN (SELECT id FROM categories WHERE id = :cid OR parent_id = :cidp)
                UNION
                SELECT a.id FROM article_category ac JOIN articles a ON a.id = ac.article_id
                 WHERE a.status = 'published' AND a.published_at <= NOW()
                   AND ac.category_id IN (SELECT id FROM categories WHERE id = :cid2 OR parent_id = :cid2p)
             ) t",
            self::categoryTreeParams($categoryId)
        ));
    }

    /** Replace an article's ADDITIONAL categories (primary stays in articles.category_id). */
    public static function setCategories(int $articleId, array $categoryIds, int $primaryId = 0): void
    {
        SitemapStore::dirtyArticle($articleId);   // only the sitemap files that can contain this story
        Database::execute('DELETE FROM article_category WHERE article_id = :a', [':a' => $articleId]);
        $seen = [];
        foreach ($categoryIds as $cid) {
            $cid = (int) $cid;
            if ($cid <= 0 || $cid === $primaryId || isset($seen[$cid])) {
                continue;
            }
            $seen[$cid] = true;
            Database::execute(
                'INSERT IGNORE INTO article_category (article_id, category_id) VALUES (:a, :c)',
                [':a' => $articleId, ':c' => $cid]
            );
        }
    }

    /** @return int[] the article's additional category ids (pivot). */
    public static function additionalCategoryIds(int $articleId): array
    {
        $rows = Database::select('SELECT category_id FROM article_category WHERE article_id = :a', [':a' => $articleId]);
        return array_map(static fn (array $r): int => (int) $r['category_id'], $rows);
    }

    /** Full article (incl. content + author bio) by slug, or null. */
    public static function findBySlug(string $slug): ?array
    {
        return Database::selectOne(
            "SELECT a.*,
                    c.name AS category_name, c.slug AS category_slug, c.color AS category_color,
                    u.name AS author_name, u.avatar AS author_avatar, u.username AS author_username,
                    u.designation AS author_designation, u.bio AS author_bio,
                    u.social_twitter AS author_twitter, u.social_fb AS author_fb, u.expertise AS author_expertise, u.website AS author_website,
                    u.social_linkedin AS author_linkedin, u.social_instagram AS author_instagram, u.social_youtube AS author_youtube
               FROM articles a
               JOIN categories c ON c.id = a.category_id
               JOIN users u      ON u.id = a.author_id
              WHERE a.slug = :slug AND a.status = 'published' AND a.published_at <= NOW()
              LIMIT 1",
            [':slug' => $slug]
        );
    }

    /** Like findBySlug but ANY status — for authenticated editor preview only. */
    /**
     * An unsaved version of a story for the editor's Preview: stored fields from $base
     * (or none, for a new story) overlaid with the form values, plus the category and
     * author display columns. Content is sanitised on render like any other story.
     */
    public static function previewRecord(array $form, ?array $base): array
    {
        $rec = $base ?? ['id' => 0, 'slug' => 'preview', 'status' => 'draft', 'views' => 0, 'likes' => 0, 'shares' => 0,
            'comment_count' => 0, 'created_at' => date('Y-m-d H:i:s'), 'modified_at' => null, 'published_at' => null];
        foreach (['title', 'subtitle', 'content', 'featured_image', 'image_caption', 'image_alt', 'image_credit', 'meta_keywords',
                  'type', 'video_url', 'source', 'meta_title', 'meta_desc', 'category_id', 'author_id'] as $k) {
            if (array_key_exists($k, $form)) {
                $rec[$k] = $form[$k];
            }
        }
        $rec['reading_time'] = max(1, (int) ceil(text_word_count((string) ($rec['content'] ?? '')) / 200));
        $extra = Database::selectOne(
            'SELECT c.name AS category_name, c.slug AS category_slug, c.color AS category_color,
                    u.name AS author_name, u.avatar AS author_avatar, u.username AS author_username,
                    u.designation AS author_designation, u.bio AS author_bio
               FROM categories c, users u WHERE c.id = :c AND u.id = :u',
            [':c' => (int) ($rec['category_id'] ?? 0), ':u' => (int) ($rec['author_id'] ?? 0)]
        );
        return array_merge($rec, $extra ?? []);
    }

    public static function findBySlugAnyStatus(string $slug): ?array
    {
        return Database::selectOne(
            "SELECT a.*,
                    c.name AS category_name, c.slug AS category_slug, c.color AS category_color,
                    u.name AS author_name, u.avatar AS author_avatar, u.username AS author_username,
                    u.designation AS author_designation, u.bio AS author_bio,
                    u.social_twitter AS author_twitter, u.social_fb AS author_fb, u.expertise AS author_expertise, u.website AS author_website,
                    u.social_linkedin AS author_linkedin, u.social_instagram AS author_instagram, u.social_youtube AS author_youtube
               FROM articles a
               JOIN categories c ON c.id = a.category_id
               JOIN users u      ON u.id = a.author_id
              WHERE a.slug = :slug
              LIMIT 1",
            [':slug' => $slug]
        );
    }

    /**
     * Related stories, best first: stories sharing tags with this one (most shared first), then the same
     * category, then the latest — never the story itself, never a duplicate.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function relatedSmart(int $articleId, int $categoryId, int $limit = 7): array
    {
        $limit = max(1, $limit);
        $out   = [];
        $seen  = [$articleId => true];
        $take  = static function (array $rows) use (&$out, &$seen, $limit): void {
            foreach ($rows as $r) {
                if (count($out) >= $limit) {
                    return;
                }
                if (!isset($seen[(int) $r['id']])) {
                    $seen[(int) $r['id']] = true;
                    $out[] = $r;
                }
            }
        };
        // 1) shared tags
        $take(Database::select(
            "SELECT " . self::CARD_COLS . " " . self::from() .
            " AND a.id <> :ex AND a.id IN (SELECT x.article_id FROM article_tag x
                                            WHERE x.tag_id IN (SELECT tag_id FROM article_tag WHERE article_id = :a1))
              ORDER BY (SELECT COUNT(*) FROM article_tag y
                         WHERE y.article_id = a.id AND y.tag_id IN (SELECT tag_id FROM article_tag WHERE article_id = :a2)) DESC,
                       a.published_at DESC LIMIT " . ($limit + 1),
            [':ex' => $articleId, ':a1' => $articleId, ':a2' => $articleId]
        ));
        // 2) same category
        if (count($out) < $limit) {
            $take(self::related($categoryId, $articleId, $limit + 1));
        }
        // 3) latest
        if (count($out) < $limit) {
            $take(self::latest($limit + 2));
        }
        return $out;
    }

    public static function related(int $categoryId, int $excludeId, int $limit = 4): array
    {
        return Database::select(
            "SELECT " . self::CARD_COLS . " " . self::from() .
            " AND a.category_id = :cid AND a.id <> :ex
              ORDER BY a.published_at DESC, a.id DESC LIMIT " . max(0, $limit),
            [':cid' => $categoryId, ':ex' => $excludeId]
        );
    }

    /** Full-text search over title/subtitle/content (natural language mode). */
    public static function search(string $query, int $limit = 24, int $offset = 0): array
    {
        $query = trim($query);
        if ($query === '') {
            return [];
        }
        return Database::select(
            "SELECT " . self::CARD_COLS . " " . self::from() .
            " AND MATCH(a.title, a.subtitle, a.content) AGAINST(:q IN NATURAL LANGUAGE MODE)
              ORDER BY a.published_at DESC, a.id DESC LIMIT " . max(0, $limit) . " OFFSET " . max(0, $offset),
            [':q' => $query]
        );
    }

    /**
     * Tag listing FROM clause, driven from article_tag. The old `a.id IN (SELECT …)` form let the optimizer
     * scan articles by category and filter, ignoring the tag index at scale (EXPLAIN-verified); driving from
     * article_tag bounds the work by the tag's own rows, served index-only by idx_at_tag_article.
     */
    private static function fromTag(): string
    {
        return "FROM article_tag at
                JOIN articles a   ON a.id = at.article_id
                JOIN categories c ON c.id = a.category_id
                JOIN users u      ON u.id = a.author_id
                WHERE at.tag_id = :t";
    }

    /** Published stories carrying a tag, newest first. */
    public static function byTag(int $tagId, int $limit = 12, int $offset = 0): array
    {
        return Database::select(
            "SELECT " . self::CARD_COLS . " " . self::fromTag() .
            " AND a.status = 'published' AND a.published_at <= NOW()
              ORDER BY a.published_at DESC, a.id DESC LIMIT " . max(0, $limit) . " OFFSET " . max(0, $offset),
            [':t' => $tagId]
        );
    }

    public static function countByTag(int $tagId): int
    {
        return (int) Database::scalar(
            "SELECT COUNT(*) " . self::fromTag() . " AND a.status = 'published' AND a.published_at <= NOW()",
            [':t' => $tagId]
        );
    }

    /** Total published articles matching a search query (for pagination). */
    public static function countSearch(string $query): int
    {
        $query = trim($query);
        if ($query === '') {
            return 0;
        }
        return (int) Database::scalar(
            "SELECT COUNT(*) " . self::from() .
            " AND MATCH(a.title, a.subtitle, a.content) AGAINST(:q IN NATURAL LANGUAGE MODE)",
            [':q' => $query]
        );
    }

    public static function incrementViews(int $id): void
    {
        Database::execute('UPDATE articles SET views = views + 1 WHERE id = :id', [':id' => $id]);
    }

    /** True if a published article with this id exists. */
    public static function exists(int $id): bool
    {
        return (int) Database::scalar(
            "SELECT COUNT(*) FROM articles WHERE id = :id AND status = 'published'",
            [':id' => $id]
        ) > 0;
    }

    /** Increment the like count; returns the new total. */
    public static function addLike(int $id): int
    {
        Database::execute('UPDATE articles SET likes = likes + 1 WHERE id = :id', [':id' => $id]);
        return (int) Database::scalar('SELECT likes FROM articles WHERE id = :id', [':id' => $id]);
    }

    /** Increment an article's share count; returns the new total. */
    public static function addShare(int $id): int
    {
        Database::execute('UPDATE articles SET shares = shares + 1 WHERE id = :id', [':id' => $id]);
        return (int) Database::scalar('SELECT shares FROM articles WHERE id = :id', [':id' => $id]);
    }

    /** Decrement the like count (never below zero); returns the new total. */
    public static function removeLike(int $id): int
    {
        Database::execute('UPDATE articles SET likes = GREATEST(CAST(likes AS SIGNED) - 1, 0) WHERE id = :id', [':id' => $id]);
        return (int) Database::scalar('SELECT likes FROM articles WHERE id = :id', [':id' => $id]);
    }

    /* ===================== Admin (all statuses) ===================== */

    public static function adminList(int $limit, int $offset, string $status = '', string $q = '', int $authorId = 0, string $sort = 'created_at', string $dir = 'desc'): array
    {
        [$where, $params] = self::adminFilter($status, $q, $authorId);
        $cols = ['title' => 'a.title', 'status' => 'a.status', 'views' => 'a.views', 'likes' => 'a.likes', 'shares' => 'a.shares', 'comments' => 'a.comment_count', 'published_at' => 'a.published_at', 'created_at' => 'a.created_at'];
        $col  = $cols[$sort] ?? 'a.created_at';
        $dir  = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
        return Database::select(
            "SELECT a.id, a.title, a.slug, a.featured_image, a.status, a.type, a.views, a.likes, a.shares, a.comment_count,
                    a.is_featured, a.is_breaking, a.published_at, a.created_at,
                    c.name AS category_name, c.color AS category_color, u.name AS author_name
               FROM articles a
               JOIN categories c ON c.id = a.category_id
               JOIN users u      ON u.id = a.author_id
              {$where}
              ORDER BY {$col} {$dir}, a.id {$dir}
              LIMIT " . max(0, $limit) . " OFFSET " . max(0, $offset),
            $params
        );
    }

    public static function adminCount(string $status = '', string $q = '', int $authorId = 0): int
    {
        [$where, $params] = self::adminFilter($status, $q, $authorId);
        return (int) Database::scalar("SELECT COUNT(*) FROM articles a {$where}", $params);
    }

    /**
     * Admin list filters (also used by bulk actions, App\Bulk\ArticleResource). "All" leaves out the Trash.
     * @return array{0:string,1:array<string,mixed>}
     */
    public static function adminFilter(string $status, string $q, int $authorId = 0): array
    {
        $where  = 'WHERE 1 = 1';
        $params = [];
        if ($status !== '') {
            $where .= ' AND a.status = :st';
            $params[':st'] = $status;
        } else {
            $where .= " AND a.status <> 'trash'";
        }
        if ($q !== '') {
            $where .= ' AND a.title LIKE :q';
            $params[':q'] = '%' . addcslashes($q, '%_\\') . '%';
        }
        if ($authorId > 0) {
            // a contributor's list: stories they belong to (primary author, credited, on the team or assigned)
            $where .= ' AND ' . Collab\Access::memberSql($authorId);
        }
        return [$where, $params];
    }

    public static function adminFind(int $id): ?array
    {
        return Database::selectOne('SELECT * FROM articles WHERE id = :id', [':id' => $id]);
    }

    /** Set an article's workflow status (used by the approval queue). */
    public static function setStatus(int $id, string $status): void
    {
        StoryInvalidation::around($id, static fn () => self::applyStatus($id, $status));
    }

    private static function applyStatus(int $id, string $status): void
    {
        SitemapStore::dirtyArticle($id);   // only the sitemap files that can contain this story
        \live_slugs(true);                  // a live blog's address is /live/{slug}
        if (!in_array($status, ['draft', 'pending', 'published', 'scheduled', 'trash'], true)) {
            return;
        }
        if ($status === 'published') {
            Database::execute(
                'UPDATE articles SET status = :s, published_at = COALESCE(published_at, NOW()),
                        modified_at = GREATEST(COALESCE(modified_at, COALESCE(published_at, NOW())), COALESCE(published_at, NOW()))
                  WHERE id = :id',
                [':s' => $status, ':id' => $id]
            );
        } else {
            Database::execute('UPDATE articles SET status = :s WHERE id = :id', [':s' => $status, ':id' => $id]);
        }
        if ($status === 'published') {
            WebPush::maybeNotifyArticle($id);   // a Breaking story approved from "Verify News" reaches subscribed readers too
        }
    }

    /**
     * Permanent URL slug for an article: "{words-from-title}-{unix timestamp}".
     *  - New article: slugify($input ?: $title), plus the creation timestamp, made unique.
     *  - Existing article: the current slug is kept unless an editor typed a different one;
     *    the timestamp is never regenerated on edit (an existing "-{10 digits}" suffix is preserved).
     * Uniqueness is also enforced by the UNIQUE index on articles.slug.
     */
    public static function buildSlug(string $input, string $title, int $id = 0, ?string $current = null, ?int $ts = null): string
    {
        $input = trim($input);
        if ($id > 0 && $current !== null && $current !== '' && ($input === '' || $input === $current)) {
            return $current;                                   // editing without touching the slug: URL unchanged
        }
        $base = slugify($input !== '' ? $input : $title);
        if ($base === '') {
            $base = 'story';
        }
        $base = mb_substr($base, 0, 200);
        if (!preg_match('/-\d{9,11}$/', $base)) {
            $suffix = $ts ?? ($current !== null && preg_match('/-(\d{9,11})$/', $current, $m) ? (int) $m[1] : time());
            $base  .= '-' . $suffix;
        }
        $slug = $base;
        $n    = 2;
        while (self::slugExists($slug, $id) || self::redirectTarget($slug, $id) !== null) {
            $slug = $base . '-' . $n++;
        }
        return $slug;
    }

    /** Current slug of the published article an old URL (slug) redirects to, or null. */
    public static function redirectTarget(string $oldSlug, int $exceptId = 0): ?string
    {
        $row = Database::selectOne(
            "SELECT a.slug FROM article_redirects r JOIN articles a ON a.id = r.article_id
              WHERE r.old_slug = :s AND a.id <> :ex AND a.status = 'published' AND a.published_at <= NOW() LIMIT 1",
            [':s' => $oldSlug, ':ex' => $exceptId]
        );
        return $row !== null && $row['slug'] !== $oldSlug ? (string) $row['slug'] : null;
    }

    /**
     * Possible duplicates of a story (same headline, or the same text), newest first — used to warn editors.
     * @return list<array{id:int,title:string,slug:string,status:string,reason:string}>
     */
    public static function duplicates(string $title, string $contentHtml, int $exceptId = 0, string $metaDesc = '', ?array $index = null): array
    {
        $out  = [];
        $hash = trim(Seo::plain($contentHtml)) !== '' ? Seo::contentHash($contentHtml) : '';
        if ($index !== null) {
            $rows = self::duplicatesIn($index, $title, $hash, $exceptId, $metaDesc);
        } else {
            // Every comparison has a column on one side, so the column's collation decides it (case- and accent-
            // insensitive, utf8mb4_unicode_ci); whether the text hash and description take part is decided here, not
            // by comparing two parameters in SQL (a parameter and a string literal can carry different collations).
            $or = ['LOWER(TRIM(title)) = LOWER(TRIM(:t))'];
            $p = [':ex' => $exceptId, ':t' => $title];
            if ($hash !== '') { $or[] = 'content_hash = :h'; $p[':h'] = $hash; }
            if ($metaDesc !== '') { $or[] = 'meta_desc = :d'; $p[':d'] = $metaDesc; }
            $rows = Database::select(
                "SELECT id, title, slug, status, meta_desc, content_hash FROM articles
                  WHERE id <> :ex AND status <> 'trash' AND (" . implode(' OR ', $or) . ")
                  ORDER BY id DESC LIMIT 10",
                $p
            );
        }
        foreach ($rows as $r) {
            $why = [];
            if (mb_strtolower(trim((string) $r['title'])) === mb_strtolower(trim($title))) { $why[] = 'same headline'; }
            if ($hash !== '' && $r['content_hash'] === $hash) { $why[] = 'same article text'; }
            if ($metaDesc !== '' && $r['meta_desc'] === $metaDesc) { $why[] = 'same meta description'; }
            if ($why === []) {
                // matched by the database's comparison, which also ignores accents and letter case ("Café" = "cafe")
                $why[] = trim($metaDesc) !== '' && self::fold((string) $r['meta_desc']) === self::fold($metaDesc) && self::fold((string) $r['title']) !== self::fold($title)
                    ? 'same meta description (ignoring case and accents)' : 'same headline (ignoring case and accents)';
            }
            $out[] = ['id' => (int) $r['id'], 'title' => (string) $r['title'], 'slug' => (string) $r['slug'], 'status' => (string) $r['status'], 'reason' => implode(', ', $why)];
        }
        return $out;
    }

    /** Text without case and accents, close to utf8mb4_unicode_ci (only to name the reason; the database decides the match). */
    private static function fold(string $v): string
    {
        $v = mb_strtolower(trim($v));
        if (class_exists(\Normalizer::class)) {
            $n = \Normalizer::normalize($v, \Normalizer::FORM_D);
            $v = is_string($n) ? (string) preg_replace('/\p{Mn}+/u', '', $n) : $v;
        }
        return $v;
    }

    /** The comparison key of the duplicate check (the columns' collation: case-insensitive, trailing spaces ignored). */
    private static function dupKey(string $v): string
    {
        return mb_strtolower(rtrim($v));
    }

    /**
     * Every non-trash article's headline, text hash and meta description in one query, for a list that checks many
     * articles for duplicates (the SEO audit): duplicates(…, $index) then needs no query per article.
     * @return array{rows:array<int,array>,title:array<string,list<int>>,hash:array<string,list<int>>,desc:array<string,list<int>>}
     */
    public static function duplicateIndex(): array
    {
        $idx = ['rows' => [], 'title' => [], 'hash' => [], 'desc' => []];
        foreach (Database::select("SELECT id, title, slug, status, meta_desc, content_hash FROM articles WHERE status <> 'trash' ORDER BY id DESC") as $r) {
            $id = (int) $r['id'];
            $idx['rows'][$id] = $r;
            $idx['title'][self::dupKey(trim((string) $r['title']))][] = $id;
            if ((string) $r['content_hash'] !== '') { $idx['hash'][(string) $r['content_hash']][] = $id; }
            if ((string) $r['meta_desc'] !== '') { $idx['desc'][self::dupKey((string) $r['meta_desc'])][] = $id; }
        }
        return $idx;
    }

    /** The duplicates query (same headline, text or meta description; newest first; 10) answered from duplicateIndex(). */
    private static function duplicatesIn(array $idx, string $title, string $hash, int $exceptId, string $metaDesc): array
    {
        $ids = $idx['title'][self::dupKey(trim($title))] ?? [];
        if ($hash !== '') { $ids = array_merge($ids, $idx['hash'][$hash] ?? []); }
        if ($metaDesc !== '') { $ids = array_merge($ids, $idx['desc'][self::dupKey($metaDesc)] ?? []); }
        $ids = array_values(array_filter(array_unique($ids), static fn (int $i): bool => $i !== $exceptId));
        rsort($ids);
        return array_map(static fn (int $i): array => $idx['rows'][$i], array_slice($ids, 0, 10));
    }

    public static function slugExists(string $slug, int $exceptId = 0): bool
    {
        return (bool) Database::scalar(
            'SELECT 1 FROM articles WHERE slug = :slug AND id <> :ex LIMIT 1',
            [':slug' => $slug, ':ex' => $exceptId]
        );
    }

    /** Insert a new article; returns its id. */
    public static function create(array $d): int
    {
        $id = null;
        StoryInvalidation::around(null, static function (callable $setId) use ($d, &$id): void { $id = self::insert($d); $setId($id); });
        return (int) $id;
    }

    private static function insert(array $d): int
    {
        \live_slugs(true);                  // a live blog's address is /live/{slug}
        Database::execute(
            "INSERT INTO articles
                (title, slug, subtitle, content, featured_image, image_caption,
                 category_id, author_id, type, status, is_breaking, is_featured, is_trending,
                 reading_time, video_url, source, meta_title, meta_desc, meta_keywords, published_at,
                 image_alt, image_credit, focus_keyword, robots, canonical_url, og_title, og_desc, og_image,
                 twitter_title, twitter_desc, twitter_image, content_hash, modified_at)
             VALUES
                (:title, :slug, :subtitle, :content, :featured_image, :image_caption,
                 :category_id, :author_id, :type, :status, :is_breaking, :is_featured, :is_trending,
                 :reading_time, :video_url, :source, :meta_title, :meta_desc, :meta_keywords, :published_at,
                 :image_alt, :image_credit, :focus_keyword, :robots, :canonical_url, :og_title, :og_desc, :og_image,
                 :twitter_title, :twitter_desc, :twitter_image, :content_hash, COALESCE(:published_at2, NOW()))",
            self::bindParams($d) + [':published_at2' => ($d['published_at'] ?? '') !== '' ? (string) $d['published_at'] : null]
        );
        $id = Database::lastInsertId();
        SitemapStore::dirtyArticle($id);   // only the sitemap files that can contain this story
        Tags::sync($id, (string) ($d['meta_keywords'] ?? ''));
        Collab\Credits::ensurePrimary($id, (int) $d['author_id']);   // the author is always credited
        return $id;
    }

    /**
     * Fields whose change is an editorial update (bumps modified_at → dateModified / sitemap lastmod).
     * SEO-only fields, flags, status, tags and counters are deliberately not in this list.
     */
    private const EDITORIAL_FIELDS = ['title', 'subtitle', 'featured_image', 'image_caption', 'image_alt', 'category_id', 'author_id', 'video_url', 'type'];

    public static function update(int $id, array $d): void
    {
        StoryInvalidation::around($id, static fn () => self::applyUpdate($id, $d));
    }

    private static function applyUpdate(int $id, array $d): void
    {
        SitemapStore::dirtyArticle($id);   // only the sitemap files that can contain this story
        \live_slugs(true);                  // a live blog's address is /live/{slug}
        $old    = Database::selectOne('SELECT * FROM articles WHERE id = :id', [':id' => $id]) ?? [];
        $params = self::bindParams($d);
        $params[':id'] = $id;

        $changed = ($old['content_hash'] ?? '') !== $params[':content_hash'];   // text, not markup/formatting
        foreach (self::EDITORIAL_FIELDS as $f) {
            $changed = $changed || (string) ($old[$f] ?? '') !== (string) ($params[':' . $f] ?? '');
        }
        $params[':bump'] = $changed ? 1 : 0;

        Database::execute(
            "UPDATE articles SET
                title = :title, slug = :slug, subtitle = :subtitle, content = :content,
                featured_image = :featured_image, image_caption = :image_caption,
                category_id = :category_id, author_id = :author_id, type = :type, status = :status,
                is_breaking = :is_breaking, is_featured = :is_featured, is_trending = :is_trending,
                reading_time = :reading_time, video_url = :video_url, source = :source,
                meta_title = :meta_title, meta_desc = :meta_desc, meta_keywords = :meta_keywords,
                published_at = :published_at,
                image_alt = :image_alt, image_credit = :image_credit, focus_keyword = :focus_keyword, robots = :robots,
                canonical_url = :canonical_url, og_title = :og_title, og_desc = :og_desc, og_image = :og_image,
                twitter_title = :twitter_title, twitter_desc = :twitter_desc, twitter_image = :twitter_image,
                content_hash = :content_hash,
                modified_at = IF(:bump = 1, NOW(), COALESCE(modified_at, published_at))
             WHERE id = :id",
            $params
        );

        // A published story whose URL genuinely changed keeps its old address as a 301 (no chains: every
        // redirect row points at the article id, which always resolves to its current slug).
        $oldSlug = (string) ($old['slug'] ?? '');
        if ($oldSlug !== '' && $oldSlug !== (string) $d['slug'] && !empty($old['published_at'])) {
            Database::execute(
                'INSERT INTO article_redirects (old_slug, article_id) VALUES (:s, :id) ON DUPLICATE KEY UPDATE article_id = VALUES(article_id)',
                [':s' => $oldSlug, ':id' => $id]
            );
        }
        Database::execute('DELETE FROM article_redirects WHERE old_slug = :s', [':s' => (string) $d['slug']]);   // never redirect a live URL
        Tags::sync($id, (string) ($d['meta_keywords'] ?? ''));
        Collab\Credits::ensurePrimary($id, (int) $d['author_id']);
    }

    public static function delete(int $id): void
    {
        StoryInvalidation::around($id, static fn () => self::remove($id));
    }

    private static function remove(int $id): void
    {
        SitemapStore::dirtyArticle($id);   // only the sitemap files that can contain this story
        \live_slugs(true);                  // a live blog's address is /live/{slug}
        $gone = Database::selectOne("SELECT slug, type FROM articles WHERE id = :id AND status IN ('published','archived')", [':id' => $id]);
        $slug = (string) ($gone['slug'] ?? '');
        $type = (string) ($gone['type'] ?? 'article');
        Database::execute('DELETE FROM article_category WHERE article_id = :id', [':id' => $id]);
        Database::execute('DELETE FROM articles WHERE id = :id', [':id' => $id]);
        if ($slug !== '') {
            Gone::add((string) parse_url(\article_url($slug, $type), PHP_URL_PATH), 'article deleted');   // it was public: answer 410 from now on
        }
    }

    /** @return array<string,mixed> */
    private static function bindParams(array $d): array
    {
        return [
            ':title'          => (string) $d['title'],
            ':slug'           => (string) $d['slug'],
            ':subtitle'       => ($d['subtitle'] ?? '') !== '' ? (string) $d['subtitle'] : null,
            ':content'        => (string) $d['content'],
            ':featured_image' => ($d['featured_image'] ?? '') !== '' ? (string) $d['featured_image'] : null,
            ':image_caption'  => ($d['image_caption'] ?? '') !== '' ? (string) $d['image_caption'] : null,
            ':category_id'    => (int) $d['category_id'],
            ':author_id'      => (int) $d['author_id'],
            ':type'           => (string) $d['type'],
            ':status'         => (string) $d['status'],
            ':is_breaking'    => (int) (bool) ($d['is_breaking'] ?? 0),
            ':is_featured'    => (int) (bool) ($d['is_featured'] ?? 0),
            ':is_trending'    => (int) (bool) ($d['is_trending'] ?? 0),
            ':reading_time'   => max(1, (int) ($d['reading_time'] ?? 1)),
            ':video_url'      => ($d['video_url'] ?? '') !== '' ? (string) $d['video_url'] : null,
            ':source'         => ($d['source'] ?? '') !== '' ? (string) $d['source'] : null,
            ':meta_title'     => ($d['meta_title'] ?? '') !== '' ? (string) $d['meta_title'] : null,
            ':meta_desc'      => ($d['meta_desc'] ?? '') !== '' ? (string) $d['meta_desc'] : null,
            ':meta_keywords'  => ($d['meta_keywords'] ?? '') !== '' ? (string) $d['meta_keywords'] : null,
            ':published_at'   => ($d['published_at'] ?? '') !== '' ? (string) $d['published_at'] : null,
            ':image_alt'      => self::nul($d, 'image_alt'),
            ':image_credit'   => self::nul($d, 'image_credit'),
            ':focus_keyword'  => self::nul($d, 'focus_keyword'),
            ':robots'         => ($d['robots'] ?? '') === 'noindex' ? 'noindex' : null,
            ':canonical_url'  => self::nul($d, 'canonical_url'),
            ':og_title'       => self::nul($d, 'og_title'),
            ':og_desc'        => self::nul($d, 'og_desc'),
            ':og_image'       => self::nul($d, 'og_image'),
            ':twitter_title'  => self::nul($d, 'twitter_title'),
            ':twitter_desc'   => self::nul($d, 'twitter_desc'),
            ':twitter_image'  => self::nul($d, 'twitter_image'),
            ':content_hash'   => Seo::contentHash((string) $d['content']),
        ];
    }

    /** Structured-data type of a story (NULL = NewsArticle). Kept out of EDITORIAL_FIELDS: it is not a content change. */
    public const SCHEMA_TYPES = ['NewsArticle' => 'NewsArticle (news reporting, default)', 'OpinionNewsArticle' => 'OpinionNewsArticle (opinion, column, editorial)',
                                 'AnalysisNewsArticle' => 'AnalysisNewsArticle (analysis, explainer)', 'ReportageNewsArticle' => 'ReportageNewsArticle (original on-the-ground reporting)',
                                 'Article' => 'Article (not news, e.g. evergreen guide)', 'BlogPosting' => 'BlogPosting (blog post)'];

    public static function setSchemaType(int $id, string $type): void
    {
        Database::execute('UPDATE articles SET schema_type = :t WHERE id = :id', [':t' => isset(self::SCHEMA_TYPES[$type]) && $type !== 'NewsArticle' ? $type : null, ':id' => $id]);
    }

    private static function nul(array $d, string $k): ?string
    {
        $v = trim((string) ($d[$k] ?? ''));
        return $v !== '' ? $v : null;
    }
}
