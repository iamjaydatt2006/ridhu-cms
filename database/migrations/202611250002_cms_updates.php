<?php

declare(strict_types=1);

use App\Database;

/*
 * History of CMS updates (Admin → Updates): one row per update attempt with its stages, backup, migration and
 * rollback results. Not part of database backups (App\Backup\Catalog::OWN_TABLES), so restoring the pre-update
 * backup after a failed update keeps the record of that failure.
 */
return [
    'description' => 'Update history table cms_updates',
    'up' => static function (): void {
        Database::execute("CREATE TABLE IF NOT EXISTS cms_updates (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            from_version VARCHAR(40) NOT NULL,
            to_version VARCHAR(40) NOT NULL,
            source VARCHAR(10) NOT NULL DEFAULT 'manual',
            initiated_by BIGINT UNSIGNED NULL,
            status VARCHAR(16) NOT NULL DEFAULT 'queued',
            stage VARCHAR(24) NOT NULL DEFAULT 'queued',
            progress TINYINT UNSIGNED NOT NULL DEFAULT 0,
            message VARCHAR(255) NULL,
            error TEXT NULL,
            failed_stage VARCHAR(24) NULL,
            backup_id INT UNSIGNED NULL,
            migration_status VARCHAR(16) NULL,
            rollback_status VARCHAR(16) NULL,
            report MEDIUMTEXT NULL,
            log MEDIUMTEXT NULL,
            created_at DATETIME NOT NULL,
            started_at DATETIME NULL,
            finished_at DATETIME NULL,
            heartbeat_at DATETIME NULL,
            KEY idx_updates_status (status, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    },
];
