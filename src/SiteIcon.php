<?php

declare(strict_types=1);

namespace App;

/**
 * Website icon: one square source image (512×512 recommended) → every favicon and app icon the browsers ask for.
 *
 * Generated set (assets/uploads/site-icon/<version>/):
 *   favicon.ico (16, 32, 48)   favicon-16x16.png  favicon-32x32.png  favicon-48x48.png
 *   apple-touch-icon.png (180, never transparent: iOS would show it on black)
 *   android-chrome-192x192.png  android-chrome-512x512.png  mstile-150x150.png
 *   site.webmanifest  browserconfig.xml  source.<ext> (the uploaded original, for regenerating)
 *
 * The version is part of the folder name, so a new icon has new URLs and browsers never keep showing the old one.
 * A set is built in a private temporary folder, every file is read back and checked, and only then moved into place
 * and recorded in Settings; the previous set is deleted after that, never before. Decoding goes through ImageEngine
 * (Imagick, GD or ffmpeg, whichever reads the format); resizing and composing use Imagick when available, else GD.
 *
 * Settings: site_icon_dir (the current set, relative to assets/), site_icon_meta (JSON: files, options, source,
 * engine, warnings), site_icon_fit (contain | cover), site_icon_bg ('' = transparent, or #rrggbb), site_icon_pad (0–20 %).
 */
final class SiteIcon
{
    public const ROOT = 'uploads/site-icon';
    public const PNG_SIZES = [
        'favicon-16x16.png' => 16, 'favicon-32x32.png' => 32, 'favicon-48x48.png' => 48,
        'apple-touch-icon.png' => 180, 'android-chrome-192x192.png' => 192, 'android-chrome-512x512.png' => 512,
        'mstile-150x150.png' => 150,
    ];
    public const ICO_SIZES = [16, 32, 48];
    public const MIN_SIDE = 192;
    public const RECOMMENDED = 512;
    public const MAX_SIDE = 4096;
    public const MAX_BYTES = 5 * 1048576;
    private const FORMATS = ['png' => ['image/png'], 'webp' => ['image/webp'], 'jpg' => ['image/jpeg', 'image/pjpeg']];

    // ------------------------------------------------------------------ the current set

    /** Relative path (under assets/) of the current set, or '' when no icon was generated. */
    public static function dir(): string
    {
        $d = trim((string) (Settings::raw('site_icon_dir') ?? ''));
        return $d !== '' && preg_match('#^' . preg_quote(self::ROOT, '#') . '/[a-z0-9-]+$#', $d) && is_file(APP_ROOT . '/assets/' . $d . '/favicon.ico') ? $d : '';
    }

    public static function active(): bool
    {
        return self::dir() !== '';
    }

    /** @return array<string,mixed> details of the current set (files, options, source, engine, warnings) */
    public static function meta(): array
    {
        $m = json_decode((string) (Settings::raw('site_icon_meta') ?? ''), true);
        return is_array($m) && self::active() ? $m : [];
    }

    /** URL of one icon file of the current set; null when no icon was generated. */
    public static function url(string $file): ?string
    {
        $d = self::dir();
        if ($d === '' || (!isset(self::PNG_SIZES[$file]) && !in_array($file, ['favicon.ico', 'site.webmanifest', 'browserconfig.xml'], true))) {
            return null;
        }
        return is_file(APP_ROOT . '/assets/' . $d . '/' . $file) ? asset($d . '/' . $file) : null;
    }

    /** @return array{fit:string,bg:string,pad:int} generation options from Settings (validated) */
    public static function options(array $in = []): array
    {
        $fit = (string) ($in['fit'] ?? Settings::raw('site_icon_fit') ?? 'contain');
        $bg = strtolower(trim((string) ($in['bg'] ?? Settings::raw('site_icon_bg') ?? '')));
        $pad = (int) ($in['pad'] ?? Settings::raw('site_icon_pad') ?? 0);
        return [
            'fit' => in_array($fit, ['contain', 'cover'], true) ? $fit : 'contain',
            'bg'  => $bg === 'transparent' || $bg === '' ? '' : (Theme::hex($bg) ?: ''),
            'pad' => max(0, min(20, $pad)),
        ];
    }

