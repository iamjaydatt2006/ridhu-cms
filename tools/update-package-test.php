<?php

declare(strict_types=1);

/**
 * Update packages and the update runner, without the network: package validation (path conflicts, traversal, links),
 * verified extraction (also with writes interrupted half-way, an existing file or a folder in the way, files missing
 * or altered afterwards), the check against the website's PHP, the leftover sweep, the hand-over to the scheduled task
 * and the claim that lets only one process run a job. The complete update over HTTP is tools/update-test.php.
 *
 *   php tools/update-package-test.php --yes [--any-db]
 *
 * Writes rows to cms_updates and cron_ticks (removed afterwards) and folders below storage/updates. The database name
 * must contain "test" (or pass --any-db). Exit 1 on any failure.
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
$o = getopt('', ['yes', 'any-db']);
if (!isset($o['yes'])) {
    fwrite(STDERR, "Run only in a disposable installed copy: php tools/update-package-test.php --yes [--any-db]\n");
    exit(2);
}
require dirname(__DIR__) . '/includes/bootstrap.php';

use App\Backup\Archive;
use App\Backup\Lock;
use App\Cms;
use App\Database;
use App\Update\Package;
use App\Update\UpdateException;
use App\Update\Updater;

if (!isset($o['any-db']) && !str_contains(strtolower((string) config('db.name', '')), 'test')) {
    fwrite(STDERR, 'The database "' . config('db.name', '') . "\" is not a test database (its name must contain \"test\"; --any-db overrides).\n");
    exit(2);
}

$pass = 0;
$fail = 0;
$check = static function (bool $ok, string $what, string $detail = '') use (&$pass, &$fail): void {
    $ok ? $pass++ : $fail++;
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . ($detail !== '' && !$ok ? "  [$detail]" : '') . "\n";
};
$section = static function (string $t): void { echo "\n== $t\n"; };
$tmp = sys_get_temp_dir() . '/ridhu-update-package-test-' . bin2hex(random_bytes(4));
mkdir($tmp, 0700, true);
$rmrf = static function (string $d) use (&$rmrf): void {
    if (is_link($d) || is_file($d)) { @unlink($d); return; }
    foreach (is_dir($d) ? (scandir($d) ?: []) : [] as $e) {
        if ($e !== '.' && $e !== '..') { $rmrf($d . '/' . $e); }
    }
    @rmdir($d);
};

/** A minimal, valid release package for $version; $extra adds or replaces entries, $listed = false leaves them out of the manifest. */
$package = static function (string $name, string $version, array $extra = [], bool $listed = true, ?callable $edit = null) use ($tmp): array {
    $files = [
        'index.php' => "<?php echo 'home';\n", 'includes/bootstrap.php' => "<?php\n", 'includes/helpers.php' => "<?php\n",
        'src/Cms.php' => "<?php\nfinal class Cms { public const VERSION = '" . $version . "'; }\n", 'src/Upgrade.php' => "<?php\n",
        'src/Update/Updater.php' => "<?php\n", 'admin/login.php' => "<?php\n", 'admin/updates.php' => "<?php\n", '.htaccess' => "Options -Indexes\n",
        'assets/deep/nested/folder/file.txt' => str_repeat('nested ', 400),
    ];
    $all = $extra + $files;
    $man = ['name' => Cms::PRODUCT, 'version' => $version, 'tag' => 'v' . $version, 'requires' => ['php' => '8.1'],
        'files' => array_map(static fn (string $c): string => hash('sha256', $c), $listed ? $all : $files)];
    $f = $tmp . '/' . $name . '.zip';
    $z = new ZipArchive();
    $z->open($f, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach ($all as $p => $c) {
        $z->addFromString($p, $c);
    }
    $z->addFromString('release.json', (string) json_encode($man));
    if ($edit !== null) { $edit($z); }
    $z->close();
    return ['zip' => $f, 'files' => $man['files'], 'contents' => $all];
};

/** In-memory files whose writes fail without a notice ($silent times, like EINTR) before they succeed. */
final class InterruptedFs
{
    public $context;
    /** @var array<string,string> */
    public static array $files = [];
    public static int $silent = 0;
    private string $path = '';

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        if (str_contains($mode, 'x') && isset(self::$files[$path])) {
            return false;
        }
        $this->path = $path;
        if (!str_contains($mode, 'r')) { self::$files[$path] = ''; }
        return true;
    }

    public function stream_write(string $data): int|false
    {
        if (self::$silent > 0) {
            self::$silent--;
            return false;
        }
        self::$files[$this->path] .= $data;
        return strlen($data);
    }

    public function stream_close(): void
    {
    }

    public function stream_stat(): array
    {
        return [];
    }

    public function url_stat(string $path, int $flags): array|false
    {
        if (isset(self::$files[$path])) {
            return ['mode' => 0100644, 'size' => strlen(self::$files[$path])];
        }
        return str_ends_with($path, '://pkg') ? ['mode' => 040755, 'size' => 0] : false;
    }

    public function unlink(string $path): bool
    {
        unset(self::$files[$path]);
        return true;
    }
}
stream_wrapper_register('interruptedfs', InterruptedFs::class);

