<?php

declare(strict_types=1);

use App\Database;

/*
 * Two composite indexes on `articles` for the queries that scanned the whole table on every category page and on the
 * authors page (measured on 21,000 stories: category story count 40 ms → 4 ms, authors list 77 ms → 29 ms, deep
 * category page 44 ms → 23 ms; the cost of those scans grows with the number of stories):
 *
 *   idx_cat_status_pub     (category_id, status, published_at)   stories of a category, newest first, counted
 *   idx_author_status_pub  (author_id, status, published_at)     published stories per author
 *
 * Additive and idempotent; nothing is dropped. Building an index reads the table once: seconds on 100,000 stories.
 */
return [
    'description' => 'Composite indexes for category and author story queries',
    'up' => static function (): void {
        $have = static fn (string $name): bool => Database::select('SHOW INDEX FROM articles WHERE Key_name = :n', [':n' => $name]) !== [];
        if (!$have('idx_cat_status_pub')) {
            Database::execute('ALTER TABLE articles ADD KEY idx_cat_status_pub (category_id, status, published_at)');
        }
        if (!$have('idx_author_status_pub')) {
            Database::execute('ALTER TABLE articles ADD KEY idx_author_status_pub (author_id, status, published_at)');
        }
    },
];
