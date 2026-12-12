<?php

declare(strict_types=1);

use App\Database;

/*
 * Error log entries (table error_log_entries, one row per distinct failing address) gain what an administrator needs to
 * tell a probe from a fault: a severity, the request id of the latest occurrence (the same id is in the response header
 * X-Request-Id and in the application log) and, for access and rate-limit errors only, the address that caused it.
 * Existing rows keep their values (severity "info", no request id, no address).
 *
 * Additive and idempotent. Nothing is converted, dropped or rewritten.
 */
return [
    'description' => 'Error log: severity, request id and source address of access errors',
    'up' => static function (): void {
        if (Database::select("SHOW TABLES LIKE 'error_log_entries'") === []) {
            return;   // new installations no longer create the error log table
        }
        $have = static fn (string $c): bool => Database::select('SHOW COLUMNS FROM error_log_entries WHERE Field = :f', [':f' => $c]) !== [];
        if (!$have('severity')) {
            Database::execute("ALTER TABLE error_log_entries ADD COLUMN severity VARCHAR(8) NOT NULL DEFAULT 'info' AFTER category");
        }
        if (!$have('request_id')) {
            Database::execute('ALTER TABLE error_log_entries ADD COLUMN request_id VARCHAR(32) NULL AFTER severity');
        }
        if (!$have('last_ip')) {
            Database::execute('ALTER TABLE error_log_entries ADD COLUMN last_ip VARCHAR(45) NULL AFTER request_id');
        }
        if (Database::select("SHOW INDEX FROM error_log_entries WHERE Key_name = 'idx_err_cat'") === []) {
            Database::execute('ALTER TABLE error_log_entries ADD KEY idx_err_cat (category, last_seen)');
        }
    },
];
