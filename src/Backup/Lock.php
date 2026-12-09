<?php

declare(strict_types=1);

namespace App\Backup;

/**
 * One backup or restore at a time. The running job holds an OS file lock (flock) for its whole lifetime and writes a
 * small state file. If the process dies, the OS drops the lock: state file present + nobody holding the lock = a
 * crashed job, which Restore::recover() / Manager::recoverStale() clean up.
 *
 * During the swap phase of a restore the state carries maintenance = true: every web request except the backup page
 * and its API answers 503, so nothing writes to half-restored data.
 */
final class Lock
{
    /** @var resource|null */
    private static $handle = null;

    /** Jobs that change the live site: their state outlives a crashed process, so the change is rolled back. */
    public const RECOVERABLE = ['restore', 'update'];

    private static function file(): string
    {
        return Paths::root() . '/.lock';
    }

    private static function stateFile(): string
    {
        return Paths::root() . '/lock.json';
    }

    /** @throws BackupException when another job holds the lock */
    public static function acquire(string $kind, int $id, bool $maintenance = false): void
    {
        Paths::protect();
        if (self::$handle !== null) {
            throw new BackupException('A backup or restore is already running in this process.');
        }
        $h = fopen(self::file(), 'c');
        if ($h === false || !flock($h, LOCK_EX | LOCK_NB)) {
            if ($h !== false) { fclose($h); }
            throw new BackupException('Another backup or restore is running. Wait until it has finished.');
        }
        self::$handle = $h;
        $prev = self::state();
        $recover = in_array($kind, ['restore-recover', 'update-recover'], true);
        if ($prev !== null && in_array($prev['kind'] ?? '', self::RECOVERABLE, true) && !($recover && $kind === $prev['kind'] . '-recover')) {
            // a crashed restore or update left its state: it must be rolled back first (Restore::recover,
            // Update\Updater::recover), never overwritten
            flock($h, LOCK_UN); fclose($h); self::$handle = null;
            throw new BackupException(($prev['kind'] === 'update' ? 'An interrupted update' : 'An interrupted restore') . ' must be recovered first (Backup & Restore → Recover).');
        }
        $keep = $prev !== null && $recover ? $prev : [];
        self::write(['kind' => $recover ? substr($kind, 0, -8) : $kind, 'id' => $id, 'maintenance' => $maintenance, 'started' => time(), 'pid' => getmypid(),
                     'token' => bin2hex(random_bytes(16)), 'attempts' => (int) ($keep['attempts'] ?? 0) + ($recover ? 1 : 0)]);
        register_shutdown_function(static function (): void {
            // the process is ending: a backup's state is no longer meaningful; a restore's or update's state is kept
            // for recovery (they release the lock themselves when they finish)
            $s = self::state();
            if (self::$handle !== null && $s !== null && !in_array($s['kind'] ?? '', self::RECOVERABLE, true)) {
                self::release();
            }
        });
    }

    public static function setMaintenance(bool $on): void
    {
        $s = self::state();
        if ($s !== null) {
            $s['maintenance'] = $on;
            self::write($s);
        }
    }

    public static function release(): void
    {
        @unlink(self::stateFile());
        if (self::$handle !== null) {
            flock(self::$handle, LOCK_UN);
            fclose(self::$handle);
            self::$handle = null;
        }
    }

    /** @return array{kind:string,id:int,maintenance:bool,started:int,pid:int}|null */
    public static function state(): ?array
    {
        $f = self::stateFile();
        if (!is_file($f)) {
            return null;
        }
        $s = json_decode((string) @file_get_contents($f), true);
        return is_array($s) ? $s : null;
    }

    /** Secret that lets the restore's own check request through maintenance mode. */
    public static function token(): string
    {
        return (string) (self::state()['token'] ?? '');
    }

    /** A job is running right now (someone holds the OS lock). */
    public static function active(): bool
    {
        if (!is_file(self::file())) {
            return false;
        }
        if (self::$handle !== null) {
            return true;
        }
        $h = @fopen(self::file(), 'c');
        if ($h === false) {
            return false;
        }
        $free = flock($h, LOCK_EX | LOCK_NB);
        if ($free) { flock($h, LOCK_UN); }
        fclose($h);
        return !$free;
    }

    /** State left behind by a job whose process is gone. */
    public static function stale(): bool
    {
        return self::state() !== null && !self::active();
    }

    /** The site must answer 503: a restore is swapping data, or a crashed restore still has to be rolled back. */
    public static function maintenance(): bool
    {
        $s = self::state();
        return $s !== null && ((bool) ($s['maintenance'] ?? false) || in_array($s['kind'] ?? '', self::RECOVERABLE, true) && !self::active());
    }

    private static function write(array $s): void
    {
        // checked atomic write: a torn state file would make a crashed job look like a finished one
        \App\Infrastructure\Fs::putJson(self::stateFile(), $s);
    }
}
