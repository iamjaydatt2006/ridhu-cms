<?php

declare(strict_types=1);

namespace App\Collab;

use App\Auth;
use App\Database;

/**
 * Internal editorial discussion of a story (tables article_comments, article_comment_replies). Never rendered on
 * public pages: only collab-api.php serves it, and only to people who may open the story (Access::canOpen).
 *
 * A comment is general or attached to a paragraph (anchor = hash of the paragraph's text plus an excerpt, so it still
 * shows where it was made after edits). A suggestion proposes replacing a phrase of a paragraph; accepting it changes
 * the story on the server as a new version (with the same version check as any save), rejecting it only closes it.
 * @username mentions notify active staff members.
 */
final class Notes
{
    public const MAX_BODY = 5000;
    /** comments + replies one person may post per minute */
    public const RATE = 20;

    /** @return list<array<string,mixed>> comments with their replies, open first */
    public static function list(int $articleId): array
    {
        $rows = Database::select(
            'SELECT c.*, u.name AS user_name, u.username, u.avatar, r.name AS resolver_name
               FROM article_comments c LEFT JOIN users u ON u.id = c.user_id LEFT JOIN users r ON r.id = c.resolved_by
              WHERE c.article_id = :a ORDER BY (c.status = \'open\') DESC, c.created_at DESC LIMIT 300',
            [':a' => $articleId]
        );
        if ($rows === []) {
            return [];
        }
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $rows);
        $replies = [];
        foreach (Database::select(
            'SELECT p.*, u.name AS user_name, u.username, u.avatar FROM article_comment_replies p LEFT JOIN users u ON u.id = p.user_id
              WHERE p.comment_id IN (' . implode(',', $ids) . ') ORDER BY p.created_at ASC, p.id ASC'
        ) as $p) {
            $replies[(int) $p['comment_id']][] = $p;
        }
        foreach ($rows as &$r) {
            $r['replies'] = $replies[(int) $r['id']] ?? [];
        }
        unset($r);
        return $rows;
    }

    public static function openCount(int $articleId): int
    {
        return (int) Database::scalar("SELECT COUNT(*) FROM article_comments WHERE article_id = :a AND status = 'open'", [':a' => $articleId]);
    }

    /** Posts in the last minute by this person (rate limit). */
    private static function throttle(int $userId): void
    {
        $n = (int) Database::scalar(
            'SELECT (SELECT COUNT(*) FROM article_comments WHERE user_id = :u AND created_at > NOW() - INTERVAL 1 MINUTE)
                  + (SELECT COUNT(*) FROM article_comment_replies WHERE user_id = :u2 AND created_at > NOW() - INTERVAL 1 MINUTE)',
            [':u' => $userId, ':u2' => $userId]
        );
        if ($n >= self::RATE) {
            throw new \RuntimeException('You are posting very quickly. Please wait a minute and try again.');
        }
    }

    private static function cleanBody(string $s, bool $required = true): string
    {
        $s = trim(str_replace("\r\n", "\n", (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s)));
        if ($required && $s === '') {
            throw new \RuntimeException('Write a comment first.');
        }
        if (mb_strlen($s) > self::MAX_BODY) {
            throw new \RuntimeException('Comments are limited to ' . number_format(self::MAX_BODY) . ' characters.');
        }
        return $s;
    }

