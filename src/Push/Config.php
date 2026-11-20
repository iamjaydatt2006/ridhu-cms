<?php

declare(strict_types=1);

namespace App\Push;

use App\Settings;

/**
 * Push notification settings (settings table, keys push_*), each with a default and a validator. The VAPID private
 * key is stored separately (vapid_private, see App\WebPush) or in config/config.php (push.vapid_private); it is never
 * part of these values and never sent to a browser.
 */
final class Config
{
    public const DEFAULTS = [
        'push_enabled'          => '1',
        'push_mode'             => 'all',        // automatic article notifications: all | breaking | off
        'push_require_approval' => '0',          // automatic notifications wait for an editor's approval
        'push_default_title'    => '',           // '' = the website name
        'push_default_url'      => '',           // '' = the home page
        'push_icon'             => '',           // generated 192×192 PNG (Branding)
        'push_icon_fallback'    => '',
        'push_badge'            => '',           // generated 96×96 monochrome PNG
        'push_image'            => '',           // default large image ('' = none)
        'push_favicon_fallback' => '1',          // use the website icon when no notification icon is set
        'push_article_image'    => '1',          // automatic article notifications show the featured image
        'push_urgency'          => 'normal',
        'push_ttl'              => '86400',
        'push_lang'             => '',           // '' = the website language
        'push_prompt_enabled'   => '1',
        'push_prompt_delay'     => '8',          // seconds on the page before the prompt appears
        'push_prompt_views'     => '2',          // page views before the prompt is shown
        'push_prompt_position'  => 'bottom-left',
        'push_prompt_reask'     => '14',         // days before asking again after "Not now"
        'push_prompt_title'     => '',
        'push_prompt_text'      => '',
        'push_prompt_allow'     => '',
        'push_prompt_deny'      => '',
        'push_footer_toggle'    => '1',          // "Notifications: on / off" button in the footer
        'push_vapid_subject'    => '',           // mailto: or https: contact for the push services ('' = site URL)
        'push_rate_per_minute'  => '1200',       // deliveries per minute (all notifications together)
        'push_concurrency'      => '20',         // parallel requests to the push services
        'push_retention_logs'   => '90',         // days of delivery logs
        'push_retention_subs'   => '60',         // days before unsubscribed / expired records are deleted
        'push_retention_notifications' => '365', // days of notification history
    ];

    public const POSITIONS = ['bottom-left' => 'Bottom left', 'bottom-right' => 'Bottom right', 'bottom-center' => 'Bottom centre', 'top-center' => 'Top centre'];
    public const URGENCY = ['very-low' => 'Very low (saves battery, may be delayed)', 'low' => 'Low', 'normal' => 'Normal', 'high' => 'High (delivered at once, wakes the device)'];

    public static function get(string $key): string
    {
        $v = Settings::raw($key);
        return $v !== null && $v !== '' ? $v : (string) (self::DEFAULTS[$key] ?? '');
    }

    public static function bool(string $key): bool
    {
        return self::get($key) === '1';
    }

    public static function int(string $key, int $min, int $max): int
    {
        return max($min, min($max, (int) self::get($key)));
    }

    public static function enabled(): bool
    {
        return self::bool('push_enabled');
    }

    /** Automatic article mode, compatible with the earlier push_auto switch. */
    public static function mode(): string
    {
        $m = (string) (Settings::raw('push_mode') ?? '');
        if (in_array($m, ['all', 'breaking', 'off'], true)) {
            return $m;
        }
        return (string) (Settings::raw('push_auto') ?? '1') === '0' ? 'off' : 'all';
    }

    public static function lang(): string
    {
        $l = self::get('push_lang');
        return $l !== '' ? $l : (string) (setting('site_lang', 'en') ?: 'en');
    }

    public static function defaultTitle(): string
    {
        $t = trim(self::get('push_default_title'));
        return $t !== '' ? $t : site_name();
    }

