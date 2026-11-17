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
        "a.id, a.title, a.slug, a.subtitle, LEFT(a.content, 3000) AS content, a.featured_image, a.image_caption,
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
            " ORDER BY a.published_at DESC LIMIT " . max(0, $limit) . " OFFSET " . max(0, $offset)
        );
    }

    public static function featured(int $limit = 5): array
    {
        return Database::select(
            "SELECT " . self::CARD_COLS . " " . self::from() .
            " AND a.is_featured = 1 ORDER BY a.published_at DESC LIMIT " . max(0, $limit)
        );
    }

    public static function trending(int $limit = 6): array
    {
        return Database::select(
            "SELECT " . self::CARD_COLS . " " . self::from() .
            " AND a.is_trending = 1 ORDER BY a.published_at DESC LIMIT " . max(0, $limit)
        );
    }

    public static function breaking(int $limit = 6): array
    {
        return Database::select(
            "SELECT " . self::CARD_COLS . " " . self::from() .   // full card: the app API shows these as cards
            " AND a.is_breaking = 1 ORDER BY a.published_at DESC LIMIT " . max(0, $limit)
        );
    }

    /** Most-viewed published articles from the last 7 days (incl. content for snippets). */
    public static function mostRead(int $limit = 5): array
    {
        $rows = Database::select(
            "SELECT " . self::CARD_COLS . " " . self::from() .
            " AND a.published_at > (NOW() - INTERVAL 7 DAY)
              ORDER BY a.views DESC, a.published_at DESC LIMIT " . max(0, $limit)
        );
        // Degrade gracefully: nothing published in the last 7 days → fall back to all-time most-viewed,
        // so the "Most Read" widget never silently vanishes on article/category pages.
        if ($rows === []) {
            $rows = Database::select(
                "SELECT " . self::CARD_COLS . " " . self::from() .
                " ORDER BY a.views DESC, a.published_at DESC LIMIT " . max(0, $limit)
            );
        }
        return $rows;
    }

    public static function byType(string $type, int $limit = 6): array
    {
        return Database::select(
            "SELECT " . self::CARD_COLS . " " . self::from() .
            " AND a.type = :type ORDER BY a.published_at DESC LIMIT " . max(0, $limit),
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
                  ORDER BY a.published_at DESC LIMIT " . max(0, $limit) . " OFFSET " . max(0, $offset),
                [':cid' => $categoryId, ':cid2' => $categoryId]
            );
        }
        return Database::select(
            "SELECT " . self::CARD_COLS . " " . self::from() .
            " AND " . self::inCategoryTree() . "
              ORDER BY a.published_at DESC LIMIT " . max(0, $limit) . " OFFSET " . max(0, $offset),
            self::categoryTreeParams($categoryId)
        );
    }

    /** A category page also lists its sub-categories' stories (राज्य → every state). */
    private static function inCategoryTree(): string
    {
        return "(a.category_id IN (SELECT id FROM categories WHERE id = :cid OR parent_id = :cidp)
                 OR a.id IN (SELECT article_id FROM article_category
                              WHERE category_id IN (SELECT id FROM categories WHERE id = :cid2 OR parent_id = :cid2p)))";
    }

    /** @return array<string,int> */
    private static function categoryTreeParams(int $categoryId): array
    {
        return [':cid' => $categoryId, ':cidp' => $categoryId, ':cid2' => $categoryId, ':cid2p' => $categoryId];
    }

    /** Published articles by a given author (for the public author profile page). */
    public static function byAuthor(int $authorId, int $limit = 12, int $offset = 0): array
    {
        return Database::select(
            "SELECT " . self::CARD_COLS . " " . self::from() .
            " AND a.author_id = :aid ORDER BY a.published_at DESC LIMIT " . max(0, $limit) . " OFFSET " . max(0, $offset),
            [':aid' => $authorId]
        );
    }

    public static function countByAuthor(int $authorId): int
    {
        return (int) Database::scalar(
            "SELECT COUNT(*) FROM articles a
              WHERE a.status = 'published' AND a.published_at <= NOW() AND a.author_id = :aid",
            [':aid' => $authorId]
        );
    }

    public static function countByCategory(int $categoryId): int
    {
        return (int) Database::scalar(
            "SELECT COUNT(*) FROM articles a
              WHERE a.status = 'published' AND a.published_at <= NOW()
                AND " . self::inCategoryTree(),
            self::categoryTreeParams($categoryId)
        );
    }

    /** Replace an article's ADDITIONAL categories (primary stays in articles.category_id). */
    public static function setCategories(int $articleId, array $categoryIds, int $primaryId = 0): void
    {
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
                    u.social_twitter AS author_twitter
               FROM articles a
               JOIN categories c ON c.id = a.category_id
               JOIN users u      ON u.id = a.author_id
              WHERE a.slug = :slug AND a.status = 'published' AND a.published_at <= NOW()
              LIMIT 1",
            [':slug' => $slug]
        );
    }

    /** Like findBySlug but ANY status — for authenticated editor preview only. */
    public static function findBySlugAnyStatus(string $slug): ?array
    {
        return Database::selectOne(
            "SELECT a.*,
                    c.name AS category_name, c.slug AS category_slug, c.color AS category_color,
                    u.name AS author_name, u.avatar AS author_avatar,
                    u.designation AS author_designation, u.bio AS author_bio,
                    u.social_twitter AS author_twitter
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
              ORDER BY a.published_at DESC LIMIT " . max(0, $limit),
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
              ORDER BY a.published_at DESC LIMIT " . max(0, $limit) . " OFFSET " . max(0, $offset),
            [':q' => $query]
        );
    }

    /** Published stories carrying a tag, newest first. */
    public static function byTag(int $tagId, int $limit = 12, int $offset = 0): array
    {
        return Database::select(
            "SELECT " . self::CARD_COLS . " " . self::from() .
            " AND a.id IN (SELECT article_id FROM article_tag WHERE tag_id = :t)
              ORDER BY a.published_at DESC LIMIT " . max(0, $limit) . " OFFSET " . max(0, $offset),
            [':t' => $tagId]
        );
    }

    public static function countByTag(int $tagId): int
    {
        return (int) Database::scalar(
            "SELECT COUNT(*) " . self::from() . " AND a.id IN (SELECT article_id FROM article_tag WHERE tag_id = :t)",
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
              ORDER BY {$col} {$dir}
              LIMIT " . max(0, $limit) . " OFFSET " . max(0, $offset),
            $params
        );
    }

    public static function adminCount(string $status = '', string $q = '', int $authorId = 0): int
    {
        [$where, $params] = self::adminFilter($status, $q, $authorId);
        return (int) Database::scalar("SELECT COUNT(*) FROM articles a {$where}", $params);
    }

    /** @return array{0:string,1:array<string,mixed>} */
    private static function adminFilter(string $status, string $q, int $authorId = 0): array
    {
        $where  = 'WHERE 1 = 1';
        $params = [];
        if ($status !== '') {
            $where .= ' AND a.status = :st';
            $params[':st'] = $status;
        }
        if ($q !== '') {
            $where .= ' AND a.title LIKE :q';
            $params[':q'] = '%' . $q . '%';
        }
        if ($authorId > 0) {
            $where .= ' AND a.author_id = :auth';
            $params[':auth'] = $authorId;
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
        Cache::forget('home_data_v1');
        if (!in_array($status, ['draft', 'pending', 'published', 'scheduled', 'trash'], true)) {
            return;
        }
        if ($status === 'published') {
            Database::execute(
                'UPDATE articles SET status = :s, published_at = COALESCE(published_at, NOW()) WHERE id = :id',
                [':s' => $status, ':id' => $id]
            );
        } else {
            Database::execute('UPDATE articles SET status = :s WHERE id = :id', [':s' => $status, ':id' => $id]);
        }
        if ($status === 'published') {
            WebPush::maybeNotifyArticle($id);   // a Breaking story approved from "Verify News" reaches subscribed readers too
        }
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
        Cache::forget('home_data_v1');
        Database::execute(
            "INSERT INTO articles
                (title, slug, subtitle, content, featured_image, image_caption,
                 category_id, author_id, type, status, is_breaking, is_featured, is_trending,
                 reading_time, video_url, source, meta_title, meta_desc, meta_keywords, published_at)
             VALUES
                (:title, :slug, :subtitle, :content, :featured_image, :image_caption,
                 :category_id, :author_id, :type, :status, :is_breaking, :is_featured, :is_trending,
                 :reading_time, :video_url, :source, :meta_title, :meta_desc, :meta_keywords, :published_at)",
            self::bindParams($d)
        );
        $id = Database::lastInsertId();
        Tags::sync($id, (string) ($d['meta_keywords'] ?? ''));
        return $id;
    }

    public static function update(int $id, array $d): void
    {
        Cache::forget('home_data_v1');
        $params = self::bindParams($d);
        $params[':id'] = $id;
        Database::execute(
            "UPDATE articles SET
                title = :title, slug = :slug, subtitle = :subtitle, content = :content,
                featured_image = :featured_image, image_caption = :image_caption,
                category_id = :category_id, author_id = :author_id, type = :type, status = :status,
                is_breaking = :is_breaking, is_featured = :is_featured, is_trending = :is_trending,
                reading_time = :reading_time, video_url = :video_url, source = :source,
                meta_title = :meta_title, meta_desc = :meta_desc, meta_keywords = :meta_keywords,
                published_at = :published_at
             WHERE id = :id",
            $params
        );
        Tags::sync($id, (string) ($d['meta_keywords'] ?? ''));
    }

    public static function delete(int $id): void
    {
        Cache::forget('home_data_v1');
        Database::execute('DELETE FROM article_category WHERE article_id = :id', [':id' => $id]);
        Database::execute('DELETE FROM articles WHERE id = :id', [':id' => $id]);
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
        ];
    }
}