    /**
     * @param array{kind?:string,body?:string,anchor?:string,from?:string,to?:string} $in
     * @return int new comment id
     */
    public static function add(int $articleId, array $in): int
    {
        $uid = (int) Auth::id();
        self::throttle($uid);
        $kind = ($in['kind'] ?? '') === 'suggestion' ? 'suggestion' : 'comment';
        $anchor = trim(mb_substr((string) ($in['anchor'] ?? ''), 0, 500));
        $from = $to = null;
        if ($kind === 'suggestion') {
            $from = trim((string) ($in['from'] ?? ''));
            $to = (string) ($in['to'] ?? '');
            if ($from === '' || mb_strlen($from) > 2000 || mb_strlen($to) > 2000) {
                throw new \RuntimeException('A suggestion needs the words to replace (up to 2,000 characters) and the new words.');
            }
            if ($from === $to) {
                throw new \RuntimeException('The suggested words are the same as the current ones.');
            }
            $content = (string) Database::scalar('SELECT content FROM articles WHERE id = :a', [':a' => $articleId]);
            if (!str_contains(Merge::text($content), $from)) {
                throw new \RuntimeException('Those words were not found in the saved story text. Save your changes first, or copy the words exactly.');
            }
            if ($anchor === '') {
                foreach (Merge::blocks($content) as $b) {
                    if (str_contains(Merge::text($b), $from)) {
                        $anchor = mb_substr(Merge::text($b), 0, 500);
                        break;
                    }
                }
            }
        }
        $body = self::cleanBody((string) ($in['body'] ?? ''), $kind === 'comment');
        Database::execute(
            'INSERT INTO article_comments (article_id, user_id, kind, body, anchor_key, anchor_text, suggest_from, suggest_to, status, created_at, updated_at)
             VALUES (:a, :u, :k, :b, :ak, :at, :f, :t, \'open\', NOW(), NOW())',
            [':a' => $articleId, ':u' => $uid, ':k' => $kind, ':b' => $body, ':ak' => $anchor !== '' ? Merge::anchorKey($anchor) : null,
             ':at' => $anchor !== '' ? mb_substr($anchor, 0, 500) : null, ':f' => $from, ':t' => $to]
        );
        $id = Database::lastInsertId();
        Activity::log($articleId, $kind === 'suggestion' ? 'suggest' : 'comment', mb_strimwidth($kind === 'suggestion' ? '“' . $from . '” → “' . $to . '”' : $body, 0, 300, '…'));
        $title = self::storyTitle($articleId);
        $me = (string) (Auth::user()['name'] ?? 'Someone');
        $mentioned = self::notifyMentions($articleId, $body, 'comment-' . $id, 'c' . $id);
        $others = array_values(array_diff(Access::teamIds($articleId), $mentioned));
        Notify::send($others, 'comment', $articleId, $me . ($kind === 'suggestion' ? ' suggested an edit on ' : ' commented on ') . $title,
            mb_strimwidth($kind === 'suggestion' ? '“' . $from . '” → “' . $to . '”' : $body, 0, 300, '…'), Notify::editUrl($articleId, 'comment-' . $id), 'comment:' . $id);
        return $id;
    }

    public static function reply(int $commentId, string $body): int
    {
        $c = self::find($commentId);
        $uid = (int) Auth::id();
        self::throttle($uid);
        $body = self::cleanBody($body);
        Database::execute('INSERT INTO article_comment_replies (comment_id, user_id, body, created_at) VALUES (:c, :u, :b, NOW())', [':c' => $commentId, ':u' => $uid, ':b' => $body]);
        $rid = Database::lastInsertId();
        Database::execute('UPDATE article_comments SET updated_at = NOW() WHERE id = :c', [':c' => $commentId]);
        $aid = (int) $c['article_id'];
        Activity::log($aid, 'reply', mb_strimwidth($body, 0, 300, '…'));
        $mentioned = self::notifyMentions($aid, $body, 'comment-' . $commentId, 'r' . $rid);
        // the comment's author and everyone who replied before hear about the reply
        $thread = array_map('intval', array_column(Database::select('SELECT DISTINCT user_id FROM article_comment_replies WHERE comment_id = :c AND user_id IS NOT NULL', [':c' => $commentId]), 'user_id'));
        $thread[] = (int) $c['user_id'];
        $me = (string) (Auth::user()['name'] ?? 'Someone');
        Notify::send(array_values(array_diff($thread, $mentioned)), 'comment', $aid, $me . ' replied on ' . self::storyTitle($aid), mb_strimwidth($body, 0, 300, '…'),
            Notify::editUrl($aid, 'comment-' . $commentId), 'reply:' . $rid);
        return $rid;
    }

    public static function setStatus(int $commentId, string $status): void
    {
        $c = self::find($commentId);
        if ($c['kind'] === 'suggestion' && in_array($c['status'], ['accepted', 'rejected'], true)) {
            throw new \RuntimeException('This suggestion was already ' . $c['status'] . '.');
        }
        $to = $status === 'resolved' ? 'resolved' : 'open';
        Database::execute(
            'UPDATE article_comments SET status = :s, resolved_by = :b, resolved_at = :t, updated_at = NOW() WHERE id = :c',
            [':s' => $to, ':b' => $to === 'resolved' ? Auth::id() : null, ':t' => $to === 'resolved' ? date('Y-m-d H:i:s') : null, ':c' => $commentId]
        );
        Activity::log((int) $c['article_id'], $to === 'resolved' ? 'resolve' : 'reopen', mb_strimwidth((string) ($c['body'] ?: $c['suggest_from']), 0, 200, '…'));
    }

    /**
     * Accept a suggestion: replace the words in the saved story text as a new version. Caller checks Access::canEdit.
     * @return int the new version
     */
    public static function accept(int $commentId): int
    {
        $c = self::find($commentId);
        if ($c['kind'] !== 'suggestion' || $c['status'] !== 'open') {
            throw new \RuntimeException('Only open suggestions can be accepted.');
        }
        $aid = (int) $c['article_id'];
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $cur = Revisions::version($aid, true);
            $before = Revisions::snapshot($aid);
            $new = self::replaceIn((string) $before['content'], $c['anchor_key'] !== null ? (string) $c['anchor_key'] : null, (string) $c['suggest_from'], (string) $c['suggest_to']);
            if ($new === null) {
                throw new \RuntimeException('The words of this suggestion are no longer in the story (or cross formatting). Apply it by hand, then resolve it.');
            }
            $snap = $before;
            $snap['content'] = $new;
            Revisions::apply($aid, $snap);
            $v = Revisions::commit($aid, $before, 'suggestion', $cur, 'Suggestion #' . $commentId . ' by ' . ($c['user_name'] ?? 'a colleague'));
            Database::execute("UPDATE article_comments SET status = 'accepted', resolved_by = :b, resolved_at = NOW(), updated_at = NOW() WHERE id = :c", [':b' => Auth::id(), ':c' => $commentId]);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        Activity::log($aid, 'accept', '“' . $c['suggest_from'] . '” → “' . $c['suggest_to'] . '”');
        Notify::send([(int) $c['user_id']], 'comment', $aid, (string) (Auth::user()['name'] ?? 'An editor') . ' accepted your suggestion on ' . self::storyTitle($aid),
            '“' . mb_strimwidth((string) $c['suggest_from'], 0, 120, '…') . '” → “' . mb_strimwidth((string) $c['suggest_to'], 0, 120, '…') . '”', Notify::editUrl($aid, 'comment-' . $commentId), 'accepted:' . $commentId);
        return (int) ($v ?? Revisions::version($aid));
    }

    public static function reject(int $commentId, string $why = ''): void
    {
        $c = self::find($commentId);
        if ($c['kind'] !== 'suggestion' || $c['status'] !== 'open') {
            throw new \RuntimeException('Only open suggestions can be rejected.');
        }
        Database::execute("UPDATE article_comments SET status = 'rejected', resolved_by = :b, resolved_at = NOW(), updated_at = NOW() WHERE id = :c", [':b' => Auth::id(), ':c' => $commentId]);
        if (trim($why) !== '') {
            self::reply($commentId, $why);
        }
        Activity::log((int) $c['article_id'], 'reject', '“' . $c['suggest_from'] . '” → “' . $c['suggest_to'] . '”');
        Notify::send([(int) $c['user_id']], 'comment', (int) $c['article_id'], (string) (Auth::user()['name'] ?? 'An editor') . ' did not accept your suggestion on ' . self::storyTitle((int) $c['article_id']),
            trim($why), Notify::editUrl((int) $c['article_id'], 'comment-' . $commentId), 'rejected:' . $commentId);
    }

    /**
     * Replace the first occurrence of $from with $to inside one text node of the anchored paragraph (or of any
     * paragraph when the anchor no longer matches). Markup is never touched. Null when the words are not found whole.
     */
    public static function replaceIn(string $content, ?string $anchorKey, string $from, string $to): ?string
    {
        $blocks = Merge::blocks($content);
        $order = array_keys($blocks);
        if ($anchorKey !== null) {
            usort($order, static fn (int $x, int $y): int => (Merge::anchorKey(Merge::text($blocks[$y])) === $anchorKey) <=> (Merge::anchorKey(Merge::text($blocks[$x])) === $anchorKey));
        }
        foreach ($order as $i) {
            if (!str_contains(Merge::text($blocks[$i]), $from)) {
                continue;
            }
            $doc = new \DOMDocument();
            $prev = libxml_use_internal_errors(true);
            $doc->loadHTML('<?xml encoding="utf-8"?><div id="rcroot">' . $blocks[$i] . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
            $root = $doc->getElementById('rcroot');
            if ($root === null) {
                continue;
            }
            foreach ((new \DOMXPath($doc))->query('.//text()', $root) ?: [] as $t) {
                $v = (string) $t->nodeValue;
                $pos = mb_strpos($v, $from);
                if ($pos === false) {
                    // the editor stores non-breaking spaces; match them as spaces too
                    $pos = mb_strpos(str_replace("\u{00A0}", ' ', $v), $from);
                }
                if ($pos !== false) {
                    $t->nodeValue = mb_substr($v, 0, $pos) . $to . mb_substr($v, $pos + mb_strlen($from));
                    $html = '';
                    foreach ($root->childNodes as $n) {
                        $html .= $doc->saveHTML($n);
                    }
                    $blocks[$i] = $html;
                    return implode("\n", $blocks);
                }
            }
        }
        return null;
    }

    /** @return list<int> people notified */
    private static function notifyMentions(int $articleId, string $body, string $hash, string $key): array
    {
        if (!preg_match_all('/(?<![\w@.])@([A-Za-z0-9_](?:[A-Za-z0-9._-]{0,78}[A-Za-z0-9_]))/u', $body, $m)) {
            return [];
        }
        $names = array_values(array_unique(array_map('strtolower', $m[1])));
        $names = array_slice($names, 0, 20);
        $in = implode(',', array_fill(0, count($names), '?'));
        $users = Database::select("SELECT id FROM users WHERE LOWER(username) IN ($in) AND status = 'active' AND role IN ('admin','editor','reporter','author')", $names);
        $ids = array_map(static fn (array $u): int => (int) $u['id'], $users);
        $me = (string) (Auth::user()['name'] ?? 'Someone');
        Notify::send($ids, 'mention', $articleId, $me . ' mentioned you on ' . self::storyTitle($articleId), mb_strimwidth($body, 0, 300, '…'), Notify::editUrl($articleId, $hash), 'mention:' . $key);
        return $ids;
    }

    /** Comment or reply text as safe HTML: escaped, line breaks kept, @mentions marked. */
    public static function render(string $body): string
    {
        $h = e($body);
        $h = (string) preg_replace('/(?<![\w@.])@([A-Za-z0-9_](?:[A-Za-z0-9._-]{0,78}[A-Za-z0-9_]))/u', '<span class="cl-mention">@$1</span>', $h);
        return nl2br($h, false);
    }

    /** @return array<string,mixed> */
    public static function find(int $commentId): array
    {
        $c = Database::selectOne('SELECT c.*, u.name AS user_name FROM article_comments c LEFT JOIN users u ON u.id = c.user_id WHERE c.id = :c', [':c' => $commentId]);
        if ($c === null) {
            throw new \RuntimeException('Comment not found.');
        }
        return $c;
    }

    private static function storyTitle(int $articleId): string
    {
        $t = (string) (Database::scalar('SELECT title FROM articles WHERE id = :a', [':a' => $articleId]) ?: 'a story');
        return '“' . mb_strimwidth($t, 0, 90, '…') . '”';
    }
}
