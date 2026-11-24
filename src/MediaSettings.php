<?php

declare(strict_types=1);

namespace App;

/**
 * Media library options (Admin → Assets → Media Settings), stored in `settings` as media_* keys.
 * Every option has a safe default and a range; values outside the range fall back to it. Changing an
 * option only affects new uploads and jobs started afterwards. Existing files are never rewritten
 * because a setting changed.
 */
final class MediaSettings
{
    /** key => [type, default, min/options, max, label, hint] */
    public const FIELDS = [
        'media_max_upload_mb'    => ['int', '10', 1, 200, 'Maximum upload size (MB)', 'The server limit also applies (see the note below).'],
        'media_max_megapixels'   => ['int', '40', 1, 100, 'Maximum image size (megapixels)', 'Larger images are refused, so decoding them cannot exhaust server memory.'],
        'media_auto_optimize'    => ['bool', '1', null, null, 'Optimise images after upload', 'Makes an optimised copy and the responsive sizes in the background.'],
        'media_auto_webp'        => ['bool', '1', null, null, 'Deliver images as WebP', 'When off, optimised copies keep the original format where the server can encode it.'],
        'media_webp_quality'     => ['int', '82', 40, 100, 'WebP quality', '82 is a good balance. Higher values give larger files.'],
        'media_extra_formats'    => ['bool', '1', null, null, 'Also make AVIF and JPEG / PNG copies', 'After optimising, a full-size AVIF copy (when this server can encode AVIF and it is smaller) and a JPEG copy (PNG for transparent images) for software that cannot show WebP.'],
        'media_avif_quality'     => ['int', '60', 30, 100, 'AVIF quality', 'AVIF looks as good as WebP at lower numbers; 60 is a good balance.'],
        'media_max_width'        => ['int', '2560', 640, 8000, 'Largest delivered width (px)', 'Wider originals are scaled down. Images are never scaled up.'],
        'media_size_thumb'       => ['int', '320', 80, 800, 'Thumbnail width (px)', ''],
        'media_size_small'       => ['int', '480', 160, 1200, 'Small width (px)', ''],
        'media_size_medium'      => ['int', '800', 320, 2000, 'Medium width (px)', ''],
        'media_size_large'       => ['int', '1200', 640, 4000, 'Large width (px)', ''],
        'media_trash_hours'      => ['int', '24', 1, 720, 'Keep originals and deleted files in Trash for (hours)', 'After this, the cleanup job deletes them permanently, unless something still uses them.'],
        'media_keep_originals'   => ['bool', '1', null, null, 'Move originals to Trash after optimisation', 'When off, originals stay next to the optimised copy and are never deleted automatically.'],
        'media_cleanup_minutes'  => ['int', '60', 5, 1440, 'Run the cleanup at most every (minutes)', 'Cron (tools/cron.php) runs it; page requests also run it when cron is missing.'],
        'media_allow_svg'        => ['bool', '0', null, null, 'Allow SVG uploads', 'SVG files are cleaned (scripts, event handlers, external references removed) before they are stored.'],
        'media_allow_avif'       => ['bool', '1', null, null, 'Allow AVIF uploads', ''],
        'media_allow_video'      => ['bool', '0', null, null, 'Allow MP4 / WebM / Ogg video uploads', 'Web story videos have their own upload with stricter checks.'],
        'media_allow_docs'       => ['bool', '0', null, null, 'Allow PDF uploads', ''],
        'media_wm_enabled'       => ['bool', '0', null, null, 'Watermark new images', 'Off by default. Applied to the optimised copy and the responsive sizes; the original upload is never changed. Turn it off and re-optimise to remove it.'],
        'media_wm_image'         => ['enum', 'site_logo', ['none', 'site_logo', 'light_logo'], null, 'Watermark image', 'Your own logo from Settings (the light version suits dark photos).'],
        'media_wm_text'          => ['text', '', 0, 80, 'Watermark text', 'Optional, e.g. © Your Name. Drawn only where the server has a text renderer and a font (see the status above).'],
        'media_wm_position'      => ['enum', 'bottom-right', ['bottom-right', 'bottom-left', 'top-right', 'top-left', 'center'], null, 'Position', ''],
        'media_wm_opacity'       => ['int', '60', 10, 100, 'Opacity (%)', ''],
        'media_wm_size'          => ['int', '18', 5, 60, 'Size (% of the image width)', ''],
        'media_wm_min_width'     => ['int', '480', 100, 4000, 'Only on images at least this wide (px)', 'Thumbnails and small sizes stay clean.'],
        'media_wm_video'         => ['bool', '0', null, null, 'Watermark web story videos too', 'Re-encodes each uploaded video with ffmpeg (slower uploads). When it fails the video is kept without a watermark.'],
        'media_gallery_status'   => ['enum', 'draft', ['draft', 'public', 'private'], null, 'New gallery status', ''],
        'media_gallery_layout'   => ['enum', 'grid', ['grid', 'masonry', 'carousel'], null, 'New gallery layout', ''],
        'media_default_credit'   => ['text', '', 0, 160, 'Default credit line', 'Filled in on new uploads only. Leave empty when it differs per image.'],
        'media_default_license'  => ['enum', '', ['', 'all-rights-reserved', 'cc-by', 'cc-by-sa', 'cc-by-nd', 'cc-by-nc', 'cc0', 'public-domain', 'editorial', 'licensed', 'other'], null, 'Default licence', 'Leave on “Unknown” unless every upload has the same licence.'],
    ];

