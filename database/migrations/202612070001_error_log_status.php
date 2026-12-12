<?php

declare(strict_types=1);

use App\Database;

/*
 * Error log entries say what an address answers NOW, not only what it answered when the error happened: a tag page
 * answers 404 while its only stories are drafts and 200 once one is published, so an old 404 row is not evidence that the
 * page is broken today.
 *
 *   kind          content | feed | sitemap | asset | scanner | admin | api | other (what kind of address it is)
 *   current_code  the status the address answered when it was last checked (or last served)
 *   checked_at    when that was
 *   resolved_at   when it last answered without an error (NULL while it still fails)
 *
 * Additive and idempotent: four NULL columns and one index; existing rows keep every value.
 */
return [
    'description' => 'Error log: kind of address, current status, last check, resolved time',
    'up' => static function (): void {
        if (Database::select("SHOW TABLES LIKE 'error_log_entries'") === []) {
            return;   // new installations no longer create the error log table
        }
        $have = static fn (string $c): bool => Database::select('SHOW COLUMNS FROM error_log_entries WHERE Field = :f', [':f' => $c]) !== [];
        foreach (['kind' => 'VARCHAR(12) NULL AFTER category', 'current_code' => 'SMALLINT UNSIGNED NULL', 'checked_at' => 'DATETIME NULL', 'resolved_at' => 'DATETIME NULL'] as $col => $def) {
            if (!$have($col)) {
                Database::execute("ALTER TABLE error_log_entries ADD COLUMN $col $def");
            }
        }
        if (Database::select("SHOW INDEX FROM error_log_entries WHERE Key_name = 'idx_err_resolved'") === []) {
            Database::execute('ALTER TABLE error_log_entries ADD KEY idx_err_resolved (resolved_at, last_seen)');
        }
    },
];
