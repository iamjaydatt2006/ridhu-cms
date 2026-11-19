<?php

declare(strict_types=1);

namespace App\Backup;

use App\Cms;
use App\Database;
use App\SeoLog;
use App\Settings;

/**
 * Backups: history (table `backups`), creation, deletion, retention and recovery of interrupted jobs.
 *
 * Creating a backup (run()):
 *   1. lock (one job at a time) and check free space
 *   2. database: consistent snapshot export (DatabaseDump)
 *   3. files: list every file with its SHA-256 (Catalog)
 *   4. checksums, configuration summary, manifest
 *   5. ZIP written into a private work folder (Archive), AES-256 when a password is given
 *   6. the archive is re-read and validated exactly like an import (Validator::inspect, every checksum)
 *   7. only then it is moved into archives/ and marked completed + verified
 * A failure at any step marks the backup failed and deletes everything it wrote; a crash is found by recoverStale().
 */
final class Manager
{
    public const TYPES = ['manual' => 'Manual', 'scheduled' => 'Scheduled', 'pre-restore' => 'Before a restore', 'pre-update' => 'Before an update', 'imported' => 'Imported'];
    public const STAGES = ['queued' => 'Waiting to start', 'prepare' => 'Preparing database backup', 'database' => 'Exporting database',
        'files' => 'Collecting media files', 'checksums' => 'Generating checksums', 'archive' => 'Creating ZIP archive',
        'verify' => 'Verifying archive', 'done' => 'Backup completed', 'failed' => 'Failed'];

    public static function find(int $id): ?array
    {
        return Database::selectOne('SELECT * FROM backups WHERE id = :id', [':id' => $id]);
    }

    /** New backup record (queued). The password is not stored: it is given again to run(). */
    public static function create(string $type, string $name, ?int $by, bool $encrypted = false): int
    {
        if (!isset(self::TYPES[$type])) {
            throw new BackupException('Unknown backup type.');
        }
        $name = trim($name) !== '' ? mb_substr(trim($name), 0, 120) : self::TYPES[$type] . ' backup ' . date('Y-m-d H:i');
        Database::execute("INSERT INTO backups (uid, name, type, status, stage, progress, encrypted, created_by, created_at, heartbeat_at)
                           VALUES (:u, :n, :t, 'queued', 'queued', 0, :e, :by, NOW(), NOW())",
            [':u' => bin2hex(random_bytes(8)), ':n' => $name, ':t' => $type, ':e' => $encrypted ? 1 : 0, ':by' => $by]);
        return Database::lastInsertId();
    }

    public static function progress(int $id, string $stage, int $pct, string $msg = ''): void
    {
        Database::execute('UPDATE backups SET stage = :s, progress = :p, message = :m, heartbeat_at = NOW() WHERE id = :id',
            [':s' => $stage, ':p' => max(0, min(100, $pct)), ':m' => mb_substr($msg, 0, 255), ':id' => $id]);
        TestHook::pause('backup-' . $stage);
    }

