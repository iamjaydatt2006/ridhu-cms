<?php

declare(strict_types=1);

namespace App;

/**
 * Browser push notifications (Web Push, RFC 8030 / 8291 / 8292) in plain PHP + OpenSSL — no library, no
 * Firebase and no outside account. Readers who tap "सूचनाएँ चालू करें" are stored in `push_subscriptions`;
 * a story marked Breaking (or "Send" in Admin → Push) is encrypted for each of them and handed to the
 * browser vendor's push service, which wakes the reader's browser.
 */
final class WebPush
{
    /** Browser push services we are willing to contact (stops anyone storing an arbitrary URL for us to call). */
    private const HOSTS = '/^(fcm\.googleapis\.com|updates\.push\.services\.mozilla\.com|updates-autopush\.(stage\.)?mozaws\.net|web\.push\.apple\.com|[a-z0-9-]+\.push\.apple\.com|[a-z0-9.-]+\.notify\.windows\.com)$/i';

    /** Tests only: accept any https/http endpoint (a local fake push service). */
    public static bool $anyEndpoint = false;

    // ------------------------------------------------------------------ small helpers

    public static function b64u(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    public static function unb64u(string $s): string
    {
        return (string) base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
    }

    public static function endpointAllowed(string $url): bool
    {
        $p = parse_url($url);
        if (!is_array($p) || empty($p['host'])) {
            return false;
        }
        if (self::$anyEndpoint) {
            return in_array(($p['scheme'] ?? ''), ['http', 'https'], true);
        }
        return ($p['scheme'] ?? '') === 'https' && preg_match(self::HOSTS, (string) $p['host']) === 1;
    }

    // ------------------------------------------------------------------ storage (schema: App\Push\Schema)

    public static function ensureTable(): void
    {
        Push\Schema::ready();
    }

    /** articles.push_sent_at remembers that a story has already been queued (so it is never sent twice). */
    public static function ensureArticleColumn(): void
    {
        Push\Schema::ready();
    }

    /**
     * Store (or refresh) a browser subscription. The endpoint and keys are only ever read by Push\Sender.
     * @param array{lang?:string,expires?:int|null,ua?:string} $meta
     */
    public static function subscribe(string $endpoint, string $p256dh, string $auth, string $ua = '', array $meta = []): bool
    {
        if (!self::endpointAllowed($endpoint) || strlen($endpoint) > 1000) {
            return false;
        }
        // p256dh = 65-byte uncompressed P-256 point, auth = 16 random bytes (both base64url)
        if (strlen(self::unb64u($p256dh)) !== 65 || strlen(self::unb64u($auth)) < 8) {
            return false;
        }
        Push\Schema::ready();
        $c = Push\Subscribers::classify($ua, $endpoint);
        $lang = preg_match('/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})?$/', (string) ($meta['lang'] ?? '')) ? (string) $meta['lang'] : null;
        $exp = isset($meta['expires']) && (int) $meta['expires'] > 0 ? date('Y-m-d H:i:s', (int) ((int) $meta['expires'] / 1000)) : null;
        Database::execute(
            "INSERT INTO push_subscriptions (endpoint_hash, endpoint, p256dh, auth, ua, browser, device, os, service, lang, expires_at, status, last_seen, created_at)
             VALUES (:h, :e, :k, :a, :u, :b, :d, :o, :s, :l, :x, 'active', NOW(), NOW())
             ON DUPLICATE KEY UPDATE endpoint = VALUES(endpoint), p256dh = VALUES(p256dh), auth = VALUES(auth), ua = VALUES(ua), browser = VALUES(browser),
                device = VALUES(device), os = VALUES(os), service = VALUES(service), lang = COALESCE(VALUES(lang), lang), expires_at = VALUES(expires_at),
                status = 'active', unsubscribed_at = NULL, fails = 0, last_seen = NOW()",
            [':h' => hash('sha256', $endpoint), ':e' => $endpoint, ':k' => $p256dh, ':a' => $auth, ':u' => mb_substr($ua, 0, 160),
             ':b' => $c['browser'], ':d' => $c['device'], ':o' => $c['os'], ':s' => $c['service'], ':l' => $lang, ':x' => $exp]
        );
        return true;
    }

    /** The reader turned notifications off: kept (for statistics) as unsubscribed, never sent to again. */
    public static function unsubscribe(string $endpoint): void
    {
        Push\Schema::ready();
        Database::execute("UPDATE push_subscriptions SET status = 'unsubscribed', unsubscribed_at = NOW() WHERE endpoint_hash = :h AND status <> 'unsubscribed'",
            [':h' => hash('sha256', $endpoint)]);
    }

    /** Active subscriptions. */
    public static function count(): int
    {
        Push\Schema::ready();
        return (int) Database::scalar("SELECT COUNT(*) FROM push_subscriptions WHERE status = 'active'");
    }

    // ------------------------------------------------------------------ VAPID keys (identify our server to the push service)

    /** OpenSSL options for creating a P-256 key. Windows dev PHP often has no openssl.cnf, so one is looked for. */
    private static function ecOptions(): array
    {
        static $opts = null;
        if ($opts !== null) {
            return $opts;
        }
        $base = ['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC];
        if (@openssl_pkey_new($base) !== false) {
            return $opts = $base;
        }
        foreach ([(string) getenv('OPENSSL_CONF'), 'C:/xampp/php/extras/ssl/openssl.cnf', 'C:/xampp/apache/conf/openssl.cnf', 'C:/Program Files/Git/usr/ssl/openssl.cnf'] as $c) {
            if ($c !== '' && is_file($c) && @openssl_pkey_new($base + ['config' => $c]) !== false) {
                return $opts = $base + ['config' => $c];
            }
        }
        return $opts = $base;
    }

    private static function newEcKey()
    {
        $k = openssl_pkey_new(self::ecOptions());
        if ($k === false) {
            throw new \RuntimeException('Could not create a push key (OpenSSL).');
        }
        return $k;
    }

    /** @return array{pem:string, public:string} the private key (PEM) and the public key (base64url, 65-byte point) */
    public static function keys(): array
    {
        $cfg = (string) config('push.vapid_private', '');                  // optional: key kept in config/config.php
        if ($cfg !== '' && @openssl_pkey_get_private($cfg) !== false) {
            $d = openssl_pkey_get_details(openssl_pkey_get_private($cfg));
            return ['pem' => $cfg, 'public' => self::b64u("\x04" . str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT)), 'source' => 'config'];
        }
        $pem = (string) (Settings::raw('vapid_private') ?? '');
        if ($pem === '' || @openssl_pkey_get_private($pem) === false) {
            // First use: create a key pair, but keep one that another request (or process) saved in the meantime.
            // Two requests generating at once would otherwise leave subscriptions made with the overwritten key.
            $k = self::newEcKey();
            $exp = isset(self::ecOptions()['config']) ? ['config' => self::ecOptions()['config']] : [];
            openssl_pkey_export($k, $new, null, $exp);
            Database::execute(
                "INSERT INTO settings (setting_key, setting_value) VALUES ('vapid_private', :v)
                 ON DUPLICATE KEY UPDATE setting_value = IF(setting_value IS NULL OR setting_value = '', VALUES(setting_value), setting_value)",
                [':v' => $new]
            );
            Settings::flush();
            $pem = (string) (Database::scalar("SELECT setting_value FROM settings WHERE setting_key = 'vapid_private'") ?? '');
            if (@openssl_pkey_get_private($pem) === false) {
                Settings::set('vapid_private', $new);          // the stored value was unusable: replace it
                $pem = $new;
            }
        }
        $d = openssl_pkey_get_details(openssl_pkey_get_private($pem));
        $pub = "\x04" . str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT);
        return ['pem' => $pem, 'public' => self::b64u($pub), 'source' => 'database'];
    }

