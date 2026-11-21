<?php

declare(strict_types=1);

namespace App\Collab;

use App\Auth;
use App\Database;

/**
 * Story assignments (table article_assignments, one per story) and the story's internal team
 * (article_collaborators: additional contributors and reviewers). Being on the team gives access to the story in the
 * CMS; it never adds a public credit (credits are chosen separately, see Credits).
 *
 * The assignment status follows the editorial workflow (App\Workflow calls onWorkflow()), and the first save by
 * the team moves "Assigned" to "In progress". People with the "assign" right may also set it by hand.
 */
final class Assignments
{
    /** workflow action => assignment status */
    private const FROM_WORKFLOW = [
        'submit' => 'submitted', 'reject' => 'changes_requested', 'approve' => 'approved',
        'publish' => 'published', 'schedule' => 'approved', 'auto_publish' => 'published', 'unpublish' => 'in_progress',
    ];

    /** @return array<string,mixed>|null with reporter_name, editor_name, team (list) */
    public static function get(int $articleId): ?array
    {
        if ($articleId <= 0) {
            return null;
        }
        $a = Database::selectOne(
            'SELECT s.*, r.name AS reporter_name, r.avatar AS reporter_avatar, e.name AS editor_name, e.avatar AS editor_avatar, c.name AS creator_name
               FROM article_assignments s
               LEFT JOIN users r ON r.id = s.reporter_id LEFT JOIN users e ON e.id = s.editor_id LEFT JOIN users c ON c.id = s.created_by
              WHERE s.article_id = :a',
            [':a' => $articleId]
        );
        return $a;
    }

    /** @return list<array<string,mixed>> internal team members (not the assigned reporter / editor) */
    public static function team(int $articleId): array
    {
        if ($articleId <= 0) {
            return [];
        }
        return Database::select(
            'SELECT c.user_id, c.role, c.added_at, u.name, u.avatar, u.status FROM article_collaborators c JOIN users u ON u.id = c.user_id
              WHERE c.article_id = :a ORDER BY c.added_at ASC',
            [':a' => $articleId]
        );
    }

