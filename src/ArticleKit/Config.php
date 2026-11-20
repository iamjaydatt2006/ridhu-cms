<?php

declare(strict_types=1);

namespace App\ArticleKit;

use App\Settings;

/**
 * Settings → Article Experience. Each feature has a site setting (settings table, key "ax_<feature>"), and a story may
 * override it ("on" / "off" in article_extras.settings). Effective value:
 *
 *   1. the story's own setting, when it has one
 *   2. the site setting, when it was saved
 *   3. the system default (FEATURES below)
 */
final class Config
{
    /** feature => [label, help, system default] */
    public const FEATURES = [
        'progress'      => ['Reading progress bar', 'A thin bar at the top of the screen that fills as the reader scrolls through the story.', true],
        'reading_time'  => ['Reading time', 'Minutes to read, counted from the story text only (200 words a minute).', true],
        'word_count'    => ['Word count', 'Shown next to the reading time.', false],
        'takeaways'     => ['Key takeaways', 'Up to five points written by the editor, near the top of the story.', true],
        'audio'         => ['Listen to this story', 'A voice installed on the reader\'s device reads the headline, summary and story text aloud (no audio files, no outside service), or an uploaded recording plays.', true],
        'font_controls' => ['Text size buttons (A−, A+)', 'Readers can make the story text larger or smaller; their choice is remembered.', true],
        'share'         => ['Share buttons', 'WhatsApp, X, Telegram, Facebook, LinkedIn, copy link and the phone\'s own share sheet.', true],
        'author_bio'    => ['Author box', 'Photo, role, short biography, expertise and profiles from People & Reporters.', true],
        'corrections'   => ['Corrections & updates log', 'The public list of corrections, clarifications and updates of the story.', true],
        'related'       => ['Related stories', 'More stories from the same section below the article.', true],
        'read_also'     => ['Read Also cards', 'Cards for other stories that editors place between paragraphs.', true],
        'channel'       => ['WhatsApp / Telegram channel box', 'A short invitation to follow the newsroom\'s channels (needs a channel address below).', false],
        'relative_time' => ['Relative times', '“5 minutes ago” for the first 24 hours, then the date. The exact time stays in the page.', true],
        'embed_facade'  => ['Click-to-load videos and posts', 'YouTube, Vimeo, Dailymotion and social posts load only when the reader clicks, so the page stays fast.', true],
    ];

    /** Placements a story (or the site, for all stories) can switch off. */
    public const AD_PLACEMENTS = ['article_top', 'above_title', 'below_title', 'below_image', 'in_article', 'after_article', 'related', 'sidebar_top', 'sidebar_300x250', 'sidebar_bottom'];

    /** Other settings: key => [label, type, default] */
    public const OPTIONS = [
        'ax_channel_whatsapp' => ['WhatsApp Channel address', 'url', ''],
        'ax_channel_telegram' => ['Telegram channel address', 'url', ''],
        'ax_channel_title'    => ['Box title', 'text', 'Get the news on your phone'],
        'ax_channel_text'     => ['Box text', 'text', 'Follow The Ridhu Times for the day\'s important stories. No spam, leave any time.'],
        'ax_channel_wa_label' => ['WhatsApp button', 'text', 'Follow on WhatsApp'],
        'ax_channel_tg_label' => ['Telegram button', 'text', 'Join on Telegram'],
        'ax_channel_position' => ['Position', 'select:after_content|in_content', 'after_content'],
        'ax_channel_after'    => ['In the story: after paragraph', 'int:2:30', '5'],
        'ax_ticker_max_hours' => ['Stories marked “Breaking” leave the ticker after (hours)', 'int:1:168', '24'],
        'ax_ticker_latest'    => ['Without breaking news, show the latest headlines (labelled “Latest”)', 'bool', '1'],
        'ax_ad_off'           => ['Ad placements off on every story', 'list', ''],
    ];

    public const WPM = 200;

    /** Site value of a feature (2, then 3). */
    public static function site(string $feature): bool
    {
        $v = Settings::raw('ax_' . $feature);
        return $v === null ? (bool) (self::FEATURES[$feature][2] ?? false) : $v === '1';
    }

