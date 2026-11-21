<?php

declare(strict_types=1);

namespace App\Collab;

use App\Auth;
use App\Database;
use App\Settings;
use App\WebPush;

/**
 * Staff notifications for newsroom work (table article_notifications).
 *
 * One row per person and event; the UNIQUE (user_id, dedupe_key) makes repeated triggers (a double click, a retried
 * request, two saves a minute apart) a no-op. "A collaborator updated the story" uses a 30-minute bucket in its key,
 * so autosaves and frequent saves never flood anyone. The person who caused the event is never notified.
 *
 * Channels per person and event (Notifications → Preferences): in the CMS (bell), email (PHP mail(), sent after the
 * response), browser push (staff browsers that opted in; reuses the site's VAPID key and service worker).
 */
final class Notify
{
    /** @var list<int> notification ids to email / push after the response */
    private static array $queue = [];
    private static bool $hooked = false;

    /** Test hooks: replace mail() / the HTTP push request. */
    public static $mailer = null;
    public static $pusher = null;

    /**
     * @param list<int> $userIds
     * @return int notifications created
     */
    public static function send(array $userIds, string $event, ?int $articleId, string $title, string $body, string $url, string $dedupe, ?int $actorId = null): int
    {
        // null = the signed-in person; 0 = the system (deadline reminders): nobody is excluded, no actor stored
        $actorId = $actorId === null ? (Auth::id() ?: null) : ($actorId > 0 ? $actorId : null);
        $made = 0;
        foreach (array_values(array_unique(array_map('intval', $userIds))) as $uid) {
            if ($uid <= 0 || $uid === (int) $actorId) {
                continue;
            }
            $active = Database::scalar("SELECT COUNT(*) FROM users WHERE id = :u AND status = 'active' AND role IN ('admin','editor','reporter','author')", [':u' => $uid]);
            if ((int) $active === 0) {
                continue;
            }
            $pref = self::pref($uid, $event);
            try {
                $n = Database::execute(
                    'INSERT IGNORE INTO article_notifications (user_id, article_id, actor_id, type, title, body, url, dedupe_key, read_at, created_at)
                     VALUES (:u, :a, :ac, :t, :ti, :b, :url, :k, :r, NOW())',
                    [':u' => $uid, ':a' => $articleId, ':ac' => $actorId, ':t' => $event, ':ti' => mb_substr($title, 0, 200), ':b' => $body !== '' ? mb_substr($body, 0, 500) : null,
                     ':url' => mb_substr($url, 0, 300), ':k' => mb_substr($dedupe, 0, 120), ':r' => $pref['inapp'] ? null : date('Y-m-d H:i:s')]
                );
            } catch (\Throwable $e) {
                error_log('[collab] notify: ' . $e->getMessage());
                continue;
            }
            if ($n > 0) {
                $made++;
                if (($pref['email'] && Config::emailOn()) || $pref['push']) {
                    self::$queue[] = Database::lastInsertId();
                }
            }
        }
        if (self::$queue !== [] && !self::$hooked) {
            self::$hooked = true;
            register_shutdown_function([self::class, 'flush']);
        }
        return $made;
    }

