<?php

declare(strict_types=1);

namespace App\Push;

use App\Database;
use App\WebPush;

/**
 * The delivery queue. Runs from cron (tools/cron.php, every minute), right after "Send now" in the admin, and —
 * when cron is missing — after page responses (App\Workflow::tick). Server-side only; nothing depends on a browser
 * staying open.
 *
 * Reliability:
 *   - one sender at a time (file lock), so the rate limit holds and nothing is sent twice in parallel;
 *   - a notification is claimed with locked_until; a crashed run is picked up again when the lock expires;
 *   - deliveries are rows with UNIQUE (notification, subscription): each subscription gets a message once;
 *   - temporary failures (429, 5xx, timeouts) are retried up to MAX_ATTEMPTS times with growing waits (Retry-After
 *     respected); 404 / 410 mark the subscription expired; 400 / 403 mark it invalid (it can never work again);
 *   - deliveries per run are capped by push_rate_per_minute; push_concurrency requests run in parallel.
 */
final class Sender
{
    public const MAX_ATTEMPTS = 4;
    private const BACKOFF = [60, 300, 900];             // seconds before attempts 2, 3, 4
    /** Tests: replaces the HTTP call. fn(string $endpoint, string $body, array $headers): array{0:int,1:string,2:?int} */
    public static $transport = null;

    private static bool $kicked = false;

    /** Scheduled notifications whose time has come become queued. */
    public static function releaseScheduled(): int
    {
        return Database::execute("UPDATE push_notifications SET status = 'queued', updated_at = NOW() WHERE status = 'scheduled' AND scheduled_at <= NOW()");
    }

