<?php

declare(strict_types=1);

namespace App;

/**
 * Messages submitted through the public Contact form, and the replies sent to them from the admin
 * (contact_message_replies: one row per reply attempt with the real result of the mail transport).
 */
final class ContactMessages
{
    public const VERSION = 'messages_v2';
    public const FILTERS = ['all' => 'All', 'unread' => 'Unread', 'read' => 'Read'];

    /** Schema (App\Upgrade, flag messages_v2). Idempotent; existing messages are never changed. */
    public static function ensure(): void
    {
        Database::execute("CREATE TABLE IF NOT EXISTS contact_message_replies (
            id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            message_id  BIGINT UNSIGNED NOT NULL,
            user_id     BIGINT UNSIGNED NULL,
            to_email    VARCHAR(160) NOT NULL,
            subject     VARCHAR(200) NOT NULL,
            body        TEXT         NOT NULL,
            status      VARCHAR(10)  NOT NULL,
            transport   VARCHAR(10)  NOT NULL,
            error       VARCHAR(500) NULL,
            message_ref VARCHAR(120) NULL,
            created_at  DATETIME     NOT NULL,
            KEY idx_cmr_msg (message_id, created_at),
            CONSTRAINT fk_cmr_msg FOREIGN KEY (message_id) REFERENCES contact_messages (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $idx = array_column(Database::select('SHOW INDEX FROM contact_messages'), 'Key_name');
        if (!in_array('idx_cm_read', $idx, true)) {
            Database::execute('ALTER TABLE contact_messages ADD INDEX idx_cm_read (is_read, id)');
        }
    }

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

    /** @return array{0:string,1:array<string,string>} WHERE clause for a filter and a search */
    private static function where(string $filter, string $q): array
    {
        $w = ['1 = 1'];
        $p = [];
        if ($filter === 'unread') {
            $w[] = 'm.is_read = 0';
        } elseif ($filter === 'read') {
            $w[] = 'm.is_read = 1';
        }
        $q = trim(mb_substr($q, 0, 100));
        if ($q !== '') {
            $like = '%' . addcslashes($q, '\\%_') . '%';
            $w[] = '(m.name LIKE :q1 OR m.email LIKE :q2 OR m.subject LIKE :q3 OR m.body LIKE :q4)';
            $p = [':q1' => $like, ':q2' => $like, ':q3' => $like, ':q4' => $like];
        }
        return [implode(' AND ', $w), $p];
    }

    public static function count(string $filter = 'all', string $q = ''): int
    {
        [$w, $p] = self::where($filter, $q);
        return (int) Database::scalar("SELECT COUNT(*) FROM contact_messages m WHERE $w", $p);
    }

    /** @return array{all:int,unread:int,read:int} for the tabs (with the search applied) */
    public static function counts(string $q = ''): array
    {
        [$w, $p] = self::where('all', $q);
        $r = Database::selectOne("SELECT COUNT(*) n, COALESCE(SUM(m.is_read = 0), 0) u FROM contact_messages m WHERE $w", $p) ?? ['n' => 0, 'u' => 0];
        return ['all' => (int) $r['n'], 'unread' => (int) $r['u'], 'read' => (int) $r['n'] - (int) $r['u']];
    }

    /** @return list<array<string,mixed>> newest first, with the number of replies sent */
    public static function search(string $filter, string $q, int $limit, int $offset): array
    {
        [$w, $p] = self::where($filter, $q);
        return Database::select(
            "SELECT m.id, m.name, m.email, m.subject, m.body, m.is_read, m.created_at,
                    (SELECT COUNT(*) FROM contact_message_replies r WHERE r.message_id = m.id AND r.status = 'sent') AS replies
               FROM contact_messages m WHERE $w ORDER BY m.id DESC LIMIT " . max(1, min(200, $limit)) . ' OFFSET ' . max(0, $offset),
            $p
        );
    }

    public static function find(int $id): ?array
    {
        return $id > 0 ? Database::selectOne('SELECT id, name, email, subject, body, is_read, ip, created_at FROM contact_messages WHERE id = :id', [':id' => $id]) : null;
    }

    /** @return list<array<string,mixed>> replies to a message, oldest first */
    public static function replies(int $id): array
    {
        return Database::select(
            'SELECT r.id, r.subject, r.body, r.status, r.transport, r.error, r.created_at, u.name AS user_name
               FROM contact_message_replies r LEFT JOIN users u ON u.id = r.user_id WHERE r.message_id = :id ORDER BY r.id ASC',
            [':id' => $id]
        );
    }

    /**
     * Send a reply by email and record the attempt with its real result.
     * @return array{ok:bool,error:?string,transport:string}
     */
    public static function reply(int $id, string $subject, string $body, ?int $userId): array
    {
        $m = self::find($id);
        if ($m === null) {
            return ['ok' => false, 'error' => 'This message no longer exists.', 'transport' => ''];
        }
        $subject = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', mb_substr($subject, 0, 200)));
        $body = trim(str_replace("\r\n", "\n", mb_substr($body, 0, 20000)));
        if ($subject === '' || $body === '') {
            return ['ok' => false, 'error' => 'Write a subject and a message.', 'transport' => ''];
        }
        if (!filter_var((string) $m['email'], FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'error' => 'The sender left an address that is not a valid email address (' . $m['email'] . '); a reply cannot be sent.', 'transport' => ''];
        }
        $quote = "\n\n-- \nOn " . date('j M Y, H:i', (int) strtotime((string) $m['created_at'])) . ', ' . $m['name'] . " wrote:\n> "
            . str_replace("\n", "\n> ", trim(str_replace("\r\n", "\n", mb_substr((string) $m['body'], 0, 4000))));
        $replyTo = (string) (Settings::raw('contact_general_email') ?: Settings::raw('contact_email') ?: Settings::raw('editorial_email') ?: '');
        $r = Mailer::send((string) $m['email'], $subject, $body . $quote, ['reply_to' => $replyTo]);
        Database::execute(
            'INSERT INTO contact_message_replies (message_id, user_id, to_email, subject, body, status, transport, error, message_ref, created_at)
             VALUES (:m, :u, :t, :s, :b, :st, :tr, :e, :ref, NOW())',
            [':m' => $id, ':u' => $userId ?: null, ':t' => (string) $m['email'], ':s' => $subject, ':b' => $body, ':st' => $r['ok'] ? 'sent' : 'failed',
             ':tr' => $r['transport'], ':e' => $r['error'] !== null ? mb_substr($r['error'], 0, 500) : null, ':ref' => mb_substr($r['message_id'], 0, 120)]
        );
        if ($r['ok']) {
            self::markRead($id);
        }
        return ['ok' => $r['ok'], 'error' => $r['error'], 'transport' => $r['transport']];
    }

    public static function unreadCount(): int
    {
        return (int) Database::scalar('SELECT COUNT(*) FROM contact_messages WHERE is_read = 0');
    }

    public static function markRead(int $id): bool
    {
        return Database::execute('UPDATE contact_messages SET is_read = 1 WHERE id = :id', [':id' => $id]) > 0 || self::find($id) !== null;
    }

    public static function markUnread(int $id): bool
    {
        return Database::execute('UPDATE contact_messages SET is_read = 0 WHERE id = :id', [':id' => $id]) > 0 || self::find($id) !== null;
    }

    public static function markAllRead(): int
    {
        return Database::execute('UPDATE contact_messages SET is_read = 1 WHERE is_read = 0');
    }

    public static function deleteRead(): int
    {
        return Database::execute('DELETE FROM contact_messages WHERE is_read = 1');
    }

    /** Deletes exactly one message, by its id. @return bool whether it existed */
    public static function delete(int $id): bool
    {
        return $id > 0 && Database::execute('DELETE FROM contact_messages WHERE id = :id LIMIT 1', [':id' => $id]) === 1;
    }
}