    public static function defaultUrl(): string
    {
        $u = trim(self::get('push_default_url'));
        return $u !== '' ? $u : base_url('/');
    }

    /** Absolute URL of the icon to use: notification icon → fallback icon → website icon (192 px) → bundled icon. */
    public static function icon(): string
    {
        foreach (['push_icon', 'push_icon_fallback'] as $k) {
            if (($u = self::get($k)) !== '') {
                return self::abs($u);
            }
        }
        if (self::bool('push_favicon_fallback')) {
            try {
                if (($s = \App\SiteIcon::src(192)) !== '') {
                    return self::abs($s);
                }
            } catch (\Throwable) {
            }
        }
        return base_url('assets/img/favicon-192.png');
    }

    public static function badge(): string
    {
        $b = self::get('push_badge');
        return $b !== '' ? self::abs($b) : '';
    }

    public static function image(): string
    {
        $i = self::get('push_image');
        return $i !== '' ? self::abs($i) : '';
    }

    /** Site-relative paths ("/assets/…") become absolute URLs; absolute http(s) URLs are kept. */
    public static function abs(string $u): string
    {
        $u = trim($u);
        if ($u === '' || preg_match('#^https?://#i', $u)) {
            return $u;
        }
        return base_url(ltrim($u, '/'));
    }

    /** Texts of the website prompt (in the website language when not set). */
    public static function promptTexts(): array
    {
        $hi = Config::lang() === 'hi';
        $d = $hi
            ? ['title' => 'ताज़ा और बड़ी ख़बरों की सूचना पाएँ', 'text' => 'ब्रेकिंग न्यूज़ आते ही आपके ब्राउज़र में। कभी भी बंद कर सकते हैं।', 'allow' => 'चालू करें', 'deny' => 'अभी नहीं',
               'on' => 'सूचनाएँ चालू हो गईं', 'off' => 'सूचनाएँ बंद कर दी गईं', 'fail' => 'सूचनाएँ चालू नहीं हो सकीं', 'blocked' => 'इस ब्राउज़र में सूचनाएँ बंद हैं। ब्राउज़र की साइट सेटिंग में अनुमति दें।',
               'toggle_on' => 'सूचनाएँ चालू करें', 'toggle_off' => 'सूचनाएँ बंद करें']
            : ['title' => 'Get breaking news alerts', 'text' => 'Important stories in your browser as they happen. You can turn this off at any time.', 'allow' => 'Turn on', 'deny' => 'Not now',
               'on' => 'Notifications are on', 'off' => 'Notifications are off', 'fail' => 'Notifications could not be turned on', 'blocked' => 'Notifications are blocked for this site. Allow them in your browser\'s site settings.',
               'toggle_on' => 'Turn on notifications', 'toggle_off' => 'Turn off notifications'];
        foreach (['title', 'text', 'allow', 'deny'] as $k) {
            $v = trim(self::get('push_prompt_' . $k));
            if ($v !== '') {
                $d[$k] = $v;
            }
        }
        return $d;
    }

    /** Settings the website script needs (public, no secrets). */
    public static function publicPrompt(): array
    {
        return [
            'enabled'  => self::enabled() && self::bool('push_prompt_enabled'),
            'delay'    => self::int('push_prompt_delay', 0, 600),
            'views'    => self::int('push_prompt_views', 1, 20),
            'position' => isset(self::POSITIONS[self::get('push_prompt_position')]) ? self::get('push_prompt_position') : 'bottom-left',
            'reask'    => self::int('push_prompt_reask', 1, 365),
            'toggle'   => self::enabled() && self::bool('push_footer_toggle'),
            'text'     => self::promptTexts(),
        ];
    }