    /**
     * Newsroom accounts that can be assigned or credited (active staff).
     * @return list<array{id:int,name:string,username:string,role:string,avatar:string,designation:string}>
     */
    public static function staff(): array
    {
        return array_map(static fn (array $u): array => [
            'id' => (int) $u['id'], 'name' => (string) $u['name'], 'username' => (string) $u['username'], 'role' => (string) $u['role'],
            'avatar' => (string) ($u['avatar'] ?? ''), 'designation' => (string) ($u['designation'] ?? ''),
        ], Database::select("SELECT id, name, username, role, avatar, designation FROM users
              WHERE status = 'active' AND role IN ('admin','editor','reporter','author') ORDER BY name ASC"));
    }

    /**
     * Validate an assignment form.
     * @param array<string,mixed> $in assign[reporter_id, editor_id, contributors[], priority, deadline, instructions, status]
     * @return array{0:array<string,mixed>,1:list<string>}
     */
    public static function fromPost(array $in): array
    {
        $errors = [];
        $staff = [];
        foreach (self::staff() as $u) {
            $staff[$u['id']] = $u;
        }
        $reporter = (int) ($in['reporter_id'] ?? 0);
        $editor = (int) ($in['editor_id'] ?? 0);
        if ($reporter > 0 && !isset($staff[$reporter])) {
            $errors[] = 'The assigned reporter must be an active newsroom account.';
            $reporter = 0;
        }
        if ($editor > 0 && (!isset($staff[$editor]) || !in_array($staff[$editor]['role'], ['admin', 'editor'], true))) {
            $errors[] = 'The assigned editor must be an active editor or administrator.';
            $editor = 0;
        }
        $team = [];
        foreach ((array) ($in['contributors'] ?? []) as $c) {
            $c = (int) $c;
            if ($c > 0 && isset($staff[$c]) && $c !== $reporter && $c !== $editor) {
                $team[$c] = 'contributor';
            }
        }
        foreach ((array) ($in['reviewers'] ?? []) as $c) {
            $c = (int) $c;
            if ($c > 0 && isset($staff[$c]) && $c !== $reporter && $c !== $editor && !isset($team[$c])) {
                $team[$c] = 'reviewer';
            }
        }
        if (count($team) > 20) {
            $errors[] = 'A story team can have at most 20 additional people.';
            $team = array_slice($team, 0, 20, true);
        }
        $priority = (string) ($in['priority'] ?? 'normal');
        $priority = isset(Config::PRIORITIES[$priority]) ? $priority : 'normal';
        $deadline = null;
        $dl = trim((string) ($in['deadline'] ?? ''));
        if ($dl !== '') {
            $ts = strtotime($dl);
            if ($ts === false || $ts < strtotime('2000-01-01')) {
                $errors[] = 'The deadline is not a valid date and time.';
            } else {
                $deadline = date('Y-m-d H:i:00', $ts);
            }
        }
        $status = (string) ($in['status'] ?? '');
        $status = isset(Config::ASSIGNMENT_STATUSES[$status]) ? $status : '';
        $instr = trim(str_replace("\r\n", "\n", strip_tags((string) ($in['instructions'] ?? ''))));
        if (mb_strlen($instr) > 4000) {
            $errors[] = 'Instructions are limited to 4,000 characters.';
            $instr = mb_substr($instr, 0, 4000);
        }
        return [['reporter_id' => $reporter ?: null, 'editor_id' => $editor ?: null, 'team' => $team, 'priority' => $priority,
            'deadline' => $deadline, 'instructions' => $instr, 'status' => $status], $errors];
    }

    /**
     * Store an assignment and the story team; notify people who were newly assigned. Caller checks Access::canAssign().
     * @param array<string,mixed> $d from fromPost()
     */
    public static function save(int $articleId, array $d): void
    {
        $by = Auth::id() ?: null;
        $old = self::get($articleId);
        $oldTeam = [];
        foreach (self::team($articleId) as $t) {
            $oldTeam[(int) $t['user_id']] = (string) $t['role'];
        }
        $status = $d['status'] !== '' ? $d['status'] : (string) ($old['status'] ?? 'assigned');
        $deadlineChanged = ($old['deadline'] ?? null) !== $d['deadline'];
        Database::execute(
            'INSERT INTO article_assignments (article_id, reporter_id, editor_id, priority, deadline, instructions, status, created_by, updated_by, created_at, updated_at)
             VALUES (:a, :r, :e, :p, :d, :i, :s, :by, :by2, NOW(), NOW())
             ON DUPLICATE KEY UPDATE reporter_id = VALUES(reporter_id), editor_id = VALUES(editor_id), priority = VALUES(priority), deadline = VALUES(deadline),
                 instructions = VALUES(instructions), status = VALUES(status), updated_by = VALUES(updated_by), updated_at = NOW(),
                 deadline_alerted_at = IF(:dc = 1, NULL, deadline_alerted_at)',
            [':a' => $articleId, ':r' => $d['reporter_id'], ':e' => $d['editor_id'], ':p' => $d['priority'], ':d' => $d['deadline'],
             ':i' => $d['instructions'] !== '' ? $d['instructions'] : null, ':s' => $status, ':by' => $by, ':by2' => $by, ':dc' => $deadlineChanged ? 1 : 0]
        );
        $keep = array_keys($d['team']);
        Database::execute('DELETE FROM article_collaborators WHERE article_id = :a' . ($keep !== [] ? ' AND user_id NOT IN (' . implode(',', array_map('intval', $keep)) . ')' : ''), [':a' => $articleId]);
        foreach ($d['team'] as $uid => $role) {
            Database::execute(
                'INSERT INTO article_collaborators (article_id, user_id, role, added_by, added_at) VALUES (:a, :u, :r, :b, NOW())
                 ON DUPLICATE KEY UPDATE role = VALUES(role)',
                [':a' => $articleId, ':u' => (int) $uid, ':r' => $role, ':b' => $by]
            );
        }
        Access::forget();

        $title = (string) (Database::scalar('SELECT title FROM articles WHERE id = :a', [':a' => $articleId]) ?: 'Untitled story');
        $who = (string) (Auth::user()['name'] ?? 'An editor');
        $dl = $d['deadline'] ? ' Deadline: ' . date('M j, H:i', (int) strtotime((string) $d['deadline'])) . '.' : '';
        $url = Notify::editUrl($articleId);
        $tell = static function (int $uid, string $as) use ($articleId, $title, $who, $dl, $url, $d): void {
            Notify::send([$uid], 'assigned', $articleId, $who . ' assigned you as ' . $as . ': ' . $title,
                trim(($d['instructions'] !== '' ? mb_strimwidth((string) $d['instructions'], 0, 300, '…') : '') . $dl), $url, 'assigned:' . $articleId . ':' . $as . ':' . $uid);
        };
        if ($d['reporter_id'] && (int) ($old['reporter_id'] ?? 0) !== (int) $d['reporter_id']) {
            $tell((int) $d['reporter_id'], 'reporter');
        }
        if ($d['editor_id'] && (int) ($old['editor_id'] ?? 0) !== (int) $d['editor_id']) {
            $tell((int) $d['editor_id'], 'editor');
        }
        foreach ($d['team'] as $uid => $role) {
            if (!isset($oldTeam[$uid])) {
                $tell((int) $uid, $role === 'reviewer' ? 'reviewer' : 'contributor');
            }
        }
        $parts = [];
        $names = Credits::names(array_merge([(int) $d['reporter_id'], (int) $d['editor_id']], array_keys($d['team'])));
        if ($d['reporter_id']) { $parts[] = 'reporter ' . ($names[(int) $d['reporter_id']] ?? ''); }
        if ($d['editor_id']) { $parts[] = 'editor ' . ($names[(int) $d['editor_id']] ?? ''); }
        if ($d['team'] !== []) { $parts[] = 'team ' . implode(', ', array_map(static fn ($u): string => $names[(int) $u] ?? '', array_keys($d['team']))); }
        $parts[] = 'priority ' . strtolower(Config::PRIORITIES[$d['priority']]);
        if ($d['deadline']) { $parts[] = 'deadline ' . date('M j, H:i', (int) strtotime((string) $d['deadline'])); }
        $parts[] = 'status ' . strtolower(Config::ASSIGNMENT_STATUSES[$status]);
        Activity::log($articleId, 'assign', ucfirst(implode('; ', $parts)));
    }

    /** Assignment status follows the workflow (called by App\Workflow::apply and publishDue). */
    public static function onWorkflow(int $articleId, string $action): void
    {
        $to = self::FROM_WORKFLOW[$action] ?? null;
        if ($to === null) {
            return;
        }
        Database::execute('UPDATE article_assignments SET status = :s, updated_at = NOW() WHERE article_id = :a', [':s' => $to, ':a' => $articleId]);
    }

    /** The team's first save of an assigned story: Assigned → In progress. */
    public static function onSave(int $articleId): void
    {
        Database::execute("UPDATE article_assignments SET status = 'in_progress', updated_at = NOW() WHERE article_id = :a AND status IN ('assigned','changes_requested')", [':a' => $articleId]);
    }

    /**
     * Assignments for the desk list.
     * @param string $scope mine | all ; $filter '' | open | overdue | a status
     * @return list<array<string,mixed>>
     */
    public static function list(string $scope, string $filter, int $userId, int $limit = 50, int $offset = 0, string $q = ''): array
    {
        [$where, $p] = self::where($scope, $filter, $userId, $q);
        return Database::select(
            "SELECT s.*, a.title, a.status AS article_status, a.version, r.name AS reporter_name, e.name AS editor_name,
                    (SELECT COUNT(*) FROM article_collaborators c WHERE c.article_id = s.article_id) AS team_n,
                    (SELECT COUNT(*) FROM article_comments m WHERE m.article_id = s.article_id AND m.status = 'open') AS open_comments
               FROM article_assignments s JOIN articles a ON a.id = s.article_id
               LEFT JOIN users r ON r.id = s.reporter_id LEFT JOIN users e ON e.id = s.editor_id
              {$where}
              ORDER BY (s.status = 'published') ASC, s.deadline IS NULL ASC, s.deadline ASC, FIELD(s.priority,'urgent','high','normal','low'), s.updated_at DESC
              LIMIT " . max(1, min(200, $limit)) . ' OFFSET ' . max(0, $offset),
            $p
        );
    }

    public static function count(string $scope, string $filter, int $userId, string $q = ''): int
    {
        [$where, $p] = self::where($scope, $filter, $userId, $q);
        return (int) Database::scalar("SELECT COUNT(*) FROM article_assignments s JOIN articles a ON a.id = s.article_id {$where}", $p);
    }

    /**
     * Counts for every tab of the desk list in one query (same scope and search as the list).
     * @return array<string,int> '' (all), open, overdue and each status
     */
    public static function counts(string $scope, int $userId, string $q = ''): array
    {
        [$where, $p] = self::where($scope, '', $userId, $q);
        $r = Database::selectOne("SELECT COUNT(*) AS n, COALESCE(SUM(s.status <> 'published'), 0) AS open_n,
                COALESCE(SUM(s.status <> 'published' AND s.deadline IS NOT NULL AND s.deadline < NOW()), 0) AS overdue_n"
            . implode('', array_map(static fn (string $k): string => ", COALESCE(SUM(s.status = '{$k}'), 0) AS `st_{$k}`", array_keys(Config::ASSIGNMENT_STATUSES)))
            . " FROM article_assignments s JOIN articles a ON a.id = s.article_id {$where}", $p) ?? [];
        $out = ['' => (int) ($r['n'] ?? 0), 'open' => (int) ($r['open_n'] ?? 0), 'overdue' => (int) ($r['overdue_n'] ?? 0)];
        foreach (array_keys(Config::ASSIGNMENT_STATUSES) as $k) {
            $out[$k] = (int) ($r['st_' . $k] ?? 0);
        }
        return $out;
    }

    /** @return array{0:string,1:array<string,mixed>} */
    private static function where(string $scope, string $filter, int $userId, string $q = ''): array
    {
        $w = ["a.status <> 'trash'"];
        $p = [];
        if ($scope === 'mine') {
            $w[] = Access::memberSql($userId);
        }
        $q = trim(mb_substr($q, 0, 100));
        if ($q !== '') {                                       // headline, or the reporter's / editor's name
            $like = '%' . addcslashes($q, '\\%_') . '%';
            $w[] = '(a.title LIKE :q1 OR EXISTS (SELECT 1 FROM users qu WHERE qu.id IN (s.reporter_id, s.editor_id) AND qu.name LIKE :q2))';
            $p[':q1'] = $like;
            $p[':q2'] = $like;
        }
        if ($filter === 'open') {
            $w[] = "s.status <> 'published'";
        } elseif ($filter === 'overdue') {
            $w[] = "s.status <> 'published' AND s.deadline IS NOT NULL AND s.deadline < NOW()";
        } elseif (isset(Config::ASSIGNMENT_STATUSES[$filter])) {
            $w[] = 's.status = :st';
            $p[':st'] = $filter;
        }
        return ['WHERE ' . implode(' AND ', $w), $p];
    }

    /**
     * Remind the reporter, team and editor once when a deadline is near (cron or page requests, at most every
     * five minutes). @return int assignments reminded
     */
    public static function remindDeadlines(): int
    {
        $h = Config::deadlineHours();
        $due = Database::select(
            "SELECT s.article_id, s.deadline, a.title FROM article_assignments s JOIN articles a ON a.id = s.article_id
              WHERE s.status NOT IN ('published','approved') AND a.status NOT IN ('published','trash','archived')
                AND s.deadline IS NOT NULL AND s.deadline_alerted_at IS NULL AND s.deadline <= NOW() + INTERVAL {$h} HOUR
              LIMIT 50"
        );
        foreach ($due as $r) {
            $id = (int) $r['article_id'];
            $n = Database::execute('UPDATE article_assignments SET deadline_alerted_at = NOW() WHERE article_id = :a AND deadline_alerted_at IS NULL', [':a' => $id]);
            if ($n === 0) {
                continue;                           // another request claimed it
            }
            $when = strtotime((string) $r['deadline']);
            $label = $when < time() ? 'Deadline passed' : 'Deadline in ' . max(1, (int) round(($when - time()) / 60)) . ' min';
            Notify::send(Access::teamIds($id), 'deadline', $id, $label . ': ' . $r['title'], 'Due ' . date('M j, H:i', $when) . '.', Notify::editUrl($id),
                'deadline:' . $id . ':' . date('YmdHi', $when), 0);
        }
        return count($due);
    }

    /** Create a story from the assignment desk: a draft with a working headline, credited to the reporter. */
    public static function createStory(string $title, int $categoryId, int $reporterId): int
    {
        $slugBase = \App\Articles::buildSlug('', $title, 0, null);
        return \App\Articles::create([
            'title' => $title, 'slug' => $slugBase, 'subtitle' => '', 'content' => '', 'featured_image' => '', 'image_caption' => '',
            'category_id' => $categoryId, 'author_id' => $reporterId, 'type' => 'article', 'status' => 'draft',
            'is_breaking' => 0, 'is_featured' => 0, 'is_trending' => 0, 'reading_time' => 1, 'video_url' => '', 'source' => '',
            'meta_title' => '', 'meta_desc' => '', 'meta_keywords' => '', 'published_at' => '', 'image_alt' => '', 'image_credit' => '',
            'focus_keyword' => '', 'robots' => '', 'canonical_url' => '', 'og_title' => '', 'og_desc' => '', 'og_image' => '',
            'twitter_title' => '', 'twitter_desc' => '', 'twitter_image' => '',
        ]);
    }
}
