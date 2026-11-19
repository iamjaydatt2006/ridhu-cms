<?php

declare(strict_types=1);

namespace App\Bulk;

use App\Auth;
use App\Comments;
use App\Database;

/** Bulk moderation of reader comments: App\Comments does the work (moderation log, report status, comment counts). */
final class CommentResource extends Resource
{
    public function key(): string { return 'comments'; }
    public function nouns(): array { return ['comment', 'comments']; }
    protected function table(): string { return 'comments'; }
    protected function alias(): string { return 'c'; }
    protected function from(): string { return 'comments c JOIN articles a ON a.id = c.article_id'; }

    public function allowed(): bool
    {
        return Auth::can('comments');
    }

    public function actions(): array
    {
        $a = [
            'approve' => ['label' => 'Approve', 'icon' => 'fa-check', 'group' => 'status', 'when' => ['pending', 'rejected', 'spam']],
            'reject'  => ['label' => 'Reject', 'icon' => 'fa-ban', 'group' => 'status', 'when' => ['pending', 'approved', 'spam']],
            'spam'    => ['label' => 'Mark as Spam', 'icon' => 'fa-shield-virus', 'group' => 'status', 'when' => ['pending', 'approved', 'rejected']],
            'pending' => ['label' => 'Move to Pending', 'icon' => 'fa-hourglass-half', 'group' => 'status', 'when' => ['approved', 'rejected', 'spam']],
            'dismiss' => ['label' => 'Dismiss Reports', 'icon' => 'fa-flag', 'group' => 'status', 'when' => ['reported']],
            'delete'  => ['label' => 'Delete', 'icon' => 'fa-trash', 'group' => 'trash', 'when' => ['pending', 'approved', 'rejected', 'spam'], 'danger' => true,
                'confirm' => 'Delete the selected comments? Replies stay and show “This comment has been removed.” They can be restored from the Deleted tab.'],
            'restore' => ['label' => 'Restore', 'icon' => 'fa-rotate-left', 'group' => 'trash', 'when' => ['deleted', 'trash']],
        ];
        if (Auth::isAdmin()) {
            $a['purge'] = ['label' => 'Delete Permanently', 'icon' => 'fa-trash-can', 'group' => 'trash', 'when' => ['deleted', 'trash', 'spam', 'rejected'], 'danger' => true, 'typed' => true,
                'confirm' => 'Delete the selected comments permanently? This cannot be undone. Comments that still have replies are kept and reported.'];
        }
        $a['export'] = ['label' => 'Export (CSV)', 'icon' => 'fa-file-csv', 'group' => 'export'];
        return $a;
    }

    public function filterSql(array $filters): array
    {
        return Comments::adminWhere(['tab' => (string) ($filters['status'] ?? ''), 'q' => (string) ($filters['q'] ?? ''), 'article' => (int) ($filters['article'] ?? 0)]);
    }

    public function load(array $ids): array
    {
        return self::byId("SELECT c.id, c.article_id, c.status, c.body, c.guest_name, c.guest_email, c.ip_address, c.created_at, c.likes,
                COALESCE(NULLIF(u.name, ''), c.guest_name) AS author, a.title AS article_title,
                (SELECT COUNT(*) FROM comment_reports r WHERE r.comment_id = c.id AND r.status = 'open') AS reports
            FROM comments c JOIN articles a ON a.id = c.article_id LEFT JOIN users u ON u.id = c.user_id WHERE c.id IN {in}", $ids);
    }

    public function states(array $row): array
    {
        $s = [(string) $row['status']];
        if ((int) $row['reports'] > 0) { $s[] = 'reported'; }
        return $s;
    }

    public function title(array $row): string
    {
        return 'Comment #' . (int) $row['id'] . ' by ' . ((string) ($row['author'] ?: 'Guest'));
    }

    public function transactional(string $action): bool
    {
        return false;                                          // Comments::moderate() runs its own transaction
    }

    public function apply(array $row, string $action, array $params, int $seq): string
    {
        $id = (int) $row['id'];
        $uid = Auth::id();
        if (isset(Comments::MOD_ACTIONS[$action])) {
            if (Comments::moderate([$id], $action, $uid) === 0) {
                throw new Skip('already ' . Comments::MOD_ACTIONS[$action] . '.');
            }
            return '';
        }
        if ($action === 'dismiss') {
            if (Comments::dismissReports($id, $uid) === 0) {
                throw new Skip('no open reports.');
            }
            return '';
        }
        if ($action === 'purge') {
            if (!Auth::isAdmin()) {
                throw new \RuntimeException('only administrators can delete comments permanently.');
            }
            if (!Comments::purge($id, $uid)) {
                throw new \RuntimeException('kept: it still has replies (delete them first), or it is not removed, rejected or spam.');
            }
            return 'deleted permanently';
        }
        throw new \RuntimeException('unknown action.');
    }

    public function exportColumns(): array
    {
        return ['ID', 'Author', 'Email', 'IP', 'Status', 'Reports', 'Likes', 'Story', 'Date', 'Comment'];
    }

    public function exportRow(array $row): array
    {
        return [(int) $row['id'], (string) ($row['author'] ?: 'Guest'), (string) $row['guest_email'], (string) $row['ip_address'], (string) $row['status'],
            (int) $row['reports'], (int) $row['likes'], (string) $row['article_title'], (string) $row['created_at'], (string) $row['body']];
    }
}
