<?php

declare(strict_types=1);

namespace App;

/**
 * SEO activity log (Admin → SEO → Activity log): generation runs and failures, validation
 * results, robots.txt changes, settings changes, manual actions, cron runs, broken URLs.
 * Rows older than 90 days are removed by cron. Writing never throws.
 */
final class SeoLog
{
    public const LEVELS = ['info', 'success', 'warning', 'error'];

    public static function add(string $level, string $event, string $message, array $context = []): void
    {
        try {
            Database::execute(
                'INSERT INTO seo_log (level, event, message, context, user_id, created_at) VALUES (:l, :e, :m, :c, :u, NOW())',
                [':l' => in_array($level, self::LEVELS, true) ? $level : 'info', ':e' => mb_substr($event, 0, 40), ':m' => mb_substr($message, 0, 500),
                 ':c' => $context !== [] ? (string) json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
                 ':u' => PHP_SAPI === 'cli' ? null : (Auth::id() ?: null)]
            );
        } catch (\Throwable) {
            // the log must never break publishing or a sitemap request
        }
        if ($level === 'error') {
            error_log('[seo] ' . $event . ': ' . $message);
        }
    }

    /** @return array{rows:list<array<string,mixed>>,total:int} */
    public static function page(int $limit, int $offset, string $level = '', string $event = ''): array
    {
        $w = 'WHERE 1 = 1';
        $p = [];
        if (in_array($level, self::LEVELS, true)) { $w .= ' AND l.level = :l'; $p[':l'] = $level; }
        if ($event !== '') { $w .= ' AND l.event = :e'; $p[':e'] = $event; }
        return [
            'rows'  => Database::select("SELECT l.*, u.name AS user_name FROM seo_log l LEFT JOIN users u ON u.id = l.user_id $w
                                         ORDER BY l.created_at DESC, l.id DESC LIMIT " . max(1, $limit) . ' OFFSET ' . max(0, $offset), $p),
            'total' => (int) Database::scalar("SELECT COUNT(*) FROM seo_log l $w", $p),
        ];
    }

    /** @return list<string> */
    public static function events(): array
    {
        return array_map('strval', array_column(Database::select('SELECT DISTINCT event FROM seo_log ORDER BY event'), 'event'));
    }

    public static function prune(int $days = 90): int
    {
        return Database::execute('DELETE FROM seo_log WHERE created_at < NOW() - INTERVAL ' . max(1, $days) . ' DAY');
    }
}
