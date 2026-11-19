<?php

declare(strict_types=1);

namespace App;

/** Public addresses that were removed on purpose. They answer 410 Gone instead of 404. */
final class Gone
{
    public static function add(string $path, string $reason = ''): void
    {
        $path = '/' . ltrim(mb_substr($path, 0, 480), '/');
        Database::execute(
            'INSERT INTO gone_urls (path, path_hash, reason, created_at) VALUES (:p, :h, :r, NOW())
             ON DUPLICATE KEY UPDATE reason = VALUES(reason)',
            [':p' => $path, ':h' => sha1($path), ':r' => mb_substr($reason, 0, 120)]
        );
    }

    public static function has(string $path): bool
    {
        $path = '/' . ltrim($path, '/');
        return (bool) Database::scalar('SELECT 1 FROM gone_urls WHERE path_hash = :h', [':h' => sha1($path)]);
    }

    /** Content published again at the same address: it is no longer gone. */
    public static function remove(string $path): void
    {
        Database::execute('DELETE FROM gone_urls WHERE path_hash = :h', [':h' => sha1('/' . ltrim($path, '/'))]);
    }
}
