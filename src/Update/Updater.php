<?php

declare(strict_types=1);

namespace App\Update;

use App\Backup\BackupException;
use App\Backup\Lock;
use App\Backup\Manager;
use App\Backup\Archive;
use App\Backup\Paths;
use App\Backup\Restore;
use App\Cms;
use App\Database;
use App\Http;
use App\Infrastructure\Fs;
use App\Infrastructure\Storage;
use App\Migrations;
use App\SeoLog;
use App\Settings;
use App\Upgrade;

/**
 * One-click CMS update from an official GitHub release (Admin → Updates, or cron when automatic installs are on).
 *
 * The job runs in one PHP process (the "Update now" request, released from the browser, or tools/cron.php) and
 * records every stage in cms_updates, which the page polls:
 *
 *   1 requirements  release still published, manifest compatible (PHP, extensions, database, upgrade path), free
 *                   disk space, every target folder writable, the server can reach itself (needed for migrations)
 *   2 backup        a full backup (database, files, configuration, application code), verified and signed here
 *   3 download      the package from GitHub (HTTPS, GitHub hosts only, size cap, complete or nothing)
 *   4 verify        SHA-256 from the release, signature when a key is set, manifest, structure, every file's hash
 *   5 extract       into storage/updates/work/<id>/new, each file checked again
 *   6 maintenance   the site answers 503 (this page, its API and the updater's own checks get through)
 *   7 apply         changed files only: the current version of each is saved first, then each file is replaced
 *                   atomically (temporary file + rename); configuration, uploads and storage are never written
 *   8 migrate       the NEW code runs its upgrade steps and database migrations (a request to this site, so the new
 *                   files are what runs), then clears the caches and writes the static error pages
 *   9 verify        version, database tables, configuration, every written file, home page, an article, web
 *                   stories, live updates, sitemap, robots.txt, admin sign-in, a media file, pretty URLs
 *  10 done          version recorded, maintenance off, temporary files removed
 *
 * Any failure after the files changed rolls back: the saved files are put back (each one checked), and when the
 * migrations had started the database is restored from the pre-update backup. A process that dies mid-update leaves
 * its lock state and journal: the next request (or cron) rolls it back the same way (recover()).
 */
final class Updater
{
    public const STAGES = [
        'queued' => 'Waiting to start', 'requirements' => '1/10 Checking requirements', 'backup' => '2/10 Creating a full backup',
        'download' => '3/10 Downloading the update', 'verify' => '4/10 Verifying the package', 'extract' => '5/10 Extracting files',
        'maintenance' => '6/10 Enabling maintenance mode', 'apply' => '7/10 Installing new files', 'migrate' => '8/10 Updating the database',
        'verify_install' => '9/10 Verifying the installation', 'done' => '10/10 Update completed',
        'rollback' => 'Rolling back', 'failed' => 'Failed', 'rolled_back' => 'Rolled back',
    ];
    private const ORDER = ['requirements', 'backup', 'download', 'verify', 'extract', 'maintenance', 'apply', 'migrate', 'verify_install', 'done'];

    /** Files the recovery path itself loads: written last, so an interruption before them leaves a working rollback. */
    private const LATE = '#^(includes/(bootstrap|helpers)\.php|src/(Update|Backup)/|src/(Http|Database|Settings|Upgrade|Migrations|Cms|SeoLog)\.php$|admin/updates(-api)?\.php$)#';

    private static int $id = 0;
    private static string $work = '';
    private static array $journal = [];
    private static float $t0 = 0.0;

    // ------------------------------------------------------------------ records

    private static function ensure(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        if (Database::selectOne("SHOW TABLES LIKE 'cms_updates'") === null) {
            Migrations::run();                         // 202611250002_cms_updates creates it
        }
        $done = true;
    }

    public static function find(int $id): ?array
    {
        self::ensure();
        return Database::selectOne('SELECT * FROM cms_updates WHERE id = :id', [':id' => $id]);
    }

    /** @return list<array<string,mixed>> */
    public static function history(int $limit = 25): array
    {
        self::ensure();
        return Database::select('SELECT * FROM cms_updates ORDER BY id DESC LIMIT ' . max(1, min(200, $limit)));
    }

    /** The update waiting or running now (a dead process's job is not "running": recoverStale() closes it). */
    public static function running(): ?array
    {
        self::ensure();
        $r = Database::selectOne("SELECT * FROM cms_updates WHERE status IN ('queued','running') ORDER BY id DESC LIMIT 1");
        if ($r === null) {
            return null;
        }
        $s = Lock::state();
        if ($s !== null && ($s['kind'] ?? '') === 'update' && (int) ($s['id'] ?? 0) === (int) $r['id']) {
            return $r;                               // running now, or crashed and waiting for its rollback (recover())
        }
        $age = time() - (int) strtotime((string) ($r['heartbeat_at'] ?? $r['created_at']));
        return $age < 600 ? $r : null;               // e.g. the database restore of a rollback (the restore holds the lock)
    }

    /** Seconds a manual update waits for the scheduled task before a request of the Updates page runs it itself. */
    public const CRON_PICKUP = 120;

    /**
     * Where a manual update runs: in the command-line cron when it works (a completed tick in the last 150 s), else in
     * the web request that started it. On the command line no web server can stop the process, cut it off by time or
     * signal it: LiteSpeed's PHP installs SIGPIPE / SIGUSR1 handlers without SA_RESTART, so a signal stops a write on
     * the account's filesystem half-way (EINTR), which is how the 1.10.1 update failed while unpacking.
     */
    public static function cronRunsUpdates(): bool
    {
        try {
            return (bool) Database::scalar("SELECT 1 FROM cron_ticks WHERE source = 'cli' AND status IN ('ok','partial') AND started_at > NOW() - INTERVAL 150 SECOND LIMIT 1");
        } catch (\Throwable) {
            return false;                            // no tick table yet: the web request runs it
        }
    }

    /**
     * Scheduled task (command line only): run the manual update that waits for it, at most one per tick.
     * @return array{ok:bool,error:string}|null null when none was waiting
     */
    public static function runQueued(): ?array
    {
        self::ensure();
        $id = (int) Database::scalar("SELECT id FROM cms_updates WHERE status = 'queued' AND source = 'manual' AND created_at > NOW() - INTERVAL 15 MINUTE ORDER BY id LIMIT 1");
        return $id > 0 ? self::run($id) : null;
    }

    /** The manual update $id still waits CRON_PICKUP seconds after it was started: the scheduled task did not take it. */
    public static function overdue(int $id): bool
    {
        self::ensure();
        return !Lock::active() && (bool) Database::scalar("SELECT 1 FROM cms_updates WHERE id = :id AND status = 'queued' AND TIMESTAMPDIFF(SECOND, created_at, NOW()) >= :s",
            [':id' => $id, ':s' => self::CRON_PICKUP]);
    }

    /** Record that the update waits for the scheduled task (shown on the Updates page while it waits). */
    public static function queueForCron(int $id): void
    {
        Database::execute("UPDATE cms_updates SET message = :m WHERE id = :id AND status = 'queued'",
            [':m' => 'Waiting for the scheduled task to start the update (normally within a minute)', ':id' => $id]);
    }

    /** The newest attempt to install $version failed (automatic installs never retry it on their own). */
    public static function lastFailedFor(string $version): bool
    {
        self::ensure();
        $s = Database::scalar('SELECT status FROM cms_updates WHERE to_version = :v ORDER BY id DESC LIMIT 1', [':v' => $version]);
        return in_array($s, ['failed', 'rolled_back'], true);
    }

