<?php

declare(strict_types=1);

use App\Database;

/*
 * Password recovery by email (App\PasswordReset, admin/forgot-password.php): one row per reset link. Only the SHA-256
 * of the link's token is stored (a database dump cannot be used to reset a password); a link works once, for one
 * hour, and every link of an account stops working when its password is changed.
 *
 * Additive and idempotent: one new table, nothing else changes.
 */
return [
    'description' => 'Password recovery: single-use, expiring reset links (token hashes only)',
    'up' => static function (): void {
        Database::execute("CREATE TABLE IF NOT EXISTS password_resets (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            user_id BIGINT UNSIGNED NOT NULL,
            token_hash CHAR(64) NOT NULL,
            ip VARCHAR(45) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL,
            expires_at DATETIME NOT NULL,
            used_at DATETIME NULL,
            UNIQUE KEY uq_pwr_token (token_hash),
            KEY idx_pwr_user (user_id, created_at),
            KEY idx_pwr_ip (ip, created_at),
            CONSTRAINT fk_pwr_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    },
];