    /** Deliver queued email and push (runs after the response has been sent; also callable directly in tests). */
    public static function flush(): void
    {
        $ids = self::$queue;
        self::$queue = [];
        self::$hooked = false;
        if ($ids === []) {
            return;
        }
        if (PHP_SAPI !== 'cli') {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }
        }
        foreach ($ids as $id) {
            try {
                self::deliver((int) $id);
            } catch (\Throwable $e) {
                error_log('[collab] deliver #' . $id . ': ' . $e->getMessage());
            }
        }
    }

    private static function deliver(int $id): void
    {
        $n = Database::selectOne(
            'SELECT n.*, u.email, u.name FROM article_notifications n JOIN users u ON u.id = n.user_id WHERE n.id = :i',
            [':i' => $id]
        );
        if ($n === null) {
            return;
        }
        $pref = self::pref((int) $n['user_id'], (string) $n['type']);
        $link = self::absolute((string) $n['url']);
        if ($pref['email'] && Config::emailOn() && $n['emailed_at'] === null && filter_var((string) $n['email'], FILTER_VALIDATE_EMAIL)) {
            $text = "Hello " . $n['name'] . ",\n\n" . $n['title'] . "\n" . ($n['body'] ? "\n" . $n['body'] . "\n" : '') . "\nOpen: " . $link
                . "\n\n-- \n" . site_name() . " newsroom. Choose which emails you get in the CMS: Notifications → Preferences.";
            if (self::mail((string) $n['email'], '[' . site_name() . '] ' . $n['title'], $text)) {
                Database::execute('UPDATE article_notifications SET emailed_at = NOW() WHERE id = :i', [':i' => $id]);
            }
        }
        if ($pref['push'] && $n['pushed_at'] === null) {
            $sent = self::push((int) $n['user_id'], ['title' => (string) $n['title'], 'body' => (string) ($n['body'] ?? ''), 'url' => $link, 'tag' => 'rc-' . $id]);
            if ($sent > 0) {
                Database::execute('UPDATE article_notifications SET pushed_at = NOW() WHERE id = :i', [':i' => $id]);
            }
        }
    }

    private static function absolute(string $url): string
    {
        return preg_match('#^https?://#', $url) ? $url : rtrim(base_url('/'), '/') . '/' . ltrim($url, '/');
    }

    private static function mail(string $to, string $subject, string $text): bool
    {
        $subject = str_replace(["\r", "\n"], ' ', $subject);
        if (is_callable(self::$mailer)) {
            return (bool) (self::$mailer)($to, $subject, $text);
        }
        $host = (string) (parse_url(base_url('/'), PHP_URL_HOST) ?: 'localhost');
        $from = 'no-reply@' . preg_replace('/^www\./', '', $host);
        $reply = (string) (Settings::raw('editorial_email') ?: Settings::raw('contact_email') ?: '');
        $headers = [
            'From: ' . '=?UTF-8?B?' . base64_encode(site_name()) . '?= <' . $from . '>',
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: 8bit',
            'X-Auto-Response-Suppress: All',
        ];
        if (filter_var($reply, FILTER_VALIDATE_EMAIL)) {
            $headers[] = 'Reply-To: ' . $reply;
        }
        return @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $text, implode("\r\n", $headers));
    }

    /** Push to every active browser of a staff member. @return int accepted */
    private static function push(int $userId, array $payload): int
    {
        $subs = Database::select("SELECT id, endpoint, p256dh, auth FROM staff_push_subscriptions WHERE user_id = :u AND status = 'active' LIMIT 10", [':u' => $userId]);
        $ok = 0;
        foreach ($subs as $s) {
            $ep = (string) $s['endpoint'];
            if (!WebPush::endpointAllowed($ep)) {
                continue;
            }
            try {
                $body = WebPush::encrypt((string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), WebPush::unb64u((string) $s['p256dh']), WebPush::unb64u((string) $s['auth']));
                $headers = ['Authorization: ' . WebPush::vapidHeader($ep), 'Content-Encoding: aes128gcm', 'Content-Type: application/octet-stream', 'TTL: 3600', 'Urgency: normal'];
                $code = is_callable(self::$pusher) ? (int) (self::$pusher)($ep, $body, $headers) : self::post($ep, $body, $headers);
            } catch (\Throwable $e) {
                $code = 0;
            }
            if ($code >= 200 && $code < 300) {
                $ok++;
                Database::execute('UPDATE staff_push_subscriptions SET last_ok = NOW() WHERE id = :i', [':i' => (int) $s['id']]);
            } elseif (in_array($code, [404, 410], true)) {
                Database::execute("UPDATE staff_push_subscriptions SET status = 'expired' WHERE id = :i", [':i' => (int) $s['id']]);
            } elseif (in_array($code, [400, 401, 403], true)) {
                Database::execute("UPDATE staff_push_subscriptions SET status = 'invalid' WHERE id = :i", [':i' => (int) $s['id']]);
            }
        }
        return $ok;
    }

    private static function post(string $url, string $body, array $headers): int
    {
        if (!\App\Http::curlUsable(['curl_init', 'curl_setopt_array', 'curl_exec', 'curl_getinfo', 'curl_close'])) {
            return 0;                                            // network error: the notification itself is kept, only the push is not sent
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS]);
        curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return $code;
    }

    public static function subscribePush(int $userId, string $endpoint, string $p256dh, string $auth, string $ua): bool
    {
        if (!WebPush::endpointAllowed($endpoint) || !preg_match('/^[A-Za-z0-9_-]{40,200}$/', $p256dh) || !preg_match('/^[A-Za-z0-9_-]{8,100}$/', $auth)) {
            return false;
        }
        Database::execute(
            "INSERT INTO staff_push_subscriptions (user_id, endpoint_hash, endpoint, p256dh, auth, ua, status, created_at) VALUES (:u, :h, :e, :p, :a, :ua, 'active', NOW())
             ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), p256dh = VALUES(p256dh), auth = VALUES(auth), ua = VALUES(ua), status = 'active'",
            [':u' => $userId, ':h' => hash('sha256', $endpoint), ':e' => $endpoint, ':p' => $p256dh, ':a' => $auth, ':ua' => mb_substr($ua, 0, 160)]
        );
        return true;
    }

    public static function unsubscribePush(int $userId, string $endpoint): void
    {
        Database::execute('DELETE FROM staff_push_subscriptions WHERE user_id = :u AND endpoint_hash = :h', [':u' => $userId, ':h' => hash('sha256', $endpoint)]);
    }

    public static function pushDevices(int $userId): int
    {
        return (int) Database::scalar("SELECT COUNT(*) FROM staff_push_subscriptions WHERE user_id = :u AND status = 'active'", [':u' => $userId]);
    }

    /* ------------------------------------------------------------------ preferences */

    /** @return array{inapp:bool,email:bool,push:bool} */
    public static function pref(int $userId, string $event): array
    {
        $r = Database::selectOne('SELECT inapp, email, push FROM collab_notification_prefs WHERE user_id = :u AND event = :e', [':u' => $userId, ':e' => $event]);
        if ($r === null) {
            return ['inapp' => true, 'email' => (bool) (Config::EVENTS[$event][1] ?? false), 'push' => false];
        }
        return ['inapp' => (bool) $r['inapp'], 'email' => (bool) $r['email'], 'push' => (bool) $r['push']];
    }

    /** @return array<string,array{inapp:bool,email:bool,push:bool}> */
    public static function prefs(int $userId): array
    {
        $out = [];
        foreach (array_keys(Config::EVENTS) as $ev) {
            $out[$ev] = self::pref($userId, $ev);
        }
        return $out;
    }

    /** @param array<string,mixed> $in prefs[event][inapp|email|push] = 1 */
    public static function savePrefs(int $userId, array $in): void
    {
        foreach (array_keys(Config::EVENTS) as $ev) {
            $row = (array) ($in[$ev] ?? []);
            Database::execute(
                'INSERT INTO collab_notification_prefs (user_id, event, inapp, email, push) VALUES (:u, :e, :i, :m, :p)
                 ON DUPLICATE KEY UPDATE inapp = VALUES(inapp), email = VALUES(email), push = VALUES(push)',
                [':u' => $userId, ':e' => $ev, ':i' => !empty($row['inapp']) ? 1 : 0, ':m' => !empty($row['email']) ? 1 : 0, ':p' => !empty($row['push']) ? 1 : 0]
            );
        }
    }

    /* ------------------------------------------------------------------ reading */

    public static function unread(int $userId): int
    {
        try {
            return (int) Database::scalar('SELECT COUNT(*) FROM article_notifications WHERE user_id = :u AND read_at IS NULL', [':u' => $userId]);
        } catch (\Throwable) {
            return 0;
        }
    }

    /** @return list<array<string,mixed>> */
    public static function list(int $userId, int $limit = 30, int $offset = 0, bool $unreadOnly = false): array
    {
        return Database::select(
            'SELECT n.id, n.type, n.title, n.body, n.url, n.read_at, n.created_at, n.article_id, a.name AS actor_name
               FROM article_notifications n LEFT JOIN users a ON a.id = n.actor_id
              WHERE n.user_id = :u' . ($unreadOnly ? ' AND n.read_at IS NULL' : '') . '
              ORDER BY n.created_at DESC, n.id DESC LIMIT ' . max(1, min(100, $limit)) . ' OFFSET ' . max(0, $offset),
            [':u' => $userId]
        );
    }

    public static function count(int $userId): int
    {
        return (int) Database::scalar('SELECT COUNT(*) FROM article_notifications WHERE user_id = :u', [':u' => $userId]);
    }

    /** @param list<int>|null $ids null = all */
    public static function markRead(int $userId, ?array $ids = null): void
    {
        if ($ids === null) {
            Database::execute('UPDATE article_notifications SET read_at = NOW() WHERE user_id = :u AND read_at IS NULL', [':u' => $userId]);
            return;
        }
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if ($ids !== []) {
            Database::execute('UPDATE article_notifications SET read_at = NOW() WHERE user_id = :u AND read_at IS NULL AND id IN (' . implode(',', $ids) . ')', [':u' => $userId]);
        }
    }

    /** Story URL in the CMS (relative to the admin folder). */
    public static function editUrl(int $articleId, string $hash = ''): string
    {
        return 'admin/article-edit.php?id=' . $articleId . ($hash !== '' ? '#' . $hash : '');
    }
}