    /**
     * Process the queue for at most $budget seconds.
     * @param int|null $only process only this notification (test sends, "Send now")
     * @return array{notifications:int,sent:int,failed:int,expired:int,retry:int,skipped:bool}
     */
    public static function run(float $budget = 40.0, ?int $only = null): array
    {
        $out = ['notifications' => 0, 'sent' => 0, 'failed' => 0, 'expired' => 0, 'retry' => 0, 'skipped' => false];
        Schema::ready();
        $lockFile = APP_ROOT . '/storage/cache/push-sender.lock';
        $lock = @fopen($lockFile, 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            $out['skipped'] = true;                                       // another run is busy
            return $out;
        }
        $deadline = microtime(true) + max(1.0, $budget);
        @set_time_limit((int) ceil($budget) + 30);
        try {
            self::releaseScheduled();
            $quota = Config::int('push_rate_per_minute', 60, 60000) * max(1, (int) ceil($budget / 60));
            $where = $only !== null ? 'id = ' . (int) $only . " AND status IN ('queued', 'sending')" : "status IN ('queued', 'sending')";
            $list = Database::select("SELECT id FROM push_notifications WHERE $where AND (locked_until IS NULL OR locked_until < NOW()) ORDER BY id LIMIT 20");
            foreach ($list as $row) {
                if (microtime(true) >= $deadline || $quota <= 0) {
                    break;
                }
                $id = (int) $row['id'];
                if (Database::execute('UPDATE push_notifications SET locked_until = NOW() + INTERVAL 3 MINUTE WHERE id = :i AND (locked_until IS NULL OR locked_until < NOW())', [':i' => $id]) !== 1) {
                    continue;                                             // claimed by someone else
                }
                $out['notifications']++;
                try {
                    $r = self::process($id, $deadline, $quota);
                    foreach (['sent', 'failed', 'expired', 'retry'] as $k) {
                        $out[$k] += $r[$k];
                    }
                    $quota -= $r['sent'] + $r['failed'] + $r['expired'] + $r['retry'];
                } catch (\Throwable $e) {
                    error_log('[push] notification ' . $id . ': ' . $e->getMessage());
                    Database::execute('UPDATE push_notifications SET last_error = :e WHERE id = :i', [':e' => mb_substr($e->getMessage(), 0, 250), ':i' => $id]);
                } finally {
                    Database::execute('UPDATE push_notifications SET locked_until = NULL WHERE id = :i', [':i' => $id]);
                }
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        return $out;
    }

    /** One notification: create its delivery rows once, send what is due, finish when nothing is left. */
    private static function process(int $id, float $deadline, int $quota): array
    {
        $r = ['sent' => 0, 'failed' => 0, 'expired' => 0, 'retry' => 0];
        $n = Notifications::find($id);
        if ($n === null || !in_array($n['status'], ['queued', 'sending'], true)) {
            return $r;
        }
        if ($n['status'] === 'queued') {
            [$w, $p] = Notifications::audienceSql($n['audience']);
            Database::execute("INSERT IGNORE INTO push_deliveries (notification_id, subscription_id, status, created_at)
                SELECT :n, s.id, 'pending', NOW() FROM push_subscriptions s WHERE $w", [':n' => $id] + $p);
            Database::execute("UPDATE push_notifications SET status = 'sending', started_at = COALESCE(started_at, NOW()), total = (SELECT COUNT(*) FROM push_deliveries WHERE notification_id = :n2) WHERE id = :n",
                [':n' => $id, ':n2' => $id]);
        }
        $spec = Payload::withDefaults(Notifications::spec($n));
        $conc = Config::int('push_concurrency', 1, 50);
        while (microtime(true) < $deadline && $quota > 0) {
            $batch = Database::select(
                "SELECT d.id, d.subscription_id, d.attempts, s.endpoint, s.p256dh, s.auth, s.status sub_status
                   FROM push_deliveries d JOIN push_subscriptions s ON s.id = d.subscription_id
                  WHERE d.notification_id = :n AND d.status = 'pending' AND (d.next_attempt_at IS NULL OR d.next_attempt_at <= NOW())
                  ORDER BY d.id LIMIT " . min($conc, $quota),
                [':n' => $id]
            );
            if ($batch === []) {
                break;
            }
            foreach (self::sendBatch($batch, $spec, $id, $n['options']) as $k => $v) {
                $r[$k] += $v;
            }
            $quota -= count($batch);
        }
        self::finish($id);
        return $r;
    }

    /** Close the notification when no delivery is waiting any more. */
    private static function finish(int $id): void
    {
        $c = Notifications::recount($id);
        if ($c['pending'] > 0) {
            Database::execute('UPDATE push_notifications SET updated_at = NOW() WHERE id = :i', [':i' => $id]);
            return;
        }
        $status = $c['failed'] === 0 ? 'sent' : ($c['delivered'] > 0 ? 'partial' : 'failed');
        if ($c['delivered'] === 0 && $c['failed'] === 0) {
            $status = 'failed';                     // nobody matched at send time, or every subscription had expired: nothing was sent
        }
        $err = $c['total'] === 0 ? 'Not sent: no active subscriber matched the audience at send time.' : null;
        Database::execute("UPDATE push_notifications SET status = :s, sent_at = IF(:t > 0, COALESCE(sent_at, NOW()), sent_at), last_error = COALESCE(:e, last_error), updated_at = NOW() WHERE id = :i AND status = 'sending'",
            [':s' => $status, ':t' => $c['delivered'] + $c['failed'] + $c['expired'], ':e' => $err, ':i' => $id]);
    }

    /** Send to a batch of subscriptions in parallel and record each push service's answer. */
    private static function sendBatch(array $batch, array $spec, int $nid, array $opt): array
    {
        $r = ['sent' => 0, 'failed' => 0, 'expired' => 0, 'retry' => 0];
        $results = [];
        $jobs = [];
        foreach ($batch as $row) {
            $did = (int) $row['id'];
            if ($row['sub_status'] !== 'active') {
                Database::execute("UPDATE push_deliveries SET status = 'skipped', error = 'subscription no longer active' WHERE id = :i", [':i' => $did]);
                continue;
            }
            $endpoint = (string) $row['endpoint'];
            if (!WebPush::endpointAllowed($endpoint)) {
                $results[$did] = [0, 'push service not allowed', null, 'invalid'];
                continue;
            }
            try {
                $body = WebPush::encrypt(Payload::json($spec, $nid, $did), WebPush::unb64u((string) $row['p256dh']), WebPush::unb64u((string) $row['auth']));
            } catch (\Throwable $e) {
                $results[$did] = [0, 'encryption failed: ' . mb_substr($e->getMessage(), 0, 120), null, 'invalid'];
                continue;
            }
            $headers = [
                'Authorization: ' . WebPush::vapidHeader($endpoint),
                'Content-Encoding: aes128gcm',
                'Content-Type: application/octet-stream',
                'TTL: ' . (int) ($opt['ttl'] ?? 86400),
                'Urgency: ' . (isset(Config::URGENCY[$opt['urgency'] ?? '']) ? $opt['urgency'] : 'normal'),
            ];
            if (($opt['tag'] ?? '') !== '' && preg_match('/^[A-Za-z0-9_-]{1,32}$/', (string) $opt['tag'])) {
                $headers[] = 'Topic: ' . $opt['tag'];                     // the push service replaces an undelivered older message
            }
            $jobs[$did] = [$endpoint, $body, $headers, (int) $row['attempts'], (int) $row['subscription_id']];
        }
        foreach (self::transport($jobs) as $did => $res) {
            $results[$did] = $res;
        }
        foreach ($results as $did => [$code, $err, $retryAfter]) {
            $sub = isset($jobs[$did]) ? $jobs[$did][4] : (int) (Database::scalar('SELECT subscription_id FROM push_deliveries WHERE id = :i', [':i' => $did]) ?: 0);
            $attempts = (isset($jobs[$did]) ? $jobs[$did][3] : 0) + 1;
            $forced = $results[$did][3] ?? null;
            if ($forced === null && $code >= 200 && $code < 300) {
                Database::execute("UPDATE push_deliveries SET status = 'sent', http_code = :c, attempts = :a, sent_at = NOW(), error = NULL WHERE id = :i", [':c' => $code, ':a' => $attempts, ':i' => $did]);
                Database::execute("UPDATE push_subscriptions SET last_ok = NOW(), last_sent_at = NOW(), last_status = 'sent', last_code = :c, fails = 0 WHERE id = :s", [':c' => $code, ':s' => $sub]);
                $r['sent']++;
            } elseif ($forced === null && in_array($code, [404, 410], true)) {
                Database::execute("UPDATE push_deliveries SET status = 'expired', http_code = :c, attempts = :a, error = :e WHERE id = :i", [':c' => $code, ':a' => $attempts, ':e' => mb_substr($err ?: 'subscription expired', 0, 200), ':i' => $did]);
                Database::execute("UPDATE push_subscriptions SET status = 'expired', last_status = 'expired', last_code = :c, last_sent_at = NOW(), unsubscribed_at = COALESCE(unsubscribed_at, NOW()) WHERE id = :s", [':c' => $code, ':s' => $sub]);
                $r['expired']++;
            } elseif ($forced === 'invalid' || in_array($code, [400, 401, 403], true)) {
                // the subscription can never work (bad keys, created with another server key): stop sending to it
                Database::execute("UPDATE push_deliveries SET status = 'failed', http_code = :c, attempts = :a, error = :e WHERE id = :i", [':c' => $code ?: null, ':a' => $attempts, ':e' => mb_substr($err ?: 'rejected by the push service', 0, 200), ':i' => $did]);
                Database::execute("UPDATE push_subscriptions SET status = 'invalid', last_status = 'invalid', last_code = :c, last_sent_at = NOW() WHERE id = :s", [':c' => $code ?: null, ':s' => $sub]);
                $r['failed']++;
            } elseif ($code === 413) {
                Database::execute("UPDATE push_deliveries SET status = 'failed', http_code = 413, attempts = :a, error = 'message too large' WHERE id = :i", [':a' => $attempts, ':i' => $did]);
                $r['failed']++;
            } elseif ($attempts < self::MAX_ATTEMPTS) {                    // 429, 5xx, timeouts: try again later
                $wait = max(self::BACKOFF[$attempts - 1] ?? 900, min(3600, (int) $retryAfter));
                Database::execute("UPDATE push_deliveries SET status = 'pending', http_code = :c, attempts = :a, error = :e, next_attempt_at = NOW() + INTERVAL $wait SECOND WHERE id = :i",
                    [':c' => $code ?: null, ':a' => $attempts, ':e' => mb_substr($err ?: ('HTTP ' . $code), 0, 200), ':i' => $did]);
                Database::execute("UPDATE push_subscriptions SET last_status = 'retry', last_code = :c, fails = LEAST(fails + 1, 250) WHERE id = :s", [':c' => $code ?: null, ':s' => $sub]);
                $r['retry']++;
            } else {
                Database::execute("UPDATE push_deliveries SET status = 'failed', http_code = :c, attempts = :a, error = :e WHERE id = :i", [':c' => $code ?: null, ':a' => $attempts, ':e' => mb_substr($err ?: ('HTTP ' . $code), 0, 200), ':i' => $did]);
                Database::execute("UPDATE push_subscriptions SET last_status = 'failed', last_code = :c, last_sent_at = NOW(), fails = LEAST(fails + 1, 250),
                        status = IF(fails >= 10, 'invalid', status) WHERE id = :s", [':c' => $code ?: null, ':s' => $sub]);
                $r['failed']++;
            }
        }
        return $r;
    }

    /**
     * HTTP POST to the push services, in parallel.
     * @param array<int,array{0:string,1:string,2:list<string>}> $jobs delivery id => [endpoint, body, headers]
     * @return array<int,array{0:int,1:string,2:?int}> delivery id => [HTTP code (0 = network error), error text, Retry-After seconds]
     */
    private static function transport(array $jobs): array
    {
        $out = [];
        if ($jobs === []) {
            return $out;
        }
        if (is_callable(self::$transport)) {
            foreach ($jobs as $did => [$ep, $body, $headers]) {
                $out[$did] = (self::$transport)($ep, $body, $headers) + [0, '', null];
            }
            return $out;
        }
        if (!\App\Http::curlUsable(['curl_multi_init', 'curl_multi_add_handle', 'curl_multi_exec', 'curl_multi_select', 'curl_multi_getcontent',
            'curl_multi_remove_handle', 'curl_multi_close', 'curl_init', 'curl_setopt_array', 'curl_getinfo', 'curl_error', 'curl_close'])) {
            foreach (array_keys($jobs) as $did) {                // a network error per delivery: retried later like any other
                $out[$did] = [0, 'PHP cURL is not available on this server (missing or disabled)', null];
            }
            return $out;
        }
        $mh = curl_multi_init();
        $handles = [];
        $retry = [];
        foreach ($jobs as $did => [$ep, $body, $headers]) {
            $ch = curl_init($ep);
            curl_setopt_array($ch, [
                CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_HTTPHEADER => $headers,
                CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$retry, $did): int {
                    if (stripos($line, 'Retry-After:') === 0) {
                        $v = trim(substr($line, 12));
                        $retry[$did] = ctype_digit($v) ? (int) $v : max(0, (int) strtotime($v) - time());
                    }
                    return strlen($line);
                },
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[$did] = $ch;
        }
        do {
            $status = curl_multi_exec($mh, $active);
            if ($active) {
                curl_multi_select($mh, 1.0);
            }
        } while ($active && $status === CURLM_OK);
        foreach ($handles as $did => $ch) {
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = $code >= 200 && $code < 300 ? '' : (mb_substr(trim((string) curl_multi_getcontent($ch)), 0, 200) ?: curl_error($ch));
            $out[$did] = [$code, $err, $retry[$did] ?? null];
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
        return $out;
    }

    /** Send what is queued after the current response (admin "Send now", article publish), without making anyone wait. */
    public static function kick(float $budget = 25.0): void
    {
        if (self::$kicked || PHP_SAPI === 'cli') {
            return;
        }
        self::$kicked = true;
        register_shutdown_function(static function () use ($budget): void {
            try {
                if (session_status() === PHP_SESSION_ACTIVE) {
                    session_write_close();
                }
                if (function_exists('fastcgi_finish_request')) {
                    fastcgi_finish_request();
                }
                self::run($budget);
            } catch (\Throwable $e) {
                error_log('[push] background send: ' . $e->getMessage());
            }
        });
    }

    /** Whether anything is waiting (cheap; used by the page-request fallback when cron does not run). */
    public static function due(): bool
    {
        return (int) Database::scalar("SELECT COUNT(*) FROM push_notifications WHERE status IN ('queued', 'sending') OR (status = 'scheduled' AND scheduled_at <= NOW())") > 0;
    }
}
