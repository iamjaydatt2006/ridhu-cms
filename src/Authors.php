<?php

declare(strict_types=1);

namespace App;

/**
 * Public author profiles: /author/ (directory) and /author/{slug}/ (archive).
 *
 * Authors are the existing staff accounts (table users); nothing is duplicated. The public part of an account:
 *  - users.author_slug    the address /author/{slug}/ (made from the name, editable, unique; never the login name)
 *  - users.author_public  1 = the profile and its archive are public and the byline links to it
 *  - users.author_schema  1 = structured data describes the person in full (url, image, job title, bio, profiles);
 *                         0 = only the name (bylines still need it)
 *  - name, avatar, designation, bio, expertise, website and social profile columns as entered in the admin.
 * An old address keeps working: author_slug_redirects maps it (and the login names that were public before
 * profiles had their own address) to the account, answered with a 301.
 *
 * Eligible = active staff account (admin, editor, reporter, author) with author_public = 1 and a slug. Email,
 * login name, password, internal ids and the account role are never shown publicly. Stories are attributed with
 * the existing byline relation (Collab\Credits: the primary author or a public credit role).
 */
final class Authors
{
    /** Allowed address: lowercase letters and digits in words joined by single hyphens. */
    public const SLUG_RE = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';
    public const SLUG_MAX = 80;

    /** Addresses that are not people (the directory's own words). */
    private const RESERVED = ['page', 'feed', 'search', 'all', 'index'];

    /** Columns shown on public pages and in structured data (no email, login name or password). */
    private const PUBLIC_COLS = 'u.id, u.name, u.username, u.author_slug, u.author_schema, u.avatar, u.designation, u.bio, u.expertise, u.website,
        u.social_twitter, u.social_fb, u.social_linkedin, u.social_instagram, u.social_youtube';

    /** SQL condition (alias u): an account that is a public author. */
    public static function eligibleSql(string $u = 'u'): string
    {
        return "$u.status = 'active' AND $u.role IN ('admin','editor','reporter','author') AND $u.author_public = 1 AND $u.author_slug IS NOT NULL AND $u.author_slug <> ''";
    }

    /** /author/{slug}/ */
    public static function url(string $slug): string
    {
        return base_url('author/' . rawurlencode($slug) . '/');
    }

    /** /author/ */
    public static function directoryUrl(): string
    {
        return base_url('author/');
    }

    /** @var array<string,array{slug:string,public:bool,schema:bool}>|null login name → public profile (one query a request) */
    private static ?array $map = null;

    /**
     * The public profile of an account by its login name (the key every byline query already has): slug, public,
     * schema. Null for unknown accounts. Loaded once per request for all accounts, so bylines cost no queries.
     * @return array{slug:string,public:bool,schema:bool}|null
     */
    public static function info(string $username): ?array
    {
        if (self::$map === null) {
            self::$map = [];
            try {
                self::ensureSlugs();
                foreach (Database::select("SELECT username, author_slug, author_schema, (" . self::eligibleSql('users') . ") AS pub FROM users") as $r) {
                    self::$map[(string) $r['username']] = ['slug' => (string) ($r['author_slug'] ?? ''), 'public' => (bool) $r['pub'], 'schema' => (int) $r['author_schema'] === 1];
                }
            } catch (\Throwable) {
                self::$map = [];                            // before the migration ran: no profile is public
            }
        }
        return self::$map[$username] ?? null;
    }

    /** Forget the cached map (after a profile changed in this request). */
    public static function flush(): void
    {
        self::$map = null;
        self::$ensured = false;
    }

    /** A public author by address, with public columns and the published story count. */
    public static function bySlug(string $slug): ?array
    {
        if (!preg_match(self::SLUG_RE, $slug)) {
            return null;
        }
        self::ensureSlugs();
        return Database::selectOne('SELECT ' . self::PUBLIC_COLS . ', (SELECT COUNT(*) FROM articles a WHERE a.status = \'published\' AND a.published_at <= NOW() AND '
            . Collab\Credits::creditsSqlFor('u.id') . ') AS stories FROM users u WHERE u.author_slug = :s AND ' . self::eligibleSql(), [':s' => $slug]);
    }

    /** Current address of an account reached by an old one (renamed slug, or the login name used before), or null. */
    public static function redirectFor(string $old): ?string
    {
        self::ensureSlugs();
        $s = Database::scalar('SELECT u.author_slug FROM author_slug_redirects r JOIN users u ON u.id = r.user_id WHERE r.old_slug = :o AND ' . self::eligibleSql(),
            [':o' => mb_strtolower($old)]);
        return is_string($s) && $s !== '' && $s !== mb_strtolower($old) ? $s : null;
    }

