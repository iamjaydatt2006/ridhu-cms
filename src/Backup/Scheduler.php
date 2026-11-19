<?php

declare(strict_types=1);

namespace App\Backup;

use App\Cms;
use App\Database;
use App\SeoLog;
use App\Settings;

/**
 * Automatic backups and housekeeping, run by tools/cron.php (and by page requests as a fallback, like other jobs).
 *
 * Settings (Admin → System → Backup & Restore):
 *   backup_schedule        off | daily | weekly | monthly
 *   backup_keep            how many automatic backups to keep (scheduled, before updates, before restores)
 *   backup_before_update   1 = full backup before the database is migrated to a new CMS version
 * Scheduled backups are not encrypted (a password would have to be stored on the server).
 */
final class Scheduler
{
    public const INTERVALS = ['daily' => 86400, 'weekly' => 604800, 'monthly' => 2592000];

    public static function due(): bool
    {
        $s = (string) Settings::get('backup_schedule', 'off');
        if (!isset(self::INTERVALS[$s])) {
            return false;
        }
        $last = Database::scalar("SELECT MAX(created_at) FROM backups WHERE type = 'scheduled' AND status IN ('completed','running','queued')");
        return $last === null || strtotime((string) $last) < time() - self::INTERVALS[$s] + 3600;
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
            $id = Manager::create('scheduled', '', null);
            $out['backup'] = Manager::run($id) + ['id' => $id];
        }
        if (!Lock::active()) {
            $out['pruned'] = Manager::prune();
        }
        return $out;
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
            $id = Manager::create('pre-update', 'Before updating ' . $stored . ' → ' . Cms::VERSION, null);
            $r = Manager::run($id);
            SeoLog::add($r['ok'] ? 'info' : 'error', 'backup', $r['ok'] ? 'Backup before the update to ' . Cms::VERSION . ' created (#' . $id . ')' : 'The backup before the update to ' . Cms::VERSION . ' failed: ' . $r['error']);
        }
        Settings::set('cms_version_installed', Cms::VERSION);
    }
}
