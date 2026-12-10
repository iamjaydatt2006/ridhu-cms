<?php

declare(strict_types=1);

namespace App;

/**
 * Threaded reader comments: settings, listing, posting, replies, edit/delete, likes, reports.
 *
 * Data model (table `comments`, extended in place - no rows were moved or removed):
 *   parent_id  NULL for a top-level comment, otherwise the id of the comment being answered.
 *   root_id    id of the top-level comment of the thread (a top-level comment points to itself).
 *   depth      0 for top-level, parent depth + 1 for a reply. Never changes after insert.
 *   owner_hash SHA-256 of the author's secret (staff id or guest cookie). Used for edit / delete
 *              permission and for duplicate checks. Never shown, never exported.
 * Parents are never changed after insert and must already exist, so a cycle cannot be created.
 *
 * Public queries never select guest_email or ip_address.
 */
final class Comments
{
    /** Report reasons offered to readers (key stored, label shown). */
    public const REASONS = [
        'hate'           => 'Hate speech',
        'misinformation' => 'Misinformation',
        'harassment'     => 'Harassment',
        'spam'           => 'Spam',
        'inappropriate'  => 'Inappropriate content',
        'other'          => 'Other',
    ];

    /** Longest explanation a reader can add to a report. */
    public const REPORT_NOTE_MAX = 500;

    public const STATUSES = ['pending', 'approved', 'rejected', 'spam', 'deleted'];

    /** Statuses that make a comment (or a placeholder for it) reachable from the public thread. */
    private const VISIBLE = "('approved','deleted')";

