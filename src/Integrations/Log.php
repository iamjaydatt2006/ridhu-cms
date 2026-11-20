<?php

declare(strict_types=1);

namespace App\Integrations;

use App\Database;

/** Activity log of Settings → Integrations & Monetization (who, what, when, state before and after). */
final class Log
{
    public const ACTIONS = ['created' => 'Created', 'updated' => 'Updated', 'enabled' => 'Enabled', 'disabled' => 'Disabled', 'deleted' => 'Deleted', 'restored' => 'Restored'];

    public static function write(?int $userId, string $area, ?int $refId, string $action, string $summary, ?array $before, ?array $after): void
    {
        $enc = static fn (?array $v): ?string => $v === null ? null : (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        Database::execute(
            'INSERT INTO integration_log (user_id, area, ref_id, action, summary, before_json, after_json, ip, created_at)
             VALUES (:u, :a, :r, :ac, :s, :b, :af, :ip, NOW())',
            [':u' => $userId, ':a' => $area, ':r' => $refId, ':ac' => $action, ':s' => mb_substr($summary, 0, 255),
             ':b' => $enc($before), ':af' => $enc($after), ':ip' => substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45) ?: null]
        );
    }

    /** @return array{rows:list<array>,total:int} */
    public static function search(array $f, int $limit, int $offset): array
    {
        $w = ['1 = 1'];
        $p = [];
        if (isset(Config::AREA_LABELS[$f['area'] ?? ''])) {
            $w[] = 'l.area = :a';
            $p[':a'] = $f['area'];
        }
        if (!empty($f['ref'])) {
            $w[] = 'l.ref_id = :r';
            $p[':r'] = (int) $f['ref'];
        }
        $where = implode(' AND ', $w);
        return [
            'rows' => Database::select(
                "SELECT l.*, COALESCE(NULLIF(u.name, ''), u.username) AS user_name FROM integration_log l LEFT JOIN users u ON u.id = l.user_id
                  WHERE {$where} ORDER BY l.id DESC LIMIT " . max(1, $limit) . ' OFFSET ' . max(0, $offset),
                $p
            ),
            'total' => (int) Database::scalar("SELECT COUNT(*) FROM integration_log l WHERE {$where}", $p),
        ];
    }

    public static function find(int $id): ?array
    {
        return Database::selectOne('SELECT * FROM integration_log WHERE id = :i', [':i' => $id]);
    }

    /** Last change per area (for the overview). @return array<string,array> */
    public static function lastPerArea(): array
    {
        $out = [];
        foreach (Database::select(
            "SELECT l.area, l.created_at, COALESCE(NULLIF(u.name, ''), u.username) AS user_name FROM integration_log l
               JOIN (SELECT area, MAX(id) AS id FROM integration_log GROUP BY area) m ON m.id = l.id LEFT JOIN users u ON u.id = l.user_id"
        ) as $r) {
            $out[(string) $r['area']] = $r;
        }
        return $out;
    }

    /** Restore what a log entry recorded ("after" = that version, or "before" for a deletion). Returns '' or an error. */
    public static function restore(int $id, ?int $userId): string
    {
        $e = self::find($id);
        if ($e === null) {
            return 'Log entry not found.';
        }
        $state = json_decode((string) ($e['action'] === 'deleted' ? $e['before_json'] : ($e['after_json'] ?? $e['before_json'])), true);
        if (!is_array($state)) {
            return 'This entry has no saved configuration to restore.';
        }
        return match ((string) $e['area']) {
            'snippet' => Snippets::restore((int) $e['ref_id'], $state, $userId, $id),
            'ad'      => \App\Ads::restore((int) $e['ref_id'], $state, $userId, $id),
            default   => Config::restore((string) $e['area'], $state, $userId, $id),
        };
    }
}
