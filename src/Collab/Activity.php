<?php

declare(strict_types=1);

namespace App\Collab;

use App\Auth;
use App\Database;

/**
 * Internal activity of a story (assignment, credits, comments, suggestions, restores, conflicts) and the contribution
 * summary per person. Never shown to readers and never used to credit anyone automatically.
 */
final class Activity
{
    public const LABELS = [
        'assign'      => 'Assignment',
        'credits'     => 'Byline changed',
        'team'        => 'Team changed',
        'comment'     => 'Comment',
        'reply'       => 'Reply',
        'resolve'     => 'Comment resolved',
        'reopen'      => 'Comment reopened',
        'suggest'     => 'Suggested edit',
        'accept'      => 'Suggestion accepted',
        'reject'      => 'Suggestion rejected',
        'restore'     => 'Revision restored',
        'conflict'    => 'Conflicting save kept',
        'merge'       => 'Changes merged',
        'resolved'    => 'Conflict resolved',
    ];

    public static function log(int $articleId, string $action, string $detail = '', ?int $userId = null): void
    {
        try {
            Database::execute(
                'INSERT INTO article_activity_logs (article_id, user_id, action, detail, created_at) VALUES (:a, :u, :ac, :d, NOW())',
                [':a' => $articleId, ':u' => $userId ?? (Auth::id() ?: null), ':ac' => mb_substr($action, 0, 40), ':d' => $detail !== '' ? mb_substr($detail, 0, 500) : null]
            );
        } catch (\Throwable $e) {
            error_log('[collab] activity: ' . $e->getMessage());   // the audit trail never blocks the work itself
        }
    }

    /** @return list<array<string,mixed>> newest first */
    public static function recent(int $articleId, int $limit = 30): array
    {
        return Database::select(
            'SELECT l.action, l.detail, l.created_at, u.name AS user_name FROM article_activity_logs l LEFT JOIN users u ON u.id = l.user_id
              WHERE l.article_id = :a ORDER BY l.created_at DESC, l.id DESC LIMIT ' . max(1, min(200, $limit)),
            [':a' => $articleId]
        );
    }

    /**
     * Who did what on a story: saved versions, words added / removed, comments, workflow steps. Credited or not.
     * @return list<array<string,mixed>>
     */
    public static function contributions(int $articleId): array
    {
        $rows = [];
        $add = static function (int $uid, string $name, string $k, int $n) use (&$rows): void {
            if ($uid <= 0) {
                return;
            }
            $rows[$uid] ??= ['user_id' => $uid, 'name' => $name, 'saves' => 0, 'words_added' => 0, 'words_removed' => 0, 'comments' => 0, 'reviews' => 0, 'last' => ''];
            $rows[$uid][$k] += $n;
        };
        foreach (Database::select(
            "SELECT r.user_id, MAX(r.user_name) AS name, COUNT(*) AS n, SUM(r.words_added) AS wa, SUM(r.words_removed) AS wr, MAX(r.created_at) AS last
               FROM article_revisions r WHERE r.article_id = :a AND r.kind IN ('save','merge','restore','suggestion') GROUP BY r.user_id",
            [':a' => $articleId]
        ) as $r) {
            $uid = (int) $r['user_id'];
            $add($uid, (string) $r['name'], 'saves', (int) $r['n']);
            $add($uid, (string) $r['name'], 'words_added', (int) $r['wa']);
            $add($uid, (string) $r['name'], 'words_removed', (int) $r['wr']);
            if ($uid > 0) {
                $rows[$uid]['last'] = max($rows[$uid]['last'], (string) $r['last']);
            }
        }
        foreach (Database::select(
            'SELECT c.user_id, u.name, COUNT(*) AS n FROM article_comments c JOIN users u ON u.id = c.user_id WHERE c.article_id = :a GROUP BY c.user_id, u.name',
            [':a' => $articleId]
        ) as $r) {
            $add((int) $r['user_id'], (string) $r['name'], 'comments', (int) $r['n']);
        }
        foreach (Database::select(
            "SELECT e.user_id, u.name, COUNT(*) AS n FROM article_events e JOIN users u ON u.id = e.user_id
              WHERE e.article_id = :a AND e.action IN ('approve','approve_step','reject','publish','schedule') GROUP BY e.user_id, u.name",
            [':a' => $articleId]
        ) as $r) {
            $add((int) $r['user_id'], (string) $r['name'], 'reviews', (int) $r['n']);
        }
        $credited = [];
        foreach (Credits::forArticle($articleId) as $c) {
            $credited[(int) $c['user_id']] = (string) $c['role'];
        }
        foreach ($rows as $uid => &$r) {
            $r['credit'] = $credited[$uid] ?? '';
        }
        unset($r);
        usort($rows, static fn (array $a, array $b): int => [$b['saves'], $b['words_added']] <=> [$a['saves'], $a['words_added']]);
        return array_values($rows);
    }
}
