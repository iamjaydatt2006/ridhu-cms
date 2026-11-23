<?php

declare(strict_types=1);

namespace App;

/**
 * Read access to users (authors / reporters) for admin selects and stats.
 */
final class Users
{
    /** Users who can be set as an article author. */
    public static function authors(): array
    {
        return Database::select(
            "SELECT id, name, role FROM users
              WHERE status = 'active' AND role IN ('admin','editor','reporter','author')
              ORDER BY name ASC"
        );
    }

    public static function countByRole(string ...$roles): int
    {
        if ($roles === []) {
            return (int) Database::scalar('SELECT COUNT(*) FROM users');
        }
        $in = implode(',', array_fill(0, count($roles), '?'));
        return (int) Database::scalar("SELECT COUNT(*) FROM users WHERE role IN ($in)", $roles);
    }

    /** All users for the admin people-management list. */
    public static function all(): array
    {
        return Database::select(
            "SELECT id, name, email, username, role, designation, status, last_login, created_at, avatar,
                    " . Collab\Credits::publishedCountSql() . " AS article_count
               FROM users
              ORDER BY FIELD(role,'admin','editor','reporter','author'), name ASC"
        );
    }

    /**
     * One page of users for the admin list, with optional search and role filter.
     * Order is deterministic: role rank, name, then id.
     */
    public static function page(int $limit, int $offset, string $q = '', string $role = ''): array
    {
        [$where, $params] = self::filter($q, $role);
        return Database::select(
            "SELECT id, name, email, username, role, designation, status, last_login, created_at, avatar,
                    " . Collab\Credits::publishedCountSql() . " AS article_count
               FROM users {$where}
              ORDER BY FIELD(role,'admin','editor','reporter','author'), name ASC, id ASC
              LIMIT " . max(1, $limit) . ' OFFSET ' . max(0, $offset),
            $params
        );
    }

    public static function count(string $q = '', string $role = ''): int
    {
        [$where, $params] = self::filter($q, $role);
        return (int) Database::scalar("SELECT COUNT(*) FROM users {$where}", $params);
    }

    /** @return array{0:string,1:array<string,string>} */
    public static function filter(string $q, string $role): array
    {
        $where  = 'WHERE 1 = 1';
        $params = [];
        if ($q !== '') {
            $where .= ' AND (name LIKE :q1 OR email LIKE :q2 OR username LIKE :q3)';
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $params += [':q1' => $like, ':q2' => $like, ':q3' => $like];
        }
        if (in_array($role, ['admin', 'editor', 'reporter', 'author'], true)) {
            $where .= ' AND role = :role';
            $params[':role'] = $role;
        }
        return [$where, $params];
    }

    /**
     * A profile photo as stored: '' (the initial is shown), "/assets/uploads/…" for a picture in the media library, or an
     * https/http image address. Returns null for anything else: a file that does not exist, a path outside the
     * uploads, a script or another file type (only JPG, JPEG, PNG, WebP, GIF and AVIF pictures).
     */
    public static function normaliseAvatar(string $value): ?string
    {
        $v = trim($value);
        if ($v === '') {
            return '';
        }
        $url = avatar_url($v);
        if ($url === '') {
            return null;
        }
        if (preg_match('#^https?://#i', $v) && stripos($v, rtrim(base_url(), '/') . '/') !== 0) {
            return $v;                                       // an external picture
        }
        $own = rtrim(base_url(), '/');
        $path = (string) strtok(stripos($v, $own . '/') === 0 ? substr($v, strlen($own)) : $v, '?#');
        return '/' . ltrim($path, '/');                     // one form for local pictures: /assets/uploads/…
    }

    public static function find(int $id): ?array
    {
        return Database::selectOne('SELECT * FROM users WHERE id = :id', [':id' => $id]);
    }

