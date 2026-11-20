<?php

declare(strict_types=1);

namespace App\Integrations;

use App\Database;
use App\Settings;

/**
 * Tables and columns of Settings → Integrations & Monetization (idempotent; every step checks first, nothing is
 * dropped). Called from App\Upgrade::run(), so fresh installs and upgrades take the same path.
 *
 *   integration_snippets  custom code for <head>, after <body>, before </body>, with page / device / consent targeting
 *   integration_log       who changed what, with the state before and after (secrets removed), used for rollback
 *   advertisements        + ad_type, ad_client, ad_slot, ad_format, devices, priority, min_height, session_cap, updated_at
 *   articles.ads_off      no advertisements on this story
 */
final class Schema
{
    public const VERSION = 'integrations_v1';

    public static function ensure(): void
    {
        Database::execute(
            "CREATE TABLE IF NOT EXISTS integration_snippets (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                name VARCHAR(120) NOT NULL,
                description VARCHAR(255) NULL,
                code MEDIUMTEXT NOT NULL,
                placement ENUM('head','body_open','body_close') NOT NULL DEFAULT 'head',
                pages VARCHAR(120) NOT NULL DEFAULT 'all',
                article_ids VARCHAR(500) NULL,
                category_ids VARCHAR(500) NULL,
                devices VARCHAR(30) NOT NULL DEFAULT 'all',
                consent ENUM('necessary','analytics','advertising','functional') NOT NULL DEFAULT 'necessary',
                loading ENUM('as_is','async','defer') NOT NULL DEFAULT 'as_is',
                priority SMALLINT NOT NULL DEFAULT 100,
                is_active TINYINT(1) NOT NULL DEFAULT 0,
                version INT UNSIGNED NOT NULL DEFAULT 1,
                created_by BIGINT UNSIGNED NULL,
                updated_by BIGINT UNSIGNED NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY idx_is_place (is_active, placement, priority)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        Database::execute(
            "CREATE TABLE IF NOT EXISTS integration_log (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                user_id BIGINT UNSIGNED NULL,
                area VARCHAR(30) NOT NULL,
                ref_id BIGINT UNSIGNED NULL,
                action VARCHAR(30) NOT NULL,
                summary VARCHAR(255) NOT NULL,
                before_json MEDIUMTEXT NULL,
                after_json MEDIUMTEXT NULL,
                ip VARCHAR(45) NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY idx_il_area (area, ref_id),
                KEY idx_il_time (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $add = static function (string $table, string $col, string $ddl): void {
            if (!self::hasColumn($table, $col)) {
                Database::execute("ALTER TABLE {$table} ADD COLUMN {$col} {$ddl}");
            }
        };
        $add('advertisements', 'ad_type', "VARCHAR(12) NOT NULL DEFAULT 'image' AFTER title");
        $add('advertisements', 'ad_client', 'VARCHAR(40) NULL AFTER ad_type');
        $add('advertisements', 'ad_slot', 'VARCHAR(20) NULL AFTER ad_client');
        $add('advertisements', 'ad_format', "VARCHAR(20) NOT NULL DEFAULT 'auto' AFTER ad_slot");
        $add('advertisements', 'devices', "VARCHAR(30) NOT NULL DEFAULT 'all' AFTER target_url");
        $add('advertisements', 'priority', 'SMALLINT NOT NULL DEFAULT 100 AFTER devices');
        $add('advertisements', 'min_height', 'SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER priority');
        $add('advertisements', 'session_cap', 'SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER min_height');
        $add('advertisements', 'updated_at', 'DATETIME NULL AFTER created_at');
        $add('articles', 'ads_off', 'TINYINT(1) NOT NULL DEFAULT 0');
        // ads saved before: ad code = custom HTML, otherwise image
        Database::execute("UPDATE advertisements SET ad_type = 'html' WHERE ad_type = 'image' AND html_code IS NOT NULL AND html_code <> '' AND updated_at IS NULL");
        Database::execute('UPDATE advertisements SET updated_at = created_at WHERE updated_at IS NULL');
        // the GA4 tag stays on for sites that already had a Measurement ID
        if (Settings::raw('int_ga_on') === null) {
            Settings::set('int_ga_on', trim((string) (Settings::raw('ga_measurement_id') ?? '')) !== '' ? '1' : '0');
        }
    }

    private static function hasColumn(string $table, string $col): bool
    {
        return (bool) Database::scalar(
            'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c',
            [':t' => $table, ':c' => $col]
        );
    }
}
