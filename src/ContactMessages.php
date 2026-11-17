<?php

declare(strict_types=1);

namespace App;

/** Messages submitted through the public Contact form. */
final class ContactMessages
{
    public static function create(array $d): int
    {
        Database::execute(
            'INSERT INTO contact_messages (name, email, subject, body, ip)
             VALUES (:n, :e, :s, :b, :ip)',
            [':n' => $d['name'], ':e' => $d['email'], ':s' => $d['subject'] ?? '', ':b' => $d['body'], ':ip' => $d['ip'] ?? '']
        );
        return Database::lastInsertId();
    }

    public static function all(int $limit = 200): array
    {
        return Database::select(
            'SELECT id, name, email, subject, body, is_read, created_at
               FROM contact_messages ORDER BY id DESC LIMIT ' . max(1, $limit)
        );
    }

    public static function unreadCount(): int
    {
        return (int) Database::scalar('SELECT COUNT(*) FROM contact_messages WHERE is_read = 0');
    }

    public static function markRead(int $id): void
    {
        Database::execute('UPDATE contact_messages SET is_read = 1 WHERE id = :id', [':id' => $id]);
    }

    public static function markUnread(int $id): void
    {
        Database::execute('UPDATE contact_messages SET is_read = 0 WHERE id = :id', [':id' => $id]);
    }

    public static function markAllRead(): void
    {
        Database::execute('UPDATE contact_messages SET is_read = 1 WHERE is_read = 0');
    }

    public static function deleteRead(): void
    {
        Database::execute('DELETE FROM contact_messages WHERE is_read = 1');
    }

    public static function delete(int $id): void
    {
        Database::execute('DELETE FROM contact_messages WHERE id = :id', [':id' => $id]);
    }
}
