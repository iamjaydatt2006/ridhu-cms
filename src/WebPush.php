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

    // ------------------------------------------------------------------ storage

    public static function ensureTable(): void
    {
        Database::execute(
            'CREATE TABLE IF NOT EXISTS push_subscriptions (
                id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                endpoint_hash CHAR(64)     NOT NULL UNIQUE,
                endpoint      TEXT         NOT NULL,
                p256dh        VARCHAR(200) NOT NULL,
                auth          VARCHAR(100) NOT NULL,
                ua            VARCHAR(160) NULL,
                created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                last_ok       DATETIME     NULL,
                fails         TINYINT UNSIGNED NOT NULL DEFAULT 0
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
    }

    /** articles.push_sent_at remembers that a story has already been pushed (so it is never sent twice). */
    public static function ensureArticleColumn(): void
    {
        $has = Database::selectOne("SHOW COLUMNS FROM articles LIKE 'push_sent_at'");
        if ($has === null) {
            Database::execute('ALTER TABLE articles ADD COLUMN push_sent_at DATETIME NULL DEFAULT NULL');
        }
    }

    public static function subscribe(string $endpoint, string $p256dh, string $auth, string $ua = ''): bool
    {
        if (!self::endpointAllowed($endpoint) || strlen($endpoint) > 1000) {
            return false;
        }
        // p256dh = 65-byte uncompressed P-256 point, auth = 16 random bytes (both base64url)
        if (strlen(self::unb64u($p256dh)) !== 65 || strlen(self::unb64u($auth)) < 8) {
            return false;
        }
        self::ensureTable();
        Database::execute(
            'INSERT INTO push_subscriptions (endpoint_hash, endpoint, p256dh, auth, ua) VALUES (:h, :e, :k, :a, :u)
             ON DUPLICATE KEY UPDATE endpoint = VALUES(endpoint), p256dh = VALUES(p256dh), auth = VALUES(auth), fails = 0',
            [':h' => hash('sha256', $endpoint), ':e' => $endpoint, ':k' => $p256dh, ':a' => $auth, ':u' => mb_substr($ua, 0, 160)]
        );
        return true;
    }

    public static function unsubscribe(string $endpoint): void
    {
        self::ensureTable();
        Database::execute('DELETE FROM push_subscriptions WHERE endpoint_hash = :h', [':h' => hash('sha256', $endpoint)]);
    }

    public static function count(): int
    {
        self::ensureTable();
        return (int) (Database::selectOne('SELECT COUNT(*) AS c FROM push_subscriptions')['c'] ?? 0);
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
        $pem = (string) (Settings::raw('vapid_private') ?? '');
        if ($pem === '' || @openssl_pkey_get_private($pem) === false) {
            $k = self::newEcKey();
            $exp = isset(self::ecOptions()['config']) ? ['config' => self::ecOptions()['config']] : [];
            openssl_pkey_export($k, $pem, null, $exp);
            Settings::set('vapid_private', $pem);
        }
        $d = openssl_pkey_get_details(openssl_pkey_get_private($pem));
        $pub = "\x04" . str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT);
        return ['pem' => $pem, 'public' => self::b64u($pub)];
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
        $body = self::b64u((string) json_encode(['aud' => $aud, 'exp' => ($now ?? time()) + 12 * 3600, 'sub' => base_url()]));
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

    // ------------------------------------------------------------------ sending

    /**
     * Sends one message to everybody subscribed. Returns [sent, removed, failed].
     *
     * @param array{title:string, body?:string, url?:string, icon?:string, tag?:string} $msg
     * @return array{sent:int, removed:int, failed:int}
     */
    public static function broadcast(array $msg): array
    {
        self::ensureTable();
        @set_time_limit(120);
        $payload = (string) json_encode($msg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $rows = Database::select('SELECT id, endpoint, p256dh, auth FROM push_subscriptions WHERE fails < 5 ORDER BY id');
        $out = ['sent' => 0, 'removed' => 0, 'failed' => 0];
        $codes = [];
        $sample = '';
        foreach (array_chunk($rows, 20) as $batch) {
            $mh = curl_multi_init();
            $handles = [];
            foreach ($batch as $r) {
                try {
                    $body = self::encrypt($payload, self::unb64u((string) $r['p256dh']), self::unb64u((string) $r['auth']));
                } catch (\Throwable $e) {
                    $out['failed']++;
                    continue;
                }
                $ch = curl_init((string) $r['endpoint']);
                curl_setopt_array($ch, [
                    CURLOPT_POST           => true,
                    CURLOPT_POSTFIELDS     => $body,
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT        => 15,
                    CURLOPT_CONNECTTIMEOUT => 6,
                    CURLOPT_HTTPHEADER     => [
                        'Authorization: ' . self::vapidHeader((string) $r['endpoint']),
                        'Content-Encoding: aes128gcm',
                        'Content-Type: application/octet-stream',
                        'TTL: 86400',
                        'Urgency: high',
                    ],
                ]);
                curl_multi_add_handle($mh, $ch);
                $handles[(int) $r['id']] = $ch;
            }
            do {
                $status = curl_multi_exec($mh, $active);
                if ($active) {
                    curl_multi_select($mh, 1.0);
                }
            } while ($active && $status === CURLM_OK);
            foreach ($handles as $id => $ch) {
                $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $codes[$code] = ($codes[$code] ?? 0) + 1;
                if (($code < 200 || $code >= 300) && $sample === '') {
                    $sample = mb_substr((string) curl_multi_getcontent($ch), 0, 200) ?: curl_error($ch);
                }
                if ($code >= 200 && $code < 300) {
                    $out['sent']++;
                    Database::execute('UPDATE push_subscriptions SET last_ok = NOW(), fails = 0 WHERE id = :i', [':i' => $id]);
                } elseif ($code === 404 || $code === 410) {          // the reader removed us / unsubscribed
                    $out['removed']++;
                    Database::execute('DELETE FROM push_subscriptions WHERE id = :i', [':i' => $id]);
                } else {
                    $out['failed']++;
                    Database::execute('UPDATE push_subscriptions SET fails = LEAST(fails + 1, 250) WHERE id = :i', [':i' => $id]);
                }
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);
            }
            curl_multi_close($mh);
        }
        try {   // keep a short log so the admin can see why a send did not reach anyone
            Settings::set('push_last', (string) json_encode(['at' => date('Y-m-d H:i:s'), 'title' => (string) ($msg['title'] ?? ''), 'subs' => count($rows)] + $out + ['codes' => $codes, 'err' => $sample], JSON_UNESCAPED_UNICODE));
        } catch (\Throwable $e) {
        }
        return $out;
    }

    // ------------------------------------------------------------------ stories

    public static function messageForArticle(array $a): array
    {
        $img = trim((string) ($a['featured_image'] ?? ''));
        return [
            'title' => ((int) ($a['is_breaking'] ?? 0) === 1 ? 'BREAKING • ' : '') . (string) ($a['category_name'] ?? setting('site_name', 'Blue Tick News')),
            'body'  => mb_substr((string) $a['title'], 0, 180),
            'url'   => article_url((string) $a['slug']),
            'icon'  => $img !== '' ? (preg_match('#^https?://#i', $img) ? $img : base_url(ltrim($img, '/'))) : base_url('assets/img/favicon-192.png'),
            'tag'   => 'story-' . (int) $a['id'],
        ];
    }

    /** 'all' (every newly published story), 'breaking' (only stories marked Breaking) or 'off'. Default: all. */
    public static function mode(): string
    {
        $m = (string) setting('push_mode', '');
        if (in_array($m, ['all', 'breaking', 'off'], true)) {
            return $m;
        }
        return (string) setting('push_auto', '1') === '0' ? 'off' : 'all';
    }

    /**
     * Called after a story is saved/approved: if it is published and marked Breaking and was not pushed yet
     * (and automatic push is on), notify the readers. Never throws — saving a story must not depend on this.
     */
    public static function maybeNotifyArticle(int $id): ?array
    {
        try {
            $mode = self::mode();
            if ($mode === 'off') {
                return null;
            }
            self::ensureArticleColumn();
            $a = Database::selectOne(
                "SELECT a.id, a.slug, a.title, a.featured_image, a.is_breaking, a.status, a.published_at, a.push_sent_at, c.name AS category_name
                   FROM articles a LEFT JOIN categories c ON c.id = a.category_id WHERE a.id = :i",
                [':i' => $id]
            );
            if ($a === null || $a['status'] !== 'published' || $a['push_sent_at'] !== null || ($mode === 'breaking' && (int) $a['is_breaking'] !== 1)) {
                return null;
            }
            if (strtotime((string) $a['published_at']) > time() + 60) {      // scheduled for later
                return null;
            }
            if ((int) $a['is_breaking'] !== 1 && strtotime((string) $a['published_at']) < time() - 6 * 3600) {   // editing an old story must not re-announce it
                return null;
            }
            // claim it first so two requests can never both send
            if (Database::execute('UPDATE articles SET push_sent_at = NOW() WHERE id = :i AND push_sent_at IS NULL', [':i' => $id]) !== 1) {
                return null;
            }
            return self::broadcast(self::messageForArticle($a));
        } catch (\Throwable $e) {
            error_log('[push] ' . $e->getMessage());
            return null;
        }
    }
}
