<?php

declare(strict_types=1);

namespace App\ArticleKit;

use App\Database;

/**
 * Tables of the article experience kit (idempotent, nothing dropped; run by App\Upgrade for installs and upgrades).
 *
 *   article_extras       one row per story that has kit data: per-story switches (JSON, absent key = site default),
 *                        key takeaways (JSON list) and whether an editor reviewed them, recorded audio URL, ad placements
 *                        switched off for this story
 *   article_corrections  the public corrections / clarifications / updates log of a story
 *   breaking_items       headlines for the breaking-news ticker with a time window and priority
 */
final class Schema
{
    public const VERSION = 'article_kit_v1';

    public static function ensure(): void
    {
        Database::execute(
            "CREATE TABLE IF NOT EXISTS article_extras (
                article_id BIGINT UNSIGNED NOT NULL,
                settings TEXT NULL,
                takeaways TEXT NULL,
                takeaways_reviewed TINYINT(1) NOT NULL DEFAULT 1,
                audio_url VARCHAR(255) NULL,
                ads_off_placements VARCHAR(500) NULL,
                updated_by BIGINT UNSIGNED NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (article_id),
                CONSTRAINT fk_ax_article FOREIGN KEY (article_id) REFERENCES articles (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        Database::execute(
            "CREATE TABLE IF NOT EXISTS article_corrections (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                article_id BIGINT UNSIGNED NOT NULL,
                kind ENUM('correction','clarification','update') NOT NULL DEFAULT 'update',
                title VARCHAR(200) NOT NULL,
                body TEXT NULL,
                occurred_at DATETIME NOT NULL,
                editor_id BIGINT UNSIGNED NULL,
                is_visible TINYINT(1) NOT NULL DEFAULT 1,
                created_by BIGINT UNSIGNED NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY idx_ac_article (article_id, is_visible, occurred_at),
                CONSTRAINT fk_ac_article FOREIGN KEY (article_id) REFERENCES articles (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        Database::execute(
            "CREATE TABLE IF NOT EXISTS breaking_items (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                headline VARCHAR(200) NOT NULL,
                url VARCHAR(500) NULL,
                priority SMALLINT NOT NULL DEFAULT 100,
                starts_at DATETIME NULL,
                ends_at DATETIME NULL,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                created_by BIGINT UNSIGNED NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY idx_bi_live (is_active, starts_at, ends_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }
}
