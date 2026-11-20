<?php

declare(strict_types=1);

namespace App\Push;

use App\Settings;

/**
 * Notification content: validation, placeholders and the JSON message a browser receives.
 *
 * Fields and what browsers do with them (sw.js shows them with ServiceWorkerRegistration.showNotification):
 *   title, body               all browsers
 *   icon                      all (Chrome / Edge / Firefox; macOS shows the browser icon instead of the site icon)
 *   badge                     Android only (small monochrome icon in the status bar)
 *   image                     Chrome / Edge on Windows, ChromeOS and Android; not Firefox, not Safari
 *   actions (≤ 2)             Chrome / Edge desktop and Android; not Firefox desktop, not Safari
 *   tag + renotify            replace an earlier notification with the same tag (and alert again)
 *   require_interaction       stays on screen until the reader acts (Chrome / Edge desktop); the closest thing to a
 *                             "display duration" the Notifications API offers
 *   silent                    no sound or vibration; custom sound files are not supported by any current browser
 *   lang, dir                 language and text direction of the text
 *   urgency, ttl              Web Push headers: how urgently the push service delivers and how long it keeps a
 *                             message for an offline device ("priority")
 *   click                     what a click on the notification does
 *   meta                      custom key/value data handed to the service worker with the notification
 */
final class Payload
{
    public const TITLE_MAX = 120;
    public const BODY_MAX = 300;
    public const TITLE_REC = 50;     // Chrome desktop shows about this many characters
    public const BODY_REC = 120;
    public const CLICK = ['open' => 'Open the destination in a new tab', 'focus' => 'Focus an open tab of the destination, otherwise open it', 'home' => 'Open the home page', 'none' => 'Only close the notification'];
    public const DIRS = ['auto' => 'Automatic', 'ltr' => 'Left to right', 'rtl' => 'Right to left'];
    public const PLACEHOLDERS = ['{site_name}', '{article_title}', '{article_url}', '{article_image}', '{author_name}', '{category_name}', '{publish_date}', '{excerpt}'];

    public static function validUrl(string $u): bool
    {
        if (strlen($u) > 500 || preg_match('/[\s<>"]/', $u)) {
            return false;
        }
        if (str_starts_with($u, '/') && !str_starts_with($u, '//')) {
            return true;
        }
        if (str_contains($u, '{')) {                       // a placeholder such as {article_url} / {article_image}
            return (bool) preg_match('/^(\{[a-z_]+\}|https?:\/\/\S+)$/', $u);
        }
        return (bool) filter_var($u, FILTER_VALIDATE_URL) && (bool) preg_match('#^https?://#i', $u);
    }

    /** Empty notification spec with the configured defaults. */
    public static function blank(): array
    {
        return [
            'title' => '', 'body' => '', 'icon' => '', 'badge' => '', 'image' => '', 'url' => '',
            'actions' => [],
            'options' => ['click' => 'focus', 'lang' => '', 'dir' => 'auto', 'urgency' => Config::get('push_urgency'), 'ttl' => (int) Config::get('push_ttl'),
                          'tag' => '', 'renotify' => false, 'require_interaction' => false, 'silent' => false, 'meta' => []],
        ];
    }

