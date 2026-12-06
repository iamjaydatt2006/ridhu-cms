<?php

declare(strict_types=1);

use App\Database;

/*
 * Composite indexes on `articles` for admin listing and type-filtered public feeds:
 *
 *   idx_articles_status_created  (status, created_at, id)      admin article list (eliminates full scan + filesort)
 *   idx_articles_type_status_pub (type, status, published_at, id)  video/live-blog queries without scanning all stories
 *
 * Additive and idempotent; nothing is dropped.
 */
return [
    'description' => 'Composite indexes for admin article listing and type-filtered queries',
    'up' => static function (): void {
        $have = static fn (string $name): bool => Database::select('SHOW INDEX FROM articles WHERE Key_name = :n', [':n' => $name]) !== [];
        if (!$have('idx_articles_status_created')) {
            Database::execute('ALTER TABLE articles ADD KEY idx_articles_status_created (status, created_at, id)');
        }
        if (!$have('idx_articles_type_status_pub')) {
            Database::execute('ALTER TABLE articles ADD KEY idx_articles_type_status_pub (type, status, published_at, id)');
        }
    },
];