    /**
     * Validate and store submitted settings. Unknown keys are ignored.
     * @return list<string> errors
     */
    public static function save(array $in): array
    {
        $errors = [];
        $out = [];
        foreach (['push_enabled', 'push_require_approval', 'push_favicon_fallback', 'push_article_image', 'push_prompt_enabled', 'push_footer_toggle'] as $k) {
            if (array_key_exists($k, $in)) {
                $out[$k] = !empty($in[$k]) && $in[$k] !== '0' ? '1' : '0';
            }
        }
        if (isset($in['push_mode'])) {
            $out['push_mode'] = in_array($in['push_mode'], ['all', 'breaking', 'off'], true) ? (string) $in['push_mode'] : 'off';
        }
        foreach (['push_default_title' => 120, 'push_prompt_title' => 120, 'push_prompt_text' => 300, 'push_prompt_allow' => 30, 'push_prompt_deny' => 30] as $k => $max) {
            if (isset($in[$k])) {
                $v = trim(strip_tags((string) $in[$k]));
                if (mb_strlen($v) > $max) {
                    $errors[] = 'Keep “' . $k . '” under ' . $max . ' characters.';
                    continue;
                }
                $out[$k] = $v;
            }
        }
        foreach (['push_default_url', 'push_icon', 'push_icon_fallback', 'push_badge', 'push_image'] as $k) {
            if (isset($in[$k])) {
                $v = trim((string) $in[$k]);
                if ($v !== '' && !Payload::validUrl($v)) {
                    $errors[] = 'Enter a full address (https://…) or a site path (/assets/…) for ' . str_replace(['push_', '_'], ['', ' '], $k) . '.';
                    continue;
                }
                $out[$k] = $v;
            }
        }
        if (isset($in['push_urgency'])) {
            $out['push_urgency'] = isset(self::URGENCY[$in['push_urgency']]) ? (string) $in['push_urgency'] : 'normal';
        }
        if (isset($in['push_lang'])) {
            $l = strtolower(trim((string) $in['push_lang']));
            if ($l !== '' && !preg_match('/^[a-z]{2,3}(-[a-z0-9]{2,8})?$/i', $l)) {
                $errors[] = 'Use a language code such as en, hi or en-IN.';
            } else {
                $out['push_lang'] = $l;
            }
        }
        if (isset($in['push_prompt_position'])) {
            $out['push_prompt_position'] = isset(self::POSITIONS[$in['push_prompt_position']]) ? (string) $in['push_prompt_position'] : 'bottom-left';
        }
        $ints = ['push_ttl' => [60, 2419200], 'push_prompt_delay' => [0, 600], 'push_prompt_views' => [1, 20], 'push_prompt_reask' => [1, 365],
                 'push_rate_per_minute' => [60, 60000], 'push_concurrency' => [1, 50], 'push_retention_logs' => [7, 3650],
                 'push_retention_subs' => [7, 3650], 'push_retention_notifications' => [30, 3650]];
        foreach ($ints as $k => [$min, $max]) {
            if (isset($in[$k])) {
                if (!preg_match('/^\d+$/', trim((string) $in[$k])) || (int) $in[$k] < $min || (int) $in[$k] > $max) {
                    $errors[] = 'Enter a whole number between ' . $min . ' and ' . $max . ' for ' . str_replace(['push_', '_'], ['', ' '], $k) . '.';
                    continue;
                }
                $out[$k] = (string) (int) $in[$k];
            }
        }
        if (isset($in['push_vapid_subject'])) {
            $s = trim((string) $in['push_vapid_subject']);
            if ($s !== '' && !preg_match('#^(mailto:[^@\s]+@[^@\s]+\.[a-z]{2,}|https://[^\s]+)$#i', $s)) {
                $errors[] = 'The contact for push services must be mailto:you@example.com or an https:// address.';
            } else {
                $out['push_vapid_subject'] = $s;
            }
        }
        if ($errors === []) {
            foreach ($out as $k => $v) {
                Settings::set($k, $v);
            }
            if (isset($out['push_mode'])) {
                Settings::set('push_auto', $out['push_mode'] === 'off' ? '0' : '1');   // the earlier switch, kept in sync
            }
        }
        return $errors;
    }
}
