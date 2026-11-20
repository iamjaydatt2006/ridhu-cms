<?php

declare(strict_types=1);

namespace App\Collab;

use App\Database;

/**
 * Tables of the newsroom collaboration system (idempotent, nothing dropped; run once by App\Upgrade).
 *
 *   articles.version           document version, +1 on every saved change (optimistic concurrency: a save names the
 *                              version it started from and is never written over a newer one)
 *   article_authors            public credits: who is credited, with which role, in which order (the primary author
 *                              stays in articles.author_id, so every existing query keeps working)
 *   article_assignments        one assignment per story: reporter, editor, priority, deadline, instructions, status
 *   article_collaborators      internal team members of a story (additional contributors, editors, reviewers)
 *   article_presence           who has the story open right now (one row per browser tab, expires after 2 minutes)
 *   article_drafts             each person's autosaved working copy (recovery of unsaved work; never public)
 *   article_revisions          one row per saved version (who, when, what changed, words added / removed) with the
 *                              full tracked state of that version for viewing, comparing and restoring
 *   article_revision_fields    per revision and changed field: the previous and the new value
 *   article_comments           internal discussion: general and paragraph comments, suggested edits
 *   article_comment_replies    replies to an internal comment
 *   article_activity_logs      assignment, credit, comment, restore and conflict events (accountability)
 *   article_notifications      in-CMS notifications for staff (one per person and event, de-duplicated)
 *   collab_notification_prefs  per person and event: in the CMS, by email, browser push
 *   staff_push_subscriptions   browsers of staff members that accept push notifications
 * Approval steps are recorded in the existing article_events table (the workflow audit trail).
 */
final class Schema
{
    public const VERSION = 'collab_v1';

