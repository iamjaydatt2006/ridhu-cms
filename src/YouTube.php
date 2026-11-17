<?php

declare(strict_types=1);

namespace App;

/**
 * Thin server-side client for the YouTube Data API v3.
 *
 * All calls run from PHP (never the browser) so the API key stays on the server
 * and page views don't burn quota — results are cached via App\Cache. Every
 * method FAILS SOFT: any network/quota/parse error returns null or an empty
 * array so the Live TV page degrades to its local-video fallback, never breaks.
 *
 * Config comes from Settings (editable in admin → Site Settings → Live TV):
 *   youtube_api_key    — Data API v3 key
 *   youtube_channel_id — a channel URL, @handle, or UC… id (all resolved here)
 */
final class YouTube
{
    private const API = 'https://www.googleapis.com/youtube/v3/';

    /** channel metadata cached 6h; video list cached 20 min. */
    private const TTL_CHANNEL = 21600;
    private const TTL_VIDEOS  = 1200;

    public static function apiKey(): string
    {
        return trim((string) setting('youtube_api_key', ''));
    }

    /** Raw channel setting — may be a UC… id, an @handle, or a full URL. */
    public static function channelSetting(): string
    {
        return trim((string) setting('youtube_channel_id', ''));
    }

    public static function isConfigured(): bool
    {
        return self::apiKey() !== '' && self::channelSetting() !== '';
    }

    /**
     * Resolved channel: ['id','title','desc','thumb','subs','videos','views','uploads']
     * or null when the key/handle can't be resolved. Cached 6h.
     */
    public static function channel(): ?array
    {
        if (!self::isConfigured()) {
            return null;
        }
        $raw = self::channelSetting();
        $key = 'yt_channel_' . md5($raw);

        // Serve only a *successful* cached result. A previously cached empty/failure
        // value is treated as a miss so a transient error never sticks for hours.
        $hit = Cache::get($key);
        if (is_array($hit) && $hit !== []) {
            return $hit;
        }

        [$param, $value] = self::identify($raw);
        $data = self::httpGet('channels', ['part' => 'snippet,statistics,contentDetails', $param => $value]);
        $item = $data['items'][0] ?? null;
        if (!is_array($item)) {
            return null; // network/quota/handle error — do NOT cache, retry next request
        }
        $sn = $item['snippet'] ?? [];
        $st = $item['statistics'] ?? [];
        $result = [
            'id'      => (string) ($item['id'] ?? ''),
            'title'   => (string) ($sn['title'] ?? ''),
            'desc'    => (string) ($sn['description'] ?? ''),
            'thumb'   => (string) ($sn['thumbnails']['high']['url'] ?? $sn['thumbnails']['medium']['url'] ?? $sn['thumbnails']['default']['url'] ?? ''),
            'subs'    => (int) ($st['subscriberCount'] ?? 0),
            'videos'  => (int) ($st['videoCount'] ?? 0),
            'views'   => (int) ($st['viewCount'] ?? 0),
            'uploads' => (string) ($item['contentDetails']['relatedPlaylists']['uploads'] ?? ''),
        ];
        Cache::put($key, $result, self::TTL_CHANNEL); // cache the success only
        return $result;
    }