    /**
     * A new update job for a release found by the last check. Never an arbitrary version or address: the version
     * must be the newest eligible release of Cms::REPOSITORY and newer than this installation.
     */
    public static function create(?int $by, string $version, string $source = 'manual'): int
    {
        self::ensure();
        $latest = Checker::status()['latest'] ?? null;
        if (!is_array($latest) || Version::compare((string) $latest['version'], $version) !== 0) {
            throw new UpdateException('Version ' . $version . ' is not the update offered by the last check. Check for updates again.');
        }
        if (Version::compare($version, Cms::VERSION) <= 0) {
            throw new UpdateException('Version ' . $version . ' is not newer than the installed ' . Cms::VERSION . '.');
        }
        // one job at a time, also for simultaneous clicks: the check and the insert run under a database lock
        $name = 'ridhu-update-create:' . substr(md5((string) config('db.name', '')), 0, 12);
        if ((int) Database::scalar('SELECT GET_LOCK(:l, 5)', [':l' => $name]) !== 1) {
            throw new UpdateException('An update is being started already.');
        }
        try {
            if (self::running() !== null || Lock::active()) {
                throw new UpdateException('An update, backup or restore is running already. Wait until it has finished.');
            }
            $s = Lock::state();
            if ($s !== null && in_array($s['kind'] ?? '', Lock::RECOVERABLE, true)) {
                throw new UpdateException('An interrupted ' . $s['kind'] . ' must be rolled back first (it runs automatically on the next page load).');
            }
            Database::execute("INSERT INTO cms_updates (from_version, to_version, source, initiated_by, status, stage, progress, message, created_at, heartbeat_at)
                               VALUES (:f, :t, :s, :by, 'queued', 'queued', 0, 'Waiting to start', NOW(), NOW())",
                [':f' => Cms::VERSION, ':t' => $version, ':s' => $source === 'auto' ? 'auto' : 'manual', ':by' => $by]);
            return Database::lastInsertId();
        } finally {
            try { Database::scalar('SELECT RELEASE_LOCK(:l)', [':l' => $name]); } catch (\Throwable) {}
        }
    }

    /** @return list<string> base tables of this database */
    private static function tableList(): array
    {
        return array_map(static fn ($r) => (string) array_values($r)[0], Database::select("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'"));
    }

    private static function step(string $stage, int $pct, string $msg): void
    {
        Database::execute("UPDATE cms_updates SET stage = :s, progress = :p, message = :m, heartbeat_at = NOW(), log = CONCAT(COALESCE(log, ''), :l) WHERE id = :id",
            [':s' => $stage, ':p' => max(0, min(100, $pct)), ':m' => mb_substr($msg, 0, 255), ':l' => date('H:i:s') . ' ' . $msg . "\n", ':id' => self::$id]);
        if ($stage !== 'rollback') {
            self::journal('stage', $stage);
        }
    }

    /** Seconds without a query after which a database session no longer counts as a request that is still running. */
    private const DRAIN_IDLE = 3;
    /** The longest the update waits for running requests before it writes the files anyway. */
    private const DRAIN_MAX = 30;