    /**
     * Replace the server key pair. Every existing subscription was made for the old public key and stops working,
     * so they are marked invalid; readers' browsers subscribe again with the new key on their next visit.
     */
    public static function regenerateKeys(): void
    {
        $k = self::newEcKey();
        $exp = isset(self::ecOptions()['config']) ? ['config' => self::ecOptions()['config']] : [];
        openssl_pkey_export($k, $pem, null, $exp);
        Settings::set('vapid_private', $pem);
        Push\Schema::ready();
        Database::execute("UPDATE push_subscriptions SET status = 'invalid', last_status = 'invalid' WHERE status = 'active'");
    }

    /** Contact the push services see in the VAPID token (mailto: or https:). */
    public static function subject(): string
    {
        $s = Push\Config::get('push_vapid_subject');
        if ($s !== '') {
            return $s;
        }
        $u = base_url('/');
        return str_starts_with($u, 'https://') ? rtrim($u, '/') : 'mailto:' . (string) (setting('contact_email', '') ?: 'admin@' . (parse_url($u, PHP_URL_HOST) ?: 'localhost'));
    }

    /** Converts an OpenSSL (ASN.1/DER) ECDSA signature into the raw 64-byte R||S form JWT needs. */
    public static function derToRaw(string $der): string
    {
        $o = 2;                                   // 0x30 <len>
        if (ord($der[1]) & 0x80) {
            $o += ord($der[1]) & 0x7f;
        }
        $parts = [];
        for ($i = 0; $i < 2; $i++) {
            $len = ord($der[$o + 1]);
            $int = substr($der, $o + 2, $len);
            $parts[] = str_pad(ltrim($int, "\0"), 32, "\0", STR_PAD_LEFT);
            $o += 2 + $len;
        }
        return $parts[0] . $parts[1];
    }

