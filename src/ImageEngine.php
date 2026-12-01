<?php

declare(strict_types=1);

namespace App;

/**
 * Image reading, transforming and encoding for the media library.
 *
 * Three back ends, tried in this order for every job: Imagick, GD, ffmpeg (CLI, no shell). Each one is
 * used only for the formats it can really read and write on this server; caps() reports exactly that,
 * and when no back end can produce a format, render() fails with a clear message instead of
 * pretending. Output files are written to a temporary name, verified (decodable, expected format and
 * dimensions) and only then renamed into place, so a failed run never leaves a broken file behind.
 *
 * Operations, applied in this order: EXIF orientation → rotate (90° steps, clockwise) → flip → crop
 * (in the rotated image's coordinates) → resize (never larger than the source). Delivery metadata
 * (EXIF, XMP, GPS) is not copied into outputs.
 */
final class ImageEngine
{
    /** short format => MIME */
    public const MIME = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp',
                         'avif' => 'image/avif', 'svg' => 'image/svg+xml'];

    private const RASTER = ['jpg', 'png', 'gif', 'webp', 'avif'];

    /** EXIF fields kept in the database (camera and rights information). GPS position is never stored. */
    private const EXIF_KEEP = ['Make', 'Model', 'LensModel', 'DateTimeOriginal', 'ExposureTime', 'FNumber', 'ISOSpeedRatings',
                               'FocalLength', 'Flash', 'Software', 'Artist', 'Copyright', 'ImageDescription', 'Orientation'];

    private static ?array $caps = null;

    /** Back ends to treat as missing (tests only, e.g. ['imagick', 'gd']); call reset() after changing it. @var list<string> */
    public static array $disabled = [];

    /** Forget the detected capabilities (after installing a library, or in tests). */
    public static function reset(): void
    {
        self::$caps = null;
    }

    // ------------------------------------------------------------------ capabilities

    /** A program installed on the system; for ffmpeg / ffprobe also the copy installed by the CMS (FfmpegInstaller). */
    public static function bin(string $name): string
    {
        foreach (['/usr/bin/', '/usr/local/bin/', '/opt/homebrew/bin/'] as $d) {
            if (is_file($d . $name) && is_executable($d . $name)) {
                return $d . $name;
            }
        }
        return in_array($name, ['ffmpeg', 'ffprobe'], true) ? FfmpegInstaller::path($name) : '';
    }

    /**
     * What each back end can read and write here.
     * @return array{imagick:array{read:list<string>,write:list<string>},gd:array{read:list<string>,write:list<string>},ffmpeg:array{read:list<string>,write:list<string>,path:string},exif:bool}
     */
    public static function caps(): array
    {
        if (self::$caps !== null) {
            return self::$caps;
        }
        $c = ['imagick' => ['read' => [], 'write' => []], 'gd' => ['read' => [], 'write' => []],
              'ffmpeg' => ['read' => [], 'write' => [], 'path' => ''], 'exif' => function_exists('exif_read_data')];
        $off = static fn (string $e): bool => in_array($e, self::$disabled, true);
        if (!$off('imagick') && extension_loaded('imagick') && class_exists('\Imagick')) {
            foreach (['jpg' => 'JPEG', 'png' => 'PNG', 'gif' => 'GIF', 'webp' => 'WEBP', 'avif' => 'AVIF'] as $f => $name) {
                if (\Imagick::queryFormats($name) !== []) {
                    $c['imagick']['read'][] = $f;
                    $c['imagick']['write'][] = $f;
                }
            }
        }
        if (!$off('gd') && function_exists('gd_info')) {
            $g = gd_info();
            $map = ['jpg' => ['JPEG Support', 'imagecreatefromjpeg', 'imagejpeg'], 'png' => ['PNG Support', 'imagecreatefrompng', 'imagepng'],
                    'gif' => ['GIF Read Support', 'imagecreatefromgif', 'imagegif'], 'webp' => ['WebP Support', 'imagecreatefromwebp', 'imagewebp'],
                    'avif' => ['AVIF Support', 'imagecreatefromavif', 'imageavif']];
            foreach ($map as $f => [$flag, $in, $out]) {
                if (!empty($g[$flag]) && function_exists($in)) {
                    $c['gd']['read'][] = $f;
                }
                if (!empty($g[$flag]) && function_exists($out)) {
                    $c['gd']['write'][] = $f;
                }
            }
        }
        $ff = $off('ffmpeg') ? '' : self::bin('ffmpeg');
        if ($ff !== '' && function_exists('proc_open')) {
            $cacheFile = APP_ROOT . '/storage/cache/media-ffmpeg-caps.json';
            $cached = is_file($cacheFile) ? json_decode((string) file_get_contents($cacheFile), true) : null;
            if (!is_array($cached) || ($cached['mtime'] ?? 0) !== @filemtime($ff) || ($cached['at'] ?? 0) < time() - 86400) {
                [, $enc] = self::run([$ff, '-hide_banner', '-encoders'], 15);
                [, $dec] = self::run([$ff, '-hide_banner', '-decoders'], 15);
                $has = static fn (string $list, string $name): bool => (bool) preg_match('/^\s*V\S*\s+' . preg_quote($name, '/') . '\s/m', $list);
                $read = [];
                foreach (['jpg' => 'mjpeg', 'png' => 'png', 'gif' => 'gif', 'webp' => 'webp'] as $f => $d) {
                    if ($has($dec, $d)) { $read[] = $f; }
                }
                if ($has($dec, 'libdav1d') || $has($dec, 'libaom-av1') || $has($dec, 'av1')) { $read[] = 'avif'; }
                $write = [];
                if ($has($enc, 'libwebp')) { $write[] = 'webp'; }
                if ($has($enc, 'libaom-av1')) { $write[] = 'avif'; }
                if ($has($enc, 'mjpeg')) { $write[] = 'jpg'; }
                if ($has($enc, 'png')) { $write[] = 'png'; }
                $cached = ['mtime' => @filemtime($ff), 'at' => time(), 'read' => $read, 'write' => $write];
                @file_put_contents($cacheFile, json_encode($cached));
            }
            $c['ffmpeg'] = ['read' => (array) $cached['read'], 'write' => (array) $cached['write'], 'path' => $ff];
        }
        return self::$caps = $c;
    }

    /** The first back end that can read $in and write $out, or '' when none can. */
    public static function engineFor(string $in, string $out): string
    {
        $c = self::caps();
        foreach (['imagick', 'gd', 'ffmpeg'] as $e) {
            if (in_array($in, $c[$e]['read'], true) && in_array($out, $c[$e]['write'], true)) {
                return $e;
            }
        }
        return '';
    }

    public static function canWrite(string $fmt): bool
    {
        $c = self::caps();
        return in_array($fmt, $c['imagick']['write'], true) || in_array($fmt, $c['gd']['write'], true) || in_array($fmt, $c['ffmpeg']['write'], true);
    }

    /** One line for admins, e.g. "ffmpeg (WebP, AVIF, JPEG, PNG)". */
    public static function describe(): string
    {
        $out = [];
        foreach (['imagick' => 'Imagick', 'gd' => 'GD', 'ffmpeg' => 'ffmpeg'] as $k => $label) {
            $w = self::caps()[$k]['write'];
            if ($w !== []) {
                $out[] = $label . ' (writes ' . strtoupper(implode(', ', $w)) . ')';
            }
        }
        return $out !== [] ? implode('; ', $out) : 'none: images are stored as uploaded';
    }

    /**
     * What the PHP that is running this request can really do with images, for the diagnostics pages.
     * Read from the live process (not from a PHP binary on the PATH), so the web server's own runtime is reported.
     * @return array<string,mixed>
     */
    public static function environment(): array
    {
        $c = self::caps();
        $extDir = (string) ini_get('extension_dir');
        $static = !is_dir($extDir);   // no extension folder (e.g. a static PHP build): extensions such as Imagick cannot be loaded
        $imagickExt = !in_array('imagick', self::$disabled, true) && extension_loaded('imagick') && class_exists('\Imagick');
        $imVersion = '';
        if ($imagickExt) {
            $v = \Imagick::getVersion();
            $imVersion = (string) preg_replace('/^ImageMagick\s+(\S+).*/', '$1', (string) ($v['versionString'] ?? ''));
        }
        $magickBin = self::bin('magick') ?: self::bin('convert');
        $gd = !in_array('gd', self::$disabled, true) && function_exists('gd_info') ? gd_info() : null;
        $writes = static fn (string $f): string => self::engineFor('jpg', $f) ?: self::engineFor('png', $f);
        $photo = self::engineFor('jpg', 'webp') ?: self::engineFor('jpg', 'jpg');   // the engine that processes uploaded photos
        $any = $c['imagick']['write'] !== [] || $c['gd']['write'] !== [] || $c['ffmpeg']['write'] !== [];
        $active = $photo !== '' ? $photo : ($c['imagick']['write'] !== [] ? 'imagick' : ($c['gd']['write'] !== [] ? 'gd' : ($c['ffmpeg']['write'] !== [] ? 'ffmpeg' : '')));
        $os = is_readable('/etc/os-release') ? (parse_ini_file('/etc/os-release') ?: []) : [];
        $family = match (true) {
            in_array($os['ID'] ?? '', ['ubuntu', 'debian'], true) || str_contains((string) ($os['ID_LIKE'] ?? ''), 'debian') => 'debian',
            in_array($os['ID'] ?? '', ['rhel', 'centos', 'rocky', 'almalinux', 'fedora'], true) || str_contains((string) ($os['ID_LIKE'] ?? ''), 'rhel') => 'rhel',
            PHP_OS_FAMILY === 'Darwin' => 'mac',
            default => 'other',
        };
        $sapi = PHP_SAPI;
        $restart = match (true) {
            $sapi === 'fpm-fcgi' => 'sudo systemctl restart php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '-fpm',
            str_starts_with($sapi, 'apache') => 'sudo systemctl restart apache2',
            $sapi === 'cli-server' => 'Stop and start the PHP built-in server (php -S).',
            default => 'Restart the web server or PHP service that runs this site.',
        };
        $ver = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
        $install = match ($family) {
            'debian' => ['imagick' => "sudo apt update\nsudo apt install imagemagick php-imagick    # or php{$ver}-imagick for PHP {$ver} specifically", 'gd' => "sudo apt install php-gd    # or php{$ver}-gd", 'ffmpeg' => 'sudo apt install ffmpeg'],
            'rhel'   => ['imagick' => "sudo dnf install ImageMagick php-pecl-imagick", 'gd' => 'sudo dnf install php-gd', 'ffmpeg' => 'sudo dnf install ffmpeg'],
            'mac'    => ['imagick' => "brew install imagemagick\npecl install imagick", 'gd' => 'brew reinstall php (GD is included)', 'ffmpeg' => 'brew install ffmpeg'],
            default  => ['imagick' => 'Install ImageMagick and the PHP imagick extension with your system package manager.', 'gd' => 'Install the PHP gd extension.', 'ffmpeg' => 'Install ffmpeg.'],
        };
        $recommend = [];
        if (!$imagickExt) {
            $recommend[] = $static
                ? 'The PHP running this site (' . PHP_BINARY . ') has no extension folder (' . $extDir . '), so it cannot load extensions and Imagick cannot be added to it. To use Imagick, run the site on a PHP build that loads extensions (for example PHP-FPM from your system packages, with the imagick extension installed for it). Until then the fallback engine is used.'
                : 'Install the Imagick extension for the PHP that runs this site (PHP ' . PHP_VERSION . ', ' . $sapi . '), then restart it.';
        }
        if ($gd !== null && (empty($gd['JPEG Support']) || empty($gd['WebP Support']))) {
            $recommend[] = 'GD on this server has no ' . implode(' / ', array_keys(array_filter(['JPEG' => empty($gd['JPEG Support']), 'WebP' => empty($gd['WebP Support'])]))) . ' support, so it cannot process photos in those formats on its own.';
        }
        if (!$any) {
            $recommend[] = 'No image library can process images: uploads are stored and served as uploaded, without resizing or WebP copies.';
        }
        return [
            'php' => PHP_VERSION, 'sapi' => $sapi, 'binary' => PHP_BINARY, 'ini' => (string) (php_ini_loaded_file() ?: ''),
            'loadable' => !$static, 'extension_dir' => $extDir, 'os' => (string) ($os['PRETTY_NAME'] ?? PHP_OS), 'family' => $family,
            'imagick' => $imagickExt, 'imagick_version' => $imVersion, 'imagemagick' => $imagickExt ? ($imVersion !== '' ? 'library ' . $imVersion : 'library') : ($magickBin !== '' ? 'command line only (' . $magickBin . ')' : ''),
            'gd' => $gd !== null, 'gd_version' => (string) ($gd['GD Version'] ?? ''), 'gd_formats' => $c['gd'],
            'ffmpeg' => $c['ffmpeg']['path'], 'active' => $active, 'photo_engine' => $photo,
            'webp' => $writes('webp'), 'avif' => $writes('avif'), 'any' => $any,
            'restart' => $restart, 'install' => $install, 'recommend' => $recommend,
        ];
    }

    // ------------------------------------------------------------------ inspection

    /**
     * Is a raster file complete and decodable? The header alone (probe) can be intact in a file that was cut off
     * during a transfer, so this checks the end of the file for the format's closing structure and, for JPEG and
     * PNG files up to 12 megapixels, decodes them with GD and treats a decoder warning ("premature end") as damage.
     * @return string|null what is wrong, null when the file is sound (or the format has no check here)
     */
    public static function integrity(string $path, string $format, int $width = 0, int $height = 0): ?string
    {
        $size = (int) @filesize($path);
        if ($size < 16) {
            return 'the file is too small to be an image';
        }
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            return 'the file cannot be read';
        }
        $tailLen = min($size, 65536);
        fseek($fh, $size - $tailLen);
        $tail = (string) fread($fh, $tailLen);
        rewind($fh);
        $head = (string) fread($fh, 32);
        fclose($fh);
        $bad = match ($format) {
            // JPEG ends with EOI (FFD9); some cameras append a few bytes after it, so it is searched in the last 64 KB
            'jpg' => !str_contains($tail, "\xFF\xD9") ? 'the JPEG data ends early (no end-of-image marker)' : null,
            'png' => !str_contains(substr($tail, -64), 'IEND') ? 'the PNG data ends early (no IEND chunk)' : null,
            'gif' => !str_contains(substr($tail, -64), ';') ? 'the GIF data ends early (no trailer)' : null,
            // RIFF size field = file size - 8 (a file may be padded by one byte)
            'webp' => (($riff = unpack('V', substr($head, 4, 4))[1] ?? 0) + 8 > $size) ? 'the WebP file is shorter than its header says (' . ($riff + 8) . ' bytes expected, ' . $size . ' received)' : null,
            'avif' => substr($head, 4, 4) !== 'ftyp' ? 'the AVIF file has no file-type box' : null,
            default => null,
        };
        if ($bad !== null || !in_array($format, ['jpg', 'png'], true) || $width * $height > 12_000_000 || !function_exists('imagecreatefromstring')) {
            return $bad;
        }
        $warn = null;
        set_error_handler(static function (int $no, string $msg) use (&$warn): bool { $warn = $msg; return true; });
        try {
            $im = $format === 'jpg' ? (function_exists('imagecreatefromjpeg') ? imagecreatefromjpeg($path) : null) : (function_exists('imagecreatefrompng') ? imagecreatefrompng($path) : null);
        } catch (\Throwable $e) {
            $im = false;
            $warn = $e->getMessage();
        } finally {
            restore_error_handler();
        }
        if ($im === null) {
            return null;                                              // GD cannot read this format here: header checks only
        }
        if ($im === false) {
            return 'the image data cannot be decoded' . ($warn ? ' (' . trim((string) preg_replace('/^.*?:\s*/', '', $warn)) . ')' : '');
        }
        unset($im);
        if ($warn !== null && preg_match('/premature end|corrupt|truncat|bad huffman|crc error|invalid/i', $warn)) {
            return 'the image data is damaged (' . trim((string) preg_replace('/^.*?:\s*/', '', $warn)) . ')';
        }
        return null;
    }

    /**
     * Read what a file really is from its bytes.
     * @return array{format:string,mime:string,width:int,height:int,orientation:int,animated:bool,has_alpha:?bool,color_profile:?string,exif:array<string,string>}|null
     */
    public static function probe(string $path): ?array
    {
        if (!is_file($path) || filesize($path) === 0) {
            return null;
        }
        $head = (string) file_get_contents($path, false, null, 0, 1024);
        $mime = function_exists('finfo_open') ? (string) finfo_file(finfo_open(FILEINFO_MIME_TYPE), $path) : '';
        // A raster file is recognised by its signature first. Scanning the first kilobyte for "<svg" alone mistook any
        // PNG, JPEG or WebP whose metadata (XMP, a text chunk, an editor's comment) mentions an <svg> for a vector file.
        $isRaster = str_starts_with($head, "\x89PNG\r\n\x1a\n") || str_starts_with($head, "\xFF\xD8\xFF") || str_starts_with($head, 'GIF8')
            || (str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP') || in_array(substr($head, 4, 8), ['ftypavif', 'ftypavis'], true);
        // An SVG is text: an optional BOM, XML declaration, comments and doctype, then the <svg> element.
        $looksSvg = preg_match('/\A(?:\xEF\xBB\xBF)?\s*(?:<\?xml[^>]*\?>\s*)?(?:<!--.*?-->\s*)*(?:<!DOCTYPE[^>]*(?:\[.*?\])?>\s*)?(?:<!--.*?-->\s*)*<svg[\s>]/is', $head) === 1;
        if (!$isRaster && ($looksSvg || $mime === 'image/svg+xml')) {
            $dims = SvgSanitizer::dimensions((string) file_get_contents($path));
            return ['format' => 'svg', 'mime' => 'image/svg+xml', 'width' => $dims[0], 'height' => $dims[1], 'orientation' => 1,
                    'animated' => false, 'has_alpha' => true, 'color_profile' => null, 'exif' => []];
        }
        $fmt = '';
        $w = $h = 0;
        $info = @getimagesize($path);
        if ($info !== false) {
            $fmt = match ((int) $info[2]) {
                IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp',
                defined('IMAGETYPE_AVIF') ? IMAGETYPE_AVIF : -1 => 'avif', default => '',
            };
            [$w, $h] = [(int) $info[0], (int) $info[1]];
        }
        if ($fmt === '' && in_array(substr($head, 4, 8), ['ftypavif', 'ftypavis'], true)) {
            $fmt = 'avif';
        }
        if ($fmt === '' || !in_array($fmt, self::RASTER, true)) {
            return null;
        }
        // PNG: the header chunk must be intact (length 13 and a matching CRC), so random bytes behind a PNG signature are refused
        if ($fmt === 'png' && (substr($head, 8, 8) !== "\0\0\0\x0DIHDR" || strlen($head) < 33
                || unpack('N', substr($head, 29, 4))[1] !== crc32(substr($head, 12, 17)))) {
            return null;
        }
        if (($w < 1 || $h < 1) && ($p = self::bin('ffprobe')) !== '') {
            [$code, $json] = self::run([$p, '-v', 'error', '-select_streams', 'v:0', '-show_entries', 'stream=width,height', '-of', 'json', $path], 20);
            $s = $code === 0 ? (json_decode($json, true)['streams'][0] ?? []) : [];
            [$w, $h] = [(int) ($s['width'] ?? 0), (int) ($s['height'] ?? 0)];
        }
        if ($w < 1 || $h < 1) {
            return null;
        }
        // the bytes must agree with the detected type (finfo knows these formats)
        if ($mime !== '' && $mime !== 'application/octet-stream' && $mime !== self::MIME[$fmt]) {
            return null;
        }
        $bytes = (string) file_get_contents($path, false, null, 0, 262144);
        $exif = [];
        $orientation = 1;
        if ($fmt === 'jpg' && function_exists('exif_read_data')) {
            $raw = @exif_read_data($path, 'IFD0,EXIF', false);
            if (is_array($raw)) {
                foreach (self::EXIF_KEEP as $k) {
                    if (isset($raw[$k]) && is_scalar($raw[$k]) && trim((string) $raw[$k]) !== '') {
                        $exif[$k] = mb_substr(rtrim(trim((string) preg_replace('/[\x00-\x1F\x7F]/', '', (string) $raw[$k])), ', '), 0, 200);
                    }
                }
                $orientation = max(1, min(8, (int) ($raw['Orientation'] ?? 1)));
            }
        }
        return [
            'format' => $fmt, 'mime' => self::MIME[$fmt], 'width' => $w, 'height' => $h, 'orientation' => $orientation,
            'animated' => self::isAnimated($fmt, $path, $bytes), 'has_alpha' => self::hasAlpha($fmt, $bytes),
            'color_profile' => self::iccName($fmt, $bytes), 'exif' => $exif,
        ];
    }

    private static function isAnimated(string $fmt, string $path, string $bytes): bool
    {
        return match ($fmt) {
            'gif'  => substr_count((string) file_get_contents($path), "\x21\xF9\x04") > 1,
            'webp' => str_contains(substr($bytes, 0, 64), 'ANIM') || (str_contains(substr($bytes, 12, 4), 'VP8X') && (ord($bytes[20] ?? "\0") & 0x02) === 0x02),
            'png'  => str_contains($bytes, 'acTL'),
            default => false,
        };
    }

    private static function hasAlpha(string $fmt, string $bytes): ?bool
    {
        return match ($fmt) {
            'jpg'  => false,
            'png'  => in_array(ord($bytes[25] ?? "\0"), [4, 6], true) || str_contains($bytes, 'tRNS'),
            'gif'  => str_contains($bytes, "\x21\xF9\x04") ? (bool) (ord($bytes[strpos($bytes, "\x21\xF9\x04") + 3] ?? "\0") & 1) : false,
            'webp' => substr($bytes, 12, 4) === 'VP8L' ? (bool) ((ord($bytes[24] ?? "\0") >> 4) & 1) : (substr($bytes, 12, 4) === 'VP8X' ? (bool) (ord($bytes[20] ?? "\0") & 0x10) : false),
            default => null,
        };
    }

    /** Name of the embedded ICC colour profile (e.g. "sRGB IEC61966-2.1"), "embedded" when unnamed, null when none. */
    private static function iccName(string $fmt, string $bytes): ?string
    {
        $icc = '';
        if ($fmt === 'jpg' && ($p = strpos($bytes, "ICC_PROFILE\0")) !== false) {
            $icc = substr($bytes, $p + 14);
        } elseif ($fmt === 'png' && ($p = strpos($bytes, 'iCCP')) !== false) {
            $name = substr($bytes, $p + 4, (int) strpos(substr($bytes, $p + 4, 80), "\0"));
            return $name !== '' ? mb_substr($name, 0, 80) : 'embedded';
        } elseif ($fmt === 'webp' && ($p = strpos($bytes, 'ICCP')) !== false) {
            $icc = substr($bytes, $p + 8);
        } elseif ($fmt === 'avif' && str_contains(substr($bytes, 0, 4096), 'colrprof')) {
            return 'embedded';
        } else {
            return null;
        }
        if (strlen($icc) < 132 || substr($icc, 36, 4) !== 'acsp') {
            return 'embedded';
        }
        $n = unpack('N', substr($icc, 128, 4))[1] ?? 0;
        for ($i = 0; $i < min($n, 60); $i++) {
            $t = substr($icc, 132 + $i * 12, 12);
            if (strlen($t) < 12 || substr($t, 0, 4) !== 'desc') {
                continue;
            }
            ['o' => $off, 'l' => $len] = unpack('No/Nl', substr($t, 4, 8));
            $d = substr($icc, $off, min($len, 400));
            if (substr($d, 0, 4) === 'desc') {               // ICC v2: ASCII
                $s = substr($d, 12, max(0, (unpack('N', substr($d, 8, 4))[1] ?? 1) - 1));
            } elseif (substr($d, 0, 4) === 'mluc' && strlen($d) >= 28) {   // ICC v4: UTF-16BE
                ['l' => $sl, 'o' => $so] = unpack('Nl/No', substr($d, 20, 8));
                $s = (string) @mb_convert_encoding(substr($d, $so, $sl), 'UTF-8', 'UTF-16BE');
            } else {
                $s = '';
            }
            $s = trim(preg_replace('/[^\x20-\x7E]/', '', $s));
            return $s !== '' ? mb_substr($s, 0, 80) : 'embedded';
        }
        return 'embedded';
    }

    // ------------------------------------------------------------------ rendering

    /**
     * Output size for a source and a list of operations (no file is touched).
     * @param array{rotate?:int,flip_h?:bool,flip_v?:bool,crop?:?array{0:int,1:int,2:int,3:int},width?:?int,height?:?int,max_width?:?int} $ops
     * @return array{0:int,1:int,2:bool} width, height, whether the requested size had to be reduced to avoid upscaling
     */
    public static function plan(int $w, int $h, int $orientation, array $ops): array
    {
        [$rot] = self::orientationOps($orientation);
        if (in_array(($rot + (int) ($ops['rotate'] ?? 0)) % 360, [90, 270], true)) {
            [$w, $h] = [$h, $w];
        }
        if (!empty($ops['crop'])) {
            [$cx, $cy, $cw, $ch] = array_map('intval', $ops['crop']);
            $cx = max(0, min($cx, $w - 1));
            $cy = max(0, min($cy, $h - 1));
            [$w, $h] = [max(1, min($cw, $w - $cx)), max(1, min($ch, $h - $cy))];
        }
        $tw = (int) ($ops['width'] ?? 0);
        $th = (int) ($ops['height'] ?? 0);
        $clamped = false;
        if ($tw > 0 || $th > 0) {
            if ($tw <= 0) { $tw = (int) round($w * $th / $h); }
            if ($th <= 0) { $th = (int) round($h * $tw / $w); }
            if ($tw > $w || $th > $h) {                        // no upscaling: scale down to fit the source instead
                $f = min($w / $tw, $h / $th);
                [$tw, $th] = [max(1, (int) floor($tw * $f)), max(1, (int) floor($th * $f))];
                $clamped = true;
            }
            [$w, $h] = [$tw, $th];
        }
        $mw = (int) ($ops['max_width'] ?? 0);
        if ($mw > 0 && $w > $mw) {
            [$w, $h] = [$mw, max(1, (int) round($h * $mw / $w))];
        }
        return [max(1, $w), max(1, $h), $clamped];
    }

    /** EXIF orientation → [clockwise rotation, horizontal flip after rotating]. */
    private static function orientationOps(int $o): array
    {
        return [2 => [0, true], 3 => [180, false], 4 => [180, true], 5 => [90, true], 6 => [90, false], 7 => [270, true], 8 => [270, false]][$o] ?? [0, false];
    }

    /**
     * Write $src transformed to $dest in $format. Nothing is written to $dest unless the result was verified.
     * @param array{rotate?:int,flip_h?:bool,flip_v?:bool,crop?:?array,width?:?int,height?:?int,max_width?:?int} $ops
     * $ops['watermark'] = true draws the Media Settings watermark when it applies to this output size (see Watermark).
     * @return array{ok:bool,error:string,engine:string,width:int,height:int,bytes:int,watermarked?:bool}
     */
    public static function render(string $src, string $dest, string $format, array $ops = [], int $quality = 82): array
    {
        $fail = static fn (string $m, string $e = ''): array => ['ok' => false, 'error' => $m, 'engine' => $e, 'width' => 0, 'height' => 0, 'bytes' => 0];
        $p = self::probe($src);
        if ($p === null || $p['format'] === 'svg') {
            return $fail('The source is not a raster image this server can read.');
        }
        if ($p['animated']) {
            return $fail('Animated images are kept as uploaded (converting them would drop the animation).');
        }
        $engine = self::engineFor($p['format'], $format);
        if ($engine === '') {
            return $fail('No image library on this server can convert ' . strtoupper($p['format']) . ' to ' . strtoupper($format) . '. Installed: ' . self::describe() . '.');
        }
        if (in_array($format, ['jpg', 'avif'], true) && $p['has_alpha'] && $engine === 'ffmpeg') {
            return $fail('This image has transparency, which ' . strtoupper($format) . ' output from ffmpeg cannot keep. Use WebP or PNG.', $engine);
        }
        $ops['rotate'] = ((int) ($ops['rotate'] ?? 0) % 360 + 360) % 360;
        if (!in_array($ops['rotate'], [0, 90, 180, 270], true)) {
            return $fail('Rotation must be a multiple of 90 degrees.');
        }
        [$ew, $eh] = self::plan($p['width'], $p['height'], $p['orientation'], $ops);
        // optional watermark (Media Settings): drawn on this output only, never on the source
        $ops['wm'] = !empty($ops['watermark']) ? Watermark::layout($ew, $eh) : null;
        $quality = max(1, min(100, $quality));
        $dir = dirname($dest);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
            return $fail('Could not create the folder ' . basename($dir) . '.');
        }
        $tmp = $dir . '/.tmp-' . bin2hex(random_bytes(6)) . '.' . $format;
        if (($mem = Hosting::iniBytes((string) ini_get('memory_limit'))) !== -1 && $mem < 512 * 1048576) {
            @ini_set('memory_limit', '512M');                 // raise for decoding large photos; never lower a higher host limit
        }
        try {
            $err = match ($engine) {
                'imagick' => self::viaImagick($src, $tmp, $format, $p, $ops, $ew, $eh, $quality),
                'gd'      => self::viaGd($src, $tmp, $format, $p, $ops, $ew, $eh, $quality),
                default   => self::viaFfmpeg($src, $tmp, $format, $p, $ops, $ew, $eh, $quality),
            };
        } catch (\Throwable $e) {
            $err = $e->getMessage();
        }
        $out = $err === '' ? self::probe($tmp) : null;
        if ($err === '' && ($out === null || $out['format'] !== $format || abs($out['width'] - $ew) > 1 || abs($out['height'] - $eh) > 1)) {
            $err = 'The converted file did not pass verification' . ($out ? ' (got ' . $out['width'] . '×' . $out['height'] . ' ' . $out['format'] . ', expected ' . $ew . '×' . $eh . ' ' . $format . ')' : '') . '.';
        }
        if ($err !== '') {
            @unlink($tmp);
            return $fail(mb_substr($err, 0, 400), $engine);
        }
        if (!@rename($tmp, $dest)) {
            @unlink($tmp);
            return $fail('Could not move the converted file into place.', $engine);
        }
        @chmod($dest, 0644);
        clearstatcache(true, $dest);
        return ['ok' => true, 'error' => '', 'engine' => $engine, 'width' => (int) $out['width'], 'height' => (int) $out['height'], 'bytes' => (int) filesize($dest), 'watermarked' => $ops['wm'] !== null];
    }

    private static function viaFfmpeg(string $src, string $tmp, string $format, array $p, array $ops, int $ew, int $eh, int $q): string
    {
        $f = [];
        [$orot, $oflip] = self::orientationOps($p['orientation']);
        $add = static function (int $rot, bool $flipH, bool $flipV) use (&$f): void {
            if ($rot === 90) { $f[] = 'transpose=1'; } elseif ($rot === 270) { $f[] = 'transpose=2'; } elseif ($rot === 180) { $f[] = 'hflip'; $f[] = 'vflip'; }
            if ($flipH) { $f[] = 'hflip'; }
            if ($flipV) { $f[] = 'vflip'; }
        };
        $add($orot, $oflip, false);
        $add((int) $ops['rotate'], !empty($ops['flip_h']), !empty($ops['flip_v']));
        if (!empty($ops['crop'])) {
            [$w0, $h0] = self::plan($p['width'], $p['height'], $p['orientation'], ['rotate' => $ops['rotate']]);
            [$cx, $cy, $cw, $ch] = array_map('intval', $ops['crop']);
            $cx = max(0, min($cx, $w0 - 1));
            $cy = max(0, min($cy, $h0 - 1));
            $f[] = sprintf('crop=%d:%d:%d:%d', max(1, min($cw, $w0 - $cx)), max(1, min($ch, $h0 - $cy)), $cx, $cy);
        }
        $f[] = sprintf('scale=%d:%d:flags=lanczos', $ew, $eh);
        $wm = $ops['wm'] ?? null;
        $alpha = (bool) $p['has_alpha'] || $p['has_alpha'] === null;
        $codec = match ($format) {
            'webp' => ['-c:v', 'libwebp', '-quality', (string) $q, '-compression_level', '4', '-pix_fmt', $alpha ? 'yuva420p' : 'yuv420p'],
            'avif' => ['-c:v', 'libaom-av1', '-still-picture', '1', '-crf', (string) max(0, min(63, (int) round((100 - $q) * 1.2 + 10))), '-cpu-used', '6', '-row-mt', '1', '-pix_fmt', 'yuv420p'],
            'jpg'  => ['-c:v', 'mjpeg', '-q:v', (string) max(2, min(31, (int) round(2 + (100 - $q) * 0.29))), '-pix_fmt', 'yuvj420p'],
            'png'  => ['-c:v', 'png', '-pix_fmt', $alpha ? 'rgba' : 'rgb24'],
            default => [],
        };
        if ($codec === []) {
            return 'Unsupported output format.';
        }
        $tmpFiles = [];
        if ($wm !== null) {
            $in = [self::caps()['ffmpeg']['path'], '-y', '-v', 'error', '-noautorotate', '-i', $src];
            if ($wm['logo'] !== '') { array_push($in, '-i', $wm['logo']); }
            $graph = '[0:v]' . implode(',', $f) . '[wm0];' . Watermark::ffmpegGraph($wm, 'wm0', 'wmout', 1, $tmpFiles);
            $cmd = array_merge($in, ['-filter_complex', $graph, '-map', '[wmout]', '-frames:v', '1', '-map_metadata', '-1'], $codec, [$tmp]);
        } else {
            $cmd = array_merge([self::caps()['ffmpeg']['path'], '-y', '-v', 'error', '-noautorotate', '-i', $src, '-vf', implode(',', $f),
                '-frames:v', '1', '-map_metadata', '-1'], $codec, [$tmp]);   // the muxer follows the extension (.webp, .avif, .jpg, .png)
        }
        [$code, , $err] = self::run($cmd, 180);
        array_map('unlink', $tmpFiles);
        if ($code !== 0) {
            return 'ffmpeg could not convert the image' . ($code === -2 ? ' (timed out)' : '') . ': ' . trim(mb_substr($err, 0, 300));
        }
        return '';
    }

    private static function viaGd(string $src, string $tmp, string $format, array $p, array $ops, int $ew, int $eh, int $q): string
    {
        $im = match ($p['format']) {
            'jpg' => @imagecreatefromjpeg($src), 'png' => @imagecreatefrompng($src), 'gif' => @imagecreatefromgif($src),
            'webp' => @imagecreatefromwebp($src), 'avif' => function_exists('imagecreatefromavif') ? @imagecreatefromavif($src) : false, default => false,
        };
        if (!$im) {
            return 'GD could not decode the image.';
        }
        if (!imageistruecolor($im)) {
            imagepalettetotruecolor($im);
        }
        imagealphablending($im, false);
        imagesavealpha($im, true);
        $apply = static function (\GdImage $im, int $rot, bool $fh, bool $fv): \GdImage {
            if ($rot !== 0) {
                $r = imagerotate($im, 360 - $rot, imagecolorallocatealpha($im, 0, 0, 0, 127));   // GD rotates anticlockwise
                if ($r) { unset($im); $im = $r; imagealphablending($im, false); imagesavealpha($im, true); }
            }
            if ($fh) { imageflip($im, IMG_FLIP_HORIZONTAL); }
            if ($fv) { imageflip($im, IMG_FLIP_VERTICAL); }
            return $im;
        };
        [$orot, $oflip] = self::orientationOps($p['orientation']);
        $im = $apply($im, $orot, $oflip, false);
        $im = $apply($im, (int) $ops['rotate'], !empty($ops['flip_h']), !empty($ops['flip_v']));
        [$sx, $sy, $sw, $sh] = [0, 0, imagesx($im), imagesy($im)];
        if (!empty($ops['crop'])) {
            [$cx, $cy, $cw, $ch] = array_map('intval', $ops['crop']);
            $sx = max(0, min($cx, $sw - 1));
            $sy = max(0, min($cy, $sh - 1));
            [$sw, $sh] = [max(1, min($cw, $sw - $sx)), max(1, min($ch, $sh - $sy))];
        }
        $dst = imagecreatetruecolor($ew, $eh);
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
        imagecopyresampled($dst, $im, 0, 0, $sx, $sy, $ew, $eh, $sw, $sh);
        unset($im);
        if (!empty($ops['wm'])) {
            self::gdWatermark($dst, $ops['wm']);
        }
        if ($format === 'jpg') {                                   // JPEG has no transparency: flatten on white
            $bg = imagecreatetruecolor($ew, $eh);
            imagefill($bg, 0, 0, imagecolorallocate($bg, 255, 255, 255));
            imagecopy($bg, $dst, 0, 0, 0, 0, $ew, $eh);
            unset($dst);
            $dst = $bg;
        }
        $ok = match ($format) {
            'webp' => imagewebp($dst, $tmp, $q), 'jpg' => imagejpeg($dst, $tmp, $q), 'png' => imagepng($dst, $tmp, 9),
            'avif' => function_exists('imageavif') && imageavif($dst, $tmp, $q), default => false,
        };
        unset($dst);
        return $ok ? '' : 'GD could not write the ' . strtoupper($format) . ' file.';
    }

    private static function viaImagick(string $src, string $tmp, string $format, array $p, array $ops, int $ew, int $eh, int $q): string
    {
        foreach ([\Imagick::RESOURCETYPE_MEMORY => 256 * 1024 * 1024, \Imagick::RESOURCETYPE_MAP => 512 * 1024 * 1024,
                  \Imagick::RESOURCETYPE_AREA => MediaSettings::int('media_max_megapixels') * 1_000_000] as $type => $limit) {
            \Imagick::setResourceLimit($type, $limit);   // a decoding job cannot take the server's memory
        }
        $im = new \Imagick();
        // the decoder is chosen from the verified format, so a file cannot pick another ImageMagick coder (MVG, MSL, …)
        $im->readImage(['jpg' => 'jpeg', 'png' => 'png', 'gif' => 'gif', 'webp' => 'webp', 'avif' => 'avif'][$p['format']] . ':' . $src);
        $im->setIteratorIndex(0);
        $profiles = $im->getImageProfiles('icc', true);
        if (isset($profiles['icc']) && $p['color_profile'] !== null && !str_contains(strtolower((string) $p['color_profile']), 'srgb')
                && is_file($srgb = '/usr/share/color/icc/sRGB.icc')) {
            $im->profileImage('icc', (string) file_get_contents($srgb));   // keep the colours when the profile is dropped below
        }
        [$orot, $oflip] = self::orientationOps($p['orientation']);
        foreach ([[$orot, $oflip, false], [(int) $ops['rotate'], !empty($ops['flip_h']), !empty($ops['flip_v'])]] as [$rot, $fh, $fv]) {
            if ($rot !== 0) { $im->rotateImage(new \ImagickPixel('none'), $rot); }
            if ($fh) { $im->flopImage(); }
            if ($fv) { $im->flipImage(); }
        }
        $im->setImageOrientation(\Imagick::ORIENTATION_TOPLEFT);
        if (!empty($ops['crop'])) {
            [$cx, $cy, $cw, $ch] = array_map('intval', $ops['crop']);
            $im->cropImage($cw, $ch, max(0, $cx), max(0, $cy));
            $im->setImagePage(0, 0, 0, 0);
        }
        $im->resizeImage($ew, $eh, \Imagick::FILTER_LANCZOS, 1);
        if (!empty($ops['wm'])) {
            self::imagickWatermark($im, $ops['wm']);
        }
        if ($format === 'jpg') {
            $im->setImageBackgroundColor('white');
            $im = $im->mergeImageLayers(\Imagick::LAYERMETHOD_FLATTEN);
        }
        $im->stripImage();
        $im->setImageCompressionQuality($q);
        $im->setImageFormat(['jpg' => 'jpeg'][$format] ?? $format);
        $ok = $im->writeImage($tmp);
        $im->clear();
        return $ok ? '' : 'Imagick could not write the file.';
    }

    /** Watermark with GD: the logo when GD can read it, text only with FreeType and a font. */
    private static function gdWatermark(\GdImage $dst, array $wm): void
    {
        imagealphablending($dst, true);
        if ($wm['logo'] !== '') {
            $fmt = strtolower(pathinfo($wm['logo'], PATHINFO_EXTENSION)) === 'jpeg' ? 'jpg' : strtolower(pathinfo($wm['logo'], PATHINFO_EXTENSION));
            $logo = in_array($fmt, self::caps()['gd']['read'], true) ? match ($fmt) {
                'png' => @imagecreatefrompng($wm['logo']), 'gif' => @imagecreatefromgif($wm['logo']),
                'webp' => @imagecreatefromwebp($wm['logo']), 'jpg' => @imagecreatefromjpeg($wm['logo']), default => false,
            } : false;
            if ($logo) {
                $l = imagecreatetruecolor($wm['lw'], $wm['lh']);
                imagealphablending($l, false);
                imagesavealpha($l, true);
                imagefill($l, 0, 0, imagecolorallocatealpha($l, 0, 0, 0, 127));
                imagecopyresampled($l, $logo, 0, 0, 0, 0, $wm['lw'], $wm['lh'], imagesx($logo), imagesy($logo));
                for ($y = 0; $y < $wm['lh']; $y++) {                // scale the logo's own alpha by the opacity
                    for ($x = 0; $x < $wm['lw']; $x++) {
                        $c = imagecolorat($l, $x, $y);
                        $a = 127 - (int) round((127 - (($c >> 24) & 0x7F)) * $wm['opacity']);
                        imagesetpixel($l, $x, $y, imagecolorallocatealpha($l, ($c >> 16) & 0xFF, ($c >> 8) & 0xFF, $c & 0xFF, $a));
                    }
                }
                imagecopy($dst, $l, $wm['lx'], $wm['ly'], 0, 0, $wm['lw'], $wm['lh']);
                unset($l);
                unset($logo);
            }
        }
        if ($wm['text'] !== '' && $wm['font'] !== '' && function_exists('imagettftext') && !empty(gd_info()['FreeType Support'])) {
            $box = imagettfbbox($wm['fs'], 0, $wm['font'], $wm['text']);
            $tw = $box ? abs($box[2] - $box[0]) : 0;
            $x = match ($wm['tx']) { 'left' => $wm['tm'], 'right' => imagesx($dst) - $wm['tm'] - $tw, default => (int) round((imagesx($dst) - $tw) / 2) };
            $a = 127 - (int) round(127 * $wm['opacity']);
            imagettftext($dst, $wm['fs'], 0, $x + 1, $wm['ty'] + $wm['fs'] + 1, imagecolorallocatealpha($dst, 0, 0, 0, min(127, $a + 40)), $wm['font'], $wm['text']);
            imagettftext($dst, $wm['fs'], 0, $x, $wm['ty'] + $wm['fs'], imagecolorallocatealpha($dst, 255, 255, 255, $a), $wm['font'], $wm['text']);
        }
        imagealphablending($dst, false);
    }

    /** Watermark with Imagick (logo with reduced alpha, text with a soft shadow). */
    private static function imagickWatermark(\Imagick $im, array $wm): void
    {
        if ($wm['logo'] !== '') {
            $fmt = strtolower(pathinfo($wm['logo'], PATHINFO_EXTENSION));
            $l = new \Imagick();
            $l->readImage((['jpg' => 'jpeg', 'jpeg' => 'jpeg', 'png' => 'png', 'webp' => 'webp', 'gif' => 'gif'][$fmt] ?? 'png') . ':' . $wm['logo']);
            $l->setIteratorIndex(0);
            $l->resizeImage($wm['lw'], $wm['lh'], \Imagick::FILTER_LANCZOS, 1);
            $l->setImageAlphaChannel(\Imagick::ALPHACHANNEL_SET);
            $l->evaluateImage(\Imagick::EVALUATE_MULTIPLY, $wm['opacity'], \Imagick::CHANNEL_ALPHA);
            $im->compositeImage($l, \Imagick::COMPOSITE_OVER, $wm['lx'], $wm['ly']);
            $l->clear();
        }
        if ($wm['text'] !== '') {
            $d = new \ImagickDraw();
            if ($wm['font'] !== '') { $d->setFont($wm['font']); }
            $d->setFontSize($wm['fs']);
            $tw = (int) ($im->queryFontMetrics($d, $wm['text'])['textWidth'] ?? 0);
            $x = match ($wm['tx']) { 'left' => $wm['tm'], 'right' => $im->getImageWidth() - $wm['tm'] - $tw, default => (int) round(($im->getImageWidth() - $tw) / 2) };
            $d->setFillColor(new \ImagickPixel(sprintf('rgba(0,0,0,%.2f)', $wm['opacity'] * 0.6)));
            $im->annotateImage($d, $x + 1, $wm['ty'] + $wm['fs'] + 1, 0, $wm['text']);
            $d->setFillColor(new \ImagickPixel(sprintf('rgba(255,255,255,%.2f)', $wm['opacity'])));
            $im->annotateImage($d, $x, $wm['ty'] + $wm['fs'], 0, $wm['text']);
        }
    }

    /** Run a program with arguments (no shell). @return array{0:int,1:string,2:string} exit code (-2 = timed out), stdout, stderr */
    public static function run(array $cmd, int $timeout = 90): array
    {
        $p = @proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['PATH' => '/usr/bin:/usr/local/bin', 'HOME' => sys_get_temp_dir()]);
        if (!is_resource($p)) {
            return [-1, '', 'could not start'];
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $out = $err = '';
        $end = microtime(true) + $timeout;
        $st = [];
        do {
            $out .= (string) stream_get_contents($pipes[1]);
            $err .= (string) stream_get_contents($pipes[2]);
            $st = proc_get_status($p);
            if (!$st['running']) { break; }
            usleep(20000);
        } while (microtime(true) < $end);
        $running = proc_get_status($p)['running'];
        if ($running) { proc_terminate($p, 9); }
        $out .= (string) stream_get_contents($pipes[1]);
        $err .= (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($p);
        return [$running ? -2 : (int) (($st['exitcode'] ?? -1) >= 0 ? $st['exitcode'] : $code), $out, $err];
    }
}