    /**
     * The channel's most recent uploads, newest first. Each item:
     * ['id','title','desc','thumb','published']. Empty array on any failure.
     * $max is clamped to 1..50 (a single API page keeps quota tiny). Cached 20 min.
     */
    public static function videos(int $max = 24): array
    {
        $ch = self::channel();
        $uploads = (string) ($ch['uploads'] ?? '');
        if ($uploads === '') {
            return [];
        }
        $max = max(1, min(50, $max));
        $key = 'yt_videos_' . $uploads . '_' . $max;

        $hit = Cache::get($key);
        if (is_array($hit) && $hit !== []) {
            return $hit;
        }

        $data = self::httpGet('playlistItems', [
            'part'       => 'snippet,contentDetails',
            'playlistId' => $uploads,
            'maxResults' => $max,
        ]);
        if ($data === null) {
            return []; // fetch failed — do NOT cache, retry next request
        }
        $videos = [];
        foreach ($data['items'] ?? [] as $it) {
            $sn    = $it['snippet'] ?? [];
            $title = (string) ($sn['title'] ?? '');
            $vid   = (string) ($it['contentDetails']['videoId'] ?? $sn['resourceId']['videoId'] ?? '');
            // Skip removed/private placeholders that carry no playable id.
            if ($vid === '' || $title === 'Private video' || $title === 'Deleted video') {
                continue;
            }
            $th = $sn['thumbnails'] ?? [];
            $videos[] = [
                'id'        => $vid,
                'title'     => $title,
                'desc'      => (string) ($sn['description'] ?? ''),
                'thumb'     => (string) ($th['medium']['url'] ?? $th['high']['url'] ?? $th['default']['url'] ?? "https://i.ytimg.com/vi/{$vid}/mqdefault.jpg"),
                'published' => (string) ($sn['contentDetails']['videoPublishedAt'] ?? $sn['publishedAt'] ?? ''),
            ];
        }
        // Second (cheap) call: length + embed/privacy status, so the live-TV player can skip
        // Shorts and anything that cannot be embedded. Best-effort — on failure the fields
        // stay absent and callers treat the video as playable.
        if ($videos !== []) {
            $info = self::httpGet('videos', [
                'part' => 'contentDetails,status',
                'id'   => implode(',', array_column($videos, 'id')),
            ]);
            $by = [];
            foreach ($info['items'] ?? [] as $v) {
                $by[(string) ($v['id'] ?? '')] = $v;
            }
            foreach ($videos as &$vd) {
                $v = $by[$vd['id']] ?? null;
                if ($v === null) {
                    continue;
                }
                $iso = (string) ($v['contentDetails']['duration'] ?? '');
                if (preg_match('/^PT(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?$/', $iso, $m)) {
                    $vd['seconds'] = (int) ($m[1] ?? 0) * 3600 + (int) ($m[2] ?? 0) * 60 + (int) ($m[3] ?? 0);
                }
                $vd['playable'] = ($v['status']['embeddable'] ?? true) !== false
                    && ($v['status']['privacyStatus'] ?? 'public') === 'public';
            }
            unset($vd);
            Cache::put($key, $videos, self::TTL_VIDEOS); // cache the success only
        }
        return $videos;
    }

    /** Public watch URL for a video id. */
    public static function watchUrl(string $videoId): string
    {
        return 'https://www.youtube.com/watch?v=' . rawurlencode($videoId);
    }

    /* --------------------------------------------------------------------- */

    /** Map a raw channel setting to the right channels.list lookup parameter. */
    private static function identify(string $raw): array
    {
        if (preg_match('#youtube\.com/channel/(UC[\w-]{20,})#i', $raw, $m)) {
            return ['id', $m[1]];
        }
        if (preg_match('#youtube\.com/@([\w.\-]+)#i', $raw, $m)) {
            return ['forHandle', $m[1]];
        }
        if (preg_match('#youtube\.com/(?:c|user)/([\w.\-]+)#i', $raw, $m)) {
            return ['forUsername', $m[1]];
        }
        if (preg_match('#^UC[\w-]{20,}$#', $raw)) {
            return ['id', $raw];
        }
        return ['forHandle', ltrim($raw, '@')];
    }

    /** GET a Data API endpoint; decoded JSON array, or null on any failure. */
    private static function httpGet(string $endpoint, array $params): ?array
    {
        $params['key'] = self::apiKey();
        $url = self::API . $endpoint . '?' . http_build_query($params);

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 8,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_USERAGENT      => 'StarIndiaNews/1.0 (+livetv)',
            ]);
            $body = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
        } else {
            $ctx  = stream_context_create(['http' => ['timeout' => 8, 'ignore_errors' => true]]);
            $body = @file_get_contents($url, false, $ctx);
            $code = 200; // best effort; JSON decode below is the real guard
        }

        if (!is_string($body) || $body === '' || $code !== 200) {
            if (is_string($body) && $body !== '') {
                $err = json_decode($body, true);
                if (isset($err['error']['message'])) {
                    error_log('[YouTube] API ' . $code . ': ' . $err['error']['message']);
                }
            }
            return null;
        }
        $data = json_decode($body, true);
        return is_array($data) ? $data : null;
    }
}