    /**
     * Wait for the requests that were already running when maintenance mode was switched on. They passed the 503 check
     * before it existed and still run the previous code; files written under them mix versions (12 Dec 2026, 1.9.4 to
     * 1.10.0: three tag pages answered 500 "Call to undefined method App\Theme::fontLink()", the new header.php ran
     * with the old Theme class already loaded). A request opens its database session at its first query and closes it
     * when it ends (no persistent connections), and new requests get the 503 page without one, so the sessions of
     * this account that are busy or ran a query in the last DRAIN_IDLE seconds are the running requests. A session
     * idle for longer (a tool or a cron worker holding its connection) is not waited for. Bounded by DRAIN_MAX.
     * @return string the line for the update log
     */
    private static function drainRequests(): string
    {
        usleep(1_000_000);                               // a request past the check has opened its session by now
        $running = static function (): ?array {
            try {
                $rows = Database::select("SELECT ID, COMMAND, TIME, ID = CONNECTION_ID() AS self FROM information_schema.PROCESSLIST
                                          WHERE USER = SUBSTRING_INDEX(CURRENT_USER(), '@', 1)");
            } catch (\Throwable) {
                return null;
            }
            $ids = [];
            $seen = false;
            foreach ($rows as $r) {
                if ((int) $r['self'] === 1) { $seen = true; continue; }
                if ((string) $r['COMMAND'] !== 'Sleep' || (int) $r['TIME'] < self::DRAIN_IDLE) { $ids[] = (int) $r['ID']; }
            }
            return $seen ? $ids : null;                  // without this session in the list, the list is hidden here
        };
        $wait = $running();
        if ($wait === null) {
            sleep(self::DRAIN_IDLE);
            return 'Running requests cannot be seen on this database server; waited ' . self::DRAIN_IDLE . ' s for them to finish';
        }
        $count = count($wait);
        $t0 = microtime(true);
        while ($wait !== [] && microtime(true) - $t0 < self::DRAIN_MAX) {
            usleep(250_000);
            $now = $running() ?? [];
            $wait = array_values(array_intersect($wait, $now));
        }
        $s = round(microtime(true) - $t0, 1);
        if ($count === 0) {
            return 'No requests were running when maintenance mode started';
        }
        return $wait === []
            ? 'Waited ' . $s . ' s for ' . $count . ' running request(s) to finish'
            : count($wait) . ' of ' . $count . ' running request(s) still active after ' . self::DRAIN_MAX . ' s; installing anyway';
    }

    /** Progress inside a stage (the bar, the status line and the heartbeat; not the log). */
    private static function progress(int $pct, string $msg): void
    {
        Database::execute('UPDATE cms_updates SET progress = :p, message = :m, heartbeat_at = NOW() WHERE id = :id',
            [':p' => max(0, min(100, $pct)), ':m' => mb_substr($msg, 0, 255), ':id' => self::$id]);
    }

    private static function note(string $msg): void
    {
        Database::execute("UPDATE cms_updates SET heartbeat_at = NOW(), log = CONCAT(COALESCE(log, ''), :l) WHERE id = :id",
            [':l' => date('H:i:s') . ' ' . mb_substr($msg, 0, 500) . "\n", ':id' => self::$id]);
    }

    private static function journal(string $key, mixed $value): void
    {
        self::$journal[$key] = $value;
        self::$journal['updated'] = time();
        // checked atomic write (Infrastructure\Fs): the byte count is proved before the rename, so
        // a short write can never leave recover() reading a torn journal mid-update.
        if (!Fs::putJson(self::$work . '/journal.json', self::$journal)) {
            throw new UpdateException('The update journal could not be written (disk full or no permission); nothing further is changed.');
        }
    }

    // ------------------------------------------------------------------ the job

    /** @return array{ok:bool,error:string} */
    public static function run(int $id): array
    {
        $u = self::find($id);
        if ($u === null || $u['status'] !== 'queued') {
            return ['ok' => false, 'error' => 'This update is not waiting to start.'];
        }
        // Claim the job: of two runners (the scheduled task and a web request, or two clicks) exactly one gets it; the
        // other leaves the job alone instead of failing it while it runs.
        if (Database::execute("UPDATE cms_updates SET status = 'running', heartbeat_at = NOW() WHERE id = :id AND status = 'queued'", [':id' => $id]) !== 1) {
            return ['ok' => false, 'error' => 'This update has been started by another process.'];
        }
        @set_time_limit(0);
        @ignore_user_abort(true);
        self::$id = $id;
        self::$t0 = microtime(true);
        self::$journal = [];
        try {
            Lock::acquire('update', $id, false);
        } catch (BackupException $e) {
            Database::execute("UPDATE cms_updates SET status = 'failed', stage = 'failed', failed_stage = 'requirements', error = :e, finished_at = NOW() WHERE id = :id", [':e' => $e->getMessage(), ':id' => $id]);
            return ['ok' => false, 'error' => $e->getMessage()];
        }
        Database::execute("UPDATE cms_updates SET status = 'running', started_at = NOW(), heartbeat_at = NOW() WHERE id = :id", [':id' => $id]);
        self::note('Running in ' . (PHP_SAPI === 'cli' ? 'the scheduled task (command-line PHP ' : 'the web server (PHP ') . PHP_VERSION . ', process ' . getmypid() . ')');
        $to = (string) $u['to_version'];
        $report = ['from' => Cms::VERSION, 'to' => $to, 'checks' => [], 'warnings' => []];
        try {
            $root = APP_ROOT . '/storage/updates';
            foreach ([$root, $root . '/work'] as $d) {
                if (!is_dir($d) && !@mkdir($d, 0775, true) && !is_dir($d)) {
                    throw new UpdateException('The folder storage/updates is not writable.');
                }
            }
            Checker::protect($root);
            self::$work = $root . '/work/' . $id;
            if (!is_dir(self::$work) && !@mkdir(self::$work, 0700)) {
                throw new UpdateException('The work folder for the update could not be created.');
            }
            self::journal('update_id', $id);
            self::journal('state', 'checking');
            self::preload();

            // ---------------------------------------------------------- 1 requirements
            self::step('requirements', 2, 'Checking the release, this server and the file permissions');
            $f = Releases::fetch();
            if (!$f['ok']) {
                throw new UpdateException($f['error']);
            }
            $rel = null;
            foreach ($f['releases'] as $r) {
                if (Version::compare($r['version'], $to) === 0) { $rel = $r; break; }
            }
            if ($rel === null || $rel['problems'] !== [] || ($rel['prerelease'] && !Config::beta())) {
                throw new UpdateException('Release ' . $to . ' is no longer published on GitHub with its package (or is a beta and the beta channel is off).');
            }
            if ($rel['assets']['manifest'] === null) {
                throw new UpdateException('The release has no release.json manifest, so its requirements cannot be checked.');
            }
            $manText = Releases::smallAsset($rel['assets']['manifest'], 5_000_000);
            $man = $manText !== null ? json_decode($manText, true) : null;
            if (!is_array($man)) {
                throw new UpdateException('The release manifest could not be downloaded or read.');
            }
            if (($e = Package::manifestErrors($man, $to)) !== '') {
                throw new UpdateException($e);
            }
            $compat = Package::compatibility($man);
            if (!$compat['ok']) {
                throw new UpdateException('This server cannot install ' . $to . ': ' . implode(' ', $compat['problems']));
            }
            foreach (['zip' => 'ZipArchive', 'json' => 'json_decode', 'hash' => 'hash_file'] as $ext => $what) {
                if (!(class_exists($what) || function_exists($what)) || Config::fault('missing_extension') === $ext) {
                    throw new UpdateException('The PHP extension "' . $ext . '" is required for updates and is not enabled.');
                }
            }
            $zipBytes = (int) ($rel['assets']['zip']['size'] ?? 0);
            $unpacked = (int) ($man['unpacked_bytes'] ?? $zipBytes * 3);
            $backupBytes = (int) ((\App\Backup\DatabaseDump::size() * 1.5 + Manager::folderBytes()) * 1.2);
            $need = $zipBytes + $unpacked * 2 + $backupBytes + 50 * 1024 * 1024;
            // Shared storage diagnostics (Infrastructure\Storage): the measured free space when the OS knows
            // it, never a fabricated number. The test fault overrides the measurement (CLI fault switch).
            $free = Config::fault('disk_free') !== null ? (int) Config::fault('disk_free') : Storage::free(self::$work);
            $fits = $free !== null && $free < $need
                ? ['ok' => false, 'free' => $free]
                : ['ok' => true, 'free' => $free];
            if (!$fits['ok']) {
                throw new UpdateException('Not enough free disk space: the backup and the update need about ' . Fs::human($need) . ', ' . Fs::human((int) $fits['free']) . ' is free. Delete old backups or ask your host for more space.');
            }
            // disk_free_space() reports the filesystem, not the hosting account: a per-account quota or an
            // inode limit can still refuse writes on a "disk" with terabytes free (the 1.9.1 update died at
            // extract with exactly that contradiction). Prove the work folder takes a real write now — write,
            // read back, compare — before anything is backed up, downloaded or changed.
            $probe = Storage::probe(self::$work);
            if (!$probe['ok']) {
                throw new UpdateException('This server reports free disk space, but it refuses to write a test file in ' . self::$work . ' (account quota, inode limit or a filesystem error: ' . $probe['error'] . '). Free space in your hosting account or fix the storage folder permissions, then try again.');
            }
            $report['storage'] = Storage::info(self::$work) + ['need' => $need];
            $perm = self::permissionProblems(array_keys((array) $man['files']));
            if ($perm !== []) {
                throw new UpdateException('The web server cannot write these files or folders: ' . implode(', ', array_slice($perm, 0, 6)) . (count($perm) > 6 ? ' and ' . (count($perm) - 6) . ' more' : '') . '. Fix their permissions (folders 755, files 644, owned by your hosting account) and try again.');
            }
            $ping = self::selfRequest('ping', 30);
            if (!($ping['ok'] ?? false)) {
                throw new UpdateException('This server could not reach its own address (' . ($ping['error'] ?? 'no answer') . '). The update needs this to run the new version\'s database migrations; check the Site URL in Settings.');
            }
            if (PHP_SAPI === 'cli' && isset($ping['php'])) {
                // run by the scheduled task: the release must also suit the PHP the website runs on
                $web = Package::compatibility($man, null, ['php' => (string) $ping['php'], 'extensions' => (array) ($ping['extensions'] ?? [])]);
                if (!$web['ok']) {
                    throw new UpdateException('The website cannot run ' . $to . ': ' . implode(' ', $web['problems']));
                }
            }
            $configSha = self::configHash();
            self::journal('tables_before', self::tableList());
            $report['requirements'] = ['php' => PHP_VERSION, 'free' => $free, 'need' => $need, 'transport' => Http::transport(base_url())];
            self::note('Requirements met: PHP ' . PHP_VERSION . ($free !== null ? ', ' . self::human($free) . ' free' : '') . ', every target writable, the site reaches itself');

            // ---------------------------------------------------------- 2 backup
            self::step('backup', 8, 'Creating a full backup of the database, files and configuration');
            if (Config::fault('backup')) {
                throw new UpdateException('The backup could not be created (simulated), so nothing was changed.');
            }
            $bid = Manager::create('pre-update', 'Before updating ' . Cms::VERSION . ' → ' . $to, $u['initiated_by'] !== null ? (int) $u['initiated_by'] : null);
            Database::execute('UPDATE cms_updates SET backup_id = :b WHERE id = :id', [':b' => $bid, ':id' => $id]);
            self::journal('backup_id', $bid);
            $br = Manager::run($bid, null, true);
            $b = Manager::find($bid);
            $bm = json_decode((string) ($b['manifest'] ?? ''), true);
            if (!$br['ok'] || $b === null || $b['status'] !== 'completed' || $b['verify_status'] !== 'ok' || !is_array($bm) || !Paths::signedHere($bm)) {
                throw new UpdateException('The backup could not be created and verified, so nothing was changed: ' . ($br['error'] ?: 'verification failed'));
            }
            $report['backup'] = ['id' => $bid, 'verified' => true, 'bytes' => (int) $b['bytes']];
            self::note('Backup #' . $bid . ' created and verified (' . self::human((int) $b['bytes']) . ')');

            // ---------------------------------------------------------- 3 download
            self::step('download', 36, 'Downloading ridhu-cms-v' . $to . '.zip from GitHub');
            $zipName = 'ridhu-cms-v' . $to . '.zip';
            $shaText = Releases::smallAsset($rel['assets']['sha256'], 10_000);
            $sha = $shaText !== null ? Package::checksumFrom($shaText, $zipName) : null;
            if ($sha === null) {
                throw new UpdateException('The release checksum (' . $zipName . '.sha256) could not be downloaded or read.');
            }
            $sigText = $rel['assets']['sig'] !== null ? Releases::smallAsset($rel['assets']['sig'], 10_000) : null;
            $zip = self::$work . '/package.zip';
            $dl = Http::download((string) $rel['assets']['zip']['url'], $zip, Package::MAX_ZIP, [Config::class, 'trustedUrl'], ['Accept: application/octet-stream'], 900);
            if (!$dl['ok']) {
                throw new UpdateException('The download failed: ' . $dl['error'] . '. Nothing was changed; try again later.');
            }
            self::note('Downloaded ' . self::human($dl['bytes']));

            // ---------------------------------------------------------- 4 verify
            self::step('verify', 44, 'Verifying the checksum, signature and contents of the package');
            $got = (string) hash_file('sha256', $zip);
            if (!hash_equals($sha, $got)) {
                throw new UpdateException('The package checksum does not match the release (SHA-256 ' . substr($got, 0, 12) . '… instead of ' . substr($sha, 0, 12) . '…): the download is corrupt or was altered. Nothing was changed.');
            }
            $sig = Package::verifySignature($sha, $zipName, $sigText);
            if (!$sig['ok']) {
                throw new UpdateException($sig['error']);
            }
            $pkg = Package::inspect($zip, $to);
            if (!$pkg['ok']) {
                throw new UpdateException($pkg['error']);
            }
            if (($man['files'] ?? null) !== $pkg['manifest']['files']) {
                throw new UpdateException('The package\'s manifest differs from the release.json published with the release.');
            }
            $compat = Package::compatibility($pkg['manifest']);
            if (!$compat['ok']) {
                throw new UpdateException(implode(' ', $compat['problems']));
            }
            $report['package'] = ['sha256' => $sha, 'signature' => $sig['state'], 'bytes' => $dl['bytes'], 'files' => count($pkg['files']), 'commit' => (string) ($man['commit'] ?? '')];
            self::note('Checksum verified (SHA-256 ' . substr($sha, 0, 16) . '…), signature ' . $sig['state'] . ', ' . count($pkg['files']) . ' files listed and safe');

            // ---------------------------------------------------------- 5 extract
            self::step('extract', 50, 'Extracting ' . count($pkg['files']) . ' files into a private folder');
            $new = self::$work . '/new';
            Package::extract($zip, $new, $pkg['files'], static function (int $done, int $total): void {
                self::progress(50 + (int) (5 * $done / max(1, $total)), 'Extracting files: ' . $done . ' of ' . $total);
            });
            self::note('Extracted and verified ' . count($pkg['files']) . ' files (each one\'s size and SHA-256 against the release)');
            Fs::remove($zip);
            $plan = self::plan($pkg['files'], $new);
            $writes = count(array_filter($plan['ops'], static fn ($p) => $p['action'] === 'write'));
            $removes = count($plan['ops']) - $writes;
            $report['changes'] = ['written' => $writes, 'added' => count(array_filter($plan['ops'], static fn ($p) => $p['action'] === 'write' && !$p['existed'])),
                'removed' => $removes, 'unchanged' => $plan['same'], 'kept' => $plan['kept']];
            self::note('Plan: ' . $writes . ' files to write, ' . $removes . ' to remove, ' . $plan['same'] . ' unchanged, ' . count($plan['kept']) . ' kept (site files)');

            // ---------------------------------------------------------- 6 maintenance
            self::step('maintenance', 56, 'Enabling maintenance mode (visitors see a short maintenance page)');
            Lock::setMaintenance(true);
            self::journal('state', 'maintenance');
            self::note(self::drainRequests());

            // ---------------------------------------------------------- 7 apply
            self::step('apply', 58, 'Installing new files: ' . $writes . ' written, ' . $removes . ' removed');
            self::apply($plan['ops']);
            self::note('Files installed');
            if (($pause = (int) Config::fault('pause_after_apply')) > 0) {
                sleep(min(30, $pause));                      // test: time to look at the site during maintenance
            }
            if (Config::fault('kill_after_apply')) {
                exit(1);                                     // test: the process dies here (the lock state stays for recover())
            }

            // ---------------------------------------------------------- 8 migrate
            self::step('migrate', 76, 'Running the new version\'s database migrations');
            self::journal('state', 'migrating');
            Database::execute("UPDATE cms_updates SET migration_status = 'running' WHERE id = :id", [':id' => $id]);
            self::selfRequest('refresh', 30);                // drop the web server's cached bytecode of the old files
            $mig = self::selfRequest('migrate', 600);
            if (!($mig['ok'] ?? false)) {
                Database::execute("UPDATE cms_updates SET migration_status = 'failed' WHERE id = :id", [':id' => $id]);
                throw new UpdateException('The database migrations failed: ' . self::clean((string) ($mig['error'] ?? 'no answer from the new version')));
            }
            Database::execute("UPDATE cms_updates SET migration_status = 'ok' WHERE id = :id", [':id' => $id]);
            $report['migrations'] = ['applied' => (array) ($mig['applied'] ?? []), 'current' => (string) ($mig['current'] ?? '')];
            self::note('Database up to date' . (($mig['applied'] ?? []) !== [] ? ': ' . implode(', ', (array) $mig['applied']) : ' (no new migrations)'));

            // ---------------------------------------------------------- 9 verify
            self::step('verify_install', 86, 'Verifying the installation: version, database, files and pages');
            $checks = self::verifyInstall($to, $plan['ops'], $configSha);
            $report['checks'] = $checks['checks'];
            if ($checks['critical'] !== []) {
                throw new UpdateException('The installation check failed: ' . implode('; ', array_slice($checks['critical'], 0, 4)) . '.');
            }
            $report['warnings'] = $checks['warnings'];

            // ---------------------------------------------------------- 10 done
            self::step('done', 98, 'Finishing: recording the version, turning maintenance mode off');
            Settings::set('cms_version_installed', $to);
            self::saveInstalled($to, $pkg['files']);
            self::journal('state', 'completed');
            $report['duration'] = (int) round(microtime(true) - self::$t0);
            $st = Checker::status();
            $st['installed'] = $to;
            Settings::set(Checker::STATUS_KEY, (string) json_encode($st, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            // Maintenance mode ends and the work folder goes BEFORE the job is reported as completed. The other order let a
            // browser (or a test) that saw "completed" and reloaded meet the 503 page for the last few milliseconds. If the
            // process stops between these lines, the journal already says "completed" and recoverStale() finishes the record.
            Lock::release();
            Paths::rmTree(self::$work);
            Database::execute("UPDATE cms_updates SET status = 'completed', stage = 'done', progress = 100, message = :m, report = :r, finished_at = NOW(), heartbeat_at = NOW() WHERE id = :id",
                [':m' => 'Ridhu CMS has been successfully updated to ' . $to . '.', ':r' => json_encode($report, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), ':id' => $id]);
            SeoLog::add('success', 'update', 'Ridhu CMS updated from ' . $report['from'] . ' to ' . $to . ' (update #' . $id . ', backup #' . $bid . ', ' . $report['duration'] . ' s)', ['by' => $u['initiated_by']]);
            return ['ok' => true, 'error' => ''];
        } catch (\Throwable $e) {
            $msg = $e instanceof UpdateException ? $e->getMessage() : 'Unexpected error: ' . self::clean($e->getMessage());
            if (!$e instanceof UpdateException) {
                error_log('[update] #' . $id . ' ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            }
            return self::fail($msg, $report);
        }
    }

    /**
     * Stop the update: undo whatever changed, record why.
     * @return array{ok:bool,error:string}
     */
    private static function fail(string $msg, array $report, bool $interrupted = false): array
    {
        $id = self::$id;
        $stage = (string) (self::$journal['stage'] ?? 'requirements');
        $state = (string) (self::$journal['state'] ?? 'checking');
        $changed = in_array($state, ['maintenance', 'migrating', 'applying', 'applied'], true) || in_array((string) (self::$journal['app_state'] ?? ''), ['saving', 'applying', 'done'], true);
        $rb = '';
        $rbStatus = null;
        try {
            if ($changed) {
                self::step('rollback', 90, 'Rolling back: putting the previous files back' . ($state === 'migrating' ? ' and restoring the database from the backup' : ''));
                $rb = self::rollback();
                $rbStatus = $rb === '' ? 'ok' : 'failed';
            }
        } catch (\Throwable $e) {
            $rb = 'rollback error: ' . self::clean($e->getMessage());
            $rbStatus = 'failed';
        }
        $report['duration'] = (int) round(microtime(true) - self::$t0);
        $report['failed_stage'] = $stage;
        $report['completed_stages'] = array_slice(self::ORDER, 0, max(0, (int) array_search($stage, self::ORDER, true)));
        $final = $changed ? ($rb === '' ? 'rolled_back' : 'failed') : 'failed';
        $text = $msg . ($changed ? ($rb === '' ? ' The update was rolled back automatically; the site runs the previous version ' . ($report['from'] ?? Cms::VERSION) . ' with its data unchanged.' : ' ROLLBACK INCOMPLETE: ' . $rb . '. The site stays in maintenance mode: restore backup #' . (int) (self::$journal['backup_id'] ?? 0) . ' in Backup & Restore.') : ' Nothing was changed.');
        try {
            Database::execute("UPDATE cms_updates SET status = :s, stage = :s2, failed_stage = :fs, error = :e, rollback_status = :rb, report = :r, finished_at = NOW(), heartbeat_at = NOW(),
                               message = :m, log = CONCAT(COALESCE(log, ''), :l) WHERE id = :id",
                [':s' => $final, ':s2' => $final, ':fs' => $stage, ':e' => $text, ':rb' => $rbStatus, ':r' => json_encode($report, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                 ':m' => $final === 'rolled_back' ? 'The update failed and was rolled back.' : 'The update failed.', ':l' => date('H:i:s') . ' FAILED at ' . $stage . ': ' . $text . "\n", ':id' => $id]);
        } catch (\Throwable $e) {
            error_log('[update] #' . $id . ' could not record the failure: ' . $e->getMessage());
        }
        SeoLog::add('error', 'update', 'Update #' . $id . ' to ' . ($report['to'] ?? '?') . ' failed at ' . $stage . ': ' . $text);
        if ($rb === '') {
            if (Lock::state() !== null && Lock::active()) {
                Lock::release();
            }
            if (self::$work !== '' && is_dir(self::$work)) {
                Paths::rmTree(self::$work);
            }
        } // else: lock state, maintenance and journal stay (recover() retries; Backup & Restore can restore the backup)
        return ['ok' => false, 'error' => $text];
    }

    /** Undo the file changes from the journal; restore the database when the migrations had started. '' = complete. */
    private static function rollback(): string
    {
        $problems = self::rollbackFiles(self::$journal);
        if ($problems !== []) {
            return implode('; ', array_slice($problems, 0, 5));
        }
        self::note('Previous files restored and checked');
        if (in_array((string) (self::$journal['state'] ?? ''), ['migrating'], true)) {
            $bid = (int) (self::$journal['backup_id'] ?? 0);
            self::note('Restoring the database from backup #' . $bid);
            $uid = Database::scalar('SELECT initiated_by FROM cms_updates WHERE id = :id', [':id' => self::$id]);
            Lock::release();                                  // the restore takes the lock (and maintenance) itself
            try {
                $rid = Restore::start($bid, $uid !== null ? (int) $uid : null, ['database']);
                $rr = Restore::run($rid);
            } catch (\Throwable $e) {
                $rr = ['ok' => false, 'error' => $e->getMessage()];
            }
            if (!$rr['ok']) {
                return 'the database could not be restored from backup #' . $bid . ' (' . self::clean((string) $rr['error']) . ')';
            }
            Database::execute("UPDATE cms_updates SET migration_status = 'reverted' WHERE id = :id", [':id' => self::$id]);
            self::note('Database restored from backup #' . $bid);
            // tables the failed migrations created are not in the backup, so the restore leaves them: they were made
            // while the site was in maintenance mode (no visitor data in them) and are removed
            $before = (array) (self::$journal['tables_before'] ?? []);
            if ($before !== []) {
                $created = array_values(array_filter(array_diff(self::tableList(), $before), static fn (string $t): bool => preg_match('/^[a-z0-9_]{1,64}$/', $t) === 1
                    && !str_starts_with($t, \App\Backup\DatabaseDump::STAGE) && !str_starts_with($t, \App\Backup\DatabaseDump::OLD)));
                foreach ($created as $t) {
                    try {
                        Database::execute('SET FOREIGN_KEY_CHECKS = 0');
                        Database::execute('DROP TABLE IF EXISTS `' . $t . '`');
                        Database::execute('SET FOREIGN_KEY_CHECKS = 1');
                    } catch (\Throwable $e) {
                        return 'the table ' . $t . ' created by the failed update could not be removed';
                    }
                }
                if ($created !== []) {
                    self::note('Removed the table(s) the failed migrations created: ' . implode(', ', $created));
                }
            }
        }
        foreach (glob(APP_ROOT . '/storage/cache/*.cache') ?: [] as $f) { @unlink($f); }
        try { \App\ErrorPages::writeStatic(); } catch (\Throwable) {}
        if (Http::callable('opcache_reset')) { @opcache_reset(); }
        return '';
    }

    /**
     * A process that died during an update left its lock state (maintenance on) and journal: put everything back.
     * Called on the next request (includes/bootstrap.php through Restore::recover) and by cron.
     * @return array{ok:bool,message:string}
     */
    public static function recover(): array
    {
        if (Lock::active()) {
            return ['ok' => true, 'message' => 'An update is running; nothing to recover.'];
        }
        $s = Lock::state();
        if ($s === null || ($s['kind'] ?? '') !== 'update') {
            return ['ok' => true, 'message' => 'Nothing to recover.'];
        }
        if ((int) ($s['attempts'] ?? 0) >= 3) {
            return ['ok' => false, 'message' => 'The automatic rollback of the interrupted update failed 3 times. The site stays in maintenance mode: restore the pre-update backup in Backup & Restore.'];
        }
        $id = (int) ($s['id'] ?? 0);
        Lock::acquire('update-recover', $id, true);
        self::preload();
        self::$id = $id;
        self::$t0 = microtime(true);
        self::$work = APP_ROOT . '/storage/updates/work/' . $id;
        $jf = self::$work . '/journal.json';
        self::$journal = is_file($jf) ? (array) json_decode((string) file_get_contents($jf), true) : [];
        $u = self::find($id);
        if ((self::$journal['state'] ?? '') === 'completed') {
            Lock::release();
            Paths::rmTree(self::$work);
            if ($u !== null && $u['status'] !== 'completed') {
                Database::execute("UPDATE cms_updates SET status = 'completed', stage = 'done', progress = 100, finished_at = COALESCE(finished_at, NOW()) WHERE id = :id", [':id' => $id]);
            }
            return ['ok' => true, 'message' => 'The update had finished; its cleanup was completed.'];
        }
        if (!is_dir(self::$work)) {
            @mkdir(self::$work, 0700, true);
        }
        $report = json_decode((string) ($u['report'] ?? ''), true);
        $report = (is_array($report) ? $report : []) + ['from' => (string) ($u['from_version'] ?? ''), 'to' => (string) ($u['to_version'] ?? '')];
        $r = self::fail('The update was interrupted (the server process stopped during "' . (self::STAGES[(string) (self::$journal['stage'] ?? '')] ?? 'the update') . '").', $report, true);
        return ['ok' => !str_contains($r['error'], 'ROLLBACK INCOMPLETE'), 'message' => $r['error']];
    }

    /** Jobs left "queued"/"running" by a process that is gone and changed nothing: closed as failed. */
    public static function recoverStale(): int
    {
        self::ensure();
        if (Lock::active()) {
            return 0;
        }
        $s = Lock::state();
        if ($s !== null && ($s['kind'] ?? '') === 'update') {
            self::recover();
            return 1;
        }
        $n = 0;
        foreach (Database::select("SELECT id, to_version, status FROM cms_updates WHERE status IN ('queued','running') AND COALESCE(heartbeat_at, created_at) < NOW() - INTERVAL 15 MINUTE") as $r) {
            if ($r['status'] === 'queued') {
                Database::execute("UPDATE cms_updates SET status = 'failed', stage = 'failed', error = 'The update never started: the scheduled task did not run it and the Updates page was closed before it took over. Nothing was changed.', finished_at = NOW() WHERE id = :id", [':id' => $r['id']]);
            } elseif ((string) (Settings::raw('cms_version_installed') ?? '') === (string) $r['to_version']) {
                // the process stopped in the last moments of a finished update (after the new version was recorded and maintenance ended)
                Database::execute("UPDATE cms_updates SET status = 'completed', stage = 'done', progress = 100, finished_at = COALESCE(finished_at, NOW()) WHERE id = :id", [':id' => (int) $r['id']]);
            } else {
                Database::execute("UPDATE cms_updates SET status = 'failed', stage = 'failed', error = 'The update was interrupted before it changed anything.', finished_at = NOW() WHERE id = :id", [':id' => $r['id']]);
            }
            $w = APP_ROOT . '/storage/updates/work/' . (int) $r['id'];
            if (is_dir($w)) { Paths::rmTree($w); }
            $n++;
        }
        self::sweep();
        return $n;
    }

    /**
     * Remove what earlier updates left behind when their own cleanup could not finish (a stopped process, a file the
     * filesystem refused to delete): work folders of jobs that are no longer queued or running, and release-asset
     * downloads older than an hour. Only below storage/updates/work and storage/updates/tmp, only while no update,
     * backup or restore holds the lock. installed.json, the pre-update backups (kept by Backup retention,
     * backup_keep) and everything outside these two folders are never touched.
     * @return int entries removed
     */
    public static function sweep(): int
    {
        if (Lock::active() || Lock::state() !== null) {
            return 0;
        }
        $n = 0;
        $work = APP_ROOT . '/storage/updates/work';
        $live = array_map('intval', array_column(Database::select("SELECT id FROM cms_updates WHERE status IN ('queued','running')"), 'id'));
        foreach (is_dir($work) ? (scandir($work) ?: []) : [] as $e) {
            if (!preg_match('/^\d+$/', $e) || in_array((int) $e, $live, true) || !is_dir($work . '/' . $e) || is_link($work . '/' . $e)) {
                continue;
            }
            if (Paths::rmTree($work . '/' . $e)) {
                $n++;
            } else {
                error_log('[update] could not remove the leftover work folder storage/updates/work/' . $e . '; it is tried again on the next run');
            }
        }
        $tmp = APP_ROOT . '/storage/updates/tmp';
        foreach (glob($tmp . '/asset-*') ?: [] as $f) {
            if (is_file($f) && !is_link($f) && (int) @filemtime($f) < time() - 3600 && Fs::remove($f)) {
                $n++;
            }
        }
        return $n;
    }

    // ------------------------------------------------------------------ files

    /**
     * What the update writes: package files that differ from the live ones, minus what belongs to the site.
     * @param array<string,string> $files manifest path => sha256
     * @return array{ops:list<array<string,mixed>>,same:int,kept:list<string>}
     */
    private static function plan(array $files, string $new): array
    {
        $ops = [];
        $same = 0;
        $kept = [];
        $installed = is_file(APP_ROOT . '/config/config.php');
        foreach ($files as $rel => $sha) {
            $rel = (string) $rel;
            $policy = self::policy($rel, $installed);
            $dst = APP_ROOT . '/' . $rel;
            if ($policy === 'skip') { $kept[] = $rel; continue; }
            if (is_link($dst) || is_dir($dst)) { $kept[] = $rel; continue; }   // never replace a link or folder
            $exists = is_file($dst);
            if ($policy === 'seed' && $exists) { $kept[] = $rel; continue; }
            $staged = $new . '/' . $rel;
            if ($policy === 'merge') {
                $merged = self::mergeHtaccess((string) file_get_contents($staged), $exists ? (string) file_get_contents($dst) : null, \App\Url::path());
                $staged = $new . '/.htaccess.merged';
                if (!Fs::putFile($staged, $merged)) {
                    throw new UpdateException('The merged .htaccess could not be written to the staging folder (disk full or no permission); nothing was changed.');
                }
                $sha = hash('sha256', $merged);
            }
            $before = $exists ? (string) hash_file('sha256', $dst) : null;
            if ($before !== null && hash_equals($before, (string) $sha)) { $same++; continue; }
            $ops[] = ['rel' => $rel, 'action' => 'write', 'existed' => $exists, 'sha_before' => $before, 'sha_after' => (string) $sha,
                      'saved' => $exists ? self::$work . '/old/' . $rel : null, 'staged' => $staged];
        }
        // files the previous update installed that the new version no longer has (only when unchanged since)
        $prev = json_decode((string) @file_get_contents(APP_ROOT . '/storage/updates/installed.json'), true);
        foreach ((array) ($prev['files'] ?? []) as $rel => $sha) {
            $rel = (string) $rel;
            if (isset($files[$rel]) || Package::badName($rel) !== null || self::policy($rel, $installed) !== 'write') { continue; }
            $dst = APP_ROOT . '/' . $rel;
            if (is_file($dst) && !is_link($dst) && hash_equals((string) $sha, (string) hash_file('sha256', $dst))) {
                $ops[] = ['rel' => $rel, 'action' => 'remove', 'existed' => true, 'sha_before' => (string) $sha, 'sha_after' => null, 'saved' => self::$work . '/old/' . $rel, 'staged' => null];
            }
        }
        usort($ops, static fn (array $a, array $b): int => [(int) preg_match(self::LATE, $a['rel']), $a['rel']] <=> [(int) preg_match(self::LATE, $b['rel']), $b['rel']]);
        return ['ops' => $ops, 'same' => $same, 'kept' => $kept];
    }

    /**
     * write: replaced when different; seed: added only when missing (the site's own copy stays); merge: .htaccess,
     * the cPanel and canonical-host blocks of the live file are kept; skip: never written by an update.
     */
    public static function policy(string $rel, bool $installed = true): string
    {
        if (Package::forbidden($rel)) { return 'skip'; }
        if ($rel === '.htaccess') { return 'merge'; }
        if ($rel === 'install.php' && $installed) { return 'skip'; }
        if (preg_match('#^(config|storage|assets/uploads)/#', $rel)) {
            // protection files stay current; everything else there is the site's (brand defaults, uploads, data)
            return preg_match('#/(\.htaccess|index\.html)$#', $rel) ? 'write' : 'seed';
        }
        if (preg_match('#^errors/[^/]+\.html$#', $rel)) { return 'seed'; }                 // regenerated from the settings
        if (preg_match('#^(robots\.txt|ads\.txt|app-ads\.txt|sitemap[^/]*\.xml|favicon\.ico|google[0-9a-f]+\.html|BingSiteAuth\.xml|yandex_[0-9a-f]+\.html|\.user\.ini|php\.ini|web\.config)$#i', $rel)) {
            return 'seed';
        }
        return 'write';
    }

    /**
     * The package's .htaccess with this server's cPanel-generated blocks and canonical-host block kept, and its error
     * pages inside the installation folder $folder ("" at the domain root, see Url::errorDocuments).
     */
    public static function mergeHtaccess(string $new, ?string $current, string $folder = ''): string
    {
        $new = \App\Url::errorDocuments($new, $folder);
        if ($current === null || $current === '') {
            return $new;
        }
        $keep = '';
        if (preg_match_all('/^# (?:php -- )?BEGIN cPanel-generated.*?^# (?:php -- )?END cPanel-generated[^\n]*\n?/ms', $current, $m)) {
            $keep = implode('', array_map(static fn (string $b): string => rtrim($b, "\n") . "\n", $m[0])) . "\n";
            foreach ($m[0] as $b) {
                $new = str_replace($b, '', $new);
            }
        }
        $blk = '/^[ \t]*# BEGIN canonical host.*?^[ \t]*# END canonical host[^\n]*$/ms';
        if (preg_match($blk, $current, $cm) && preg_match($blk, $new)) {
            // the kept block redirects to the preferred address (RIDHU_URI, set by the package's rules before it), so a
            // wrong host and a wrong trailing slash take one 301; blocks written before 1.10.3 used the raw request path
            $kept = str_contains($new, 'E=RIDHU_URI:') ? (string) preg_replace('/%\{REQUEST_URI\}(\s+\[R=301)/', '%{ENV:RIDHU_URI}$1', $cm[0]) : $cm[0];
            $new = (string) preg_replace_callback($blk, static fn (): string => $kept, $new, 1);
        }
        return $keep . ltrim($new, "\n");
    }

    /** @return list<string> package paths (relative) whose target the web server cannot write */
    private static function permissionProblems(array $paths): array
    {
        $bad = [];
        $installed = is_file(APP_ROOT . '/config/config.php');
        $seen = [];
        foreach ($paths as $rel) {
            $rel = (string) $rel;
            if (self::policy($rel, $installed) === 'skip') { continue; }
            $dst = APP_ROOT . '/' . $rel;
            if (self::policy($rel, $installed) === 'seed' && file_exists($dst)) { continue; }
            $dir = dirname($dst);
            while (!is_dir($dir) && strlen($dir) > strlen(APP_ROOT)) { $dir = dirname($dir); }   // nearest existing folder
            if (!isset($seen[$dir])) {
                $seen[$dir] = is_writable($dir);
                if (!$seen[$dir]) { $bad[] = ltrim(substr($dir, strlen(APP_ROOT)), '/') . '/'; }
            }
            if (is_file($dst) && !is_readable($dst)) { $bad[] = $rel; }
        }
        return array_values(array_unique(array_map(static fn ($p) => $p === '/' ? '(website folder)' : $p, $bad)));
    }

    /** Save every file that changes (complete copies, checked), then replace each one atomically. */
    private static function apply(array $ops): void
    {
        self::journal('ops', $ops);
        self::journal('app_state', 'saving');
        foreach ($ops as $p) {
            if (!$p['existed']) { continue; }
            $src = APP_ROOT . '/' . $p['rel'];
            $d = dirname((string) $p['saved']);
            if (!is_dir($d) && !@mkdir($d, 0700, true) && !is_dir($d)) {
                throw new UpdateException('A folder for the saved copies could not be created (disk full?); nothing was changed.');
            }
            $tmp = $p['saved'] . '.part';
            if (!Fs::copyVerified($src, $tmp, (string) $p['sha_before']) || !Fs::move($tmp, (string) $p['saved'])) {
                @unlink($tmp);
                throw new UpdateException('The current file ' . $p['rel'] . ' could not be saved for a rollback; nothing was changed.');
            }
        }
        self::journal('app_state', 'applying');
        self::journal('state', 'applying');
        $fault = Config::fault('apply');
        $n = 0;
        $total = count($ops);
        foreach ($ops as $i => $p) {
            $dst = APP_ROOT . '/' . $p['rel'];
            if ($fault && $i >= intdiv($total, 2)) {
                throw new UpdateException('The file ' . $p['rel'] . ' could not be written (simulated).');
            }
            if ($p['action'] === 'remove') {
                if (is_file($dst) && !@unlink($dst)) {
                    throw new UpdateException('The old file ' . $p['rel'] . ' could not be removed.');
                }
            } else {
                $d = dirname($dst);
                if (!is_dir($d) && !@mkdir($d, 0755, true) && !is_dir($d)) {
                    throw new UpdateException('The folder for ' . $p['rel'] . ' could not be created.');
                }
                $mode = $p['existed'] ? (fileperms($dst) & 0777) : 0644;
                if (!Fs::copyAtomic((string) $p['staged'], $dst, (string) $p['sha_after'], $mode)) {
                    $cause = Fs::lastError()['message'] ?? '';
                    throw new UpdateException('The file ' . $p['rel'] . ' could not be written (disk full or no permission' . ($cause !== '' ? ': ' . $cause : '') . ').');
                }
            }
            if (Http::callable('opcache_invalidate')) { @opcache_invalidate($dst, true); }
            if (++$n % 100 === 0) {
                self::step('apply', 58 + (int) (16 * $n / max(1, $total)), 'Installing new files: ' . $n . ' of ' . $total);
            }
        }
        self::journal('app_state', 'done');
        self::journal('state', 'applied');
    }

    /** @return list<string> problems ([] = every file is as before the update) */
    private static function rollbackFiles(array $j): array
    {
        if (!in_array((string) ($j['app_state'] ?? ''), ['saving', 'applying', 'done'], true)) {
            return [];
        }
        $problems = [];
        foreach (array_reverse((array) ($j['ops'] ?? [])) as $p) {
            $dst = APP_ROOT . '/' . $p['rel'];
            try {
                if ($p['existed']) {
                    $now = is_file($dst) ? (string) hash_file('sha256', $dst) : '';
                    if ($now === $p['sha_before']) { continue; }
                    if (!is_file((string) $p['saved'])) { $problems[] = 'no saved copy of ' . $p['rel']; continue; }
                    if (!Fs::copyAtomic((string) $p['saved'], $dst, (string) $p['sha_before'])) { $problems[] = 'could not put back ' . $p['rel']; continue; }
                } elseif (is_file($dst)) {
                    @unlink($dst);                            // a file the update added
                }
                if (Http::callable('opcache_invalidate')) { @opcache_invalidate($dst, true); }
            } catch (\Throwable $e) {
                $problems[] = $p['rel'] . ': ' . self::clean($e->getMessage());
            }
        }
        foreach ((array) ($j['ops'] ?? []) as $p) {
            $dst = APP_ROOT . '/' . $p['rel'];
            if ($p['existed'] ? !(is_file($dst) && hash_equals((string) $p['sha_before'], (string) hash_file('sha256', $dst))) : is_file($dst)) {
                $problems[] = 'not as before: ' . $p['rel'];
                if (count($problems) > 20) { break; }
            }
        }
        return $problems;
    }

    private static function saveInstalled(string $version, array $files): void
    {
        $f = APP_ROOT . '/storage/updates/installed.json';
        // The next update's plan() prunes files from this list, so a torn write would prune (or
        // keep) the wrong set. Never rename a partial file — but by the time this runs the update
        // is verified and applied, so a record failure must NOT roll it back: log it, leave the
        // previous record untouched, and let the next update rebuild it (plan() tolerates a
        // missing/stale record by pruning nothing).
        if (!Fs::putJson($f, ['version' => $version, 'installed_at' => date('c'), 'files' => $files])) {
            error_log('[update] installed-file record could not be written for ' . $version . ' (storage/updates/installed.json); the update itself is complete');
            self::note('Warning: the installed-file record could not be refreshed (' . $f . '); the next update rebuilds it.');
        }
    }

    // ------------------------------------------------------------------ the new version's side (self-requests)

    /**
     * Request to this site's admin/updates-api.php carrying the lock token (so it passes maintenance mode and needs
     * no session). The answering code is whatever is installed at that moment, i.e. the new version after "apply".
     * @return array<string,mixed> the JSON answer, or ['ok' => false, 'error' => …]
     */
    private static function selfRequest(string $action, int $timeout): array
    {
        $url = rtrim(base_url(), '/') . '/admin/updates-api.php?internal=' . rawurlencode($action) . '&id=' . self::$id;
        $r = Http::get($url, 'GET', $timeout, ['headers' => ['X-Ridhu-Restore-Check: ' . Lock::token(), 'Accept: application/json'], 'verify_tls' => false]);
        if ($r === null) {
            return ['ok' => false, 'error' => 'no answer: ' . Http::lastError()];
        }
        $j = json_decode($r['body'], true);
        if (!is_array($j)) {
            return ['ok' => false, 'error' => 'HTTP ' . $r['code'] . (preg_match('#(Fatal|Parse) error#i', $r['body']) ? ' with a PHP error' : ' without a valid answer')];
        }
        return $j;
    }

    /**
     * The token-authenticated actions of admin/updates-api.php, run by the updater against the installed code.
     * Only while an update holds the lock, and only with its secret token (compared in constant time by the caller).
     * @return array<string,mixed>
     */
    public static function internal(string $action): array
    {
        switch ($action) {
            case 'ping':
                return ['ok' => true, 'version' => Cms::VERSION, 'php' => PHP_VERSION, 'sapi' => PHP_SAPI, 'extensions' => get_loaded_extensions()];
            case 'refresh':
                $ok = Http::callable('opcache_reset') ? (bool) @opcache_reset() : false;
                return ['ok' => true, 'opcache' => $ok];
            case 'migrate':
                if (Config::fault('migrate')) {
                    return ['ok' => false, 'error' => 'Migration failed (simulated).'];
                }
                Upgrade::run(true);
                $lr = Upgrade::lastRun();
                $m = $lr['migrations'] ?? null;
                foreach (glob(APP_ROOT . '/storage/cache/*.cache') ?: [] as $f) { @unlink($f); }
                try { \App\SitemapStore::dirtyAll(); } catch (\Throwable) {}
                try { \App\ErrorPages::writeStatic(); } catch (\Throwable) {}
                if (!$lr['ran'] || !is_array($m)) {
                    return ['ok' => false, 'error' => 'the upgrade did not run (another request held the upgrade lock)', 'version' => Cms::VERSION];
                }
                if (!$m['ok']) {
                    return ['ok' => false, 'error' => 'migration ' . $m['failed'] . ': ' . $m['error'], 'version' => Cms::VERSION, 'applied' => $m['applied']];
                }
                if ($lr['failures'] > 0) {
                    return ['ok' => false, 'error' => $lr['failures'] . ' upgrade step(s) failed (see the PHP error log)', 'version' => Cms::VERSION];
                }
                return ['ok' => true, 'version' => Cms::VERSION, 'applied' => $m['applied'], 'current' => Migrations::current()];
        }
        return ['ok' => false, 'error' => 'unknown action'];
    }

    // ------------------------------------------------------------------ verification

    /**
     * @param list<array<string,mixed>> $ops
     * @return array{checks:array<string,array{0:string,1:string}>,critical:list<string>,warnings:list<string>}
     */
    private static function verifyInstall(string $to, array $ops, string $configSha): array
    {
        $c = [];
        $crit = [];
        $warn = [];
        $add = static function (string $key, string $label, string $res, string $detail, bool $critical) use (&$c, &$crit, &$warn): void {
            $c[$key] = [$res, $label . ': ' . $detail];
            if ($res === 'fail') { $critical ? $crit[] = $label . ' ' . $detail : $warn[] = $label . ' ' . $detail; }
            if ($res === 'warn') { $warn[] = $label . ' ' . $detail; }
        };
        $ping = self::selfRequest('ping', 30);
        $v = (string) ($ping['version'] ?? '');
        $add('version', 'Version', $v === $to ? 'ok' : 'fail', $v === $to ? $to . ' is running' : 'the site runs "' . ($v ?: 'nothing') . '" instead of ' . $to, true);
        $tables = ['settings', 'users', 'articles', 'categories', 'media', 'web_stories', 'live_blogs', 'schema_migrations', 'cms_updates'];
        $missing = [];
        foreach ($tables as $t) {
            try {
                Database::scalar('SELECT COUNT(*) FROM `' . $t . '`');
            } catch (\Throwable) {
                $missing[] = $t;
            }
        }
        $add('database', 'Database', $missing === [] ? 'ok' : 'fail', $missing === [] ? count($tables) . ' core tables answer' : 'no answer for the table(s) ' . implode(', ', $missing), true);
        $add('config', 'Configuration', $configSha !== '' && self::configHash() === $configSha ? 'ok' : 'fail', $configSha !== '' && self::configHash() === $configSha ? 'config/config.php unchanged' : 'config/config.php changed or unreadable', true);
        $bad = [];
        foreach ($ops as $p) {
            $dst = APP_ROOT . '/' . $p['rel'];
            if ($p['action'] === 'write' ? !(is_file($dst) && hash_equals((string) $p['sha_after'], (string) hash_file('sha256', $dst))) : is_file($dst)) {
                $bad[] = $p['rel'];
            }
        }
        $add('files', 'Files', $bad === [] ? 'ok' : 'fail', $bad === [] ? count($ops) . ' changed files match the package' : count($bad) . ' files differ from the package (' . implode(', ', array_slice($bad, 0, 3)) . ')', true);
        $base = rtrim(base_url(), '/');
        $page = static function (string $key, string $label, string $url, string $needle, bool $critical) use ($add): void {
            $r = Restore::pageCheck($url, $needle);
            $res = $r['result'] === 'skip' ? 'fail' : $r['result'];
            $add($key, $label, $res, $r['detail'], $critical);
        };
        $page('home', 'Home page', $base . '/', '', true);
        $page('admin', 'Admin sign-in', $base . '/admin/login.php', 'password', true);
        try {
            $slug = Database::scalar("SELECT slug FROM articles WHERE status = 'published' ORDER BY published_at DESC LIMIT 1");
        } catch (\Throwable) {
            $slug = null;
        }
        if (is_string($slug) && $slug !== '') {
            $page('article', 'Article page (pretty URL)', article_url($slug), '', true);
        } else {
            $c['article'] = ['skip', 'Article page: no published article'];
        }
        $page('stories', 'Web stories', $base . '/web-stories/', '', true);
        $page('live', 'Live updates', $base . '/live/', '', true);
        $page('sitemap', 'Sitemap', $base . '/sitemap.xml', 'sitemap', false);
        $page('robots', 'robots.txt', $base . '/robots.txt', 'user-agent', false);
        try {
            $media = Database::scalar("SELECT url FROM media WHERE status <> 'deleted' AND trashed_at IS NULL AND url LIKE '%assets/uploads/%' ORDER BY id DESC LIMIT 1");
        } catch (\Throwable) {
            $media = null;
        }
        if (is_string($media) && $media !== '') {
            $rel = ltrim((string) preg_replace('#^https?://[^/]+#i', '', $media), '/');
            $add('media', 'Media', is_file(APP_ROOT . '/' . $rel) ? 'ok' : 'warn', is_file(APP_ROOT . '/' . $rel) ? 'uploads in place' : 'the newest media file is missing on disk', false);
        }
        if (Config::fault('verify')) {
            $add('simulated', 'Simulated check', 'fail', 'failed (test)', true);
        }
        return ['checks' => $c, 'critical' => $crit, 'warnings' => $warn];
    }

    // ------------------------------------------------------------------ helpers

    private static function configHash(): string
    {
        $f = APP_ROOT . '/config/config.php';
        return is_readable($f) ? (string) hash_file('sha256', $f) : '';
    }

    /** Load every class the update and its rollback use before their files may be replaced. */
    private static function preload(): void
    {
        foreach (['Update', 'Backup', 'Infrastructure'] as $ns) {
            foreach (glob(APP_ROOT . '/src/' . $ns . '/*.php') ?: [] as $f) { class_exists('App\\' . $ns . '\\' . basename($f, '.php')); }
        }
        foreach (['App\\Http', 'App\\SeoLog', 'App\\Settings', 'App\\Database', 'App\\Cms', 'App\\ErrorPages', 'App\\SitemapStore', 'App\\Migrations', 'App\\Upgrade',
                  'App\\Collab\\Notify', 'App\\Collab\\Config', 'App\\Integrity', 'App\\SiteIcon'] as $c) {
            class_exists($c);
        }
    }

    /** An error message without server paths. */
    private static function clean(string $m): string
    {
        return mb_substr(str_replace([APP_ROOT . '/', APP_ROOT], ['', '(site)'], $m), 0, 400);
    }

    public static function human(int $b): string
    {
        $u = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        $n = (float) $b;
        while ($n >= 1024 && $i < 4) { $n /= 1024; $i++; }
        return ($i === 0 ? (string) $b : number_format($n, 1)) . ' ' . $u[$i];
    }
}
