<?php

declare(strict_types=1);

namespace App\Backup;

use App\Database;
use App\Infrastructure\Fs;
use App\SeoLog;
use App\Settings;
use ZipArchive;

/**
 * Staged restore with rollback.
 *
 *   1 Preflight     Validator::inspect (structure, manifest, version, every checksum, password, space, extensions)
 *   2 Snapshot      a full, verified recovery backup of the current site; no snapshot = no restore
 *   3 Staging       database into _rs_* tables (no foreign keys yet), files unpacked into a private staging folder
 *                   on the same disk, checksums checked while unpacking, row and file counts compared with the manifest
 *   4 Restoration   maintenance mode (503); live foreign keys dropped (names are unique per database); one atomic
 *                   RENAME TABLE moves live tables to _old_* and staged ones in; the backup's foreign keys are added with
 *                   their original names; folders are swapped with rename(); migrations bring an older backup up to date
 *   5 Verification  row counts, every restored file's SHA-256, site identity, database queries, a request to the home page
 *   6 Completion    old tables and folders removed, maintenance off, history and activity log updated
 *
 * Every change to the live site is written to a journal (storage/backups/journal/) before it is made. On any failure
 * rollback() undoes exactly what the journal lists, in reverse; an interrupted restore (process killed) is rolled back
 * the same way by recover() on the next request, cron run or from the admin page.
 */
final class Restore
{
    public const STAGES = ['queued' => 'Waiting to start', 'preflight' => '1/6 Preflight checks', 'snapshot' => '2/6 Recovery snapshot',
        'staging' => '3/6 Staging', 'restore' => '4/6 Restoring', 'verify' => '5/6 Verifying', 'done' => '6/6 Completed',
        'rollback' => 'Rolling back', 'failed' => 'Failed', 'rolled_back' => 'Rolled back'];

    /** Test hook (CLI tests only): throw at a named step to prove the rollback. */
    public static ?string $failAt = null;

    /**
     * Command line only (tools/backup.php restore --trust-application): write application files from a backup that
     * was not signed by this installation, e.g. disaster recovery on a new server. Never settable from the web.
     */
    public static bool $trustApplication = false;

    /** Result of the check after the last rollback (tables, foreign keys, row counts, application files). */
    private static string $rollbackCheck = '';

    private static array $journal = [];
    private static string $journalFile = '';
    private static int $rid = 0;

    public static function find(int $id): ?array
    {
        return Database::selectOne('SELECT * FROM backup_restores WHERE id = :id', [':id' => $id]);
    }

    /**
     * @param list<string>|null $parts what to restore (Catalog::PARTS); null = everything the backup contains
     * @param bool|null $keepEnv keep this server's address settings and credentials; null = only when the backup comes
     *                           from another address
     */
    public static function start(int $backupId, ?int $by, ?array $parts = null, ?bool $keepEnv = null): int
    {
        $b = Manager::find($backupId);
        if ($b === null || $b['status'] !== 'completed' || $b['file'] === null) {
            throw new BackupException('Only a completed backup can be restored.');
        }
        $have = Manager::parts($b);
        $want = $parts === null ? $have : array_values(array_intersect(Catalog::normaliseParts($parts), $have));
        // application code only from a backup signed by this installation (checked again against the archive itself)
        $bm = json_decode((string) ($b['manifest'] ?? ''), true);
        if (in_array('application', $want, true) && !self::mayWriteApplication(is_array($bm) ? $bm : [])) {
            if ($parts !== null) {
                throw new BackupException(self::UNTRUSTED_APP);
            }
            $want = array_values(array_diff($want, ['application']));
        }
        if ($want === []) {
            throw new BackupException('Choose at least one part of the backup to restore.');
        }
        if (Database::scalar("SELECT COUNT(*) FROM backup_restores WHERE status IN ('queued','running') AND heartbeat_at > NOW() - INTERVAL 10 MINUTE")) {
            throw new BackupException('A restore is already waiting or running.');   // a double click never starts two
        }
        Database::execute("INSERT INTO backup_restores (backup_id, backup_name, parts, status, stage, created_by, created_at, heartbeat_at) VALUES (:b, :n, :p, 'queued', 'queued', :by, NOW(), NOW())",
            [':b' => $backupId, ':n' => $b['name'], ':p' => json_encode(['parts' => $want, 'keep_env' => $keepEnv, 'explicit' => $parts !== null]), ':by' => $by]);
        return Database::lastInsertId();
    }

    /** @return array{parts:list<string>,keep_env:?bool} */
    public static function options(array $r): array
    {
        $o = json_decode((string) ($r['parts'] ?? ''), true);
        return ['parts' => Catalog::normaliseParts((array) ($o['parts'] ?? Catalog::PRESETS['full'][1])) ?: Catalog::PRESETS['full'][1],
                'keep_env' => isset($o['keep_env']) ? (bool) $o['keep_env'] : null, 'explicit' => (bool) ($o['explicit'] ?? false)];
    }

    public const UNTRUSTED_APP = 'Application files are restored only from a backup made by this installation (its signature proves the code was not changed). This backup was made elsewhere or modified, so its code is not installed: restore the other parts, or use php tools/backup.php restore ID --yes --trust-application on the server.';

    /** Application code may be written from this manifest: signed here, or trusted explicitly on the command line. */
    public static function mayWriteApplication(array $m): bool
    {
        return Paths::signedHere($m) || (self::$trustApplication && PHP_SAPI === 'cli');
    }

    /** Stage order, for the failure report (which stages were completed). */
    private const ORDER = ['preflight', 'snapshot', 'staging', 'restore', 'verify', 'done'];

    private static function step(string $stage, int $pct, string $msg): void
    {
        Database::execute('UPDATE backup_restores SET stage = :s, progress = :p, message = :m, heartbeat_at = NOW(), log = CONCAT(COALESCE(log, \'\'), :l) WHERE id = :id',
            [':s' => $stage, ':p' => $pct, ':m' => mb_substr($msg, 0, 255), ':l' => date('H:i:s') . ' ' . $msg . "\n", ':id' => self::$rid]);
    }

    /** A line in the restore's log without changing its stage or progress (details for debugging). */
    private static function note(string $msg): void
    {
        Database::execute('UPDATE backup_restores SET log = CONCAT(COALESCE(log, \'\'), :l) WHERE id = :id', [':l' => date('H:i:s') . ' ' . mb_substr($msg, 0, 500) . "\n", ':id' => self::$rid]);
    }

    private static function fail(string $at): void
    {
        TestHook::pause($at);
        if (self::$failAt === $at && PHP_SAPI === 'cli') {
            throw new BackupException("Simulated failure at “{$at}” (test).");
        }
    }

    private static function journal(string $key, mixed $value): void
    {
        self::$journal[$key] = $value;
        self::$journal['updated'] = time();
        // checked atomic write (Infrastructure\Fs): a short write or failed rename fails here and
        // leaves the previous journal intact, so rollback always reads a complete record
        if (!Fs::putJson(self::$journalFile, self::$journal)) {
            throw new BackupException('The restore journal could not be written; nothing further is changed.');
        }
    }