    /**
     * Directory page: public authors, most published stories first, then by name.
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    public static function directory(string $q, int $limit, int $offset): array
    {
        self::ensureSlugs();
        [$where, $p] = self::searchWhere($q);
        $total = (int) Database::scalar('SELECT COUNT(*) FROM users u WHERE ' . self::eligibleSql() . $where, $p);
        $items = $total === 0 ? [] : Database::select(
            'SELECT ' . self::PUBLIC_COLS . ', (SELECT COUNT(*) FROM articles a WHERE a.status = \'published\' AND a.published_at <= NOW() AND ' . Collab\Credits::creditsSqlFor('u.id') . ') AS stories
               FROM users u WHERE ' . self::eligibleSql() . $where . '
              ORDER BY stories DESC, u.name ASC, u.id ASC LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset), $p);
        return ['items' => $items, 'total' => $total];
    }

    /**
     * Other public authors credited on the same published stories (most shared stories first).
     * @return list<array<string,mixed>>
     */
    public static function related(int $userId, int $limit = 4): array
    {
        $roles = Collab\Credits::rolesIn();
        return Database::select(
            'SELECT ' . self::PUBLIC_COLS . ', COUNT(DISTINCT x.article_id) AS shared FROM users u
               JOIN article_authors x ON x.user_id = u.id AND x.role IN (' . $roles . ')
               JOIN article_authors mine ON mine.article_id = x.article_id AND mine.user_id = :me AND mine.role IN (' . $roles . ')
               JOIN articles a ON a.id = x.article_id AND a.status = \'published\' AND a.published_at <= NOW()
              WHERE u.id <> :me2 AND ' . self::eligibleSql() . '
              GROUP BY u.id ORDER BY shared DESC, u.name ASC LIMIT ' . max(1, min(12, $limit)),
            [':me' => $userId, ':me2' => $userId]
        );
    }

    /** @return array{0:string,1:array<string,string>} name search (LIKE, wildcards escaped) */
    private static function searchWhere(string $q): array
    {
        $q = trim(mb_substr($q, 0, 80));
        if ($q === '') {
            return ['', []];
        }
        $like = '%' . addcslashes($q, '%_\\') . '%';
        return [' AND (u.name LIKE :q OR u.designation LIKE :q2)', [':q' => $like, ':q2' => $like]];
    }

    // ------------------------------------------------------------------ addresses

    private static bool $ensured = false;

    /**
     * Accounts made without one (install.sql, demo data, the installer, scripts that insert users directly) get an
     * address once per request, exactly as the migration gives them: from the name, and the login name as a redirect.
     */
    public static function ensureSlugs(): void
    {
        if (self::$ensured) {
            return;
        }
        self::$ensured = true;
        try {
            $rows = Database::select("SELECT id, name, username, author_public FROM users WHERE author_slug IS NULL OR author_slug = '' ORDER BY id LIMIT 200");
        } catch (\Throwable) {
            return;                                         // before the migration ran
        }
        foreach ($rows as $u) {
            self::assignSlug($u);
        }
        if ($rows !== []) {
            self::$map = null;
        }
    }

    /** @param array{id:int|string,name:string,username:string,author_public:int|string} $u */
    private static function assignSlug(array $u): void
    {
        $slug = self::uniqueSlug((string) $u['name'], (int) $u['id']);
        Database::execute("UPDATE users SET author_slug = :s WHERE id = :id AND (author_slug IS NULL OR author_slug = '')", [':s' => $slug, ':id' => (int) $u['id']]);
        $login = strtolower((string) $u['username']);
        if ((int) $u['author_public'] === 1 && $login !== '' && $login !== $slug && preg_match('/^[a-z0-9][a-z0-9_.-]*$/', $login)
            && (int) Database::scalar('SELECT COUNT(*) FROM users WHERE author_slug = :s', [':s' => $login]) === 0) {
            Database::execute('INSERT IGNORE INTO author_slug_redirects (old_slug, user_id, created_at) VALUES (:o, :u, NOW())', [':o' => $login, ':u' => (int) $u['id']]);
        }
    }

    /** Check an address someone typed: [clean slug, error or '']. */
    public static function validateSlug(string $slug, int $userId): array
    {
        $slug = strtolower(trim($slug));
        if ($slug === '') {
            return ['', 'Enter an address.'];
        }
        if (strlen($slug) > self::SLUG_MAX || !preg_match(self::SLUG_RE, $slug)) {
            return [$slug, 'Use lowercase letters, numbers and single hyphens only (for example jaydatt-khodave), at most ' . self::SLUG_MAX . ' characters.'];
        }
        if (in_array($slug, self::RESERVED, true)) {
            return [$slug, 'That address is reserved; choose another.'];
        }
        if ((int) Database::scalar('SELECT COUNT(*) FROM users WHERE author_slug = :s AND id <> :id', [':s' => $slug, ':id' => $userId]) > 0) {
            return [$slug, 'Another profile already uses this address.'];
        }
        return [$slug, ''];
    }

