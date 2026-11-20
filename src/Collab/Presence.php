<?php

declare(strict_types=1);

namespace App\Collab;

use App\Auth;
use App\Database;

/**
 * Who has a story open (table article_presence): one row per browser tab, refreshed by the editor's heartbeat
 * (every 20 s while the tab is visible, every 60 s when hidden). A tab that stops reporting disappears after
 * TTL seconds. States: editing (unsaved changes in that tab), reviewing (an editor who is not on the story's team),
 * viewing.
 */
final class Presence
{
    public const TTL = 75;

    public const STATES = ['editing' => 'Editing', 'reviewing' => 'Reviewing', 'viewing' => 'Viewing'];

    public static function beat(int $articleId, int $userId, string $tab, bool $dirty, string $activity, int $baseVersion): void
    {
        $tab = preg_match('/^[a-z0-9]{8,16}$/', $tab) ? $tab : substr(sha1($tab . $userId), 0, 16);
        $state = $dirty ? 'editing' : ((Auth::can('verify') && !Access::isMember($articleId, $userId)) ? 'reviewing' : 'viewing');
        Database::execute(
            'INSERT INTO article_presence (article_id, user_id, tab, state, activity, base_version, last_seen) VALUES (:a, :u, :t, :s, :ac, :b, NOW())
             ON DUPLICATE KEY UPDATE state = VALUES(state), activity = VALUES(activity), base_version = VALUES(base_version), last_seen = NOW()',
            [':a' => $articleId, ':u' => $userId, ':t' => $tab, ':s' => $state, ':ac' => mb_substr($activity, 0, 80) ?: null, ':b' => $baseVersion]
        );
        if (random_int(1, 40) === 1) {
            Database::execute('DELETE FROM article_presence WHERE last_seen < NOW() - INTERVAL 1 HOUR');
        }
    }

    public static function leave(int $articleId, int $userId, string $tab): void
    {
        Database::execute('DELETE FROM article_presence WHERE article_id = :a AND user_id = :u AND tab = :t', [':a' => $articleId, ':u' => $userId, ':t' => $tab]);
    }

    /**
     * People with the story open now, one entry per person (the most active tab wins).
     * @return list<array{user_id:int,name:string,avatar:string,state:string,label:string,activity:string,last_seen:string,ago:int,version:int}>
     */
    public static function here(int $articleId): array
    {
        $rows = Database::select(
            'SELECT p.user_id, p.state, p.activity, p.base_version, p.last_seen, TIMESTAMPDIFF(SECOND, p.last_seen, NOW()) AS ago, u.name, u.avatar
               FROM article_presence p JOIN users u ON u.id = p.user_id
              WHERE p.article_id = :a AND p.last_seen >= NOW() - INTERVAL ' . self::TTL . ' SECOND
              ORDER BY FIELD(p.state, \'editing\', \'reviewing\', \'viewing\'), p.last_seen DESC',
            [':a' => $articleId]
        );
        $out = [];
        foreach ($rows as $r) {
            $uid = (int) $r['user_id'];
            if (isset($out[$uid])) {
                continue;
            }
            $out[$uid] = [
                'user_id' => $uid, 'name' => (string) $r['name'], 'avatar' => (string) ($r['avatar'] ?? ''),
                'state' => (string) $r['state'], 'label' => self::STATES[(string) $r['state']] ?? 'Viewing',
                'activity' => (string) ($r['activity'] ?? ''), 'last_seen' => (string) $r['last_seen'], 'ago' => max(0, (int) $r['ago']),
                'version' => (int) $r['base_version'],
            ];
        }
        return array_values($out);
    }
}
