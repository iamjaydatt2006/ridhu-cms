<?php

declare(strict_types=1);

/**
 * Infrastructure\Fs + Infrastructure\Storage checks (the shared filesystem layer every update,
 * backup and restore writer now uses). No database, no web server: a temp folder and the classes.
 *
 *   php tools/infrastructure-test.php
 *
 * Exit code 0 only when every check passed. The zero-progress stall checks reproduce the exact
 * production failure of 1.9.0/1.9.1 updates: a single fwrite() that returns 0 was reported as
 * "The disk is full: unpacking stopped." while the server had terabytes free.
 */

$root = dirname(__DIR__);
require $root . '/src/Infrastructure/Fs.php';
require $root . '/src/Infrastructure/Storage.php';

use App\Infrastructure\Fs;
use App\Infrastructure\Storage;

$pool = sys_get_temp_dir() . '/ridhu-infra-test-' . bin2hex(random_bytes(4));
@mkdir($pool, 0700, true);
$pass = 0;
$fail = 0;
$check = static function (bool $ok, string $msg) use (&$pass, &$fail): void {
    if ($ok) {
        $pass++;
        echo "  ok   $msg\n";
    } else {
        $fail++;
        echo "  FAIL $msg\n";
    }
};

/** A stream wrapper whose first N writes return 0 (transient filesystem stall). */
final class RdStall
{
    public $context;
    private string $data = '';
    public static int $stalls = 0;
    public static string $sink = '';

    public function stream_open($p, $m, $o, &$op): bool
    {
        $this->data = '';
        return true;
    }

    public function stream_write($data): int
    {
        if (self::$stalls > 0) {
            self::$stalls--;
            return 0;
        }
        $this->data .= $data;
        self::$sink = $this->data;
        return strlen($data);
    }

    public function stream_read($n): string
    {
        $r = substr($this->data, 0, $n);
        $this->data = substr($this->data, strlen($r));
        return $r;
    }

    public function stream_eof(): bool
    {
        return $this->data === '';
    }

    public function stream_close(): void
    {
        self::$sink = $this->data;
    }

    public function stream_stat(): array
    {
        return [];
    }

    public function url_stat($p, $f): array
    {
        return [];
    }
}
stream_wrapper_register('rdstall', RdStall::class);

