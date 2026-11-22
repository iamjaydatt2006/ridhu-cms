<?php

declare(strict_types=1);

namespace App\Push;

use App\Database;
use App\Settings;

/**
 * Database tables of the push notification system. Created / upgraded once by App\Upgrade (flag push_v2), so fresh
 * installations and existing ones end with the same schema. Every step is idempotent (IF NOT EXISTS, column checks).
 *
 *   push_subscriptions       one row per browser subscription (endpoint and keys never leave the server)
 *   push_groups              subscriber groups; type 'topic' is reserved for reader-chosen topics later
 *   push_group_members       subscription ↔ group (primary key: no duplicate membership)
 *   push_templates           reusable notification templates with {placeholders}
 *   push_notifications       every notification: content, options, audience, schedule, status and counters
 *                            (dedupe_key UNIQUE: an article is queued at most once)
 *   push_deliveries          one row per notification × subscription (UNIQUE: never delivered twice), with the
 *                            push service's answer, retries and the click / shown receipts
 * Settings (push_*) stay in the settings table.
 */
final class Schema
{
    public const VERSION = 'push_v2';

    public static function ensure(): void
    {
        Database::execute("CREATE TABLE IF NOT EXISTS push_subscriptions (
            id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            endpoint_hash CHAR(64)     NOT NULL UNIQUE,
            endpoint      TEXT         NOT NULL,
            p256dh        VARCHAR(200) NOT NULL,
            auth          VARCHAR(100) NOT NULL,
            ua            VARCHAR(160) NULL,
            created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            last_ok       DATETIME     NULL,
            fails         TINYINT UNSIGNED NOT NULL DEFAULT 0
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $cols = array_column(Database::select('SHOW COLUMNS FROM push_subscriptions'), 'Field');
        $add = [
            'status'          => "VARCHAR(12) NOT NULL DEFAULT 'active'",          // active | unsubscribed | expired | invalid
            'browser'         => "VARCHAR(20) NOT NULL DEFAULT 'other'",
            'device'          => "VARCHAR(10) NOT NULL DEFAULT 'desktop'",         // desktop | mobile | tablet
            'os'              => "VARCHAR(20) NOT NULL DEFAULT 'other'",
            'service'         => "VARCHAR(12) NOT NULL DEFAULT 'other'",           // fcm | mozilla | apple | windows
            'lang'            => 'VARCHAR(12) NULL',
            'is_test'         => 'TINYINT(1) NOT NULL DEFAULT 0',
            'expires_at'      => 'DATETIME NULL',
            'last_seen'       => 'DATETIME NULL',
            'last_sent_at'    => 'DATETIME NULL',
            'last_status'     => 'VARCHAR(12) NULL',
            'last_code'       => 'SMALLINT NULL',
            'unsubscribed_at' => 'DATETIME NULL',
        ];
        foreach ($add as $c => $def) {
            if (!in_array($c, $cols, true)) {
                Database::execute("ALTER TABLE push_subscriptions ADD COLUMN `$c` $def");
            }
        }
        $idx = array_column(Database::select('SHOW INDEX FROM push_subscriptions'), 'Key_name');
        if (!in_array('idx_push_sub_status', $idx, true)) {
            Database::execute('ALTER TABLE push_subscriptions ADD KEY idx_push_sub_status (status, device, browser), ADD KEY idx_push_sub_created (created_at)');
        }
        // rows of the old version: classify them once from the stored user agent and push service
        foreach (Database::select("SELECT id, ua, endpoint FROM push_subscriptions WHERE service = 'other'") as $r) {
            $m = Subscribers::classify((string) $r['ua'], (string) $r['endpoint']);
            Database::execute('UPDATE push_subscriptions SET browser = :b, device = :d, os = :o, service = :s WHERE id = :i',
                [':b' => $m['browser'], ':d' => $m['device'], ':o' => $m['os'], ':s' => $m['service'], ':i' => $r['id']]);
        }

        Database::execute("CREATE TABLE IF NOT EXISTS push_groups (
            id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name        VARCHAR(80)  NOT NULL,
            slug        VARCHAR(80)  NOT NULL,
            type        VARCHAR(10)  NOT NULL DEFAULT 'group',
            description VARCHAR(255) NULL,
            created_at  DATETIME     NOT NULL,
            UNIQUE KEY uq_push_group_slug (slug)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        Database::execute("CREATE TABLE IF NOT EXISTS push_group_members (
            group_id        INT UNSIGNED NOT NULL,
            subscription_id INT UNSIGNED NOT NULL,
            added_at        DATETIME     NOT NULL,
            PRIMARY KEY (group_id, subscription_id),
            KEY idx_push_member_sub (subscription_id),
            CONSTRAINT fk_push_member_group FOREIGN KEY (group_id) REFERENCES push_groups (id) ON DELETE CASCADE,
            CONSTRAINT fk_push_member_sub FOREIGN KEY (subscription_id) REFERENCES push_subscriptions (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        Database::execute("CREATE TABLE IF NOT EXISTS push_templates (
            id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            kind       VARCHAR(20)  NOT NULL DEFAULT 'custom',
            name       VARCHAR(80)  NOT NULL,
            title      VARCHAR(200) NOT NULL,
            body       VARCHAR(500) NOT NULL DEFAULT '',
            icon       VARCHAR(500) NULL,
            badge      VARCHAR(500) NULL,
            image      VARCHAR(500) NULL,
            url        VARCHAR(500) NULL,
            actions    TEXT         NULL,
            options    TEXT         NULL,
            is_default TINYINT(1)   NOT NULL DEFAULT 0,
            created_at DATETIME     NOT NULL,
            updated_at DATETIME     NOT NULL,
            KEY idx_push_tpl_kind (kind, is_default)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        Database::execute("CREATE TABLE IF NOT EXISTS push_notifications (
            id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            source        VARCHAR(10)  NOT NULL DEFAULT 'manual',         -- manual | article | test
            status        VARCHAR(16)  NOT NULL DEFAULT 'draft',          -- draft | pending_approval | scheduled | queued | sending | sent | partial | failed | cancelled
            title         VARCHAR(200) NOT NULL,
            body          VARCHAR(500) NOT NULL DEFAULT '',
            icon          VARCHAR(500) NULL,
            badge         VARCHAR(500) NULL,
            image         VARCHAR(500) NULL,
            url           VARCHAR(500) NULL,
            actions       TEXT         NULL,
            options       TEXT         NULL,
            audience      TEXT         NULL,
            template_id   INT UNSIGNED NULL,
            article_id    BIGINT UNSIGNED NULL,
            dedupe_key    VARCHAR(80)  NULL,
            scheduled_at  DATETIME     NULL,
            started_at    DATETIME     NULL,
            sent_at       DATETIME     NULL,
            locked_until  DATETIME     NULL,
            total         INT UNSIGNED NOT NULL DEFAULT 0,
            delivered     INT UNSIGNED NOT NULL DEFAULT 0,
            failed        INT UNSIGNED NOT NULL DEFAULT 0,
            expired       INT UNSIGNED NOT NULL DEFAULT 0,
            shown         INT UNSIGNED NOT NULL DEFAULT 0,
            clicks        INT UNSIGNED NOT NULL DEFAULT 0,
            last_error    VARCHAR(255) NULL,
            created_by    BIGINT UNSIGNED NULL,
            approved_by   BIGINT UNSIGNED NULL,
            created_at    DATETIME     NOT NULL,
            updated_at    DATETIME     NOT NULL,
            UNIQUE KEY uq_push_dedupe (dedupe_key),
            KEY idx_push_status (status, scheduled_at),
            KEY idx_push_created (created_at),
            KEY idx_push_article (article_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        Database::execute("CREATE TABLE IF NOT EXISTS push_deliveries (
            id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            notification_id INT UNSIGNED NOT NULL,
            subscription_id INT UNSIGNED NOT NULL,
            status          VARCHAR(10)  NOT NULL DEFAULT 'pending',     -- pending | sent | failed | expired | skipped
            attempts        TINYINT UNSIGNED NOT NULL DEFAULT 0,
            next_attempt_at DATETIME     NULL,
            http_code       SMALLINT     NULL,
            error           VARCHAR(200) NULL,
            sent_at         DATETIME     NULL,
            shown_at        DATETIME     NULL,
            clicked_at      DATETIME     NULL,
            created_at      DATETIME     NOT NULL,
            UNIQUE KEY uq_push_delivery (notification_id, subscription_id),
            KEY idx_push_delivery_queue (notification_id, status, next_attempt_at),
            KEY idx_push_delivery_sub (subscription_id, created_at),
            CONSTRAINT fk_push_delivery_notification FOREIGN KEY (notification_id) REFERENCES push_notifications (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // articles: push_sent_at (already queued, never twice), per-story choice and optional custom text
        $acols = array_column(Database::select("SHOW COLUMNS FROM articles WHERE Field LIKE 'push_%'"), 'Field');
        if (!in_array('push_sent_at', $acols, true)) {
            Database::execute('ALTER TABLE articles ADD COLUMN push_sent_at DATETIME NULL DEFAULT NULL');
        }
        if (!in_array('push_option', $acols, true)) {
            Database::execute("ALTER TABLE articles ADD COLUMN push_option VARCHAR(8) NOT NULL DEFAULT 'default', ADD COLUMN push_title VARCHAR(200) NULL, ADD COLUMN push_body VARCHAR(500) NULL");
        }

        Templates::seedDefaults();
        Settings::set(self::VERSION, date('c'));
    }

    /** Make sure the schema exists (cheap after the first time: one settings lookup). */
    public static function ready(): void
    {
        if (Settings::get(self::VERSION) === null) {
            self::ensure();
        }
    }
}
