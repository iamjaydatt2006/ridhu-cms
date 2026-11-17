<?php

declare(strict_types=1);

namespace App;

/**
 * Reader comments with moderation.
 */
final class Comments
{
    public static function approvedFor(int $articleId, int $limit = 50): array
    {
        return Database::select(
            "SELECT id, guest_name, body, likes, created_at
               FROM comments
              WHERE article_id = :aid AND status = 'approved'
              ORDER BY created_at DESC
              LIMIT " . max(1, $limit),
            [':aid' => $articleId]
        );
    }

    public static function countApproved(int $articleId): int
    {
        return (int) Database::scalar(
            "SELECT COUNT(*) FROM comments WHERE article_id = :aid AND status = 'approved'",
            [':aid' => $articleId]
        );
    }

    /**
     * Store a guest comment. Returns the status it was saved with
     * ('pending' when moderation is on, otherwise 'approved').
     */
    public static function create(int $articleId, string $name, string $email, string $body, ?string $ip): string
    {
        $status = Settings::get('comments_moderation', '1') === '1' ? 'pending' : 'approved';
        Database::execute(
            "INSERT INTO comments (article_id, guest_name, guest_email, body, status, ip_address)
             VALUES (:aid, :name, :email, :body, :status, :ip)",
            [
                ':aid'    => $articleId,
                ':name'   => mb_substr($name, 0, 120),
                ':email'  => mb_substr($email, 0, 160),
                ':body'   => mb_substr($body, 0, 5000),
                ':status' => $status,
                ':ip'     => $ip,
            ]
        );
        self::syncCount($articleId);
        return $status;
    }

    /* ===================== Admin moderation ===================== */

    public static function adminList(string $status = '', int $limit = 200): array
    {
        $where  = $status !== '' ? 'WHERE c.status = :st' : '';
        $params = $status !== '' ? [':st' => $status] : [];
        return Database::select(
            "SELECT c.id, c.body, c.guest_name, c.guest_email, c.status, c.created_at,
                    a.title AS article_title, a.slug AS article_slug
               FROM comments c
               JOIN articles a ON a.id = c.article_id
              {$where}
           ORDER BY c.created_at DESC
              LIMIT " . max(1, $limit),
            $params
        );
    }

    public static function countByStatus(string $status = ''): int
    {
        if ($status === '') {
            return (int) Database::scalar('SELECT COUNT(*) FROM comments');
        }
        return (int) Database::scalar('SELECT COUNT(*) FROM comments WHERE status = :s', [':s' => $status]);
    }

    public static function setStatus(int $id, string $status): void
    {
        if (in_array($status, ['pending', 'approved', 'spam', 'trash'], true)) {
            Database::execute('UPDATE comments SET status = :s WHERE id = :id', [':s' => $status, ':id' => $id]);
            self::syncCount((int) Database::scalar('SELECT article_id FROM comments WHERE id = :id', [':id' => $id]));
        }
    }

    public static function delete(int $id): void
    {
        $aid = (int) Database::scalar('SELECT article_id FROM comments WHERE id = :id', [':id' => $id]);
        Database::execute('DELETE FROM comments WHERE id = :id', [':id' => $id]);
        self::syncCount($aid);
    }

    /** Recompute the denormalised articles.comment_count (approved comments) for one article. */
    private static function syncCount(int $articleId): void
    {
        if ($articleId <= 0) {
            return;
        }
        Database::execute(
            "UPDATE articles SET comment_count =
                (SELECT COUNT(*) FROM comments WHERE article_id = :a AND status = 'approved')
             WHERE id = :a2",
            [':a' => $articleId, ':a2' => $articleId]
        );
    }
}
