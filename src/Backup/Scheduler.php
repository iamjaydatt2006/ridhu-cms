<?php

declare(strict_types=1);

namespace App\Backup;

use App\Cms;
use App\Database;
use App\SeoLog;
use App\Settings;

/**
 * Automatic backups and housekeeping, run by tools/cron.php (every minute; page requests are only a fallback). The
 * browser does not need to be open.
 *
 * Settings (Admin → System → Backup & Restore):
 *   backup_schedule        off | daily | weekly | monthly | custom
 *   backup_time            HH:MM, site time zone (daily, weekly, monthly; custom: the first run of the day)
 *   backup_weekday         0 (Sunday) … 6 (weekly)
 *   backup_monthday        1 … 28 (monthly)
 *   backup_every_hours     1 … 168 (custom: every N hours from backup_time)
 *   backup_scope           full | database (what scheduled backups contain)
 *   backup_keep            how many automatic backups to keep (scheduled, before updates, before restores)
 *   backup_max_age_days, backup_max_storage_gb   further retention limits (Manager::prune)
 *   backup_notify          failures | all | off (CMS notifications to administrators, email per their preferences)
 *   backup_before_update   1 = full backup before the database is migrated to a new CMS version
 * A slot runs once: a backup that started in a slot (finished or failed) is not repeated in it. Scheduled backups are
 * not encrypted (a password would have to be stored on the server); see backup_secrets for credentials.
 */
final class Scheduler
{
    public const KINDS = ['off' => 'Off', 'daily' => 'Daily', 'weekly' => 'Weekly', 'monthly' => 'Monthly', 'custom' => 'Every few hours'];
    public const WEEKDAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