    /**
     * Build the backup. $nested = true when called by a restore that already holds the lock (recovery snapshot).
     * @return array{ok:bool,error:string}
     */
    public static function run(int $id, ?string $password = null, bool $nested = false): array
    {
        $b = self::find($id);
        if ($b === null || $b['status'] !== 'queued') {
            return ['ok' => false, 'error' => 'This backup is not waiting to be created.'];
        }
        if ($password !== null && $password !== '' && mb_strlen($password) < Archive::MIN_PASSWORD) {
            return ['ok' => false, 'error' => 'The encryption password must have at least ' . Archive::MIN_PASSWORD . ' characters.'];
        }
        $password = $password === '' ? null : $password;
        @set_time_limit(0);
        @ignore_user_abort(true);
        $work = null;
        try {
            if (!$nested) { Lock::acquire('backup', $id); }
            Database::execute("UPDATE backups SET status = 'running', started_at = NOW(), encrypted = :e WHERE id = :id", [':e' => $password !== null ? 1 : 0, ':id' => $id]);
            self::progress($id, 'prepare', 2, 'Checking free space');
            $work = Paths::dir('work') . '/b' . $b['uid'];
            if (!@mkdir($work, 0700)) {
                throw new BackupException('The work folder could not be created.');
            }
            $dbSize = DatabaseDump::size();
            $filesSize = self::folderBytes();
            $free = Paths::free($work);
            $need = (int) (($dbSize * 1.5 + $filesSize) * 2.1);      // dump + archive, both in the work folder
            if ($free !== null && $free < $need) {
                throw new BackupException('Not enough free disk space: about ' . Validator::human($need) . ' is needed, ' . Validator::human($free) . ' is free.');
            }

            self::progress($id, 'database', 5, 'Exporting database');
            $dump = DatabaseDump::export($work . '/database.sql', static function (string $t, int $i, int $n) use ($id): void {
                if ($i % 3 === 0) { self::progress($id, 'database', 5 + (int) (30 * $i / max(1, $n)), 'Exporting table ' . $t); }
            });

            self::progress($id, 'files', 36, 'Collecting media files');
            $last = 0;
            $files = Catalog::files(static function (int $n, int $bytes) use ($id, &$last): void {
                if ($n - $last >= 200) { $last = $n; self::progress($id, 'files', 36, 'Collecting media files: ' . number_format($n) . ' files, ' . Validator::human($bytes)); }
            });

            self::progress($id, 'checksums', 52, 'Generating checksums');
            $settings = json_encode(self::configurationSummary(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $sums = ['database/database.sql' => $dump['sha256'], 'configuration/settings.json' => hash('sha256', (string) $settings)];
            $brand = self::brandDefaults();
            if ($brand !== null) {
                $sums['configuration/brand.json'] = hash('sha256', $brand);
            }
            $disk = ['database/database.sql' => $work . '/database.sql'];
            $kinds = [];
            $perComponent = [];
            foreach ($files['files'] as $f) {
                $sums[$f['entry']] = $f['sha256'];
                $disk[$f['entry']] = $f['path'];
                $k = Catalog::kind($f['entry']);
                $kinds[$k] = ($kinds[$k] ?? 0) + 1;
                $comp = preg_replace('#^(files/[^/]+/).*#', '$1', $f['entry']);
                $perComponent[$comp]['files'] = ($perComponent[$comp]['files'] ?? 0) + 1;
                $perComponent[$comp]['bytes'] = ($perComponent[$comp]['bytes'] ?? 0) + $f['size'];
            }
            ksort($sums);
            $list = '';
            foreach ($sums as $e => $h) { $list .= $h . '  ' . $e . "\n"; }
            $manifest = self::manifest($b, $dump, $files, $perComponent, $kinds, $list, $password !== null);
            $strings = ['manifest.json' => json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                        'configuration/settings.json' => (string) $settings, 'integrity/checksums.sha256' => $list];
            if ($brand !== null) {
                $strings['configuration/brand.json'] = $brand;
            }
            if ($password !== null) {
                $strings['integrity/password-check'] = Archive::PASSWORD_CHECK;
            }

            self::progress($id, 'archive', 58, 'Creating ZIP archive');
            $tmpZip = $work . '/' . Paths::randomName();
            Archive::write($tmpZip, $disk, $strings, $password, static function (float $r) use ($id): void {
                self::progress($id, 'archive', 58 + (int) (24 * $r), 'Creating ZIP archive');
            });

            self::progress($id, 'verify', 83, 'Verifying archive');
            $check = Validator::inspect($tmpZip, $password, true, static function (float $r) use ($id): void {
                self::progress($id, 'verify', 83 + (int) (15 * $r), 'Verifying archive');
            }, false);
            if (!$check['ok']) {
                throw new BackupException('The finished archive failed verification: ' . implode(' ', array_slice($check['errors'], 0, 3)));
            }
            $final = Paths::randomName();
            if (!@rename($tmpZip, Paths::dir('archives') . '/' . $final)) {
                throw new BackupException('The finished archive could not be moved into the backup folder.');
            }
            @chmod(Paths::dir('archives') . '/' . $final, 0600);
            Database::execute("UPDATE backups SET status = 'completed', stage = 'done', progress = 100, message = 'Backup completed', file = :f, bytes = :b,
                db_bytes = :db, files_bytes = :fb, files_count = :fc, tables_count = :tc, rows_count = :rc, manifest = :m,
                verify_status = 'ok', verified_at = NOW(), finished_at = NOW(), heartbeat_at = NOW(), error = NULL WHERE id = :id", [
                ':f' => $final, ':b' => (int) filesize(Paths::dir('archives') . '/' . $final), ':db' => $dump['bytes'], ':fb' => $files['bytes'],
                ':fc' => count($files['files']), ':tc' => count($dump['tables']), ':rc' => array_sum($dump['tables']), ':m' => $strings['manifest.json'], ':id' => $id]);
            SeoLog::add('success', 'backup', 'Backup #' . $id . ' created (' . Validator::human((int) filesize(Paths::dir('archives') . '/' . $final)) . ', ' . count($files['files']) . ' files, ' . count($dump['tables']) . ' tables' . ($password !== null ? ', encrypted' : '') . ')');
            return ['ok' => true, 'error' => ''];
        } catch (\Throwable $e) {
            $msg = $e instanceof BackupException ? $e->getMessage() : 'Unexpected error: ' . mb_substr($e->getMessage(), 0, 200);
            Database::execute("UPDATE backups SET status = 'failed', stage = 'failed', message = 'Failed', error = :e, finished_at = NOW() WHERE id = :id", [':e' => $msg, ':id' => $id]);
            SeoLog::add('error', 'backup', 'Backup #' . $id . ' failed: ' . $msg);
            return ['ok' => false, 'error' => $msg];
        } finally {
            if ($work !== null && is_dir($work)) { Paths::rmTree($work); }
            if (!$nested) { Lock::release(); }
        }
    }

    private static function manifest(array $b, array $dump, array $files, array $perComponent, array $kinds, string $list, bool $encrypted): array
    {
        $srv = DatabaseDump::server();
        $migrations = array_values(array_filter(array_map(static fn ($r) => (string) $r['setting_key'], Database::select("SELECT setting_key FROM settings WHERE setting_key REGEXP '_(v[0-9]+|20[0-9]{2}_[0-9]{2}(_[0-9]{2})?)$' ORDER BY setting_key"))));
        $components = ['database' => ['file' => 'database/database.sql', 'tables' => count($dump['tables']), 'rows' => array_sum($dump['tables']), 'bytes' => $dump['bytes']]];
        foreach (Catalog::components() as $prefix => $def) {
            $components[$prefix] = ['description' => $def[1], 'files' => (int) ($perComponent[$prefix]['files'] ?? 0), 'bytes' => (int) ($perComponent[$prefix]['bytes'] ?? 0)];
        }
        return [
            'format' => Archive::FORMAT, 'format_version' => Archive::FORMAT_VERSION,
            'backup_id' => $b['uid'], 'name' => $b['name'], 'type' => $b['type'],
            'product' => Cms::PRODUCT, 'cms' => ['name' => cms_name(), 'version' => Cms::VERSION],
            'created_at' => date('c'), 'timezone' => date_default_timezone_get(),
            'site' => ['name' => site_name(), 'url' => base_url(), 'install_profile' => Settings::profile()],
            'php' => ['version' => PHP_VERSION, 'required_extensions' => Validator::REQUIRED_EXT],
            'database' => ['engine' => $srv['engine'], 'version' => $srv['version'], 'charset' => 'utf8mb4', 'dump_format' => DatabaseDump::FORMAT,
                           'file' => 'database/database.sql', 'bytes' => $dump['bytes'], 'sha256' => $dump['sha256'], 'tables' => $dump['tables'], 'migrations' => $migrations],
            'components' => $components,
            'files' => ['count' => count($files['files']), 'bytes' => $files['bytes'], 'by_kind' => $kinds, 'skipped' => $files['skipped']],
            'encryption' => ['enabled' => $encrypted, 'method' => $encrypted ? 'AES-256 (ZIP AE-2), entry contents; entry names stay readable' : 'none', 'check' => 'integrity/password-check'],
            'integrity' => ['algorithm' => 'sha256', 'checksums' => 'integrity/checksums.sha256', 'checksums_sha256' => hash('sha256', $list), 'entries' => substr_count($list, "\n")],
            'compatibility' => ['restorable_into' => 'Ridhu CMS ' . (int) Cms::VERSION . '.x, version ' . Cms::VERSION . ' or newer (older backups are upgraded by the normal migrations)'],
            'contains' => ['user accounts with password hashes', 'API keys and tokens saved in Settings'],
            'excludes' => ['config/config.php (database credentials: environment-specific)', 'code, caches, sessions, logs, generated error pages', 'the backup history itself'],
        ];
    }

    /** Environment and identity summary (no credentials): what the restored site expects from its config/config.php. */
    public static function configurationSummary(): array
    {
        return [
            'app' => ['base_url' => base_url(), 'timezone' => date_default_timezone_get(), 'locale' => (string) config('app.locale', 'en'), 'cms_name' => cms_name()],
            'identity' => ['site_name' => site_name(), 'domain' => site_domain(), 'logo' => site_logo(), 'language' => (string) setting('site_lang', 'en')],
            'note' => 'Settings, SEO, menus, appearance and all other configuration are stored in the database dump. Database credentials are never included.',
        ];
    }

    /**
     * config/brand.php (website defaults) as JSON. A backup never carries PHP that the CMS would execute: on restore
     * the values are checked (scalars only) and brand.php is written by the CMS itself (Restore::brandPhp()).
     */
    public static function brandDefaults(): ?string
    {
        $f = APP_ROOT . '/config/brand.php';
        if (!is_file($f)) {
            return null;
        }
        $b = require $f;
        if (!is_array($b)) {
            return null;
        }
        $clean = array_filter($b, static fn ($v, $k) => is_string($k) && (is_scalar($v) || $v === null), ARRAY_FILTER_USE_BOTH);
        return json_encode($clean, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: null;
    }

    /** Bytes of the backed-up folders (no hashing). */
    public static function folderBytes(): int
    {
        $n = 0;
        foreach (Catalog::components() as $def) {
            [$base] = $def;
            if (isset($def[2])) {
                foreach ($def[2] as $f) { $n += (int) @filesize($base . '/' . $f); }
                continue;
            }
            if (!is_dir($base)) { continue; }
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)) as $f) {
                if ($f->isFile() && !$f->isLink()) { $n += $f->getSize(); }
            }
        }
        return $n;
    }

    /**
     * Register an uploaded archive that Validator::inspect() accepted. The file is moved (never copied into a public
     * place) into archives/ under a random name. Encrypted archives inspected without their password are stored as
     * "unverified": their checksums are checked when the password is given (verify or restore).
     */
    public static function import(string $tmpFile, array $inspect, string $name, ?int $by): int
    {
        if (!$inspect['ok'] || !is_array($inspect['manifest'])) {
            throw new BackupException('Only an archive that passed every check can be imported.');
        }
        $m = $inspect['manifest'];
        $final = Paths::randomName();
        $dest = Paths::dir('archives') . '/' . $final;
        if (!@rename($tmpFile, $dest)) {
            throw new BackupException('The uploaded archive could not be moved into the backup folder.');
        }
        @chmod($dest, 0600);
        $verified = $inspect['encrypted'] && $inspect['password_ok'] !== true ? 'unverified' : 'ok';
        $name = trim($name) !== '' ? $name : 'Imported: ' . (string) ($m['name'] ?? 'backup') . ' (' . substr((string) ($m['created_at'] ?? ''), 0, 10) . ')';
        Database::execute("INSERT INTO backups (uid, name, type, status, stage, progress, message, file, bytes, db_bytes, files_bytes, files_count, tables_count, rows_count,
                encrypted, verify_status, verified_at, manifest, created_by, created_at, started_at, finished_at, heartbeat_at)
            VALUES (:u, :n, 'imported', 'completed', 'done', 100, 'Imported and checked', :f, :b, :db, :fb, :fc, :tc, :rc, :e, :v, " . ($verified === 'ok' ? 'NOW()' : 'NULL') . ", :m, :by, NOW(), NOW(), NOW(), NOW())", [
            ':u' => bin2hex(random_bytes(8)), ':n' => mb_substr($name, 0, 120), ':f' => $final, ':b' => (int) filesize($dest),
            ':db' => (int) ($m['database']['bytes'] ?? 0), ':fb' => (int) ($m['files']['bytes'] ?? 0), ':fc' => (int) ($m['files']['count'] ?? 0),
            ':tc' => count((array) ($m['database']['tables'] ?? [])), ':rc' => array_sum(array_map('intval', (array) ($m['database']['tables'] ?? []))),
            ':e' => $inspect['encrypted'] ? 1 : 0, ':v' => $verified, ':m' => json_encode($m, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), ':by' => $by]);
        $id = Database::lastInsertId();
        SeoLog::add('info', 'backup', 'Backup imported as #' . $id . ' (' . Validator::human((int) filesize($dest)) . ', made ' . (string) ($m['created_at'] ?? '?') . ' by CMS ' . (string) ($m['cms']['version'] ?? '?') . ')', ['by' => $by]);
        return $id;
    }

    /** Short, display-safe summary of an inspection (the import summary and the restore preflight). */
    public static function summary(array $r): array
    {
        $m = (array) ($r['manifest'] ?? []);
        return [
            'ok' => (bool) $r['ok'], 'errors' => array_values($r['errors']), 'warnings' => array_values($r['warnings']),
            'name' => (string) ($m['name'] ?? ''), 'type' => (string) ($m['type'] ?? ''),
            'created_at' => (string) ($m['created_at'] ?? ''), 'timezone' => (string) ($m['timezone'] ?? ''),
            'site' => (string) ($m['site']['name'] ?? ''), 'site_url' => (string) ($m['site']['url'] ?? ''),
            'cms_version' => (string) ($m['cms']['version'] ?? ''), 'current_version' => Cms::VERSION,
            'format_version' => (int) ($m['format_version'] ?? 0),
            'db_engine' => trim((string) ($m['database']['engine'] ?? '') . ' ' . (string) ($m['database']['version'] ?? '')),
            'tables' => count((array) ($m['database']['tables'] ?? [])), 'rows' => array_sum(array_map('intval', (array) ($m['database']['tables'] ?? []))),
            'db_bytes' => (int) ($m['database']['bytes'] ?? 0), 'files' => (int) ($m['files']['count'] ?? 0), 'files_bytes' => (int) ($m['files']['bytes'] ?? 0),
            'by_kind' => (array) ($m['files']['by_kind'] ?? []), 'archive_bytes' => (int) $r['bytes'], 'unpacked_bytes' => (int) $r['uncompressed'],
            'encrypted' => (bool) $r['encrypted'], 'password_ok' => $r['password_ok'], 'checksums_verified' => $r['ok'] && $r['checksums'] !== [],
            'migrations' => (bool) ($r['compat']['migrations'] ?? false),
            'space_need' => (int) ($r['space']['need'] ?? 0), 'space_free' => $r['space']['free'] ?? null,
        ];
    }

    /** Re-check a stored backup (every checksum). */
    public static function verify(int $id, ?string $password = null): array
    {
        $b = self::find($id);
        if ($b === null || $b['status'] !== 'completed' || $b['file'] === null) {
            return ['ok' => false, 'errors' => ['Only completed backups can be verified.']];
        }
        $path = Paths::archive((string) $b['file']);
        if (!is_file($path)) {
            Database::execute("UPDATE backups SET verify_status = 'failed', verified_at = NOW(), error = 'The archive file is missing.' WHERE id = :id", [':id' => $id]);
            return ['ok' => false, 'errors' => ['The archive file is missing from the backup folder.']];
        }
        if ((int) $b['encrypted'] === 1 && ($password === null || $password === '')) {
            return ['ok' => false, 'errors' => ['This backup is encrypted: its checksums can only be verified with the password.'], 'need_password' => true];
        }
        $r = Validator::inspect($path, $password, true, null, false);
        if ($r['password_ok'] === false) {
            return $r;                                    // a wrong password says nothing about the archive: status unchanged
        }
        $status = $r['ok'] ? 'ok' : 'failed';
        Database::execute('UPDATE backups SET verify_status = :s, verified_at = NOW() WHERE id = :id', [':s' => $status, ':id' => $id]);
        SeoLog::add($r['ok'] ? 'info' : 'warning', 'backup', 'Backup #' . $id . ' verification: ' . ($r['ok'] ? 'intact' : implode(' ', array_slice($r['errors'], 0, 2))));
        return $r;
    }

    /** Why a backup may not be deleted ('' = it may). */
    public static function protectedReason(array $b): string
    {
        if (in_array($b['status'], ['queued', 'running'], true)) {
            return 'it is being created';
        }
        if (Database::scalar("SELECT COUNT(*) FROM backup_restores WHERE backup_id = :id AND status IN ('queued','running')", [':id' => $b['id']])) {
            return 'it is being restored';
        }
        $last = Database::selectOne("SELECT snapshot_id FROM backup_restores WHERE snapshot_id IS NOT NULL ORDER BY id DESC LIMIT 1");
        if ($last !== null && (int) $last['snapshot_id'] === (int) $b['id']) {
            return 'it is the recovery snapshot taken before the last restore';
        }
        if ($b['status'] === 'completed' && $b['verify_status'] === 'ok' && $b['type'] !== 'imported') {
            // the newest verified backup made by this site (an imported archive is not a recovery point of this site)
            $newest = (int) Database::scalar("SELECT id FROM backups WHERE status = 'completed' AND verify_status = 'ok' AND type <> 'imported' ORDER BY created_at DESC, id DESC LIMIT 1");
            if ($newest === (int) $b['id']) {
                return 'it is the latest verified recovery point';
            }
        }
        return '';
    }

    public static function delete(int $id, ?int $by): array
    {
        $b = self::find($id);
        if ($b === null) {
            return ['ok' => false, 'error' => 'Backup not found.'];
        }
        if (($why = self::protectedReason($b)) !== '') {
            return ['ok' => false, 'error' => 'This backup cannot be deleted: ' . $why . '.'];
        }
        if ($b['file'] !== null) {
            $p = Paths::archive((string) $b['file']);
            if (is_file($p) && !@unlink($p)) {
                return ['ok' => false, 'error' => 'The archive file could not be deleted.'];
            }
        }
        Database::execute('DELETE FROM backups WHERE id = :id', [':id' => $id]);
        SeoLog::add('info', 'backup', 'Backup #' . $id . ' (' . $b['name'] . ') deleted', ['by' => $by]);
        return ['ok' => true, 'error' => ''];
    }

    /** Retention: keep the newest N automatic backups (scheduled / before updates / before restores); manual and imported ones are kept. */
    public static function prune(): int
    {
        $keep = max(1, (int) (Settings::get('backup_keep', '7') ?: 7));
        $n = 0;
        foreach (['scheduled', 'pre-update', 'pre-restore'] as $type) {
            $old = Database::select("SELECT * FROM backups WHERE type = :t AND status IN ('completed','failed') ORDER BY created_at DESC, id DESC LIMIT 1000 OFFSET " . $keep, [':t' => $type]);
            foreach ($old as $b) {
                if (self::protectedReason($b) === '' && self::delete((int) $b['id'], null)['ok']) { $n++; }
            }
        }
        return $n;
    }

    /** Backups left "running" by a dead process become "failed"; their temporary files are removed. */
    public static function recoverStale(): int
    {
        if (Lock::active()) {
            return 0;
        }
        $n = 0;
        foreach (Database::select("SELECT id, uid FROM backups WHERE status IN ('queued','running') AND heartbeat_at < NOW() - INTERVAL 10 MINUTE") as $b) {
            Database::execute("UPDATE backups SET status = 'failed', stage = 'failed', error = 'The backup was interrupted (the process stopped) and is incomplete; it was discarded.', finished_at = NOW() WHERE id = :id", [':id' => $b['id']]);
            $w = Paths::root() . '/work/b' . $b['uid'];
            if (is_dir($w)) { Paths::rmTree($w); }
            $n++;
        }
        $s = Lock::state();
        if ($s !== null && ($s['kind'] ?? '') === 'backup' && !Lock::active()) {
            Lock::release();
        }
        return $n;
    }

    /** @return array{count:int,last:?array,db_bytes:int,files_bytes:int,free:?int,running:?array,archive_bytes:int} */
    public static function stats(): array
    {
        return [
            'count' => (int) Database::scalar("SELECT COUNT(*) FROM backups WHERE status = 'completed'"),
            'last' => Database::selectOne("SELECT * FROM backups WHERE status = 'completed' ORDER BY created_at DESC, id DESC LIMIT 1"),
            'archive_bytes' => (int) Database::scalar("SELECT COALESCE(SUM(bytes), 0) FROM backups WHERE status = 'completed'"),
            'db_bytes' => DatabaseDump::size(),
            'files_bytes' => self::folderBytes(),
            'free' => Paths::free(APP_ROOT . '/storage'),
            'running' => Database::selectOne("SELECT * FROM backups WHERE status IN ('queued','running') ORDER BY id DESC LIMIT 1"),
        ];
    }
}
