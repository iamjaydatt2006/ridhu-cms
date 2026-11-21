<?php

declare(strict_types=1);

namespace App\Collab;

use App\Database;

/**
 * Public author credits of a story (table article_authors).
 *
 * The primary author is articles.author_id (author archive, feeds, older code); article_authors holds every credited
 * person with a role and a display order, and always contains the primary author. Only active accounts with a public
 * role (Config::publicRoles) appear on the site and in structured data; the visible byline and the JSON-LD are both
 * built from publicFor(), so they cannot disagree.
 */
final class Credits
{
    public const MAX = 12;

    private const COLS = 'aa.user_id, aa.role, aa.position, u.name, u.username, u.avatar, u.designation, u.bio, u.status, u.role AS account_role,
        u.social_twitter, u.social_fb, u.social_linkedin, u.social_instagram, u.social_youtube, u.website, u.expertise';

    /** @var array<int,list<array<string,mixed>>> */
    private static array $publicCache = [];

    /**
     * Every credit of a story, inactive accounts included (for the editor).
     * @return list<array<string,mixed>>
     */
    public static function forArticle(int $articleId): array
    {
        if ($articleId <= 0) {
            return [];
        }
        $rows = Database::select(
            'SELECT ' . self::COLS . ' FROM article_authors aa JOIN users u ON u.id = aa.user_id
              WHERE aa.article_id = :a ORDER BY aa.position ASC, aa.added_at ASC',
            [':a' => $articleId]
        );
        return $rows !== [] ? $rows : self::primaryOnly($articleId, false);
    }

    /**
     * A story without any credit rows (inserted directly, imported, older data): its primary author, as lead.
     * @return list<array<string,mixed>>
     */
    private static function primaryOnly(int $articleId, bool $activeOnly): array
    {
        if ((int) Database::scalar('SELECT COUNT(*) FROM article_authors WHERE article_id = :a', [':a' => $articleId]) > 0) {
            return [];
        }
        return Database::select(
            "SELECT u.id AS user_id, 'lead' AS role, 0 AS position, u.name, u.username, u.avatar, u.designation, u.bio, u.status, u.role AS account_role,
                    u.social_twitter, u.social_fb, u.social_linkedin, u.social_instagram, u.social_youtube, u.website, u.expertise
               FROM articles a JOIN users u ON u.id = a.author_id
              WHERE a.id = :a" . ($activeOnly ? " AND u.status = 'active'" : ''),
            [':a' => $articleId]
        );
    }

    /**
     * Credits readers see: active accounts with a public role, in the editor's order.
     * @return list<array<string,mixed>>
     */
    public static function publicFor(int $articleId): array
    {
        if ($articleId <= 0) {
            return [];
        }
        if (isset(self::$publicCache[$articleId])) {
            return self::$publicCache[$articleId];
        }
        $rows = Database::select(
            'SELECT ' . self::COLS . ' FROM article_authors aa JOIN users u ON u.id = aa.user_id
              WHERE aa.article_id = :a AND u.status = \'active\' AND aa.role IN (' . self::rolesIn() . ')
              ORDER BY aa.position ASC, aa.added_at ASC',
            [':a' => $articleId]
        );
        return self::$publicCache[$articleId] = $rows !== [] ? $rows : self::primaryOnly($articleId, true);
    }

