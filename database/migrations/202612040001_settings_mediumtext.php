<?php

declare(strict_types=1);

use App\Database;

/*
 * settings.setting_value TEXT -> MEDIUMTEXT. TEXT holds 65,535 bytes; some settings are JSON documents that grow with
 * the site (the update check's copy of the GitHub release list, the Appearance draft, SEO reports). Once one passed
 * the limit, MySQL and MariaDB (strict mode) refused to save it and the update check failed with "Data too long for
 * column 'setting_value'".
 *
 * Widening only: no value changes, the column stays nullable, an index cannot exist on it (TEXT). Idempotent: it runs
 * only while the column is still TEXT / TINYTEXT. The same column type on MySQL 8.0+ and MariaDB 10.6+.
 */
return [
    'description' => 'Settings values up to 16 MB (MEDIUMTEXT): large JSON settings no longer fail to save',
    'up' => static function (): void {
        $type = strtolower((string) Database::scalar("SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'settings' AND COLUMN_NAME = 'setting_value'"));
        if (in_array($type, ['text', 'tinytext', 'varchar'], true)) {
            Database::execute('ALTER TABLE settings MODIFY setting_value MEDIUMTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL');
        }
    },
];