    /** Public author profile by username (active users only). */
    public static function byUsername(string $username): ?array
    {
        return Database::selectOne(
            "SELECT id, name, username, avatar, bio, designation, social_twitter, social_fb, role, expertise, website, social_linkedin, social_instagram, social_youtube
               FROM users WHERE username = :u AND status = 'active'",
            [':u' => $username]
        );
    }

    /** True if the email or username is already taken (excluding $exceptId). */
    public static function loginTaken(string $email, string $username, int $exceptId = 0): bool
    {
        return (int) Database::scalar(
            'SELECT COUNT(*) FROM users WHERE (email = :e OR username = :u) AND id <> :ex',
            [':e' => $email, ':u' => $username, ':ex' => $exceptId]
        ) > 0;
    }

    /** @return int new user id */
    public static function create(array $d): int
    {
        SitemapStore::dirty(['author']);   // sitemaps and feeds follow content changes
        Database::execute(
            "INSERT INTO users (name, email, username, password_hash, role, designation, bio, avatar, social_twitter, social_fb, status, created_at)
             VALUES (:name, :email, :username, :hash, :role, :desig, :bio, :avatar, :tw, :fb, :status, NOW())",
            [
                ':name'     => $d['name'],
                ':email'    => $d['email'],
                ':username' => $d['username'],
                ':hash'     => password_hash((string) $d['password'], PASSWORD_BCRYPT),
                ':role'     => $d['role'],
                ':desig'    => $d['designation'] ?? '',
                ':bio'      => $d['bio'] ?? '',
                ':avatar'   => $d['avatar'] ?? '',
                ':tw'       => $d['social_twitter'] ?? '',
                ':fb'       => $d['social_fb'] ?? '',
                ':status'   => $d['status'] ?? 'active',
            ]
        );
        $id = (int) Database::pdo()->lastInsertId();
        // a public address made from the name; reporters and authors are public authors from the start, other staff
        // only when switched on (Users → edit → Public author profile)
        try {
            Database::execute('UPDATE users SET author_slug = :s, author_public = :p WHERE id = :id',
                [':s' => Authors::uniqueSlug((string) $d['name'], $id), ':p' => in_array($d['role'], ['reporter', 'author'], true) ? 1 : 0, ':id' => $id]);
            Authors::flush();
        } catch (\Throwable $e) {
            error_log('[authors] slug for new account: ' . $e->getMessage());   // before the migration: set by it later
        }
        return $id;
    }

    /** Store a new password (bcrypt). The caller checks it against App\PasswordPolicy first. */
    public static function setPassword(int $id, string $password): void
    {
        Database::execute('UPDATE users SET password_hash = :h WHERE id = :id', [':h' => password_hash($password, PASSWORD_BCRYPT), ':id' => $id]);
    }

    public static function update(int $id, array $d): void
    {
        SitemapStore::dirty(['author']);   // sitemaps and feeds follow content changes
        $sql    = "UPDATE users SET name = :name, email = :email, username = :username, role = :role, designation = :desig, status = :status";
        $params = [
            ':name' => $d['name'], ':email' => $d['email'], ':username' => $d['username'],
            ':role' => $d['role'], ':desig' => $d['designation'] ?? '', ':status' => $d['status'] ?? 'active', ':id' => $id,
        ];
        foreach (['bio' => 'bio', 'avatar' => 'avatar', 'social_twitter' => 'social_twitter', 'social_fb' => 'social_fb', 'expertise' => 'expertise',
                  'website' => 'website', 'social_linkedin' => 'social_linkedin', 'social_instagram' => 'social_instagram', 'social_youtube' => 'social_youtube'] as $key => $col) {
            if (array_key_exists($key, $d)) {
                $sql .= ", $col = :$col";
                $params[":$col"] = (string) $d[$key];
            }
        }
        if (!empty($d['password'])) {
            $sql .= ", password_hash = :hash";
            $params[':hash'] = password_hash((string) $d['password'], PASSWORD_BCRYPT);
        }
        $sql .= " WHERE id = :id";
        Database::execute($sql, $params);
    }
}
