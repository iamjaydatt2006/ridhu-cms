<?php

declare(strict_types=1);

namespace App;

/**
 * Optional watermark for delivered images and web story videos (Admin → Assets → Media Settings → Watermark).
 *
 * Off by default. Uses the site's own logo from Settings (normal or light version) and/or a short text, so no
 * brand is built into the CMS. It is applied while rendering the optimised copy and the responsive sizes; the
 * original upload is never modified. The layout (pixel boxes) is computed here once and drawn by whichever
 * image engine renders the file. Text needs a text renderer and a font on the server: when there is none, the
 * text is left out and Media Settings says so.
 */
final class Watermark
{
    /** Common system fonts, checked in order (the CMS ships none). */
    private const FONTS = [
        '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf', '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
        '/usr/share/fonts/truetype/liberation/LiberationSans-Bold.ttf', '/usr/share/fonts/truetype/liberation2/LiberationSans-Bold.ttf',
        '/usr/share/fonts/truetype/noto/NotoSans-Bold.ttf', '/usr/share/fonts/truetype/noto/NotoSans-Regular.ttf',
        '/usr/share/fonts/truetype/freefont/FreeSansBold.ttf', '/usr/share/fonts/dejavu/DejaVuSans-Bold.ttf',
        '/usr/share/fonts/TTF/DejaVuSans-Bold.ttf', '/Library/Fonts/Arial.ttf', '/System/Library/Fonts/Supplemental/Arial.ttf',
    ];

    public static function enabled(): bool
    {
        return MediaSettings::on('media_wm_enabled') && (self::logoFile() !== '' || self::text() !== '');
    }

    public static function text(): string
    {
        return trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', MediaSettings::get('media_wm_text')));
    }

    /** Local file of the chosen logo ('' for none, or when it is not a local image). */
    public static function logoFile(): string
    {
        $choice = MediaSettings::get('media_wm_image');
        if ($choice === 'none') {
            return '';
        }
        $url = site_logo($choice === 'light_logo');
        $path = (string) parse_url($url, PHP_URL_PATH);
        if ($path === '' || !str_starts_with($path, '/assets/')) {
            return '';
        }
        $real = realpath(APP_ROOT . $path);
        $root = realpath(APP_ROOT . '/assets');
        if ($real === false || $root === false || !str_starts_with($real, $root . '/') || !preg_match('/\.(png|webp|jpe?g|gif)$/i', $real)) {
            return '';
        }
        return $real;
    }

    public static function font(): string
    {
        foreach (self::FONTS as $f) {
            if (is_file($f) && is_readable($f)) {
                return $f;
            }
        }
        return '';
    }

    /**
     * The watermark for an output image of $w × $h pixels, or null when none applies (off, nothing configured,
     * or the image is narrower than the minimum width).
     * @return array{logo:string,lx:int,ly:int,lw:int,lh:int,text:string,font:string,fs:int,tx:string,ty:int,opacity:float}|null
     */
    public static function layout(int $w, int $h): ?array
    {
        if (!self::enabled() || $w < MediaSettings::int('media_wm_min_width')) {
            return null;
        }
        $pos = MediaSettings::get('media_wm_position');
        $m = max(4, (int) round($w * 0.03));                    // margin from the edges
        $logo = self::logoFile();
        [$lw, $lh] = [0, 0];
        if ($logo !== '' && ($d = @getimagesize($logo)) && $d[0] > 0) {
            $lw = max(16, (int) round($w * MediaSettings::int('media_wm_size') / 100));
            $lh = max(4, (int) round($lw * $d[1] / $d[0]));
            if ($lh > $h * 0.4) { $lh = (int) round($h * 0.4); $lw = (int) round($lh * $d[0] / $d[1]); }
        } else {
            $logo = '';
        }
        $text = self::text();
        $font = self::font();
        $fs = max(10, (int) round($w * MediaSettings::int('media_wm_size') / 100 * 0.16));
        $th = $text !== '' ? (int) round($fs * 1.3) : 0;
        $gap = $logo !== '' && $th > 0 ? (int) round($fs * 0.4) : 0;
        $block = $lh + $gap + $th;                               // logo, then the text under it
        $top = match (true) {
            str_starts_with($pos, 'top') => $m,
            $pos === 'center' => (int) round(($h - $block) / 2),
            default => $h - $m - $block,
        };
        $side = str_ends_with($pos, 'left') ? 'left' : (str_ends_with($pos, 'right') ? 'right' : 'center');
        $lx = match ($side) { 'left' => $m, 'right' => $w - $m - $lw, default => (int) round(($w - $lw) / 2) };
        return [
            'logo' => $logo, 'lx' => $lx, 'ly' => $top, 'lw' => $lw, 'lh' => $lh,
            'text' => $text, 'font' => $font, 'fs' => $fs, 'tx' => $side, 'tm' => $m, 'ty' => $top + $lh + $gap,
            'opacity' => max(0.1, min(1.0, MediaSettings::int('media_wm_opacity') / 100)),
        ];
    }

