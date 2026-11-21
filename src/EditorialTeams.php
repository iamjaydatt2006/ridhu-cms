<?php

declare(strict_types=1);

namespace App;

/**
 * Editorial teams (desks, bureaus): Admin → Live Blogs → Editorial teams.
 *
 * A team is its own record: a name, an optional description, active or inactive, and its members (staff accounts).
 * Live blogs are linked to teams (live_blog_teams); a reporter or author may work on a live blog they created or one
 * linked to a team they belong to. A team is never the author of a story: authors and credits stay in articles /
 * article_authors, and account permissions stay in users.role.
 *
 * Before v1 the "Editorial team" of a live blog was a list of user ids in live_blogs.team (usually desk accounts such
 * as a "Business Desk" login). The migration turns every account named there, and every staff account that is a desk
 * (Seo::isDeskAccount), into a team of the same name with that account as its member, and links each live blog to the
 * teams its old value named. live_blogs.team itself is left as it was.
 */
final class EditorialTeams
{
    public const VERSION = 'live_teams_v1';
    public const MAX_PER_BLOG = 10;

    public static function ensure(): void
    {
        Database::execute("CREATE TABLE IF NOT EXISTS editorial_teams (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(80) NOT NULL,
            description VARCHAR(255) NULL,
            status ENUM('active','inactive') NOT NULL DEFAULT 'active',
            created_by BIGINT UNSIGNED NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_et_name (name),
            KEY idx_et_status (status, name),
            CONSTRAINT fk_et_creator FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        Database::execute("CREATE TABLE IF NOT EXISTS editorial_team_members (
            team_id INT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            added_at DATETIME NOT NULL,
            PRIMARY KEY (team_id, user_id),
            KEY idx_etm_user (user_id),
            CONSTRAINT fk_etm_team FOREIGN KEY (team_id) REFERENCES editorial_teams (id) ON DELETE CASCADE,
            CONSTRAINT fk_etm_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        Database::execute("CREATE TABLE IF NOT EXISTS live_blog_teams (
            article_id BIGINT UNSIGNED NOT NULL,
            team_id INT UNSIGNED NOT NULL,
            position SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            added_at DATETIME NOT NULL,
            PRIMARY KEY (article_id, team_id),
            KEY idx_lbt_team (team_id),
            CONSTRAINT fk_lbt_article FOREIGN KEY (article_id) REFERENCES articles (id) ON DELETE CASCADE,
            CONSTRAINT fk_lbt_team FOREIGN KEY (team_id) REFERENCES editorial_teams (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        self::migrateLegacy();
    }

    /** Old live_blogs.team user ids and desk accounts → teams (idempotent: names are unique, links INSERT IGNORE). */
    public static function migrateLegacy(): array
    {
        $out = ['teams' => 0, 'links' => 0];
        $teamFor = static function (array $u) use (&$out): int {
            $name = mb_substr(trim((string) $u['name']), 0, 80);
            if ($name === '') { return 0; }
            $id = (int) Database::scalar('SELECT id FROM editorial_teams WHERE name = :n', [':n' => $name]);
            if ($id === 0) {
                Database::execute("INSERT INTO editorial_teams (name, description, status, created_at) VALUES (:n, :d, :s, NOW())",
                    [':n' => $name, ':d' => 'Created from the account @' . $u['username'], ':s' => ($u['status'] ?? 'active') === 'active' ? 'active' : 'inactive']);
                $id = Database::lastInsertId();
                $out['teams']++;
            }
            Database::execute('INSERT IGNORE INTO editorial_team_members (team_id, user_id, added_at) VALUES (:t, :u, NOW())', [':t' => $id, ':u' => (int) $u['id']]);
            return $id;
        };
        $users = [];
        foreach (Database::select("SELECT id, name, username, status FROM users WHERE role <> 'subscriber'") as $u) { $users[(int) $u['id']] = $u; }
        foreach (Database::select("SELECT article_id, team FROM live_blogs WHERE team IS NOT NULL AND team <> ''") as $lb) {
            $pos = 0;
            foreach (array_unique(array_filter(array_map('intval', explode(',', (string) $lb['team'])))) as $uid) {
                if (!isset($users[$uid])) { continue; }            // an account that no longer exists: nothing to link
                $tid = $teamFor($users[$uid]);
                if ($tid > 0) {
                    $out['links'] += Database::execute('INSERT IGNORE INTO live_blog_teams (article_id, team_id, position, added_at) VALUES (:a, :t, :p, NOW())',
                        [':a' => (int) $lb['article_id'], ':t' => $tid, ':p' => $pos++]);
                }
            }
        }
        foreach ($users as $u) {
            if (Seo::isDeskAccount($u)) { $teamFor($u); }
        }
        return $out;
    }

    /** @return list<array{id:int,name:string,description:string,status:string,members:int,blogs:int}> */
    public static function all(bool $activeOnly = false, string $q = ''): array
    {
        $w = $activeOnly ? "WHERE t.status = 'active'" : 'WHERE 1 = 1';
        $p = [];
        if ($q !== '') {
            $w .= ' AND (t.name LIKE :q OR t.description LIKE :q2)';
            $p = [':q' => '%' . addcslashes($q, '%_\\') . '%', ':q2' => '%' . addcslashes($q, '%_\\') . '%'];
        }
        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'description' => (string) ($r['description'] ?? ''),
            'status' => (string) $r['status'], 'members' => (int) $r['members'], 'blogs' => (int) $r['blogs']],
            Database::select("SELECT t.id, t.name, t.description, t.status,
                    (SELECT COUNT(*) FROM editorial_team_members m JOIN users u ON u.id = m.user_id WHERE m.team_id = t.id AND u.status = 'active') AS members,
                    (SELECT COUNT(*) FROM live_blog_teams l WHERE l.team_id = t.id) AS blogs
               FROM editorial_teams t $w ORDER BY t.status = 'inactive', t.name", $p));
    }

    public static function find(int $id): ?array
    {
        return Database::selectOne('SELECT * FROM editorial_teams WHERE id = :id', [':id' => $id]);
    }

    /** @return list<int> member account ids */
    public static function members(int $teamId): array
    {
        return array_map('intval', array_column(Database::select('SELECT user_id FROM editorial_team_members WHERE team_id = :t', [':t' => $teamId]), 'user_id'));
    }

    /**
     * Create or edit a team. $in: name, description, status (active|inactive), members (account ids).
     * @return array{ok:bool,id:int,errors:list<string>}
     */
    public static function save(int $id, array $in, ?int $by): array
    {
        $errors = [];
        $name = trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) ($in['name'] ?? ''))));
        $desc = mb_substr(trim(strip_tags((string) ($in['description'] ?? ''))), 0, 255);
        $status = ($in['status'] ?? 'active') === 'inactive' ? 'inactive' : 'active';
        if ($name === '' || mb_strlen($name) > 80) { $errors[] = 'Give the team a name of 1 to 80 characters.'; }
        if ($id > 0 && self::find($id) === null) { $errors[] = 'This team no longer exists.'; }
        if ($name !== '' && (int) Database::scalar('SELECT COUNT(*) FROM editorial_teams WHERE name = :n AND id <> :id', [':n' => $name, ':id' => $id]) > 0) {
            $errors[] = 'Another team is already called “' . $name . '”.';
        }
        $wanted = array_values(array_unique(array_filter(array_map('intval', (array) ($in['members'] ?? [])))));
        $valid = $wanted === [] ? [] : array_map('intval', array_column(Database::select(
            "SELECT id FROM users WHERE role <> 'subscriber' AND id IN (" . implode(',', $wanted) . ')'), 'id'));
        if (count($valid) !== count($wanted)) { $errors[] = 'A selected member is not a staff account.'; }
        if ($errors !== []) { return ['ok' => false, 'id' => $id, 'errors' => $errors]; }
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            if ($id > 0) {
                Database::execute('UPDATE editorial_teams SET name = :n, description = :d, status = :s, updated_at = NOW() WHERE id = :id', [':n' => $name, ':d' => $desc !== '' ? $desc : null, ':s' => $status, ':id' => $id]);
            } else {
                Database::execute('INSERT INTO editorial_teams (name, description, status, created_by, created_at) VALUES (:n, :d, :s, :b, NOW())', [':n' => $name, ':d' => $desc !== '' ? $desc : null, ':s' => $status, ':b' => $by]);
                $id = Database::lastInsertId();
            }
            Database::execute('DELETE FROM editorial_team_members WHERE team_id = :t' . ($valid !== [] ? ' AND user_id NOT IN (' . implode(',', $valid) . ')' : ''), [':t' => $id]);
            foreach ($valid as $uid) {
                Database::execute('INSERT IGNORE INTO editorial_team_members (team_id, user_id, added_at) VALUES (:t, :u, NOW())', [':t' => $id, ':u' => $uid]);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return ['ok' => true, 'id' => $id, 'errors' => []];
    }

    /** Deactivate or reactivate (teams are never deleted: live blogs keep showing who covered them). */
    public static function setStatus(int $id, string $status): bool
    {
        return Database::execute('UPDATE editorial_teams SET status = :s, updated_at = NOW() WHERE id = :id', [':s' => $status === 'inactive' ? 'inactive' : 'active', ':id' => $id]) > 0;
    }

    /** @return list<array{id:int,name:string,status:string}> in their order */
    public static function forBlog(int $articleId): array
    {
        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'status' => (string) $r['status']],
            Database::select('SELECT t.id, t.name, t.status FROM live_blog_teams l JOIN editorial_teams t ON t.id = l.team_id WHERE l.article_id = :a ORDER BY l.position, t.name', [':a' => $articleId]));
    }

    /**
     * Link a live blog to teams (in this order). Ids that do not exist are refused; an inactive team can stay linked
     * (it was chosen while active) but cannot be added. Duplicates are dropped.
     * @param list<int|string> $ids
     * @return array{0:list<int>,1:list<string>} linked ids, errors (nothing is saved when there are errors)
     */
    public static function setForBlog(int $articleId, array $ids, bool $save = true): array
    {
        $want = [];
        foreach ($ids as $i) {
            if (is_scalar($i) && ctype_digit((string) $i) && (int) $i > 0 && !in_array((int) $i, $want, true)) { $want[] = (int) $i; }
        }
        $errors = [];
        if (count($want) > self::MAX_PER_BLOG) { $errors[] = 'Choose at most ' . self::MAX_PER_BLOG . ' editorial teams.'; }
        $known = [];
        if ($want !== []) {
            foreach (Database::select('SELECT id, name, status FROM editorial_teams WHERE id IN (' . implode(',', $want) . ')') as $t) { $known[(int) $t['id']] = $t; }
        }
        $have = array_column(self::forBlog($articleId), 'id');
        foreach ($want as $i) {
            if (!isset($known[$i])) { $errors[] = 'A selected editorial team no longer exists; remove it and save again.'; break; }
            if ($known[$i]['status'] !== 'active' && !in_array($i, $have, true)) { $errors[] = '“' . $known[$i]['name'] . '” is inactive and cannot be added.'; }
        }
        if ($errors !== [] || !$save) { return [$want, $errors]; }
        Database::execute('DELETE FROM live_blog_teams WHERE article_id = :a' . ($want !== [] ? ' AND team_id NOT IN (' . implode(',', $want) . ')' : ''), [':a' => $articleId]);
        foreach ($want as $pos => $tid) {
            Database::execute('INSERT INTO live_blog_teams (article_id, team_id, position, added_at) VALUES (:a, :t, :p, NOW()) ON DUPLICATE KEY UPDATE position = VALUES(position)',
                [':a' => $articleId, ':t' => $tid, ':p' => $pos]);
        }
        return [$want, []];
    }

    /** The account works on the live blog through one of its teams. */
    public static function isMember(int $articleId, int $userId): bool
    {
        return (int) Database::scalar('SELECT COUNT(*) FROM live_blog_teams l JOIN editorial_team_members m ON m.team_id = l.team_id WHERE l.article_id = :a AND m.user_id = :u',
            [':a' => $articleId, ':u' => $userId]) > 0;
    }

    /** SQL condition: the account (int, inlined) is a member of a team of the live blog a.id. */
    public static function memberSql(int $userId): string
    {
        return '(EXISTS (SELECT 1 FROM live_blog_teams lbt JOIN editorial_team_members etm ON etm.team_id = lbt.team_id WHERE lbt.article_id = a.id AND etm.user_id = ' . (int) $userId . '))';
    }

    /** @return array<int,list<string>> article id => team names, for lists (one query) */
    public static function namesFor(array $articleIds): array
    {
        $ids = array_values(array_filter(array_map('intval', $articleIds)));
        if ($ids === []) { return []; }
        $out = [];
        foreach (Database::select('SELECT l.article_id, t.name FROM live_blog_teams l JOIN editorial_teams t ON t.id = l.team_id WHERE l.article_id IN (' . implode(',', $ids) . ') ORDER BY l.position, t.name') as $r) {
            $out[(int) $r['article_id']][] = (string) $r['name'];
        }
        return $out;
    }
}
