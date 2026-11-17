<?php

declare(strict_types=1);

namespace App;

/**
 * Uploaded media (images) — metadata in the `media` table, files in /assets/uploads.
 */
final class Media
{
    public static function all(int $limit = 200): array
    {
        return Database::select(
            'SELECT id, url, type, alt_text, width, height, size_kb, created_at
               FROM media ORDER BY id DESC LIMIT ' . max(1, $limit)
        );
    }

    public static function find(int $id): ?array
    {
        return Database::selectOne('SELECT * FROM media WHERE id = :id', [':id' => $id]);
    }

    public static function create(array $d): int
    {
        Database::execute(
            "INSERT INTO media (url, type, alt_text, width, height, size_kb, uploaded_by, created_at)
             VALUES (:url, :type, :alt, :w, :h, :kb, :by, NOW())",
            [
                ':url' => $d['url'], ':type' => $d['type'] ?? 'image', ':alt' => $d['alt_text'] ?? '',
                ':w' => (int) ($d['width'] ?? 0), ':h' => (int) ($d['height'] ?? 0),
                ':kb' => (int) ($d['size_kb'] ?? 0), ':by' => $d['uploaded_by'] ?? null,
            ]
        );
        return Database::lastInsertId();
    }

    /** Smaller copies written next to every WebP upload (name-480.webp, name-800.webp) for responsive <img srcset>. */
    public const VARIANT_WIDTHS = [480, 800];

    /** Writes the smaller variants of a WebP image (only widths clearly below the original). Safe to re-run. */
    public static function makeVariants(string $path): void
    {
        if (!preg_match('/\.webp$/i', $path) || !is_file($path) || !function_exists('imagecreatefromwebp') || !function_exists('imagewebp')) {
            return;
        }
        $info = @getimagesize($path);
        if (!$info) {
            return;
        }
        [$w, $h] = [(int) $info[0], (int) $info[1]];
        $src = null;
        foreach (self::VARIANT_WIDTHS as $vw) {
            $out = (string) preg_replace('/\.webp$/i', '-' . $vw . '.webp', $path);
            if ($w <= $vw + 40 || is_file($out)) {
                continue;
            }
            $src ??= @imagecreatefromwebp($path);
            if (!$src) {
                return;
            }
            $vh  = max(1, (int) round($h * $vw / $w));
            $dst = imagecreatetruecolor($vw, $vh);
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
            imagecopyresampled($dst, $src, 0, 0, 0, 0, $vw, $vh, $w, $h);
            @imagewebp($dst, $out, 78);
            imagedestroy($dst);
        }
        if ($src) {
            imagedestroy($src);
        }
    }

    /** Removes the variants of an image that is being deleted. */
    public static function deleteVariants(string $path): void
    {
        foreach (self::VARIANT_WIDTHS as $vw) {
            @unlink((string) preg_replace('/\.webp$/i', '-' . $vw . '.webp', $path));
        }
    }

    /** Delete the DB row; returns the file URL so the caller can unlink it. */
    public static function delete(int $id): ?string
    {
        $m = self::find($id);
        if ($m === null) {
            return null;
        }
        Database::execute('DELETE FROM media WHERE id = :id', [':id' => $id]);
        return (string) $m['url'];
    }

    /**
     * Re-encode an uploaded image in place as WebP: optional centre-crop to $ratio (w/h),
     * width capped at $maxW. Returns [newFileName, width, height], or null to keep the original
     * (GIF, no GD/WebP support, or the image could not be decoded).
     */
    public static function optimize(string $path, int $type, ?float $ratio = null, int $maxW = 1600): ?array
    {
        if ($type === IMAGETYPE_GIF || !function_exists('imagewebp') || !function_exists('imagecreatetruecolor')) {
            return null;
        }
        @ini_set('memory_limit', '384M');   // large phone photos need room to decode
        $src = match ($type) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($path),
            IMAGETYPE_PNG  => @imagecreatefrompng($path),
            IMAGETYPE_WEBP => @imagecreatefromwebp($path),
            default        => null,
        };
        if (!$src) {
            return null;
        }
        if ($type === IMAGETYPE_JPEG && function_exists('exif_read_data')) {   // honour phone camera rotation
            $o = (int) (@exif_read_data($path)['Orientation'] ?? 1);
            $rot = [3 => 180, 6 => -90, 8 => 90][$o] ?? 0;
            if ($rot !== 0 && ($r = imagerotate($src, $rot, 0))) {
                imagedestroy($src);
                $src = $r;
            }
        }
        $sw = imagesx($src);
        $sh = imagesy($src);
        [$cx, $cy, $cw, $ch] = [0, 0, $sw, $sh];
        if ($ratio !== null) {
            if (($sw / $sh) > $ratio) { $cw = (int) round($sh * $ratio); } else { $ch = (int) round($sw / $ratio); }
            $cx = (int) max(0, round(($sw - $cw) / 2));
            $cy = (int) max(0, round(($sh - $ch) / 2));
        }
        $outW = min($cw, $maxW);
        $outH = max(1, (int) round($ch * $outW / $cw));

        $dst = imagecreatetruecolor($outW, $outH);
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        imagecopyresampled($dst, $src, 0, 0, $cx, $cy, $outW, $outH, $cw, $ch);

        $newName = preg_replace('/\.\w+$/', '.webp', basename($path));
        $newPath = dirname($path) . '/' . $newName;
        $ok = imagewebp($dst, $newPath, 82);
        imagedestroy($src);
        imagedestroy($dst);
        if (!$ok || !is_file($newPath) || filesize($newPath) === 0) {
            return null;
        }
        if ($newPath !== $path) {
            @unlink($path);
        }
        return [$newName, $outW, $outH];
    }
}
