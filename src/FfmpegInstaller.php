<?php

declare(strict_types=1);

namespace App;

/**
 * Installs ffmpeg and ffprobe inside the CMS (storage/bin/), for servers that do not provide them (shared hosting).
 * Admin → Media Settings → "Install ffmpeg". App\ImageEngine and App\StoryMedia use these copies when the system has
 * none of its own (a system ffmpeg in /usr/bin or /usr/local/bin is always preferred).
 *
 * Source: the static Linux builds published by the ffmpeg-static project
 * (https://github.com/eugeneware/ffmpeg-static, release RELEASE: FFmpeg 7.0.2 static builds by John Van Sickle, GPL).
 * The release and the SHA-256 of
 * every file are pinned here: a download that does not match is discarded. Each program is unpacked to a temporary
 * file, made executable, checked by running "-version", and only then moved into place (atomic rename). The folder is
 * denied to the web by storage/.htaccess, kept by deployments (storage/ is never overwritten) and not part of backups.
 * Needs: Linux on x86_64 or arm64, PHP proc_open, outgoing HTTPS (curl) and about 160 MB of disk space.
 */
final class FfmpegInstaller
{
    public const RELEASE = 'b6.1.1';
    private const BASE = 'https://github.com/eugeneware/ffmpeg-static/releases/download/';
    /** arch => program => [asset, size of the .gz, sha256 of the .gz] */
    private const ASSETS = [
        'x64' => [
            'ffmpeg'  => ['ffmpeg-linux-x64.gz', 29354986, 'bfe8a8fc511530457b528c48d77b5737527b504a3797a9bc4866aeca69c2dffa'],
            'ffprobe' => ['ffprobe-linux-x64.gz', 29276839, '25d9b6ccb05e3d9de9e04e31e2506d8dd7f9f0418981965ac6df12e8d3afd067'],
        ],
        'arm64' => [
            'ffmpeg'  => ['ffmpeg-linux-arm64.gz', 25568691, '754a678672298bc68156adff58aa7385a592c2b30b1d0ae8750c45c915c4bac0'],
            'ffprobe' => ['ffprobe-linux-arm64.gz', 25493573, '2ab6aba60ee84412dff9188720703376cb4e7aaf7e0b5e43aa8249f2acae5bf8'],
        ],
    ];

    /** Tests only: a local folder with the .gz files instead of downloading. */
    public static ?string $source = null;

    public static function dir(): string
    {
        return APP_ROOT . '/storage/bin';
    }

    /** Path of an installed program, or ''. */
    public static function path(string $name): string
    {
        $f = self::dir() . '/' . $name;
        return in_array($name, ['ffmpeg', 'ffprobe'], true) && is_file($f) && is_executable($f) ? $f : '';
    }

    public static function arch(): string
    {
        return match (strtolower(php_uname('m'))) {
            'x86_64', 'amd64' => 'x64',
            'aarch64', 'arm64' => 'arm64',
            default => '',
        };
    }

    /** What the page shows: system copies, CMS copies, whether installing is possible here and why not. */
    public static function status(): array
    {
        $sys = [];
        foreach (['ffmpeg', 'ffprobe'] as $n) {
            foreach (['/usr/bin/', '/usr/local/bin/', '/opt/homebrew/bin/'] as $d) {
                if (is_file($d . $n) && is_executable($d . $n)) { $sys[$n] = $d . $n; break; }
            }
        }
        $meta = is_file(self::dir() . '/ffmpeg.json') ? (json_decode((string) file_get_contents(self::dir() . '/ffmpeg.json'), true) ?: []) : [];
        return [
            'system' => $sys,
            'bundled' => ['ffmpeg' => self::path('ffmpeg'), 'ffprobe' => self::path('ffprobe')],
            'meta' => $meta,
            'problems' => self::problems(),
        ];
    }

    /** Reasons the CMS can not install ffmpeg on this server (empty: it can). @return list<string> */
    public static function problems(): array
    {
        $p = [];
        if (PHP_OS_FAMILY !== 'Linux') {
            $p[] = 'Installing is only possible on Linux servers (this one runs ' . PHP_OS_FAMILY . ').';
        } elseif (self::arch() === '') {
            $p[] = 'This server\'s processor (' . php_uname('m') . ') has no prebuilt ffmpeg; ask the host to install it.';
        }
        if (!function_exists('proc_open')) {
            $p[] = 'PHP may not start programs here (proc_open is disabled), so ffmpeg could not be used even if installed.';
        }
        if (self::$source === null && !Http::curlUsable()) {
            $p[] = 'The PHP cURL extension (with curl_exec allowed) is needed to download it.';
        }
        if (!is_dir(self::dir()) ? !is_writable(dirname(self::dir())) : !is_writable(self::dir())) {
            $p[] = 'The folder storage/ is not writable.';
        }
        $free = @disk_free_space(APP_ROOT . '/storage');
        if ($free !== false && $free < 200 * 1048576) {
            $p[] = 'Less than 200 MB of disk space is free (about 160 MB are needed).';
        }
        return $p;
    }

