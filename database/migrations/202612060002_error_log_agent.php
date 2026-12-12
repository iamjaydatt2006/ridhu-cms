<?php

declare(strict_types=1);

use App\Database;

/*
 * Access errors (401, 403, 429) in the error log also keep the browser or robot name (cut to 120 characters) of their
 * latest occurrence, so an administrator can tell a scraper from Googlebot when a page answers 403.
 * Additive and idempotent.
 */
return [
    'description' => 'Error log: browser or robot name of access errors',
    'up' => static function (): void {
        if (Database::select("SHOW TABLES LIKE 'error_log_entries'") === []) {
            return;   // new installations no longer create the error log table
        }
        if (Database::select("SHOW COLUMNS FROM error_log_entries WHERE Field = 'last_agent'") === []) {
            Database::execute('ALTER TABLE error_log_entries ADD COLUMN last_agent VARCHAR(120) NULL AFTER last_ip');
        }
    },
];