    /** @return array{ok:bool,error:string,warnings:list<string>,rolled_back:bool} */
    public static function run(int $rid, ?string $password = null): array
    {
        $r = self::find($rid);
        if ($r === null || $r['status'] !== 'queued') {
            return ['ok' => false, 'error' => 'This restore is not waiting to start.', 'warnings' => [], 'rolled_back' => false];
        }
        @set_time_limit(0);
        @ignore_user_abort(true);
        self::$rid = $rid;
        $warnings = [];
        $kept = [];
        $checks = [];
        $appPlan = [];
        $appNote = 'not in this backup';
        $b = Manager::find((int) $r['backup_id']);
        $opt = self::options($r);
        try {
            Lock::acquire('restore', $rid, false);
        } catch (BackupException $e) {
            Database::execute("UPDATE backup_restores SET status = 'failed', stage = 'failed', error = :e, finished_at = NOW() WHERE id = :id", [':e' => $e->getMessage(), ':id' => $rid]);
            return ['ok' => false, 'error' => $e->getMessage(), 'warnings' => [], 'rolled_back' => false];
        }
        self::$journalFile = Paths::dir('journal') . '/restore-' . $rid . '.json';
        self::$journal = [];
        Database::execute("UPDATE backup_restores SET status = 'running' WHERE id = :id", [':id' => $rid]);
        try {
            self::journal('restore_id', $rid);
            self::journal('state', 'preflight');
            // ---------------------------------------------------------------- 1 preflight
            self::step('preflight', 3, 'Checking the backup: structure, manifest, version, every checksum');
            $path = Paths::archive((string) ($b['file'] ?? ''));
            if ($b === null || !is_file($path)) {
                throw new BackupException('The backup archive is missing.');
            }
            $pre = Validator::inspect($path, $password, true);
            if (!$pre['ok']) {
                throw new BackupException('Preflight failed: ' . implode(' ', array_slice($pre['errors'], 0, 4)));
            }
            if ($pre['encrypted'] && $pre['password_ok'] !== true) {
                throw new BackupException('Preflight failed: the backup is encrypted and needs its password.');
            }
            if ($pre['checksums'] === []) {
                throw new BackupException('Preflight failed: the checksums could not be verified.');
            }
            $warnings = $pre['warnings'];
            $m = $pre['manifest'];
            $parts = array_values(array_intersect($opt['parts'], (array) $pre['parts']));
            if ($parts === []) {
                throw new BackupException('Preflight failed: the backup does not contain the parts chosen for this restore.');
            }
            $appNote = in_array('application', (array) $pre['parts'], true) ? '' : 'not in this backup';
            if (in_array('application', (array) $pre['parts'], true) && !in_array('application', $parts, true)) {
                $appNote = self::mayWriteApplication($m) ? 'not chosen for this restore' : 'not installed: the backup was made by another installation or modified (this server\'s code was kept)';
            }
            if (in_array('application', $parts, true) && !($pre['signed_here'] || (self::$trustApplication && PHP_SAPI === 'cli'))) {
                if ($opt['explicit']) {
                    throw new BackupException('Preflight failed: ' . self::UNTRUSTED_APP);
                }
                $parts = array_values(array_diff($parts, ['application']));
                $appNote = 'not installed: the backup was made by another installation or modified (this server\'s code was kept)';
                if ($parts === []) { throw new BackupException('Preflight failed: ' . self::UNTRUSTED_APP); }
            }
            $withDb = in_array('database', $parts, true);
            $withApp = in_array('application', $parts, true);
            $keepEnv = $opt['keep_env'] ?? ($pre['migration'] !== null);
            self::journal('parts', $parts);
            self::fail('preflight');

            // ---------------------------------------------------------------- 2 recovery snapshot
            self::step('snapshot', 10, 'Creating a recovery snapshot of the current site');
            $snap = Manager::create('pre-restore', 'Before restoring “' . mb_substr((string) $b['name'], 0, 70) . '”', $r['created_by'] !== null ? (int) $r['created_by'] : null);
            $sr = Manager::run($snap, null, true);
            $sb = Manager::find($snap);
            if (!$sr['ok'] || $sb === null || $sb['status'] !== 'completed' || $sb['verify_status'] !== 'ok') {
                throw new BackupException('The recovery snapshot could not be created, so nothing was changed: ' . $sr['error']);
            }
            Database::execute('UPDATE backup_restores SET snapshot_id = :s WHERE id = :id', [':s' => $snap, ':id' => $rid]);
            self::journal('snapshot_id', $snap);
            self::fail('snapshot');

            // ---------------------------------------------------------------- 3 staging
            self::step('staging', 30, 'Unpacking the backup into a private staging area');
            $work = Paths::dir('work') . '/r' . $rid . '-' . bin2hex(random_bytes(4));
            if (!@mkdir($work, 0700)) {
                throw new BackupException('The staging folder could not be created.');
            }
            self::journal('work', $work);
            $z = new ZipArchive();
            if ($z->open($path, ZipArchive::RDONLY) !== true) {
                throw new BackupException('The archive could not be opened.');
            }
            if ($password !== null && $password !== '') { $z->setPassword($password); }
            $sums = $pre['checksums'];
            // the database dump
            if ($withDb) {
                Archive::extract($z, 'database/database.sql', $work . '/database.sql', $sums['database/database.sql'], (int) ($m['database']['bytes'] ?? 0) + 1);
            }
            // files: each chosen component into a staging folder on the same disk as its target (so the swap is a rename)
            $targets = array_filter(self::targets(), static fn ($k) => in_array(Catalog::prefixPart((string) $k), $parts, true), ARRAY_FILTER_USE_KEY);
            $staged = [];
            foreach ($targets as $prefix => $t) {
                $staged[$prefix] = self::stagingDir($t['path'], $work, $prefix);
                self::journal('staging_dirs', array_values($staged));
            }
            $count = 0;
            $total = 0;
            foreach (array_keys($targets) as $prefix) { $total += (int) ($m['components'][$prefix]['files'] ?? 0); }
            foreach ($sums as $entry => $sha) {
                if (!str_starts_with($entry, 'files/')) { continue; }
                if (Validator::badName($entry) !== null) {
                    throw new BackupException('Refused an unsafe entry while unpacking.');
                }
                $prefix = (string) preg_replace('#^(files/[^/]+/).*#', '$1', $entry);
                if (Catalog::prefixPart($prefix) === null) {
                    throw new BackupException('The backup contains files for an unknown area: ' . $prefix);
                }
                if (!isset($staged[$prefix])) { continue; }          // an area that is not being restored
                $rel = substr($entry, strlen($prefix));
                $dest = $staged[$prefix] . '/' . $rel;
                $st = $z->statName($entry);
                Archive::extract($z, $entry, $dest, $sha, (int) ($st['size'] ?? 0));
                // never executable, never world-writable; the owner can always read
                @chmod($dest, 0644);
                $real = realpath($dest);
                if ($real === false || !str_starts_with($real, realpath($staged[$prefix]) . '/')) {
                    throw new BackupException('Refused a file that would land outside its folder.');
                }
                if (++$count % 100 === 0) { self::step('staging', 30 + (int) (20 * $count / max(1, $total)), 'Unpacked ' . number_format($count) . ' of ' . number_format($total) . ' files'); }
            }
            $brandPhp = null;                                    // website defaults: data in the backup, PHP written by the CMS
            if (in_array('configuration', $parts, true) && isset($sums['configuration/brand.json'])) {
                Archive::extract($z, 'configuration/brand.json', $work . '/brand.json', $sums['configuration/brand.json'], 1048576);
                $brandPhp = self::brandPhp((string) file_get_contents($work . '/brand.json'));
                $currentBrand = Manager::brandDefaults();
                if ($currentBrand !== null && json_decode($currentBrand, true) === json_decode((string) file_get_contents($work . '/brand.json'), true)) {
                    $brandPhp = null;                            // same values: keep the current file (and its comments) untouched
                }
            }
            // application files: into the private work folder (written into the site only in stage 4, file by file)
            $appPlan = [];
            $appCount = 0;
            if ($withApp) {
                $appStage = $work . '/app';
                foreach ($sums as $entry => $sha) {
                    if (!str_starts_with($entry, Catalog::APP_PREFIX)) { continue; }
                    if (Validator::badName($entry) !== null) { throw new BackupException('Refused an unsafe application entry while unpacking.'); }
                    $dest = $appStage . '/' . substr($entry, strlen(Catalog::APP_PREFIX));
                    $st = $z->statName($entry);
                    Archive::extract($z, $entry, $dest, $sha, (int) ($st['size'] ?? 0));
                    @chmod($dest, ((int) ($pre['inventory'][$entry]['mode'] ?? 0644) & 0111) !== 0 ? 0755 : 0644);   // scripts stay executable
                    $real = realpath($dest);
                    if ($real === false || !str_starts_with($real, realpath($appStage) . '/')) { throw new BackupException('Refused an application file that would land outside the website folder.'); }
                    if (++$appCount % 200 === 0) { self::step('staging', 50, 'Unpacked ' . number_format($appCount) . ' application files'); }
                }
                if ($appCount !== (int) ($m['application']['count'] ?? -1)) {
                    throw new BackupException("Unpacked $appCount application files, the manifest lists " . (int) ($m['application']['count'] ?? 0) . '.');
                }
                $appPlan = self::applicationPlan($sums, $work);
            }
            $z->close();
            if ($count !== $total) {
                throw new BackupException("Unpacked $count files, the manifest lists $total.");
            }
            self::fail('staging-files');
            $expected = $withDb ? array_keys((array) $m['database']['tables']) : [];
            $imp = ['rows' => [], 'fks' => []];
            if ($withDb) {
                self::step('staging', 52, 'Loading the database into staging tables');
                self::journal('staging_tables', true);
                $imp = DatabaseDump::importToStaging($work . '/database.sql', $expected, static function (string $t, int $i) use ($expected): void {
                    if ($i % 5 === 0) { self::step('staging', 52 + (int) (14 * $i / max(1, count($expected))), 'Loaded table ' . $t); }
                });
                foreach ((array) $m['database']['tables'] as $t => $rows) {
                    if (($imp['rows'][$t] ?? -1) !== (int) $rows) {
                        throw new BackupException("Table $t: " . ($imp['rows'][$t] ?? 0) . " rows staged, the backup has $rows.");
                    }
                }
                // nobody can sign in afterwards without an active administrator: refuse before anything is replaced
                if (in_array('users', $expected, true) && (int) Database::scalar('SELECT COUNT(*) FROM `' . DatabaseDump::STAGE . "users` WHERE role = 'admin' AND status = 'active'") === 0) {
                    throw new BackupException('The backup has no active administrator account; after restoring it nobody could sign in to the CMS.');
                }
                // settings kept from this server: withheld secrets always, address settings and every credential when moving the site
                $keepKeys = (string) ($m['secrets']['policy'] ?? '') === 'withheld' ? (array) ($m['secrets']['keys'] ?? []) : [];
                if ($keepEnv) {
                    $keepKeys = array_merge($keepKeys, Catalog::ENVIRONMENT_KEYS, Catalog::secretKeys(), (array) ($m['secrets']['keys'] ?? []));
                }
                $keepKeys = array_values(array_unique(array_filter(array_map('strval', $keepKeys), static fn ($k) => preg_match('/^[a-z0-9_.-]{1,100}$/i', $k))));
                if ($keepKeys !== []) {
                    $in = implode(',', array_fill(0, count($keepKeys), '?'));
                    foreach (Database::select("SELECT setting_key, setting_value FROM settings WHERE setting_key IN ($in)", $keepKeys) as $row) {
                        $k = (string) $row['setting_key'];
                        // an empty credential here means "this server has none": the backup's value (if it has one) is used
                        if ((string) $row['setting_value'] === '' && !in_array($k, Catalog::ENVIRONMENT_KEYS, true)) { continue; }
                        $kept[$k] = (string) $row['setting_value'];
                    }
                }
                // credentials the backup left out and this server does not have either: say so (e.g. a fresh install)
                if ((string) ($m['secrets']['policy'] ?? '') === 'withheld') {
                    $none = [];
                    foreach ((array) ($m['secrets']['keys'] ?? []) as $k) {
                        if (($kept[$k] ?? '') === '' && Database::scalar('SELECT COUNT(*) FROM `' . DatabaseDump::STAGE . 'settings` WHERE setting_key = :k', [':k' => (string) $k])) { $none[] = (string) $k; }
                    }
                    if ($none !== []) {
                        $warnings[] = 'This backup was made without credentials and this server has none for: ' . implode(', ', $none) . '. Enter the API keys again in Settings'
                            . (in_array('vapid_private', $none, true) ? '; a new push key is created, so readers have to allow notifications again' : '') . '. Use an encrypted backup to move credentials.';
                    }
                }
                self::fail('staging-db');
            }

            // ---------------------------------------------------------------- 4 restoration (maintenance window)
            self::step('restore', 68, 'Maintenance mode on: replacing ' . ($withDb && $targets !== [] ? 'the database and files' : ($withDb ? 'the database' : 'the files')));
            Lock::setMaintenance(true);
            $preCounts = [];
            foreach (Catalog::tables() as $t) { $preCounts[$t] = (int) Database::scalar('SELECT COUNT(*) FROM `' . $t . '`'); }
            self::journal('pre_counts', $preCounts);              // compared after a rollback
            self::journal('state', 'swapping');
            if (PHP_SAPI !== 'cli') { sleep(2); }                    // let requests that started before maintenance finish
            if ($withDb) {
            $live = Catalog::tables();
            $liveFks = [];
            foreach ($live as $t) { $liveFks[$t] = DatabaseDump::foreignKeys($t); }
            self::journal('live_tables', $live);
            self::journal('live_fks', $liveFks);
            $pdo = Database::pdo();
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
            $dropped = [];
            foreach ($liveFks as $t => $fks) {
                foreach ($fks as $fk) {
                    $pdo->exec('ALTER TABLE `' . $t . '` DROP FOREIGN KEY `' . str_replace('`', '``', $fk['name']) . '`');
                    $dropped[] = [$t, $fk['name']];
                    self::journal('live_fks_dropped', $dropped);
                }
            }
            self::fail('fks-dropped');
            DatabaseDump::dropPrefixed(DatabaseDump::OLD);
            $pairs = [];
            foreach ($live as $t) { $pairs[] = '`' . $t . '` TO `' . DatabaseDump::OLD . $t . '`'; }
            foreach ($expected as $t) { $pairs[] = '`' . DatabaseDump::STAGE . $t . '` TO `' . $t . '`'; }
            self::journal('swap', ['old' => $live, 'new' => $expected, 'state' => 'pending']);
            $pdo->exec('RENAME TABLE ' . implode(', ', $pairs));     // atomic: every table at once, or none
            self::journal('swap', ['old' => $live, 'new' => $expected, 'state' => 'done']);
            self::fail('tables-swapped');
            $added = [];
            foreach ($imp['fks'] as $t => $list) {
                foreach ($list as $sql) {
                    $pdo->exec('ALTER TABLE `' . $t . '` ADD ' . $sql);
                    preg_match('/CONSTRAINT `([^`]+)`/', $sql, $mm);
                    $added[] = [$t, $mm[1] ?? ''];
                    self::journal('fks_added', $added);
                }
            }
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
            }
            self::step('restore', 76, ($withDb ? 'Database replaced; ' : '') . ($targets !== [] ? 'replacing files' : 'no files to replace'));
            $swapped = [];
            foreach ($targets as $prefix => $t) {
                $old = $staged[$prefix] . '.old';
                $existed = is_dir($t['path']);
                $swapped[] = ['prefix' => $prefix, 'dir' => $t['path'], 'old' => $existed ? $old : null, 'staged' => $staged[$prefix], 'state' => 'pending'];
                self::journal('files_swapped', $swapped);
                if ($existed && !Fs::move($t['path'], $old)) { throw new BackupException('The current folder ' . $t['label'] . ' could not be moved aside (' . (Fs::lastError()['message'] ?? 'unknown cause') . ').'); }
                $swapped[count($swapped) - 1]['state'] = 'moved';
                self::journal('files_swapped', $swapped);
                if (!Fs::move($staged[$prefix], $t['path'])) { throw new BackupException('The restored folder ' . $t['label'] . ' could not be put in place (' . (Fs::lastError()['message'] ?? 'unknown cause') . ').'); }
                $swapped[count($swapped) - 1]['state'] = 'done';
                self::journal('files_swapped', $swapped);
                // the CMS's own protection files stay (never taken from a backup); a failed copy is
                // reported, not silently skipped (the swapped folder would lose its protection file)
                if ($existed) {
                    foreach (Catalog::CONTROL_FILES as $cf) {
                        if (is_file($old . '/' . $cf) && is_dir($t['path']) && !Fs::copyVerified($old . '/' . $cf, $t['path'] . '/' . $cf)) {
                            throw new BackupException('The protection file ' . $cf . ' could not be kept in ' . $t['label'] . '.');
                        }
                    }
                }
                self::fail('files-' . trim($prefix, '/'));
            }
            if ($brandPhp !== null) {                            // config/brand.php, regenerated from the backup's data
                $dst = APP_ROOT . '/config/brand.php';
                $saved = $work . '/brand.php.saved';
                if (is_file($dst) && !Fs::copyVerified($dst, $saved)) { throw new BackupException('The current config/brand.php could not be saved for rollback.'); }
                $swapped[] = ['prefix' => 'configuration/brand.json', 'file' => $dst, 'saved' => is_file($dst) ? $saved : null];
                self::journal('files_swapped', $swapped);
                if (!Fs::putAtomic($dst, $brandPhp, true)) {
                    throw new BackupException('config/brand.php could not be written.');
                }
                if (function_exists('opcache_invalidate')) { @opcache_invalidate($dst, true); }
            }
            if ($withApp && $appPlan !== []) {
                self::applyApplication($appPlan);
            }
            self::fail('files-swapped');
            Settings::flush();
            // ---------------------------------------------------------------- 5 verification
            if ($withDb) {
                self::step('verify', 82, 'Verifying row counts');
                foreach ((array) $m['database']['tables'] as $t => $rows) {
                    $got = (int) Database::scalar('SELECT COUNT(*) FROM `' . $t . '`');
                    if ($got !== (int) $rows) { throw new BackupException("Verification: table $t has $got rows, the backup has $rows."); }
                }
                // every row identical to the backup: the same SHA-256 the backup computed while exporting (format 3)
                $hashes = (array) ($m['database']['table_sha256'] ?? []);
                if ($hashes !== []) {
                    self::step('verify', 83, 'Comparing the content of every table with the backup (SHA-256)');
                    foreach ($hashes as $t => $h) {
                        if ($t === 'settings') { continue; }          // values kept from this server are written below; counted above
                        if (!hash_equals((string) $h, DatabaseDump::tableHash((string) $t))) {
                            throw new BackupException("Verification: the content of table $t differs from the backup.");
                        }
                    }
                    $checks['database_content'] = ['ok', (count($hashes) - (isset($hashes['settings']) ? 1 : 0)) . ' tables identical to the backup, row by row (SHA-256); settings: ' . (int) ($m['database']['tables']['settings'] ?? 0) . ' rows'];
                } else {
                    $checks['database_content'] = ['skipped', 'This backup (format ' . (int) ($m['format_version'] ?? 1) . ') has no content hashes; row counts were compared'];
                }
                // this server's values back in place (withheld secrets; address and credentials when moving the site)
                foreach ($kept as $k => $v) {
                    Database::execute('INSERT INTO settings (setting_key, setting_value) VALUES (:k, :v) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)', [':k' => $k, ':v' => $v]);
                }
                Settings::flush();
            }
            self::step('verify', 85, 'Verifying every restored file (SHA-256)');
            $n = 0;
            foreach ($sums as $entry => $sha) {
                if (!str_starts_with($entry, 'files/')) { continue; }
                $prefix = (string) preg_replace('#^(files/[^/]+/).*#', '$1', $entry);
                if (!isset($targets[$prefix])) { continue; }
                $t = $targets[$prefix];
                $file = $t['path'] . '/' . substr($entry, strlen($prefix));
                if (!is_file($file) || !hash_equals($sha, (string) hash_file('sha256', $file))) {
                    throw new BackupException('Verification: a restored file is missing or different: ' . $entry);
                }
                $n++;
            }
            foreach ($targets as $prefix => $t) {               // nothing extra beyond the backup (and the CMS's own control files)
                if (!is_dir($t['path']) || !is_readable($t['path'])) {   // every restored folder was put in place above
                    throw new BackupException("Verification: the restored folder {$t['label']} is missing or cannot be read.");
                }
                $listed = (int) (($m['components'][$prefix]['files'] ?? 0));
                $found = 0;
                foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($t['path'], \FilesystemIterator::SKIP_DOTS)) as $f) {
                    if ($f->isFile() && !in_array($f->getFilename(), Catalog::CONTROL_FILES, true)) { $found++; }
                }
                if ($found !== $listed) { throw new BackupException("Verification: {$t['label']} has $found files, the backup has $listed."); }
            }
            if ($withApp) {
                self::step('verify', 88, 'Verifying the application files (SHA-256)');
                $live = [];
                foreach (Catalog::applicationFiles()['files'] as $f) { $live[$f['entry']] = $f['sha256']; }
                $want = array_filter($sums, static fn ($e) => str_starts_with((string) $e, Catalog::APP_PREFIX), ARRAY_FILTER_USE_KEY);
                foreach ($want as $e => $sha) {
                    if (!isset($live[$e]) || !hash_equals((string) $sha, $live[$e])) { throw new BackupException('Verification: an application file is missing or different: ' . $e); }
                }
                $extra = array_diff_key($live, $want);
                if ($extra !== []) { throw new BackupException('Verification: an application file is not in the backup: ' . (string) array_key_first($extra)); }
                $checks['application_files'] = ['ok', number_format(count($want)) . ' application files identical to the backup (SHA-256), none extra'];
            }
            self::fail('verify');
            self::step('verify', 90, 'Applying database migrations and checking the site');
            if ($withDb) {
                if (!$withApp || (string) ($m['cms']['version'] ?? '') === \App\Cms::VERSION) {
                    \App\Upgrade::run(true);                       // an older backup is brought up to this version
                }                                                    // (restored code of another version runs its own migrations)
                Settings::flush();
                self::journal('migrated', true);
                if (Settings::get('site_name', '') !== (string) ($m['site']['name'] ?? Settings::get('site_name', ''))) {
                    $warnings[] = 'The restored site name (' . Settings::get('site_name', '') . ') differs from the name recorded in the backup.';
                }
                if ((int) Database::scalar("SELECT COUNT(*) FROM users WHERE role = 'admin' AND status = 'active'") === 0) {
                    throw new BackupException('Verification: the restored site has no active administrator.');
                }
                if ($r['created_by'] !== null && (int) Database::scalar("SELECT COUNT(*) FROM users WHERE id = :u AND role = 'admin' AND status = 'active'", [':u' => (int) $r['created_by']]) === 0) {
                    $warnings[] = 'Your account is not an active administrator in the restored site: sign in with an administrator account from the backup.';
                }
                if ($pre['migration'] !== null && !$keepEnv) {
                    $warnings[] = 'The address settings were taken from the backup (' . (string) $pre['migration']['from'] . '); check Settings and SEO → Canonical URL for this server.';
                }
            }
            foreach ($targets as $t) {
                if (!is_writable($t['path'])) { $warnings[] = 'The restored folder ' . $t['label'] . ' is not writable by PHP; uploads will fail until its permissions are fixed.'; }
            }
            $cronLast = strtotime((string) (Settings::raw('seo_cron_last') ?? '')) ?: 0;
            if ($cronLast < time() - 86400) {
                $warnings[] = 'The cron job (tools/cron.php) has not run in the last 24 hours: scheduled stories, sitemaps and automatic backups need it.';
            }
            self::integrityCheck($brandPhp !== null);           // in-process: needs no HTTP client
            if ($withDb) {
                foreach (self::relationshipCheck($m) as $k => $c) { $checks[$k] = $c; }
            }
            $media = Catalog::mediaReferences();
            $mediaBefore = (int) ($m['facts']['media']['missing'] ?? 0);
            if ($withDb && in_array('uploads', $parts, true)) {
                if ($media['missing'] > $mediaBefore) {
                    throw new BackupException('Verification: ' . $media['missing'] . ' media files the database refers to are missing after the restore (the backup had ' . $mediaBefore . ' missing), e.g. ' . implode(', ', $media['examples']) . '.');
                }
                $checks['media_links'] = [$media['missing'] > 0 ? 'warn' : 'ok', number_format($media['total']) . ' media references checked: ' . ($media['missing'] === 0 ? 'every file exists' : $media['missing'] . ' missing, as in the backup (' . implode(', ', $media['examples']) . ')')];
            } else {
                $checks['media_links'] = [$media['missing'] > 0 ? 'warn' : 'ok', number_format($media['total']) . ' media references, ' . $media['missing'] . ' missing (the database and the uploads were not restored together)'];
                if ($media['missing'] > 0) { $warnings[] = $media['missing'] . ' files the database refers to are missing, e.g. ' . implode(', ', $media['examples']) . '. Restore the uploads and the database together.'; }
            }
            self::fail('home-check');
            $http = self::homeCheck();
            self::note('Home page check (' . ($http['transport'] ?: 'no HTTP client') . '): ' . $http['result'] . ' - ' . $http['detail']);
            if ($http['result'] === 'fail') { throw new BackupException('Verification: the home page ' . $http['detail'] . ' after the restore.'); }
            if ($http['result'] !== 'ok') { $warnings[] = 'The home page could not be checked from the server itself (' . $http['detail'] . '); every other check passed. Open the site to check it.'; }
            $adm = $http['result'] === 'skip' ? $http : self::pageCheck(rtrim(base_url(), '/') . '/admin/login.php', 'password');
            if ($adm['result'] === 'fail') { throw new BackupException('Verification: the admin sign-in page ' . $adm['detail'] . ' after the restore.'); }
            $checks['application'] = [$http['result'] === 'ok' && $adm['result'] === 'ok' ? 'ok' : 'warn', 'Home page ' . $http['detail'] . '; admin sign-in page ' . $adm['detail'] . ($http['transport'] !== '' ? ' (' . $http['transport'] . ')' : '')];
            self::fail('final');