    public const LICENSES = [
        '' => 'Unknown', 'all-rights-reserved' => 'All rights reserved', 'cc-by' => 'CC BY 4.0', 'cc-by-sa' => 'CC BY-SA 4.0',
        'cc-by-nd' => 'CC BY-ND 4.0', 'cc-by-nc' => 'CC BY-NC 4.0', 'cc0' => 'CC0 (no rights reserved)', 'public-domain' => 'Public domain',
        'editorial' => 'Editorial use only', 'licensed' => 'Licensed (agency / stock)', 'other' => 'Other',
    ];

    public static function get(string $key): string
    {
        $f = self::FIELDS[$key] ?? null;
        if ($f === null) {
            return '';
        }
        $v = Settings::raw($key);
        return $v === null ? $f[1] : self::clean($key, $v);
    }

    public static function int(string $key): int
    {
        return (int) self::get($key);
    }

    public static function on(string $key): bool
    {
        return self::get($key) === '1';
    }

    /** Normalise one submitted value; out-of-range values become the default. */
    public static function clean(string $key, string $v): string
    {
        [$type, $def, $a, $b] = self::FIELDS[$key];
        $v = trim($v);
        return match ($type) {
            'int'  => (preg_match('/^\d+$/', $v) && (int) $v >= $a && (int) $v <= $b) ? (string) (int) $v : $def,
            'bool' => $v === '1' ? '1' : '0',
            'enum' => in_array($v, $a, true) ? $v : $def,
            default => mb_substr(strip_tags($v), 0, (int) $b),
        };
    }

    /** Save the posted form. @return list<string> fields that were reset to their default */
    public static function save(array $post): array
    {
        $reset = [];
        $pairs = [];
        foreach (self::FIELDS as $k => $f) {
            $raw = $f[0] === 'bool' ? (isset($post[$k]) ? '1' : '0') : (string) ($post[$k] ?? $f[1]);
            $v = self::clean($k, $raw);
            if ($f[0] === 'int' && trim($raw) !== $v) {
                $reset[] = $f[4];
            }
            $pairs[$k] = $v;
        }
        // derivative widths must grow: thumb < small < medium < large
        $order = ['media_size_thumb', 'media_size_small', 'media_size_medium', 'media_size_large'];
        for ($i = 1; $i < 4; $i++) {
            if ((int) $pairs[$order[$i]] <= (int) $pairs[$order[$i - 1]]) {
                $pairs[$order[$i]] = self::FIELDS[$order[$i]][1];
                if ((int) $pairs[$order[$i]] <= (int) $pairs[$order[$i - 1]]) {
                    $pairs[$order[$i]] = (string) ((int) $pairs[$order[$i - 1]] + 160);
                }
                $reset[] = self::FIELDS[$order[$i]][4];
            }
        }
        foreach ($pairs as $k => $v) {
            Settings::set($k, $v);
        }
        return array_values(array_unique($reset));
    }

    /** Derivative kind => target width. */
    public static function sizes(): array
    {
        return ['thumb' => self::int('media_size_thumb'), 'small' => self::int('media_size_small'),
                'medium' => self::int('media_size_medium'), 'large' => self::int('media_size_large')];
    }

    /** Effective upload limit in bytes: the setting, capped by PHP's upload_max_filesize and post_max_size. */
    public static function maxBytes(): int
    {
        return min(self::int('media_max_upload_mb') * 1048576, self::iniBytes((string) ini_get('upload_max_filesize')), self::iniBytes((string) ini_get('post_max_size')));
    }

    public static function serverLimitBytes(): int
    {
        return min(self::iniBytes((string) ini_get('upload_max_filesize')), self::iniBytes((string) ini_get('post_max_size')));
    }

    public static function iniBytes(string $v): int
    {
        $n = (int) $v;
        return match (strtolower(substr(trim($v), -1))) { 'g' => $n * 1073741824, 'm' => $n * 1048576, 'k' => $n * 1024, default => $n ?: PHP_INT_MAX };
    }

    public static function trashHours(): int
    {
        return self::int('media_trash_hours');
    }
}
