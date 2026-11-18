<?php

declare(strict_types=1);

namespace App;

/**
 * Static content pages (About, Privacy, Terms, etc.) served from the `pages` table.
 */
final class Pages
{
    public static function bySlug(string $slug): ?array
    {
        return Database::selectOne(
            "SELECT slug, title, meta_desc, body FROM pages WHERE slug = :s LIMIT 1",
            [':s' => $slug]
        );
    }

    /** All pages for the admin editor list. */
    public static function all(): array
    {
        return Database::select('SELECT slug, title, meta_desc, updated_at FROM pages ORDER BY title ASC');
    }

    public static function save(string $slug, array $d): void
    {
        SitemapStore::dirty(['page']);   // sitemaps and feeds follow content changes
        Database::execute(
            'UPDATE pages SET title = :t, meta_desc = :m, body = :b WHERE slug = :s',
            [':t' => $d['title'], ':m' => $d['meta_desc'] ?? '', ':b' => $d['body'] ?? '', ':s' => $slug]
        );
    }
}