    public static function option(string $key): string
    {
        return (string) (Settings::raw($key) ?? (self::OPTIONS[$key][2] ?? ''));
    }

    /** Effective switches for a story. @param array<string,string> $overrides feature => on|off */
    public static function effective(array $overrides): array
    {
        $out = [];
        foreach (array_keys(self::FEATURES) as $f) {
            $o = $overrides[$f] ?? '';
            $out[$f] = $o === 'on' ? true : ($o === 'off' ? false : self::site($f));
        }
        if ($out['channel'] && self::channelLinks() === []) {
            $out['channel'] = false;                           // no channel address: nothing to show
        }
        return $out;
    }

    /** @return array<string,array{url:string,label:string}> official channel links (validated) */
    public static function channelLinks(): array
    {
        $out = [];
        $wa = self::option('ax_channel_whatsapp');
        if (self::validChannel('whatsapp', $wa)) { $out['whatsapp'] = ['url' => $wa, 'label' => self::option('ax_channel_wa_label')]; }
        $tg = self::option('ax_channel_telegram');
        if (self::validChannel('telegram', $tg)) { $out['telegram'] = ['url' => $tg, 'label' => self::option('ax_channel_tg_label')]; }
        return $out;
    }

    /** Official channel addresses only: https://whatsapp.com/channel/… and https://t.me/… */
    public static function validChannel(string $kind, string $url): bool
    {
        return match ($kind) {
            'whatsapp' => (bool) preg_match('#^https://(www\.)?whatsapp\.com/channel/[A-Za-z0-9]{10,40}/?$#', $url),
            'telegram' => (bool) preg_match('#^https://(t\.me|telegram\.me)/(s/)?[A-Za-z0-9_]{5,32}/?$#', $url),
            default => false,
        };
    }

    /** @return list<string> */
    public static function siteAdsOff(): array
    {
        return array_values(array_intersect(self::AD_PLACEMENTS, explode(',', self::option('ax_ad_off'))));
    }

    /**
     * Save the settings page. Returns errors (nothing saved when there are any).
     * @return list<string>
     */
    public static function save(array $in): array
    {
        $errors = [];
        $pairs = [];
        foreach (array_keys(self::FEATURES) as $f) {
            $pairs['ax_' . $f] = !empty($in['f'][$f]) ? '1' : '0';
        }
        foreach (self::OPTIONS as $k => [$label, $type, $def]) {
            $v = is_string($in[$k] ?? null) ? trim((string) $in[$k]) : '';
            if ($type === 'bool') {
                $pairs[$k] = !empty($in[$k]) ? '1' : '0';
            } elseif ($type === 'list') {
                $pairs[$k] = implode(',', array_values(array_intersect(self::AD_PLACEMENTS, (array) ($in[$k] ?? []))));
            } elseif (str_starts_with($type, 'select:')) {
                $pairs[$k] = in_array($v, explode('|', substr($type, 7)), true) ? $v : $def;
            } elseif (str_starts_with($type, 'int:')) {
                [, $min, $max] = explode(':', $type);
                $pairs[$k] = (string) max((int) $min, min((int) $max, (int) ($v === '' ? $def : $v)));
            } elseif ($type === 'url') {
                if ($v !== '' && !self::validChannel($k === 'ax_channel_whatsapp' ? 'whatsapp' : 'telegram', $v)) {
                    $errors[] = $label . ($k === 'ax_channel_whatsapp' ? ' must be the official channel link: https://whatsapp.com/channel/…' : ' must be the official link: https://t.me/yourchannel');
                }
                $pairs[$k] = $v;
            } else {
                $v = trim(strip_tags($v));
                if (mb_strlen($v) > 160) { $errors[] = $label . ' is too long (160 characters at most).'; }
                $pairs[$k] = $v === '' ? $def : $v;
            }
        }
        if (!empty($in['f']['channel']) && ($pairs['ax_channel_whatsapp'] ?? '') === '' && ($pairs['ax_channel_telegram'] ?? '') === '') {
            $errors[] = 'Add a WhatsApp or Telegram channel address before turning the channel box on.';
        }
        if ($errors === []) {
            Settings::setMany($pairs);
        }
        return $errors;
    }
}