    /** What this server can draw, for Media Settings. @return array{logo:bool,text:bool,video:bool,note:string} */
    public static function capabilities(): array
    {
        $c = ImageEngine::caps();
        $font = self::font();
        $ffText = $c['ffmpeg']['path'] !== '' && self::ffmpegHas('drawtext') && $font !== '';
        $imText = $c['imagick']['write'] !== [];
        $gdText = $c['gd']['write'] !== [] && function_exists('imagettftext') && !empty(gd_info()['FreeType Support']) && $font !== '';
        $video = $c['ffmpeg']['path'] !== '' && self::ffmpegHas('overlay');
        $notes = [];
        if (!$ffText && !$imText && !$gdText) {
            $notes[] = 'text cannot be drawn here (' . ($font === '' ? 'no font found' : 'no engine with a text renderer') . ')';
        } elseif ($c['imagick']['write'] === [] && !$gdText && $ffText) {
            $notes[] = 'text is drawn when ffmpeg renders the image';
        }
        return ['logo' => true, 'text' => $ffText || $imText || $gdText, 'video' => $video, 'note' => implode('; ', $notes)];
    }

    private static function ffmpegHas(string $filter): bool
    {
        static $list = null;
        $ff = ImageEngine::caps()['ffmpeg']['path'];
        if ($ff === '') {
            return false;
        }
        $list ??= (string) (ImageEngine::run([$ff, '-hide_banner', '-filters'], 15)[1] ?? '');
        return (bool) preg_match('/^\s*\S+\s+' . preg_quote($filter, '/') . '\s/m', $list);
    }

    /**
     * ffmpeg filter graph that draws the watermark on [$in] and labels the result [$out]. The logo is input #$logoInput.
     * Text goes through a temporary text file (no escaping problems); the caller deletes $tmpFiles.
     * @param list<string> $tmpFiles
     */
    public static function ffmpegGraph(array $wm, string $in, string $out, int $logoInput, array &$tmpFiles): string
    {
        $g = [];
        $cur = $in;
        if ($wm['logo'] !== '') {
            $g[] = sprintf('[%d:v]scale=%d:%d,format=rgba,colorchannelmixer=aa=%.2f[wmlogo]', $logoInput, $wm['lw'], $wm['lh'], $wm['opacity']);
            $g[] = sprintf('[%s][wmlogo]overlay=%d:%d:format=auto[wmbase]', $cur, $wm['lx'], $wm['ly']);
            $cur = 'wmbase';
        }
        if ($wm['text'] !== '' && $wm['font'] !== '' && self::ffmpegHas('drawtext')) {
            $tf = tempnam(sys_get_temp_dir(), 'wmt');
            file_put_contents($tf, $wm['text']);
            $tmpFiles[] = $tf;
            $x = match ($wm['tx']) { 'left' => (string) $wm['tm'], 'right' => 'w-tw-' . $wm['tm'], default => '(w-tw)/2' };
            $esc = static fn (string $p): string => str_replace(['\\', ':', "'"], ['\\\\', '\\:', "\\'"], $p);
            $g[] = sprintf("[%s]drawtext=fontfile='%s':textfile='%s':expansion=none:fontsize=%d:fontcolor=white@%.2f:shadowcolor=black@%.2f:shadowx=1:shadowy=1:x=%s:y=%d[%s]",
                $cur, $esc($wm['font']), $esc($tf), $wm['fs'], $wm['opacity'], $wm['opacity'] * 0.6, $x, $wm['ty'], $out);
        } else {
            $g[] = '[' . $cur . ']null[' . $out . ']';
        }
        return implode(';', $g);
    }
}