    private const T = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    public static function ensure(): void
    {
        if ((int) Database::scalar("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'articles' AND column_name = 'version'") === 0) {
            Database::execute('ALTER TABLE articles ADD COLUMN version INT UNSIGNED NOT NULL DEFAULT 1');
        }
        Database::execute("CREATE TABLE IF NOT EXISTS article_authors (
            article_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            role ENUM('lead','co_author','contributor','reporter','photographer','fact_checker','editor') NOT NULL DEFAULT 'lead',
            position SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            added_by BIGINT UNSIGNED NULL,
            added_at DATETIME NOT NULL,
            PRIMARY KEY (article_id, user_id),
            KEY idx_aa_user (user_id, article_id),
            CONSTRAINT fk_aa_article FOREIGN KEY (article_id) REFERENCES articles (id) ON DELETE CASCADE,
            CONSTRAINT fk_aa_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        )" . self::T);
        Database::execute("CREATE TABLE IF NOT EXISTS article_assignments (
            article_id BIGINT UNSIGNED NOT NULL,
            reporter_id BIGINT UNSIGNED NULL,
            editor_id BIGINT UNSIGNED NULL,
            priority ENUM('low','normal','high','urgent') NOT NULL DEFAULT 'normal',
            deadline DATETIME NULL,
            instructions TEXT NULL,
            status ENUM('assigned','in_progress','submitted','changes_requested','approved','published') NOT NULL DEFAULT 'assigned',
            deadline_alerted_at DATETIME NULL,
            created_by BIGINT UNSIGNED NULL,
            updated_by BIGINT UNSIGNED NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (article_id),
            KEY idx_as_reporter (reporter_id, status),
            KEY idx_as_editor (editor_id, status),
            KEY idx_as_deadline (status, deadline),
            CONSTRAINT fk_as_article FOREIGN KEY (article_id) REFERENCES articles (id) ON DELETE CASCADE,
            CONSTRAINT fk_as_reporter FOREIGN KEY (reporter_id) REFERENCES users (id) ON DELETE SET NULL,
            CONSTRAINT fk_as_editor FOREIGN KEY (editor_id) REFERENCES users (id) ON DELETE SET NULL
        )" . self::T);
        Database::execute("CREATE TABLE IF NOT EXISTS article_collaborators (
            article_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            role ENUM('contributor','editor','reviewer') NOT NULL DEFAULT 'contributor',
            added_by BIGINT UNSIGNED NULL,
            added_at DATETIME NOT NULL,
            PRIMARY KEY (article_id, user_id),
            KEY idx_ac_user (user_id, article_id),
            CONSTRAINT fk_acl_article FOREIGN KEY (article_id) REFERENCES articles (id) ON DELETE CASCADE,
            CONSTRAINT fk_acl_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        )" . self::T);
        Database::execute("CREATE TABLE IF NOT EXISTS article_presence (
            article_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            tab CHAR(16) NOT NULL,
            state ENUM('viewing','editing','reviewing') NOT NULL DEFAULT 'viewing',
            activity VARCHAR(80) NULL,
            base_version INT UNSIGNED NOT NULL DEFAULT 0,
            last_seen DATETIME NOT NULL,
            PRIMARY KEY (article_id, user_id, tab),
            KEY idx_pr_seen (article_id, last_seen),
            CONSTRAINT fk_pr_article FOREIGN KEY (article_id) REFERENCES articles (id) ON DELETE CASCADE,
            CONSTRAINT fk_pr_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        )" . self::T);
        Database::execute("CREATE TABLE IF NOT EXISTS article_drafts (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            article_id BIGINT UNSIGNED NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            base_version INT UNSIGNED NOT NULL DEFAULT 0,
            fields MEDIUMTEXT NOT NULL,
            fields_hash CHAR(40) NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_dr_user_article (user_id, article_id),
            KEY idx_dr_article (article_id),
            CONSTRAINT fk_dr_article FOREIGN KEY (article_id) REFERENCES articles (id) ON DELETE CASCADE,
            CONSTRAINT fk_dr_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        )" . self::T);
        Database::execute("CREATE TABLE IF NOT EXISTS article_revisions (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            article_id BIGINT UNSIGNED NOT NULL,
            version INT UNSIGNED NULL,
            base_version INT UNSIGNED NULL,
            kind ENUM('baseline','save','merge','restore','suggestion','bulk','conflict') NOT NULL DEFAULT 'save',
            user_id BIGINT UNSIGNED NULL,
            user_name VARCHAR(120) NOT NULL DEFAULT '',
            note VARCHAR(255) NULL,
            changed_fields VARCHAR(600) NOT NULL DEFAULT '',
            words_added INT UNSIGNED NOT NULL DEFAULT 0,
            words_removed INT UNSIGNED NOT NULL DEFAULT 0,
            snapshot MEDIUMTEXT NOT NULL,
            merge_state MEDIUMTEXT NULL,
            resolved_at DATETIME NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_rev_version (article_id, version),
            KEY idx_rev_time (article_id, created_at),
            KEY idx_rev_user (user_id, created_at),
            CONSTRAINT fk_rev_article FOREIGN KEY (article_id) REFERENCES articles (id) ON DELETE CASCADE,
            CONSTRAINT fk_rev_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL
        )" . self::T);
        Database::execute("CREATE TABLE IF NOT EXISTS article_revision_fields (
            revision_id BIGINT UNSIGNED NOT NULL,
            field VARCHAR(40) NOT NULL,
            old_value MEDIUMTEXT NULL,
            new_value MEDIUMTEXT NULL,
            PRIMARY KEY (revision_id, field),
            CONSTRAINT fk_rf_revision FOREIGN KEY (revision_id) REFERENCES article_revisions (id) ON DELETE CASCADE
        )" . self::T);
        Database::execute("CREATE TABLE IF NOT EXISTS article_comments (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            article_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED NULL,
            kind ENUM('comment','suggestion') NOT NULL DEFAULT 'comment',
            body TEXT NOT NULL,
            anchor_key CHAR(40) NULL,
            anchor_text VARCHAR(500) NULL,
            suggest_from TEXT NULL,
            suggest_to TEXT NULL,
            status ENUM('open','resolved','accepted','rejected') NOT NULL DEFAULT 'open',
            resolved_by BIGINT UNSIGNED NULL,
            resolved_at DATETIME NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY idx_cm_article (article_id, status, created_at),
            KEY idx_cm_user (user_id, created_at),
            CONSTRAINT fk_acm_article FOREIGN KEY (article_id) REFERENCES articles (id) ON DELETE CASCADE,
            CONSTRAINT fk_acm_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL
        )" . self::T);
        Database::execute("CREATE TABLE IF NOT EXISTS article_comment_replies (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            comment_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED NULL,
            body TEXT NOT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY idx_cr_comment (comment_id, created_at),
            CONSTRAINT fk_acr_comment FOREIGN KEY (comment_id) REFERENCES article_comments (id) ON DELETE CASCADE,
            CONSTRAINT fk_acr_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL
        )" . self::T);
        Database::execute("CREATE TABLE IF NOT EXISTS article_activity_logs (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            article_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED NULL,
            action VARCHAR(40) NOT NULL,
            detail VARCHAR(500) NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY idx_al_article (article_id, created_at),
            KEY idx_al_user (user_id, created_at),
            CONSTRAINT fk_aal_article FOREIGN KEY (article_id) REFERENCES articles (id) ON DELETE CASCADE,
            CONSTRAINT fk_aal_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL
        )" . self::T);
        Database::execute("CREATE TABLE IF NOT EXISTS article_notifications (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NOT NULL,
            article_id BIGINT UNSIGNED NULL,
            actor_id BIGINT UNSIGNED NULL,
            type VARCHAR(30) NOT NULL,
            title VARCHAR(200) NOT NULL,
            body VARCHAR(500) NULL,
            url VARCHAR(300) NULL,
            dedupe_key VARCHAR(120) NOT NULL,
            read_at DATETIME NULL,
            emailed_at DATETIME NULL,
            pushed_at DATETIME NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_nt_dedupe (user_id, dedupe_key),
            KEY idx_nt_user (user_id, read_at, created_at),
            CONSTRAINT fk_ant_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
            CONSTRAINT fk_ant_article FOREIGN KEY (article_id) REFERENCES articles (id) ON DELETE CASCADE,
            CONSTRAINT fk_ant_actor FOREIGN KEY (actor_id) REFERENCES users (id) ON DELETE SET NULL
        )" . self::T);
        Database::execute("CREATE TABLE IF NOT EXISTS collab_notification_prefs (
            user_id BIGINT UNSIGNED NOT NULL,
            event VARCHAR(30) NOT NULL,
            inapp TINYINT(1) NOT NULL DEFAULT 1,
            email TINYINT(1) NOT NULL DEFAULT 0,
            push TINYINT(1) NOT NULL DEFAULT 0,
            PRIMARY KEY (user_id, event),
            CONSTRAINT fk_cnp_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        )" . self::T);
        Database::execute("CREATE TABLE IF NOT EXISTS staff_push_subscriptions (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NOT NULL,
            endpoint_hash CHAR(64) NOT NULL,
            endpoint TEXT NOT NULL,
            p256dh VARCHAR(200) NOT NULL,
            auth VARCHAR(100) NOT NULL,
            ua VARCHAR(160) NULL,
            status ENUM('active','expired','invalid') NOT NULL DEFAULT 'active',
            created_at DATETIME NOT NULL,
            last_ok DATETIME NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_sp_endpoint (endpoint_hash),
            KEY idx_sp_user (user_id, status),
            CONSTRAINT fk_ssp_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        )" . self::T);

        // every existing story credits its current author as the lead author (nothing else changes)
        Database::execute(
            "INSERT IGNORE INTO article_authors (article_id, user_id, role, position, added_by, added_at)
             SELECT a.id, a.author_id, 'lead', 0, NULL, COALESCE(a.created_at, NOW()) FROM articles a"
        );
    }
}
