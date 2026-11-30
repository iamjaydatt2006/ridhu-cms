<?php

declare(strict_types=1);

use App\Database;

/*
 * Closed draft keys of new stories (src/Collab/Drafts.php). When a new story's autosaved working copy is saved as a
 * story or discarded, its key is recorded here, so an autosave that arrives late (sent while the page was closing, or
 * from another tab) can never bring the copy back as a stale "unsaved new story".
 *
 * Additive and idempotent: one new table, nothing else changes.
 */
return [
    'description' => 'Autosave: closed draft keys of new stories (no stale or duplicate unsaved stories)',
    'up' => static function (): void {
        Database::execute("CREATE TABLE IF NOT EXISTS article_draft_closed (
            user_id BIGINT UNSIGNED NOT NULL,
            draft_key CHAR(32) NOT NULL,
            reason VARCHAR(12) NOT NULL DEFAULT 'saved',
            article_id BIGINT UNSIGNED NULL,
            closed_at DATETIME NOT NULL,
            PRIMARY KEY (user_id, draft_key),
            KEY idx_dcl_time (closed_at),
            CONSTRAINT fk_dcl_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
            CONSTRAINT fk_dcl_article FOREIGN KEY (article_id) REFERENCES articles (id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    },
];
