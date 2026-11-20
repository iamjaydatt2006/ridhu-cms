<?php

declare(strict_types=1);

namespace App\Collab;

use App\Auth;
use App\Database;
use App\Permissions;

/**
 * Glue between the existing editorial workflow (App\Workflow) and the collaboration system: assignment status,
 * team notifications for every workflow step, the optional second approval, and the deadline reminder tick.
 */
final class Hooks
{
    /**
     * Two-step approval (Config::approvalSteps() = 2): an approval only completes when two different people approved
     * this submission and the last of them holds the publish right. Returns true when this approval completes it.
     */
    public static function approvalCompletes(int $articleId): bool
    {
        if (Config::approvalSteps() < 2) {
            return true;
        }
        $since = (string) (Database::scalar("SELECT MAX(created_at) FROM article_events WHERE article_id = :a AND action = 'submit'", [':a' => $articleId]) ?? '');
        $first = Database::selectOne(
            "SELECT user_id FROM article_events WHERE article_id = :a AND action = 'approve_step'" . ($since !== '' ? ' AND created_at >= :s' : '') . ' ORDER BY id DESC LIMIT 1',
            $since !== '' ? [':a' => $articleId, ':s' => $since] : [':a' => $articleId]
        );
        $me = (int) Auth::id();
        return $first !== null && (int) $first['user_id'] !== $me && Auth::can('publish');
    }

    /** Called by App\Workflow after every status change (and after scheduled publishing). */
    public static function workflow(int $articleId, string $action, string $from, string $to, string $note = ''): void
    {
        try {
            Assignments::onWorkflow($articleId, $action);
            $title = '“' . mb_strimwidth((string) (Database::scalar('SELECT title FROM articles WHERE id = :a', [':a' => $articleId]) ?: 'Untitled'), 0, 90, '…') . '”';
            $me = (string) (Auth::user()['name'] ?? 'The newsroom');
            $url = Notify::editUrl($articleId);
            // one notice per workflow event (a resubmission is a new event); the same person repeating the same step
            // within a minute (double click, retried request) is the same event
            $evt = (int) Database::scalar('SELECT MAX(id) FROM article_events WHERE article_id = :a AND action = :ac', [':a' => $articleId, ':ac' => $action]);
            $prev = Database::selectOne('SELECT action, user_id, created_at FROM article_events WHERE article_id = :a AND id < :e ORDER BY id DESC LIMIT 1', [':a' => $articleId, ':e' => $evt]);
            if ($prev !== null && $prev['action'] === $action && (int) $prev['user_id'] === (int) Auth::id() && strtotime((string) $prev['created_at']) > time() - 60) {
                return;                                   // nothing happened in between: the same step repeated
            }
            $bucket = (string) $evt;
            $team = Access::teamIds($articleId);
            switch ($action) {
                case 'submit':
                    Notify::send(self::reviewers($articleId), 'submitted', $articleId, $me . ' submitted ' . $title . ' for review', $note, $url, 'submit:' . $articleId . ':' . $bucket);
                    break;
                case 'reject':
                    Notify::send($team, 'changes', $articleId, $me . ' requested changes on ' . $title, $note, $url, 'changes:' . $articleId . ':' . $bucket);
                    break;
                case 'approve_step':
                    Notify::send(self::seniors(), 'submitted', $articleId, $me . ' approved ' . $title . ' — a second approval is needed', $note, $url, 'step:' . $articleId . ':' . $bucket);
                    Notify::send($team, 'approved', $articleId, $me . ' gave the first approval to ' . $title, '', $url, 'stepteam:' . $articleId . ':' . $bucket);
                    break;
                case 'approve':
                    Notify::send($team, 'approved', $articleId, $me . ' approved ' . $title, $note, $url, 'approve:' . $articleId . ':' . $bucket);
                    break;
                case 'publish':
                case 'auto_publish':
                    if ($from !== 'published') {
                        Notify::send($team, 'published', $articleId, $title . ' is published', $action === 'auto_publish' ? 'Published on schedule.' : 'Published by ' . $me . '.', $url, 'published:' . $articleId . ':' . $bucket, $action === 'auto_publish' ? 0 : null);
                    }
                    break;
            }
        } catch (\Throwable $e) {
            error_log('[collab] workflow hook: ' . $e->getMessage());    // never block the workflow itself
        }
    }

    /** Who reviews a submission: the assigned editor and team reviewers, else everyone with the verify right. @return list<int> */
    private static function reviewers(int $articleId): array
    {
        $ids = [];
        $as = Assignments::get($articleId);
        if (!empty($as['editor_id'])) {
            $ids[] = (int) $as['editor_id'];
        }
        foreach (Assignments::team($articleId) as $t) {
            if ($t['role'] !== 'contributor') {
                $ids[] = (int) $t['user_id'];
            }
        }
        if ($ids !== []) {
            return $ids;
        }
        return self::withRight('verify');
    }

    /** @return list<int> */
    private static function seniors(): array
    {
        return self::withRight('publish');
    }

    /** @return list<int> active staff whose role holds the right */
    private static function withRight(string $perm): array
    {
        $roles = Permissions::rolesWith($perm);
        $in = implode(',', array_map(static fn (string $r): string => "'" . preg_replace('/[^a-z]/', '', $r) . "'", $roles));
        return array_map(static fn (array $r): int => (int) $r['id'], Database::select("SELECT id FROM users WHERE status = 'active' AND role IN ($in) LIMIT 200"));
    }

    /** Deadline reminders, at most every five minutes (from App\Workflow::tick and tools/cron.php). */
    public static function tick(): void
    {
        if (\App\Settings::raw(Schema::VERSION) === null) {
            return;                                  // tables not created yet (first request of an install or upgrade)
        }
        $lock = APP_ROOT . '/storage/cache/collab.tick';
        $last = is_file($lock) ? (int) @filemtime($lock) : 0;
        if (time() - $last < 300) {
            return;
        }
        @touch($lock);
        try {
            Assignments::remindDeadlines();
        } catch (\Throwable $e) {
            error_log('[collab] tick: ' . $e->getMessage());
        }
    }
}