    /** Recursive CTE: ids of comments in one article whose whole ancestor chain is publicly visible. */
    private const VIS = "WITH RECURSIVE vis(id) AS (
        SELECT id FROM comments WHERE article_id = :vis_a AND parent_id IS NULL AND status IN ('approved','deleted')
        UNION ALL
        SELECT c.id FROM comments c JOIN vis ON c.parent_id = vis.id WHERE c.status IN ('approved','deleted')
    )";

    /** @var array<string,mixed>|null */
    private static ?array $cfg = null;

    /* ===================== Settings ===================== */

    /** @return array<string,mixed> every comment option, typed, with defaults and sane bounds */
    public static function cfg(): array
    {
        if (self::$cfg !== null) {
            return self::$cfg;
        }
        $g    = static fn (string $k, string $d): string => (string) Settings::get('comments_' . $k, $d);
        $flag = static fn (string $k, string $d): bool => $g($k, $d) === '1';
        $int  = static fn (string $k, int $d, int $min, int $max): int => max($min, min($max, (int) $g($k, (string) $d)));
        $sort = $g('sort', 'newest');
        $minLen = $int('min_len', 2, 1, 500);
        return self::$cfg = [
            'enabled'          => $flag('enabled', '1'),
            'replies'          => $flag('replies', '1'),
            'max_depth'        => $int('max_depth', 3, 1, 8),
            'likes'            => $flag('likes', '1'),
            'reports'          => $flag('reports', '1'),
            'guests'           => $flag('guests', '1'),
            'moderation'       => $flag('moderation', '1'),
            'sort'             => in_array($sort, ['newest', 'oldest', 'liked'], true) ? $sort : 'newest',
            'per_page'         => $int('per_page', 10, 1, 50),
            'replies_per_page' => $int('replies_per_thread', 5, 1, 50),
            'max_len'          => max($minLen + 1, $int('max_len', 2000, 10, 10000)),
            'min_len'          => $minLen,
            'max_links'        => $int('max_links', 1, 0, 20),
            'allow_edit'       => $flag('allow_edit', '1'),
            'edit_window'      => $int('edit_window', 30, 0, 10080),   // minutes, 0 = no limit
            'allow_delete'     => $flag('allow_delete', '1'),
            'rate_limit'       => $int('rate_limit', 5, 1, 100),        // comments per 10 minutes per person / IP
            'blocked_words'    => array_values(array_filter(array_map(
                static fn (string $w): string => mb_strtolower(trim($w)),
                preg_split('/[\r\n,]+/', $g('blocked_words', '')) ?: []
            ), static fn (string $w): bool => $w !== '')),
            'report_threshold' => $int('report_threshold', 5, 0, 100),  // open reports that hide a comment, 0 = never
        ];
    }

    /** Forget cached options (used by tests after changing a setting). */
    public static function resetConfig(): void
    {
        self::$cfg = null;
    }

    /* ===================== Who is acting ===================== */

    /**
     * @return array{hash:?string,user_id:?int,staff:bool}
     * A signed-in staff member is identified by user id; a guest by a random cookie that
     * only this browser knows. With $create = false no cookie is issued.
     */
    public static function actor(bool $create = false): array
    {
        if (Auth::check() && Auth::id() !== null) {
            return ['hash' => hash('sha256', 'u:' . Auth::id()), 'user_id' => Auth::id(), 'staff' => true];
        }
        $tok = (string) ($_COOKIE['btn_cid'] ?? '');
        if (!preg_match('/^[a-f0-9]{32}$/', $tok)) {
            if (!$create) {
                return ['hash' => null, 'user_id' => null, 'staff' => false];
            }
            $tok = bin2hex(random_bytes(16));
            if (!headers_sent()) {
                setcookie('btn_cid', $tok, [
                    'expires'  => time() + 31536000, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
                    'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
                ]);
            }
            $_COOKIE['btn_cid'] = $tok;
        }
        return ['hash' => hash('sha256', 'g:' . $tok), 'user_id' => null, 'staff' => false];
    }

    /** True when the row (with owner_hash / user_id) belongs to the actor. */
    public static function owns(array $row, array $actor): bool
    {
        if ($actor['hash'] === null) {
            return false;
        }
        if (!empty($row['owner_hash']) && hash_equals((string) $row['owner_hash'], (string) $actor['hash'])) {
            return true;
        }
        return $actor['user_id'] !== null && (int) ($row['user_id'] ?? 0) === (int) $actor['user_id'];
    }

    /** A signed-in staff member whose role includes the Comments permission. */
    public static function canModerate(array $actor): bool
    {
        return !empty($actor['staff']) && Auth::check() && Auth::can('comments');
    }

    /* ===================== Reading ===================== */

    /** A published story that can receive comments, or null. */
    public static function openArticle(int $id): ?array
    {
        return Database::selectOne(
            "SELECT id, slug, title, author_id, comments_closed FROM articles
              WHERE id = :id AND status = 'published' AND published_at <= NOW()",
            [':id' => $id]
        );
    }

    /** Comments a reader can see on this story (approved, with every ancestor visible). */
    public static function countApproved(int $articleId): int
    {
        return (int) Database::scalar(
            self::VIS . " SELECT COUNT(*) FROM comments c JOIN vis ON vis.id = c.id WHERE c.status = 'approved'",
            [':vis_a' => $articleId]
        );
    }

    /**
     * Top-level threads a reader can see: approved roots, plus removed roots that still have an
     * approved descendant (the same rule page() uses to pick its roots). This — not the count of
     * every approved comment — is what the numbered comment pager is counted in, so the page
     * count never overstates the threads actually reachable.
     */
    public static function countThreads(int $articleId): int
    {
        return (int) Database::scalar(
            "SELECT COUNT(*) FROM comments c
              WHERE c.article_id = :aid AND c.parent_id IS NULL
                AND (c.status = 'approved'
                     OR (c.status = 'deleted' AND EXISTS (SELECT 1 FROM comments d WHERE d.root_id = c.id AND d.id <> c.id AND d.status = 'approved')))",
            [':aid' => $articleId]
        );
    }

    /**
     * Columns safe for the public page. The body and the author of a removed comment are never
     * selected, and neither the email nor the IP address is ever selected.
     */
    private static function cols(): string
    {
        return "c.id, c.article_id, c.parent_id, c.root_id, c.depth, c.user_id, c.likes, c.status, c.created_at, c.edited_at, c.owner_hash,
                IF(c.status = 'deleted', NULL, c.body) AS body,
                IF(c.status = 'deleted', NULL, COALESCE(NULLIF(u.name, ''), c.guest_name)) AS author,
                u.role AS u_role,
                IF(p.status = 'deleted', NULL, COALESCE(NULLIF(pu.name, ''), p.guest_name)) AS parent_author,
                EXISTS (SELECT 1 FROM comment_likes l WHERE l.comment_id = c.id AND l.voter_hash = :voter) AS liked";
    }

    private const JOINS = "LEFT JOIN users u ON u.id = c.user_id
                           LEFT JOIN comments p ON p.id = c.parent_id
                           LEFT JOIN users pu ON pu.id = p.user_id";

    /**
     * One page of top-level comments, each with its first replies (all fetched with a fixed
     * number of queries, never one per comment).
     *
     * @return array{nodes:array<int,array<string,mixed>>,more:bool,next:int,total:int}
     */
    public static function page(int $articleId, array $actor, string $sort = '', int $offset = 0, ?int $limit = null): array
    {
        $cfg   = self::cfg();
        $sort  = in_array($sort, ['newest', 'oldest', 'liked'], true) ? $sort : $cfg['sort'];
        if ($sort === 'liked' && !$cfg['likes']) {
            $sort = 'newest';
        }
        $limit = max(1, min(50, $limit ?? $cfg['per_page']));
        $order = match ($sort) {
            'oldest' => 'c.created_at ASC, c.id ASC',
            'liked'  => 'c.likes DESC, c.created_at DESC, c.id DESC',
            default  => 'c.created_at DESC, c.id DESC',
        };
        $voter = (string) ($actor['hash'] ?? '');
        $roots = Database::select(
            "SELECT " . self::cols() . "
               FROM comments c " . self::JOINS . "
              WHERE c.article_id = :aid AND c.parent_id IS NULL
                AND (c.status = 'approved'
                     OR (c.status = 'deleted' AND EXISTS (SELECT 1 FROM comments d WHERE d.root_id = c.id AND d.id <> c.id AND d.status = 'approved')))
              ORDER BY {$order}
              LIMIT " . ($limit + 1) . ' OFFSET ' . max(0, $offset),
            [':voter' => $voter, ':aid' => $articleId]
        );
        $more = count($roots) > $limit;
        $roots = array_slice($roots, 0, $limit);

        $replies = $roots === [] ? [] : self::replyRows($articleId, array_map('intval', array_column($roots, 'id')), $cfg['replies_per_page'], $voter);
        $nodes   = self::tree($roots, $replies);
        self::annotate($nodes, $articleId, $replies);

        return ['nodes' => $nodes, 'more' => $more, 'next' => $offset + count($roots), 'total' => self::countApproved($articleId), 'sort' => $sort];
    }

    /**
     * The first $perThread replies (oldest first) of each given thread. Ordering by id means a
     * reply is always preceded by its parent, so a reply can never appear without its parent.
     *
     * @param int[] $rootIds
     * @return array<int,array<string,mixed>>
     */
    private static function replyRows(int $articleId, array $rootIds, int $perThread, string $voter): array
    {
        $in = implode(',', array_map('intval', $rootIds));
        return Database::select(
            self::VIS . ", ranked AS (
                SELECT c.id, ROW_NUMBER() OVER (PARTITION BY c.root_id ORDER BY c.id) AS rn
                  FROM comments c JOIN vis ON vis.id = c.id
                 WHERE c.root_id IN ({$in}) AND c.parent_id IS NOT NULL
             )
             SELECT " . self::cols() . "
               FROM comments c JOIN ranked r ON r.id = c.id " . self::JOINS . "
              WHERE r.rn <= " . max(1, $perThread) . "
              ORDER BY c.id",
            [':vis_a' => $articleId, ':voter' => $voter]
        );
    }

    /**
     * Next batch of replies in one thread after the given reply id.
     *
     * @return array{rows:array<int,array<string,mixed>>,more:bool}
     */
    public static function moreReplies(int $rootId, int $afterId, array $actor, ?int $limit = null): array
    {
        $articleId = (int) Database::scalar('SELECT article_id FROM comments WHERE id = :id AND parent_id IS NULL', [':id' => $rootId]);
        if ($articleId <= 0) {
            return ['rows' => [], 'more' => false];
        }
        $limit = max(1, min(50, $limit ?? self::cfg()['replies_per_page']));
        $rows = Database::select(
            self::VIS . "
             SELECT " . self::cols() . "
               FROM comments c JOIN vis ON vis.id = c.id " . self::JOINS . "
              WHERE c.root_id = :root AND c.parent_id IS NOT NULL AND c.id > :after
              ORDER BY c.id
              LIMIT " . ($limit + 1),
            [':vis_a' => $articleId, ':voter' => (string) ($actor['hash'] ?? ''), ':root' => $rootId, ':after' => $afterId]
        );
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        // Removed leaves with nothing under them add nothing to read.
        $parents = array_flip(array_map('intval', array_column($rows, 'parent_id')));
        $rows = array_values(array_filter($rows, static fn (array $r): bool => $r['status'] === 'approved' || isset($parents[(int) $r['id']])));
        self::annotateFlat($rows);
        return ['rows' => $rows, 'more' => $more];
    }

    /** Build the nested structure; drops anything whose parent is not part of the set. */
    private static function tree(array $roots, array $replies): array
    {
        $by = [];
        foreach (array_merge($roots, $replies) as $r) {
            $r['children'] = [];
            $by[(int) $r['id']] = $r;
        }
        $top = [];
        foreach ($by as $id => &$r) {
            $pid = $r['parent_id'] === null ? 0 : (int) $r['parent_id'];
            if ($pid === 0) {
                $top[] = $id;
            } elseif (isset($by[$pid])) {
                $by[$pid]['children'][] = $id;
            }
        }
        unset($r);
        $build = static function (int $id) use (&$build, &$by): ?array {
            $n = $by[$id];
            $kids = [];
            foreach ($n['children'] as $cid) {
                $k = $build($cid);
                if ($k !== null) {
                    $kids[] = $k;
                }
            }
            $n['children'] = $kids;
            if ($n['status'] === 'deleted' && $kids === []) {
                return null;     // a removed comment is only kept as a placeholder while replies hang under it
            }
            return $n;
        };
        $out = [];
        foreach ($top as $id) {
            if (($n = $build($id)) !== null) {
                $out[] = $n;
            }
        }
        return $out;
    }

    /** Add reply counts (direct replies) and, for thread roots, replies not yet loaded. */
    private static function annotate(array &$nodes, int $articleId, array $loadedReplies): void
    {
        $ids = [];
        $walk = static function (array $list) use (&$walk, &$ids): void {
            foreach ($list as $n) {
                $ids[] = (int) $n['id'];
                $walk($n['children']);
            }
        };
        $walk($nodes);
        $direct = self::directCounts($ids);
        $rootIds = array_map(static fn (array $n): int => (int) $n['id'], $nodes);
        $totals = [];
        if ($rootIds !== []) {
            foreach (Database::select(
                self::VIS . " SELECT c.root_id AS r, COUNT(*) AS n FROM comments c JOIN vis ON vis.id = c.id
                  WHERE c.status = 'approved' AND c.parent_id IS NOT NULL AND c.root_id IN (" . implode(',', $rootIds) . ') GROUP BY c.root_id',
                [':vis_a' => $articleId]
            ) as $r) {
                $totals[(int) $r['r']] = (int) $r['n'];
            }
        }
        $loadedApproved = [];
        foreach ($loadedReplies as $r) {
            if ($r['status'] === 'approved') {
                $loadedApproved[(int) $r['root_id']] = ($loadedApproved[(int) $r['root_id']] ?? 0) + 1;
            }
        }
        $apply = static function (array &$list) use (&$apply, $direct, $totals, $loadedApproved): void {
            foreach ($list as &$n) {
                $n['reply_count'] = $direct[(int) $n['id']] ?? 0;
                if ($n['parent_id'] === null) {
                    $n['thread_total']  = $totals[(int) $n['id']] ?? 0;
                    $n['thread_hidden'] = max(0, $n['thread_total'] - ($loadedApproved[(int) $n['id']] ?? 0));
                    $n['last_reply_id'] = 0;
                }
                $apply($n['children']);
            }
        };
        $apply($nodes);
        // last loaded reply id per thread, for the "load more replies" cursor
        foreach ($nodes as &$root) {
            $max = 0;
            foreach ($loadedReplies as $r) {
                if ((int) $r['root_id'] === (int) $root['id']) {
                    $max = max($max, (int) $r['id']);
                }
            }
            $root['last_reply_id'] = $max;
        }
    }

    private static function annotateFlat(array &$rows): void
    {
        $direct = self::directCounts(array_map('intval', array_column($rows, 'id')));
        foreach ($rows as &$r) {
            $r['reply_count'] = $direct[(int) $r['id']] ?? 0;
            $r['children']    = [];
        }
    }

    /** @param int[] $ids @return array<int,int> direct replies a reader sees (approved, or a removed placeholder that still has replies), one query */
    private static function directCounts(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (Database::select(
            "SELECT c.parent_id AS p, COUNT(*) AS n FROM comments c
              WHERE c.parent_id IN (" . implode(',', $ids) . ")
                AND (c.status = 'approved' OR (c.status = 'deleted' AND EXISTS (SELECT 1 FROM comments k WHERE k.parent_id = c.id AND k.status IN ('approved','deleted'))))
              GROUP BY c.parent_id"
        ) as $r) {
            $out[(int) $r['p']] = (int) $r['n'];
        }
        return $out;
    }

    /** One public comment row (for rendering a just-posted comment). */
    public static function one(int $id, array $actor): ?array
    {
        $r = Database::selectOne(
            "SELECT " . self::cols() . " FROM comments c " . self::JOINS . " WHERE c.id = :id",
            [':id' => $id, ':voter' => (string) ($actor['hash'] ?? '')]
        );
        if ($r === null) {
            return null;
        }
        $r['children']    = [];
        $r['reply_count'] = self::directCounts([(int) $r['id']])[(int) $r['id']] ?? 0;
        return $r;
    }

    /** Flat list for the app API (approved comments only, no email, no IP). */
    public static function approvedFor(int $articleId, int $limit = 100): array
    {
        return Database::select(
            self::VIS . " SELECT c.id, c.parent_id, COALESCE(NULLIF(u.name, ''), c.guest_name) AS guest_name, c.body, c.likes, c.created_at
               FROM comments c JOIN vis ON vis.id = c.id LEFT JOIN users u ON u.id = c.user_id
              WHERE c.status = 'approved' ORDER BY c.created_at DESC, c.id DESC LIMIT " . max(1, $limit),
            [':vis_a' => $articleId]
        );
    }

    /* ===================== Posting ===================== */

    /** Strip control characters, unify line breaks, collapse long blank runs. */
    public static function cleanBody(string $s): string
    {
        $s = str_replace(["\r\n", "\r"], "\n", $s);
        $s = (string) preg_replace('/[^\P{C}\n\t]+/u', '', $s);
        $s = (string) preg_replace("/\n{3,}/", "\n\n", $s);
        return trim($s);
    }

    /**
     * Decide what a comment may be published as. Anything suspicious is held for a person.
     * @return array{status:string,reasons:string[]}
     */
    public static function classify(string $body, string $name, array $actor): array
    {
        $cfg = self::cfg();
        $reasons = [];
        $status = ($cfg['moderation'] && !$actor['staff']) ? 'pending' : 'approved';
        if ($status === 'pending') {
            $reasons[] = 'moderation';
        }
        $hay = mb_strtolower($body . ' ' . $name);
        foreach ($cfg['blocked_words'] as $w) {
            if (str_contains($hay, $w)) {
                return ['status' => 'spam', 'reasons' => ['blocked word']];
            }
        }
        $links = self::countLinks($body);
        if ($links > $cfg['max_links'] && !$actor['staff']) {
            $status = $links > max(3, $cfg['max_links'] * 3) ? 'spam' : 'pending';
            $reasons[] = 'links';
        }
        if (self::countLinks($name) > 0) {
            $status = 'spam';
            $reasons[] = 'link in name';
        }
        $letters = (int) preg_match_all('/\p{L}/u', $body);
        $upper   = (int) preg_match_all('/\p{Lu}/u', $body);
        if ($letters >= 20 && $upper / $letters > 0.7 && !$actor['staff']) {
            $status = $status === 'spam' ? 'spam' : 'pending';
            $reasons[] = 'capitals';
        }
        if (preg_match('/(.)\1{9,}/u', $body) && !$actor['staff']) {
            $status = $status === 'spam' ? 'spam' : 'pending';
            $reasons[] = 'repeated characters';
        }
        return ['status' => $status, 'reasons' => $reasons];
    }

    public static function countLinks(string $s): int
    {
        return (int) preg_match_all('~(?:https?://|www\.|\b[a-z0-9-]+\.(?:com|net|org|info|biz|ru|xyz|top|click|link|in)/)~iu', $s);
    }

    /**
     * Post a comment or a reply. Always validates on the server.
     *
     * @param array<string,mixed> $in name, email, body, website (honeypot)
     * @return array{ok:bool,code:int,errors:array<string,string>,id:int,status:string,message:string}
     */
    public static function submit(int $articleId, ?int $parentId, array $in, array $actor, string $ip): array
    {
        $fail = static fn (array $errors, int $code = 422): array => ['ok' => false, 'code' => $code, 'errors' => $errors, 'id' => 0, 'status' => '', 'message' => ''];
        $cfg  = self::cfg();

        if (!$cfg['enabled']) {
            return $fail(['form' => 'Comments are turned off.'], 403);
        }
        $open = self::openArticle($articleId);
        if ($open === null) {
            return $fail(['form' => 'This story is not open for comments.'], 404);
        }
        if ((int) ($open['comments_closed'] ?? 0) === 1) {
            return $fail(['form' => 'Comments are closed for this story.'], 403);
        }
        if ($parentId !== null && !$cfg['replies']) {
            return $fail(['form' => 'Replies are turned off.'], 403);
        }
        if (!$actor['staff'] && !$cfg['guests']) {
            return $fail(['form' => 'Please sign in to comment.'], 403);
        }
        if (trim((string) ($in['website'] ?? '')) !== '') {
            // Honeypot: say thanks, store nothing.
            return ['ok' => true, 'code' => 200, 'errors' => [], 'id' => 0, 'status' => 'pending', 'message' => "Thank you. We've received your comment."];
        }
        $t = (int) ($_SESSION['_cmt_t'] ?? 0);
        if ($t > 0 && time() - $t < 2) {
            return $fail(['form' => 'That was very fast. Please check your comment and send it again.'], 429);
        }

        $body = self::cleanBody((string) ($in['body'] ?? ''));
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) ($in['name'] ?? '')));
        $mail = trim((string) ($in['email'] ?? ''));
        $errors = [];
        $len = mb_strlen($body);
        if ($len < $cfg['min_len']) {
            $errors['body'] = $len === 0 ? 'Please write your comment.' : 'Your comment is too short. Please write at least ' . $cfg['min_len'] . ' characters.';
        } elseif ($len > $cfg['max_len']) {
            $errors['body'] = 'Your comment is too long. The limit is ' . number_format($cfg['max_len']) . ' characters (yours has ' . number_format($len) . ').';
        }
        if ($actor['staff']) {
            $u = Auth::user() ?? [];
            $name = (string) ($u['name'] ?? 'Editorial Team');
            $mail = (string) ($u['email'] ?? '');
        } else {
            if ($name === '') {
                $errors['name'] = 'Please enter your name.';
            } elseif (mb_strlen($name) > 80) {
                $errors['name'] = 'Please use a shorter name (80 characters at most).';
            }
            if ($mail === '' || !filter_var($mail, FILTER_VALIDATE_EMAIL) || mb_strlen($mail) > 160) {
                $errors['email'] = 'Please enter a valid email address, for example name@example.com.';
            }
        }
        if ($errors !== []) {
            return $fail($errors);
        }
        if ($actor['hash'] === null) {
            return $fail(['form' => 'Your browser must accept cookies to comment.'], 400);
        }
        if (time() - (int) ($_SESSION['_cmt_last'] ?? 0) < 5) {
            return $fail(['form' => 'Please wait a few seconds before posting again.'], 429);
        }
        // Per person, and a looser limit per IP address (offices and mobile networks share one IP).
        $recent = Database::selectOne(
            'SELECT SUM(owner_hash = :h) AS me, SUM(ip_address = :ip) AS net FROM comments
              WHERE (owner_hash = :h2 OR ip_address = :ip2) AND created_at > (NOW() - INTERVAL 10 MINUTE)',
            [':h' => $actor['hash'], ':ip' => $ip, ':h2' => $actor['hash'], ':ip2' => $ip]
        ) ?? [];
        if ((int) ($recent['me'] ?? 0) >= $cfg['rate_limit'] || (int) ($recent['net'] ?? 0) >= $cfg['rate_limit'] * 4) {
            return $fail(['form' => 'You are commenting too quickly. Please try again in a few minutes.'], 429);
        }

        $verdict = self::classify($body, $name, $actor);
        $finger  = sha1($articleId . '|' . ($parentId ?? 0) . '|' . $actor['hash'] . '|' . mb_strtolower((string) preg_replace('/\s+/u', ' ', $body)));

        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            // One writer per story at a time: closes the double-click / race window for duplicates.
            Database::selectOne('SELECT id FROM articles WHERE id = :id FOR UPDATE', [':id' => $articleId]);
            $depth = 0;
            $root  = null;
            if ($parentId !== null) {
                $p = Database::selectOne(
                    'SELECT id, article_id, root_id, depth, status FROM comments WHERE id = :id FOR UPDATE',
                    [':id' => $parentId]
                );
                if ($p === null || (int) $p['article_id'] !== $articleId) {
                    $pdo->rollBack();
                    return $fail(['form' => 'The comment you are replying to could not be found.'], 404);
                }
                if ($p['status'] !== 'approved') {
                    $pdo->rollBack();
                    return $fail(['form' => 'You can no longer reply to that comment.'], 409);
                }
                $depth = (int) $p['depth'] + 1;
                if ($depth > $cfg['max_depth']) {
                    $pdo->rollBack();
                    return $fail(['form' => 'This conversation is as deep as it can go. Please reply to an earlier comment.'], 422);
                }
                $root = (int) $p['root_id'];
            }
            if (Database::scalar(
                "SELECT 1 FROM comments WHERE fingerprint = :f AND created_at > (NOW() - INTERVAL 1 DAY) AND status NOT IN ('deleted','trash') LIMIT 1",
                [':f' => $finger]
            )) {
                $pdo->rollBack();
                return $fail(['body' => 'You have already posted this comment.'], 409);
            }
            Database::execute(
                "INSERT INTO comments (article_id, parent_id, root_id, depth, user_id, guest_name, guest_email, body, status, ip_address, owner_hash, fingerprint, created_at)
                 VALUES (:a, :p, :r, :d, :u, :n, :e, :b, :s, :ip, :h, :f, NOW())",
                [
                    ':a' => $articleId, ':p' => $parentId, ':r' => $root, ':d' => $depth, ':u' => $actor['user_id'],
                    ':n' => mb_substr($name, 0, 120), ':e' => mb_substr($mail, 0, 160), ':b' => $body, ':s' => $verdict['status'],
                    ':ip' => mb_substr($ip, 0, 45), ':h' => $actor['hash'], ':f' => $finger,
                ]
            );
            $id = Database::lastInsertId();
            if ($root === null) {
                Database::execute('UPDATE comments SET root_id = id WHERE id = :id', [':id' => $id]);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $_SESSION['_cmt_last'] = time();
        unset($_SESSION['_cmt_t']);
        self::syncCount($articleId);
        if ($verdict['status'] !== 'approved' && $verdict['reasons'] !== []) {
            self::log($id, $articleId, null, 'held', implode(', ', $verdict['reasons']));
        }
        $msg = match ($verdict['status']) {
            'approved' => $parentId === null ? 'Your comment has been published.' : 'Your reply has been published.',
            default    => 'Thank you. Your ' . ($parentId === null ? 'comment' : 'reply') . ' has been received and will appear after review.',
        };
        return ['ok' => true, 'code' => 200, 'errors' => [], 'id' => $id, 'status' => $verdict['status'], 'message' => $msg];
    }

    /** Older entry point used by the app API. Returns the saved status. */
    public static function create(int $articleId, string $name, string $email, string $body, ?string $ip): string
    {
        $actor = ['hash' => hash('sha256', 'api:' . (string) $ip), 'user_id' => null, 'staff' => false];
        $r = self::submit($articleId, null, ['name' => $name, 'email' => $email, 'body' => $body], $actor, (string) $ip);
        return $r['ok'] ? $r['status'] : 'pending';
    }

    /* ===================== Edit / delete (author) ===================== */

    /** @return array{ok:bool,code:int,message:string,status:string} */
    public static function edit(int $id, string $newBody, array $actor): array
    {
        $cfg = self::cfg();
        $row = Database::selectOne('SELECT * FROM comments WHERE id = :id', [':id' => $id]);
        $no  = static fn (string $m, int $code = 403): array => ['ok' => false, 'code' => $code, 'message' => $m, 'status' => ''];
        if ($row === null || !in_array($row['status'], ['approved', 'pending'], true)) {
            return $no('That comment cannot be edited.', 404);
        }
        if (!self::owns($row, $actor)) {
            return $no('You can only edit your own comments.');
        }
        if (!$cfg['allow_edit']) {
            return $no('Editing comments is turned off.');
        }
        if ($cfg['edit_window'] > 0 && time() - (int) strtotime((string) $row['created_at']) > $cfg['edit_window'] * 60) {
            return $no('The time allowed for editing this comment has passed.');
        }
        $body = self::cleanBody($newBody);
        $len  = mb_strlen($body);
        if ($len < $cfg['min_len'] || $len > $cfg['max_len']) {
            return $no('Your comment must be between ' . $cfg['min_len'] . ' and ' . number_format($cfg['max_len']) . ' characters.', 422);
        }
        if ($body === (string) $row['body']) {
            return ['ok' => true, 'code' => 200, 'message' => 'No changes to save.', 'status' => (string) $row['status']];
        }
        $verdict = self::classify($body, (string) ($row['guest_name'] ?? ''), $actor);
        $status  = $verdict['status'] === 'approved' ? (string) $row['status'] : ($verdict['status'] === 'spam' ? 'spam' : 'pending');
        $finger  = sha1($row['article_id'] . '|' . ($row['parent_id'] ?? 0) . '|' . $row['owner_hash'] . '|' . mb_strtolower((string) preg_replace('/\s+/u', ' ', $body)));
        Database::execute(
            'UPDATE comments SET body = :b, status = :s, fingerprint = :f, edited_at = NOW(), updated_at = NOW() WHERE id = :id',
            [':b' => $body, ':s' => $status, ':f' => $finger, ':id' => $id]
        );
        self::syncCount((int) $row['article_id']);
        return [
            'ok' => true, 'code' => 200, 'status' => $status,
            'message' => $status === (string) $row['status'] ? 'Your comment has been updated.' : 'Your edit has been received and will appear after review.',
        ];
    }

    /** Author removes their own comment. Replies stay; the comment becomes a placeholder. */
    public static function remove(int $id, array $actor): array
    {
        $no  = static fn (string $m, int $code = 403): array => ['ok' => false, 'code' => $code, 'message' => $m];
        if ($id <= 0) {
            return $no('No comment was selected.', 400);
        }
        $row = Database::selectOne('SELECT * FROM comments WHERE id = :id', [':id' => $id]);
        if ($row === null || $row['status'] === 'deleted') {
            return $no('That comment no longer exists.', 404);
        }
        $own = self::owns($row, $actor);
        $mod = !$own && self::canModerate($actor);
        if (!$own && !$mod) {
            return $no('You can only delete your own comments.');
        }
        if ($own && !self::cfg()['allow_delete']) {
            return $no('Deleting comments is turned off.');
        }
        $n = Database::execute(
            "UPDATE comments SET status = 'deleted', deleted_at = NOW(), updated_at = NOW() WHERE id = :id AND status <> 'deleted'",
            [':id' => $id]
        );
        if ($n === 0) {
            return $no('That comment no longer exists.', 404);   // a second, simultaneous delete request
        }
        self::log($id, (int) $row['article_id'], $actor['user_id'], $mod ? 'delete' : 'author_delete', $mod ? 'deleted from the story page' : 'deleted by its author');
        self::syncCount((int) $row['article_id']);
        return ['ok' => true, 'code' => 200, 'message' => 'Your comment has been removed.'];
    }

    /* ===================== Likes and reports ===================== */

    /** Allow at most $max reader actions per minute from one session. */
    public static function throttle(string $bucket, int $max): bool
    {
        $now = time();
        $log = array_filter((array) ($_SESSION['_cmt_act'][$bucket] ?? []), static fn (int $t): bool => $now - $t < 60);
        if (count($log) >= $max) {
            $_SESSION['_cmt_act'][$bucket] = $log;
            return false;
        }
        $log[] = $now;
        $_SESSION['_cmt_act'][$bucket] = $log;
        return true;
    }

    /** @return array{ok:bool,code:int,message:string,liked:bool,likes:int} */
    public static function toggleLike(int $id, array $actor): array
    {
        $r = static fn (bool $ok, int $code, string $m, bool $liked = false, int $likes = 0): array => ['ok' => $ok, 'code' => $code, 'message' => $m, 'liked' => $liked, 'likes' => $likes];
        if (!self::cfg()['likes']) {
            return $r(false, 403, 'Likes are turned off.');
        }
        if ($actor['hash'] === null) {
            return $r(false, 400, 'Your browser must accept cookies to like comments.');
        }
        if (!self::throttle('like', 20)) {
            return $r(false, 429, 'Too many likes in a short time. Please wait a moment.');
        }
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $c = Database::selectOne("SELECT id FROM comments WHERE id = :id AND status = 'approved' FOR UPDATE", [':id' => $id]);
            if ($c === null) {
                $pdo->rollBack();
                return $r(false, 404, 'That comment is not available.');
            }
            $had = Database::scalar('SELECT 1 FROM comment_likes WHERE comment_id = :c AND voter_hash = :h', [':c' => $id, ':h' => $actor['hash']]);
            if ($had) {
                Database::execute('DELETE FROM comment_likes WHERE comment_id = :c AND voter_hash = :h', [':c' => $id, ':h' => $actor['hash']]);
            } else {
                Database::execute('INSERT INTO comment_likes (comment_id, voter_hash, created_at) VALUES (:c, :h, NOW())', [':c' => $id, ':h' => $actor['hash']]);
            }
            Database::execute('UPDATE comments SET likes = (SELECT COUNT(*) FROM comment_likes WHERE comment_id = :c) WHERE id = :c2', [':c' => $id, ':c2' => $id]);
            $likes = (int) Database::scalar('SELECT likes FROM comments WHERE id = :id', [':id' => $id]);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return $r(true, 200, '', !$had, $likes);
    }

    /** @return array{ok:bool,code:int,message:string} */
    public static function report(int $id, string $reason, string $note, array $actor): array
    {
        $cfg = self::cfg();
        $r = static fn (bool $ok, int $code, string $m): array => ['ok' => $ok, 'code' => $code, 'message' => $m];
        if (!$cfg['reports']) {
            return $r(false, 403, 'Reporting is turned off.');
        }
        if ($id <= 0) {
            return $r(false, 400, 'No comment was selected.');
        }
        if (!isset(self::REASONS[$reason])) {
            return $r(false, 422, 'Please choose a reason.');
        }
        if ($actor['hash'] === null) {
            return $r(false, 400, 'Your browser must accept cookies to report comments.');
        }
        $row = Database::selectOne("SELECT id, article_id, status, owner_hash, user_id FROM comments WHERE id = :id AND status = 'approved'", [':id' => $id]);
        if ($row === null) {
            return $r(false, 404, 'That comment is not available.');
        }
        if (self::owns($row, $actor)) {
            return $r(false, 403, 'You cannot report your own comment.');
        }
        if (!self::throttle('report', 5)) {
            return $r(false, 429, 'Too many reports in a short time. Please wait a moment.');
        }
        if ((int) Database::scalar("SELECT COUNT(*) FROM comment_reports WHERE reporter_hash = :h AND created_at > (NOW() - INTERVAL 1 HOUR)", [':h' => $actor['hash']]) >= 10) {
            return $r(false, 429, 'You have sent many reports this hour. Our team will review them.');
        }
        $note = trim((string) preg_replace('/\s+/u', ' ', $note));
        if (mb_strlen($note) > self::REPORT_NOTE_MAX) {
            return $r(false, 422, 'Please keep the explanation under ' . self::REPORT_NOTE_MAX . ' characters.');
        }
        $n = Database::execute(
            'INSERT IGNORE INTO comment_reports (comment_id, reporter_hash, reason, note, created_at) VALUES (:c, :h, :r, :n, NOW())',
            [':c' => $id, ':h' => $actor['hash'], ':r' => $reason, ':n' => $note !== '' ? $note : null]
        );
        if ($n === 0) {
            return $r(false, 409, 'You have already reported this comment. Thank you.');
        }
        self::log($id, (int) $row['article_id'], $actor['user_id'], 'report', self::REASONS[$reason]);
        $threshold = $cfg['report_threshold'];
        if ($threshold > 0 && (int) Database::scalar("SELECT COUNT(*) FROM comment_reports WHERE comment_id = :c AND status = 'open'", [':c' => $id]) >= $threshold) {
            Database::execute("UPDATE comments SET status = 'pending', updated_at = NOW() WHERE id = :id AND status = 'approved'", [':id' => $id]);
            self::syncCount((int) $row['article_id']);
            self::log($id, (int) $row['article_id'], null, 'auto_hidden', $threshold . ' open reports');
        }
        return $r(true, 200, 'Thank you. Our team will review this comment.');
    }

    /* ===================== Admin moderation ===================== */

    /** Admin tabs: key => [label, SQL condition on alias c]. */
    public const ADMIN_TABS = [
        ''         => ['All', "c.status <> 'deleted' AND c.status <> 'trash'"],
        'pending'  => ['Pending', "c.status = 'pending'"],
        'approved' => ['Approved', "c.status = 'approved'"],
        'rejected' => ['Rejected', "c.status = 'rejected'"],
        'spam'     => ['Spam', "c.status = 'spam'"],
        'reported' => ['Reported', "EXISTS (SELECT 1 FROM comment_reports r WHERE r.comment_id = c.id AND r.status = 'open')"],
        'deleted'  => ['Deleted', "c.status IN ('deleted','trash')"],
    ];

    /** @return array<string,int> count per admin tab (one query) */
    public static function adminCounts(): array
    {
        $parts = [];
        foreach (self::ADMIN_TABS as $k => [, $cond]) {
            $parts[] = 'SUM(' . $cond . ') AS `t_' . ($k === '' ? 'all' : $k) . '`';
        }
        $row = Database::selectOne('SELECT ' . implode(', ', $parts) . ' FROM comments c') ?? [];
        $out = [];
        foreach (array_keys(self::ADMIN_TABS) as $k) {
            $out[$k] = (int) ($row['t_' . ($k === '' ? 'all' : $k)] ?? 0);
        }
        return $out;
    }

    /**
     * Conditions of the admin list filters (tab, search, story) on aliases c (comments) and a (articles). Also used
     * by bulk actions (App\Bulk\CommentResource) to select every comment matching the list.
     * @return array{0:string,1:array<string,mixed>}
     */
    public static function adminWhere(array $f): array
    {
        $tab = array_key_exists($f['tab'] ?? '', self::ADMIN_TABS) ? (string) ($f['tab'] ?? '') : '';
        $where = [self::ADMIN_TABS[$tab][1]];
        $params = [];
        $q = mb_substr(trim((string) ($f['q'] ?? '')), 0, 120);
        if ($q !== '') {
            $where[] = '(c.body LIKE :q1 OR c.guest_name LIKE :q2 OR c.guest_email LIKE :q3 OR c.ip_address = :q4 OR a.title LIKE :q5)';
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $params += [':q1' => $like, ':q2' => $like, ':q3' => $like, ':q4' => $q, ':q5' => $like];
        }
        if (!empty($f['article'])) {
            $where[] = 'c.article_id = :aid';
            $params[':aid'] = (int) $f['article'];
        }
        return [implode(' AND ', $where), $params];
    }

    /**
     * @param array{tab?:string,q?:string,article?:int,sort?:string,page?:int,per?:int} $f
     * @return array{rows:array<int,array<string,mixed>>,total:int,page:int,pages:int,per:int}
     */
    public static function adminSearch(array $f): array
    {
        [$cond, $params] = self::adminWhere($f);
        $where = [$cond];
        $order = match ((string) ($f['sort'] ?? '')) {
            'oldest'  => 'c.created_at ASC, c.id ASC',
            'reports' => 'reports DESC, c.created_at DESC',
            'likes'   => 'c.likes DESC, c.created_at DESC',
            default   => 'c.created_at DESC, c.id DESC',
        };
        $per  = max(10, min(100, (int) ($f['per'] ?? 25)));
        $sqlWhere = 'WHERE ' . implode(' AND ', $where);
        $total = (int) Database::scalar("SELECT COUNT(*) FROM comments c JOIN articles a ON a.id = c.article_id {$sqlWhere}", $params);
        $pages = max(1, (int) ceil($total / $per));
        $page  = max(1, min($pages, (int) ($f['page'] ?? 1)));
        $rows = Database::select(
            "SELECT c.id, c.article_id, c.parent_id, c.root_id, c.depth, c.user_id, c.body, c.guest_name, c.guest_email, c.ip_address,
                    c.status, c.likes, c.created_at, c.edited_at, c.deleted_at,
                    COALESCE(NULLIF(u.name, ''), c.guest_name) AS author,
                    a.title AS article_title, a.slug AS article_slug,
                    p.body AS parent_body, COALESCE(NULLIF(pu.name, ''), p.guest_name) AS parent_author, p.status AS parent_status,
                    (SELECT COUNT(*) FROM comment_reports r WHERE r.comment_id = c.id AND r.status = 'open') AS reports,
                    (SELECT COUNT(*) FROM comments k WHERE k.parent_id = c.id) AS replies
               FROM comments c
               JOIN articles a ON a.id = c.article_id
          LEFT JOIN users u ON u.id = c.user_id
          LEFT JOIN comments p ON p.id = c.parent_id
          LEFT JOIN users pu ON pu.id = p.user_id
              {$sqlWhere}
           ORDER BY {$order}
              LIMIT {$per} OFFSET " . (($page - 1) * $per),
            $params
        );
        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages, 'per' => $per];
    }

    /** Moderation actions an editor may take. */
    public const MOD_ACTIONS = ['approve' => 'approved', 'reject' => 'rejected', 'spam' => 'spam', 'pending' => 'pending', 'delete' => 'deleted', 'restore' => 'approved'];

    /**
     * Apply one moderation action to many comments in one transaction and log each change.
     * @param int[] $ids
     */
    public static function moderate(array $ids, string $action, ?int $userId): int
    {
        $to = self::MOD_ACTIONS[$action] ?? null;
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0)));
        if ($to === null || $ids === []) {
            return 0;
        }
        $in = implode(',', $ids);
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $rows = Database::select("SELECT id, article_id, status FROM comments WHERE id IN ({$in}) FOR UPDATE");
            $changed = 0;
            $articles = [];
            foreach ($rows as $r) {
                if ($r['status'] === $to) {
                    continue;
                }
                Database::execute(
                    'UPDATE comments SET status = :s, updated_at = NOW(), deleted_at = ' . ($to === 'deleted' ? 'NOW()' : 'NULL') . ' WHERE id = :id',
                    [':s' => $to, ':id' => (int) $r['id']]
                );
                if (in_array($to, ['approved', 'rejected', 'spam', 'deleted'], true)) {
                    // the reports were looked at by a person
                    Database::execute(
                        "UPDATE comment_reports SET status = :rs, reviewed_by = :u, reviewed_at = NOW() WHERE comment_id = :c AND status = 'open'",
                        [':rs' => $to === 'approved' ? 'dismissed' : 'actioned', ':u' => $userId, ':c' => (int) $r['id']]
                    );
                }
                self::log((int) $r['id'], (int) $r['article_id'], $userId, $action, $r['status'] . ' -> ' . $to);
                $articles[(int) $r['article_id']] = true;
                $changed++;
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        foreach (array_keys($articles) as $aid) {
            self::syncCount($aid);
        }
        return $changed;
    }

    /** Keep the old admin call working. */
    public static function setStatus(int $id, string $status): void
    {
        $map = array_flip(self::MOD_ACTIONS);
        $map['approved'] = 'approve';
        self::moderate([$id], $map[$status === 'trash' ? 'deleted' : $status] ?? '', Auth::id());
    }

    /** Editor changes the text. */
    public static function adminEdit(int $id, string $body, ?int $userId): bool
    {
        $body = self::cleanBody($body);
        if ($body === '' || mb_strlen($body) > 10000) {
            return false;
        }
        $row = Database::selectOne('SELECT article_id FROM comments WHERE id = :id', [':id' => $id]);
        if ($row === null) {
            return false;
        }
        Database::execute('UPDATE comments SET body = :b, edited_at = NOW(), updated_at = NOW() WHERE id = :id', [':b' => $body, ':id' => $id]);
        self::log($id, (int) $row['article_id'], $userId, 'edit', 'edited by staff');
        self::syncCount((int) $row['article_id']);        // drops this story's cached page: the edited text is on it
        return true;
    }

    /**
     * Remove a deleted comment for good. Refused while replies exist (they would be lost
     * with it, because of ON DELETE CASCADE).
     */
    public static function purge(int $id, ?int $userId): bool
    {
        $row = Database::selectOne("SELECT article_id, status FROM comments WHERE id = :id AND status IN ('deleted','trash','spam','rejected')", [':id' => $id]);
        if ($row === null || (int) Database::scalar('SELECT COUNT(*) FROM comments WHERE parent_id = :id', [':id' => $id]) > 0) {
            return false;
        }
        Database::execute('DELETE FROM comments WHERE id = :id', [':id' => $id]);
        self::log($id, (int) $row['article_id'], $userId, 'purge', 'permanently deleted');
        self::syncCount((int) $row['article_id']);
        return true;
    }

    /** Whole conversation (every status) of the thread a comment belongs to, oldest first. */
    public static function adminThread(int $id): array
    {
        $root = (int) Database::scalar('SELECT COALESCE(root_id, id) FROM comments WHERE id = :id', [':id' => $id]);
        if ($root <= 0) {
            return [];
        }
        return Database::select(
            "SELECT c.id, c.parent_id, c.depth, c.status, c.body, c.created_at, c.edited_at, c.likes, c.guest_email,
                    COALESCE(NULLIF(u.name, ''), c.guest_name) AS author,
                    (SELECT COUNT(*) FROM comment_reports r WHERE r.comment_id = c.id AND r.status = 'open') AS reports
               FROM comments c LEFT JOIN users u ON u.id = c.user_id
              WHERE c.root_id = :r OR c.id = :r2 ORDER BY c.id",
            [':r' => $root, ':r2' => $root]
        );
    }

    /** @return array<int,array<string,mixed>> reports of one comment, newest first */
    public static function reportsFor(int $id): array
    {
        return Database::select(
            'SELECT r.id, r.reason, r.note, r.status, r.created_at, r.reviewed_at, u.name AS reviewer
               FROM comment_reports r LEFT JOIN users u ON u.id = r.reviewed_by
              WHERE r.comment_id = :c ORDER BY r.created_at DESC',
            [':c' => $id]
        );
    }

    public static function dismissReports(int $id, ?int $userId): int
    {
        $n = Database::execute(
            "UPDATE comment_reports SET status = 'dismissed', reviewed_by = :u, reviewed_at = NOW() WHERE comment_id = :c AND status = 'open'",
            [':u' => $userId, ':c' => $id]
        );
        if ($n > 0) {
            self::log($id, (int) Database::scalar('SELECT article_id FROM comments WHERE id = :id', [':id' => $id]), $userId, 'dismiss_reports', $n . ' report(s)');
        }
        return $n;
    }

    /** @return array<int,array<string,mixed>> moderation history of one comment */
    public static function logFor(int $id): array
    {
        return Database::select(
            'SELECT l.action, l.detail, l.created_at, u.name AS who FROM comment_log l LEFT JOIN users u ON u.id = l.user_id
              WHERE l.comment_id = :c ORDER BY l.id DESC LIMIT 50',
            [':c' => $id]
        );
    }

    /** Old name kept for callers outside this class. */
    public static function countByStatus(string $status = ''): int
    {
        return self::adminCounts()[$status] ?? 0;
    }

    /* ===================== Shared helpers ===================== */

    public static function log(?int $commentId, ?int $articleId, ?int $userId, string $action, string $detail = ''): void
    {
        Database::execute(
            'INSERT INTO comment_log (comment_id, article_id, user_id, action, detail, created_at) VALUES (:c, :a, :u, :act, :d, NOW())',
            [':c' => $commentId, ':a' => $articleId, ':u' => $userId, ':act' => mb_substr($action, 0, 30), ':d' => $detail !== '' ? mb_substr($detail, 0, 500) : null]
        );
    }

    /** Recompute the denormalised articles.comment_count: comments readers can actually see. */
    public static function syncCount(int $articleId): void
    {
        if ($articleId <= 0) {
            return;
        }
        Database::execute('UPDATE articles SET comment_count = :n WHERE id = :id', [':n' => self::countApproved($articleId), ':id' => $articleId]);
        // only this story's cached page shows the new comment count and list
        $slug = (string) Database::scalar('SELECT slug FROM articles WHERE id = :id', [':id' => $articleId]);
        if ($slug !== '') {
            PageCache::forgetPaths(['/article/' . $slug, '/live/' . $slug]);
        }
    }
}
