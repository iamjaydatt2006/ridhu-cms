<?php

declare(strict_types=1);

use App\Database;

/*
 * Reliability layer (App\Jobs): a database-backed job queue with atomic claims, retries and a dead-letter state; one
 * row per cron tick (so a missed tick is visible and measurable); one row per external service with its circuit
 * breaker state.
 *
 * Additive and idempotent: three new tables, nothing existing is changed or removed.
 */
return [
    'description' => 'Job queue (atomic claims, retries, dead letter), cron tick log, service circuit breakers',
    'up' => static function (): void {
        Database::execute("CREATE TABLE IF NOT EXISTS jobs (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            type VARCHAR(60) NOT NULL,
            service VARCHAR(40) NOT NULL DEFAULT '',
            article_id BIGINT UNSIGNED NULL,
            idempotency_key VARCHAR(160) NULL,
            status VARCHAR(16) NOT NULL DEFAULT 'pending',
            payload MEDIUMTEXT NULL,
            result MEDIUMTEXT NULL,
            external_id VARCHAR(190) NULL,
            external_url VARCHAR(500) NULL,
            scheduled_at DATETIME NOT NULL,
            available_at DATETIME NOT NULL,
            first_started_at DATETIME NULL,
            started_at DATETIME NULL,
            completed_at DATETIME NULL,
            lease_expires_at DATETIME NULL,
            attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            max_attempts SMALLINT UNSIGNED NOT NULL DEFAULT 6,
            verify_first TINYINT(1) NOT NULL DEFAULT 0,
            last_error TEXT NULL,
            last_error_code VARCHAR(40) NULL,
            duration_ms INT UNSIGNED NULL,
            worker_id VARCHAR(64) NULL,
            missed_reason VARCHAR(255) NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY uq_jobs_idem (idempotency_key),
            KEY idx_jobs_claim (status, available_at),
            KEY idx_jobs_type (type, status),
            KEY idx_jobs_article (article_id),
            KEY idx_jobs_lease (status, lease_expires_at),
            KEY idx_jobs_done (status, completed_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // One line per attempt: what ran, how long, what the service answered. Pruned with the job.
        Database::execute("CREATE TABLE IF NOT EXISTS job_attempts (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            job_id BIGINT UNSIGNED NOT NULL,
            attempt SMALLINT UNSIGNED NOT NULL,
            worker_id VARCHAR(64) NULL,
            started_at DATETIME NOT NULL,
            duration_ms INT UNSIGNED NOT NULL DEFAULT 0,
            outcome VARCHAR(20) NOT NULL,
            error_code VARCHAR(40) NULL,
            message VARCHAR(500) NULL,
            KEY idx_ja_job (job_id, attempt),
            KEY idx_ja_time (started_at),
            CONSTRAINT fk_ja_job FOREIGN KEY (job_id) REFERENCES jobs (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        Database::execute("CREATE TABLE IF NOT EXISTS cron_ticks (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            source VARCHAR(8) NOT NULL DEFAULT 'cli',
            status VARCHAR(12) NOT NULL DEFAULT 'running',
            started_at DATETIME NOT NULL,
            finished_at DATETIME NULL,
            seconds DECIMAL(8,1) NULL,
            jobs_run SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            jobs_failed SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            overdue_at_start INT UNSIGNED NOT NULL DEFAULT 0,
            gap_seconds INT UNSIGNED NULL,
            missed TINYINT(1) NOT NULL DEFAULT 0,
            note VARCHAR(500) NULL,
            KEY idx_ct_started (started_at),
            KEY idx_ct_status (status, started_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        Database::execute("CREATE TABLE IF NOT EXISTS service_circuits (
            service VARCHAR(40) NOT NULL PRIMARY KEY,
            state VARCHAR(10) NOT NULL DEFAULT 'closed',
            failures SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            opened_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            open_until DATETIME NULL,
            last_error VARCHAR(300) NULL,
            last_success_at DATETIME NULL,
            updated_at DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    },
];
