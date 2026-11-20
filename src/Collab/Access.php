<?php

declare(strict_types=1);

namespace App\Collab;

use App\Auth;
use App\Database;

/**
 * Who may open, edit and discuss a story. Every collaboration endpoint checks these on the server.
 *
 *   administrators and editors      every story (as before)
 *   reporters and authors           stories they belong to: primary author, credited in article_authors,
 *                                   internal collaborator, or the assigned reporter / editor
 *   editing a live story            (published, scheduled, archived, trash) needs the "publish" right
 */
final class Access
{
    private const LIVE = ['published', 'scheduled', 'archived', 'trash'];

    /** @var array<int,bool> */
    private static array $memberCache = [];

    public static function isMember(int $articleId, ?int $userId = null): bool
    {
        $userId ??= (int) Auth::id();
        if ($articleId <= 0 || $userId <= 0) {
            return false;
        }
        $key = $articleId * 100000 + $userId;
        if (isset(self::$memberCache[$key])) {
            return self::$memberCache[$key];
        }
        $n = (int) Database::scalar('SELECT COUNT(*) FROM articles a WHERE a.id = :a AND ' . self::memberSql($userId), [':a' => $articleId]);
        return self::$memberCache[$key] = $n > 0;
    }

    public static function forget(): void
    {
        self::$memberCache = [];
    }

    /** May open the story in the editor and read its internal comments and history. */
    public static function canOpen(int $articleId): bool
    {
        if (!Auth::check()) {
            return false;
        }
        if (!Auth::isContributor()) {
            return true;                      // admin, editor
        }
        return self::isMember($articleId);
    }

    /** May save changes to the story's fields (status changes go through App\Workflow). */
    public static function canEdit(array $article): bool
    {
        $id = (int) ($article['id'] ?? 0);
        if (!self::canOpen($id)) {
            return false;
        }
        return !in_array((string) ($article['status'] ?? 'draft'), self::LIVE, true) || Auth::can('publish');
    }

    /** May choose who is credited publicly, in which role and order. */
    public static function canCredit(): bool
    {
        return Auth::can('credits');
    }

    /** May create and change assignments (reporter, contributors, editor, deadline). */
    public static function canAssign(): bool
    {
        return Auth::can('assign');
    }

    /** SQL fragment: the story `a` belongs to this user (for lists; the id is an integer, so it is inlined). */
    public static function memberSql(int $userId): string
    {
        $u = (int) $userId;
        return "(a.author_id = {$u}
            OR EXISTS (SELECT 1 FROM article_authors x WHERE x.article_id = a.id AND x.user_id = {$u})
            OR EXISTS (SELECT 1 FROM article_collaborators y WHERE y.article_id = a.id AND y.user_id = {$u})
            OR EXISTS (SELECT 1 FROM article_assignments z WHERE z.article_id = a.id AND (z.reporter_id = {$u} OR z.editor_id = {$u})))";
    }

    /**
     * Everyone who works on a story (for notifications): primary author, credited people, collaborators, assigned
     * reporter and editor. Active staff accounts only.
     * @return list<int>
     */
    public static function teamIds(int $articleId): array
    {
        $rows = Database::select(
            "SELECT DISTINCT u.id FROM users u
              WHERE u.status = 'active' AND u.role IN ('admin','editor','reporter','author') AND (
                    u.id = (SELECT author_id FROM articles WHERE id = :a)
                 OR u.id IN (SELECT user_id FROM article_authors WHERE article_id = :a2)
                 OR u.id IN (SELECT user_id FROM article_collaborators WHERE article_id = :a3)
                 OR u.id IN (SELECT reporter_id FROM article_assignments WHERE article_id = :a4 AND reporter_id IS NOT NULL)
                 OR u.id IN (SELECT editor_id FROM article_assignments WHERE article_id = :a5 AND editor_id IS NOT NULL))",
            [':a' => $articleId, ':a2' => $articleId, ':a3' => $articleId, ':a4' => $articleId, ':a5' => $articleId]
        );
        return array_map(static fn (array $r): int => (int) $r['id'], $rows);
    }
}
