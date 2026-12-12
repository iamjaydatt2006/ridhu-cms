<?php

declare(strict_types=1);

namespace App;

/**
 * Audit trail of what the CMS did (table seo_log): generation runs and failures, validation results, robots.txt and
 * settings changes, backups, updates, manual actions, cron runs, broken URLs. There is no screen for browsing it;
 * rows older than 90 days are removed by cron. Writing never throws.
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

    public static function prune(int $days = 90): int
    {
        return Database::execute('DELETE FROM seo_log WHERE created_at < NOW() - INTERVAL ' . max(1, $days) . ' DAY');
    }
}
