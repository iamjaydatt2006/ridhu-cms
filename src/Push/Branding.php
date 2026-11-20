<?php

declare(strict_types=1);

namespace App\Push;

use App\ImageEngine;
use App\SiteIcon;

/**
 * Notification icons and images. The administrator picks or uploads an image (media library); this class writes
 * the size each browser expects into assets/uploads/push/ and returns its site path:
 *
 *   icon   192×192 PNG, the whole image fitted in a square (Chrome, Edge, Firefox; Android crops it to a circle)
 *   badge  96×96 white-on-transparent PNG: Android draws the badge as a single-colour mask in the status bar, so
 *          the shape is taken from transparency, or for an opaque picture from its dark parts
 *   image  JPEG at most 1350 px wide (Chrome / Edge show it at 2:1 and crop the rest)
 *
 * Only images stored on this website are processed (no remote downloads). PNG, JPEG and WebP are accepted.
 */
final class Branding
{
    public const KINDS = ['icon' => 192, 'badge' => 96, 'image' => 1350];
    private const FORMATS = ['png', 'jpeg', 'jpg', 'webp'];

    /** A site path or same-site URL → local file, or null. */
    public static function localFile(string $url): ?string
    {
        $url = trim($url);
        if ($url === '') {
            return null;
        }
        $path = $url;
        if (preg_match('#^https?://#i', $url)) {
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            if ($host !== strtolower((string) parse_url(base_url('/'), PHP_URL_HOST))) {
                return null;
            }
            $path = (string) parse_url($url, PHP_URL_PATH);
        }
        $base = rtrim((string) parse_url(base_url('/'), PHP_URL_PATH), '/');
        if ($base !== '' && str_starts_with($path, $base . '/')) {
            $path = substr($path, strlen($base));
        }
        $path = '/' . ltrim(rawurldecode(preg_replace('/[?#].*$/', '', $path) ?? ''), '/');
        if (!str_starts_with($path, '/assets/') || str_contains($path, '..')) {
            return null;
        }
        $abs = realpath(APP_ROOT . $path);
        return $abs !== false && str_starts_with($abs, realpath(APP_ROOT . '/assets') . '/') && is_file($abs) ? $abs : null;
    }

    /**
     * Generate the notification version of an image.
     * @return array{ok:bool,error?:string,url?:string,width?:int,height?:int,bytes?:int}
     */
    public static function process(string $source, string $kind, string $bg = ''): array
    {
        if (!isset(self::KINDS[$kind])) {
            return ['ok' => false, 'error' => 'Unknown image type.'];
        }
        $file = self::localFile($source);
        if ($file === null) {
            return ['ok' => false, 'error' => 'Choose an image from the media library or upload one (images from other websites are not processed).'];
        }
        $p = ImageEngine::probe($file);
        if ($p === null || !in_array($p['format'], self::FORMATS, true)) {
            return ['ok' => false, 'error' => 'Use a PNG, JPEG or WebP image.'];
        }
        $min = $kind === 'image' ? 360 : ($kind === 'badge' ? 48 : 96);
        if (min((int) $p['width'], (int) $p['height']) < $min) {
            return ['ok' => false, 'error' => "The image is {$p['width']}×{$p['height']} pixels; use at least {$min}×{$min}."];
        }
        $dir = APP_ROOT . '/assets/uploads/push';
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            return ['ok' => false, 'error' => 'The folder assets/uploads/push could not be created.'];
        }
        $name = $kind . '-' . substr(hash('sha256', $kind . '|' . $bg . '|' . hash_file('sha256', $file)), 0, 12) . ($kind === 'image' ? '.jpg' : '.png');
        $out = $dir . '/' . $name;
        try {
            if ($kind === 'image') {
                $r = ImageEngine::render($file, $out, 'jpg', ['max_width' => self::KINDS['image']], 82);
                if (!$r['ok']) {
                    return ['ok' => false, 'error' => 'The image could not be converted: ' . $r['error']];
                }
            } else {
                SiteIcon::square($file, $out, self::KINDS[$kind], 'contain', $kind === 'icon' && preg_match('/^#[0-9a-f]{6}$/i', $bg) ? strtolower($bg) : '', $kind === 'badge' ? 4 : 0);
                if ($kind === 'badge') {
                    self::mask($out);
                }
            }
        } catch (\Throwable $e) {
            @unlink($out);
            return ['ok' => false, 'error' => $e->getMessage()];
        }
        $info = @getimagesize($out);
        if ($info === false) {
            @unlink($out);
            return ['ok' => false, 'error' => 'The generated file could not be verified.'];
        }
        return ['ok' => true, 'url' => '/assets/uploads/push/' . $name, 'width' => (int) $info[0], 'height' => (int) $info[1], 'bytes' => (int) filesize($out)];
    }

    /** Turn a square PNG into a white silhouette on transparency (the Android status-bar badge). */
    private static function mask(string $png): void
    {
        if (function_exists('imagecreatefrompng')) {
            $im = imagecreatefrompng($png);
            if ($im === false) {
                throw new \RuntimeException('The badge could not be read.');
            }
            $w = imagesx($im);
            $h = imagesy($im);
            $transparent = false;
            for ($y = 0; $y < $h && !$transparent; $y += 2) {
                for ($x = 0; $x < $w; $x += 2) {
                    if (((imagecolorat($im, $x, $y) >> 24) & 0x7F) > 20) { $transparent = true; break; }
                }
            }
            $out = imagecreatetruecolor($w, $h);
            imagealphablending($out, false);
            imagesavealpha($out, true);
            for ($y = 0; $y < $h; $y++) {
                for ($x = 0; $x < $w; $x++) {
                    $c = imagecolorat($im, $x, $y);
                    $a = 127 - (($c >> 24) & 0x7F);                                      // 0..127 opacity
                    if (!$transparent) {                                                 // opaque picture: dark = shape
                        $lum = (0.299 * (($c >> 16) & 255) + 0.587 * (($c >> 8) & 255) + 0.114 * ($c & 255)) / 255;
                        $a = (int) round(127 * max(0.0, min(1.0, (0.85 - $lum) / 0.6)));
                    }
                    imagesetpixel($out, $x, $y, imagecolorallocatealpha($out, 255, 255, 255, 127 - max(0, min(127, $a))));
                }
            }
            imagepng($out, $png, 9);
            return;
        }
        $im = new \Imagick($png);
        $it = $im->getPixelIterator();
        foreach ($it as $row) {
            foreach ($row as $px) {
                $a = $px->getColorValue(\Imagick::COLOR_ALPHA);
                $px->setColor('rgba(255,255,255,' . round($a, 3) . ')');
            }
            $it->syncIterator();
        }
        $im->writeImage('png32:' . $png);
    }
}
