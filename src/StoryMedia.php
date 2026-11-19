<?php

declare(strict_types=1);

namespace App;

/**
 * Video and caption uploads for web stories. Images use Media::storeUpload (type, size and dimension checks,
 * duplicate detection, metadata). Videos are checked by their bytes (finfo and ffprobe), made ready for
 * streaming with ffmpeg and given a poster image. Nothing here trusts the file name or the browser's MIME type.
 */
final class StoryMedia
{
    public const MAX_VIDEO_BYTES = 30 * 1024 * 1024;
    public const MAX_SECONDS = 60;
    public const MAX_VTT_BYTES = 200 * 1024;

    private static function bin(string $name): string
    {
        foreach (['/usr/bin/', '/usr/local/bin/', '/opt/homebrew/bin/'] as $d) {
            if (is_file($d . $name) && is_executable($d . $name)) {
                return $d . $name;
            }
        }
        return '';
    }

    /** @return array{ok:bool,reason:string} */
    public static function available(): array
    {
        if (!function_exists('proc_open')) { return ['ok' => false, 'reason' => 'PHP may not start programs on this server.']; }
        if (self::bin('ffmpeg') === '' || self::bin('ffprobe') === '') { return ['ok' => false, 'reason' => 'ffmpeg and ffprobe are not installed on the server.']; }
        return ['ok' => true, 'reason' => ''];
    }