    /** A free address made from a name (jaydatt-khodave, jaydatt-khodave-2 …). */
    public static function uniqueSlug(string $name, int $userId = 0): string
    {
        $base = slugify($name);
        if ($base === 'item' || $base === '' || in_array($base, self::RESERVED, true)) {
            $base = 'author';
        }
        $base = rtrim(substr($base, 0, self::SLUG_MAX - 4), '-');
        for ($i = 1; $i < 1000; $i++) {
            $try = $i === 1 ? $base : $base . '-' . $i;
            if ((int) Database::scalar('SELECT COUNT(*) FROM users WHERE author_slug = :s AND id <> :id', [':s' => $try, ':id' => $userId]) === 0) {
                return $try;
            }
        }
        return $base . '-' . bin2hex(random_bytes(3));
    }

    /**
     * Store a new address. The previous one keeps working as a 301 (author_slug_redirects); taking back an old address
     * of one's own removes its redirect.
     */
    public static function setSlug(int $userId, string $slug): void
    {
        $old = (string) (Database::scalar('SELECT author_slug FROM users WHERE id = :id', [':id' => $userId]) ?? '');
        if ($old === $slug) {
            return;
        }
        Database::execute('UPDATE users SET author_slug = :s WHERE id = :id', [':s' => $slug, ':id' => $userId]);
        if ($old !== '') {
            Database::execute('INSERT INTO author_slug_redirects (old_slug, user_id, created_at) VALUES (:o, :u, NOW()) ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), created_at = NOW()',
                [':o' => $old, ':u' => $userId]);
        }
        Database::execute('DELETE FROM author_slug_redirects WHERE old_slug = :s', [':s' => $slug]);
        SitemapStore::dirty(['author']);
        self::flush();
    }

    /** Public settings of an account (admins: Users → edit). */
    public static function setVisibility(int $userId, bool $public, bool $schema): void
    {
        Database::execute('UPDATE users SET author_public = :p, author_schema = :s WHERE id = :id', [':p' => $public ? 1 : 0, ':s' => $schema ? 1 : 0, ':id' => $userId]);
        SitemapStore::dirty(['author']);
        self::flush();
    }

    /** Published web stories of an author (newest first). */
    public static function webStories(int $userId, int $limit = 8): array
    {
        return Database::select(
            "SELECT s.id, s.title, s.slug, s.cover_image, s.poster_portrait, s.slides, s.published_at, s.live_mode, c.name AS category_name FROM web_stories s LEFT JOIN categories c ON c.id = s.category_id
              WHERE s.author_id = :u AND s.status = 'published' AND (s.published_at IS NULL OR s.published_at <= NOW()) ORDER BY s.published_at DESC, s.id DESC LIMIT " . max(1, min(24, $limit)),
            [':u' => $userId]
        );
    }

    /**
     * Migration (authors_v1, additive): the three columns, the redirect table, an address for every account, and
     * public = 1 for reporters and authors and for anyone with a public byline on a published story (others, such as
     * administrators who never wrote, stay private until switched on). Login names that were public addresses before
     * are kept as redirects to the new address.
     */
    public static function migrate(): void
    {
        $has = static fn (string $c): bool => (bool) Database::scalar(
            "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = :c", [':c' => $c]);
        if (!$has('author_slug')) {
            Database::execute('ALTER TABLE users ADD COLUMN author_slug VARCHAR(120) NULL AFTER username');
        }
        if (!$has('author_public')) {
            Database::execute('ALTER TABLE users ADD COLUMN author_public TINYINT(1) NOT NULL DEFAULT 1 AFTER author_slug');
            $roles = Collab\Credits::rolesIn();
            Database::execute("UPDATE users u SET u.author_public = CASE WHEN u.role IN ('reporter','author') OR EXISTS (
                    SELECT 1 FROM articles a WHERE a.status = 'published' AND (a.author_id = u.id OR EXISTS (SELECT 1 FROM article_authors aa WHERE aa.article_id = a.id AND aa.user_id = u.id AND aa.role IN ($roles)))
                ) THEN 1 ELSE 0 END");
        }
        if (!$has('author_schema')) {
            Database::execute('ALTER TABLE users ADD COLUMN author_schema TINYINT(1) NOT NULL DEFAULT 1 AFTER author_public');
        }
        if (!Database::scalar("SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND INDEX_NAME = 'uq_users_author_slug'")) {
            Database::execute('ALTER TABLE users ADD UNIQUE KEY uq_users_author_slug (author_slug)');
        }
        Database::execute("CREATE TABLE IF NOT EXISTS author_slug_redirects (
            old_slug VARCHAR(120) NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (old_slug),
            KEY idx_asr_user (user_id),
            CONSTRAINT fk_asr_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        foreach (Database::select("SELECT id, name, username, author_public FROM users WHERE author_slug IS NULL OR author_slug = '' ORDER BY id") as $u) {
            self::assignSlug($u);
        }
        self::flush();
    }
}