    /**
     * Download, verify and install ffmpeg and ffprobe.
     * @return array{ok:bool,message:string,version?:string}
     */
    public static function install(): array
    {
        if (($p = self::problems()) !== []) {
            return ['ok' => false, 'message' => implode(' ', $p)];
        }
        @set_time_limit(600);
        $dir = self::dir();
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            return ['ok' => false, 'message' => 'storage/bin could not be created.'];
        }
        $lock = @fopen($dir . '/.install.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            return ['ok' => false, 'message' => 'An installation is already running. Wait a few minutes and reload the page.'];
        }
        $tmpFiles = [];
        try {
            $arch = self::arch();
            $ready = [];
            foreach (self::ASSETS[$arch] as $name => [$asset, $size, $sha]) {
                $gz = $dir . '/.' . $name . '.gz.part';
                $bin = $dir . '/.' . $name . '.new';
                $tmpFiles[] = $gz;
                $tmpFiles[] = $bin;
                $err = self::fetch($asset, $gz, $size);
                if ($err !== '') {
                    return ['ok' => false, 'message' => $name . ': ' . $err];
                }
                if (!hash_equals($sha, (string) hash_file('sha256', $gz))) {
                    return ['ok' => false, 'message' => $name . ': the downloaded file does not match its published checksum, so it was discarded.'];
                }
                if (!self::gunzip($gz, $bin)) {
                    return ['ok' => false, 'message' => $name . ': the download could not be unpacked.'];
                }
                @unlink($gz);
                @chmod($bin, 0755);
                [$code, $out, $e] = ImageEngine::run([$bin, '-version'], 30);
                if ($code !== 0 || !str_contains($out, 'version')) {
                    return ['ok' => false, 'message' => $name . ' does not run on this server' . ($code === -1 ? ' (programs can not be started)' : ' (exit ' . $code . ': ' . mb_substr(trim($e), 0, 120) . ')') . '. Some hosts do not allow running programs from the website folder.'];
                }
                $ready[$name] = [$bin, (string) strtok($out, "\n")];
            }
            foreach ($ready as $name => [$bin]) {
                if (!@rename($bin, $dir . '/' . $name)) {
                    return ['ok' => false, 'message' => $name . ' could not be moved into storage/bin.'];
                }
            }
            $version = $ready['ffmpeg'][1];
            file_put_contents($dir . '/ffmpeg.json', (string) json_encode(['release' => self::RELEASE, 'arch' => $arch, 'version' => $version, 'installed_at' => date('c')], JSON_UNESCAPED_SLASHES));
            ImageEngine::reset();
            Media::log(null, 'settings', 'ffmpeg installed in storage/bin: ' . $version);
            return ['ok' => true, 'message' => 'ffmpeg and ffprobe are installed: ' . $version . '.', 'version' => $version];
        } catch (\Throwable $e) {
            error_log('[ffmpeg-install] ' . $e->getMessage());
            return ['ok' => false, 'message' => 'The installation failed: ' . mb_substr($e->getMessage(), 0, 200)];
        } finally {
            foreach ($tmpFiles as $f) {
                if (is_file($f)) { @unlink($f); }
            }
            flock($lock, LOCK_UN);
            fclose($lock);
            @unlink($dir . '/.install.lock');
        }
    }

    /** Remove the CMS copies (a system ffmpeg is not touched). */
    public static function remove(): void
    {
        foreach (['ffmpeg', 'ffprobe', 'ffmpeg.json'] as $f) {
            @unlink(self::dir() . '/' . $f);
        }
        ImageEngine::reset();
        Media::log(null, 'settings', 'ffmpeg removed from storage/bin.');
    }

    /** Download one asset to $to (streamed, size-checked). Returns '' or an error. */
    private static function fetch(string $asset, string $to, int $size): string
    {
        if (self::$source !== null) {
            return @copy(rtrim(self::$source, '/') . '/' . $asset, $to) ? '' : 'test source missing';
        }
        $fh = @fopen($to, 'wb');
        if ($fh === false) {
            return 'could not write a temporary file';
        }
        $ch = curl_init(self::BASE . self::RELEASE . '/' . $asset);
        curl_setopt_array($ch, [
            CURLOPT_FILE => $fh, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_CONNECTTIMEOUT => 20, CURLOPT_TIMEOUT => 480, CURLOPT_FAILONERROR => true,
            CURLOPT_USERAGENT => 'RidhuCMS-ffmpeg-installer',
        ]);
        $ok = curl_exec($ch);
        $err = $ok ? '' : 'download failed (' . curl_error($ch) . ')';
        curl_close($ch);
        fclose($fh);
        if ($err === '' && filesize($to) !== $size) {
            $err = 'the download is incomplete (' . (int) filesize($to) . ' of ' . $size . ' bytes)';
        }
        return $err;
    }

    private static function gunzip(string $gz, string $to): bool
    {
        $in = @gzopen($gz, 'rb');
        $out = @fopen($to, 'wb');
        if ($in === false || $out === false) {
            return false;
        }
        while (!gzeof($in)) {
            $chunk = gzread($in, 1048576);
            if ($chunk === false || fwrite($out, $chunk) === false) {
                gzclose($in);
                fclose($out);
                return false;
            }
        }
        gzclose($in);
        fclose($out);
        return filesize($to) > 1048576;
    }
}