    /** Run a program with arguments (no shell). @return array{0:int,1:string,2:string} exit code, stdout, stderr */
    private static function run(array $cmd, int $timeout = 90): array
    {
        $p = @proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['PATH' => '/usr/bin:/usr/local/bin', 'HOME' => sys_get_temp_dir()]);
        if (!is_resource($p)) {
            return [-1, '', 'could not start'];
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $out = $err = '';
        $end = microtime(true) + $timeout;
        do {
            $out .= (string) stream_get_contents($pipes[1]);
            $err .= (string) stream_get_contents($pipes[2]);
            $st = proc_get_status($p);
            if (!$st['running']) { break; }
            usleep(50000);
        } while (microtime(true) < $end);
        $running = proc_get_status($p)['running'];
        if ($running) { proc_terminate($p, 9); }
        $out .= (string) stream_get_contents($pipes[1]);
        $err .= (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        $code = proc_close($p);
        return [$running ? -2 : (int) ($st['exitcode'] ?? $code), $out, $err];
    }

    /**
     * Store an uploaded video: verify, remux for streaming, make a poster. Returns what the editor needs.
     * @param array<string,mixed> $file one $_FILES entry
     * @return array{url:string,poster:string,duration:float,width:int,height:int,size_kb:int,duplicate:bool,warnings:list<string>}
     * @throws \RuntimeException
     */
    public static function storeVideo(array $file, ?int $userId): array
    {
        $av = self::available();
        if (!$av['ok']) {
            throw new \RuntimeException('Video upload is not available: ' . $av['reason'] . ' Use an https:// address instead.');
        }
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new \RuntimeException('The upload failed. The server accepts files up to ' . ini_get('upload_max_filesize') . '.');
        }
        $limit = min(self::MAX_VIDEO_BYTES, self::iniBytes((string) ini_get('upload_max_filesize')));
        if ((int) ($file['size'] ?? 0) > $limit) {
            throw new \RuntimeException('The video is larger than ' . round($limit / 1048576) . ' MB.');
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            throw new \RuntimeException('Invalid upload.');
        }
        $mime = (string) finfo_file(finfo_open(FILEINFO_MIME_TYPE), $tmp);
        if (!in_array($mime, ['video/mp4', 'video/webm'], true)) {
            throw new \RuntimeException('Only MP4 (H.264) and WebM videos are accepted. This file looks like ' . ($mime ?: 'an unknown type') . '.');
        }
        [$code, $json] = self::run([self::bin('ffprobe'), '-v', 'error', '-print_format', 'json', '-show_format', '-show_streams', $tmp], 30);
        $pr = json_decode($json, true);
        if ($code !== 0 || !is_array($pr) || empty($pr['streams'])) {
            throw new \RuntimeException('The file could not be read as a video.');
        }
        $vs = null;
        foreach ($pr['streams'] as $st) {
            if (($st['codec_type'] ?? '') === 'video' && $vs === null && ($st['disposition']['attached_pic'] ?? 0) == 0) { $vs = $st; }
        }
        if ($vs === null) {
            throw new \RuntimeException('The file has no video track.');
        }
        $codec = (string) ($vs['codec_name'] ?? '');
        $ok = $mime === 'video/mp4' ? $codec === 'h264' : in_array($codec, ['vp8', 'vp9', 'av1'], true);
        if (!$ok) {
            throw new \RuntimeException('The video is encoded as ' . ($codec ?: 'an unknown codec') . '. Use MP4 with H.264, or WebM with VP8, VP9 or AV1.');
        }
        $dur = (float) ($pr['format']['duration'] ?? $vs['duration'] ?? 0);
        if ($dur <= 0 || $dur > self::MAX_SECONDS) {
            throw new \RuntimeException('Videos must be between 1 and ' . self::MAX_SECONDS . ' seconds long. This one is ' . round($dur) . ' seconds.');
        }
        $w = (int) ($vs['width'] ?? 0);
        $h = (int) ($vs['height'] ?? 0);
        if ($w < 2 || $h < 2 || $w > 4096 || $h > 4096) {
            throw new \RuntimeException('The video size (' . $w . ' x ' . $h . ') is not supported.');
        }
        $warnings = [];
        if ($w >= $h) { $warnings[] = 'The video is landscape. Stories are 9:16, so it will be cropped; a portrait video looks best.'; }
        if ($dur > 15) { $warnings[] = 'The video is ' . round($dur) . ' seconds. Short clips of 15 seconds or less work best in stories.'; }
        if ($h < 720 && $w < 720) { $warnings[] = 'The video is small (' . $w . ' x ' . $h . '). 720 px or more on the short side is recommended.'; }

        $sha1 = (string) sha1_file($tmp);
        if (($dup = Database::selectOne("SELECT url, width, height, size_kb, title FROM media WHERE sha1 = :h AND type = 'video' LIMIT 1", [':h' => $sha1])) && is_file(APP_ROOT . '/' . ltrim((string) $dup['url'], '/'))) {
            return ['url' => '/' . ltrim((string) $dup['url'], '/'), 'poster' => self::posterFor((string) $dup['url']), 'duration' => $dur, 'width' => (int) $dup['width'], 'height' => (int) $dup['height'], 'size_kb' => (int) $dup['size_kb'], 'duplicate' => true, 'warnings' => $warnings];
        }

        $dir = APP_ROOT . '/assets/uploads/stories';
        if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
            throw new \RuntimeException('Could not create the uploads folder.');
        }
        $base = Media::fileBase(pathinfo((string) ($file['name'] ?? 'video'), PATHINFO_FILENAME)) ?: 'video';
        $ext  = $mime === 'video/webm' ? 'webm' : 'mp4';
        $stem = $base . '-' . time() . '-' . bin2hex(random_bytes(2));
        $out  = $dir . '/' . $stem . '.' . $ext;
        // Copy the streams without re-encoding; move the index to the front (plays before it is fully downloaded); drop metadata and extra tracks.
        $args = [self::bin('ffmpeg'), '-y', '-v', 'error', '-i', $tmp, '-map', '0:v:0', '-map', '0:a:0?', '-map_metadata', '-1', '-c', 'copy'];
        if ($ext === 'mp4') { array_push($args, '-movflags', '+faststart'); }
        $args[] = $out;
        // Optional watermark (Media Settings → Watermark → videos): re-encode with the overlay; when that fails, fall back to the plain copy.
        $wm = MediaSettings::on('media_wm_video') ? Watermark::layout($w, $h) : null;
        $c2 = 1;
        if ($wm !== null) {
            $tmpFiles = [];
            $in = [self::bin('ffmpeg'), '-y', '-v', 'error', '-i', $tmp];
            if ($wm['logo'] !== '') { array_push($in, '-i', $wm['logo']); }
            $vcodec = $ext === 'webm' ? ['-c:v', 'libvpx-vp9', '-b:v', '0', '-crf', '33', '-row-mt', '1', '-deadline', 'good', '-cpu-used', '4']
                                      : ['-c:v', 'libx264', '-preset', 'veryfast', '-crf', '23', '-pix_fmt', 'yuv420p', '-movflags', '+faststart'];
            $wmArgs = array_merge($in, ['-filter_complex', '[0:v:0]null[v0];' . Watermark::ffmpegGraph($wm, 'v0', 'vout', 1, $tmpFiles),
                '-map', '[vout]', '-map', '0:a:0?', '-map_metadata', '-1'], $vcodec, ['-c:a', 'copy', $out]);
            [$c2, , $e2] = self::run($wmArgs, 600);
            array_map('unlink', $tmpFiles);
            if ($c2 !== 0 || !is_file($out) || filesize($out) < 1024) {
                @unlink($out);
                $warnings[] = 'The watermark could not be added to this video, so it was saved without one' . ($c2 === -2 ? ' (re-encoding took too long).' : '.');
                $c2 = 1;
            }
        }
        if ($c2 !== 0) {
            [$c2, , $e2] = self::run($args, 120);
        }
        if ($c2 !== 0 || !is_file($out) || filesize($out) < 1024) {
            @unlink($out);
            throw new \RuntimeException('The video could not be processed.');
        }
        // Poster: a frame from near the start, at most 720 px wide.
        $poster = $dir . '/' . $stem . '-poster.jpg';
        [$c3] = self::run([self::bin('ffmpeg'), '-y', '-v', 'error', '-ss', (string) min(1.0, $dur / 2), '-i', $out, '-frames:v', '1', '-vf', "scale='min(720,iw)':-2", '-q:v', '3', $poster], 60);
        $posterUrl = $c3 === 0 && is_file($poster) ? '/assets/uploads/stories/' . $stem . '-poster.jpg' : '';
        if ($posterUrl === '') {
            $warnings[] = 'A poster image could not be made. Choose one yourself; AMP needs a poster for every video.';
        }
        $url = '/assets/uploads/stories/' . $stem . '.' . $ext;
        Database::execute(
            "INSERT INTO media (url, type, alt_text, width, height, size_kb, uploaded_by, sha1, original_name, title, mime, created_at)
             VALUES (:u, 'video', '', :w, :h, :k, :by, :s, :o, :t, :m, NOW())",
            [':u' => ltrim($url, '/'), ':w' => $w, ':h' => $h, ':k' => (int) round(filesize($out) / 1024), ':by' => $userId, ':s' => $sha1, ':o' => mb_substr((string) ($file['name'] ?? ''), 0, 255), ':t' => ucfirst(str_replace('-', ' ', $base)), ':m' => $mime]
        );
        if ($posterUrl !== '') {
            Database::execute(
                "INSERT INTO media (url, type, alt_text, width, height, size_kb, uploaded_by, sha1, original_name, title, mime, created_at)
                 VALUES (:u, 'image', '', :w, :h, :k, :by, :s, :o, 'Video poster', 'image/jpeg', NOW())",
                [':u' => ltrim($posterUrl, '/'), ':w' => min(720, $w), ':h' => (int) round($h * min(720, $w) / max(1, $w)), ':k' => (int) round(filesize($poster) / 1024), ':by' => $userId, ':s' => sha1_file($poster) ?: null, ':o' => $stem . '-poster.jpg']
            );
        }
        return ['url' => $url, 'poster' => $posterUrl, 'duration' => round($dur, 1), 'width' => $w, 'height' => $h, 'size_kb' => (int) round(filesize($out) / 1024), 'duplicate' => false, 'warnings' => $warnings];
    }

    /** Poster file next to a stored video, as a root-relative address, or ''. */
    private static function posterFor(string $videoUrl): string
    {
        $p = '/' . ltrim((string) preg_replace('/\.(mp4|webm)$/', '-poster.jpg', $videoUrl), '/');
        return is_file(APP_ROOT . $p) ? $p : '';
    }

    /** A WebVTT caption file. @throws \RuntimeException */
    public static function storeCaptions(array $file): array
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
            throw new \RuntimeException('The upload failed.');
        }
        if ((int) $file['size'] > self::MAX_VTT_BYTES) {
            throw new \RuntimeException('Caption files must be 200 KB or smaller.');
        }
        $txt = (string) file_get_contents((string) $file['tmp_name']);
        $txt = preg_replace('/^\xEF\xBB\xBF/', '', $txt) ?? $txt;
        if (!mb_check_encoding($txt, 'UTF-8') || !str_starts_with($txt, 'WEBVTT') || !preg_match('/\d{2}:\d{2}[.:]\d{2,3}\s+-->\s+\d{2}:\d{2}/', $txt)) {
            throw new \RuntimeException('This is not a WebVTT caption file (it must start with WEBVTT and contain timings).');
        }
        $clean = (string) preg_replace('/<\s*\/?\s*(script|iframe|object|embed)[^>]*>/i', '', $txt);   // cues may only carry text and basic tags
        $dir = APP_ROOT . '/assets/uploads/stories';
        if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
            throw new \RuntimeException('Could not create the uploads folder.');
        }
        $name = (Media::fileBase(pathinfo((string) $file['name'], PATHINFO_FILENAME)) ?: 'captions') . '-' . time() . '-' . bin2hex(random_bytes(2)) . '.vtt';
        file_put_contents($dir . '/' . $name, $clean);
        return ['url' => '/assets/uploads/stories/' . $name];
    }

    private static function iniBytes(string $v): int
    {
        $n = (int) $v;
        return match (strtolower(substr(trim($v), -1))) { 'g' => $n * 1073741824, 'm' => $n * 1048576, 'k' => $n * 1024, default => $n ?: PHP_INT_MAX };
    }
}