    // ------------------------------------------------------------------ validation

    /**
     * Check an uploaded source image. Reads its real contents (not the name or the browser's type).
     * @return array{ok:bool,errors:list<string>,warnings:list<string>,format:string,width:int,height:int,alpha:bool}
     */
    public static function inspect(string $file): array
    {
        $r = ['ok' => false, 'errors' => [], 'warnings' => [], 'format' => '', 'width' => 0, 'height' => 0, 'alpha' => false];
        if (!is_file($file) || filesize($file) === 0) {
            $r['errors'][] = 'The file is empty.';
            return $r;
        }
        if (filesize($file) > self::MAX_BYTES) {
            $r['errors'][] = 'The file is larger than 5 MB.';
            return $r;
        }
        $p = ImageEngine::probe($file);
        if ($p === null || !isset(self::FORMATS[$p['format']])) {
            $r['errors'][] = 'Use a PNG, WebP or JPEG image' . ($p !== null ? ' (this file is ' . strtoupper($p['format']) . ')' : '') . '.';
            return $r;
        }
        $mime = function_exists('finfo_open') ? (string) finfo_file(finfo_open(FILEINFO_MIME_TYPE), $file) : '';
        if ($mime !== '' && !in_array($mime, self::FORMATS[$p['format']], true)) {
            $r['errors'][] = 'The file contents (' . $mime . ') do not match an image of type ' . strtoupper($p['format']) . '.';
            return $r;
        }
        if ($p['animated']) {
            $r['errors'][] = 'Animated images cannot be used as an icon.';
            return $r;
        }
        [$w, $h] = in_array($p['orientation'], [5, 6, 7, 8], true) ? [$p['height'], $p['width']] : [$p['width'], $p['height']];
        $r = ['format' => $p['format'], 'width' => $w, 'height' => $h, 'alpha' => (bool) $p['has_alpha']] + $r;
        if (min($w, $h) < self::MIN_SIDE) {
            $r['errors'][] = "The image is {$w}×{$h} pixels; the icon needs at least " . self::MIN_SIDE . '×' . self::MIN_SIDE . ' (512×512 recommended).';
        }
        if (max($w, $h) > self::MAX_SIDE) {
            $r['errors'][] = "The image is {$w}×{$h} pixels; at most " . self::MAX_SIDE . ' pixels per side.';
        }
        if ($r['errors'] !== []) {
            return $r;
        }
        if ($w !== $h) {
            $r['warnings'][] = "The image is not square ({$w}×{$h}). It is fitted into a square without distortion (Fit: contain shows all of it, cover fills the square and trims the sides).";
        }
        if (min($w, $h) < self::RECOMMENDED) {
            $r['warnings'][] = "The image is smaller than 512×512, so the 512 px app icon is enlarged and may look soft.";
        }
        $r['ok'] = true;
        return $r;
    }

    // ------------------------------------------------------------------ generation