    /**
     * Credits for an unsaved preview: the editor's list resolved against the users table, filtered like publicFor().
     * @param list<array{user_id:int,role:string}> $list
     * @return list<array<string,mixed>>
     */
    public static function publicFromList(array $list): array
    {
        $ids = array_map(static fn (array $c): int => (int) $c['user_id'], $list);
        if ($ids === []) {
            return [];
        }
        $users = [];
        foreach (Database::select('SELECT id AS user_id, name, username, avatar, designation, bio, status, role AS account_role,
                social_twitter, social_fb, social_linkedin, social_instagram, social_youtube, website, expertise
                FROM users WHERE id IN (' . implode(',', array_map('intval', $ids)) . ')') as $u) {
            $users[(int) $u['user_id']] = $u;
        }
        $out = [];
        foreach ($list as $i => $c) {
            $u = $users[(int) $c['user_id']] ?? null;
            if ($u !== null && $u['status'] === 'active' && Config::isPublicRole((string) $c['role'])) {
                $out[] = $u + ['role' => (string) $c['role'], 'position' => $i];
            }
        }
        return $out;
    }

    /** SQL list of the public roles (whitelisted names, safe to inline). */
    public static function rolesIn(): string
    {
        return implode(',', array_map(static fn (string $r): string => "'" . $r . "'", array_values(array_intersect(Config::publicRoles(), array_keys(Config::ROLES)))));
    }

    /** SQL: story `a` publicly credits user (int, inlined) — for the author archive, feeds and sitemaps. */
    public static function creditsSql(int $userId): string
    {
        return self::creditsSqlFor((string) (int) $userId);
    }

    /** creditsSql() for a column expression (e.g. users.id in a correlated sub-query). Only trusted SQL, never input. */
    public static function creditsSqlFor(string $userExpr): string
    {
        return "(a.author_id = {$userExpr} OR EXISTS (SELECT 1 FROM article_authors aa WHERE aa.article_id = a.id AND aa.user_id = {$userExpr} AND aa.role IN (" . self::rolesIn() . ')))';
    }

    /** Correlated sub-query: published stories credited to users.id (the number shown in lists and on profiles). */
    public static function publishedCountSql(): string
    {
        return "(SELECT COUNT(*) FROM articles a WHERE a.status = 'published' AND a.published_at <= NOW() AND " . self::creditsSqlFor('users.id') . ')';
    }

    /**
     * Read the author picker of the editor: authors[] = "userId:role" in display order, primary_author = user id.
     * Unknown accounts, unknown roles and repeated people are dropped (a person is credited once). Newly added people
     * must be active staff accounts; a credit that already exists is kept even if the account was suspended since
     * (it is hidden from readers, see publicFor), so saving never silently removes history.
     * @param list<array<string,mixed>> $current credits stored now (forArticle)
     * @return array{0:list<array{user_id:int,role:string}>,1:int,2:list<string>} [list, primary user id, errors]
     */
    public static function fromPost(array $post, array $current): array
    {
        $errors = [];
        $raw = array_slice(array_values(array_filter((array) ($post['authors'] ?? []), 'is_string')), 0, self::MAX + 5);
        $have = [];
        foreach ($current as $c) {
            $have[(int) $c['user_id']] = true;
        }
        $wanted = [];
        foreach ($raw as $item) {
            if (!preg_match('/^(\d{1,19}):([a-z_]{2,20})$/', $item, $m)) {
                continue;
            }
            $uid = (int) $m[1];
            $role = isset(Config::ROLES[$m[2]]) ? $m[2] : 'co_author';
            if (!isset($wanted[$uid])) {
                $wanted[$uid] = $role;              // duplicates: the first entry wins
            }
        }
        if (count($wanted) > self::MAX) {
            $errors[] = 'Credit at most ' . self::MAX . ' people on one story.';
            $wanted = array_slice($wanted, 0, self::MAX, true);
        }
        $users = [];
        if ($wanted !== []) {
            foreach (Database::select('SELECT id, name, status, role FROM users WHERE id IN (' . implode(',', array_map('intval', array_keys($wanted))) . ')') as $u) {
                $users[(int) $u['id']] = $u;
            }
        }
        $list = [];
        foreach ($wanted as $uid => $role) {
            $u = $users[$uid] ?? null;
            if ($u === null || $u['role'] === 'subscriber') {
                continue;                           // not a newsroom account
            }
            if ($u['status'] !== 'active' && !isset($have[$uid])) {
                $errors[] = $u['name'] . ' is suspended and cannot be added to a story.';
                continue;
            }
            $list[] = ['user_id' => $uid, 'role' => $role];
        }
        $primary = (int) ($post['primary_author'] ?? 0);
        $ids = array_column($list, 'user_id');
        if ($list === []) {
            $errors[] = 'Credit at least one author.';
        } elseif (!in_array($primary, $ids, true)) {
            $primary = $ids[0];
        }
        foreach ($list as $c) {
            if ($c['user_id'] === $primary) {
                if (!Config::isPublicRole($c['role'])) {
                    $errors[] = 'The primary author needs a role that is shown publicly (' . implode(', ', array_map([Config::class, 'roleLabel'], Config::publicRoles())) . ').';
                }
                if (($users[$primary]['status'] ?? 'active') !== 'active') {
                    $errors[] = ($users[$primary]['name'] ?? 'The primary author') . ' is suspended; choose an active primary author.';
                }
            }
        }
        return [$list, $primary, $errors];
    }

    /**
     * Store the credits of a story in the given order (inside the caller's transaction). People no longer listed are
     * removed; the primary author is always kept. Returns true when anything changed.
     * @param list<array{user_id:int,role:string}> $list
     */
    public static function save(int $articleId, array $list, int $primary, ?int $by): bool
    {
        if (!in_array($primary, array_column($list, 'user_id'), true)) {
            array_unshift($list, ['user_id' => $primary, 'role' => 'lead']);
        }
        $before = self::canonical(self::forArticle($articleId));
        $keep = array_map('intval', array_column($list, 'user_id'));
        Database::execute('DELETE FROM article_authors WHERE article_id = :a AND user_id NOT IN (' . implode(',', $keep) . ')', [':a' => $articleId]);
        foreach (array_values($list) as $pos => $c) {
            Database::execute(
                'INSERT INTO article_authors (article_id, user_id, role, position, added_by, added_at) VALUES (:a, :u, :r, :p, :b, NOW())
                 ON DUPLICATE KEY UPDATE role = VALUES(role), position = VALUES(position)',
                [':a' => $articleId, ':u' => (int) $c['user_id'], ':r' => $c['role'], ':p' => $pos, ':b' => $by]
            );
        }
        unset(self::$publicCache[$articleId]);
        $after = self::canonical(self::forArticle($articleId));
        if ($after !== $before && $before !== '') {
            Activity::log($articleId, 'credits', 'Byline: ' . self::describe($articleId));
        }
        return $after !== $before;
    }

    /** The primary author is always credited (new stories, bulk author changes, imports). */
    public static function ensurePrimary(int $articleId, int $authorId): void
    {
        if ($articleId <= 0 || $authorId <= 0) {
            return;
        }
        Database::execute(
            "INSERT IGNORE INTO article_authors (article_id, user_id, role, position, added_by, added_at)
             VALUES (:a, :u, 'lead', 0, NULL, NOW())",
            [':a' => $articleId, ':u' => $authorId]
        );
        unset(self::$publicCache[$articleId]);
    }

    /** A bulk "change author": the new person replaces the old primary author's credit (other credits stay). */
    public static function replacePrimary(int $articleId, int $oldId, int $newId): void
    {
        $role = (string) (Database::scalar('SELECT role FROM article_authors WHERE article_id = :a AND user_id = :u', [':a' => $articleId, ':u' => $oldId]) ?: 'lead');
        $pos  = (int) (Database::scalar('SELECT position FROM article_authors WHERE article_id = :a AND user_id = :u', [':a' => $articleId, ':u' => $oldId]) ?: 0);
        Database::execute('DELETE FROM article_authors WHERE article_id = :a AND user_id IN (:o, :n)', [':a' => $articleId, ':o' => $oldId, ':n' => $newId]);
        Database::execute(
            'INSERT INTO article_authors (article_id, user_id, role, position, added_by, added_at) VALUES (:a, :u, :r, :p, NULL, NOW())',
            [':a' => $articleId, ':u' => $newId, ':r' => Config::isPublicRole($role) ? $role : 'lead', ':p' => $pos]
        );
        unset(self::$publicCache[$articleId]);
    }

    /** "12:lead,40:co_author" — the credits as one comparable value (revisions, merges). */
    public static function canonical(array $credits): string
    {
        return implode(',', array_map(static fn (array $c): string => (int) $c['user_id'] . ':' . (string) $c['role'], $credits));
    }

    /** @return list<array{user_id:int,role:string}> */
    public static function parseCanonical(string $v): array
    {
        $out = [];
        foreach (array_filter(explode(',', $v)) as $p) {
            if (preg_match('/^(\d+):([a-z_]+)$/', $p, $m) && isset(Config::ROLES[$m[2]])) {
                $out[] = ['user_id' => (int) $m[1], 'role' => $m[2]];
            }
        }
        return $out;
    }

    /** "Asha Verma (Lead author), Ravi Kumar (Photographer)" */
    public static function describe(int $articleId): string
    {
        return self::describeList(self::forArticle($articleId));
    }

    public static function describeList(array $credits): string
    {
        $names = self::names(array_column($credits, 'user_id'));
        return implode(', ', array_map(static fn (array $c): string => ($names[(int) $c['user_id']] ?? ('#' . (int) $c['user_id'])) . ' (' . Config::roleLabel((string) $c['role']) . ')', $credits));
    }

    /** @param list<int> $ids @return array<int,string> */
    public static function names(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (Database::select('SELECT id, name FROM users WHERE id IN (' . implode(',', $ids) . ')') as $u) {
            $out[(int) $u['id']] = (string) $u['name'];
        }
        return $out;
    }

    /** A credit row in the shape of the story's author_* columns (author box, App\Seo::person). */
    public static function asAuthor(array $c): array
    {
        return [
            'author_name' => (string) ($c['name'] ?? ''), 'author_username' => (string) ($c['username'] ?? ''), 'author_avatar' => (string) ($c['avatar'] ?? ''),
            'author_designation' => (string) ($c['designation'] ?? ''), 'author_bio' => (string) ($c['bio'] ?? ''),
            'author_twitter' => (string) ($c['social_twitter'] ?? ''), 'author_fb' => (string) ($c['social_fb'] ?? ''), 'author_linkedin' => (string) ($c['social_linkedin'] ?? ''),
            'author_instagram' => (string) ($c['social_instagram'] ?? ''), 'author_youtube' => (string) ($c['social_youtube'] ?? ''), 'author_website' => (string) ($c['website'] ?? ''),
            'author_expertise' => (string) ($c['expertise'] ?? ''), 'credit_role' => (string) ($c['role'] ?? 'lead'),
        ];
    }

    /** A credit row in the shape of App\Seo::person(). */
    public static function asPerson(array $c): array
    {
        return [
            'name' => (string) ($c['name'] ?? ''), 'username' => (string) ($c['username'] ?? ''), 'avatar' => (string) ($c['avatar'] ?? ''),
            'designation' => (string) ($c['designation'] ?? ''), 'bio' => (string) ($c['bio'] ?? ''),
            'social_twitter' => (string) ($c['social_twitter'] ?? ''), 'social_fb' => (string) ($c['social_fb'] ?? ''), 'expertise' => (string) ($c['expertise'] ?? ''),
            'website' => (string) ($c['website'] ?? ''), 'social_linkedin' => (string) ($c['social_linkedin'] ?? ''),
            'social_instagram' => (string) ($c['social_instagram'] ?? ''), 'social_youtube' => (string) ($c['social_youtube'] ?? ''),
        ];
    }

    public static function flush(): void
    {
        self::$publicCache = [];
    }
}
