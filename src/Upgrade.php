<?php

declare(strict_types=1);

namespace App;

/**
 * One-time data fixes applied to an existing database on the first request after
 * deploy. Each step is guarded by a settings flag so it runs exactly once.
 */
final class Upgrade
{
    /**
     * Steps that rebrand or fill the database with the bundled demo site (Blue Tick News and the earlier demo
     * brands: seeded stories, house ads, menus, colours, categories) run only on demo installs: profile "demo",
     * or an installation made before profiles existed that still carries the demo name. A real site (its own name
     * in Settings) or a clean install (install_profile = clean, set by install.sql) gets the schema steps only, so
     * an update never rewrites its stories, categories, ads or identity.
     */
    private static function demoSite(): bool
    {
        $profile = (string) (Settings::raw('install_profile') ?? '');
        if ($profile !== '') {
            return $profile === 'demo';
        }
        // Installed before profiles existed: a demo only while it still carries the demo name. An empty name is not
        // enough (a real site may never have saved one), so its stories, categories and ads are never rewritten.
        $name = trim((string) (Settings::raw('site_name') ?? ''));
        return $name !== '' && $name === Settings::brand('site_name');
    }

    /** Steps that failed during this run (logged; retried on the next request). */
    private static int $failures = 0;

    /** @var array{ok:bool,applied:list<string>,failed:?string,error:string}|null result of the migrations in the last run() */
    private static ?array $migrations = null;

    /**
     * What the last run() in this process did (the updater reads it after running the new version's upgrade).
     * @return array{ran:bool,failures:int,migrations:?array}
     */
    public static function lastRun(): array
    {
        return ['ran' => self::$migrations !== null, 'failures' => self::$failures, 'migrations' => self::$migrations];
    }

    /**
     * Bring the database up to this version. Called on every request (includes/bootstrap.php) and after a restore.
     *
     *  - Fast path: when the last complete run was made by this exact code (version + this file's size and time),
     *    nothing is checked again.
     *  - One request at a time: a MySQL named lock (GET_LOCK) makes concurrent first requests after an update wait
     *    their turn instead of running the same steps twice; a request that cannot get it serves the page as is.
     *  - Every step is flag-guarded and has its own try/catch: a failing step is logged and retried later, it never
     *    stops the steps after it. Only a run without failures records the fast-path signature.
     */
    public static function run(bool $force = false): void
    {
        // the signature also covers the migration files, so a new migration runs on the next request even without a
        // new version number
        $sig = Cms::VERSION . '|' . (int) @filesize(__FILE__) . '|' . (int) @filemtime(__FILE__)
            . '|' . substr(sha1(implode(',', array_map('basename', glob(APP_ROOT . Migrations::DIR . '/*.php') ?: []))), 0, 12);
        if (!$force && Settings::raw('upgrade_signature') === $sig) {
            return;
        }
        $lock = 'ridhu-upgrade:' . substr(md5((string) config('db.name', '')), 0, 12);
        try {
            if ((int) Database::scalar('SELECT GET_LOCK(:l, 10)', [':l' => $lock]) !== 1) {
                return;                                           // another request is migrating right now
            }
        } catch (\Throwable $e) {
            error_log('[Upgrade] lock: ' . $e->getMessage());
            return;
        }
        try {
            Settings::flush();                                    // flags written by the request that held the lock
            if (!$force && Settings::raw('upgrade_signature') === $sig) {
                return;
            }
            self::$failures = 0;
            // New code on disk (a ZIP extracted over the site, FTP, cPanel deployment): PHP's opcode cache may still
            // hold some of the old files for a few seconds or, on hosts that do not check timestamps, until a
            // restart, so old and new classes would mix (HTTP 500 such as "Call to undefined method"). Clear it once
            // per new code signature; the in-app updater already does this itself.
            if (Settings::raw('opcache_reset_signature') !== $sig && Hosting::canCall('opcache_reset') && function_exists('opcache_get_status')
                && is_array($st = @opcache_get_status(false)) && !empty($st['opcache_enabled'])) {
                @opcache_reset();
                Settings::set('opcache_reset_signature', $sig);
            }
            self::steps();
            try {
                self::$migrations = Migrations::run();            // database/migrations/*.php, after the flag-guarded baseline
                if (!self::$migrations['ok']) {
                    self::$failures++;
                }
            } catch (\Throwable $e) {
                self::$migrations = ['ok' => false, 'applied' => [], 'failed' => '(runner)', 'error' => $e->getMessage()];
                self::failed('migrations', $e);
            }
            PageCache::flush('upgrade');                                   // pages cached by the previous code are not shown by the new one
            if (self::$failures === 0 && Settings::get('integrity_keys_2026_11') !== null) {
                Settings::set('upgrade_signature', $sig);
            }
        } finally {
            try { Database::scalar('SELECT RELEASE_LOCK(:l)', [':l' => $lock]); } catch (\Throwable) { }
        }
    }