    /**
     * Build a complete set from $source and make it the current icon. Nothing changes unless every file was written
     * and verified. $keepSource = false: $source is a temporary upload (it is copied into the set).
     * @return array{ok:bool,errors:list<string>,warnings:list<string>,dir:string,engine:string,unchanged?:bool}
     */
    public static function generate(string $source, array $options = [], string $originalName = ''): array
    {
        $fail = static fn (array $errors, array $warnings = []): array => ['ok' => false, 'errors' => $errors, 'warnings' => $warnings, 'dir' => '', 'engine' => ''];
        $check = self::inspect($source);
        if (!$check['ok']) {
            return $fail($check['errors']);
        }
        $opt = self::options($options);
        $root = APP_ROOT . '/assets/' . self::ROOT;
        if (!is_dir($root) && !@mkdir($root, 0775, true) && !is_dir($root)) {
            return $fail(['The folder assets/' . self::ROOT . ' cannot be created. Make assets/uploads writable.']);
        }
        $lock = fopen(APP_ROOT . '/storage/cache/site-icon.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            return $fail(['Icons are being generated right now. Try again in a moment.']);
        }
        $hash = substr(sha1((string) sha1_file($source) . json_encode($opt)), 0, 10);
        $tmp = $root . '/.tmp-' . bin2hex(random_bytes(6));
        try {
            $cur = self::dir();
            if ($cur !== '' && (self::meta()['hash'] ?? '') === $hash && empty($options['force'])) {
                return ['ok' => true, 'errors' => [], 'warnings' => $check['warnings'], 'dir' => $cur, 'engine' => (string) (self::meta()['engine'] ?? ''), 'unchanged' => true];
            }
            if (!@mkdir($tmp, 0775)) {
                return $fail(['A temporary folder could not be created.']);
            }
            // 1. decode with whichever engine reads the format (EXIF orientation applied), as a PNG master
            $master = $tmp . '/master.png';
            $dec = ImageEngine::render($source, $master, 'png', ['max_width' => 1024], 100);
            if (!$dec['ok']) {
                return $fail(['The image could not be decoded: ' . $dec['error']]);
            }
            // 2. every size, composed on a square canvas without distortion
            $engine = extension_loaded('imagick') && in_array('PNG', \Imagick::queryFormats('PNG'), true) ? 'imagick' : (function_exists('imagecreatefrompng') ? 'gd' : '');
            if ($engine === '') {
                return $fail(['Neither Imagick nor GD is available to resize the icon.']);
            }
            $files = [];
            $sizes = self::PNG_SIZES + array_combine(array_map(static fn ($s) => "ico-$s.png", self::ICO_SIZES), self::ICO_SIZES);
            foreach ($sizes as $name => $size) {
                // iOS draws a transparent apple-touch-icon on black, Windows tiles on the tile colour: give apple a background
                $bg = $name === 'apple-touch-icon.png' && $opt['bg'] === '' ? '#ffffff' : $opt['bg'];
                $out = $tmp . '/' . $name;
                $engine === 'imagick' ? self::composeImagick($master, $out, $size, $opt['fit'], $bg, $opt['pad']) : self::composeGd($master, $out, $size, $opt['fit'], $bg, $opt['pad']);
                $info = @getimagesize($out);
                if ($info === false || $info[2] !== IMAGETYPE_PNG || $info[0] !== $size || $info[1] !== $size) {
                    return $fail(["The {$size}×{$size} icon could not be written correctly."]);
                }
                $files[$name] = $size;
            }
            // 3. favicon.ico with the 16, 32 and 48 px images (PNG-compressed entries, read by every current browser)
            $ico = self::ico(array_map(static fn ($s) => $tmp . "/ico-$s.png", self::ICO_SIZES));
            if (@file_put_contents($tmp . '/favicon.ico', $ico) === false || self::icoSizes($tmp . '/favicon.ico') !== self::ICO_SIZES) {
                return $fail(['favicon.ico could not be written correctly.']);
            }
            foreach (self::ICO_SIZES as $s) { @unlink($tmp . "/ico-$s.png"); }
            @unlink($master);
            // 4. the original, for regenerating later with other options
            $ext = $check['format'];
            if (!@copy($source, $tmp . '/source.' . $ext)) {
                return $fail(['The source image could not be stored.']);
            }
            // 5. move into place under a new versioned name, then record it, then remove the old set
            $ver = date('YmdHis') . '-' . $hash;
            $rel = self::ROOT . '/' . $ver;
            $final = APP_ROOT . '/assets/' . $rel;
            self::writeManifests($tmp, $rel);
            foreach (glob($tmp . '/*') ?: [] as $f) { @chmod($f, 0644); }
            if (is_dir($final) || !@rename($tmp, $final)) {
                return $fail(['The new icons could not be moved into place; the current icons are unchanged.']);
            }
            @chmod($final, 0755);
            $meta = [
                'hash' => $hash, 'engine' => $engine, 'decoder' => $dec['engine'], 'generated_at' => date('c'), 'options' => $opt,
                'source' => ['file' => 'source.' . $ext, 'name' => mb_substr(basename($originalName !== '' ? $originalName : $source), 0, 120), 'format' => $ext,
                    'width' => $check['width'], 'height' => $check['height'], 'alpha' => $check['alpha']],
                'warnings' => $check['warnings'],
                'files' => self::listing($final),
            ];
            Settings::setMany(['site_icon_dir' => $rel, 'site_icon_meta' => (string) json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'site_icon_fit' => $opt['fit'], 'site_icon_bg' => $opt['bg'], 'site_icon_pad' => (string) $opt['pad']]);
            Settings::flush();
            self::removeSets($rel);
            self::afterChange();
            SeoLog::add('success', 'branding', 'Website icon generated (' . count($meta['files']) . ' files, ' . $engine . ')', ['by' => Auth::id()]);
            return ['ok' => true, 'errors' => [], 'warnings' => $check['warnings'], 'dir' => $rel, 'engine' => $engine];
        } finally {
            if (is_dir($tmp)) { self::rmdir($tmp); }
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Rebuild the current set from its stored source (other options, or after an engine change). */
    public static function regenerate(array $options = []): array
    {
        $m = self::meta();
        $src = $m !== [] ? APP_ROOT . '/assets/' . self::dir() . '/' . (string) ($m['source']['file'] ?? '') : '';
        if ($src === '' || !is_file($src)) {
            return ['ok' => false, 'errors' => ['There is no stored source image. Upload the icon again.'], 'warnings' => [], 'dir' => '', 'engine' => ''];
        }
        // the source lives inside the set that is about to be replaced: work from a copy
        $copy = APP_ROOT . '/storage/cache/site-icon-src-' . bin2hex(random_bytes(4)) . '.' . pathinfo($src, PATHINFO_EXTENSION);
        copy($src, $copy);
        try {
            return self::generate($copy, $options + ['force' => true], (string) ($m['source']['name'] ?? ''));
        } finally {
            @unlink($copy);
        }
    }

    /** Go back to the default icon: the settings first, then the files. */
    public static function remove(): void
    {
        // the icon uploaded with the old single Favicon field goes too: "default" means the bundled icon
        Settings::setMany(['site_icon_dir' => '', 'site_icon_meta' => '', 'brand_favicon' => '']);
        Settings::flush();
        self::removeSets('');
        self::afterChange();
        SeoLog::add('info', 'branding', 'Custom website icon removed; the default icon is used', ['by' => Auth::id()]);
    }

    /** One-time move of an icon uploaded with the old single "Favicon" field to a generated set (best effort). */
    public static function migrateLegacy(): void
    {
        if (self::active()) {
            return;
        }
        $v = trim((string) (Settings::raw('brand_favicon') ?? ''));
        if ($v === '' || !str_starts_with($v, '/assets/')) {
            return;
        }
        $f = APP_ROOT . (string) parse_url($v, PHP_URL_PATH);
        if (is_file($f) && self::inspect($f)['ok']) {
            self::generate($f, [], basename($f));
        }
    }

    // ------------------------------------------------------------------ composing

    /**
     * One square PNG from any image ImageEngine reads (also used for push notification icons and badges).
     * $fit contain | cover, $bg '' (transparent) or #rrggbb, $pad percent of the side.
     */
    public static function square(string $source, string $out, int $size, string $fit = 'contain', string $bg = '', int $pad = 0): void
    {
        $tmp = $out . '.master.png';
        $dec = ImageEngine::render($source, $tmp, 'png', ['max_width' => 1024], 100);
        if (!$dec['ok']) {
            @unlink($tmp);
            throw new \RuntimeException('The image could not be decoded: ' . $dec['error']);
        }
        try {
            if (extension_loaded('imagick') && in_array('PNG', \Imagick::queryFormats('PNG'), true)) {
                self::composeImagick($tmp, $out, $size, $fit, $bg, $pad);
            } elseif (function_exists('imagecreatefrompng')) {
                self::composeGd($tmp, $out, $size, $fit, $bg, $pad);
            } else {
                throw new \RuntimeException('Neither Imagick nor GD is available to resize the image.');
            }
        } finally {
            @unlink($tmp);
        }
    }

    /** Square size×size: contain (all of the image) or cover (fills, centred crop), padding in % of the side. */
    private static function box(int $w, int $h, int $size, string $fit, int $pad): array
    {
        $inner = max(1, (int) round($size * (1 - 2 * $pad / 100)));
        $s = $fit === 'cover' ? $inner / min($w, $h) : $inner / max($w, $h);
        $dw = max(1, (int) round($w * $s));
        $dh = max(1, (int) round($h * $s));
        if ($fit === 'cover') {                                  // the part of the source that becomes the inner square
            $cw = (int) round($inner / $s);
            $ch = (int) round($inner / $s);
            return ['sx' => (int) round(($w - min($w, $cw)) / 2), 'sy' => (int) round(($h - min($h, $ch)) / 2), 'sw' => min($w, $cw), 'sh' => min($h, $ch),
                    'dx' => (int) round(($size - $inner) / 2), 'dy' => (int) round(($size - $inner) / 2), 'dw' => $inner, 'dh' => $inner];
        }
        return ['sx' => 0, 'sy' => 0, 'sw' => $w, 'sh' => $h, 'dx' => (int) round(($size - $dw) / 2), 'dy' => (int) round(($size - $dh) / 2), 'dw' => $dw, 'dh' => $dh];
    }

    private static function composeGd(string $master, string $out, int $size, string $fit, string $bg, int $pad): void
    {
        $src = imagecreatefrompng($master);
        if ($src === false) {
            throw new \RuntimeException('GD cannot read the decoded image.');
        }
        imagealphablending($src, false);
        imagesavealpha($src, true);
        $b = self::box(imagesx($src), imagesy($src), $size, $fit, $pad);
        // crop, then halve repeatedly before the last step: a large reduction in one step loses detail in GD
        $cur = $src;
        $cw = $b['sw'];
        $ch = $b['sh'];
        if ($b['sx'] || $b['sy'] || $cw !== imagesx($src) || $ch !== imagesy($src)) {
            $cur = self::gdCanvas($cw, $ch, '');
            imagecopy($cur, $src, 0, 0, $b['sx'], $b['sy'], $cw, $ch);
        }
        while ($cw >= $b['dw'] * 2 && $ch >= $b['dh'] * 2) {
            $half = self::gdCanvas(intdiv($cw, 2), intdiv($ch, 2), '');
            imagecopyresampled($half, $cur, 0, 0, 0, 0, intdiv($cw, 2), intdiv($ch, 2), $cw, $ch);
            $cur = $half;
            [$cw, $ch] = [intdiv($cw, 2), intdiv($ch, 2)];
        }
        $dst = self::gdCanvas($size, $size, $bg);
        imagealphablending($dst, true);                          // blend the logo over the background
        $scaled = self::gdCanvas($b['dw'], $b['dh'], '');
        imagecopyresampled($scaled, $cur, 0, 0, 0, 0, $b['dw'], $b['dh'], $cw, $ch);
        imagecopy($dst, $scaled, $b['dx'], $b['dy'], 0, 0, $b['dw'], $b['dh']);
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        if (!imagepng($dst, $out, 9)) {
            throw new \RuntimeException('GD could not write the icon.');
        }
    }

    private static function gdCanvas(int $w, int $h, string $bg): \GdImage
    {
        $c = imagecreatetruecolor(max(1, $w), max(1, $h));
        imagealphablending($c, false);
        imagesavealpha($c, true);
        if ($bg === '') {
            imagefill($c, 0, 0, imagecolorallocatealpha($c, 0, 0, 0, 127));
        } else {
            imagefill($c, 0, 0, imagecolorallocate($c, (int) hexdec(substr($bg, 1, 2)), (int) hexdec(substr($bg, 3, 2)), (int) hexdec(substr($bg, 5, 2))));
        }
        return $c;
    }

    private static function composeImagick(string $master, string $out, int $size, string $fit, string $bg, int $pad): void
    {
        $im = new \Imagick();
        $im->readImage('png:' . $master);
        $b = self::box($im->getImageWidth(), $im->getImageHeight(), $size, $fit, $pad);
        if ($fit === 'cover') {
            $im->cropImage($b['sw'], $b['sh'], $b['sx'], $b['sy']);
            $im->setImagePage(0, 0, 0, 0);
        }
        $im->resizeImage($b['dw'], $b['dh'], \Imagick::FILTER_LANCZOS, 1);
        $canvas = new \Imagick();
        // an opaque colour stays opaque: "activating" the alpha channel of a solid canvas makes it transparent in
        // ImageMagick 7, so only the transparent canvas gets one (it has it from the transparent fill already)
        $canvas->newImage($size, $size, new \ImagickPixel($bg === '' ? 'transparent' : $bg), 'png');
        $canvas->compositeImage($im, \Imagick::COMPOSITE_OVER, $b['dx'], $b['dy']);
        $canvas->setImageFormat('png32');                       // never a palette PNG
        $canvas->stripImage();
        if (!$canvas->writeImage('png32:' . $out)) {
            throw new \RuntimeException('Imagick could not write the icon.');
        }
        $im->clear();
        $canvas->clear();
    }

    // ------------------------------------------------------------------ ICO

    /** ICO file from PNG files (one directory entry per image, PNG-compressed data). @param list<string> $pngs */
    public static function ico(array $pngs): string
    {
        $dir = pack('vvv', 0, 1, count($pngs));
        $data = '';
        $offset = 6 + 16 * count($pngs);
        foreach ($pngs as $f) {
            $bytes = (string) file_get_contents($f);
            [$w, $h] = getimagesize($f) ?: [0, 0];
            $dir .= pack('CCCCvvVV', $w >= 256 ? 0 : $w, $h >= 256 ? 0 : $h, 0, 0, 1, 32, strlen($bytes), $offset);
            $data .= $bytes;
            $offset += strlen($bytes);
        }
        return $dir . $data;
    }

    /** Sizes stored in an ICO file, verified (each entry is a valid PNG or BMP of the declared size). @return list<int> */
    public static function icoSizes(string $file): array
    {
        $b = (string) @file_get_contents($file);
        if (strlen($b) < 6) {
            return [];
        }
        $h = unpack('vres/vtype/vcount', substr($b, 0, 6));
        if ($h['res'] !== 0 || $h['type'] !== 1 || $h['count'] < 1 || strlen($b) < 6 + 16 * $h['count']) {
            return [];
        }
        $out = [];
        for ($i = 0; $i < $h['count']; $i++) {
            $e = unpack('Cw/Ch/Ccolors/Cres/vplanes/vbpp/Vsize/Voffset', substr($b, 6 + 16 * $i, 16));
            $img = substr($b, $e['offset'], $e['size']);
            if (strlen($img) !== $e['size']) {
                return [];
            }
            $w = $e['w'] === 0 ? 256 : $e['w'];
            if (str_starts_with($img, "\x89PNG")) {
                $info = @getimagesizefromstring($img);
                if ($info === false || $info[0] !== $w) {
                    return [];
                }
            } elseif (unpack('V', substr($img, 0, 4))[1] !== 40) {   // BITMAPINFOHEADER
                return [];
            }
            $out[] = $w;
        }
        return $out;
    }

    // ------------------------------------------------------------------ manifests, tags

    /** site.webmanifest and browserconfig.xml of a set (the live /manifest.php is built from the same data). */
    private static function writeManifests(string $dir, string $rel): void
    {
        file_put_contents($dir . '/site.webmanifest', (string) json_encode(self::manifest($rel), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        $tile = Theme::resolve()['brand_color']['value'];
        file_put_contents($dir . '/browserconfig.xml', '<?xml version="1.0" encoding="utf-8"?>' . "\n"
            . '<browserconfig><msapplication><tile><square150x150logo src="' . htmlspecialchars(asset($rel . '/mstile-150x150.png'), ENT_XML1) . '"/>'
            . '<TileColor>' . $tile . '</TileColor></tile></msapplication></browserconfig>' . "\n");
    }

    /** Web app manifest (used by /manifest.php and the generated site.webmanifest). $rel = a set ('' = current). */
    public static function manifest(string $rel = ''): array
    {
        $name = site_name();
        $rel = $rel !== '' ? $rel : self::dir();
        $opt = self::options();
        if ($rel !== '') {
            $icons = [
                ['src' => asset($rel . '/android-chrome-192x192.png'), 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => asset($rel . '/android-chrome-512x512.png'), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
            ];
            if ($opt['bg'] !== '' && $opt['pad'] >= 10) {           // a padded, opaque icon is safe to mask (Android adaptive icons)
                $icons[] = ['src' => asset($rel . '/android-chrome-512x512.png'), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'];
            }
        } else {
            $icons = [
                ['src' => self::fallback(192), 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => self::fallback(512), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
            ];
        }
        return [
            'name' => $name,
            'short_name' => (string) (brand('site_short_name') ?: (mb_strlen($name) > 12 ? rtrim(mb_substr($name, 0, 12)) : $name)),
            'description' => (string) setting('default_meta_desc', ''),
            'start_url' => (string) (parse_url(base_url('/'), PHP_URL_PATH) ?: '/'),
            'scope' => (string) (parse_url(base_url('/'), PHP_URL_PATH) ?: '/'),
            'display' => 'standalone',
            'background_color' => '#ffffff',
            'theme_color' => Theme::resolve()['brand_color']['value'],
            'lang' => (string) (setting('site_lang', 'en') ?: 'en'),
            'dir' => 'ltr',
            'icons' => $icons,
        ];
    }

    /** URL of the default icon closest to $size: an icon uploaded with the old Favicon field, else the bundled ones. */
    public static function fallback(int $size): string
    {
        $legacy = trim((string) (Settings::raw('brand_favicon') ?? ''));
        if ($legacy !== '') {
            return brand_asset('brand_favicon', 'img/favicon-192.png');
        }
        $file = match (true) {
            $size <= 32 => 'img/favicon-32.png',
            $size === 180 => 'img/apple-touch-icon.png',
            $size <= 192 => 'img/favicon-192.png',
            default => 'img/favicon-512.png',
        };
        return brand_asset('brand_favicon', $file);
    }

    /** URL of the icon for a pixel size (current set when there is one, else the default). */
    public static function src(int $size): string
    {
        $name = match (true) {
            $size <= 16 => 'favicon-16x16.png', $size <= 32 => 'favicon-32x32.png', $size <= 48 => 'favicon-48x48.png',
            $size <= 150 => 'mstile-150x150.png', $size <= 180 => 'apple-touch-icon.png', $size <= 192 => 'android-chrome-192x192.png',
            default => 'android-chrome-512x512.png',
        };
        return self::url($name) ?? self::fallback($size);
    }

    /** Every <link>/<meta> for browser tabs, home screens and tiles (public site, admin, login). */
    public static function tags(): string
    {
        $theme = Theme::resolve()['brand_color']['value'];
        $h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        if (self::active()) {
            $t = '<link rel="icon" href="' . $h((string) self::url('favicon.ico')) . '" sizes="48x48">' . "\n"
               . '<link rel="icon" type="image/png" sizes="32x32" href="' . $h((string) self::url('favicon-32x32.png')) . '">' . "\n"
               . '<link rel="icon" type="image/png" sizes="16x16" href="' . $h((string) self::url('favicon-16x16.png')) . '">' . "\n"
               . '<link rel="icon" type="image/png" sizes="192x192" href="' . $h((string) self::url('android-chrome-192x192.png')) . '">' . "\n"
               . '<link rel="apple-touch-icon" sizes="180x180" href="' . $h((string) self::url('apple-touch-icon.png')) . '">' . "\n"
               . '<meta name="msapplication-config" content="' . $h((string) self::url('browserconfig.xml')) . '">' . "\n";
        } else {
            $t = '<link rel="icon" href="' . $h(self::fallback(192)) . '">' . "\n"
               . '<link rel="apple-touch-icon" href="' . $h(self::fallback(180)) . '">' . "\n";
        }
        return $t . '<link rel="manifest" href="' . $h(base_url('manifest.php')) . '">' . "\n"
            . '<meta name="theme-color" content="' . $h($theme) . '">' . "\n"
            . '<meta name="msapplication-TileColor" content="' . $h($theme) . '">' . "\n";
    }

    // ------------------------------------------------------------------ housekeeping

    /** @return list<array{name:string,size:string,bytes:int}> */
    private static function listing(string $dir): array
    {
        $out = [];
        foreach (array_merge(['favicon.ico'], array_keys(self::PNG_SIZES), ['site.webmanifest', 'browserconfig.xml']) as $f) {
            if (!is_file($dir . '/' . $f)) { continue; }
            $size = $f === 'favicon.ico' ? implode(', ', array_map(static fn ($s) => "{$s}×{$s}", self::icoSizes($dir . '/' . $f)))
                : (isset(self::PNG_SIZES[$f]) ? self::PNG_SIZES[$f] . '×' . self::PNG_SIZES[$f] : '');
            $out[] = ['name' => $f, 'size' => $size, 'bytes' => (int) filesize($dir . '/' . $f)];
        }
        return $out;
    }

    /** Delete every set except $keep (and abandoned temporary folders older than an hour). */
    private static function removeSets(string $keep): void
    {
        $root = APP_ROOT . '/assets/' . self::ROOT;
        foreach (is_dir($root) ? (scandir($root) ?: []) : [] as $e) {
            if ($e === '.' || $e === '..' || !is_dir($root . '/' . $e) || self::ROOT . '/' . $e === $keep) { continue; }
            if (str_starts_with($e, '.tmp-') && @filemtime($root . '/' . $e) > time() - 3600) { continue; }
            if (preg_match('/^(\.tmp-[a-f0-9]+|\d{14}-[a-f0-9]{10})$/', $e)) { self::rmdir($root . '/' . $e); }
        }
    }

    private static function rmdir(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $e) {
            if ($e === '.' || $e === '..') { continue; }
            $f = $dir . '/' . $e;
            is_dir($f) && !is_link($f) ? self::rmdir($f) : @unlink($f);
        }
        @rmdir($dir);
    }

    private static function afterChange(): void
    {
        foreach (glob(APP_ROOT . '/storage/cache/*.cache') ?: [] as $f) {
            if (!str_starts_with(basename($f), 'api_rl_')) { @unlink($f); }
        }
        try { ErrorPages::writeStatic(); } catch (\Throwable) {}
    }
}