    /** Value of the Authorization header for one push service ("vapid t=<JWT>, k=<public key>"). */
    public static function vapidHeader(string $endpoint, ?int $now = null): string
    {
        $k = self::keys();
        $p = parse_url($endpoint);
        $aud = ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '') . (isset($p['port']) ? ':' . $p['port'] : '');
        $head = self::b64u((string) json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $body = self::b64u((string) json_encode(['aud' => $aud, 'exp' => ($now ?? time()) + 12 * 3600, 'sub' => self::subject()]));
        openssl_sign($head . '.' . $body, $der, $k['pem'], OPENSSL_ALGO_SHA256);
        return 'vapid t=' . $head . '.' . $body . '.' . self::b64u(self::derToRaw($der)) . ', k=' . $k['public'];
    }

    // ------------------------------------------------------------------ message encryption (RFC 8291, aes128gcm)

    /** Wraps a raw 65-byte P-256 point into a PEM public key OpenSSL can use for ECDH. */
    private static function pointToPem(string $point): string
    {
        $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $point;
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    /**
     * Encrypts $payload for one subscription. $salt and $asKey (an OpenSSL EC private key) are only passed by tests
     * (to reproduce the RFC 8291 example); normally both are random.
     */
    public static function encrypt(string $payload, string $uaPublic, string $authSecret, ?string $salt = null, $asKey = null): string
    {
        if (strlen($payload) > 3993) {
            throw new \InvalidArgumentException('Push message too long.');
        }
        $asKey  ??= self::newEcKey();
        $d       = openssl_pkey_get_details($asKey);
        $asPub   = "\x04" . str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT);
        $ecdh    = openssl_pkey_derive(self::pointToPem($uaPublic), $asKey, 32);
        if ($ecdh === false) {
            throw new \RuntimeException('Push key agreement failed.');
        }
        $salt  ??= random_bytes(16);
        $ikm     = hash_hkdf('sha256', $ecdh, 32, "WebPush: info\0" . $uaPublic . $asPub, $authSecret);
        $cek     = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce   = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
        $cipher  = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        return $salt . pack('N', 4096) . chr(65) . $asPub . $cipher . $tag;
    }

    // ------------------------------------------------------------------ sending (queue: App\Push\Sender)

    /**
     * Send one message to every active subscriber now (kept for older callers). Creates a notification record and
     * runs the queue for it in this request. Returns [sent, removed, failed].
     *
     * @param array{title:string, body?:string, url?:string, icon?:string, tag?:string} $msg
     * @return array{sent:int, removed:int, failed:int}
     */
    public static function broadcast(array $msg): array
    {
        [$spec] = Push\Payload::clean(['title' => $msg['title'] ?? '', 'body' => $msg['body'] ?? '', 'url' => $msg['url'] ?? '', 'icon' => $msg['icon'] ?? '', 'options' => ['tag' => $msg['tag'] ?? '']]);
        $id = Push\Notifications::create($spec, Push\Notifications::audience([]), 'now');
        $r = Push\Sender::run(60.0, $id);
        return ['sent' => $r['sent'], 'removed' => $r['expired'], 'failed' => $r['failed']];
    }

    /** Called when a story becomes published: the automatic notification (see Push\Notifications::forArticle). Never throws. */
    public static function maybeNotifyArticle(int $id, string $trigger = 'publish'): ?int
    {
        try {
            return Push\Notifications::forArticle($id, $trigger);
        } catch (\Throwable $e) {
            error_log('[push] ' . $e->getMessage());
            return null;
        }
    }

    public static function mode(): string
    {
        return Push\Config::mode();
    }
}