try {
    // ---- writeAll
    $payload = str_repeat("Ridhu CMS partial-write probe.\n", 60000);
    $h = @fopen($pool . '/a.bin', 'wb');
    $check($h !== false && Fs::writeAll($h, $payload), 'writeAll lands a multi-chunk payload');
    if ($h !== false) {
        fclose($h);
    }
    $check(@hash_file('sha256', $pool . '/a.bin') === hash('sha256', $payload), 'payload is byte-identical');
    $h = @fopen($pool . '/e.bin', 'wb');
    $check($h !== false && Fs::writeAll($h, '') === true, 'empty write succeeds');
    if ($h !== false) {
        fclose($h);
    }
    $bad = @fopen($pool . '/b.bin', 'wb');
    if ($bad !== false) {
        fclose($bad);
    }
    $t = microtime(true);
    $check($bad !== false && Fs::writeAll($bad, 'x') === false && microtime(true) - $t < 5, 'closed handle fails fast (no infinite loop)');
    RdStall::$stalls = 1;
    RdStall::$sink = '';
    $w = @fopen('rdstall://x', 'wb');
    $check($w !== false && Fs::writeAll($w, $payload) === true, 'writeAll survives one zero-progress stall');
    if ($w !== false) {
        fclose($w);
    }
    $check(hash('sha256', RdStall::$sink) === hash('sha256', $payload), 'stalled write landed byte-identical');
    RdStall::$stalls = 1;
    $w2 = @fopen('rdstall://y', 'wb');
    $one = $w2 !== false ? @fwrite($w2, $payload) : -1;
    if ($w2 !== false) {
        fclose($w2);
    }
    $check($one === 0, 'single fwrite() returns 0 under a stall (the old guard called this "disk full")');
    RdStall::$stalls = PHP_INT_MAX;
    $w3 = @fopen('rdstall://z', 'wb');
    $t = microtime(true);
    $check($w3 !== false && Fs::writeAll($w3, 'abc') === false && microtime(true) - $t < 5, 'permanent stall fails bounded');
    if ($w3 !== false) {
        fclose($w3);
    }

    // ---- checked whole-file and atomic writes
    $check(Fs::putFile($pool . '/f.txt', 'hello') && file_get_contents($pool . '/f.txt') === 'hello', 'putFile writes and proves the byte count');
    $check(Fs::putFile($pool . '/missing/x.txt', 'x') === false, 'putFile into a missing folder fails honestly');
    $check(Fs::putJson($pool . '/j.json', ['a' => 1]) && json_decode((string) file_get_contents($pool . '/j.json'), true) === ['a' => 1], 'putJson round-trips');
    $check(Fs::putAtomic($pool . '/f.txt', 'atomic') && file_get_contents($pool . '/f.txt') === 'atomic', 'putAtomic replaces in place');
    $check(Fs::putFile($pool . '/zero.bin', '') === true, 'putFile of empty content succeeds');

    // ---- verified copies
    file_put_contents($pool . '/src.txt', $payload);
    $sha = (string) hash_file('sha256', $pool . '/src.txt');
    $check(Fs::copyVerified($pool . '/src.txt', $pool . '/dst.txt', $sha), 'copyVerified with the correct hash');
    $check(Fs::copyVerified($pool . '/src.txt', $pool . '/dst2.txt', str_repeat('0', 64)) === false && !file_exists($pool . '/dst2.txt'), 'copyVerified rejects a wrong hash and leaves no file');
    $check(Fs::copyVerified($pool . '/src.txt', $pool . '/dst3.txt') === true, 'copyVerified without a hash (size check)');
    $check(Fs::copyAtomic($pool . '/src.txt', $pool . '/keep.txt', $sha, 0644), 'copyAtomic lands');
    $check(Fs::copyAtomic($pool . '/src.txt', $pool . '/keep.txt', str_repeat('1', 64)) === false && hash_file('sha256', $pool . '/keep.txt') === $sha, 'copyAtomic failure keeps the previous file');

    // ---- folders, containment, free space
    $check(Fs::ensureDir($pool . '/deep/nested', 0700) && is_dir($pool . '/deep/nested'), 'ensureDir creates recursively');
    $check(Fs::inside($pool . '/deep/nested', [$pool]) === true, 'inside() accepts a child path');
    $check(Fs::inside($pool, [$pool]) === false, 'inside() refuses the root itself');
    $check(Fs::inside($pool . '/../outside', [$pool]) === false, 'inside() refuses a ".." escape');
    $check(Fs::inside('/etc/passwd', [$pool]) === false, 'inside() refuses a foreign path');
    $check(Fs::free($pool) !== null, 'free space is measured');

    // ---- storage diagnostics
    $p = Storage::probe($pool);
    $check($p['ok'], 'storage probe passes on a writable folder');
    $check(!file_exists($pool . '/.storage-probe'), 'the probe removes its test file');
    $fits = Storage::fits($pool, PHP_INT_MAX);
    $check(!$fits['ok'] && str_contains($fits['error'], 'Not enough free disk space'), 'fits() refuses an impossible need and says both numbers');
    $info = Storage::info($pool);
    $check(isset($info['free'], $info['php_temp'], $info['memory_limit'], $info['open_basedir']), 'Storage::info reports the measurable facts');
    Storage::$freeOverride = 100;
    $check(Storage::free($pool) === 100, 'the CLI free-space override is honoured');
    Storage::$freeOverride = null;
} finally {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($pool, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($pool);
}

echo "\n" . ($fail === 0 ? "PASSED: $pass checks passed, 0 failed\n" : "FAILED: $pass passed, $fail failed\n");
exit($fail === 0 ? 0 : 1);
