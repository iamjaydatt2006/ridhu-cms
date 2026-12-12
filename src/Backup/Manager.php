<?php

declare(strict_types=1);

namespace App\Backup;

use App\Infrastructure\Fs;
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
    public const STAGES = ['queued' => 'Waiting to start', 'prepare' => 'Preflight checks', 'database' => 'Exporting database',
        'files' => 'Collecting files', 'checksums' => 'Generating checksums', 'archive' => 'Creating ZIP archive',
        'verify' => 'Verifying archive', 'done' => 'Backup completed', 'failed' => 'Failed'];

    public static function find(int $id): ?array
    {
        return Database::selectOne('SELECT * FROM backups WHERE id = :id', [':id' => $id]);
    }

    /**
     * Why backup $b cannot stand behind a database change ('' = it can): it must be completed, verified, contain the
     * database and be at most $maxAge seconds old (tools/db-collation.php --fix, the cron's collation repair).
     */
    public static function unusableForDatabaseChange(?array $b, int $maxAge = 86400): string
    {
        return match (true) {
            $b === null => 'the backup does not exist',
            (string) $b['status'] !== 'completed' => 'the backup is not completed (' . $b['status'] . ')',
            (string) ($b['verify_status'] ?? '') !== 'ok' => 'the backup has not passed its verification (Backup & Restore → Verify)',
            !in_array('database', Catalog::manifestParts((array) json_decode((string) $b['manifest'], true)), true) => 'the backup does not contain the database',
            strtotime((string) $b['created_at']) < time() - $maxAge => 'the backup is older than ' . intdiv($maxAge, 3600) . ' hours',
            default => '',
        };
    }

    /** The newest backup that can stand behind a database change (see unusableForDatabaseChange), or null. */
    public static function recentDatabaseBackup(int $maxAge = 86400): ?array
    {
        foreach (Database::select("SELECT * FROM backups WHERE status = 'completed' AND verify_status = 'ok' AND created_at > NOW() - INTERVAL " . max(60, $maxAge) . ' SECOND ORDER BY id DESC LIMIT 20') as $b) {
            if (self::unusableForDatabaseChange($b, $maxAge) === '') {
                return $b;
            }
        }
        return null;
    }

    /**
     * New backup record (queued). The password is not stored: it is given again to run().
     * @param list<string>|null $parts what to include (Catalog::PARTS); null = everything
     */
    public static function create(string $type, string $name, ?int $by, bool $encrypted = false, ?array $parts = null): int
    {
        if (!isset(self::TYPES[$type])) {
            throw new BackupException('Unknown backup type.');
        }
        $parts = $parts === null ? Catalog::PRESETS['full'][1] : Catalog::normaliseParts($parts);
        if ($parts === []) {
            throw new BackupException('Choose at least one part to back up.');
        }
        if (in_array($type, ['pre-restore', 'pre-update'], true)) {
            $parts = Catalog::PRESETS['full'][1];          // recovery points are always complete
        }
        $name = trim($name) !== '' ? mb_substr(trim($name), 0, 120)
            : (Catalog::scopeName($parts) === 'full' ? self::TYPES[$type] : self::TYPES[$type] . ' ' . strtolower(Catalog::scopeLabel($parts))) . ' backup ' . date('Y-m-d H:i');
        Database::execute("INSERT INTO backups (uid, name, type, scope, status, stage, progress, encrypted, created_by, created_at, heartbeat_at)
                           VALUES (:u, :n, :t, :sc, 'queued', 'queued', 0, :e, :by, NOW(), NOW())",
            [':u' => bin2hex(random_bytes(8)), ':n' => $name, ':t' => $type, ':sc' => implode(',', $parts), ':e' => $encrypted ? 1 : 0, ':by' => $by]);
        return Database::lastInsertId();
    }

    /** @return list<string> parts of a backup record */
    public static function parts(array $b): array
    {
        $p = Catalog::normaliseParts((string) ($b['scope'] ?? ''));
        return $p !== [] ? $p : Catalog::PRESETS['full'][1];
    }

    /** ridhu-full-backup-2026-11-20-143000.zip (the readable name, only used in the download header) */
    public static function downloadName(array $b): string
    {
        $product = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower(\App\Cms::PRODUCT === 'ridhu-cms' ? 'ridhu' : \App\Cms::PRODUCT)), '-') ?: 'site';
        return $product . '-' . Catalog::scopeName(self::parts($b)) . '-backup-' . date('Y-m-d-His', (int) strtotime((string) $b['created_at']))
            . ((int) $b['encrypted'] === 1 ? '-encrypted' : '') . '.zip';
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
            if (!\App\Infrastructure\Fs::ensureDir($work, 0700)) {
                throw new BackupException('The work folder could not be created.');
            }
            $parts = self::parts($b);
            $withDb = in_array('database', $parts, true);
            $dbSize = $withDb ? DatabaseDump::size() : 0;
            $filesSize = self::folderBytes($parts);
            $free = Paths::free($work);
            $need = (int) (($dbSize * 1.5 + $filesSize) * 2.1);      // dump + archive, both in the work folder
            if ($free !== null && $free < $need) {
                throw new BackupException('Not enough free disk space: about ' . Validator::human($need) . ' is needed, ' . Validator::human($free) . ' is free.');
            }

            // credentials (Catalog::SECRET_PATTERN) travel only inside encrypted archives, unless the site chose otherwise
            $secretKeys = $withDb ? Catalog::secretKeys() : [];
            $withhold = $password === null && Settings::get('backup_secrets', 'withhold') !== 'include' ? $secretKeys : [];
            $dump = ['tables' => [], 'bytes' => 0, 'sha256' => '', 'table_sha256' => [], 'facts' => []];
            if ($withDb) {
                self::progress($id, 'database', 5, 'Exporting database');
                $dump = DatabaseDump::export($work . '/database.sql', static function (string $t, int $i, int $n) use ($id): void {
                    if ($i % 3 === 0) { self::progress($id, 'database', 5 + (int) (28 * $i / max(1, $n)), 'Exporting table ' . $t); }
                }, $withhold, static fn (\PDO $pdo): array => Catalog::facts($pdo));
                self::progress($id, 'database', 33, 'Checking the database dump');
                $chk = DatabaseDump::check($work . '/database.sql', array_keys($dump['tables']));   // readable, every statement allowed
                foreach ($dump['tables'] as $t => $n) {
                    if (($chk['tables'][$t] ?? -1) !== $n) { throw new BackupException("The database dump is inconsistent for table $t."); }
                }
            }

            self::progress($id, 'files', 36, 'Collecting media files');
            $last = 0;
            $files = Catalog::files(static function (int $n, int $bytes) use ($id, &$last): void {
                if ($n - $last >= 200) { $last = $n; self::progress($id, 'files', 36, 'Collecting media files: ' . number_format($n) . ' files, ' . Validator::human($bytes)); }
            }, $parts);
            $app = ['files' => [], 'skipped' => [], 'bytes' => 0];
            if (in_array('application', $parts, true)) {
                self::progress($id, 'files', 44, 'Collecting application files');
                $last = 0;
                $app = Catalog::applicationFiles(static function (int $n, int $bytes) use ($id, &$last): void {
                    if ($n - $last >= 200) { $last = $n; self::progress($id, 'files', 44, 'Collecting application files: ' . number_format($n) . ' files, ' . Validator::human($bytes)); }
                });
            }

            self::progress($id, 'checksums', 52, 'Generating checksums');
            $settings = json_encode(self::configurationSummary(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $sums = ['configuration/settings.json' => hash('sha256', (string) $settings)];
            if ($withDb) {
                $sums['database/database.sql'] = $dump['sha256'];
            }
            $brand = in_array('configuration', $parts, true) ? self::brandDefaults() : null;
            if ($brand !== null) {
                $sums['configuration/brand.json'] = hash('sha256', $brand);
            }
            $disk = $withDb ? ['database/database.sql' => $work . '/database.sql'] : [];
            $kinds = [];
            $perComponent = [];
            $inventory = '';
            foreach (array_merge($files['files'], $app['files']) as $f) {
                $inventory .= $f['size'] . "\t" . sprintf('%04o', $f['mode'] & 0777) . "\t" . $f['mtime'] . "\t" . $f['entry'] . "\n";
            }
            $sums['integrity/inventory.tsv'] = hash('sha256', $inventory);
            foreach ($app['files'] as $f) {
                $sums[$f['entry']] = $f['sha256'];
                $disk[$f['entry']] = $f['path'];
            }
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
            $manifest = self::manifest($b, $dump, $files, $perComponent, $kinds, $list, $password !== null, $parts,
                ['policy' => !$withDb ? 'none' : ($password !== null ? 'included-encrypted' : ($withhold !== [] ? 'withheld' : 'included')), 'keys' => $secretKeys], $app);
            $strings = ['manifest.json' => json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                        'configuration/settings.json' => (string) $settings, 'integrity/checksums.sha256' => $list, 'integrity/inventory.tsv' => $inventory];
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
            if (!Fs::move($tmpZip, Paths::dir('archives') . '/' . $final)) {
                throw new BackupException('The finished archive could not be moved into the backup folder (' . (Fs::lastError()['message'] ?? 'unknown cause') . ').');
            }
            @chmod(Paths::dir('archives') . '/' . $final, 0600);
            $report = self::creationReport($check, $withDb, $dump, count($files['files']) + count($app['files']));
            Database::execute("UPDATE backups SET status = 'completed', stage = 'done', progress = 100, message = 'Backup completed', file = :f, bytes = :b,
                db_bytes = :db, files_bytes = :fb, files_count = :fc, tables_count = :tc, rows_count = :rc, manifest = :m,
                verify_status = 'ok', verified_at = NOW(), verify_report = :vr, finished_at = NOW(), heartbeat_at = NOW(), error = NULL WHERE id = :id", [
                ':vr' => json_encode($report, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), ':f' => $final, ':b' => (int) filesize(Paths::dir('archives') . '/' . $final), ':db' => $dump['bytes'], ':fb' => $files['bytes'] + $app['bytes'],
                ':fc' => count($files['files']) + count($app['files']), ':tc' => count($dump['tables']), ':rc' => array_sum($dump['tables']), ':m' => $strings['manifest.json'], ':id' => $id]);
            SeoLog::add('success', 'backup', 'Backup #' . $id . ' (' . Catalog::scopeLabel($parts) . ') created (' . Validator::human((int) filesize(Paths::dir('archives') . '/' . $final)) . ', ' . count($files['files']) . ' files, ' . count($dump['tables']) . ' tables' . ($password !== null ? ', encrypted' : '') . ($withhold !== [] ? ', ' . count($withhold) . ' secrets withheld' : '') . ')');
            return ['ok' => true, 'error' => ''];
        } catch (\Throwable $e) {
            $msg = $e instanceof BackupException ? $e->getMessage() : 'Unexpected error: ' . mb_substr($e->getMessage(), 0, 200);
            $stage = (string) (Database::scalar('SELECT stage FROM backups WHERE id = :id', [':id' => $id]) ?: 'prepare');
            Database::execute("UPDATE backups SET status = 'failed', stage = 'failed', message = :st, error = :e, finished_at = NOW() WHERE id = :id",
                [':st' => 'Failed at: ' . (self::STAGES[$stage] ?? $stage), ':e' => $msg, ':id' => $id]);
            SeoLog::add('error', 'backup', 'Backup #' . $id . ' failed at “' . (self::STAGES[$stage] ?? $stage) . '”: ' . $msg);
            return ['ok' => false, 'error' => $msg];
        } finally {
            if ($work !== null && is_dir($work)) { Paths::rmTree($work); }
            if (!$nested) { Lock::release(); }
        }
    }

    private static function manifest(array $b, array $dump, array $files, array $perComponent, array $kinds, string $list, bool $encrypted, array $parts, array $secrets, array $app = ['files' => [], 'skipped' => [], 'bytes' => 0]): array
    {
        $withDb = in_array('database', $parts, true);
        $srv = DatabaseDump::server();
        $migrations = array_values(array_filter(array_map(static fn ($r) => (string) $r['setting_key'], Database::select("SELECT setting_key FROM settings WHERE setting_key REGEXP '_(v[0-9]+|20[0-9]{2}_[0-9]{2}(_[0-9]{2})?)$' ORDER BY setting_key"))));
        $components = $withDb ? ['database' => ['file' => 'database/database.sql', 'tables' => count($dump['tables']), 'rows' => array_sum($dump['tables']), 'bytes' => $dump['bytes']]] : [];
        foreach (Catalog::components() as $prefix => $def) {
            if (!in_array(Catalog::prefixPart($prefix), $parts, true)) { continue; }
            $components[$prefix] = ['description' => $def[1], 'files' => (int) ($perComponent[$prefix]['files'] ?? 0), 'bytes' => (int) ($perComponent[$prefix]['bytes'] ?? 0)];
        }
        $withApp = in_array('application', $parts, true);
        if ($withApp) {
            $components[Catalog::APP_PREFIX] = ['description' => Catalog::PARTS['application'][0], 'files' => count($app['files']), 'bytes' => (int) $app['bytes']];
        }
        $checksumsSha = hash('sha256', $list);
        $rows = static fn (string $t): ?int => isset($dump['tables'][$t]) ? (int) $dump['tables'][$t] : null;
        $contents = ['database_tables' => count($dump['tables']), 'database_rows' => array_sum($dump['tables']),
            'media_files' => (int) ($perComponent['files/uploads/']['files'] ?? 0), 'trash_files' => (int) ($perComponent['files/media-trash/']['files'] ?? 0),
            'application_files' => count($app['files']), 'files' => count($files['files']) + count($app['files'])];
        foreach (array_keys(Catalog::CONTENT_TABLES) as $t) { $contents[$t] = $rows($t); }
        $left = array_values(array_diff(array_keys(Catalog::PARTS), $parts));
        return [
            'format' => Archive::FORMAT, 'format_version' => Archive::FORMAT_VERSION,
            'backup_id' => $b['uid'], 'name' => $b['name'], 'type' => $b['type'],
            'product' => Cms::PRODUCT, 'cms' => ['name' => cms_name(), 'version' => Cms::VERSION],
            'created_at' => date('c'), 'timezone' => date_default_timezone_get(),
            'scope' => ['name' => Catalog::scopeName($parts), 'label' => Catalog::scopeLabel($parts), 'parts' => $parts, 'not_included' => $left],
            'secrets' => ['policy' => $secrets['policy'], 'keys' => array_values($secrets['keys']),
                          'note' => match ($secrets['policy']) {
                              'withheld' => 'The values of these settings are empty in this backup. On restore, the restored site keeps its own values.',
                              'included-encrypted' => 'The values of these settings are inside the encrypted archive.',
                              'included' => 'The values of these settings are in the database dump (the site chose to include them in unencrypted backups).',
                              default => 'This backup has no database.',
                          }],
            'site' => ['name' => site_name(), 'url' => base_url(), 'install_profile' => Settings::profile()],
            'website' => self::identity($parts),
            'created_by' => self::creator($b['created_by'] !== null ? (int) $b['created_by'] : null, (string) $b['type']),
            'contents' => $contents,
            'facts' => $dump['facts'] ?? [],
            'application' => $withApp ? ['included' => true, 'count' => count($app['files']), 'bytes' => (int) $app['bytes'], 'skipped' => array_slice($app['skipped'], 0, 50),
                'restore_rule' => 'Restored only from a backup signed by the installation that made it (or from the command line with --trust-application).'] : ['included' => false, 'count' => 0],
            'php' => ['version' => PHP_VERSION, 'required_extensions' => Validator::REQUIRED_EXT],
            'database' => $withDb ? ['included' => true, 'engine' => $srv['engine'], 'version' => $srv['version'], 'charset' => 'utf8mb4', 'dump_format' => DatabaseDump::FORMAT,
                           'file' => 'database/database.sql', 'bytes' => $dump['bytes'], 'sha256' => $dump['sha256'], 'tables' => $dump['tables'], 'migrations' => $migrations,
                           'table_sha256' => $dump['table_sha256'] ?? []]
                         : ['included' => false, 'engine' => $srv['engine'], 'version' => $srv['version'], 'tables' => [], 'bytes' => 0, 'migrations' => $migrations],
            'components' => $components,
            'files' => ['count' => count($files['files']), 'bytes' => $files['bytes'], 'by_kind' => $kinds, 'skipped' => $files['skipped']],
            'encryption' => ['enabled' => $encrypted, 'method' => $encrypted ? 'AES-256 (ZIP AE-2), entry contents; entry names stay readable' : 'none', 'check' => 'integrity/password-check'],
            'integrity' => ['algorithm' => 'sha256', 'checksums' => 'integrity/checksums.sha256', 'checksums_sha256' => $checksumsSha, 'entries' => substr_count($list, "\n"),
                            'inventory' => 'integrity/inventory.tsv', 'installation' => Paths::installationId(), 'signature' => Paths::signature((string) $b['uid'], $parts, $checksumsSha)],
            'compatibility' => ['restorable_into' => 'Ridhu CMS ' . (int) Cms::VERSION . '.x, version ' . Cms::VERSION . ' or newer (older backups are upgraded by the normal migrations)'],
            'contains' => ['user accounts with password hashes', 'API keys and tokens saved in Settings'],
            'excludes' => array_merge(['config/config.php, config.local.php, install.lock (database credentials: environment-specific)', 'storage/ (caches, sessions, logs, the ffmpeg binary, backups)',
                'version control (.git), node_modules of the development tools, build bundles (dist/), generated error pages, database dumps, archives, keys, logs', 'the backup history itself'],
                array_map(static fn (string $p): string => Catalog::PARTS[$p][0] . ' (not chosen for this backup)', $left)),
        ];
    }

    /** Website identity for the manifest and the dashboard: name, title, description, address, logo and favicon. */
    private static function identity(array $parts): array
    {
        $withUploads = in_array('uploads', $parts, true);
        $img = static function (string $key) use ($withUploads): array {
            $v = (string) Settings::get($key, '');
            $rel = ltrim((string) preg_replace('#^https?://[^/]+#i', '', $v), '/');
            $local = str_starts_with($rel, 'assets/uploads/') && !str_contains($rel, '..') && is_file(APP_ROOT . '/' . $rel);
            return ['path' => $v, 'included' => $v !== '' && $local && $withUploads];
        };
        $fav = $img('brand_favicon');
        $data = '';
        $favFile = APP_ROOT . '/' . ltrim((string) preg_replace('#^https?://[^/]+#i', '', $fav['path']), '/');
        if ($fav['included'] && filesize($favFile) <= 49152) {
            $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($favFile);
            if (in_array($mime, ['image/png', 'image/jpeg', 'image/webp', 'image/gif', 'image/x-icon', 'image/vnd.microsoft.icon'], true)) {
                $data = 'data:' . $mime . ';base64,' . base64_encode((string) file_get_contents($favFile));
            }
        }
        $url = base_url();
        return ['name' => site_name(), 'title' => (string) Settings::get('site_name', site_name()), 'tagline' => (string) Settings::get('site_tagline', ''),
            'description' => (string) Settings::get('default_meta_desc', ''), 'url' => $url, 'domain' => (string) parse_url($url, PHP_URL_HOST),
            'logo' => $img('brand_logo'), 'logo_light' => $img('brand_logo_light'), 'favicon' => $fav, 'og_image' => $img('og_default_image'),
            'site_icon' => ['dir' => (string) Settings::get('site_icon_dir', ''), 'included' => $withUploads && (string) Settings::get('site_icon_dir', '') !== ''],
            'favicon_data' => $data];
    }

    /** Who created the backup (an administrator, or the scheduler / a restore for automatic ones). */
    private static function creator(?int $uid, string $type): array
    {
        $u = $uid !== null ? Database::selectOne('SELECT id, username, name, role FROM users WHERE id = :u', [':u' => $uid]) : null;
        return $u !== null ? ['id' => (int) $u['id'], 'username' => (string) $u['username'], 'name' => (string) $u['name'], 'role' => (string) $u['role']]
            : ['id' => null, 'username' => '', 'name' => match ($type) { 'scheduled' => 'Automatic schedule', 'pre-restore' => 'Restore (recovery snapshot)', 'pre-update' => 'Update (recovery snapshot)', default => 'Command line' }, 'role' => ''];
    }

    /** What was checked when the backup was created (the same report a later "Verify" refreshes). */
    private static function creationReport(array $check, bool $withDb, array $dump, int $files): array
    {
        $ok = static fn (string $detail): array => ['status' => 'ok', 'detail' => $detail];
        return [
            'at' => date('c'), 'by' => 'creation',
            'checks' => [
                'archive' => $ok('ZIP structure, entry names and manifest checked'),
                'checksums' => $ok('SHA-256 of all ' . number_format(count($check['checksums'])) . ' entries match'),
                'database' => $withDb ? $ok('Dump read line by line: ' . count($dump['tables']) . ' tables, ' . number_format(array_sum($dump['tables'])) . ' rows, every statement allowed') : ['status' => 'skipped', 'detail' => 'No database in this backup'],
                'files' => $ok(number_format($files) . ' files, counts and sizes match the manifest'),
                'metadata' => $ok('Manifest, checksum list and dump headers agree'),
                'restorable' => $check['ok'] ? $ok('Compatible with this CMS; disk space and PHP extensions available') : ['status' => 'failed', 'detail' => implode(' ', $check['errors'])],
                'test_restore' => ['status' => $withDb ? 'not_run' : 'skipped', 'detail' => $withDb ? 'Run “Verify” for a test restore into isolated tables' : 'No database in this backup'],
            ],
        ];
    }

    /** Environment and identity summary (no credentials): what the restored site expects from its config/config.php. */
    public static function configurationSummary(): array
    {
        return [
            'app' => ['base_url' => base_url(), 'timezone' => date_default_timezone_get(), 'locale' => (string) config('app.locale', 'en'), 'cms_name' => cms_name()],
            'identity' => ['site_name' => site_name(), 'domain' => site_domain(), 'logo' => site_logo(), 'language' => (string) setting('site_lang', 'en')],
            'note' => 'Settings, SEO, menus and all other configuration are stored in the database dump. Database credentials are never included.',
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
    public static function folderBytes(?array $parts = null): int
    {
        $n = 0;
        foreach (Catalog::components() as $prefix => $def) {
            if ($parts !== null && !in_array(Catalog::prefixPart($prefix), $parts, true)) { continue; }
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
        if ($parts === null || in_array('application', $parts, true)) {
            $n += Catalog::applicationFiles(null, false)['bytes'];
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
        // the same archive (same checksum list) is in the list already: one entry per backup, never two that conflict
        $sha = (string) ($m['integrity']['checksums_sha256'] ?? '');
        foreach (Database::select("SELECT id, name, manifest FROM backups WHERE status = 'completed' AND manifest LIKE :s", [':s' => '%' . addcslashes($sha, '%_\\') . '%']) as $old) {
            $om = json_decode((string) $old['manifest'], true);
            if ($sha !== '' && is_array($om) && hash_equals((string) ($om['integrity']['checksums_sha256'] ?? ''), $sha)) {
                throw new BackupException('This backup is already in the list as #' . (int) $old['id'] . ' “' . (string) $old['name'] . '”: it was not imported twice.');
            }
        }
        $final = Paths::randomName();
        $dest = Paths::dir('archives') . '/' . $final;
        if (!Fs::move($tmpFile, $dest)) {
            throw new BackupException('The uploaded archive could not be moved into the backup folder (' . (Fs::lastError()['message'] ?? 'unknown cause') . ').');
        }
        @chmod($dest, 0600);
        $verified = $inspect['encrypted'] && $inspect['password_ok'] !== true ? 'unverified' : 'ok';
        $name = trim($name) !== '' ? $name : 'Imported: ' . (string) ($m['name'] ?? 'backup') . ' (' . substr((string) ($m['created_at'] ?? ''), 0, 10) . ')';
        Database::execute("INSERT INTO backups (uid, name, type, scope, status, stage, progress, message, file, bytes, db_bytes, files_bytes, files_count, tables_count, rows_count,
                encrypted, verify_status, verified_at, manifest, created_by, created_at, started_at, finished_at, heartbeat_at)
            VALUES (:u, :n, 'imported', :sc, 'completed', 'done', 100, 'Imported and checked', :f, :b, :db, :fb, :fc, :tc, :rc, :e, :v, " . ($verified === 'ok' ? 'NOW()' : 'NULL') . ", :m, :by, NOW(), NOW(), NOW(), NOW())", [
            ':sc' => implode(',', Catalog::manifestParts($m)), ':u' => bin2hex(random_bytes(8)), ':n' => mb_substr($name, 0, 120), ':f' => $final, ':b' => (int) filesize($dest),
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
            'parts' => $r['parts'] ?? Catalog::manifestParts($m), 'scope_label' => Catalog::scopeLabel($r['parts'] ?? Catalog::manifestParts($m)),
            'secrets' => ['policy' => (string) ($m['secrets']['policy'] ?? ((int) ($m['format_version'] ?? 1) < 2 ? 'included' : 'none')), 'count' => count((array) ($m['secrets']['keys'] ?? []))],
            'migration' => $r['migration'] ?? null, 'limits' => $r['limits'] ?? [],
            'components' => array_map(static fn ($c) => ['files' => (int) ($c['files'] ?? 0), 'bytes' => (int) ($c['bytes'] ?? 0)], array_filter((array) ($m['components'] ?? []), static fn ($k) => str_starts_with((string) $k, 'files/'), ARRAY_FILTER_USE_KEY)),
            'website' => self::websiteView($m), 'created_by' => self::creatorView($m), 'contents' => self::contentsView($m),
            'application' => ['included' => !empty($m['application']['included']), 'count' => (int) ($m['application']['count'] ?? 0), 'bytes' => (int) ($m['application']['bytes'] ?? 0),
                              'trusted' => !empty($m['application']['included']) && (bool) ($r['signed_here'] ?? false)],
        ];
    }

    /** Website identity from a manifest, safe to display (an imported manifest is untrusted input). */
    public static function websiteView(array $m): array
    {
        $w = (array) ($m['website'] ?? []);
        $str = static fn ($v, int $n = 200): string => mb_substr(is_scalar($v) ? (string) $v : '', 0, $n);
        $fav = (string) ($w['favicon_data'] ?? '');
        if (strlen($fav) > 70000 || !preg_match('#^data:image/(png|jpeg|webp|gif|x-icon|vnd\.microsoft\.icon);base64,[A-Za-z0-9+/]+=*$#', $fav)) { $fav = ''; }
        return ['name' => $str($w['name'] ?? ($m['site']['name'] ?? '')), 'title' => $str($w['title'] ?? ''), 'tagline' => $str($w['tagline'] ?? ''), 'description' => $str($w['description'] ?? '', 400),
            'url' => $str($w['url'] ?? ($m['site']['url'] ?? '')), 'domain' => $str($w['domain'] ?? ''),
            'logo' => !empty($w['logo']['included']), 'favicon' => !empty($w['favicon']['included']), 'site_icon' => !empty($w['site_icon']['included']), 'favicon_data' => $fav];
    }

    public static function creatorView(array $m): array
    {
        $c = (array) ($m['created_by'] ?? []);
        return ['name' => mb_substr((string) ($c['name'] ?? ''), 0, 120), 'username' => mb_substr((string) ($c['username'] ?? ''), 0, 80), 'role' => mb_substr((string) ($c['role'] ?? ''), 0, 20)];
    }

    /** Counts per content type (from the backup's own row counts). @return array<string,int> */
    public static function contentsView(array $m): array
    {
        $out = [];
        foreach ((array) ($m['contents'] ?? []) as $k => $v) {
            if (is_string($k) && preg_match('/^[a-z_]{1,40}$/', $k) && is_int($v)) { $out[$k] = $v; }
        }
        return $out;
    }

    public const CHECKS = ['archive' => 'Archive valid', 'checksums' => 'Checksums valid', 'database' => 'Database dump valid', 'files' => 'Files complete',
        'metadata' => 'Metadata consistent', 'test_restore' => 'Test restore', 'restorable' => 'Backup restorable'];

    /**
     * Independent verification of a stored backup. Every check is reported on its own; the backup counts as verified
     * only when all of them pass:
     *   archive       ZIP structure, entry names, manifest (Validator)
     *   checksums     the SHA-256 of every entry, read back from the archive
     *   database      the dump read line by line: header, only allowed statements, plain values, end marker
     *   files         per area: number of files and bytes equal the manifest
     *   metadata      manifest, checksum list and the dump's own table headers agree
     *   test_restore  the dump loaded into isolated _vt_ tables (never renamed into place), row counts compared, dropped
     *   restorable    compatible with this CMS, PHP extensions, disk space, writable folders
     * @return array{ok:bool,errors:list<string>,warnings:list<string>,report?:array,need_password?:bool}
     */
    public static function verify(int $id, ?string $password = null, bool $testRestore = true): array
    {
        $b = self::find($id);
        if ($b === null || $b['status'] !== 'completed' || $b['file'] === null) {
            return ['ok' => false, 'errors' => ['Only completed backups can be verified.'], 'warnings' => []];
        }
        $path = Paths::archive((string) $b['file']);
        if (!is_file($path)) {
            Database::execute("UPDATE backups SET verify_status = 'failed', verified_at = NOW(), error = 'The archive file is missing.' WHERE id = :id", [':id' => $id]);
            return ['ok' => false, 'errors' => ['The archive file is missing from the backup folder.'], 'warnings' => []];
        }
        if ((int) $b['encrypted'] === 1 && ($password === null || $password === '')) {
            return ['ok' => false, 'errors' => ['This backup is encrypted: its checksums can only be verified with the password.'], 'warnings' => [], 'need_password' => true];
        }
        $checks = array_fill_keys(array_keys(self::CHECKS), ['status' => 'not_run', 'detail' => '']);
        $set = static function (string $k, string $st, string $d) use (&$checks): void { $checks[$k] = ['status' => $st, 'detail' => $d]; };
        $r = Validator::inspect($path, $password, true, null, true);
        if ($r['password_ok'] === false) {
            return $r;                                    // a wrong password says nothing about the archive: status unchanged
        }
        $m = (array) ($r['manifest'] ?? []);
        $stage = (string) ($r['stage'] ?? 'archive');
        $errs = implode(' ', array_slice($r['errors'], 0, 3));
        $structural = !$r['ok'] && in_array($stage, ['archive'], true);
        $set('archive', $structural ? 'failed' : 'ok', $structural ? $errs : 'ZIP structure, ' . number_format((int) $r['entries']) . ' entry names and the manifest are valid');
        $sumsOk = $r['checksums'] !== [] && !($stage === 'checksums' && !$r['ok']);
        $set('checksums', $structural ? 'not_run' : ($sumsOk ? 'ok' : 'failed'), $sumsOk ? 'SHA-256 of all ' . number_format(count($r['checksums'])) . ' entries match' : ($structural ? '' : $errs));
        $parts = Catalog::manifestParts($m);
        $withDb = in_array('database', $parts, true);
        $work = null;
        $lockHeld = false;
        try {
            if ($sumsOk) {
                // files: counts and sizes per area, from the archive's own entries
                $z = new \ZipArchive();
                $z->open($path, \ZipArchive::RDONLY);
                $per = [];
                foreach (array_keys($r['checksums']) as $e) {
                    if (!str_starts_with($e, 'files/')) { continue; }
                    $pre = (string) preg_replace('#^(files/[^/]+/).*#', '$1', $e);
                    $st = $z->statName($e);
                    $per[$pre]['files'] = ($per[$pre]['files'] ?? 0) + 1;
                    $per[$pre]['bytes'] = ($per[$pre]['bytes'] ?? 0) + (int) ($st['size'] ?? 0);
                }
                $fileProblems = [];
                foreach ((array) ($m['components'] ?? []) as $pre => $c) {
                    if (!str_starts_with((string) $pre, 'files/')) { continue; }
                    if ((int) ($per[$pre]['files'] ?? 0) !== (int) ($c['files'] ?? 0) || (int) ($per[$pre]['bytes'] ?? 0) !== (int) ($c['bytes'] ?? 0)) {
                        $fileProblems[] = $pre . ': ' . (int) ($per[$pre]['files'] ?? 0) . ' files / ' . Validator::human((int) ($per[$pre]['bytes'] ?? 0)) . ' in the archive, the manifest lists ' . (int) ($c['files'] ?? 0) . ' / ' . Validator::human((int) ($c['bytes'] ?? 0));
                    }
                }
                $nFiles = array_sum(array_column($per, 'files'));
                if ($nFiles !== (int) ($m['files']['count'] ?? -1)) { $fileProblems[] = "$nFiles files in the archive, the manifest counts " . (int) ($m['files']['count'] ?? 0); }
                // application files: count and bytes against the manifest; every file's size against the inventory (format 3)
                $appN = $appB = 0;
                foreach (array_keys($r['checksums']) as $e) {
                    if (str_starts_with($e, Catalog::APP_PREFIX)) { $appN++; $appB += (int) ($z->statName($e)['size'] ?? 0); }
                }
                if (!empty($m['application']['included']) && ($appN !== (int) ($m['application']['count'] ?? -1) || $appB !== (int) ($m['application']['bytes'] ?? -1))) {
                    $fileProblems[] = "application: $appN files / " . Validator::human($appB) . ' in the archive, the manifest lists ' . (int) ($m['application']['count'] ?? 0) . ' / ' . Validator::human((int) ($m['application']['bytes'] ?? 0));
                }
                $sizesChecked = $r['inventory'] !== [] ? ', every size matches the file inventory' : '';
                $set('files', $fileProblems === [] ? 'ok' : 'failed', $fileProblems === [] ? number_format($nFiles) . ' media files (' . Validator::human(array_sum(array_column($per, 'bytes'))) . ')'
                    . ($appN > 0 ? ' and ' . number_format($appN) . ' application files (' . Validator::human($appB) . ')' : '') . '; counts and sizes match the manifest' . $sizesChecked : implode('; ', $fileProblems));
                // database: the dump read without executing anything, then loaded into isolated tables
                if ($withDb) {
                    $work = Paths::dir('work') . '/v' . $b['uid'] . '-' . bin2hex(random_bytes(3));
                    @mkdir($work, 0700);
                    if ($password !== null && $password !== '') { $z->setPassword($password); }
                    Archive::extract($z, 'database/database.sql', $work . '/database.sql', $r['checksums']['database/database.sql'], (int) ($m['database']['bytes'] ?? 0) + 1);
                    $expected = array_keys((array) $m['database']['tables']);
                    try {
                        $chk = DatabaseDump::check($work . '/database.sql', $expected);
                        $set('database', 'ok', 'Read line by line: ' . count($expected) . ' tables, every statement is an allowed CREATE TABLE or INSERT with plain values, end marker present');
                        $meta = [];
                        foreach ((array) $m['database']['tables'] as $t => $n) {
                            if (($chk['tables'][$t] ?? -1) !== (int) $n) { $meta[] = "table $t: the dump header says " . ($chk['tables'][$t] ?? '—') . " rows, the manifest $n"; }
                        }
                        if ((int) ($m['database']['bytes'] ?? -1) !== (int) filesize($work . '/database.sql')) { $meta[] = 'the dump size differs from the manifest'; }
                        $set('metadata', $meta === [] ? 'ok' : 'failed', $meta === [] ? 'Manifest, checksum list and the dump\'s table headers agree' : implode('; ', array_slice($meta, 0, 4)));
                    } catch (BackupException $e) {
                        $set('database', 'failed', $e->getMessage());
                        $set('metadata', 'not_run', '');
                    }
                    if ($testRestore && $checks['database']['status'] === 'ok') {
                        Lock::acquire('verify', $id);
                        $lockHeld = true;
                        try {
                            $imp = DatabaseDump::importToStaging($work . '/database.sql', $expected, null, DatabaseDump::TEST);
                            $bad = [];
                            foreach ((array) $m['database']['tables'] as $t => $n) {
                                if (($imp['rows'][$t] ?? -1) !== (int) $n) { $bad[] = "$t: " . ($imp['rows'][$t] ?? 0) . " rows loaded, $n expected"; }
                            }
                            $fkTotal = array_sum(array_map('count', $imp['fks']));
                            $set('test_restore', $bad === [] ? 'ok' : 'failed', $bad === [] ? 'Loaded into isolated tables: ' . count($expected) . ' tables, ' . number_format(array_sum(array_map('intval', (array) $m['database']['tables']))) . ' rows, ' . $fkTotal . ' foreign keys read; the live site was not touched' : implode('; ', array_slice($bad, 0, 4)));
                        } catch (BackupException $e) {
                            $set('test_restore', 'failed', $e->getMessage());
                        } finally {
                            DatabaseDump::dropPrefixed(DatabaseDump::TEST);
                        }
                    } elseif ($checks['database']['status'] === 'ok') {
                        $set('test_restore', 'not_run', 'Skipped on request');
                    }
                } else {
                    $set('database', 'skipped', 'No database in this backup (' . Catalog::scopeLabel($parts) . ')');
                    $set('test_restore', 'skipped', 'No database in this backup');
                    $set('metadata', 'ok', 'Manifest and checksum list agree');
                }
                $z->close();
            }
        } catch (BackupException $e) {
            $r['errors'][] = $e->getMessage();
            if ($checks['database']['status'] === 'not_run') { $set('database', 'failed', $e->getMessage()); }
        } finally {
            if ($work !== null && is_dir($work)) { Paths::rmTree($work); }
            if ($lockHeld) { Lock::release(); }
        }
        $envErr = array_values(array_filter($r['errors'], static fn ($e) => str_contains($e, 'disk space') || str_contains($e, 'extension') || str_contains($e, 'writable') || str_contains($e, 'CMS ')));
        $set('restorable', $structural || !$sumsOk ? 'failed' : ($envErr === [] ? 'ok' : 'failed'), $envErr === [] && $sumsOk && !$structural ? 'Compatible with CMS ' . \App\Cms::VERSION . '; PHP extensions, free disk space and folders are ready' : ($envErr !== [] ? implode(' ', $envErr) : 'The archive itself did not pass'));
        $failedChecks = array_keys(array_filter($checks, static fn ($c) => $c['status'] === 'failed'));
        $ok = $failedChecks === [] && $checks['archive']['status'] === 'ok' && $checks['checksums']['status'] === 'ok';
        $report = ['at' => date('c'), 'by' => 'verify', 'checks' => $checks];
        Database::execute('UPDATE backups SET verify_status = :s, verified_at = NOW(), verify_report = :r WHERE id = :id',
            [':s' => $ok ? 'ok' : 'failed', ':r' => json_encode($report, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), ':id' => $id]);
        SeoLog::add($ok ? 'info' : 'warning', 'backup', 'Backup #' . $id . ' verification: ' . ($ok ? 'every check passed' : 'failed: ' . implode(', ', array_map(static fn ($k) => self::CHECKS[$k], $failedChecks))));
        $errors = $ok ? [] : array_values(array_unique(array_merge($r['errors'], array_map(static fn ($k) => self::CHECKS[$k] . ': ' . $checks[$k]['detail'], $failedChecks))));
        return ['ok' => $ok, 'errors' => $errors, 'warnings' => $r['warnings'], 'report' => $report] + $r;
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
        if ($b['status'] === 'completed' && $b['verify_status'] === 'ok') {
            $full = implode(',', Catalog::PRESETS['full'][1]);
            // the newest verified full backup made by this site (or, when there is none, the newest verified full import):
            // a complete recovery point always remains
            $own = (int) Database::scalar("SELECT id FROM backups WHERE status = 'completed' AND verify_status = 'ok' AND type <> 'imported' AND scope = :f ORDER BY created_at DESC, id DESC LIMIT 1", [':f' => $full]);
            $point = $own ?: (int) Database::scalar("SELECT id FROM backups WHERE status = 'completed' AND verify_status = 'ok' AND scope = :f ORDER BY created_at DESC, id DESC LIMIT 1", [':f' => $full]);
            if ($point === (int) $b['id']) {
                return 'it is the latest verified full recovery point';
            }
            // the only verified backup of any kind is never deleted
            if ((int) Database::scalar("SELECT COUNT(*) FROM backups WHERE status = 'completed' AND verify_status = 'ok'") === 1) {
                return 'it is the only verified backup';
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

    /**
     * Retention of automatic backups (scheduled, before updates, before restores); manual and imported backups are kept
     * until an administrator deletes them. Protected backups (protectedReason) are never removed. Rules, in order:
     *   backup_keep            keep the newest N of each automatic type
     *   backup_max_age_days    remove automatic backups older than N days (0 = off)
     *   backup_max_storage_gb  while all backups together use more than N GB, remove the oldest automatic one (0 = off)
     * Failed attempts older than 30 days are removed from the history.
     */
    public static function prune(): int
    {
        $keep = max(1, (int) (Settings::get('backup_keep', '7') ?: 7));
        $n = 0;
        $del = static function (array $b) use (&$n): void {
            if (self::protectedReason($b) === '' && self::delete((int) $b['id'], null)['ok']) { $n++; }
        };
        foreach (['scheduled', 'pre-update', 'pre-restore'] as $type) {
            foreach (Database::select("SELECT * FROM backups WHERE type = :t AND status IN ('completed','failed') ORDER BY created_at DESC, id DESC LIMIT 1000 OFFSET " . $keep, [':t' => $type]) as $b) { $del($b); }
        }
        $age = (int) (Settings::get('backup_max_age_days', '0') ?: 0);
        if ($age > 0) {
            foreach (Database::select("SELECT * FROM backups WHERE type IN ('scheduled','pre-update','pre-restore') AND status = 'completed' AND created_at < NOW() - INTERVAL " . $age . " DAY ORDER BY created_at ASC LIMIT 500") as $b) { $del($b); }
        }
        $cap = (float) (Settings::get('backup_max_storage_gb', '0') ?: 0) * 1073741824;
        if ($cap > 0) {
            foreach (Database::select("SELECT * FROM backups WHERE type IN ('scheduled','pre-update','pre-restore') AND status = 'completed' ORDER BY created_at ASC, id ASC LIMIT 500") as $b) {
                if ((int) Database::scalar("SELECT COALESCE(SUM(bytes), 0) FROM backups WHERE status = 'completed'") <= $cap) { break; }
                $del($b);
            }
        }
        foreach (Database::select("SELECT * FROM backups WHERE status = 'failed' AND created_at < NOW() - INTERVAL 30 DAY LIMIT 500") as $b) { $del($b); }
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

    /** @return array<string,mixed> dashboard figures */
    public static function stats(): array
    {
        $cap = (float) (Settings::get('backup_max_storage_gb', '0') ?: 0) * 1073741824;
        return [
            'failures_30d' => (int) Database::scalar("SELECT COUNT(*) FROM backups WHERE status = 'failed' AND created_at >= NOW() - INTERVAL 30 DAY")
                + (int) Database::scalar("SELECT COUNT(*) FROM backup_restores WHERE status IN ('failed','rolled_back') AND created_at >= NOW() - INTERVAL 30 DAY"),
            'next' => Scheduler::next(),
            'storage_cap' => (int) $cap,
            'by_scope' => array_column(Database::select("SELECT scope, COUNT(*) n FROM backups WHERE status = 'completed' GROUP BY scope"), 'n', 'scope'),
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