    /**
     * Clean a submitted notification spec (composer, template, article).
     * @param bool $placeholders allow {placeholders} (templates)
     * @return array{0:array,1:array<string,string>} [spec, field => error]
     */
    public static function clean(array $in, bool $placeholders = false): array
    {
        $s = self::blank();
        $e = [];
        $txt = static fn ($v): string => trim(str_replace(["\r\n", "\r"], "\n", strip_tags((string) $v)));
        $s['title'] = $txt($in['title'] ?? '');
        $s['body'] = $txt($in['body'] ?? '');
        if ($s['title'] === '') {
            $e['title'] = 'Enter a title.';
        } elseif (mb_strlen($s['title']) > self::TITLE_MAX) {
            $e['title'] = 'Keep the title under ' . self::TITLE_MAX . ' characters (about ' . self::TITLE_REC . ' are visible on most screens).';
        }
        if (mb_strlen($s['body']) > self::BODY_MAX) {
            $e['body'] = 'Keep the message under ' . self::BODY_MAX . ' characters (about ' . self::BODY_REC . ' are visible).';
        }
        foreach (['icon', 'badge', 'image', 'url'] as $k) {
            $v = trim((string) ($in[$k] ?? ''));
            if ($v !== '' && !self::validUrl($v)) {
                $e[$k] = $k === 'url' ? 'Enter a full address starting with https:// or a path on this site such as /article/…' : 'Use an image address (https://… or /assets/…), or choose one from the media library.';
            }
            $s[$k] = $v;
        }
        if (!$placeholders) {
            foreach (['icon', 'badge', 'image', 'url', 'title', 'body'] as $k) {
                if (preg_match('/\{(article_[a-z]+|author_name|category_name|publish_date|excerpt)\}/', $s[$k])) {
                    $e[$k] = ($e[$k] ?? '') ?: 'Placeholders are only filled in for article notifications. Choose an article, or replace {…}.';
                }
            }
        }
        // action buttons (at most two, as Chrome shows)
        $acts = is_array($in['actions'] ?? null) ? array_values($in['actions']) : [];
        foreach (array_slice($acts, 0, 2) as $i => $a) {
            $t = $txt($a['title'] ?? '');
            $u = trim((string) ($a['url'] ?? ''));
            if ($t === '' && $u === '') {
                continue;
            }
            if ($t === '' || mb_strlen($t) > 30) {
                $e['action' . $i] = 'Each button needs a label of up to 30 characters.';
            }
            if ($u !== '' && !self::validUrl($u)) {
                $e['action' . $i] = 'Button ' . ($i + 1) . ': enter https://… or a path on this site.';
            }
            $s['actions'][] = ['action' => 'a' . ($i + 1), 'title' => $t, 'url' => $u];
        }
        $o = is_array($in['options'] ?? null) ? $in['options'] : [];
        $s['options']['click'] = isset(self::CLICK[$o['click'] ?? '']) ? (string) $o['click'] : 'focus';
        $lang = strtolower(trim((string) ($o['lang'] ?? '')));
        if ($lang !== '' && !preg_match('/^[a-z]{2,3}(-[a-z0-9]{2,8})?$/i', $lang)) {
            $e['lang'] = 'Use a language code such as en, hi or en-IN.';
        }
        $s['options']['lang'] = $lang;
        $s['options']['dir'] = isset(self::DIRS[$o['dir'] ?? '']) ? (string) $o['dir'] : 'auto';
        $s['options']['urgency'] = isset(Config::URGENCY[$o['urgency'] ?? '']) ? (string) $o['urgency'] : Config::get('push_urgency');
        $ttl = (int) ($o['ttl'] ?? Config::get('push_ttl'));
        $s['options']['ttl'] = max(60, min(2419200, $ttl ?: 86400));
        $tag = trim((string) ($o['tag'] ?? ''));
        if ($tag !== '' && !preg_match('/^[A-Za-z0-9._:{}-]{1,64}$/', $tag)) {
            $e['tag'] = 'A tag may use letters, numbers, dots, dashes, underscores and colons (up to 64).';
        }
        $s['options']['tag'] = $tag;
        foreach (['renotify', 'require_interaction', 'silent'] as $b) {
            $s['options'][$b] = !empty($o[$b]) && $o[$b] !== '0';
        }
        if ($s['options']['renotify'] && $tag === '') {
            $s['options']['renotify'] = false;                     // browsers reject renotify without a tag
        }
        $meta = [];
        $rawMeta = $o['meta'] ?? [];
        if (is_string($rawMeta)) {                                  // "key=value" lines from the composer
            foreach (preg_split('/\R/', $rawMeta) ?: [] as $line) {
                if (trim($line) === '') { continue; }
                [$k, $v] = array_pad(explode('=', $line, 2), 2, '');
                $rawMeta2[trim($k)] = trim($v);
            }
            $rawMeta = $rawMeta2 ?? [];
        }
        foreach ((array) $rawMeta as $k => $v) {
            $k = (string) $k;
            if (!preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,31}$/', $k) || mb_strlen((string) $v) > 200 || count($meta) >= 10) {
                $e['meta'] = 'Metadata: up to 10 lines of key=value; keys start with a letter (letters, numbers, - and _), values up to 200 characters.';
                continue;
            }
            $meta[$k] = (string) $v;
        }
        $s['options']['meta'] = $meta;
        if ($e === [] && strlen(self::json($s, 0, 4294967295)) > 3000) {
            $e['body'] = 'The notification is too large to send (push services accept about 4 KB). Shorten the texts, addresses or metadata.';
        }
        return [$s, $e];
    }

    /** Values for the placeholders of an article (published or not). */
    public static function articleContext(array $a): array
    {
        $img = trim((string) ($a['featured_image'] ?? ''));
        $body = trim((string) ($a['subtitle'] ?? '')) ?: trim((string) preg_replace('/\s+/', ' ', strip_tags((string) ($a['content'] ?? ''))));
        return [
            '{site_name}'     => site_name(),
            '{article_title}' => (string) ($a['title'] ?? ''),
            '{article_url}'   => !empty($a['slug']) ? article_url((string) $a['slug']) : base_url('/'),
            '{article_image}' => $img !== '' ? Config::abs($img) : '',
            '{author_name}'   => (string) ($a['author_name'] ?? ''),
            '{category_name}' => (string) ($a['category_name'] ?? ''),
            '{publish_date}'  => !empty($a['published_at']) ? fmt_date((string) $a['published_at'], 'j M Y, H:i') : '',
            '{excerpt}'       => mb_strlen($body) > 160 ? rtrim(mb_substr($body, 0, 157)) . '…' : $body,
        ];
    }

    /** Fill placeholders in every text and address of a spec ({site_name} also works without an article). */
    public static function render(array $spec, array $ctx = []): array
    {
        $ctx += ['{site_name}' => site_name()];
        $fill = static fn (string $v): string => trim(strtr($v, $ctx));
        foreach (['title', 'body', 'icon', 'badge', 'image', 'url'] as $k) {
            $spec[$k] = $fill((string) ($spec[$k] ?? ''));
        }
        foreach ($spec['actions'] ?? [] as $i => $a) {
            $spec['actions'][$i]['title'] = $fill((string) $a['title']);
            $spec['actions'][$i]['url'] = $fill((string) $a['url']);
        }
        $spec['options']['tag'] = $fill((string) ($spec['options']['tag'] ?? ''));
        // anything not filled (e.g. {author_name} without an author) disappears instead of showing braces
        foreach (['title', 'body'] as $k) {
            $spec[$k] = trim((string) preg_replace(['/\{[a-z_]+\}/', '/\s{2,}/'], ['', ' '], $spec[$k]), " \t·•|-–—:");
        }
        foreach (['icon', 'badge', 'image', 'url'] as $k) {
            if (str_contains($spec[$k], '{')) {
                $spec[$k] = '';
            }
        }
        return $spec;
    }

    /** Defaults for empty fields at send time (title, URL, icon, badge, image, language). */
    public static function withDefaults(array $spec): array
    {
        $spec['title'] = $spec['title'] !== '' ? $spec['title'] : Config::defaultTitle();
        $spec['url'] = $spec['url'] !== '' ? $spec['url'] : Config::defaultUrl();
        $spec['icon'] = $spec['icon'] !== '' ? $spec['icon'] : Config::icon();
        $spec['badge'] = $spec['badge'] !== '' ? $spec['badge'] : Config::badge();
        $spec['image'] = $spec['image'] !== '' ? $spec['image'] : Config::image();
        $spec['options']['lang'] = ($spec['options']['lang'] ?? '') !== '' ? $spec['options']['lang'] : Config::lang();
        return $spec;
    }

    /** Secret for the click / shown receipts (random, server-side only). */
    private static function secret(): string
    {
        $s = (string) (Settings::raw('push_event_secret') ?? '');
        if (strlen($s) < 32) {
            $s = bin2hex(random_bytes(32));
            Settings::set('push_event_secret', $s);
        }
        return $s;
    }

    public static function token(int $delivery): string
    {
        return substr(\App\WebPush::b64u(hash_hmac('sha256', 'd' . $delivery, self::secret(), true)), 0, 22);
    }

    public static function checkToken(int $delivery, string $token): bool
    {
        return $delivery > 0 && hash_equals(self::token($delivery), $token);
    }

    /** The JSON message for one delivery (the service worker's input). */
    public static function json(array $spec, int $notificationId, int $deliveryId): string
    {
        $abs = static fn (string $u): string => Config::abs($u);
        $o = $spec['options'];
        $msg = [
            'v' => 2,
            'id' => $notificationId,
            'd' => $deliveryId,
            'k' => $deliveryId > 0 && $deliveryId < 4294967295 ? self::token($deliveryId) : '',
            'title' => $spec['title'],
            'body' => $spec['body'],
            'icon' => $abs($spec['icon']),
            'badge' => $abs($spec['badge']),
            'image' => $abs($spec['image']),
            'url' => $abs($spec['url']),
            'tag' => $o['tag'] !== '' ? $o['tag'] : 'n' . $notificationId,
            'renotify' => (bool) $o['renotify'],
            'ri' => (bool) $o['require_interaction'],
            'silent' => (bool) $o['silent'],
            'lang' => $o['lang'],
            'dir' => $o['dir'],
            'click' => $o['click'],
            'ts' => time() * 1000,
            'actions' => array_map(static fn ($a) => ['action' => $a['action'], 'title' => $a['title'], 'url' => $abs($a['url'] !== '' ? $a['url'] : $spec['url'])], $spec['actions']),
            'meta' => (object) $o['meta'],
        ];
        return (string) json_encode(array_filter($msg, static fn ($v) => $v !== '' && $v !== []), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
