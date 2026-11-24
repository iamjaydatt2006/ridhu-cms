<?php

declare(strict_types=1);

use App\Database;

/*
 * Pages as a full content type (Admin → Pages): status (draft, published, scheduled by a future published_at),
 * excerpt, featured image, SEO and social fields, canonical address, author, timestamps, a version for safe saving,
 * the editor mode the page was last edited in, and a flag for the built-in pages that have their own PHP file
 * (About, Contact, Privacy …), which stay published at their old address. Plus page_autosaves: each editor's private
 * working copy (autosave), which never changes the page until it is saved.
 *
 * Additive and idempotent: columns are added only when missing; existing pages keep their text and stay published.
 */
return [
    'description' => 'Pages: status, excerpt, image, SEO, author, timestamps, version, editor mode; page autosaves',
    'up' => static function (): void {
        $has = static fn (string $c): bool => (int) Database::scalar(
            'SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = \'pages\' AND column_name = :c', [':c' => $c]) > 0;
        $add = [
            'status'         => "VARCHAR(12) NOT NULL DEFAULT 'published' AFTER body",
            'excerpt'        => "VARCHAR(500) NOT NULL DEFAULT '' AFTER meta_desc",
            'featured_image' => 'VARCHAR(255) NULL',
            'image_alt'      => 'VARCHAR(255) NULL',
            'seo_title'      => 'VARCHAR(160) NULL',
            'canonical_url'  => 'VARCHAR(255) NULL',
            'robots'         => 'VARCHAR(20) NULL',
            'og_title'       => 'VARCHAR(160) NULL',
            'og_desc'        => 'VARCHAR(300) NULL',
            'og_image'       => 'VARCHAR(255) NULL',
            'author_id'      => 'BIGINT UNSIGNED NULL',
            'updated_by'     => 'BIGINT UNSIGNED NULL',
            'published_at'   => 'DATETIME NULL',
            'created_at'     => 'DATETIME NULL',
            'version'        => 'INT UNSIGNED NOT NULL DEFAULT 1',
            'editor_mode'    => "VARCHAR(8) NOT NULL DEFAULT 'visual'",
            'is_system'      => 'TINYINT(1) NOT NULL DEFAULT 0',
        ];
        foreach ($add as $col => $def) {
            if (!$has($col)) {
                Database::execute("ALTER TABLE pages ADD COLUMN `$col` $def");
            }
        }
        // the pages that existed before: published since they were last changed; the built-in ones are marked
        // (updated_at = updated_at: the column updates itself on every change; these pages were not edited)
        Database::execute("UPDATE pages SET published_at = COALESCE(published_at, updated_at, NOW()), created_at = COALESCE(created_at, updated_at, NOW()), updated_at = updated_at WHERE published_at IS NULL OR created_at IS NULL");
        Database::execute("UPDATE pages SET is_system = 1, updated_at = updated_at WHERE slug IN ('about-us', 'contact-us', 'advertise', 'privacy-policy', 'terms-of-use', 'cookie-policy', 'disclaimer')");
        if ((int) Database::scalar("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'pages' AND index_name = 'idx_pages_status'") === 0) {
            Database::execute('ALTER TABLE pages ADD KEY idx_pages_status (status, published_at)');
        }
        // the slug column was 100 characters; titles may be 160
        Database::execute('ALTER TABLE pages MODIFY slug VARCHAR(160) COLLATE utf8mb4_unicode_ci NOT NULL');

        Database::execute("CREATE TABLE IF NOT EXISTS page_autosaves (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            draft_key CHAR(32) NOT NULL,
            page_id INT UNSIGNED NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            base_version INT UNSIGNED NOT NULL DEFAULT 0,
            fields MEDIUMTEXT NOT NULL,
            fields_hash CHAR(40) NOT NULL,
            client_seq INT UNSIGNED NOT NULL DEFAULT 0,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY uq_page_autosave (draft_key, user_id),
            KEY idx_page_autosave_page (page_id, user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    },
];
