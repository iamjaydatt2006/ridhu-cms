<?php

declare(strict_types=1);

namespace App;

/**
 * IndexNow: tells Bing, Yandex and other IndexNow search engines about a newly published article, so they
 * crawl it within minutes instead of waiting for the next sitemap visit. (Google does not use IndexNow;
 * it reads sitemap.xml / news-sitemap.xml.)
 *
 * Admin → Settings → Tracking & Analytics: "IndexNow" on/off and the key. The key file is served at
 * https://your-domain/{key}.txt by indexnow-key.php, as the protocol requires.
 * A failed ping never blocks saving or publishing an article.
 */
final class IndexNow
{
    private const ENDPOINT = 'https://api.indexnow.org/indexnow';

    public static function enabled(): bool
    {
        return (string) Settings::get('indexnow_enabled', '0') === '1';
    }

    /** The saved key; a valid random one is created and saved when none is set yet. */
    public static function key(): string
    {
        $k = trim((string) Settings::raw('indexnow_key'));
        if (!preg_match('/^[A-Za-z0-9\-]{8,128}$/', $k)) {
            $k = bin2hex(random_bytes(16));
            Settings::set('indexnow_key', $k);
        }
        return $k;
    }

    /** A published article: ping once for its URL. Does nothing for drafts, scheduled posts or when off. */
    public static function notifyArticle(int $id): void
    {
        try {
            if (!self::enabled()) {
                return;
            }
            $row = Database::selectOne('SELECT slug, status, published_at FROM articles WHERE id = :id', [':id' => $id]);
            if ($row === null || (string) $row['status'] !== 'published' || strtotime((string) $row['published_at']) > time()) {
                return;
            }
            self::submit([\base_url('article/' . rawurlencode((string) $row['slug']))]);
        } catch (\Throwable $e) {
            error_log('[IndexNow] ' . $e->getMessage());
        }
    }

    /**
     * @param  array<int,string> $urls absolute URLs on this site
     * @return array{ok:bool,code:int,note:string}
     */
    public static function submit(array $urls): array
    {
        $urls = array_values(array_unique(array_filter($urls, 'is_string')));
        if (!self::enabled() || $urls === []) {
            return ['ok' => false, 'code' => 0, 'note' => 'off or nothing to send'];
        }
        $host = (string) parse_url(\base_url(), PHP_URL_HOST);
        if (self::isLocalHost($host)) {   // search engines cannot reach a local address
            return self::remember(['ok' => false, 'code' => 0, 'note' => 'skipped (local address: ' . $host . ')'], 0);
        }
        $payload = json_encode(self::payload($host, $urls), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $code = 0;
        $note = '';
        try {
            if (!Http::curlUsable()) {
                return self::remember(['ok' => false, 'code' => 0, 'note' => 'PHP cURL is not available (missing or disabled)'], count($urls));
            }
            $ch = curl_init(self::ENDPOINT);
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $payload,
                CURLOPT_HTTPHEADER     => ['Content-Type: application/json; charset=utf-8'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 2,
                CURLOPT_TIMEOUT        => 4,    // never hold up publishing
            ]);
            curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $note = $code === 0 ? curl_error($ch) : '';
            curl_close($ch);
        } catch (\Throwable $e) {
            $note = $e->getMessage();
        }
        // 200 = received, 202 = received, key check pending
        return self::remember(['ok' => in_array($code, [200, 202], true), 'code' => $code, 'note' => $note], count($urls));
    }

    /**
     * The request body IndexNow expects.
     *
     * @param  array<int,string> $urls
     * @return array{host:string,key:string,keyLocation:string,urlList:array<int,string>}
     */
    public static function payload(string $host, array $urls): array
    {
        $key = self::key();
        return [
            'host'        => $host,
            'key'         => $key,
            'keyLocation' => \base_url($key . '.txt'),
            'urlList'     => array_slice(array_values($urls), 0, 10000),
        ];
    }

    private static function isLocalHost(string $host): bool
    {
        return $host === '' || $host === 'localhost' || filter_var($host, FILTER_VALIDATE_IP) !== false
            || preg_match('/\.(local|test|localhost|invalid)$/i', $host) === 1;
    }

    /** @param array{ok:bool,code:int,note:string} $r */
    private static function remember(array $r, int $count): array
    {
        try {
            Settings::set('indexnow_last', date('d M Y, H:i') . ' — ' . ($r['code'] > 0 ? 'HTTP ' . $r['code'] : $r['note']) . ($count > 0 ? ' · ' . $count . ' URL' : ''));
        } catch (\Throwable $e) {
            // the status line is a convenience only
        }
        return $r;
    }
}
