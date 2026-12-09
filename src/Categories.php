<?php

declare(strict_types=1);

namespace App;

/**
 * Read access to the categories table.
 */
final class Categories
{
    /** Active top-level categories shown in the main menu, in display order. */
    public static function menu(): array
    {
        return Database::select(
            "SELECT id, name, slug, color
               FROM categories
              WHERE is_active = 1 AND show_in_menu = 1 AND parent_id IS NULL
              ORDER BY position ASC, name ASC"
        );
    }

    /** @return array<int,array<int,array>> active sub-categories keyed by parent id, in display order */
    public static function menuChildren(): array
    {
        $out = [];
        foreach (Database::select(
            "SELECT id, name, slug, parent_id FROM categories
              WHERE is_active = 1 AND parent_id IS NOT NULL
              ORDER BY position ASC, name ASC"
        ) as $c) {
            $out[(int) $c['parent_id']][] = $c;
        }
        return $out;
    }

    /** Every active category (for admin selects, footer, etc.). */
    public static function all(): array
    {
        return Database::select(
            "SELECT id, name, slug, color, parent_id, position
               FROM categories
              WHERE is_active = 1
              ORDER BY position ASC, name ASC"
        );
    }

    /** @var array<string,array<string,mixed>> slug → row map of active categories for this request */
    private static array $slugMap = [];
    private static ?string $slugMapRequest = null;

    /** Forget the slug map (any write to the categories table calls this via Database::afterWrite). */
    public static function forgetBySlugCache(): void
    {
        self::$slugMap = [];
        self::$slugMapRequest = null;
    }

    /**
     * An active category by slug. (1.9.1: loaded once per request as a map — the homepage resolves every
     * section's category by slug (17 queries on a cold render, measured); one query now serves them all.)
     */
    public static function findBySlug(string $slug): ?array
    {
        $req = AppErrors::requestId() . '|' . (string) ($_SERVER['REQUEST_TIME_FLOAT'] ?? '');
        if (self::$slugMapRequest !== $req) {
            self::$slugMapRequest = $req;
            self::$slugMap = [];
            foreach (Database::select('SELECT * FROM categories WHERE is_active = 1') as $row) {
                self::$slugMap[(string) $row['slug']] = $row;
            }
        }
        return self::$slugMap[$slug] ?? null;
    }

    public static function children(int $parentId): array
    {
        return Database::select(
            "SELECT id, name, slug FROM categories
              WHERE parent_id = :pid AND is_active = 1
              ORDER BY position ASC",
            [':pid' => $parentId]
        );
    }

    /* ===================== Admin CRUD ===================== */

    public static function find(int $id): ?array
    {
        return Database::selectOne('SELECT * FROM categories WHERE id = :id', [':id' => $id]);
    }

    /** Every category (incl. inactive) with its article count, for the admin list. */
    public static function withCounts(): array
    {
        return Database::select(
            "SELECT c.*, (SELECT COUNT(*) FROM articles WHERE category_id = c.id) AS article_count
               FROM categories c
              ORDER BY c.position ASC, c.name ASC"
        );
    }

    public static function slugTaken(string $slug, int $exceptId = 0): bool
    {
        return (int) Database::scalar(
            'SELECT COUNT(*) FROM categories WHERE slug = :s AND id <> :ex',
            [':s' => $slug, ':ex' => $exceptId]
        ) > 0;
    }

    public static function nextPosition(): int
    {
        return (int) Database::scalar('SELECT COALESCE(MAX(position), 0) + 1 FROM categories');
    }

    public static function create(array $d): int
    {
        SitemapStore::dirty(['category', 'page']);   // sitemaps and feeds follow content changes
        Nav::flush();                                 // menus link categories by id: names and addresses follow
        Database::execute(
            "INSERT INTO categories (name, slug, description, color, position, is_active, show_in_menu, created_at)
             VALUES (:name, :slug, :desc, :color, :pos, :active, :menu, NOW())",
            [
                ':name' => $d['name'], ':slug' => $d['slug'], ':desc' => $d['description'] ?? '',
                ':color' => $d['color'] ?? '#e5050a', ':pos' => (int) ($d['position'] ?? 0),
                ':active' => (int) ($d['is_active'] ?? 1), ':menu' => (int) ($d['show_in_menu'] ?? 1),
            ]
        );
        return Database::lastInsertId();
    }

    public static function update(int $id, array $d): void
    {
        SitemapStore::dirty(['category', 'page']);   // sitemaps and feeds follow content changes
        Nav::flush();                                 // menus link categories by id: names and addresses follow
        $before = (string) Database::scalar('SELECT slug FROM categories WHERE id = :id', [':id' => $id]);
        if ($before !== '' && $before !== (string) $d['slug']) {
            Archive::rememberSlug('category', $before, $id);   // the old address answers 301
        }
        Database::execute(
            "UPDATE categories SET name = :name, slug = :slug, description = :desc, color = :color,
                    position = :pos, is_active = :active, show_in_menu = :menu WHERE id = :id",
            [
                ':name' => $d['name'], ':slug' => $d['slug'], ':desc' => $d['description'] ?? '',
                ':color' => $d['color'] ?? '#e5050a', ':pos' => (int) ($d['position'] ?? 0),
                ':active' => (int) ($d['is_active'] ?? 1), ':menu' => (int) ($d['show_in_menu'] ?? 1), ':id' => $id,
            ]
        );
    }

    /** Delete a category — refused if it still has articles. Returns false if blocked. */
    public static function delete(int $id): bool
    {
        SitemapStore::dirty(['category', 'page']);   // sitemaps and feeds follow content changes
        Nav::flush();                                 // menus link categories by id: names and addresses follow
        if ((int) Database::scalar('SELECT COUNT(*) FROM articles WHERE category_id = :id', [':id' => $id]) > 0) {
            return false;
        }
        Database::execute('DELETE FROM categories WHERE id = :id', [':id' => $id]);
        return true;
    }
}