    private static function failed(string $step, \Throwable $e): void
    {
        self::$failures++;
        error_log('[Upgrade] step ' . $step . ' failed (retried on the next request): ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    }

    private static function steps(): void
    {
        try {
            if (Settings::get('site_icon_v1') === null) {
                // an icon uploaded with the old single "Favicon" field becomes a generated icon set (all sizes)
                Settings::set('site_icon_v1', date('c'));
                try { SiteIcon::migrateLegacy(); } catch (\Throwable $e) { error_log('[site-icon] migration: ' . $e->getMessage()); }
            }
        } catch (\Throwable $e) {
            self::failed('site_icon_v1', $e);
        }
        try {
            if (Settings::get('typography_v2') === null) {
                // Montserrat (interface) + Faustina (editorial) replace Inter as the default pair; a site that kept the
                // old default (Inter for both) moves to the new pair, any other font chosen in Appearance stays.
                $b = (string) (Settings::raw('ap_font_body') ?? '');
                $h = (string) (Settings::raw('ap_font_heading') ?? '');
                if (in_array($b, ['', 'inter'], true) && in_array($h, ['', 'inter'], true)) {
                    Settings::set('ap_font_body', 'montserrat');
                    Settings::set('ap_font_heading', 'faustina');
                }
                Settings::set('typography_v2', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('typography_v2', $e);
        }
        try {
            if (Settings::get('org_address_v1') === null) {
                // Organization address fields (Site Settings): the structured data used to print addressCountry "IN"
                // for every one-line office address. That country becomes a saved, editable setting, so the published
                // data does not change on upgrade. Only when an address exists and no country was ever saved.
                if (trim((string) Settings::get('contact_address', '')) !== '' && Settings::raw('contact_country') === null) {
                    Settings::set('contact_country', 'IN');
                }
                Settings::set('org_address_v1', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('org_address_v1', $e);
        }
        try {
            if (Settings::get('bulk_v1') === null) {
                // Bulk actions: one job per bulk request, one item per selected record (UNIQUE: never processed twice)
                Database::execute("CREATE TABLE IF NOT EXISTS bulk_jobs (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    resource VARCHAR(30) NOT NULL,
                    action VARCHAR(30) NOT NULL,
                    params TEXT NULL,
                    status VARCHAR(12) NOT NULL DEFAULT 'pending',
                    total INT UNSIGNED NOT NULL DEFAULT 0,
                    done INT UNSIGNED NOT NULL DEFAULT 0,
                    ok INT UNSIGNED NOT NULL DEFAULT 0,
                    failed INT UNSIGNED NOT NULL DEFAULT 0,
                    skipped INT UNSIGNED NOT NULL DEFAULT 0,
                    retry_of INT UNSIGNED NULL,
                    created_by BIGINT UNSIGNED NULL,
                    created_at DATETIME NOT NULL,
                    finished_at DATETIME NULL,
                    KEY idx_bulk_user (created_by, created_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                Database::execute("CREATE TABLE IF NOT EXISTS bulk_job_items (
                    job_id INT UNSIGNED NOT NULL,
                    record_id BIGINT UNSIGNED NOT NULL,
                    seq INT UNSIGNED NOT NULL,
                    status VARCHAR(10) NOT NULL DEFAULT 'pending',
                    message VARCHAR(255) NULL,
                    PRIMARY KEY (job_id, record_id),
                    KEY idx_bulk_item (job_id, status, seq),
                    CONSTRAINT fk_bulk_item_job FOREIGN KEY (job_id) REFERENCES bulk_jobs (id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                // per-story switch for reader comments (the site-wide switch stays in Comment settings)
                if ((int) Database::scalar("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'articles' AND column_name = 'comments_closed'") === 0) {
                    Database::execute('ALTER TABLE articles ADD COLUMN comments_closed TINYINT(1) NOT NULL DEFAULT 0 AFTER comment_count');
                }
                Settings::set('bulk_v1', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('bulk_v1', $e);
        }
        try {
            if (Settings::get('backup_v1') === null) {
                // Backup & Restore: backup history and restore jobs (these two tables are never part of a backup)
                Database::execute("CREATE TABLE IF NOT EXISTS backups (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    uid CHAR(16) NOT NULL,
                    name VARCHAR(120) NOT NULL,
                    type VARCHAR(20) NOT NULL,
                    status VARCHAR(20) NOT NULL,
                    stage VARCHAR(20) NOT NULL DEFAULT 'queued',
                    progress TINYINT UNSIGNED NOT NULL DEFAULT 0,
                    message VARCHAR(255) NULL,
                    error TEXT NULL,
                    file CHAR(36) NULL,
                    bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
                    db_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
                    files_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
                    files_count INT UNSIGNED NOT NULL DEFAULT 0,
                    tables_count INT UNSIGNED NOT NULL DEFAULT 0,
                    rows_count BIGINT UNSIGNED NOT NULL DEFAULT 0,
                    encrypted TINYINT(1) NOT NULL DEFAULT 0,
                    verify_status VARCHAR(12) NOT NULL DEFAULT 'unverified',
                    verified_at DATETIME NULL,
                    manifest MEDIUMTEXT NULL,
                    created_by BIGINT UNSIGNED NULL,
                    created_at DATETIME NOT NULL,
                    started_at DATETIME NULL,
                    finished_at DATETIME NULL,
                    heartbeat_at DATETIME NULL,
                    UNIQUE KEY uq_backup_uid (uid),
                    KEY idx_backup_status (status, created_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                Database::execute("CREATE TABLE IF NOT EXISTS backup_restores (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    backup_id INT UNSIGNED NULL,
                    backup_name VARCHAR(120) NOT NULL,
                    status VARCHAR(20) NOT NULL,
                    stage VARCHAR(20) NOT NULL DEFAULT 'queued',
                    progress TINYINT UNSIGNED NOT NULL DEFAULT 0,
                    message VARCHAR(255) NULL,
                    error TEXT NULL,
                    log MEDIUMTEXT NULL,
                    snapshot_id INT UNSIGNED NULL,
                    created_by BIGINT UNSIGNED NULL,
                    created_at DATETIME NOT NULL,
                    finished_at DATETIME NULL,
                    heartbeat_at DATETIME NULL,
                    KEY idx_restore_status (status, created_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                Settings::set('backup_v1', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('backup_v1', $e);
        }
        try {
            if (Settings::get('backup_v2') === null) {
                // Backup & Restore v2: what a backup contains (scope), the verification report, which parts a restore
                // replaced, and the stage a failed restore stopped at (columns of the backup system's own tables only)
                $col = static function (string $t, string $c, string $ddl): void {
                    if ((int) Database::scalar('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = :t AND column_name = :c', [':t' => $t, ':c' => $c]) === 0) {
                        Database::execute("ALTER TABLE $t ADD COLUMN $ddl");
                    }
                };
                $col('backups', 'scope', "scope VARCHAR(80) NOT NULL DEFAULT 'database,uploads,media-trash,configuration' AFTER type");
                $col('backups', 'verify_report', 'verify_report MEDIUMTEXT NULL AFTER verified_at');
                $col('backup_restores', 'parts', 'parts VARCHAR(160) NULL AFTER backup_name');
                $col('backup_restores', 'failed_stage', 'failed_stage VARCHAR(20) NULL AFTER stage');
                $col('backup_restores', 'report', 'report MEDIUMTEXT NULL AFTER log');
                Settings::set('backup_v2', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('backup_v2', $e);
        }
        try {
            if (PHP_SAPI === 'cli' || !Backup\Lock::active()) {
                Backup\Scheduler::beforeUpdate();   // a full backup before a new CMS version migrates the database
            }
        } catch (\Throwable $e) {
            self::failed('seed web stories', $e);
        }
        try {
            if (Settings::get('deny_files_v2') === null) {
                // the deny files of private folders written by older versions ("Deny from all" outside <IfModule>)
                // answer 500 on Apache 2.4 without mod_access_compat: rewritten with both syntaxes guarded
                foreach (['/storage/backups', '/storage/updates', '/storage/sessions', '/storage/media-trash', '/storage/media-private', '/storage/bin'] as $d) {
                    Hosting::protectDir(APP_ROOT . $d);
                }
                Settings::set('deny_files_v2', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('deny_files_v2', $e);
        }
        try {
            if (!is_file(APP_ROOT . '/errors/500.html')) {
                ErrorPages::writeStatic();   // generated from this site's identity (not shipped in the repository)
            }
        } catch (\Throwable $e) {
            self::failed('seed web stories', $e);
        }
        try {
            if (Settings::get(Push\Schema::VERSION) === null) {
                // Push notifications: subscriptions (classified), groups, templates, notifications and delivery logs
                Push\Schema::ensure();
            }
        } catch (\Throwable $e) {
            self::failed('Push\Schema::VERSION', $e);
        }
        try {
            if (Settings::get('analyzer_v1') === null) {
                // SEO Analyzer reports: scores and findings only (no copy of the page)
                Database::execute("CREATE TABLE IF NOT EXISTS seo_reports (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    kind VARCHAR(10) NOT NULL,
                    target VARCHAR(500) NOT NULL,
                    article_id BIGINT UNSIGNED NULL,
                    keyword VARCHAR(160) NULL,
                    score TINYINT UNSIGNED NULL,
                    ai_score TINYINT UNSIGNED NULL,
                    categories TEXT NOT NULL,
                    counts VARCHAR(255) NOT NULL,
                    issues MEDIUMTEXT NOT NULL,
                    version VARCHAR(20) NOT NULL,
                    user_id BIGINT UNSIGNED NULL,
                    created_at DATETIME NOT NULL,
                    KEY idx_sr_target (target(191), created_at),
                    KEY idx_sr_article (article_id, created_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                Settings::set('analyzer_v1', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('analyzer_v1', $e);
        }
        try {
            if (Settings::get('seo_v2') === null) {
                // author authority fields (Person schema knowsAbout / sameAs, public profile) and the redirect manager
                foreach (['expertise' => 'VARCHAR(255) NULL', 'website' => 'VARCHAR(255) NULL', 'social_linkedin' => 'VARCHAR(255) NULL',
                          'social_instagram' => 'VARCHAR(255) NULL', 'social_youtube' => 'VARCHAR(255) NULL'] as $col => $def) {
                    if (!self::hasColumn('users', $col)) {
                        Database::execute("ALTER TABLE users ADD COLUMN `$col` $def");
                    }
                }
                if (!self::hasColumn('articles', 'schema_type')) {
                    Database::execute("ALTER TABLE articles ADD COLUMN schema_type VARCHAR(30) NULL");   // NULL = NewsArticle
                }
                Database::execute("CREATE TABLE IF NOT EXISTS redirects (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    from_path VARCHAR(255) NOT NULL,
                    to_url VARCHAR(500) NOT NULL,
                    code SMALLINT UNSIGNED NOT NULL DEFAULT 301,
                    note VARCHAR(255) NULL,
                    hits INT UNSIGNED NOT NULL DEFAULT 0,
                    last_hit DATETIME NULL,
                    is_active TINYINT(1) NOT NULL DEFAULT 1,
                    created_by BIGINT UNSIGNED NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME NULL,
                    UNIQUE KEY uq_redirect_from (from_path)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                Settings::set('seo_v2', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('seo_v2', $e);
        }
        try {
            if (Settings::get('taxonomy_v1') === null) {
                // old category / tag addresses → the current one (renames and tag merges answer 301)
                Database::execute("CREATE TABLE IF NOT EXISTS taxonomy_redirects (
                    type ENUM('category','tag') NOT NULL,
                    old_slug VARCHAR(160) NOT NULL,
                    target_id BIGINT UNSIGNED NOT NULL,
                    created_at DATETIME NOT NULL,
                    PRIMARY KEY (type, old_slug),
                    KEY idx_tr_target (type, target_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                Settings::set('taxonomy_v1', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('taxonomy_v1', $e);
        }
        try {
            if (Settings::get('media_v2') === null) {
                self::mediaV2();
                Settings::set('media_v2', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('media_v2', $e);
        }
        try {
            if (Settings::get('stories_v3') === null) {
                foreach (['tags' => 'VARCHAR(255) NULL', 'content_hash' => 'CHAR(40) NULL', 'report' => 'MEDIUMTEXT NULL', 'report_at' => 'DATETIME NULL'] as $col => $def) {
                    if (!self::hasColumn('web_stories', $col)) {
                        Database::execute("ALTER TABLE web_stories ADD COLUMN `$col` $def");
                    }
                }
                Database::execute(
                    "CREATE TABLE IF NOT EXISTS story_redirects (
                        old_slug VARCHAR(220) NOT NULL,
                        story_id BIGINT UNSIGNED NOT NULL,
                        created_at DATETIME NOT NULL,
                        PRIMARY KEY (old_slug),
                        KEY idx_sr_story (story_id)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                );
                Settings::set('stories_v3', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('stories_v3', $e);
        }
        try {
            if (Settings::get('stories_v2') === null) {
                self::storiesV2();
                Settings::set('stories_v2', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('stories_v2', $e);
        }
        try {
            if (Settings::get('live_v1') === null) {
                Database::execute(
                    "CREATE TABLE IF NOT EXISTS live_blogs (
                        article_id BIGINT UNSIGNED NOT NULL,
                        coverage_start DATETIME NULL,
                        coverage_end_expected DATETIME NULL,
                        coverage_end DATETIME NULL,
                        state ENUM('upcoming','live','paused','ended') NOT NULL DEFAULT 'upcoming',
                        refresh_seconds SMALLINT UNSIGNED NULL,
                        location VARCHAR(120) NULL,
                        language VARCHAR(12) NULL,
                        team VARCHAR(255) NULL,
                        related VARCHAR(255) NULL,
                        show_badge TINYINT(1) NOT NULL DEFAULT 1,
                        rev INT UNSIGNED NOT NULL DEFAULT 0,
                        updated_at DATETIME NULL,
                        PRIMARY KEY (article_id),
                        CONSTRAINT fk_lb_article FOREIGN KEY (article_id) REFERENCES articles (id) ON DELETE CASCADE
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                );
                Database::execute(
                    "CREATE TABLE IF NOT EXISTS live_updates (
                        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                        article_id BIGINT UNSIGNED NOT NULL,
                        author_id BIGINT UNSIGNED NULL,
                        edited_by BIGINT UNSIGNED NULL,
                        type VARCHAR(20) NOT NULL DEFAULT 'latest',
                        heading VARCHAR(200) NULL,
                        body MEDIUMTEXT NOT NULL,
                        image VARCHAR(255) NULL,
                        image_alt VARCHAR(255) NULL,
                        image_caption VARCHAR(255) NULL,
                        image_credit VARCHAR(160) NULL,
                        video_url VARCHAR(255) NULL,
                        source_url VARCHAR(255) NULL,
                        source_label VARCHAR(120) NULL,
                        is_important TINYINT(1) NOT NULL DEFAULT 0,
                        is_pinned TINYINT(1) NOT NULL DEFAULT 0,
                        status ENUM('draft','pending','scheduled','published','deleted') NOT NULL DEFAULT 'draft',
                        scheduled_for DATETIME NULL,
                        published_at DATETIME NULL,
                        modified_at DATETIME NULL,
                        rev INT UNSIGNED NOT NULL DEFAULT 0,
                        created_at DATETIME NOT NULL,
                        PRIMARY KEY (id),
                        KEY idx_lu_feed (article_id, status, is_pinned, published_at),
                        KEY idx_lu_rev (article_id, rev),
                        KEY idx_lu_sched (status, scheduled_for),
                        CONSTRAINT fk_lu_article FOREIGN KEY (article_id) REFERENCES articles (id) ON DELETE CASCADE,
                        CONSTRAINT fk_lu_author FOREIGN KEY (author_id) REFERENCES users (id) ON DELETE SET NULL
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                );
                Settings::set('live_v1', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('live_v1', $e);
        }
        try {
            if (Settings::get(ArticleKit\Schema::VERSION) === null) {
                ArticleKit\Schema::ensure();           // Settings → Article Experience
                Settings::set(ArticleKit\Schema::VERSION, date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('ArticleKit\Schema::VERSION', $e);
        }
        try {
            if (Settings::get(Collab\Schema::VERSION) === null) {
                Collab\Schema::ensure();                // newsroom collaboration: credits, versions, revisions, comments, assignments
                Settings::set(Collab\Schema::VERSION, date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('Collab\Schema::VERSION', $e);
        }
        try {
            if (Settings::get('authors_v1') === null && Settings::get(Collab\Schema::VERSION) !== null) {
                Authors::migrate();                     // public author profiles: address, visibility, redirects (columns added only)
                Settings::set('authors_v1', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('authors_v1', $e);
        }
        try {
            if (Settings::get(Collab\Schema::AUTOSAVE_VERSION) === null && Settings::get(Collab\Schema::VERSION) !== null) {
                Collab\Schema::ensureAutosave();        // autosave v2: draft keys, request order, checkpoints (columns added only)
                Settings::set(Collab\Schema::AUTOSAVE_VERSION, date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('Collab\Schema::AUTOSAVE_VERSION', $e);
        }
        try {
            if (Settings::get(Integrations\Schema::VERSION) === null) {
                Integrations\Schema::ensure();          // Settings → Integrations & Monetization
                Settings::set(Integrations\Schema::VERSION, date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('Integrations\Schema::VERSION', $e);
        }
        try {
            if (Settings::get('live_v2') === null) {
                self::liveV2();
                Settings::set('live_v2', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('live_v2', $e);
        }
        try {
            if (Settings::get(EditorialTeams::VERSION) === null) {
                // Editorial teams as their own records (were user ids in live_blogs.team; that column is left as it was)
                EditorialTeams::ensure();
                Settings::set(EditorialTeams::VERSION, date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('EditorialTeams::VERSION', $e);
        }
        try {
            if (Settings::get('live_routes_v1') === null) {
                // /live/{slug}: the live blog slugs are read on every request (live_slugs()), by type
                if ((int) Database::scalar("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'articles' AND column_name = 'type' AND seq_in_index = 1") === 0) {
                    Database::execute('ALTER TABLE articles ADD INDEX idx_art_type (type, status)');
                }
                Settings::set('live_routes_v1', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('live_routes_v1', $e);
        }
        try {
            if (Settings::get('errors_v1') === null) {
                Database::execute(
                    "CREATE TABLE IF NOT EXISTS error_log_entries (
                        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                        code SMALLINT UNSIGNED NOT NULL,
                        method VARCHAR(8) NOT NULL,
                        url VARCHAR(500) NOT NULL,
                        url_hash CHAR(40) NOT NULL,
                        referrer VARCHAR(500) NULL,
                        category VARCHAR(20) NOT NULL,
                        occurrences INT UNSIGNED NOT NULL DEFAULT 1,
                        first_seen DATETIME NOT NULL,
                        last_seen DATETIME NOT NULL,
                        PRIMARY KEY (id),
                        UNIQUE KEY uq_err (url_hash),
                        KEY idx_err_code (code, last_seen),
                        KEY idx_err_seen (last_seen)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                );
                Database::execute(
                    "CREATE TABLE IF NOT EXISTS gone_urls (
                        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                        path VARCHAR(500) NOT NULL,
                        path_hash CHAR(40) NOT NULL,
                        reason VARCHAR(120) NULL,
                        created_at DATETIME NOT NULL,
                        PRIMARY KEY (id),
                        UNIQUE KEY uq_gone (path_hash)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                );
                Settings::set('errors_v1', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('errors_v1', $e);
        }
        try {
            if (Settings::get('comments_v2') === null) {
                self::commentsV2();
                Settings::set('comments_v2', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('comments_v2', $e);
        }
        try {
            if (Settings::get('seo_log_v1') === null) {
                Database::execute(
                    "CREATE TABLE IF NOT EXISTS seo_log (
                        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                        level VARCHAR(10) NOT NULL,
                        event VARCHAR(40) NOT NULL,
                        message VARCHAR(500) NOT NULL,
                        context TEXT NULL,
                        user_id BIGINT UNSIGNED NULL,
                        created_at DATETIME NOT NULL,
                        PRIMARY KEY (id),
                        KEY idx_time (created_at),
                        KEY idx_event_time (event, created_at),
                        CONSTRAINT fk_seolog_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                );
                Settings::set('seo_log_v1', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('seo_log_v1', $e);
        }
        try {
            if (Settings::get('seo_infra_v1') === null) {
                // robots.txt version history (Admin → SEO → Robots.txt)
                Database::execute(
                    "CREATE TABLE IF NOT EXISTS robots_history (
                        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                        content MEDIUMTEXT NOT NULL,
                        was_custom TINYINT(1) NOT NULL DEFAULT 0,
                        user_id BIGINT UNSIGNED NULL,
                        note VARCHAR(190) NULL,
                        created_at DATETIME NOT NULL,
                        PRIMARY KEY (id),
                        KEY idx_created (created_at),
                        CONSTRAINT fk_robots_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                );
                foreach (glob(APP_ROOT . '/storage/cache/sitemap_*.cache') ?: [] as $f) {
                    @unlink($f);   // caches of the previous sitemap generator
                }
                Settings::set('seo_infra_v1', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('seo_infra_v1', $e);
        }
        try {
            if (Settings::get('newsletter_v1') === null) {
                Database::execute(
                    "CREATE TABLE IF NOT EXISTS newsletter_subscribers (
                        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                        email VARCHAR(190) NOT NULL,
                        status VARCHAR(20) NOT NULL DEFAULT 'active',
                        ip_hash CHAR(64) NULL,
                        created_at DATETIME NOT NULL,
                        PRIMARY KEY (id),
                        UNIQUE KEY uq_email (email)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                );
                Settings::set('newsletter_v1', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('newsletter_v1', $e);
        }
        try {
            if (Settings::get('workflow_v1') === null) {
                self::workflowV1();
                Settings::set('workflow_v1', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('workflow_v1', $e);
        }
        try {
            if (Settings::get('seo_engine_v1') === null) {
                self::seoEngineV1();
                Settings::set('seo_engine_v1', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('seo_engine_v1', $e);
        }
        try {
            if (self::demoSite() && Settings::get('upgrade_brand_contact_v1') === null) {
                self::applyContactDetails();
                Settings::set('upgrade_brand_contact_v1', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('upgrade_brand_contact_v1', $e);
        }
        try {
            if (self::demoSite() && Settings::get('upgrade_live_tv_v3') === null) {
                // Live TV = our own channel. A manual live/video ID would override it, so clear the
                // leftover third-party video (News18); set a new one in Admin → Live TV when going live.
                Settings::set('youtube_channel_id', 'https://www.youtube.com/@mahekasansar');
                Settings::set('youtube_live_id', '');
                foreach (glob(APP_ROOT . '/storage/cache/yt_*.cache') ?: [] as $f) {
                    @unlink($f);
                }
                Settings::set('upgrade_live_tv_v3', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('upgrade_live_tv_v3', $e);
        }
        try {
            if (self::demoSite() && Settings::get('logo_theme_2026_09') === null) {
                // Black + red palette of the logo; category badges follow the brand colour.
                Settings::setMany(['brand_color' => '#e00000', 'button_color' => '#e00000', 'icon_color' => '#e4121b']);
                Database::execute("UPDATE categories SET color = '#e00000'");
                Database::execute(
                    "UPDATE advertisements SET image = REPLACE(REPLACE(REPLACE(image,
                        'mahekasansar-ad-wide-1.jpg', 'mahekasansar-ad-wide-1-v2.jpg'),
                        'mahekasansar-ad-wide-2.jpg', 'mahekasansar-ad-wide-2-v2.jpg'),
                        'mahekasansar-ad-box.jpg', 'mahekasansar-ad-box-v2.jpg')"
                );
                foreach (glob(APP_ROOT . '/storage/cache/home_*.cache') ?: [] as $f) {
                    @unlink($f);
                }
                Settings::set('logo_theme_2026_09', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('logo_theme_2026_09', $e);
        }
        try {
            if (self::demoSite() && Settings::get('hindi_content_2026_09') === null && is_file(APP_ROOT . '/database/seed/hindi-content-2026-09.json')) {
                self::applyHindiContent(APP_ROOT . '/database/seed/hindi-content-2026-09.json');
                Settings::set('hindi_content_2026_09', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('hindi_content_2026_09', $e);
        }
        try {
            if (self::demoSite() && Settings::get('house_ads_2026_09') === null && is_file(APP_ROOT . '/assets/uploads/ads/mahekasansar-ad-box-v3.jpg')) {
                self::houseAds();
                Settings::set('house_ads_2026_09', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('house_ads_2026_09', $e);
        }
        try {
            if (self::demoSite() && Settings::get('seed_news_2026_09') === null && is_file(APP_ROOT . '/database/seed/news-2026-09.json')) {
                self::seedArticles(APP_ROOT . '/database/seed/news-2026-09.json');
                Settings::set('seed_news_2026_09', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('seed_news_2026_09', $e);
        }
        try {
            if (self::demoSite() && Settings::get('seed_webstories_2026_09') === null && is_file(APP_ROOT . '/database/seed/webstories-2026-09.json')) {
                self::replaceWebStories(APP_ROOT . '/database/seed/webstories-2026-09.json');
                Settings::set('seed_webstories_2026_09', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('seed_webstories_2026_09', $e);
        }
        try {
            if (self::demoSite() && Settings::get('house_ads_v3_2026_10') === null) {
                // New Maheka Sansar "advertise with us" banners (the old ones showed the previous brand and number).
                foreach (['wide-1', 'wide-2', 'box'] as $n) {
                    Database::execute(
                        'UPDATE advertisements SET image = REPLACE(REPLACE(image, :v2, :new2), :v1, :new1)',
                        [':v2' => "mahekasansar-ad-$n-v2.jpg", ':new2' => "mahekasansar-ad-$n-v3.jpg",
                         ':v1' => "mahekasansar-ad-$n.jpg", ':new1' => "mahekasansar-ad-$n-v3.jpg"]
                    );
                }
                foreach (glob(APP_ROOT . '/storage/cache/*.cache') ?: [] as $f) {
                    @unlink($f);
                }
                Settings::set('house_ads_v3_2026_10', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('house_ads_v3_2026_10', $e);
        }
        try {
            if (self::demoSite() && Settings::get('ads_variety_2026_10') === null) {
                // Give every slot its own banner pair, so ads stacked on a page never look the same.
                $ad = static fn (string $n): string => '/assets/uploads/ads/mahekasansar-ad-' . $n . '.jpg';
                foreach ([
                    'header_leaderboard' => [$ad('wide-1-v3'), $ad('wide-2-v3')],
                    'below_hero'         => [$ad('wide-4'), $ad('wide-3')],
                    'home_mid_1'         => [$ad('wide-3'), $ad('wide-1-v3')],
                    'home_mid_2'         => [$ad('wide-2-v3'), $ad('wide-4')],
                    'home_mid_3'         => [$ad('wide-3'), $ad('wide-4')],
                    'footer'             => [$ad('wide-2-v3'), $ad('wide-1-v3')],
                    'sidebar_300x250'    => [$ad('box-v3'), $ad('box-2')],
                ] as $placement => $images) {
                    // Only our own house banners are swapped — a paid ad in a slot is left alone.
                    Database::execute(
                        "UPDATE advertisements SET image = :img WHERE placement = :p AND image LIKE '%mahekasansar-ad-%'",
                        [':img' => implode("\n", $images), ':p' => $placement]
                    );
                }
                foreach (glob(APP_ROOT . '/storage/cache/*.cache') ?: [] as $f) {
                    @unlink($f);
                }
                Settings::set('ads_variety_2026_10', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('ads_variety_2026_10', $e);
        }
        try {
            if (self::demoSite() && Settings::get('hindi_menu_2026_10') === null) {
                // Menu in Hindi: rename the bundled categories (only ones still carrying their English name).
                foreach ([
                    'India' => 'देश',
                    'World' => 'दुनिया',
                    'Sports' => 'खेल',
                    'Entertainment' => 'मनोरंजन',
                    'Technology' => 'टेक्नोलॉजी',
                    'Photos' => 'फोटो',
                    'Lifestyle' => 'लाइफस्टाइल',
                    'Health' => 'सेहत',
                    'Business' => 'बिज़नेस',
                    'Explainer' => 'एक्सप्लेनर',
                    'City' => 'शहर',
                    'Politics' => 'राजनीति',
                    'Viral' => 'वायरल',
                    'Opinion' => 'विचार',
                    'Elections' => 'चुनाव',
                    'Auto' => 'ऑटो',
                    'Education & Career' => 'शिक्षा-करियर',
                    'Movie Reviews' => 'मूवी रिव्यू',
                ] as $en => $hi) {
                    Database::execute('UPDATE categories SET name = :hi WHERE name = :en', [':hi' => $hi, ':en' => $en]);
                }
                foreach (glob(APP_ROOT . '/storage/cache/*.cache') ?: [] as $f) {
                    @unlink($f);
                }
                Settings::set('hindi_menu_2026_10', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('hindi_menu_2026_10', $e);
        }
        try {
            if (self::demoSite() && Settings::get('theme_black_red_2026_10') === null) {
                // Theme: navy → black, gold → red (only colours still on the old navy/gold defaults).
                $navy = ['', '#0c1f4a'];
                foreach (['brand_color' => '#e00000', 'button_color' => '#e00000'] as $k => $v) {
                    if (in_array(strtolower((string) Settings::get($k, '')), $navy, true)) {
                        Settings::set($k, $v);
                    }
                }
                if (in_array(strtolower((string) Settings::get('icon_color', '')), ['', '#a97c0f'], true)) {
                    Settings::set('icon_color', '#d7141a');
                }
                Database::execute("UPDATE categories SET color = '#e00000' WHERE LOWER(color) = '#0c1f4a'");
                foreach (glob(APP_ROOT . '/storage/cache/*.cache') ?: [] as $f) {
                    @unlink($f);
                }
                Settings::set('theme_black_red_2026_10', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('theme_black_red_2026_10', $e);
        }
        try {
            if (self::demoSite() && Settings::get('pages_v2_2026_10') === null && is_file(APP_ROOT . '/database/seed/pages-2026-10.json')) {
                // Fuller About / Contact / Advertise / policy pages — only where the text is still the original.
                $pages = json_decode((string) file_get_contents(APP_ROOT . '/database/seed/pages-2026-10.json'), true) ?: [];
                foreach ($pages as $slug => $p) {
                    $cur = Pages::bySlug((string) $slug);
                    if ($cur === null) {
                        continue;
                    }
                    $body = trim((string) ($cur['body'] ?? ''));
                    if ($body === '' || in_array(md5($body), (array) ($p['replace_if_md5'] ?? []), true)) {
                        Pages::save((string) $slug, ['title' => $p['title'], 'meta_desc' => $p['meta_desc'], 'body' => $p['body']]);
                    }
                }
                Settings::set('pages_v2_2026_10', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('pages_v2_2026_10', $e);
        }
        try {
            if (self::demoSite() && Settings::get('seed_news_2026_10') === null && is_file(APP_ROOT . '/database/seed/news-2026-10.json')) {
                // Latest stories (5 per category) researched from reputable sources, with WebP card images.
                self::seedArticles(APP_ROOT . '/database/seed/news-2026-10.json');
                Settings::set('seed_news_2026_10', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('seed_news_2026_10', $e);
        }
        try {
            if (Settings::get('tags_sync_2026_10') === null) {
                Tags::syncAll();   // build the tag list from the Tags field of existing stories
                Settings::set('tags_sync_2026_10', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('tags_sync_2026_10', $e);
        }
        try {
            if (self::demoSite() && Settings::get('brand_logo_2026_10') === null) {
                // Uploaded logo/favicon were the old brand — fall back to the bundled Maheka Sansar files.
                Settings::setMany(['brand_logo' => '', 'brand_logo_light' => '', 'brand_favicon' => '']);
                Settings::set('brand_logo_2026_10', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('brand_logo_2026_10', $e);
        }
        try {
            if (self::demoSite() && Settings::get('rebrand_mahekasansar_2026_10') === null) {
                self::rebrandMahekaSansar();
                Settings::set('rebrand_mahekasansar_2026_10', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('rebrand_mahekasansar_2026_10', $e);
        }
        try {
            if (self::demoSite() && Settings::get('contact_mahekasansar_2026_10') === null) {
                // Jodhpur office, new phone and chief editor (config/brand.php) over the old saved values.
                self::applyContactDetails();
                foreach (glob(APP_ROOT . '/storage/cache/*.cache') ?: [] as $f) {
                    @unlink($f);
                }
                Settings::set('contact_mahekasansar_2026_10', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('contact_mahekasansar_2026_10', $e);
        }
        try {
            if (self::demoSite() && Settings::get('prgi_clear_2026_10') === null) {
                // The saved PRGI number belonged to the old brand — hide it until Maheka Sansar's is added.
                if (trim((string) Settings::raw('prgi_reg_no')) === 'DLHIN/26/A7850') {
                    Settings::set('prgi_reg_no', '');
                }
                foreach (glob(APP_ROOT . '/storage/cache/*.cache') ?: [] as $f) {
                    @unlink($f);
                }
                Settings::set('prgi_clear_2026_10', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('prgi_clear_2026_10', $e);
        }
        try {
            if (self::demoSite() && Settings::get('categories_v2_2026_10') === null) {
                self::applyCategoryList();
                foreach (glob(APP_ROOT . '/storage/cache/*.cache') ?: [] as $f) {
                    @unlink($f);
                }
                Settings::set('categories_v2_2026_10', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('categories_v2_2026_10', $e);
        }
        try {
            if (self::demoSite() && Settings::get('categories_v3_2026_10') === null) {
                // राजस्थान, उत्तर प्रदेश, गुजरात, दिल्ली, महाराष्ट्र, उत्तराखंड move out of राज्य into the menu bar
                self::applyCategoryList();
                foreach (glob(APP_ROOT . '/storage/cache/*.cache') ?: [] as $f) {
                    @unlink($f);
                }
                Settings::set('categories_v3_2026_10', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('categories_v3_2026_10', $e);
        }
        try {
            if (self::demoSite() && Settings::get('theme_logo_colors_2026_10') === null) {
                // Only the logo's colours: globe blue for brand/buttons, ring green for icons.
                // Values an admin picked by hand (anything but the old defaults) are kept.
                $old = static fn (string $k, array $defaults): bool =>
                    in_array(strtolower(trim((string) Settings::raw($k))), $defaults, true);
                foreach (['brand_color', 'button_color'] as $k) {
                    if ($old($k, ['', '#e00000', '#0c1f4a', '#111111'])) {
                        Settings::set($k, '#0b4fb3');
                    }
                }
                if ($old('icon_color', ['', '#e4121b', '#d7141a', '#a97c0f'])) {
                    Settings::set('icon_color', '#3a9a14');
                }
                Database::execute("UPDATE categories SET color = '#0b4fb3' WHERE LOWER(color) IN ('#e00000', '#d11a2a', '#0c1f4a')");
                foreach (glob(APP_ROOT . '/storage/cache/*.cache') ?: [] as $f) {
                    @unlink($f);
                }
                Settings::set('theme_logo_colors_2026_10', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('theme_logo_colors_2026_10', $e);
        }
        try {
            if (self::demoSite() && Settings::get('house_ads_v4_2026_10') === null) {
                // House banners redrawn in the logo colours (blue / green / black) with the new masthead.
                foreach ([
                    'wide-1-v3' => 'wide-1-v4', 'wide-2-v3' => 'wide-2-v4', 'wide-3' => 'wide-3-v4',
                    'wide-4' => 'wide-4-v4', 'box-v3' => 'box-1-v4', 'box-2' => 'box-2-v4',
                ] as $old => $new) {
                    Database::execute(
                        'UPDATE advertisements SET image = REPLACE(image, :o, :n)',
                        [':o' => "/mahekasansar-ad-$old.jpg", ':n' => "/mahekasansar-ad-$new.jpg"]
                    );
                }
                foreach (glob(APP_ROOT . '/storage/cache/*.cache') ?: [] as $f) {
                    @unlink($f);
                }
                Settings::set('house_ads_v4_2026_10', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('house_ads_v4_2026_10', $e);
        }
        try {
            if (self::demoSite() && Settings::get('seed_news_2026_10_19') === null && is_file(APP_ROOT . '/database/seed/news-2026-10-19.json')) {
                // 5 latest stories per category, written in Hindi from the day's RSS, each with its photo.
                self::seedArticles(APP_ROOT . '/database/seed/news-2026-10-19.json');
                Settings::set('seed_news_2026_10_19', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('seed_news_2026_10_19', $e);
        }
        try {
            if (self::demoSite() && Settings::get('seed_webstories_2026_10_19') === null && is_file(APP_ROOT . '/database/seed/webstories-2026-10-19.json')) {
                // 10 web stories built from the same day's news; each slide links to the full story.
                self::replaceWebStories(APP_ROOT . '/database/seed/webstories-2026-10-19.json');
                Settings::set('seed_webstories_2026_10_19', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('seed_webstories_2026_10_19', $e);
        }
        try {
            if (self::demoSite() && Settings::get('og_image_fix_2026_10') === null) {
                // A share image pinned to the old domain's og-cover breaks link previews — fall back to the bundled one.
                if (preg_match('#^https?://(www\.)?(mahekasansar\.com|newsspeaks\.in)/assets/img/og-cover\.jpg$#i', (string) Settings::raw('og_default_image'))) {
                    Settings::set('og_default_image', '');
                }
                Settings::set('og_image_fix_2026_10', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('og_image_fix_2026_10', $e);
        }
        // Actress photo stories (free-licence Wikimedia Commons photos) arrive in batches —
        // each webstories-actresses-N.json loads once, after the stories already live.
        try {
            foreach (glob(APP_ROOT . '/database/seed/webstories-actresses-*.json') ?: [] as $file) {
                $flag = 'seed_' . basename($file, '.json');
                if (Settings::get($flag) === null) {
                    self::replaceWebStories($file, false);
                    Settings::set($flag, date('c'));
                }
            }
        } catch (\Throwable $e) {
            self::failed('seed web stories', $e);
        }
        // Keep this step last: it also cleans up anything the older steps above seeded.
        try {
            if (self::demoSite() && Settings::get('rebrand_gaurkiaavaj_2026_10') === null) {
                self::replaceBrandText([
                    'mahekasansar.com' => 'bharatvistaar.com',
                    'Maheka Sansar'    => 'Bharat Vistaar',
                    'MAHEKA SANSAR'    => 'BHARAT VISTAAR',
                    'महका संसार'         => 'भारत विस्तार',
                ]);
                Settings::set('rebrand_gaurkiaavaj_2026_10', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('rebrand_gaurkiaavaj_2026_10', $e);
        }
        try {
            if (self::demoSite() && Settings::get('contact_gaurkiaavaj_2026_10') === null) {
                self::applyBrandContact();
                Settings::set('contact_gaurkiaavaj_2026_10', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('contact_gaurkiaavaj_2026_10', $e);
        }
        try {
            if (self::demoSite() && Settings::get('categories_gaurkiaavaj_2026_10') === null) {
                self::applyBrandCategories();
                Settings::set('categories_gaurkiaavaj_2026_10', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('categories_gaurkiaavaj_2026_10', $e);
        }
        try {
            if (self::demoSite() && Settings::get('ad_links_relative_2026_10') === null) {
                // House-ad banners link to this site's own advertise page, so they work on any host (local, staging, live).
                Database::execute("UPDATE advertisements SET target_url = '/advertise.php' WHERE target_url LIKE '%/advertise.php'");
                Settings::set('ad_links_relative_2026_10', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('ad_links_relative_2026_10', $e);
        }
        try {
            if (self::demoSite() && Settings::get('theme_logo_exact_2026_10') === null) {
                // The logo's own red and blue (config/brand.php): red menu bar and icons, blue links and buttons.
                // A colour an admin picked by hand (anything but the previous defaults) is kept.
                $blues = ['', '#0b4fb3', '#e00000'];
                foreach (['brand_color' => $blues, 'button_color' => $blues, 'icon_color' => ['', '#3a9a14', '#e4121b'], 'menu_bar_color' => ['', '#111316']] as $k => $old) {
                    if (in_array(strtolower(trim((string) Settings::raw($k))), $old, true)) {
                        Settings::set($k, Settings::brand($k));
                    }
                }
                Database::execute(
                    "UPDATE categories SET color = :c WHERE LOWER(color) IN ('#0b4fb3', '#e00000', '#d11a2a')",
                    [':c' => Settings::brand('brand_color')]
                );
                foreach (glob(APP_ROOT . '/storage/cache/*.cache') ?: [] as $f) {
                    @unlink($f);
                }
                Settings::set('theme_logo_exact_2026_10', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('theme_logo_exact_2026_10', $e);
        }
        try {
            if (self::demoSite() && Settings::get('assets_gaurkiaavaj_2026_10') === null) {
                // House-ad files carry the new name; the previous brand's YouTube channel is cleared until Bharat Vistaar's is added.
                Database::execute("UPDATE advertisements SET image = REPLACE(image, 'mahekasansar-ad-', 'gaurkiaavaj-ad-')");
                foreach (['youtube_channel_id', 'youtube_live_id', 'social_youtube'] as $k) {
                    if (stripos((string) Settings::raw($k), 'mahekasansar') !== false) {
                        Settings::set($k, '');
                    }
                }
                foreach (glob(APP_ROOT . '/storage/cache/*') ?: [] as $f) {
                    if (is_file($f) && basename($f) !== '.htaccess') {
                        @unlink($f);
                    }
                }
                Settings::set('assets_gaurkiaavaj_2026_10', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('assets_gaurkiaavaj_2026_10', $e);
        }
        // The step names above are history keys (they make each step run once on a database that
        // already ran it) — leave them. This one turns a database that still carries the previous
        // brand into Bharat Vistaar (superseded by rebrand_blueticknews_2026_11 below).
        try {
            if (self::demoSite() && Settings::get('rebrand_bharatvistaar_2026_10') === null) {
                self::applyBharatVistaarBrand();
                Settings::set('rebrand_bharatvistaar_2026_10', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('rebrand_bharatvistaar_2026_10', $e);
        }
        try {
            if (Settings::get('indexnow_2026_10') === null) {
                // IndexNow (Bing / Yandex ping on publish): on by default, with its own key
                if (Settings::raw('indexnow_enabled') === null) {
                    Settings::set('indexnow_enabled', '1');
                }
                IndexNow::key();
                Settings::set('indexnow_2026_10', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('indexnow_2026_10', $e);
        }
        try {
            if (Settings::get('avatars_2026_10') === null) {
                // Author photos that point to another site's image, or to an upload that no longer exists, would show
                // someone else's logo or a broken picture. Those authors fall back to their initial.
                foreach (Database::select("SELECT id, avatar FROM users WHERE avatar IS NOT NULL AND avatar <> ''") as $u) {
                    $av  = (string) $u['avatar'];
                    $bad = false;
                    if (preg_match('#^https?://#i', $av)) {
                        $bad = (bool) preg_match('#agendapost\.com|gaurkiaavaj|mahekasansar|newsspeaks#i', $av);
                    } elseif (str_starts_with($av, '/assets/uploads/') || str_starts_with($av, 'assets/uploads/')) {
                        $bad = !is_file(APP_ROOT . '/' . ltrim($av, '/'));
                    }
                    if ($bad) {
                        Database::execute("UPDATE users SET avatar = '' WHERE id = :id", [':id' => $u['id']]);
                    }
                }
                Settings::set('avatars_2026_10', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('avatars_2026_10', $e);
        }
        // Bharat Vistaar → Blue Tick News. Keep this step last: it also cleans up anything the older steps above seeded.
        try {
            if (self::demoSite() && Settings::get('rebrand_blueticknews_2026_11') === null) {
                self::applyBlueTickNewsBrand();
                Settings::set('rebrand_blueticknews_2026_11', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('rebrand_blueticknews_2026_11', $e);
        }
        try {
            if (self::demoSite() && Settings::get('contact_blueticknews_2026_11') === null) {
                // The inbox name now matches the new brand too (config/brand.php).
                self::replaceBrandText(['bharatvistaarnews@gmail.com' => 'blueticknews@gmail.com']);
                Settings::setMany([
                    'contact_email'         => Settings::brand('contact_email'),
                    'contact_ads_email'     => Settings::brand('contact_ads_email'),
                    'contact_general_email' => Settings::brand('contact_general_email'),
                    'editorial_email'       => Settings::brand('editorial_email'),
                ]);
                Settings::set('contact_blueticknews_2026_11', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('contact_blueticknews_2026_11', $e);
        }
        try {
            if (self::demoSite() && Settings::get('seed_news_2026_11') === null && is_file(APP_ROOT . '/database/seed/news-blueticknews-2026-11.json')) {
                // 5 stories per category (research + original write-up), each with a free-licence photo.
                self::seedArticles(APP_ROOT . '/database/seed/news-blueticknews-2026-11.json');
                Settings::set('seed_news_2026_11', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('seed_news_2026_11', $e);
        }
        try {
            if (self::demoSite() && Settings::get('local_agra_2026_11') === null) {
                // Blue Tick News is Agra's own portal: a city category up front (same slot the previous
                // brand's home town used), plus tagline / meta description / address that say so.
                if (Database::selectOne("SELECT id FROM categories WHERE slug = 'agra'") === null) {
                    Database::execute(
                        "INSERT INTO categories (parent_id, name, slug, description, color, position, is_active, show_in_menu, meta_title, meta_desc)
                         VALUES (NULL, 'आगरा', 'agra', 'आगरा शहर की खबरें — प्रशासन, नगर निगम, ट्रैफ़िक और स्थानीय मुद्दे।', :c, 3, 1, 1,
                                 'आगरा समाचार', 'आगरा की ताज़ा खबरें — शहर, प्रशासन, ट्रैफ़िक, अपराध और स्थानीय मुद्दे।')",
                        [':c' => Settings::brand('brand_color')]
                    );
                }
                Settings::setMany([
                    'site_tagline'       => 'आगरा की खबरों पर भरोसे की पहचान',
                    'default_meta_desc'  => 'आगरा और उत्तर प्रदेश की ताज़ा खबरें — राजनीति, बिज़नेस, खेल, मनोरंजन, टेक्नोलॉजी और शिक्षा के साथ देश-दुनिया की बड़ी खबरें।',
                    'footer_about'       => '{{site_name}} आगरा का अपना समाचार पोर्टल है, जो शहर, उत्तर प्रदेश और देश-दुनिया की हर बड़ी खबर आप तक पहुंचाता है — तेज़, निष्पक्ष और भरोसेमंद।',
                    'contact_address'    => 'आगरा, उत्तर प्रदेश',
                ]);
                foreach (glob(APP_ROOT . '/storage/cache/*') ?: [] as $f) {
                    if (is_file($f) && basename($f) !== '.htaccess') {
                        @unlink($f);
                    }
                }
                Settings::set('local_agra_2026_11', date('c'));
            }
        } catch (\Throwable $e) {
            self::failed('local_agra_2026_11', $e);
        }
        try {
            if (Settings::get(ContactMessages::VERSION) === null) {
                // Messages: replies sent from the admin (with the mail result) and an index for the Unread / Read filters
                ContactMessages::ensure();
                Settings::set(ContactMessages::VERSION, date('c'));
            }
        } catch (\Throwable $e) {
            self::failed(ContactMessages::VERSION, $e);
        }
        // Last, after every schema migration (the columns exist by then): foreign keys that were missing
        // (article-category links, web stories, media, comments, push templates), added only where no row would
        // break them; broken rows: System → Health.
        try {
            if (Settings::get('integrity_keys_2026_11') === null && !Backup\Lock::active()) {
                $r = Integrity::addMissingKeys();
                if (!in_array(-1, $r['pending'], true)) {          // a key that failed for another reason is retried next time
                    Settings::set('integrity_keys_2026_11', date('c'));
                }
            }
        } catch (\Throwable $e) {
            self::failed('integrity_keys_2026_11', $e);
        }
    }

    /** True when $table.$column exists (schema migrations must be safe to re-run). */
    /**
     * Threaded comments: extra columns and indexes on `comments` (existing rows are kept and
     * back-filled), plus reaction, report and moderation-log tables. Safe to run twice.
     */
    private static function commentsV2(): void
    {
        Database::execute("ALTER TABLE comments MODIFY status ENUM('pending','approved','rejected','spam','trash','deleted') NOT NULL DEFAULT 'pending'");
        $add = [
            'root_id'     => 'BIGINT UNSIGNED NULL AFTER parent_id',
            'depth'       => 'TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER root_id',
            'owner_hash'  => 'CHAR(64) NULL',
            'fingerprint' => 'CHAR(40) NULL',
            'edited_at'   => 'DATETIME NULL',
            'updated_at'  => 'DATETIME NULL',
            'deleted_at'  => 'DATETIME NULL',
        ];
        foreach ($add as $col => $def) {
            if (!self::hasColumn('comments', $col)) {
                Database::execute("ALTER TABLE comments ADD COLUMN `$col` $def");
            }
        }
        // Back-fill: existing comments are all top-level (parent_id was never used before).
        Database::execute('UPDATE comments SET root_id = id, depth = 0 WHERE parent_id IS NULL AND root_id IS NULL');
        $idx = Database::select("SELECT DISTINCT INDEX_NAME AS n FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'comments'");
        $have = array_column($idx, 'n');
        foreach ([
            'idx_cm_thread'  => '(article_id, parent_id, status, created_at)',
            'idx_cm_root'    => '(root_id, status, id)',
            'idx_cm_status'  => '(status, created_at)',
            'idx_cm_user'    => '(user_id)',
            'idx_cm_owner'   => '(owner_hash)',
            'idx_cm_finger'  => '(fingerprint, created_at)',
            'idx_cm_ip'      => '(ip_address, created_at)',
        ] as $name => $cols) {
            if (!in_array($name, $have, true)) {
                Database::execute("ALTER TABLE comments ADD INDEX `$name` $cols");
            }
        }
        Database::execute(
            "CREATE TABLE IF NOT EXISTS comment_likes (
                comment_id BIGINT UNSIGNED NOT NULL,
                voter_hash CHAR(64) NOT NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (comment_id, voter_hash),
                CONSTRAINT fk_cl_comment FOREIGN KEY (comment_id) REFERENCES comments (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        Database::execute(
            "CREATE TABLE IF NOT EXISTS comment_reports (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                comment_id BIGINT UNSIGNED NOT NULL,
                reporter_hash CHAR(64) NOT NULL,
                reason VARCHAR(20) NOT NULL,
                note VARCHAR(500) NULL,
                status ENUM('open','dismissed','actioned') NOT NULL DEFAULT 'open',
                created_at DATETIME NOT NULL,
                reviewed_by BIGINT UNSIGNED NULL,
                reviewed_at DATETIME NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_report (comment_id, reporter_hash),
                KEY idx_report_status (status, created_at),
                CONSTRAINT fk_cr_comment FOREIGN KEY (comment_id) REFERENCES comments (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        Database::execute(
            "CREATE TABLE IF NOT EXISTS comment_log (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                comment_id BIGINT UNSIGNED NULL,
                article_id BIGINT UNSIGNED NULL,
                user_id BIGINT UNSIGNED NULL,
                action VARCHAR(30) NOT NULL,
                detail VARCHAR(500) NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY idx_cl_comment (comment_id),
                KEY idx_cl_time (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    /**
     * Web Stories as real AMP stories: more fields (poster formats, category, author, workflow states,
     * live mode, validation result). Existing stories and their slides are kept; slides in the old
     * shape (img / heading / body) are still read by App\WebStories::pages().
     */
    private static function storiesV2(): void
    {
        Database::execute("ALTER TABLE web_stories MODIFY status ENUM('draft','pending','scheduled','published','archived') NOT NULL DEFAULT 'draft'");
        $add = [
            'category_id'      => 'BIGINT UNSIGNED NULL',
            'author_id'        => 'BIGINT UNSIGNED NULL',
            'language'         => 'VARCHAR(12) NULL',
            'poster_portrait'  => 'VARCHAR(255) NULL',
            'poster_square'    => 'VARCHAR(255) NULL',
            'poster_landscape' => 'VARCHAR(255) NULL',
            'publisher_logo'   => 'VARCHAR(255) NULL',
            'template'         => 'VARCHAR(30) NULL',
            'background_audio' => 'VARCHAR(255) NULL',
            'robots'           => 'VARCHAR(40) NULL',
            'canonical_url'    => 'VARCHAR(255) NULL',
            'modified_at'      => 'DATETIME NULL',
            'live_mode'        => "ENUM('off','live','ended') NOT NULL DEFAULT 'off'",
            'live_poll'        => 'SMALLINT UNSIGNED NOT NULL DEFAULT 30',
            'amp_status'       => 'VARCHAR(12) NULL',
            'amp_checked_at'   => 'DATETIME NULL',
            'amp_report'       => 'MEDIUMTEXT NULL',
            'amp_hash'         => 'CHAR(40) NULL',
        ];
        foreach ($add as $col => $def) {
            if (!self::hasColumn('web_stories', $col)) {
                Database::execute("ALTER TABLE web_stories ADD COLUMN `$col` $def");
            }
        }
        // Editorial change time. Views used to bump updated_at, so it cannot be trusted: start from the publication time.
        Database::execute('UPDATE web_stories SET modified_at = COALESCE(published_at, created_at) WHERE modified_at IS NULL');
        Database::execute('UPDATE web_stories SET author_id = (SELECT id FROM users WHERE role = \'admin\' ORDER BY id LIMIT 1) WHERE author_id IS NULL');
        $idx = array_column(Database::select("SELECT DISTINCT INDEX_NAME AS n FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'web_stories'"), 'n');
        foreach (['idx_ws_cat' => '(category_id, status, published_at)', 'idx_ws_pub' => '(status, published_at)'] as $name => $cols) {
            if (!in_array($name, $idx, true)) {
                Database::execute("ALTER TABLE web_stories ADD INDEX `$name` $cols");
            }
        }
    }

    /**
     * Media library v2 (see src/Media.php, docs/MEDIA.md). Extends `media` in place (existing rows keep
     * their URL and text; new columns are NULL or a safe default) and adds the normalised tables:
     * rights metadata, derivatives, trash, folders, categories, galleries, usage references, jobs, log.
     * Every step checks first, so a partly applied run simply continues on the next request.
     */
    private static function mediaV2(): void
    {
        $T = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        Database::execute('CREATE TABLE IF NOT EXISTS media_folders (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(120) NOT NULL,
            slug VARCHAR(140) NOT NULL,
            created_at DATETIME NOT NULL,
            UNIQUE KEY uq_mf_slug (slug))' . $T);
        $cols = [
            'filename'        => 'VARCHAR(255) NULL',
            'status'          => "ENUM('active','trashed') NOT NULL DEFAULT 'active'",
            'visibility'      => "ENUM('public','private') NOT NULL DEFAULT 'public'",
            'folder_id'       => 'INT UNSIGNED NULL',
            'decorative'      => 'TINYINT(1) NOT NULL DEFAULT 0',
            'format'          => 'VARCHAR(10) NULL',
            'bytes'           => 'BIGINT UNSIGNED NULL',
            'original_url'    => 'VARCHAR(255) NULL',
            'original_format' => 'VARCHAR(10) NULL',
            'original_width'  => 'INT NULL',
            'original_height' => 'INT NULL',
            'original_bytes'  => 'BIGINT UNSIGNED NULL',
            'orientation'     => 'TINYINT UNSIGNED NULL',
            'color_profile'   => 'VARCHAR(80) NULL',
            'has_alpha'       => 'TINYINT(1) NULL',
            'animated'        => 'TINYINT(1) NULL',
            'optimize_status' => "ENUM('none','pending','processing','done','failed','skipped') NOT NULL DEFAULT 'none'",
            'optimize_error'  => 'VARCHAR(500) NULL',
            'optimized_at'    => 'DATETIME NULL',
            'engine'          => 'VARCHAR(20) NULL',
            'parent_id'       => 'BIGINT UNSIGNED NULL',
            'updated_at'      => 'DATETIME NULL',
            'trashed_at'      => 'DATETIME NULL',
            'trashed_by'      => 'BIGINT UNSIGNED NULL',
        ];
        foreach ($cols as $col => $def) {
            if (!self::hasColumn('media', $col)) {
                Database::execute("ALTER TABLE media ADD COLUMN `$col` $def");
            }
        }
        Database::execute('ALTER TABLE media MODIFY caption VARCHAR(500) NULL');
        $idx = array_column(Database::select("SELECT DISTINCT INDEX_NAME AS n FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'media'"), 'n');
        foreach (['idx_media_status' => '(status, created_at)', 'idx_media_folder' => '(folder_id)', 'idx_media_format' => '(format)', 'idx_media_opt' => '(optimize_status)', 'idx_media_url' => '(url(191))'] as $n => $c) {
            if (!in_array($n, $idx, true)) {
                Database::execute("ALTER TABLE media ADD INDEX `$n` $c");
            }
        }
        $fks = array_column(Database::select("SELECT CONSTRAINT_NAME AS n FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'media' AND CONSTRAINT_TYPE = 'FOREIGN KEY'"), 'n');
        if (!in_array('fk_media_folder', $fks, true)) {
            Database::execute('UPDATE media SET folder_id = NULL WHERE folder_id IS NOT NULL AND folder_id NOT IN (SELECT id FROM media_folders)');
            Database::execute('ALTER TABLE media ADD CONSTRAINT fk_media_folder FOREIGN KEY (folder_id) REFERENCES media_folders (id) ON DELETE SET NULL');
        }

        Database::execute('CREATE TABLE IF NOT EXISTS media_metadata (
            media_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            creator VARCHAR(160) NULL,
            copyright_holder VARCHAR(160) NULL,
            copyright_notice VARCHAR(255) NULL,
            license_type VARCHAR(40) NULL,
            license_url VARCHAR(255) NULL,
            usage_rights TEXT NULL,
            attribution_required TINYINT(1) NULL,
            attribution_text VARCHAR(255) NULL,
            rights_status ENUM(\'unknown\',\'entered\',\'verified\') NOT NULL DEFAULT \'unknown\',
            exif MEDIUMTEXT NULL,
            updated_at DATETIME NULL,
            CONSTRAINT fk_mm_media FOREIGN KEY (media_id) REFERENCES media (id) ON DELETE CASCADE)' . $T);
        Database::execute('CREATE TABLE IF NOT EXISTS media_derivatives (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            media_id BIGINT UNSIGNED NOT NULL,
            kind VARCHAR(20) NOT NULL,
            url VARCHAR(255) NOT NULL,
            width INT NOT NULL,
            height INT NOT NULL,
            bytes BIGINT UNSIGNED NOT NULL,
            format VARCHAR(10) NOT NULL,
            created_at DATETIME NOT NULL,
            UNIQUE KEY uq_md_kind (media_id, kind),
            CONSTRAINT fk_md_media FOREIGN KEY (media_id) REFERENCES media (id) ON DELETE CASCADE)' . $T);
        Database::execute('CREATE TABLE IF NOT EXISTS media_trash (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            media_id BIGINT UNSIGNED NULL,
            kind ENUM(\'original\',\'asset\') NOT NULL,
            path VARCHAR(255) NOT NULL,
            restore_url VARCHAR(255) NULL,
            original_name VARCHAR(255) NULL,
            format VARCHAR(10) NULL,
            mime VARCHAR(60) NULL,
            width INT NULL,
            height INT NULL,
            bytes BIGINT UNSIGNED NULL,
            sha1 CHAR(40) NULL,
            optimized_url VARCHAR(255) NULL,
            files TEXT NULL,
            status ENUM(\'trashed\',\'restored\',\'purged\',\'failed\') NOT NULL DEFAULT \'trashed\',
            note VARCHAR(500) NULL,
            trashed_by BIGINT UNSIGNED NULL,
            trashed_at DATETIME NOT NULL,
            expires_at DATETIME NOT NULL,
            finished_at DATETIME NULL,
            KEY idx_mt_status (status, expires_at),
            KEY idx_mt_media (media_id),
            CONSTRAINT fk_mt_media FOREIGN KEY (media_id) REFERENCES media (id) ON DELETE SET NULL)' . $T);
        Database::execute('CREATE TABLE IF NOT EXISTS media_categories (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(120) NOT NULL,
            slug VARCHAR(140) NOT NULL,
            created_at DATETIME NOT NULL,
            UNIQUE KEY uq_mc_slug (slug))' . $T);
        Database::execute('CREATE TABLE IF NOT EXISTS media_category_map (
            media_id BIGINT UNSIGNED NOT NULL,
            category_id INT UNSIGNED NOT NULL,
            PRIMARY KEY (media_id, category_id),
            KEY idx_mcm_cat (category_id),
            CONSTRAINT fk_mcm_media FOREIGN KEY (media_id) REFERENCES media (id) ON DELETE CASCADE,
            CONSTRAINT fk_mcm_cat FOREIGN KEY (category_id) REFERENCES media_categories (id) ON DELETE CASCADE)' . $T);
        Database::execute('CREATE TABLE IF NOT EXISTS media_galleries (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            title VARCHAR(200) NOT NULL,
            slug VARCHAR(220) NOT NULL,
            description TEXT NULL,
            cover_media_id BIGINT UNSIGNED NULL,
            status ENUM(\'public\',\'private\',\'draft\') NOT NULL DEFAULT \'draft\',
            layout VARCHAR(20) NOT NULL DEFAULT \'grid\',
            created_by BIGINT UNSIGNED NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NULL,
            UNIQUE KEY uq_mg_slug (slug),
            KEY idx_mg_status (status),
            CONSTRAINT fk_mg_cover FOREIGN KEY (cover_media_id) REFERENCES media (id) ON DELETE SET NULL,
            CONSTRAINT fk_mg_user FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL)' . $T);
        Database::execute('CREATE TABLE IF NOT EXISTS media_gallery_items (
            gallery_id INT UNSIGNED NOT NULL,
            media_id BIGINT UNSIGNED NOT NULL,
            position INT NOT NULL DEFAULT 0,
            caption VARCHAR(500) NULL,
            PRIMARY KEY (gallery_id, media_id),
            KEY idx_mgi_media (media_id),
            KEY idx_mgi_pos (gallery_id, position),
            CONSTRAINT fk_mgi_gallery FOREIGN KEY (gallery_id) REFERENCES media_galleries (id) ON DELETE CASCADE,
            CONSTRAINT fk_mgi_media FOREIGN KEY (media_id) REFERENCES media (id) ON DELETE CASCADE)' . $T);
        Database::execute('CREATE TABLE IF NOT EXISTS media_usage (
            media_id BIGINT UNSIGNED NOT NULL,
            entity_type VARCHAR(30) NOT NULL,
            entity_id BIGINT UNSIGNED NOT NULL,
            field VARCHAR(40) NOT NULL,
            entity_status VARCHAR(20) NULL,
            label VARCHAR(255) NULL,
            scanned_at DATETIME NOT NULL,
            PRIMARY KEY (media_id, entity_type, entity_id, field),
            KEY idx_mu_entity (entity_type, entity_id),
            CONSTRAINT fk_mu_media FOREIGN KEY (media_id) REFERENCES media (id) ON DELETE CASCADE)' . $T);
        Database::execute('CREATE TABLE IF NOT EXISTS media_jobs (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            type VARCHAR(30) NOT NULL,
            media_id BIGINT UNSIGNED NULL,
            payload TEXT NULL,
            status ENUM(\'pending\',\'processing\',\'completed\',\'failed\') NOT NULL DEFAULT \'pending\',
            attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
            max_attempts TINYINT UNSIGNED NOT NULL DEFAULT 3,
            result VARCHAR(500) NULL,
            error VARCHAR(500) NULL,
            batch VARCHAR(40) NULL,
            created_by BIGINT UNSIGNED NULL,
            created_at DATETIME NOT NULL,
            available_at DATETIME NOT NULL,
            started_at DATETIME NULL,
            finished_at DATETIME NULL,
            KEY idx_mj_queue (status, available_at),
            KEY idx_mj_media (media_id),
            KEY idx_mj_batch (batch),
            CONSTRAINT fk_mj_media FOREIGN KEY (media_id) REFERENCES media (id) ON DELETE CASCADE)' . $T);
        Database::execute('CREATE TABLE IF NOT EXISTS media_log (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            media_id BIGINT UNSIGNED NULL,
            user_id BIGINT UNSIGNED NULL,
            action VARCHAR(40) NOT NULL,
            level VARCHAR(10) NOT NULL DEFAULT \'info\',
            message VARCHAR(500) NOT NULL,
            context TEXT NULL,
            created_at DATETIME NOT NULL,
            KEY idx_ml_media (media_id),
            KEY idx_ml_at (created_at))' . $T);

        // Back-fill what can be read from existing files (format, exact bytes, file name). Text is untouched.
        foreach (Database::select('SELECT id, url FROM media WHERE format IS NULL') as $m) {
            $path = APP_ROOT . '/' . ltrim((string) $m['url'], '/');
            $ext  = strtolower((string) pathinfo((string) $m['url'], PATHINFO_EXTENSION));
            Database::execute('UPDATE media SET format = :f, filename = :n, bytes = :b, original_format = COALESCE(original_format, :f2), optimize_status = :s WHERE id = :id', [
                ':f' => $ext === 'jpeg' ? 'jpg' : $ext, ':f2' => $ext === 'jpeg' ? 'jpg' : $ext, ':n' => basename((string) $m['url']),
                ':b' => is_file($path) ? (int) filesize($path) : null, ':s' => $ext === 'webp' ? 'done' : 'none', ':id' => (int) $m['id'],
            ]);
        }
        Database::execute('INSERT IGNORE INTO media_metadata (media_id) SELECT id FROM media');
    }

    /**
     * Live blogs v2 (idempotent, every step checks first; runs on fresh installs and upgrades):
     *  - live_blogs: coverage title / description, default order, quick-update default (publish or draft), push for important updates
     *  - live_updates.sort_key: display position (milliseconds; starts as the publish time, swapped when an editor moves an update)
     *  - live_updates.client_token: one submission of the quick-update form creates at most one update (unique per live blog)
     *  - live_updates.push_id: the push notification created for an update (one per update)
     */
    private static function liveV2(): void
    {
        $add = static function (string $table, string $col, string $ddl): void {
            if (!self::hasColumn($table, $col)) {
                Database::execute("ALTER TABLE {$table} ADD COLUMN {$col} {$ddl}");
            }
        };
        $add('live_blogs', 'title', 'VARCHAR(200) NULL AFTER article_id');
        $add('live_blogs', 'description', 'VARCHAR(500) NULL AFTER title');
        $add('live_blogs', 'default_order', "ENUM('newest','oldest') NOT NULL DEFAULT 'newest' AFTER refresh_seconds");
        $add('live_blogs', 'auto_publish', 'TINYINT(1) NOT NULL DEFAULT 1 AFTER default_order');
        $add('live_blogs', 'notify', 'TINYINT(1) NOT NULL DEFAULT 0 AFTER auto_publish');
        $add('live_updates', 'sort_key', 'BIGINT NOT NULL DEFAULT 0 AFTER published_at');
        $add('live_updates', 'client_token', 'CHAR(32) NULL AFTER rev');
        $add('live_updates', 'push_id', 'BIGINT UNSIGNED NULL AFTER client_token');
        $idx = static fn (string $name): bool => (bool) Database::scalar(
            "SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'live_updates' AND INDEX_NAME = :n LIMIT 1", [':n' => $name]);
        if (!$idx('idx_lu_sort')) {
            Database::execute('ALTER TABLE live_updates ADD KEY idx_lu_sort (article_id, status, is_pinned, sort_key)');
        }
        if (!$idx('uq_lu_token')) {
            Database::execute('ALTER TABLE live_updates ADD UNIQUE KEY uq_lu_token (article_id, client_token)');
        }
        // existing updates keep their order: position = publish time
        Database::execute('UPDATE live_updates SET sort_key = UNIX_TIMESTAMP(COALESCE(published_at, created_at)) * 1000 WHERE sort_key = 0');
    }

    private static function hasColumn(string $table, string $column): bool
    {
        return (bool) Database::scalar(
            'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c',
            [':t' => $table, ':c' => $column]
        );
    }

    /**
     * SEO engine schema (see src/Seo.php, docs/SEO.md):
     *  - articles.modified_at: the EDITORIAL modification time. `updated_at` is ON UPDATE CURRENT_TIMESTAMP,
     *    so every view/like/share counter write moved it — it can no longer serve as dateModified.
     *    Back-filled with the publication time (the real last-edit time is unknowable for old rows).
     *  - per-article SEO/social overrides, image alt/credit, a content fingerprint for duplicate checks;
     *  - article_redirects: old slug → article, for 301s when a published URL genuinely changes;
     *  - media: content hash (duplicate uploads) and descriptive metadata.
     */
    /**
     * Editorial workflow + site customisation schema (idempotent; every step checks first).
     *  - articles.status gains approved / archived / rejected; review columns
     *  - article_events: audit trail of workflow actions
     *  - nav_items: admin-managed header / footer menus
     * MySQL commits DDL implicitly, so each step is written to be safely re-runnable
     * instead of relying on a transaction. Reverse with tools/migrate-down-workflow.sql.
     */
    private static function workflowV1(): void
    {
        $type = (string) Database::scalar(
            "SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'articles' AND COLUMN_NAME = 'status'"
        );
        if (!str_contains($type, "'approved'")) {
            Database::execute("ALTER TABLE articles MODIFY status ENUM('draft','pending','approved','scheduled','published','archived','rejected','trash') NOT NULL DEFAULT 'draft'");
        }
        $add = [
            'review_note'  => 'TEXT NULL',
            'reviewed_by'  => 'BIGINT UNSIGNED NULL',
            'reviewed_at'  => 'DATETIME NULL',
            'submitted_at' => 'DATETIME NULL',
        ];
        foreach ($add as $col => $def) {
            if (!self::hasColumn('articles', $col)) {
                Database::execute("ALTER TABLE articles ADD COLUMN `$col` $def");
            }
        }
        Database::execute(
            "CREATE TABLE IF NOT EXISTS article_events (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                article_id BIGINT UNSIGNED NOT NULL,
                user_id BIGINT UNSIGNED NULL,
                action VARCHAR(32) NOT NULL,
                from_status VARCHAR(20) NOT NULL,
                to_status VARCHAR(20) NOT NULL,
                note TEXT NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY idx_article_time (article_id, created_at),
                CONSTRAINT fk_evt_article FOREIGN KEY (article_id) REFERENCES articles (id) ON DELETE CASCADE,
                CONSTRAINT fk_evt_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        Database::execute(
            "CREATE TABLE IF NOT EXISTS nav_items (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                menu VARCHAR(20) NOT NULL DEFAULT 'header',
                parent_id BIGINT UNSIGNED NULL,
                label VARCHAR(80) NOT NULL,
                type VARCHAR(20) NOT NULL DEFAULT 'internal',
                url VARCHAR(500) NULL,
                category_id BIGINT UNSIGNED NULL,
                position INT NOT NULL DEFAULT 0,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                new_tab TINYINT(1) NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NULL,
                PRIMARY KEY (id),
                KEY idx_menu_order (menu, parent_id, position, id),
                CONSTRAINT fk_nav_parent FOREIGN KEY (parent_id) REFERENCES nav_items (id) ON DELETE CASCADE,
                CONSTRAINT fk_nav_category FOREIGN KEY (category_id) REFERENCES categories (id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        if (!Database::scalar("SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'articles' AND INDEX_NAME = 'idx_sched'")) {
            Database::execute('ALTER TABLE articles ADD KEY idx_sched (status, published_at, id)');
        }
    }

    private static function seoEngineV1(): void
    {
        $add = [
            'modified_at'   => 'DATETIME NULL AFTER published_at',
            'image_alt'     => 'VARCHAR(255) NULL AFTER image_caption',
            'image_credit'  => 'VARCHAR(160) NULL AFTER image_alt',
            'focus_keyword' => 'VARCHAR(100) NULL',
            'robots'        => 'VARCHAR(40) NULL',
            'og_title'      => 'VARCHAR(200) NULL',
            'og_desc'       => 'VARCHAR(300) NULL',
            'twitter_title' => 'VARCHAR(200) NULL',
            'twitter_desc'  => 'VARCHAR(300) NULL',
            'twitter_image' => 'VARCHAR(255) NULL',
            'content_hash'  => 'CHAR(40) NULL',
        ];
        foreach ($add as $col => $def) {
            if (!self::hasColumn('articles', $col)) {
                Database::execute("ALTER TABLE articles ADD COLUMN `$col` $def");
            }
        }
        foreach (['idx_modified' => 'modified_at', 'idx_content_hash' => 'content_hash'] as $ix => $col) {
            if (!Database::scalar('SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = \'articles\' AND INDEX_NAME = :i', [':i' => $ix])) {
                Database::execute("ALTER TABLE articles ADD KEY `$ix` (`$col`)");
            }
        }
        Database::execute('UPDATE articles SET modified_at = COALESCE(published_at, created_at) WHERE modified_at IS NULL');
        foreach (Database::select('SELECT id, title, content FROM articles WHERE content_hash IS NULL') as $r) {
            Database::execute('UPDATE articles SET content_hash = :h WHERE id = :id',
                [':h' => Seo::contentHash((string) $r['content']), ':id' => (int) $r['id']]);
        }

        Database::execute(
            'CREATE TABLE IF NOT EXISTS article_redirects (
                old_slug   VARCHAR(280) NOT NULL PRIMARY KEY,
                article_id BIGINT UNSIGNED NOT NULL,
                created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_article (article_id),
                CONSTRAINT fk_redirect_article FOREIGN KEY (article_id) REFERENCES articles (id) ON DELETE CASCADE
             ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );

        $media = [
            'sha1'          => 'CHAR(40) NULL',
            'original_name' => 'VARCHAR(255) NULL',
            'title'         => 'VARCHAR(255) NULL',
            'description'   => 'TEXT NULL',
            'credit'        => 'VARCHAR(160) NULL',
            'source'        => 'VARCHAR(255) NULL',
            'mime'          => 'VARCHAR(40) NULL',
            'article_id'    => 'BIGINT UNSIGNED NULL',
        ];
        foreach ($media as $col => $def) {
            if (!self::hasColumn('media', $col)) {
                Database::execute("ALTER TABLE media ADD COLUMN `$col` $def");
            }
        }
        if (!Database::scalar("SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'media' AND INDEX_NAME = 'idx_sha1'")) {
            Database::execute('ALTER TABLE media ADD KEY idx_sha1 (sha1)');
        }
        foreach (Database::select('SELECT id, url FROM media WHERE sha1 IS NULL') as $m) {
            $path = APP_ROOT . '/' . ltrim((string) $m['url'], '/');
            if (is_file($path)) {
                $info = @getimagesize($path);
                Database::execute('UPDATE media SET sha1 = :h, mime = :m WHERE id = :id',
                    [':h' => sha1_file($path), ':m' => $info['mime'] ?? null, ':id' => (int) $m['id']]);
            }
        }
        Cache::forgetHome();
    }

    private static function applyBharatVistaarBrand(): void
    {
        self::replaceBrandText([
            // contact details that were not Bharat Vistaar's — removed (longest first)
            '<p><strong>Address:</strong> Gaur Ki Aavaj, Sultanpur (U.P) 228119.</p>' => '',
            'Sultanpur (U.P) 228119'     => '',
            '9005087003, 9161640328'     => '',
            '9005087003'                 => '',
            '9161640328'                 => '',
            'Mon- Sat, 09:00am-06:00pm'  => '',
            'AW-18265538787'             => '',   // old Google Ads tag
            // identity
            'gaurkiaavaj@gmail.com'      => 'bharatvistaarnews@gmail.com',
            'brijeshgaur1007@gmail.com'  => 'bharatvistaarnews@gmail.com',
            'gaurkiaavaj.in'             => 'bharatvistaar.com',
            'GAUR KI AAVAJ'              => 'BHARAT VISTAAR',
            'Gaur Ki Aavaj'              => 'Bharat Vistaar',
            'GaurKiAavaj'                => 'BharatVistaar',
            'News Speaks'                => 'Bharat Vistaar',
            'गौर की आवाज़'                 => 'भारत विस्तार',
            'गौर की आवाज'                  => 'भारत विस्तार',
        ]);
        // social links: the previous brand's profiles give way to Bharat Vistaar's (config/brand.php)
        foreach (['social_facebook', 'social_x', 'social_instagram', 'social_youtube', 'social_whatsapp'] as $k) {
            $cur = trim((string) Settings::raw($k));
            if ($cur === '' || $cur === '#' || stripos($cur, 'gaurkiaavaj') !== false) {
                Settings::set($k, Settings::brand($k));
            }
        }
        // colours: only the previous defaults are replaced
        $previous = ['', '#0a33f0', '#0b4fb3', '#e5050a', '#e4121b', '#3a9a14', '#111316', '#111111'];
        foreach (['brand_color', 'button_color', 'icon_color', 'menu_bar_color'] as $k) {
            if (in_array(strtolower(trim((string) Settings::raw($k))), $previous, true)) {
                Settings::set($k, Settings::brand($k));
            }
        }
        Database::execute(
            "UPDATE categories SET color = :c WHERE LOWER(color) IN ('#0a33f0', '#0b4fb3', '#e5050a')",
            [':c' => Settings::brand('brand_color')]
        );
        // house-ad banners were redrawn for Bharat Vistaar under new file names
        Database::execute("UPDATE advertisements SET image = REPLACE(image, 'gaurkiaavaj-ad-', 'bharatvistaar-ad-')");
        // people: names / bios / designations only (login e-mails stay as they are)
        foreach (['name', 'designation', 'bio'] as $col) {
            Database::execute(
                "UPDATE users SET `$col` = REPLACE(REPLACE(`$col`, 'Gaur Ki Aavaj', 'Bharat Vistaar'), 'News Speaks', 'Bharat Vistaar')"
            );
        }
        // The previous brand's home-town category is not part of Bharat Vistaar's menu
        self::dropCategory('sultanpur');
        // About / legal pages: Hindi-only texts without the previous brand's claims, phone, address or live TV
        $file  = APP_ROOT . '/database/seed/pages-bharatvistaar.json';
        $pages = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        foreach ($pages as $pg) {
            Database::execute(
                'UPDATE pages SET title = :t, meta_desc = :d, body = :b WHERE slug = :s',
                [':t' => $pg['title'], ':d' => $pg['meta_desc'], ':b' => $pg['body'], ':s' => $pg['slug']]
            );
        }
        foreach (glob(APP_ROOT . '/storage/cache/*') ?: [] as $f) {
            if (is_file($f) && basename($f) !== '.htaccess') {
                @unlink($f);
            }
        }
    }

    /**
     * Bharat Vistaar → Blue Tick News in an existing database: every setting value, every text column
     * (stories, pages, ads, web stories, team …), the site's own tagline, colours (only if still the
     * previous defaults — a colour an admin picked by hand is kept), category colours, house-ad file
     * names, and each seed author's own @bharatvistaar.com e-mail. Real contact e-mails and social
     * profile links (config/brand.php) are left untouched — update those by hand if they change too.
     */
    private static function applyBlueTickNewsBrand(): void
    {
        self::replaceBrandText([
            'bharatvistaar.com' => 'blueticknews.com',
            'BharatVistaar'     => 'BlueTickNews',
            'BHARAT VISTAAR'    => 'BLUE TICK NEWS',
            'Bharat Vistaar'    => 'Blue Tick News',
            'भारत विस्तार'        => 'ब्लू टिक न्यूज़',
        ]);
        // tagline: only if it's still Bharat Vistaar's own default (an admin-edited tagline is kept)
        if (trim((string) Settings::raw('site_tagline')) === 'हर बड़ी खबर। सच, सिर्फ़ सच।') {
            Settings::set('site_tagline', Settings::brand('site_tagline'));
        }
        // colours: only the previous brand's defaults are replaced
        $previous = ['', '#e00000', '#111316', '#111111'];
        foreach (['brand_color', 'button_color', 'icon_color', 'menu_bar_color'] as $k) {
            if (in_array(strtolower(trim((string) Settings::raw($k))), $previous, true)) {
                Settings::set($k, Settings::brand($k));
            }
        }
        Database::execute(
            "UPDATE categories SET color = :c WHERE LOWER(color) = '#e00000'",
            [':c' => Settings::brand('brand_color')]
        );
        // house-ad banners carry the new name in their file path, ready for new artwork under that name
        Database::execute("UPDATE advertisements SET image = REPLACE(image, 'bharatvistaar-ad-', 'blueticknews-ad-')");
        // people: names / bios / designations, plus each seed author's own e-mail domain
        foreach (['name', 'designation', 'bio'] as $col) {
            Database::execute("UPDATE users SET `$col` = REPLACE(`$col`, 'Bharat Vistaar', 'Blue Tick News')");
        }
        Database::execute("UPDATE users SET email = REPLACE(email, '@bharatvistaar.com', '@blueticknews.com')");
        foreach (glob(APP_ROOT . '/storage/cache/*') ?: [] as $f) {
            if (is_file($f) && basename($f) !== '.htaccess') {
                @unlink($f);
            }
        }
    }

    /**
     * Removes a category from the site. With no stories, no sub-categories and no extra links it is deleted;
     * otherwise it is only switched off (hidden from the menu), so no story is lost. Safe to re-run.
     */
    private static function dropCategory(string $slug): void
    {
        $row = Database::selectOne('SELECT id FROM categories WHERE slug = :s', [':s' => $slug]);
        if ($row === null) {
            return;
        }
        $id   = (int) $row['id'];
        $used = (int) Database::scalar('SELECT COUNT(*) FROM articles WHERE category_id = :id', [':id' => $id])
              + (int) Database::scalar('SELECT COUNT(*) FROM article_category WHERE category_id = :id', [':id' => $id])
              + (int) Database::scalar('SELECT COUNT(*) FROM categories WHERE parent_id = :id', [':id' => $id]);
        Database::execute(
            $used > 0 ? 'UPDATE categories SET is_active = 0, show_in_menu = 0 WHERE id = :id' : 'DELETE FROM categories WHERE id = :id',
            [':id' => $id]
        );
    }

    /**
     * Old brand → Maheka Sansar in a database that still carries it: every setting value,
     * plus the house-ad banners (their image files were renamed to mahekasansar-ad-*).
     */
    private static function rebrandMahekaSansar(): void
    {
        $map = [
            'newsspeaks.in' => 'mahekasansar.com',
            'News Speaks'   => 'Maheka Sansar',
            'NEWS SPEAKS'   => 'MAHEKA SANSAR',
            'NewsSpeaks'    => 'MahekaSansar',
            'newsspeaks'    => 'mahekasansar',
            'न्यूज़ स्पीक्स'  => 'महका संसार',
        ];
        foreach (Settings::all() as $k => $v) {
            $new = strtr($v, $map);
            if ($new !== $v) {
                Settings::set($k, $new);
            }
        }
        foreach (Database::select('SELECT id, title, image, target_url FROM advertisements') as $ad) {
            $row = array_map(static fn ($v) => $v === null ? null : strtr((string) $v, $map), $ad);
            if ($row !== $ad) {
                Database::execute(
                    'UPDATE advertisements SET title = :t, image = :i, target_url = :u WHERE id = :id',
                    [':t' => $row['title'], ':i' => $row['image'], ':u' => $row['target_url'], ':id' => $ad['id']]
                );
            }
        }
        foreach (glob(APP_ROOT . '/storage/cache/*.cache') ?: [] as $f) {
            @unlink($f);
        }
    }

    /**
     * Replace old brand / contact text in a database that still carries it: every setting value
     * and every text column (stories, pages, ads, web stories, team …). File names such as
     * mahekasansar-ad-*.jpg are not in the maps, so uploaded images keep working. The users
     * table is left alone so no login e-mail changes.
     *
     * @param array<string,string> $map old text => new text
     */
    private static function replaceBrandText(array $map): void
    {
        foreach (Settings::all() as $k => $v) {
            $new = strtr($v, $map);
            if ($new !== $v) {
                Settings::set($k, $new);
            }
        }
        $columns = Database::select(
            "SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM INFORMATION_SCHEMA.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE()
                AND DATA_TYPE IN ('char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext')
                AND TABLE_NAME NOT IN ('settings', 'users')"
        );
        foreach ($columns as $col) {
            $expr   = '`' . $col['c'] . '`';
            $params = [];
            $i      = 0;
            foreach ($map as $from => $to) {
                $expr = "REPLACE($expr, :f$i, :t$i)";
                $params[":f$i"] = $from;
                $params[":t$i"] = $to;
                $i++;
            }
            Database::execute('UPDATE `' . $col['t'] . '` SET `' . $col['c'] . '` = ' . $expr, $params);
        }
        foreach (glob(APP_ROOT . '/storage/cache/*.cache') ?: [] as $f) {
            @unlink($f);
        }
    }

    /**
     * Bharat Vistaar's menu: राजस्थान becomes सुल्तानपुर (slug sultanpur); बिहार, मध्य प्रदेश and
     * छत्तीसगढ़ join the menu bar beside the other home states; the राज्य drop-down, its states, गुजरात and महाराष्ट्र are removed (only switched off if a category already holds stories, so none is lost).
     * Every other category keeps its place in the order. Safe to re-run.
     */
    private static function applyBrandCategories(): void
    {
        if (Database::selectOne("SELECT id FROM categories WHERE slug = 'sultanpur'") === null) {
            Database::execute(
                "UPDATE categories SET name = 'सुल्तानपुर', slug = 'sultanpur', meta_title = 'सुल्तानपुर समाचार',
                        meta_desc = 'सुल्तानपुर की ताज़ा खबरें — शहर, सरकार और स्थानीय मामले।' WHERE slug = 'rajasthan'"
            );
        }
        Database::execute("UPDATE categories SET parent_id = NULL WHERE slug IN ('bihar', 'madhya-pradesh', 'chhattisgarh')");
        foreach (['jammu-kashmir', 'punjab', 'west-bengal', 'haryana', 'himachal-pradesh', 'states', 'gujarat', 'maharashtra'] as $slug) {
            $row = Database::selectOne('SELECT id FROM categories WHERE slug = :s', [':s' => $slug]);
            if ($row === null) {
                continue;
            }
            $used = (int) Database::scalar('SELECT COUNT(*) FROM articles WHERE category_id = :id', [':id' => $row['id']]) > 0;
            Database::execute(
                $used ? 'UPDATE categories SET is_active = 0, show_in_menu = 0 WHERE id = :id' : 'DELETE FROM categories WHERE id = :id',
                [':id' => $row['id']]
            );
        }
        $order = [
            'india', 'world', 'sultanpur', 'uttar-pradesh', 'delhi', 'bihar',
            'madhya-pradesh', 'chhattisgarh', 'uttarakhand', 'politics', 'business', 'crime', 'sports',
            'entertainment', 'education-career', 'spiritual', 'opinion',
        ];
        foreach ($order as $i => $slug) {
            Database::execute('UPDATE categories SET position = :p WHERE slug = :s AND parent_id IS NULL', [':p' => $i + 1, ':s' => $slug]);
        }
        foreach (glob(APP_ROOT . '/storage/cache/*.cache') ?: [] as $f) {
            @unlink($f);
        }
    }

    /**
     * Bharat Vistaar's own contact details (config/brand.php), the About Us text, and the logo's
     * red for icons — over whatever the previous brand left in the database.
     */
    private static function applyBrandContact(): void
    {
        self::replaceBrandText([
            'mahekasansar@gmail.com'                                           => 'bharatvistaarnews@gmail.com',
            '+91 9799921111'                                                   => '',
            'Behind Ansal Plaza, Stadium Shopping Centre, Jodhpur, Rajasthan' => '',
        ]);
        Settings::setMany([
            'contact_email'         => Settings::brand('contact_email'),
            'contact_ads_email'     => Settings::brand('contact_ads_email'),
            'contact_general_email' => Settings::brand('contact_general_email'),
            'contact_phone'         => Settings::brand('contact_phone'),
            'contact_address'       => Settings::brand('contact_address'),
            'contact_timings'       => Settings::brand('contact_timings'),
            'editorial_email'       => Settings::brand('editorial_email'),
            'editor_name'           => Settings::brand('editor_name'),   // the old brand's chief editor is not shown
        ]);
        if (in_array(strtolower(trim((string) Settings::raw('icon_color'))), ['', '#3a9a14'], true)) {
            Settings::set('icon_color', Settings::brand('icon_color'));
        }
        $file  = APP_ROOT . '/database/seed/pages-bharatvistaar.json';
        $pages = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        foreach ($pages as $p) {
            Database::execute(
                'UPDATE pages SET title = :t, meta_desc = :d, body = :b WHERE slug = :s',
                [':t' => $p['title'], ':d' => $p['meta_desc'], ':b' => $p['body'], ':s' => $p['slug']]
            );
        }
    }

    /**
     * Maheka Sansar's menu: these categories in this order, the states under राज्य.
     * Existing slugs are renamed in place (their URLs keep working); any other category is
     * deleted when it holds no stories, otherwise only switched off so no story is lost.
     */
    private static function applyCategoryList(): void
    {
        // under राज्य; the six big states sit in the menu bar on their own (below)
        $states = [
            'chhattisgarh' => 'छत्तीसगढ़', 'jammu-kashmir' => 'जम्मू और कश्मीर', 'punjab' => 'पंजाब',
            'west-bengal' => 'पश्चिम बंगाल', 'bihar' => 'बिहार', 'madhya-pradesh' => 'मध्य प्रदेश',
            'haryana' => 'हरियाणा', 'himachal-pradesh' => 'हिमाचल प्रदेश',
        ];
        $local = static fn (string $n): array => [$n, $n . ' की ताज़ा खबरें — शहर, सरकार और स्थानीय मामले।'];
        $top = [
            'india'            => ['राष्ट्रीय', 'देश की ताज़ा खबरें — सरकार, नीतियां और राष्ट्रीय मामले।'],
            'world'            => ['अंतर्राष्ट्रीय', 'दुनिया भर की खबरें — कूटनीति, संघर्ष और वैश्विक घटनाएं।'],
            'states'           => ['राज्य', 'बिहार, मध्य प्रदेश, पंजाब, हरियाणा समेत सभी राज्यों की खबरें।'],
            'rajasthan'        => $local('राजस्थान'),
            'uttar-pradesh'    => $local('उत्तर प्रदेश'),
            'gujarat'          => $local('गुजरात'),
            'delhi'            => $local('दिल्ली'),
            'maharashtra'      => $local('महाराष्ट्र'),
            'uttarakhand'      => $local('उत्तराखंड'),
            'politics'         => ['राजनीति', 'राजनीतिक खबरें — पार्टियां, नेता, चुनाव और नीतियां।'],
            'business'         => ['बिज़नेस', 'बाज़ार, अर्थव्यवस्था, कंपनियां और पैसे से जुड़ी खबरें।'],
            'crime'            => ['क्राइम', 'अपराध, पुलिस और अदालत से जुड़ी खबरें।'],
            'sports'           => ['खेल', 'क्रिकेट, फ़ुटबॉल और सभी खेलों की खबरें।'],
            'entertainment'    => ['मनोरंजन', 'बॉलीवुड, OTT, टीवी और सितारों की खबरें।'],
            'education-career' => ['जॉब / करियर', 'सरकारी नौकरियां, भर्ती, परीक्षाएं और करियर।'],
            'spiritual'        => ['आध्यात्मिक', 'धर्म, आस्था, त्योहार और अध्यात्म।'],
            'opinion'          => ['संपादकीय', 'संपादकीय, विचार और विशेषज्ञों के लेख।'],
        ];

        $upsert = static function (string $slug, string $name, ?int $parentId, int $pos, string $desc = ''): int {
            $row = Database::selectOne('SELECT id FROM categories WHERE slug = :s', [':s' => $slug]);
            $vals = [':n' => $name, ':p' => $parentId, ':pos' => $pos, ':mt' => $name . ' समाचार', ':md' => $desc !== '' ? $desc : $name . ' की ताज़ा खबरें।'];
            if ($row !== null) {
                Database::execute(
                    'UPDATE categories SET name = :n, parent_id = :p, position = :pos, is_active = 1, show_in_menu = 1,
                            meta_title = :mt, meta_desc = :md WHERE id = :id',
                    $vals + [':id' => $row['id']]
                );
                return (int) $row['id'];
            }
            Database::execute(
                "INSERT INTO categories (name, slug, parent_id, color, position, is_active, show_in_menu, meta_title, meta_desc)
                 VALUES (:n, :s, :p, '#e00000', :pos, 1, 1, :mt, :md)",
                $vals + [':s' => $slug]
            );
            return (int) Database::scalar('SELECT id FROM categories WHERE slug = :s', [':s' => $slug]);
        };

        $keep = [];
        $pos = 0;
        foreach ($top as $slug => [$name, $desc]) {
            $id = $upsert($slug, $name, null, ++$pos, $desc);
            $keep[] = $id;
            if ($slug === 'states') {
                $sp = 0;
                foreach ($states as $sSlug => $sName) {
                    $keep[] = $upsert($sSlug, $sName, $id, ++$sp, $sName . ' की ताज़ा खबरें — शहर, सरकार और स्थानीय मामले।');
                }
            }
        }

        foreach (Database::select('SELECT id FROM categories') as $c) {
            $id = (int) $c['id'];
            if (in_array($id, $keep, true)) {
                continue;
            }
            $used = (int) Database::scalar(
                'SELECT (SELECT COUNT(*) FROM articles WHERE category_id = :a) + (SELECT COUNT(*) FROM article_category WHERE category_id = :b)',
                [':a' => $id, ':b' => $id]
            );
            if ($used === 0) {
                Database::execute('DELETE FROM categories WHERE id = :id', [':id' => $id]);
            } else {
                Database::execute('UPDATE categories SET is_active = 0, show_in_menu = 0 WHERE id = :id', [':id' => $id]);
            }
        }
    }

    /** Official name + contact details (settings). */
    private static function applyContactDetails(): void
    {
        Settings::setMany([
            'site_name'             => Settings::brand('site_name'),
            'contact_email'         => Settings::brand('contact_email'),
            'contact_ads_email'     => Settings::brand('contact_ads_email'),
            'contact_general_email' => Settings::brand('contact_general_email'),
            'contact_phone'         => Settings::brand('contact_phone'),
            'contact_address'       => Settings::brand('contact_address'),
            'editor_name'           => Settings::brand('editor_name'),
        ]);
    }

    /**
     * Publish a batch of articles from a JSON file (array of objects with category slug,
     * slug, title, subtitle, content, image, image_caption, source, meta_*, event_date).
     * Existing slugs are skipped, so re-running is harmless.
     */
    private static function seedArticles(string $file): void
    {
        $items = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (!is_array($items)) {
            return;
        }

        $catIds = [];
        foreach (Database::select('SELECT id, slug FROM categories') as $c) {
            $catIds[$c['slug']] = (int) $c['id'];
        }
        $adminId = (int) (Database::scalar("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1") ?: 1);
        $deskFor = ['crime' => 'city-news-desk'];

        // Home-page flags: lead story per category gets featured/breaking, second gets trending.
        $featured = ['india', 'politics', 'sports', 'entertainment', 'world'];
        $breaking = ['india', 'world', 'sports', 'business', 'city-news', 'crime'];
        $trending = ['india', 'politics', 'sports', 'entertainment', 'technology', 'viral'];

        $now = time();
        $position = [];
        foreach ($items as $i => $a) {
            $cat = (string) ($a['category'] ?? '');
            if (!isset($catIds[$cat]) || empty($a['slug']) || empty($a['title']) || empty($a['content'])) {
                continue;
            }
            if (Articles::slugExists((string) $a['slug'])) {
                continue;
            }
            $n = $position[$cat] = ($position[$cat] ?? -1) + 1;

            $desk = $deskFor[$cat] ?? ($cat . '-desk');
            $authorId = (int) (Database::scalar('SELECT id FROM users WHERE username = :u', [':u' => $desk]) ?: $adminId);

            // Publish on the event date, newest first within a category, never in the future.
            $day = strtotime((string) ($a['event_date'] ?? '')) ?: $now;
            $ts  = min($day + 19 * 3600 - $n * 1500 - ($i % 7) * 240, $now - $i * 90);

            $words = count(preg_split('/\s+/u', trim(strip_tags((string) $a['content']))) ?: []);
            $id = Articles::create([
                'title'          => $a['title'],
                'slug'           => $a['slug'],
                'subtitle'       => $a['subtitle'] ?? '',
                'content'        => $a['content'],
                'featured_image' => $a['image'] ?? '',
                'image_caption'  => $a['image_caption'] ?? '',
                'category_id'    => $catIds[$cat],
                'author_id'      => $authorId,
                'type'           => $cat === 'photos' ? 'photo' : 'article',
                'status'         => 'published',
                'is_featured'    => $n === 0 && in_array($cat, $featured, true),
                'is_breaking'    => $n === 0 && in_array($cat, $breaking, true),
                'is_trending'    => $n === 1 && in_array($cat, $trending, true),
                'reading_time'   => (int) ceil($words / 200),
                'source'         => $a['source'] ?? '',
                'meta_title'     => $a['meta_title'] ?? '',
                'meta_desc'      => $a['meta_desc'] ?? '',
                'meta_keywords'  => $a['meta_keywords'] ?? '',
                'published_at'   => date('Y-m-d H:i:s', $ts),
            ]);
            Articles::setCategories($id, [], $catIds[$cat]);
        }

        foreach (glob(APP_ROOT . '/storage/cache/home_*.cache') ?: [] as $f) {
            @unlink($f);
        }
    }

    /**
     * Take every existing web story off the site (kept as draft, nothing deleted) and
     * publish the stories from a JSON file instead.
     */
    private static function replaceWebStories(string $file, bool $replace = true): void
    {
        $stories = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (!is_array($stories) || $stories === []) {
            return;
        }

        // $replace = false adds the stories after the ones already live, without hiding or un-featuring them.
        $offset = 0;
        if ($replace) {
            Database::execute("UPDATE web_stories SET status = 'draft', is_featured = 0 WHERE status = 'published'");
        } else {
            $offset = (int) Database::scalar('SELECT COALESCE(MAX(position), 0) FROM web_stories');
        }

        $now = time();
        foreach (array_values($stories) as $i => $s) {
            if (empty($s['slug']) || empty($s['title']) || empty($s['slides']) || WebStories::slugTaken((string) $s['slug'])) {
                continue;
            }
            $slides = array_map(static fn (array $sl): array => [
                'img'     => (string) ($sl['img'] ?? ''),
                'heading' => (string) ($sl['heading'] ?? ''),
                'body'    => (string) ($sl['body'] ?? ''),
                'source'  => (string) ($sl['source'] ?? ''),
            ], $s['slides']);
            WebStories::create([
                'title'        => $s['title'],
                'slug'         => $s['slug'],
                'sub'          => $s['sub'] ?? '',
                'cover_image'  => $s['cover_image'] ?? ($slides[0]['img'] ?? ''),
                'slides'       => $slides,
                'status'       => 'published',
                'is_featured'  => $replace && $i < 3 ? 1 : 0,
                'position'     => $offset + $i + 1,
                'meta_title'   => $s['meta_title'] ?? '',
                'meta_desc'    => $s['meta_desc'] ?? '',
                'published_at' => date('Y-m-d H:i:s', $now - $i * 600),
            ]);
        }

        foreach (glob(APP_ROOT . '/storage/cache/home_*.cache') ?: [] as $f) {
            @unlink($f);
        }
    }

    /** Replace every active ad creative with Maheka Sansar's own "advertise with us" banners. */
    private static function houseAds(): void
    {
        $wide = "/assets/uploads/ads/mahekasansar-ad-wide-1-v3.jpg\n/assets/uploads/ads/mahekasansar-ad-wide-2-v3.jpg";
        $box  = '/assets/uploads/ads/mahekasansar-ad-box-v3.jpg';
        foreach (Database::select('SELECT id, placement FROM advertisements WHERE is_active = 1') as $ad) {
            $isBox = str_starts_with($ad['placement'], 'sidebar_') || str_starts_with($ad['placement'], 'home_box_');
            Database::execute(
                'UPDATE advertisements SET title = :t, image = :i, target_url = :u, html_code = NULL WHERE id = :id',
                [
                    ':t'  => Settings::brand('site_name') . ' — यहाँ विज्ञापन दें',
                    ':i'  => $isBox ? $box : $wide,
                    ':u'  => '/advertise.php',
                    ':id' => $ad['id'],
                ]
            );
        }
    }

    /**
     * The trending topics are a menu since navigation v2 (Admin → Navigation). When the demo's topics change here, the
     * menu follows, but only while it still holds exactly the previous topics (an admin's own edits are never touched).
     */
    private static function retagTrendingMenu(string $old, string $new): void
    {
        try {
            $menu = (int) Database::scalar("SELECT id FROM nav_menus WHERE slug = 'trending-topics'");
        } catch (\Throwable) {
            return;                                        // navigation v2 not migrated yet: the migration reads the setting
        }
        $split = static fn (string $s): array => array_values(array_filter(array_map('trim', explode(',', $s))));
        $labels = array_map('strval', array_column(Database::select('SELECT label FROM nav_items WHERE menu_id = :m ORDER BY position, id', [':m' => $menu]), 'label'));
        if ($menu <= 0 || $labels !== $split($old)) {
            return;
        }
        Database::execute('DELETE FROM nav_items WHERE menu_id = :m', [':m' => $menu]);
        foreach ($split($new) as $i => $t) {
            Database::execute("INSERT INTO nav_items (menu, menu_id, parent_id, label, type, url, position, is_active, new_tab, created_at)
                               VALUES (:k, :m, NULL, :l, 'internal', :u, :p, 1, 0, NOW())",
                [':k' => 'm' . $menu, ':m' => $menu, ':l' => mb_substr($t, 0, 120), ':u' => '/search?q=' . urlencode($t), ':p' => ($i + 1) * 10]);
        }
        Nav::flush();
    }

    /** Hindi text for static pages, category SEO fields, site taglines and the TV schedule. */
    private static function applyHindiContent(string $file): void
    {
        $d = json_decode((string) file_get_contents($file), true);
        if (!is_array($d)) {
            return;
        }
        foreach ($d['pages'] ?? [] as $p) {
            if (!empty($p['slug']) && !empty($p['title']) && Pages::bySlug((string) $p['slug']) !== null) {
                Pages::save((string) $p['slug'], ['title' => $p['title'], 'meta_desc' => $p['meta_desc'] ?? '', 'body' => $p['body'] ?? '']);
            }
        }
        foreach ($d['categories'] ?? [] as $c) {
            if (!empty($c['slug'])) {
                Database::execute(
                    'UPDATE categories SET description = :d, meta_title = :t, meta_desc = :m WHERE slug = :s',
                    [':d' => $c['description'] ?? null, ':t' => $c['meta_title'] ?? null, ':m' => $c['meta_desc'] ?? null, ':s' => $c['slug']]
                );
            }
        }
        foreach ($d['settings'] ?? [] as $row) {
            if (in_array($row['setting_key'] ?? '', ['site_tagline', 'default_meta_desc', 'footer_about', 'trending_tags', 'contact_address'], true)) {
                $before = (string) (Settings::raw((string) $row['setting_key']) ?? '');
                Settings::set($row['setting_key'], (string) $row['setting_value']);
                if ($row['setting_key'] === 'trending_tags') {
                    self::retagTrendingMenu($before, (string) $row['setting_value']);
                }
            }
        }
        foreach ($d['users'] ?? [] as $u) {
            $row = empty($u['username']) ? null : Database::selectOne('SELECT id, name, designation, bio FROM users WHERE username = :u', [':u' => $u['username']]);
            if ($row !== null) {
                Database::execute(
                    'UPDATE users SET name = :n, designation = :d, bio = :b WHERE id = :id',
                    [':n' => $u['name'] ?? $row['name'], ':d' => $u['designation'] ?? $row['designation'], ':b' => $u['bio'] ?? $row['bio'], ':id' => $row['id']]
                );
            }
        }
        foreach ($d['team_members'] ?? [] as $t) {
            if (!empty($t['name'])) {
                Database::execute('UPDATE team_members SET designation = :d, bio = :b WHERE name = :n', [':d' => $t['designation'], ':b' => $t['bio'], ':n' => $t['name']]);
            }
        }
        foreach ($d['tv_schedule'] ?? [] as $t) {
            if (!empty($t['id'])) {
                Database::execute('UPDATE tv_schedule SET title = :t, time_label = :l WHERE id = :id', [':t' => $t['title'], ':l' => $t['time_label'], ':id' => $t['id']]);
            }
        }
        foreach (glob(APP_ROOT . '/storage/cache/home_*.cache') ?: [] as $f) {
            @unlink($f);
        }
    }
}