    /** @return array{kind:string,time:string,weekday:int,monthday:int,every:int,scope:string} */
    public static function config(): array
    {
        $kind = (string) Settings::get('backup_schedule', 'off');
        $time = (string) Settings::get('backup_time', '02:30');
        return [
            'kind' => isset(self::KINDS[$kind]) ? $kind : 'off',
            'time' => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) ? $time : '02:30',
            'weekday' => max(0, min(6, (int) Settings::get('backup_weekday', '0'))),
            'monthday' => max(1, min(28, (int) Settings::get('backup_monthday', '1'))),
            'every' => max(1, min(168, (int) Settings::get('backup_every_hours', '6'))),
            'scope' => Settings::get('backup_scope', 'full') === 'database' ? 'database' : 'full',
        ];
    }

    /** The latest planned time at or before $now (null = no schedule). */
    public static function slotBefore(int $now, ?array $c = null): ?int
    {
        $c ??= self::config();
        [$h, $mi] = array_map('intval', explode(':', $c['time']));
        $at = static fn (int $day): int => (int) mktime($h, $mi, 0, (int) date('n', $day), (int) date('j', $day), (int) date('Y', $day));
        switch ($c['kind']) {
            case 'daily':
                $t = $at($now);
                return $t <= $now ? $t : $at($now - 86400);
            case 'weekly':
                for ($i = 0; $i <= 7; $i++) {
                    $d = $now - $i * 86400;
                    if ((int) date('w', $d) === $c['weekday'] && $at($d) <= $now) { return $at($d); }
                }
                return null;
            case 'monthly':
                $t = (int) mktime($h, $mi, 0, (int) date('n', $now), $c['monthday'], (int) date('Y', $now));
                return $t <= $now ? $t : (int) mktime($h, $mi, 0, (int) date('n', $now) - 1, $c['monthday'], (int) date('Y', $now));
            case 'custom':
                $start = $at($now) > $now ? $at($now - 86400) : $at($now);
                $step = $c['every'] * 3600;
                return $start + (int) floor(($now - $start) / $step) * $step;
        }
        return null;
    }

    /** The next planned run after now (null = off). */
    public static function next(?int $now = null): ?int
    {
        $now ??= time();
        $c = self::config();
        if ($c['kind'] === 'off') {
            return null;
        }
        $prev = self::slotBefore($now, $c);
        if ($prev !== null && self::due($now)) {
            return $prev;                                   // due now (waiting for the next cron run)
        }
        // the first slot after now: step forward from the previous one
        $probe = $now + 60;
        for ($i = 0; $i < 800; $i++) {
            $s = self::slotBefore($probe, $c);
            if ($s !== null && $s > $now) { return $s; }
            $probe += $c['kind'] === 'custom' ? 1800 : 3600;
        }
        return null;
    }

    public static function due(?int $now = null): bool
    {
        $now ??= time();
        $c = self::config();
        $slot = self::slotBefore($now, $c);
        if ($slot === null) {
            return false;
        }
        // a schedule switched on now does not run for a slot that passed before it was saved
        $since = strtotime((string) (Settings::raw('backup_schedule_saved_at') ?? '')) ?: 0;
        if ($slot < $since) {
            return false;
        }
        $last = Database::scalar("SELECT MAX(created_at) FROM backups WHERE type = 'scheduled'");
        return $last === null || $last === false || strtotime((string) $last) < $slot;
    }

    /** Cron entry: recover crashed jobs, clean old temporary files, run a due backup, apply retention. */
    public static function tick(bool $runBackup = true): array
    {
        $out = ['recovered' => 0, 'cleaned' => 0, 'backup' => null, 'pruned' => 0];
        if (!Lock::active()) {
            $out['restore_recovery'] = Restore::recover()['message'];   // a crashed restore is rolled back first
        }
        $out['recovered'] = Manager::recoverStale();
        $out['cleaned'] = Paths::cleanupStale();
        if ($runBackup && self::due() && !Lock::active()) {
            $c = self::config();
            $id = Manager::create('scheduled', '', null, false, Catalog::PRESETS[$c['scope']][1]);
            $res = Manager::run($id);
            $out['backup'] = $res + ['id' => $id];
            self::notify($id, $res);
        }
        if (!Lock::active()) {
            $out['pruned'] = Manager::prune();
            self::storageWarning();
        }
        return $out;
    }

    /** Administrators hear about scheduled backups (CMS notifications; email if they chose it). */
    public static function notify(int $id, array $res): void
    {
        $mode = (string) Settings::get('backup_notify', 'failures');
        if ($mode === 'off' || ($mode === 'failures' && $res['ok'])) {
            return;
        }
        try {
            $admins = array_map(static fn ($r) => (int) $r['id'], Database::select("SELECT id FROM users WHERE role = 'admin' AND status = 'active'"));
            $b = Manager::find($id);
            $title = $res['ok'] ? 'Scheduled backup completed: ' . Validator::human((int) ($b['bytes'] ?? 0)) : 'Scheduled backup failed';
            $body = $res['ok'] ? (string) ($b['name'] ?? '') . ' was created and verified.' : (string) $res['error'] . ' Open Backup & Restore to see the details.';
            \App\Collab\Notify::send($admins, 'backup', null, $title, $body, 'admin/backups.php', 'backup:' . $id, 0);
        } catch (\Throwable $e) {
            error_log('[backup] notify: ' . $e->getMessage());
        }
    }

    /** Once a day: warn the administrators when the disk is nearly full or the backups exceed their storage limit. */
    private static function storageWarning(): void
    {
        $day = date('Ymd');
        if (Settings::raw('backup_storage_warned') === $day) {
            return;
        }
        $free = \App\Infrastructure\Storage::free(APP_ROOT . '/storage');
        $used = (int) Database::scalar("SELECT COALESCE(SUM(bytes), 0) FROM backups WHERE status = 'completed'");
        $cap = (float) (Settings::get('backup_max_storage_gb', '0') ?: 0) * 1073741824;
        $need = DatabaseDump::size() + Manager::folderBytes();
        $msg = '';
        if ($free !== null && $free < $need * 2) {
            $msg = 'Only ' . Validator::human($free) . ' of disk space is free; the next full backup needs about ' . Validator::human($need * 2) . '.';
        } elseif ($cap > 0 && $used > $cap) {
            $msg = 'Backups use ' . Validator::human($used) . ', above the limit of ' . Validator::human((int) $cap) . ' (protected backups are never removed automatically).';
        }
        Settings::set('backup_storage_warned', $day);
        if ($msg !== '') {
            SeoLog::add('warning', 'backup', $msg);
            try {
                $admins = array_map(static fn ($r) => (int) $r['id'], Database::select("SELECT id FROM users WHERE role = 'admin' AND status = 'active'"));
                \App\Collab\Notify::send($admins, 'backup', null, 'Backup storage is running low', $msg, 'admin/backups.php', 'backup-storage:' . $day, 0);
            } catch (\Throwable) {
            }
        }
    }

    /**
     * Called by App\Upgrade before migrations: when the code version changed since the last request, take a full
     * backup of the database as it was (if enabled) before anything is migrated.
     */
    public static function beforeUpdate(): void
    {
        $stored = Settings::raw('cms_version_installed');
        if ($stored === Cms::VERSION) {
            return;
        }
        if ($stored !== null && version_compare($stored, Cms::VERSION, '<') && Settings::get('backup_before_update', '1') === '1' && !Lock::active()) {
            $budget = \App\Hosting::timeBudget();
            if (Settings::raw('backup_before_update_tried') === Cms::VERSION) {
                // an earlier request started this backup and did not finish (killed by the host's time limit): never
                // again on a visitor's request
                SeoLog::add('warning', 'backup', 'The automatic backup before the update to ' . Cms::VERSION . ' did not finish. Create a backup in Backup & Restore.');
            } elseif (PHP_SAPI !== 'cli' && $budget > 0 && $budget < 300) {
                SeoLog::add('warning', 'backup', 'No automatic backup before the update to ' . Cms::VERSION . ': PHP allows only ' . $budget . ' seconds per request here. Create a backup in Backup & Restore or let the command-line cron make one.');
            } else {
                Settings::set('backup_before_update_tried', Cms::VERSION);
                $id = Manager::create('pre-update', 'Before updating ' . $stored . ' → ' . Cms::VERSION, null);
                $r = Manager::run($id);
                SeoLog::add($r['ok'] ? 'info' : 'error', 'backup', $r['ok'] ? 'Backup before the update to ' . Cms::VERSION . ' created (#' . $id . ')' : 'The backup before the update to ' . Cms::VERSION . ' failed: ' . $r['error']);
            }
        }
        Settings::set('cms_version_installed', Cms::VERSION);
    }
}
