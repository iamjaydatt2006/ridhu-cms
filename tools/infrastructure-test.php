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

/**
 * A stream wrapper whose writes fail: the first $silent ones without a notice (what PHP does for EINTR),
 * every one with a notice while $notice is set (what PHP does for ENOSPC, EDQUOT, EIO ...).
 */
final class RdFail
{
    public $context;
    public static int $silent = 0;
    public static bool $notice = false;
    public static string $sink = '';
    private int $pos = 0;
    private bool $reading = false;

    public function stream_open($p, $m, $o, &$op): bool
    {
        $this->reading = str_contains($m, 'r');
        if (!$this->reading) {
            self::$sink = '';
        }
        return true;
    }

    public function stream_read($n): string
    {
        $r = substr(self::$sink, $this->pos, $n);
        $this->pos += strlen($r);
        return $r;
    }

    public function stream_eof(): bool
    {
        return $this->pos >= strlen(self::$sink);
    }

    public function url_stat($p, $f): array
    {
        return ['mode' => 0100644, 'size' => strlen(self::$sink)];
    }

    public function unlink($p): bool
    {
        self::$sink = '';
        return true;
    }

    public function stream_write($data): int|false
    {
        if (self::$notice) {
            trigger_error('Write of ' . strlen($data) . ' bytes failed with errno=28 No space left on device', E_USER_NOTICE);
            return false;
        }
        if (self::$silent > 0) {
            self::$silent--;
            return false;
        }
        self::$sink .= $data;
        return strlen($data);
    }

    public function stream_stat(): array
    {
        return [];
    }
}
stream_wrapper_register('rdfail', RdFail::class);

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
    // a write that fails without a notice (EINTR) after an unrelated warning: retried, never reported with that warning
    @unlink($pool . '/does-not-exist.bin');
    RdFail::$silent = 2;
    $f1 = @fopen('rdfail://a', 'wb');
    $check($f1 !== false && Fs::writeAll($f1, $payload) === true && hash('sha256', RdFail::$sink) === hash('sha256', $payload), 'writeAll retries a write interrupted without an error (EINTR) and lands it byte-identical');
    if ($f1 !== false) {
        fclose($f1);
    }
    @unlink($pool . '/does-not-exist.bin');
    RdFail::$silent = PHP_INT_MAX;
    $f2 = @fopen('rdfail://b', 'wb');
    $t = microtime(true);
    $r2 = $f2 !== false ? Fs::writeAll($f2, 'abc') : true;
    $m2 = (string) (Fs::lastError()['message'] ?? '');
    $check($r2 === false && microtime(true) - $t < 5 && str_contains($m2, 'EINTR') && !str_contains($m2, 'unlink'), 'endless interruptions fail bounded, named as such, not with an earlier warning: ' . $m2);
    if ($f2 !== false) {
        fclose($f2);
    }
    RdFail::$silent = 0;
    RdFail::$notice = true;
    $f3 = @fopen('rdfail://c', 'wb');
    $t = microtime(true);
    $r3 = $f3 !== false ? Fs::writeAll($f3, 'abc') : true;
    $m3 = (string) (Fs::lastError()['message'] ?? '');
    $check($r3 === false && microtime(true) - $t < 1 && str_contains($m3, 'No space left on device'), 'a write refused with an error fails at once with that error: ' . $m3);
    RdFail::$notice = false;
    if ($f3 !== false) {
        fclose($f3);
    }
    // copies go through writeAll() too (copy() reported interrupted writes without a cause)
    file_put_contents($pool . '/src.bin', $payload);
    RdFail::$silent = 2;
    $check(Fs::copyVerified($pool . '/src.bin', 'rdfail://copy', hash('sha256', $payload)) && hash('sha256', RdFail::$sink) === hash('sha256', $payload), 'copyVerified survives interrupted writes and proves the copy by its hash');
    RdFail::$silent = PHP_INT_MAX;
    @unlink($pool . '/does-not-exist.bin');
    $c2 = Fs::copyVerified($pool . '/src.bin', 'rdfail://copy2', hash('sha256', $payload));
    $m4 = (string) (Fs::lastError()['message'] ?? '');
    RdFail::$silent = 0;
    $check(!$c2 && str_contains($m4, 'EINTR') && !str_contains($m4, 'unlink'), 'a copy that cannot be written fails with its own cause: ' . $m4);
    $check(!Fs::copyVerified($pool . '/missing-source.bin', $pool . '/x.bin') && str_contains((string) (Fs::lastError()['message'] ?? ''), 'missing-source.bin'), 'a missing source is named: ' . (Fs::lastError()['message'] ?? ''));
    RdFail::$silent = 2;
    $check(Fs::putFile('rdfail://whole', $payload) && RdFail::$sink === $payload, 'putFile survives interrupted writes');
    RdFail::$silent = 0;
    // rename, delete and folders
    file_put_contents($pool . '/m1.txt', 'move me');
    $check(Fs::move($pool . '/m1.txt', $pool . '/m2.txt') && !is_file($pool . '/m1.txt') && file_get_contents($pool . '/m2.txt') === 'move me', 'move renames a file');
    $check(!Fs::move($pool . '/m1.txt', $pool . '/m3.txt') && str_contains((string) (Fs::lastError()['message'] ?? ''), 'No such file'), 'a failed move names the cause: ' . (Fs::lastError()['message'] ?? ''));
    $check(Fs::remove($pool . '/m2.txt') && !is_file($pool . '/m2.txt') && Fs::remove($pool . '/m2.txt'), 'remove deletes a file; a file already gone counts as removed');
    file_put_contents($pool . '/a-file', 'x');
    $check(!Fs::ensureDir($pool . '/a-file') && str_contains((string) (Fs::lastError()['message'] ?? ''), 'a-file'), 'ensureDir refuses a path that is a file: ' . (Fs::lastError()['message'] ?? ''));
    $check(Fs::ensureDir($pool . '/n1/n2/n3') && is_dir($pool . '/n1/n2/n3'), 'ensureDir creates missing parent folders');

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