$created = [];                                       // cms_updates ids this test inserted
$ticks = [];                                         // cron_ticks ids this test inserted
$job = static function (string $status, string $createdAgo = '0 SECOND', string $source = 'manual') use (&$created): int {
    Database::execute("INSERT INTO cms_updates (from_version, to_version, source, initiated_by, status, stage, progress, message, created_at, heartbeat_at)
                       VALUES (:f, '99.0.0', :src, NULL, :s, :s2, 0, 'update-package-test', NOW() - INTERVAL $createdAgo, NOW())",
        [':f' => Cms::VERSION, ':src' => $source, ':s' => $status, ':s2' => $status]);
    return $created[] = Database::lastInsertId();
};

try {
    // ------------------------------------------------------------------ validation
    $section('Package validation');
    $ok = $package('valid', '9.0.0');
    $r = Package::inspect($ok['zip'], '9.0.0');
    $check($r['ok'], 'a complete package passes', $r['error']);
    $r = Package::inspect($package('conflict', '9.0.0', ['src/Cms.php/inner.txt' => 'x'])['zip'], '9.0.0');
    $check(!$r['ok'] && str_contains($r['error'], 'both as a file and as a folder'), 'a path used as a file and as a folder is refused before anything is unpacked', $r['error']);
    $r = Package::inspect($package('traversal', '9.0.0', ['../evil.php' => '<?php'])['zip'], '9.0.0');
    $check(!$r['ok'] && str_contains($r['error'], 'Unsafe entry'), 'an entry outside the site ("..") is refused', $r['error']);
    $r = Package::inspect($package('link', '9.0.0', ['assets/link' => '/etc/passwd'], true, static function (ZipArchive $z): void {
        $z->setExternalAttributesName('assets/link', ZipArchive::OPSYS_UNIX, 0120777 << 16);
    })['zip'], '9.0.0');
    $check(!$r['ok'] && str_contains($r['error'], 'link or special file'), 'a symbolic link in the package is refused', $r['error']);
    $r = Package::inspect($package('unlisted', '9.0.0', ['extra.php' => '<?php'], false)['zip'], '9.0.0');
    $check(!$r['ok'] && str_contains($r['error'], 'does not match its manifest'), 'a file the manifest does not list is refused', $r['error']);

    // ------------------------------------------------------------------ extraction
    $section('Verified extraction');
    $dir = $tmp . '/new';
    $ticksSeen = [];
    Package::extract($ok['zip'], $dir, $ok['files'], static function (int $done, int $total) use (&$ticksSeen): void { $ticksSeen[] = [$done, $total]; });
    $check(Package::verifyExtracted($dir, $ok['files']) === [] && is_file($dir . '/assets/deep/nested/folder/file.txt'), 'every file lands, nested folders are created, and the result matches the release');
    $last = end($ticksSeen) ?: [0, 0];
    $check($last === [count($ok['files']), count($ok['files'])], 'progress is reported up to the last file', json_encode($ticksSeen));

    $dir2 = $tmp . '/existing';
    mkdir($dir2 . '/src', 0700, true);
    file_put_contents($dir2 . '/src/Cms.php', 'stale content from an earlier attempt');
    Package::extract($ok['zip'], $dir2, $ok['files']);
    $check(hash_file('sha256', $dir2 . '/src/Cms.php') === $ok['files']['src/Cms.php'], 'a file already in the way is replaced by the package\'s file');

    $dir3 = $tmp . '/blocked';
    mkdir($dir3 . '/index.php', 0700, true);
    $err = '';
    try {
        Package::extract($ok['zip'], $dir3, $ok['files']);
    } catch (UpdateException $e) {
        $err = $e->getMessage();
    }
    $check($err !== '' && str_contains($err, 'index.php') && !str_contains($err, 'unlink('), 'a folder where a file must go stops the extraction and names the file', $err);

    $check(str_contains(implode('; ', Package::verifyExtracted($dir, ['index.php' => $ok['files']['index.php'], 'missing.php' => str_repeat('0', 64)])), 'missing.php is missing'), 'a listed file that is not on disk is reported');
    file_put_contents($dir . '/index.php', 'altered');
    $p = Package::verifyExtracted($dir, $ok['files']);
    $check(in_array('index.php differs from the release', $p, true), 'a file altered after unpacking is reported', implode('; ', $p));
    file_put_contents($dir . '/index.php', $ok['contents']['index.php']);
    file_put_contents($dir . '/unexpected.php', '<?php');
    $p = Package::verifyExtracted($dir, $ok['files']);
    $check($p !== [] && str_contains(implode('; ', $p), 'files on disk'), 'a file that is not in the release is reported', implode('; ', $p));

    // writes interrupted half-way (EINTR: fwrite() false without a notice), as on the 1.10.1 production update
    $z = new ZipArchive();
    $z->open($ok['zip']);
    $entry = 'assets/deep/nested/folder/file.txt';
    @unlink($tmp . '/no-such-file');                 // an unrelated warning before the write, as in production
    InterruptedFs::$files = [];
    InterruptedFs::$silent = 3;
    $err = '';
    try {
        Archive::extract($z, $entry, 'interruptedfs://pkg/file.txt', $ok['files'][$entry], 50 * 1024 * 1024);
    } catch (Throwable $e) {
        $err = $e->getMessage();
    }
    $check($err === '' && hash('sha256', InterruptedFs::$files['interruptedfs://pkg/file.txt'] ?? '') === $ok['files'][$entry], 'a write interrupted 3 times is retried and the file lands with its checksum', $err);
    InterruptedFs::$files = [];
    InterruptedFs::$silent = PHP_INT_MAX;
    $err = '';
    try {
        Archive::extract($z, $entry, 'interruptedfs://pkg/file.txt', $ok['files'][$entry], 50 * 1024 * 1024);
    } catch (Throwable $e) {
        $err = $e->getMessage();
    }
    InterruptedFs::$silent = 0;
    $check(str_contains($err, 'EINTR') && !str_contains($err, 'unlink(') && !isset(InterruptedFs::$files['interruptedfs://pkg/file.txt']), 'endless interruptions fail with that cause (not an earlier warning) and leave no partial file', $err);
    $z->close();

    // ------------------------------------------------------------------ requirements against the website's PHP
    $section('Requirements checked against the PHP the website runs on');
    $man = ['version' => '99.0.0', 'requires' => ['php' => '8.1', 'extensions' => ['json']]];
    $c = Package::compatibility($man, null, ['php' => '7.4.33', 'extensions' => ['json']]);
    $check(!$c['ok'] && str_contains(implode(' ', $c['problems']), 'the website runs PHP 7.4.33'), 'an older website PHP is refused even when this process runs a newer one', implode(' ', $c['problems']));
    $c = Package::compatibility($man, null, ['php' => PHP_VERSION, 'extensions' => ['Core', 'standard']]);
    $check(!$c['ok'] && str_contains(implode(' ', $c['problems']), '"json"'), 'an extension the website lacks is refused even when this process has it', implode(' ', $c['problems']));
    $c = Package::compatibility($man, null, ['php' => PHP_VERSION, 'extensions' => ['JSON']]);
    $check($c['ok'], 'a website PHP that meets the requirements passes', implode(' ', $c['problems']));

    // ------------------------------------------------------------------ runner: cron hand-over, claim, overdue
    $section('Who runs a manual update');
    Database::execute("UPDATE cms_updates SET status = 'failed' WHERE status IN ('queued','running') AND message = 'update-package-test'");
    Database::execute("INSERT INTO cron_ticks (source, status, started_at, finished_at, seconds) VALUES ('cli', 'ok', NOW(), NOW(), 1.0)");
    $ticks[] = Database::lastInsertId();
    $check(Updater::cronRunsUpdates(), 'a command-line tick that completed just now: the scheduled task runs the update');
    Database::execute('UPDATE cron_ticks SET started_at = NOW() - INTERVAL 10 MINUTE WHERE id = :id', [':id' => end($ticks)]);
    $others = (bool) Database::scalar("SELECT 1 FROM cron_ticks WHERE source = 'cli' AND status IN ('ok','partial') AND started_at > NOW() - INTERVAL 150 SECOND");
    $check(Updater::cronRunsUpdates() === $others, 'no recent command-line tick: the web request runs it');
    Database::execute("INSERT INTO cron_ticks (source, status, started_at, finished_at, seconds) VALUES ('web', 'ok', NOW(), NOW(), 1.0)");
    $ticks[] = Database::lastInsertId();
    $check(Updater::cronRunsUpdates() === $others, 'a web cron tick does not count (it runs in the web server too)');

    $fresh = $job('queued', '10 SECOND');
    $old = $job('queued', '130 SECOND');
    $check(!Updater::overdue($fresh) && Updater::overdue($old), 'a waiting update is taken over by the page only after ' . Updater::CRON_PICKUP . ' s');
    Updater::queueForCron($fresh);
    $check(str_contains((string) (Updater::find($fresh)['message'] ?? ''), 'scheduled task'), 'the waiting update says it waits for the scheduled task');

    $taken = $job('queued');
    Database::execute("UPDATE cms_updates SET status = 'running' WHERE id = :id", [':id' => $taken]);   // another process claimed it
    $r = Updater::run($taken);
    $u = Updater::find($taken);
    $check(!$r['ok'] && ($u['status'] ?? '') === 'running', 'a job that is already running is left alone (not failed, not started again)', json_encode($r) . ' ' . ($u['status'] ?? ''));
    Database::execute("UPDATE cms_updates SET status = 'failed' WHERE id IN (" . implode(',', $created) . ')');
    if ((int) Database::scalar("SELECT COUNT(*) FROM cms_updates WHERE status = 'queued' AND source = 'manual'") === 0) {
        $check(Updater::runQueued() === null, 'with no manual update waiting, the scheduled task starts nothing');
    }

    // ------------------------------------------------------------------ leftover sweep
    $section('Leftovers of earlier updates');
    $work = APP_ROOT . '/storage/updates/work';
    $live = $job('queued');
    $done = $job('failed');
    foreach ([$live, $done, 987654321] as $id) {
        @mkdir($work . '/' . $id . '/new/src', 0700, true);
        file_put_contents($work . '/' . $id . '/new/src/x.php', '<?php');
    }
    @mkdir(APP_ROOT . '/storage/updates/tmp', 0775, true);
    $oldAsset = APP_ROOT . '/storage/updates/tmp/asset-' . bin2hex(random_bytes(3));
    $newAsset = APP_ROOT . '/storage/updates/tmp/asset-' . bin2hex(random_bytes(3));
    file_put_contents($oldAsset, 'x');
    touch($oldAsset, time() - 7200);
    file_put_contents($newAsset, 'x');
    Lock::acquire('update', $live, false);
    $n = Updater::sweep();
    Lock::release();
    $check($n === 0 && is_dir($work . '/987654321'), 'while an update holds the lock nothing is swept');
    $n = Updater::sweep();
    $check(!is_dir($work . '/' . $done) && !is_dir($work . '/987654321'), 'work folders of finished and unknown jobs are removed', $n . ' removed');
    $check(is_dir($work . '/' . $live), 'the work folder of a job that still waits is kept');
    $check(!is_file($oldAsset) && is_file($newAsset), 'release-asset downloads older than an hour are removed, recent ones kept');
    $check(is_dir(APP_ROOT . '/src') && is_file(APP_ROOT . '/includes/bootstrap.php'), 'the application itself is untouched');
    \App\Backup\Paths::rmTree($work . '/' . $live);
    @unlink($newAsset);
} catch (Throwable $e) {
    $check(false, 'the test crashed', $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    if ($created !== []) {
        Database::execute('DELETE FROM cms_updates WHERE id IN (' . implode(',', array_map('intval', $created)) . ')');
    }
    if ($ticks !== []) {
        Database::execute('DELETE FROM cron_ticks WHERE id IN (' . implode(',', array_map('intval', $ticks)) . ')');
    }
    $rmrf($tmp);
}

echo "\n" . ($fail === 0 ? "ALL $pass CHECKS PASSED\n" : "$fail FAILED, $pass passed\n");
exit($fail === 0 ? 0 : 1);
