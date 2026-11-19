<?php

declare(strict_types=1);

namespace App;

/**
 * Web Stories — full-screen, tap-through visual stories.
 *
 * Standalone feature backed by a single `web_stories` table (slides stored as
 * a JSON array), so it exports/imports independently of the rest of the schema.
 */
final class WebStories
{
    /** Decode the JSON slides column into a clean list of [img, heading, body]. */
    public static function slides(array $story): array
    {
        $raw = json_decode((string) ($story['slides'] ?? '[]'), true);
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $s) {
            if (!is_array($s)) {
                continue;
            }
            $img = trim((string) ($s['img'] ?? ''));
            if ($img === '') {
                continue;
            }
            $out[] = [
                'img'     => $img,
                'heading' => (string) ($s['heading'] ?? ''),
                'body'    => (string) ($s['body'] ?? ''),
                'source'  => (string) ($s['source'] ?? ''),
            ];
        }
        return $out;
    }

    /* ===================== Public (front-end) ===================== */

    /** Published stories, newest first, for the homepage rail + listing. */
    public static function published(int $limit = 12): array
    {
        $limit = max(1, min(60, $limit));
        return Database::select(
            "SELECT id, title, slug, sub, cover_image, slides, views, published_at
               FROM web_stories
              WHERE status = 'published'
              ORDER BY published_at DESC, id DESC
              LIMIT {$limit}"
        );
    }

    /** Published stories ordered by most-viewed (for the end-screen "more stories" grid). */
    public static function mostViewed(int $limit = 40): array
    {
        $limit = max(1, min(60, $limit));
        return Database::select(
            "SELECT id, title, slug, sub, cover_image, slides, views, published_at
               FROM web_stories
              WHERE status = 'published'
              ORDER BY views DESC, published_at DESC, id DESC
              LIMIT {$limit}"
        );
    }

    /** One published story by slug (null if missing/unpublished). */
    public static function findBySlugPublished(string $slug): ?array
    {
        return Database::selectOne(
            "SELECT * FROM web_stories WHERE slug = :s AND status = 'published' LIMIT 1",
            [':s' => $slug]
        );
    }

    /** The newest published story (used when the viewer is opened with no slug). */
    public static function latestPublished(): ?array
    {
        return Database::selectOne(
            "SELECT * FROM web_stories WHERE status = 'published'
              ORDER BY published_at DESC, id DESC LIMIT 1"
        );
    }

    /** Scheduled stories whose time has come. Filled in by the AMP stories upgrade. */
    public static function publishDue(): int
    {
        return 0;
    }

    public static function incrementViews(int $id): void
    {
        Database::execute('UPDATE web_stories SET views = views + 1 WHERE id = :id', [':id' => $id]);
    }

    /* ===================== Admin CRUD ===================== */

    public static function all(): array
    {
        return Database::select('SELECT * FROM web_stories ORDER BY position ASC, id DESC');
    }

    public static function find(int $id): ?array
    {
        return Database::selectOne('SELECT * FROM web_stories WHERE id = :id', [':id' => $id]);
    }

    public static function adminCount(?string $status = null): int
    {
        if ($status === null) {
            return (int) Database::scalar('SELECT COUNT(*) FROM web_stories');
        }
        return (int) Database::scalar('SELECT COUNT(*) FROM web_stories WHERE status = :s', [':s' => $status]);
    }

    public static function slugTaken(string $slug, int $exceptId = 0): bool
    {
        return (int) Database::scalar(
            'SELECT COUNT(*) FROM web_stories WHERE slug = :s AND id <> :ex',
            [':s' => $slug, ':ex' => $exceptId]
        ) > 0;
    }

    public static function nextPosition(): int
    {
        return (int) Database::scalar('SELECT COALESCE(MAX(position), 0) + 1 FROM web_stories');
    }

    /**
     * @param array $d Keys: title, slug, sub, cover_image, slides (array|json),
     *                 status, is_featured, position, meta_title, meta_desc, published_at
     */
    public static function create(array $d): int
    {
        SitemapStore::dirty(['story', 'page']);   // sitemaps and feeds follow content changes
        Database::execute(
            "INSERT INTO web_stories
               (title, slug, sub, cover_image, slides, status, is_featured, position,
                meta_title, meta_desc, published_at, created_at)
             VALUES
               (:title, :slug, :sub, :cover, :slides, :status, :feat, :pos,
                :mt, :md, :pub, NOW())",
            self::bind($d)
        );
        return Database::lastInsertId();
    }

    public static function update(int $id, array $d): void
    {
        SitemapStore::dirty(['story', 'page']);   // sitemaps and feeds follow content changes
        $params = self::bind($d);
        $params[':id'] = $id;
        Database::execute(
            "UPDATE web_stories SET
               title = :title, slug = :slug, sub = :sub, cover_image = :cover,
               slides = :slides, status = :status, is_featured = :feat, position = :pos,
               meta_title = :mt, meta_desc = :md, published_at = :pub
             WHERE id = :id",
            $params
        );
    }

    public static function delete(int $id): void
    {
        SitemapStore::dirty(['story', 'page']);   // sitemaps and feeds follow content changes
        Database::execute('DELETE FROM web_stories WHERE id = :id', [':id' => $id]);
    }

    /** Normalise a form/data array into bound SQL params. */
    private static function bind(array $d): array
    {
        $slides = $d['slides'] ?? '[]';
        if (is_array($slides)) {
            $slides = json_encode(array_values($slides), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $status = in_array($d['status'] ?? 'draft', ['draft', 'published'], true) ? $d['status'] : 'draft';
        $pub    = trim((string) ($d['published_at'] ?? ''));
        if ($status === 'published' && $pub === '') {
            $pub = date('Y-m-d H:i:s');
        }
        return [
            ':title'  => (string) ($d['title'] ?? ''),
            ':slug'   => (string) ($d['slug'] ?? ''),
            ':sub'    => (string) ($d['sub'] ?? '') ?: null,
            ':cover'  => (string) ($d['cover_image'] ?? '') ?: null,
            ':slides' => (string) $slides,
            ':status' => $status,
            ':feat'   => (int) ($d['is_featured'] ?? 0),
            ':pos'    => (int) ($d['position'] ?? 0),
            ':mt'     => (string) ($d['meta_title'] ?? '') ?: null,
            ':md'     => (string) ($d['meta_desc'] ?? '') ?: null,
            ':pub'    => $pub !== '' ? $pub : null,
        ];
    }
}
