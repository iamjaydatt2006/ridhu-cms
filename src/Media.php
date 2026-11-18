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

    /** Edit the descriptive fields of one library image. Empty values are stored as NULL (alt text as ''). */
    public static function updateMeta(int $id, array $d): bool
    {
        $t = static fn (string $k, int $max): ?string => ($v = trim(mb_substr((string) ($d[$k] ?? ''), 0, $max))) !== '' ? $v : null;
        $n = Database::execute(
            'UPDATE media SET alt_text = :alt, title = :title, caption = :cap, description = :descr WHERE id = :id',
            [':alt' => (string) $t('alt_text', 255), ':title' => $t('title', 255), ':cap' => $t('caption', 500), ':descr' => $t('description', 2000), ':id' => $id]
        );
        SitemapStore::dirty(['image']);
        return $n >= 0 && self::find($id) !== null;
    }

    public static function create(array $d): int
    {
        Database::execute(
            "INSERT INTO media (url, type, alt_text, caption, width, height, size_kb, uploaded_by, created_at,
                                sha1, original_name, title, description, credit, source, mime, article_id)
             VALUES (:url, :type, :alt, :cap, :w, :h, :kb, :by, NOW(), :sha1, :orig, :title, :descr, :credit, :src, :mime, :aid)",
            [
                ':url' => $d['url'], ':type' => $d['type'] ?? 'image', ':alt' => $d['alt_text'] ?? '', ':cap' => $d['caption'] ?? null,
                ':w' => (int) ($d['width'] ?? 0), ':h' => (int) ($d['height'] ?? 0),
                ':kb' => (int) ($d['size_kb'] ?? 0), ':by' => $d['uploaded_by'] ?? null,
                ':sha1' => $d['sha1'] ?? null, ':orig' => $d['original_name'] ?? null, ':title' => $d['title'] ?? null,
                ':descr' => $d['description'] ?? null, ':credit' => $d['credit'] ?? null, ':src' => $d['source'] ?? null,
                ':mime' => $d['mime'] ?? null, ':aid' => !empty($d['article_id']) ? (int) $d['article_id'] : null,
            ]
        );
        return Database::lastInsertId();
    }

    public const MAX_BYTES = 2 * 1024 * 1024;
    private const TYPES = [IMAGETYPE_JPEG => ['jpg', 'image/jpeg'], IMAGETYPE_PNG => ['png', 'image/png'],
                           IMAGETYPE_GIF => ['gif', 'image/gif'], IMAGETYPE_WEBP => ['webp', 'image/webp']];

    /**
     * Store one uploaded image ($_FILES entry) — the single upload path for the media library, the editor
     * image button and CKEditor. Validates size, that it really is an upload and that the BYTES are a
     * JPEG/PNG/GIF/WebP (getimagesize + finfo must agree); re-encodes to WebP (resize/crop, metadata
     * stripped); writes 480/800px variants; and records metadata.
     *
     * File name: "{descriptive-words}-{unix timestamp}.webp" (from $opt['hint'] or the original file name),
     * made unique. The same image uploaded twice (identical bytes, SHA-1) is not stored again: the existing
     * file is returned with 'duplicate' => true.
     *
     * @param array{ratio?:?float,max_w?:int,by?:?int,hint?:string,alt?:string,caption?:string,credit?:string,title?:string,article_id?:?int} $opt
     * @return array{id:int,url:string,width:int,height:int,duplicate:bool}
     * @throws \RuntimeException with a message for the editor
     */
    public static function storeUpload(array $file, array $opt = []): array
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new \RuntimeException('Upload failed — the file may be larger than the server limit (' . ini_get('upload_max_filesize') . ').');
        }
        if (($file['size'] ?? 0) > self::MAX_BYTES) {
            throw new \RuntimeException('Maximum file size is 2 MB.');
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            throw new \RuntimeException('Invalid upload.');
        }
        $info = @getimagesize($tmp);
        $mime = function_exists('finfo_open') ? (string) finfo_file(finfo_open(FILEINFO_MIME_TYPE), $tmp) : '';
        if ($info === false || !isset(self::TYPES[$info[2]]) || ($mime !== '' && $mime !== self::TYPES[$info[2]][1])) {
            throw new \RuntimeException('Only real JPG, PNG, GIF or WebP images are allowed.');
        }
        if ((int) $info[0] < 1 || (int) $info[1] < 1 || (int) $info[0] * (int) $info[1] > 40_000_000) {
            throw new \RuntimeException('Image dimensions are not supported.');
        }

        $sha1 = sha1_file($tmp) ?: null;
        if ($sha1 !== null && ($dup = Database::selectOne('SELECT id, url, width, height FROM media WHERE sha1 = :h ORDER BY id LIMIT 1', [':h' => $sha1]))
                && is_file(APP_ROOT . '/' . ltrim((string) $dup['url'], '/'))) {
            return ['id' => (int) $dup['id'], 'url' => '/' . ltrim((string) $dup['url'], '/'), 'width' => (int) $dup['width'], 'height' => (int) $dup['height'], 'duplicate' => true];
        }

        $dir = APP_ROOT . '/assets/uploads';
        if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
            throw new \RuntimeException('Could not create the uploads folder.');
        }
        $orig = (string) ($file['name'] ?? '');
        $base = self::fileBase((string) (($opt['hint'] ?? '') ?: pathinfo($orig, PATHINFO_FILENAME)));
        $ext  = self::TYPES[$info[2]][0];
        $name = self::uniqueName($dir, $base . '-' . time(), $ext);
        if (!move_uploaded_file($tmp, $dir . '/' . $name)) {
            throw new \RuntimeException('Could not save the uploaded file (is /assets/uploads writable?).');
        }
        [$w, $h] = [(int) $info[0], (int) $info[1]];
        $outMime = self::TYPES[$info[2]][1];
        $opt2 = self::optimize($dir . '/' . $name, (int) $info[2], $opt['ratio'] ?? null, (int) ($opt['max_w'] ?? 1600));
        if ($opt2 !== null) {
            [$name, $w, $h] = $opt2;
            $outMime = 'image/webp';
            self::makeVariants($dir . '/' . $name);   // 480 / 800 px copies for phones (srcset)
        }
        $id = self::create([
            'url' => 'assets/uploads/' . $name, 'type' => 'image', 'alt_text' => trim((string) ($opt['alt'] ?? '')),
            'caption' => trim((string) ($opt['caption'] ?? '')) ?: null, 'credit' => trim((string) ($opt['credit'] ?? '')) ?: null,
            'title' => trim((string) ($opt['title'] ?? '')) ?: ucfirst(str_replace('-', ' ', $base)),
            'width' => $w, 'height' => $h, 'size_kb' => (int) round(filesize($dir . '/' . $name) / 1024),
            'uploaded_by' => $opt['by'] ?? null, 'sha1' => $sha1, 'original_name' => mb_substr($orig, 0, 255), 'mime' => $outMime,
            'article_id' => $opt['article_id'] ?? null,
        ]);
        return ['id' => $id, 'url' => '/assets/uploads/' . $name, 'width' => $w, 'height' => $h, 'duplicate' => false];
    }

    /** Descriptive, URL-safe file stem: lowercase ASCII words joined by hyphens, max 60 chars. */
    public static function fileBase(string $text): string
    {
        $b = slugify($text);
        $b = (string) preg_replace('/^(img|image|dsc|pxl|photo|screenshot|whatsapp-image|up)[-_]?\d*[-_]?/i', '', $b);   // camera junk
        $b = trim(mb_substr($b, 0, 60), '-');
        return $b !== '' && !preg_match('/^\d+$/', $b) ? $b : 'image';
    }

    /** "<stem>.<ext>" that collides with no existing file (incl. the .webp it may become). */
    private static function uniqueName(string $dir, string $stem, string $ext): string
    {
        $n = 1;
        $try = $stem;
        while (is_file("$dir/$try.$ext") || is_file("$dir/$try.webp")) {
            $try = $stem . '-' . (++$n);
        }
        return "$try.$ext";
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
        SitemapStore::dirty(['image']);   // sitemaps and feeds follow content changes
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
