<?php

declare(strict_types=1);

use App\Database;

/*
 * Covering index on `article_tag` for tag listings and counts:
 *
 *   idx_at_tag_article (tag_id, article_id)   tag pages are driven from article_tag (Articles::fromTag);
 *                                             the (tag_id)-only FK key forces a table lookup per row to read
 *                                             article_id, this key makes the scan index-only.
 *
 * Additive and idempotent; nothing is dropped.
 */
return [
    'description' => 'Covering index (tag_id, article_id) on article_tag for tag listings',
    'up' => static function (): void {
        if (Database::select("SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'article_tag' AND INDEX_NAME = 'idx_at_tag_article'") === []) {
            Database::execute('ALTER TABLE article_tag ADD KEY idx_at_tag_article (tag_id, article_id)');
        }
    },
];