            // ---------------------------------------------------------------- 6 completion
            self::journal('state', 'completed');
            Lock::setMaintenance(false);
            self::cleanup(true);
            self::clearCaches();
            $report = ['result' => 'completed', 'parts' => $parts, 'scope' => Catalog::scopeLabel($parts), 'tables' => count($expected), 'files' => $n,
                'kept_settings' => array_keys($kept), 'keep_env' => $keepEnv, 'migration' => $pre['migration'], 'warnings' => $warnings, 'snapshot_id' => $snap,
                'website' => site_name(), 'backup_uid' => (string) ($m['backup_id'] ?? ''), 'restored_at' => date('c'),
                'components' => self::componentReport($m, $parts, $withDb, $n, $appPlan, $appNote, $kept, $brandPhp !== null),
                'checks' => self::verificationReport($checks, $withDb, $n, $withApp)];
            Database::execute("UPDATE backup_restores SET status = 'completed', stage = 'done', progress = 100, message = 'Restore completed and verified', report = :rp, finished_at = NOW() WHERE id = :id",
                [':rp' => json_encode($report, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), ':id' => $rid]);
            self::step('done', 100, 'Restore completed (' . Catalog::scopeLabel($parts) . '): ' . count($expected) . ' tables, ' . number_format($n) . ' files verified' . ($kept !== [] ? '; ' . count($kept) . ' settings kept from this server' : ''));
            SeoLog::add('success', 'backup', 'Backup “' . $b['name'] . '” restored (restore #' . $rid . ', recovery snapshot #' . $snap . ')');
            Lock::release();
            @unlink(self::$journalFile);
            return ['ok' => true, 'error' => '', 'warnings' => $warnings, 'rolled_back' => false];
        } catch (\Throwable $e) {
            $msg = $e instanceof BackupException ? $e->getMessage() : 'Unexpected error: ' . mb_substr($e->getMessage(), 0, 240);
            $failedStage = 'preflight';
            try { $failedStage = (string) (Database::scalar('SELECT stage FROM backup_restores WHERE id = :id', [':id' => $rid]) ?: 'preflight'); } catch (\Throwable) {}
            $where = get_class($e) . ' at ' . str_replace(APP_ROOT . '/', '', $e->getFile()) . ':' . $e->getLine();
            if (!$e instanceof BackupException) {                 // a PHP error, not a refused check: keep where it happened for debugging
                error_log('[backup] Restore #' . $rid . ' failed at stage ' . $failedStage . ': ' . $where . ': ' . $e->getMessage());
                try { self::note('Unexpected error (' . $where . '): ' . mb_substr($e->getMessage(), 0, 240)); } catch (\Throwable) {}
            }
            $rb = self::rollback();
            try {
                $report = self::failureReport($failedStage, $msg, $rb, (int) (self::$journal['snapshot_id'] ?? 0)) + ['rollback_check' => self::$rollbackCheck];
                Database::execute("UPDATE backup_restores SET status = :s, stage = :st, failed_stage = :fs, report = :rp, error = :e, finished_at = NOW() WHERE id = :id",
                    [':s' => $rb === '' ? 'rolled_back' : 'failed', ':st' => $rb === '' ? 'rolled_back' : 'failed', ':fs' => $failedStage, ':rp' => json_encode($report, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                     ':e' => $msg . ($rb === '' ? ' The site was returned to its state before the restore.' : ' ROLLBACK INCOMPLETE: ' . $rb), ':id' => $rid]);
                SeoLog::add('error', 'backup', 'Restore #' . $rid . ' failed: ' . $msg . ($rb === '' ? ' (rolled back)' : ' (rollback incomplete: ' . $rb . ')'),
                    ['stage' => $failedStage, 'error' => $where, 'snapshot_id' => (int) (self::$journal['snapshot_id'] ?? 0), 'php' => PHP_VERSION, 'http' => \App\Http::transport(base_url()) ?: 'none']);
            } catch (\Throwable) {
                // the history could not be updated; the rollback result below still decides the lock
            }
            if ($rb === '') {
                Lock::release();
                @unlink(self::$journalFile);
            }
            return ['ok' => false, 'error' => $msg, 'warnings' => $warnings, 'rolled_back' => $rb === ''];
        }
    }

    /** Failed stage, its reason, what was completed, the recovery result and what to do next. */
    public static function failureReport(string $stage, string $reason, string $rollback, int $snapshot): array
    {
        $i = array_search($stage, self::ORDER, true);
        $completed = $i === false ? [] : array_map(static fn ($s) => self::STAGES[$s], array_slice(self::ORDER, 0, (int) $i));
        $changed = in_array($stage, ['restore', 'verify'], true);
        $next = match (true) {
            $rollback !== '' => 'The site stays in maintenance mode. Press “Roll back now” on the Backup & Restore page, or run php tools/backup.php recover. If that fails, restore the recovery snapshot' . ($snapshot ? ' (#' . $snapshot . ')' : '') . ' as described in docs/BACKUPS.md.',
            str_contains($reason, 'password') => 'Enter the correct password of the backup and start the restore again.',
            str_contains($reason, 'disk space') => 'Free disk space (or delete old backups) and start the restore again.',
            str_contains($reason, 'checksum') || str_contains($reason, 'damaged') || str_contains($reason, 'not plain values') || str_contains($reason, 'not allowed') => 'This backup is damaged or was modified. Use another backup; run “Verify” to see which check fails.',
            str_contains($reason, 'administrator') => 'Restore a backup that has an active administrator account, or restore only the files.',
            default => 'Nothing needs to be done: the site is as it was before. Fix the cause shown above and try again.',
        };
        return ['result' => $rollback === '' ? 'rolled_back' : 'rollback_incomplete', 'failed_stage' => self::STAGES[$stage] ?? $stage, 'reason' => $reason,
            'completed_stages' => $completed, 'site_changed' => $changed, 'recovery' => $rollback === '' ? ($changed ? 'Rolled back: every change was undone.' : 'Nothing had been changed yet.') : 'Rollback incomplete: ' . $rollback,
            'snapshot_id' => $snapshot ?: null, 'next' => $next];
    }

    /** Undo what the journal lists, newest first. Returns '' on success, else what could not be undone. */
    public static function rollback(): string
    {
        $j = self::$journal;
        $problems = [];
        try { self::step('rollback', 0, 'Rolling back'); } catch (\Throwable) {}
        $pdo = Database::pdo();
        try { $pdo->exec('SET FOREIGN_KEY_CHECKS = 0'); } catch (\Throwable) {}
        // application files (written last, undone first), each checked against its hash from before
        foreach (self::rollbackApplication($j) as $p) { $problems[] = $p; }
        // files, in reverse
        foreach (array_reverse((array) ($j['files_swapped'] ?? [])) as $f) {
            try {
                if (isset($f['file'])) {
                    if ($f['saved'] !== null && is_file($f['saved'])) {
                        if (!Fs::copyVerified((string) $f['saved'], (string) $f['file'])) { $problems[] = 'could not put back ' . basename($f['file']); }
                        elseif (function_exists('opcache_invalidate')) { @opcache_invalidate($f['file'], true); }
                    } elseif ($f['saved'] === null && is_file($f['file'])) {
                        @unlink($f['file']);
                    }
                    continue;
                }
                $state = $f['state'] ?? 'pending';
                if ($state === 'done' && is_dir($f['dir'])) { Fs::move($f['dir'], $f['staged'] . '.discard'); }
                if (in_array($state, ['moved', 'done'], true) && $f['old'] !== null && is_dir($f['old'])) {
                    if (is_dir($f['dir'])) { Fs::move($f['dir'], $f['staged'] . '.discard2'); }
                    if (!Fs::move($f['old'], $f['dir'])) { $problems[] = 'could not put back the folder ' . $f['dir']; }
                }
            } catch (\Throwable $e) { $problems[] = $e->getMessage(); }
        }
        // foreign keys the restore added
        foreach (array_reverse((array) ($j['fks_added'] ?? [])) as [$t, $name]) {
            try { if (self::fkExists($t, $name)) { $pdo->exec('ALTER TABLE `' . $t . '` DROP FOREIGN KEY `' . $name . '`'); } } catch (\Throwable $e) { $problems[] = 'drop key ' . $name; }
        }
        // tables: everything now under a live name goes back to staging, then the old tables return
        $swap = $j['swap'] ?? null;
        if (is_array($swap)) {
            try {
                $now = array_map('strval', $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()")->fetchAll(\PDO::FETCH_COLUMN));
                $exists = array_fill_keys($now, true);
                $out = [];
                foreach (array_unique(array_merge($swap['old'], $swap['new'])) as $t) {
                    if (isset($exists[$t]) && isset($exists[DatabaseDump::OLD . $t])) { $out[] = "`$t` TO `" . DatabaseDump::STAGE . 'x' . $t . '`'; }
                    elseif (isset($exists[$t]) && !in_array($t, $swap['old'], true)) { $out[] = "`$t` TO `" . DatabaseDump::STAGE . 'x' . $t . '`'; }
                }
                foreach ($swap['old'] as $t) {
                    if (isset($exists[DatabaseDump::OLD . $t])) { $out[] = '`' . DatabaseDump::OLD . $t . "` TO `$t`"; }
                }
                if ($out !== []) { $pdo->exec('RENAME TABLE ' . implode(', ', $out)); }
                DatabaseDump::dropPrefixed(DatabaseDump::STAGE . 'x', $pdo);
            } catch (\Throwable $e) { $problems[] = 'tables: ' . $e->getMessage(); }
        }
        // the live foreign keys that were dropped
        // every foreign key the live tables had before (the full list recorded before anything was dropped)
        foreach ((array) ($j['live_fks'] ?? []) as $t => $fks) {
            foreach ($fks as $fk) {
                try {
                    if (!self::fkExists($t, $fk['name'])) { $pdo->exec('ALTER TABLE `' . $t . '` ADD ' . $fk['sql']); }
                } catch (\Throwable $e) { $problems[] = 'restore key ' . $fk['name'] . ': ' . $e->getMessage(); }
            }
        }
        try { $pdo->exec('SET FOREIGN_KEY_CHECKS = 1'); } catch (\Throwable) {}
        // check: every table back with its row count from before the swap, every foreign key back
        self::$rollbackCheck = '';
        if (isset($j['pre_counts']) && is_array($j['pre_counts'])) {
            $diff = [];
            try {
                $exists = array_flip(Catalog::tables());
                foreach ($j['pre_counts'] as $t => $n) {
                    if (!isset($exists[$t])) { $problems[] = 'table ' . $t . ' is missing after the rollback'; continue; }
                    $now = (int) Database::scalar('SELECT COUNT(*) FROM `' . $t . '`');
                    if ($now !== (int) $n) { $diff[] = "$t: $now rows, $n before"; }
                }
                foreach ((array) ($j['live_fks'] ?? []) as $t => $fks) {
                    foreach ($fks as $fk) { if (!self::fkExists((string) $t, (string) $fk['name'])) { $problems[] = 'foreign key ' . $fk['name'] . ' is missing after the rollback'; } }
                }
            } catch (\Throwable $e) { $problems[] = 'rollback check: ' . $e->getMessage(); }
            self::$rollbackCheck = $problems === [] ? ('Verified: ' . count($j['pre_counts']) . ' tables with their row counts from before the restore, every foreign key and application file back'
                . ($diff !== [] ? '; rows written by other requests meanwhile: ' . implode(', ', array_slice($diff, 0, 5)) : '')) : 'Rollback check found problems';
        }
        if ($problems === []) {
            self::cleanup(false);
            Lock::setMaintenance(false);
            Settings::flush();
            self::clearCaches();
        }
        try { self::step('rolled_back', 0, $problems === [] ? 'Rolled back: the site is as it was before the restore' : 'Rollback incomplete: ' . implode('; ', $problems)); } catch (\Throwable) {}
        return implode('; ', $problems);
    }

    /** Roll back a restore whose process died (journal left behind, nobody holds the lock). */
    public static function recover(): array
    {
        if (Lock::active()) {
            return ['ok' => true, 'message' => 'A backup or restore is running; nothing to recover.'];
        }
        $s = Lock::state();
        if ($s !== null && ($s['kind'] ?? '') === 'update') {
            return \App\Update\Updater::recover();           // an interrupted CMS update has its own journal
        }
        if ($s !== null && ($s['kind'] ?? '') === 'restore') {
            $rid = (int) ($s['id'] ?? 0);
        } else {
            // a journal without a lock state (should not happen, but a journal always means changes to undo)
            $orphans = glob(Paths::root() . '/journal/restore-*.json') ?: [];
            if ($orphans === []) {
                Database::execute("UPDATE backup_restores SET status = 'failed', stage = 'failed', error = 'The restore was interrupted before it changed anything.', finished_at = NOW()
                                   WHERE status IN ('queued','running') AND heartbeat_at < NOW() - INTERVAL 10 MINUTE");
                return ['ok' => true, 'message' => 'Nothing to recover.'];
            }
            sort($orphans);
            $rid = (int) preg_replace('/\D/', '', basename($orphans[0]));
        }
        $file = Paths::root() . '/journal/restore-' . $rid . '.json';
        if ((int) ($s['attempts'] ?? 0) >= 3) {
            return ['ok' => false, 'message' => 'Automatic rollback failed 3 times. The site stays in maintenance mode: restore the recovery snapshot with tools/backup.php, then remove storage/backups/lock.json.'];
        }
        Lock::acquire('restore-recover', $rid, true);
        self::$rid = $rid;
        self::$journalFile = $file;
        self::$journal = is_file($file) ? (array) json_decode((string) file_get_contents($file), true) : [];
        if ((self::$journal['state'] ?? '') === 'completed') {
            self::cleanup(true);                                  // finished, only the cleanup was cut short
            Lock::setMaintenance(false);
            Database::execute("UPDATE backup_restores SET status = 'completed', stage = 'done', progress = 100, finished_at = COALESCE(finished_at, NOW()) WHERE id = :id AND status <> 'completed'", [':id' => $rid]);
            Lock::release();
            @unlink($file);
            return ['ok' => true, 'message' => 'The restore had finished; its cleanup was completed.'];
        }
        $rb = self::rollback();
        Database::execute("UPDATE backup_restores SET status = :s, stage = :st, error = :e, finished_at = NOW() WHERE id = :id",
            [':s' => $rb === '' ? 'rolled_back' : 'failed', ':st' => $rb === '' ? 'rolled_back' : 'failed', ':e' => 'The restore was interrupted.' . ($rb === '' ? ' It was rolled back; the site is as it was before.' : ' ROLLBACK INCOMPLETE: ' . $rb), ':id' => $rid]);
        SeoLog::add($rb === '' ? 'warning' : 'error', 'backup', 'Interrupted restore #' . $rid . ($rb === '' ? ' rolled back' : ' could not be rolled back completely: ' . $rb));
        if ($rb === '') {
            Lock::release();
            @unlink($file);
        }
        return ['ok' => $rb === '', 'message' => $rb === '' ? 'The interrupted restore was rolled back.' : 'Rollback incomplete: ' . $rb . '. Restore the recovery snapshot manually.'];
    }

    /**
     * What a restore of the application files changes: files to write (new or different) and files to remove (not in
     * the backup). Each entry records the file's hash before, so the rollback can put back and check exactly that.
     * @return list<array{rel:string,action:string,existed:bool,sha_before:?string,sha_after:?string,saved:?string,staged:?string}>
     */
    private static function applicationPlan(array $sums, string $work): array
    {
        $live = [];
        foreach (Catalog::applicationFiles()['files'] as $f) { $live[substr($f['entry'], strlen(Catalog::APP_PREFIX))] = $f['sha256']; }
        $plan = [];
        foreach ($sums as $entry => $sha) {
            if (!str_starts_with($entry, Catalog::APP_PREFIX)) { continue; }
            $rel = substr($entry, strlen(Catalog::APP_PREFIX));
            if (isset($live[$rel]) && hash_equals($live[$rel], (string) $sha)) { continue; }      // identical: untouched
            $plan[] = ['rel' => $rel, 'action' => 'write', 'existed' => isset($live[$rel]), 'sha_before' => $live[$rel] ?? null, 'sha_after' => (string) $sha,
                       'saved' => isset($live[$rel]) ? $work . '/app-old/' . $rel : null, 'staged' => $work . '/app/' . $rel];
        }
        foreach ($live as $rel => $sha) {
            if (!isset($sums[Catalog::APP_PREFIX . $rel])) {
                $plan[] = ['rel' => $rel, 'action' => 'remove', 'existed' => true, 'sha_before' => $sha, 'sha_after' => null, 'saved' => $work . '/app-old/' . $rel, 'staged' => null];
            }
        }
        return $plan;
    }

    /**
     * Write the application files: first a complete saved copy of every file that will change (each copy written
     * to a temporary name and renamed, so a saved copy is never partial), then each file is replaced atomically
     * (temporary file + rename in its own folder). The journal lists the plan before anything is written.
     */
    private static function applyApplication(array $plan): void
    {
        $writes = count(array_filter($plan, static fn ($p) => $p['action'] === 'write'));
        self::step('restore', 78, 'Replacing application files: ' . $writes . ' written, ' . (count($plan) - $writes) . ' removed');
        self::preloadClasses();                                   // the restore and rollback code stay the version that started
        self::journal('app_plan', $plan);
        self::journal('app_state', 'saving');
        foreach ($plan as $p) {
            if (!$p['existed']) { continue; }
            $src = APP_ROOT . '/' . $p['rel'];
            if (!is_dir(dirname($p['saved'])) && !@mkdir(dirname($p['saved']), 0700, true) && !is_dir(dirname($p['saved']))) {
                throw new BackupException('A folder for the saved application files could not be created.');
            }
            $tmp = $p['saved'] . '.part';
            if (!Fs::copyVerified($src, $tmp, (string) $p['sha_before']) || !Fs::move($tmp, $p['saved'])) {
                @unlink($tmp);
                throw new BackupException('The current file ' . $p['rel'] . ' could not be saved for the rollback; nothing was changed.');
            }
        }
        self::journal('app_state', 'applying');
        self::fail('application-saved');
        foreach ($plan as $p) {
            $dst = APP_ROOT . '/' . $p['rel'];
            if ($p['action'] === 'remove') {
                if (is_file($dst) && !@unlink($dst)) { throw new BackupException('The application file ' . $p['rel'] . ' could not be removed.'); }
            } else {
                if (!is_dir(dirname($dst)) && !@mkdir(dirname($dst), 0755, true) && !is_dir(dirname($dst))) {
                    throw new BackupException('The folder for ' . $p['rel'] . ' could not be created.');
                }
                $mode = (fileperms((string) $p['staged']) & 0111) !== 0 ? 0755 : 0644;
                if (!Fs::copyAtomic((string) $p['staged'], $dst, (string) $p['sha_after'], $mode)) {
                    $cause = Fs::lastError()['message'] ?? '';
                    throw new BackupException('The application file ' . $p['rel'] . ' could not be written' . ($cause !== '' ? ' (' . $cause . ')' : '') . '.');
                }
            }
            if (\App\Http::callable('opcache_invalidate')) { @opcache_invalidate($dst, true); }
        }
        self::journal('app_state', 'done');
        self::fail('application');
    }

    /** Undo applyApplication() from the journal and check every file is as it was. @return list<string> problems */
    private static function rollbackApplication(array $j): array
    {
        $state = (string) ($j['app_state'] ?? '');
        if (!in_array($state, ['saving', 'applying', 'done'], true)) { return []; }
        $problems = [];
        foreach (array_reverse((array) ($j['app_plan'] ?? [])) as $p) {
            $dst = APP_ROOT . '/' . $p['rel'];
            try {
                if ($p['existed']) {
                    $now = is_file($dst) ? (string) hash_file('sha256', $dst) : '';
                    if ($now === $p['sha_before']) { continue; }                     // never changed (or already back)
                    if (!is_file((string) $p['saved'])) { $problems[] = 'no saved copy of ' . $p['rel']; continue; }
                    if (!Fs::copyAtomic((string) $p['saved'], $dst, (string) $p['sha_before'])) { $problems[] = 'could not put back ' . $p['rel']; continue; }
                } elseif (is_file($dst)) {
                    @unlink($dst);                                                    // a file the restore added
                }
                if (\App\Http::callable('opcache_invalidate')) { @opcache_invalidate($dst, true); }
            } catch (\Throwable $e) { $problems[] = $p['rel'] . ': ' . $e->getMessage(); }
        }
        foreach ((array) ($j['app_plan'] ?? []) as $p) {                             // verify
            $dst = APP_ROOT . '/' . $p['rel'];
            if ($p['existed'] ? !(is_file($dst) && hash_equals((string) $p['sha_before'], (string) hash_file('sha256', $dst))) : is_file($dst)) {
                $problems[] = 'application file not as before: ' . $p['rel'];
                if (count($problems) > 20) { break; }
            }
        }
        return $problems;
    }

    /** Load the classes the rest of the restore and a rollback need, before their files may be replaced. */
    private static function preloadClasses(): void
    {
        foreach (glob(APP_ROOT . '/src/Backup/*.php') ?: [] as $f) { class_exists('App\\Backup\\' . basename($f, '.php')); }
        foreach (glob(APP_ROOT . '/src/Infrastructure/*.php') ?: [] as $f) { class_exists('App\\Infrastructure\\' . basename($f, '.php')); }
        foreach (['App\\Http', 'App\\SeoLog', 'App\\Settings', 'App\\Database', 'App\\Cms', 'App\\ErrorPages', 'App\\SitemapStore', 'App\\Collab\\Notify', 'App\\Collab\\Config'] as $c) {
            class_exists($c);
        }
    }

    /**
     * Relationships and accounts after the restore, compared with the facts the backup recorded inside its database
     * snapshot. A relationship that is broken now but was not in the backup fails the verification.
     * @return array<string,array{0:string,1:string}>
     */
    private static function relationshipCheck(array $m): array
    {
        $now = Catalog::facts();
        $was = (array) ($m['facts'] ?? []);
        $out = [];
        if ($was === []) {
            $broken = array_sum(array_map('intval', array_filter($now['orphans'], 'is_int')));
            $out['relationships'] = [$broken === 0 ? 'ok' : 'warn', $broken === 0 ? 'Every article-category, article-tag, author and main-category link points to an existing record' : $broken . ' links point to missing records (the backup did not record its own count)'];
        } else {
            $bad = [];
            foreach ($now['orphans'] as $k => $n) {
                if ($n !== null && $n > (int) ($was['orphans'][$k] ?? 0)) { $bad[] = $k . ': ' . $n; }
            }
            if ($bad !== []) { throw new BackupException('Verification: relationships point to missing records after the restore (' . implode(', ', $bad) . ').'); }
            $left = array_sum(array_map('intval', array_filter($now['orphans'], 'is_int')));
            $out['relationships'] = [$left === 0 ? 'ok' : 'warn', count(Catalog::ORPHAN_CHECKS) . ' kinds of links checked (article-category, article-tag, author, main category): ' . ($left === 0 ? 'every link points to an existing record' : $left . ' broken links, the same as in the backup')];
            if (isset($was['users_by_role']) && $now['users_by_role'] !== $was['users_by_role']) {
                throw new BackupException('Verification: the accounts per role differ from the backup.');
            }
        }
        $roles = implode(', ', array_map(static fn ($r, $n) => $n . ' ' . $r, array_keys($now['users_by_role']), $now['users_by_role']));
        $hashed = isset($m['database']['table_sha256']['users']);
        $out['authentication'] = [$now['active_admins'] > 0 ? 'ok' : 'failed', array_sum($now['users_by_role']) . ' accounts (' . $roles . '); ' . ($hashed ? 'usernames, password hashes, roles and status identical to the backup (SHA-256)' : 'row count as in the backup') . '; ' . $now['active_admins'] . ' active administrators'];
        return $out;
    }

    /** What was restored, per component, from the actual result (never "restored" for something skipped). */
    private static function componentReport(array $m, array $parts, bool $withDb, int $files, array $appPlan, string $appNote, array $kept, bool $brandWritten): array
    {
        $c = [];
        $rows = static function (string $t): ?int { try { return (int) Database::scalar('SELECT COUNT(*) FROM `' . $t . '`'); } catch (\Throwable) { return null; } };
        $not = static fn (string $part): string => in_array($part, Catalog::manifestParts($m), true) ? 'not chosen for this restore' : 'not in this backup';
        $c['identity'] = $withDb ? ['restored', site_name() . ((string) Settings::get('site_tagline', '') !== '' ? ' · ' . Settings::get('site_tagline', '') : '')] : ['skipped', 'database ' . $not('database')];
        if (in_array('uploads', $parts, true) && $withDb) {
            $have = [];
            foreach (['brand_logo' => 'logo', 'brand_favicon' => 'favicon', 'brand_logo_light' => 'light logo', 'og_default_image' => 'social image'] as $k => $l) {
                $v = ltrim((string) preg_replace('#^https?://[^/]+#i', '', (string) Settings::get($k, '')), '/');
                if ($v !== '') { $have[] = $l . (is_file(APP_ROOT . '/' . $v) ? '' : ' (FILE MISSING)'); }
            }
            if ((string) Settings::get('site_icon_dir', '') !== '') { $have[] = 'site icons'; }
            $c['branding'] = [$have === [] ? 'restored' : (str_contains(implode(',', $have), 'MISSING') ? 'warn' : 'restored'), $have === [] ? 'no logo or favicon set in this backup' : implode(', ', $have)];
        } else {
            $c['branding'] = ['skipped', 'needs the database and the uploaded media'];
        }
        if ($withDb) {
            $tables = (array) $m['database']['tables'];
            $c['database'] = ['restored', count($tables) . ' tables, ' . number_format(array_sum($tables)) . ' rows'];
            foreach (Catalog::CONTENT_TABLES as $t => $label) {
                if (!isset($tables[$t]) || $t === 'settings') { continue; }
                $now = $rows($t);
                $c[$t] = [$now === (int) $tables[$t] ? 'restored' : 'failed', number_format((int) $now) . ($now === (int) $tables[$t] ? '' : ' (the backup has ' . (int) $tables[$t] . ')')];
            }
            $st = Catalog::facts()['articles_by_status'];
            if ($st !== [] && isset($c['articles'])) { $c['articles'][1] .= ' (' . implode(', ', array_map(static fn ($k, $v) => $v . ' ' . $k, array_keys($st), $st)) . ')'; }
            $roles = Catalog::facts()['users_by_role'];
            $c['roles'] = ['restored', implode(', ', array_map(static fn ($r, $n) => $n . ' ' . $r, array_keys($roles), $roles))];
            $seo = (int) Database::scalar("SELECT COUNT(*) FROM settings WHERE setting_key LIKE 'seo\\_%' OR setting_key LIKE 'schema\\_%' OR setting_key = 'default_meta_desc'");
            $c['seo'] = ['restored', $seo . ' SEO settings, ' . (int) $rows('redirects') . ' redirects'];
            $c['settings'] = ['restored', number_format((int) $rows('settings')) . ' settings' . ($kept !== [] ? '; kept from this server: ' . implode(', ', array_keys($kept)) : '')];
        } else {
            $c['database'] = ['skipped', 'database ' . $not('database') . ': articles, users and settings were not changed'];
        }
        foreach (['uploads' => ['media_files', 'files/uploads/'], 'media-trash' => ['media_trash', 'files/media-trash/']] as $part => [$key, $prefix]) {
            $c[$key] = in_array($part, $parts, true) ? ['restored', number_format((int) ($m['components'][$prefix]['files'] ?? 0)) . ' files, every SHA-256 checked'] : ['skipped', Catalog::PARTS[$part][0] . ' ' . $not($part)];
        }
        $c['configuration'] = in_array('configuration', $parts, true) ? ['restored', $brandWritten ? 'config/brand.php written from the backup' : 'config/brand.php already had these values'] : ['skipped', Catalog::PARTS['configuration'][0] . ' ' . $not('configuration')];
        if (in_array('application', $parts, true)) {
            $w = count(array_filter($appPlan, static fn ($p) => $p['action'] === 'write'));
            $total = (int) ($m['application']['count'] ?? 0);
            $c['application'] = ['restored', number_format($total) . ' application files: ' . ($appPlan === [] ? 'all identical, nothing written' : $w . ' written, ' . (count($appPlan) - $w) . ' removed, ' . number_format($total - $w) . ' unchanged')];
        } else {
            $c['application'] = ['skipped', 'Application files ' . $appNote];
        }
        $order = array_flip(array_keys(self::COMPONENT_LABELS));
        uksort($c, static fn ($a, $b) => ($order[$a] ?? 99) <=> ($order[$b] ?? 99));
        return $c;
    }

    /** Verification results in display order. */
    private static function verificationReport(array $checks, bool $withDb, int $files, bool $withApp): array
    {
        $out = [];
        $out['database_integrity'] = $withDb ? ['ok', 'Row counts of every table match the backup'] : ['skipped', 'No database restored'];
        foreach (['database_content', 'relationships', 'authentication'] as $k) {
            if (isset($checks[$k])) { $out[$k] = $checks[$k]; }
        }
        $out['file_integrity'] = ['ok', number_format($files) . ' restored media files identical to the backup (SHA-256), none extra'];
        if (isset($checks['application_files'])) { $out['application_files'] = $checks['application_files']; }
        foreach (['media_links', 'application'] as $k) {
            if (isset($checks[$k])) { $out[$k] = $checks[$k]; }
        }
        return $out;
    }

    public const CHECK_LABELS = ['database_integrity' => 'Database integrity', 'database_content' => 'Database content', 'relationships' => 'Relationships',
        'authentication' => 'User authentication data', 'file_integrity' => 'File integrity', 'application_files' => 'Application files',
        'media_links' => 'Media links', 'application' => 'Application functionality'];

    public const COMPONENT_LABELS = ['identity' => 'Website identity', 'branding' => 'Logo and favicon', 'database' => 'Database', 'articles' => 'Articles', 'pages' => 'Pages',
        'categories' => 'Categories', 'tags' => 'Tags', 'article_category' => 'Article-category links', 'article_tag' => 'Article-tag links', 'users' => 'Users',
        'roles' => 'Roles and permissions', 'comments' => 'Comments', 'media' => 'Media library', 'nav_menus' => 'Menus', 'nav_items' => 'Menu items', 'nav_locations' => 'Menu locations', 'redirects' => 'Redirects',
        'web_stories' => 'Web stories', 'live_blogs' => 'Live blogs', 'article_revisions' => 'Revisions', 'advertisements' => 'Advertisements',
        'seo' => 'SEO settings', 'settings' => 'Website configuration', 'media_files' => 'Media files', 'media_trash' => 'Media Trash',
        'configuration' => 'Website defaults', 'application' => 'Application files'];

    /** The report as text lines (command line, logs). */
    public static function reportText(array $rep): string
    {
        $mark = static fn (string $s): string => match ($s) { 'restored', 'ok' => '✓', 'skipped', 'not_run' => '–', 'warn' => '!', default => '✗' };
        $t = ($rep['result'] ?? '') === 'completed' ? "RESTORATION COMPLETED SUCCESSFULLY\n\n" : "RESTORATION FAILED\n\n";
        $t .= 'Website: ' . ($rep['website'] ?? '') . "\nBackup ID: " . ($rep['backup_uid'] ?? '') . "\nRestoration date: " . ($rep['restored_at'] ?? '') . "\n\nRESTORED:\n";
        foreach ((array) ($rep['components'] ?? []) as $k => [$st, $d]) { $t .= $mark($st) . ' ' . (self::COMPONENT_LABELS[$k] ?? $k) . ': ' . $d . "\n"; }
        $t .= "\nVERIFICATION:\n";
        foreach ((array) ($rep['checks'] ?? []) as $k => [$st, $d]) { $t .= $mark($st) . ' ' . (self::CHECK_LABELS[$k] ?? $k) . ': ' . $d . "\n"; }
        return $t . "\nStatus: " . (($rep['result'] ?? '') === 'completed' ? 'SUCCESS' : 'FAILED') . "\n";
    }

    /** Folders and files a restore writes. prefix => path, label, file (single file) */
    private static function targets(): array
    {
        $out = [];
        foreach (Catalog::components() as $prefix => $def) {
            $out[$prefix] = ['path' => $def[0], 'label' => substr($def[0], strlen(APP_ROOT) + 1)];
        }
        return $out;
    }

    /**
     * PHP source for config/brand.php from the backup's JSON. Only string keys and scalar values are accepted; values
     * are written with var_export, so nothing from the backup is ever executed.
     */
    public static function brandPhp(string $json): string
    {
        $b = json_decode($json, true);
        if (!is_array($b) || count($b) > 500) {
            throw new BackupException('configuration/brand.json is not valid.');
        }
        $lines = '';
        foreach ($b as $k => $v) {
            if (!is_string($k) || !preg_match('/^[a-z][a-z0-9_]{0,63}$/', $k) || !(is_scalar($v) || $v === null) || (is_string($v) && strlen($v) > 10000)) {
                throw new BackupException('configuration/brand.json contains an invalid value.');
            }
            $lines .= '    ' . var_export($k, true) . ' => ' . var_export($v, true) . ",\n";
        }
        return "<?php\n\ndeclare(strict_types=1);\n\n/**\n * Default identity of the website (see Admin → Settings). Written by Backup & Restore from a backup.\n */\nreturn [\n" . $lines . "];\n";
    }

    /** A staging folder on the same disk as $target (rename() is atomic only within one file system), never public. */
    private static function stagingDir(string $target, string $work, string $prefix): string
    {
        $parent = dirname($target);
        $name = 'stage-' . trim(str_replace('/', '-', $prefix), '-');
        $same = @stat($parent) && @stat($work) && stat($parent)['dev'] === stat($work)['dev'];
        // a dot folder next to the target: blocked by .htaccess (dot paths) and router.php; random name
        $dir = $same ? $work . '/' . $name : $parent . '/.restore-' . self::$rid . '-' . bin2hex(random_bytes(6)) . '-' . $name;
        if (!@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new BackupException('A staging folder could not be created.');
        }
        return $dir;
    }

    private static function fkExists(string $table, string $name): bool
    {
        return (int) Database::scalar("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = :t AND CONSTRAINT_NAME = :n AND CONSTRAINT_TYPE = 'FOREIGN KEY'", [':t' => $table, ':n' => $name]) > 0;
    }

    /** Remove staging tables/folders; $success also removes the old tables and folders kept for rollback. */
    private static function cleanup(bool $success): void
    {
        $j = self::$journal;
        try { DatabaseDump::dropPrefixed(DatabaseDump::STAGE); } catch (\Throwable) {}
        if ($success) {
            try { DatabaseDump::dropPrefixed(DatabaseDump::OLD); } catch (\Throwable) {}
        }
        foreach ((array) ($j['files_swapped'] ?? []) as $f) {
            foreach (['old', 'saved'] as $k) {
                if ($success && !empty($f[$k])) { is_dir($f[$k]) ? Paths::rmTree($f[$k]) : @unlink($f[$k]); }
            }
            foreach (['.discard', '.discard2'] as $suffix) {
                if (!empty($f['staged']) && is_dir($f['staged'] . $suffix)) { Paths::rmTree($f['staged'] . $suffix); }
            }
        }
        foreach ((array) ($j['staging_dirs'] ?? []) as $d) {
            if (is_dir($d)) { Paths::rmTree($d); }
        }
        if (!empty($j['work']) && is_dir($j['work'])) { Paths::rmTree($j['work']); }
    }

    private static function clearCaches(): void
    {
        foreach (glob(APP_ROOT . '/storage/cache/*.cache') ?: [] as $f) { @unlink($f); }
        try { \App\SitemapStore::dirtyAll(); } catch (\Throwable) {}
        try { \App\ErrorPages::writeStatic(); } catch (\Throwable) {}
    }

    /**
     * Checks run inside PHP (no HTTP): the database answers for the tables every page reads, the site's entry files are
     * readable, a restored config/brand.php loads as an array. Throws on a failure, so the restore is rolled back.
     */
    private static function integrityCheck(bool $brandRestored): void
    {
        foreach (['settings', 'users', 'articles', 'categories'] as $t) {
            try {
                Database::scalar('SELECT COUNT(*) FROM `' . $t . '`');
            } catch (\Throwable $e) {
                throw new BackupException('Verification: the database does not answer for the table ' . $t . ' (' . mb_substr($e->getMessage(), 0, 160) . ').');
            }
        }
        foreach (['index.php', 'includes/bootstrap.php'] as $f) {
            if (!is_file(APP_ROOT . '/' . $f) || !is_readable(APP_ROOT . '/' . $f)) {
                throw new BackupException('Verification: ' . $f . ' is missing or cannot be read.');
            }
        }
        if ($brandRestored) {
            $file = APP_ROOT . '/config/brand.php';
            $loaded = is_readable($file) ? (static fn (string $f): mixed => include $f)($file) : null;   // written with var_export by brandPhp()
            if (!is_array($loaded)) {
                throw new BackupException('Verification: the restored config/brand.php does not load.');
            }
        }
    }

    /**
     * A request to the home page through Http (cURL, else PHP streams), with the restore token that passes maintenance
     * mode. Redirects on this site's own host are followed (at most 3); the token is never sent to another host.
     * result: 'ok'; 'fail' (server error or a PHP error page: the restore is rolled back); 'warn' (it answered, but
     * not with a page); 'skip' (no HTTP client, timeout, the server cannot reach itself).
     *
     * @return array{result:string,detail:string,transport:string}
     */
    private static function homeCheck(): array
    {
        return self::pageCheck(base_url());
    }

    /** The same check for any page of this site; a 2xx page must contain $needle (e.g. the sign-in form). */
    public static function pageCheck(string $url, string $needle = ''): array
    {
        $transport = \App\Http::transport($url);
        if ($transport === '') {
            return ['result' => 'skip', 'detail' => \App\Http::unavailableReason($url), 'transport' => ''];
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        for ($hop = 0; $hop <= 3; $hop++) {
            $r = \App\Http::get($url, 'GET', 15, ['headers' => ['X-Ridhu-Restore-Check: ' . Lock::token()], 'verify_tls' => false]);   // this server itself
            if ($r === null) {
                return ['result' => 'skip', 'detail' => 'no answer: ' . \App\Http::lastError(), 'transport' => $transport];
            }
            $code = $r['code'];
            if ($code >= 300 && $code < 400 && !empty($r['headers']['location'])) {
                $next = \App\Http::resolve($url, $r['headers']['location']);
                if (strtolower((string) parse_url($next, PHP_URL_HOST)) !== $host) {   // http → https on this host is followed
                    return ['result' => 'ok', 'detail' => 'answers ' . $code . ', a redirect to ' . (string) parse_url($next, PHP_URL_HOST) . ' (not followed)', 'transport' => $transport];
                }
                $url = $next;
                continue;
            }
            if ($code >= 500) {
                return ['result' => 'fail', 'detail' => 'answers with a server error (HTTP ' . $code . ')', 'transport' => $transport];
            }
            if ($code >= 200 && $code < 300) {
                $body = $r['body'];
                $phpError = preg_match('#<b>(?:Fatal|Parse) error</b>:#i', $body)           // display_errors, HTML
                    || (stripos($body, '<html') === false && preg_match('#^(?:PHP )?(?:Fatal|Parse) error: #mi', $body));   // plain text, no page at all
                if ($phpError) {
                    return ['result' => 'fail', 'detail' => 'shows a PHP error (HTTP ' . $code . ')', 'transport' => $transport];
                }
                if (trim($body) === '') {
                    return ['result' => 'warn', 'detail' => 'answers HTTP ' . $code . ' with an empty page', 'transport' => $transport];
                }
                if ($needle !== '' && stripos($body, $needle) === false) {
                    return ['result' => 'warn', 'detail' => 'answers HTTP ' . $code . ' but not with the expected page', 'transport' => $transport];
                }
                return ['result' => 'ok', 'detail' => 'answers HTTP ' . $code, 'transport' => $transport];
            }
            return ['result' => 'warn', 'detail' => 'answers HTTP ' . $code, 'transport' => $transport];
        }
        return ['result' => 'warn', 'detail' => 'redirects more than 3 times', 'transport' => $transport];
    }
}
