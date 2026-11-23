<?php

declare(strict_types=1);

namespace App;

/**
 * Versioned database migrations: database/migrations/YYYYMMDDNNNN_short_name.php, applied once each, in name order,
 * recorded in the table schema_migrations (name, batch, checksum, status, time, error).
 *
 * A migration file returns an array:
 *
 *     return [
 *         'description' => 'Author profile fields',
 *         'up' => static function (): void { App\Database::execute('ALTER TABLE …'); },
 *     ];
 *
 * Rules: additive and idempotent (check before adding a column or table; a half-applied migration is run again after
 * a fix); never DROP or TRUNCATE a table holding site data; no down() (an update that fails is rolled back by restoring
 * the database from its pre-update backup). Migrations run after the flag-guarded steps of App\Upgrade, which stay the
 * baseline for everything before 1.3 (the first migration only records that baseline).
 *
 * The first failing migration stops the run (the later ones may depend on it); it is retried on the next run.
 */
final class Migrations
{
    public const DIR = '/database/migrations';
    private const NAME = '/^(\d{12})_([a-z0-9_]{1,80})\.php$/';

    public static function ensureTable(): void
    {
        Database::execute("CREATE TABLE IF NOT EXISTS schema_migrations (
            migration VARCHAR(120) NOT NULL PRIMARY KEY,
            batch INT UNSIGNED NOT NULL DEFAULT 1,
            checksum CHAR(64) NOT NULL DEFAULT '',
            status VARCHAR(12) NOT NULL DEFAULT 'applied',
            description VARCHAR(255) NULL,
            duration_ms INT UNSIGNED NOT NULL DEFAULT 0,
            error TEXT NULL,
            applied_at DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    /** @return array<string,string> name => file, sorted by name (= by date and sequence) */
    public static function files(): array
    {
        $out = [];
        foreach (glob(APP_ROOT . self::DIR . '/*.php') ?: [] as $f) {
            if (preg_match(self::NAME, basename($f))) {
                $out[basename($f, '.php')] = $f;
            }
        }
        ksort($out, SORT_STRING);
        return $out;
    }

    /** @return array<string,array<string,mixed>> recorded migrations by name */
    public static function recorded(): array
    {
        self::ensureTable();
        $out = [];
        foreach (Database::select('SELECT * FROM schema_migrations ORDER BY migration') as $r) {
            $out[(string) $r['migration']] = $r;
        }
        return $out;
    }

    /** @return list<string> names not applied yet */
    public static function pending(): array
    {
        $done = array_filter(self::recorded(), static fn (array $r): bool => $r['status'] === 'applied');
        return array_values(array_diff(array_keys(self::files()), array_keys($done)));
    }

    /** The newest migration recorded as applied ('' when none). */
    public static function current(): string
    {
        $done = array_keys(array_filter(self::recorded(), static fn (array $r): bool => $r['status'] === 'applied'));
        sort($done, SORT_STRING);
        return (string) end($done);
    }

    /**
     * Apply every pending migration in order.
     * @return array{ok:bool,applied:list<string>,failed:?string,error:string}
     */
    public static function run(): array
    {
        $out = ['ok' => true, 'applied' => [], 'failed' => null, 'error' => ''];
        $pending = self::pending();
        if ($pending === []) {
            return $out;
        }
        $files = self::files();
        $batch = (int) Database::scalar('SELECT COALESCE(MAX(batch), 0) + 1 FROM schema_migrations');
        foreach ($pending as $name) {
            $file = $files[$name];
            $sum = (string) hash_file('sha256', $file);
            $t = microtime(true);
            $desc = null;
            try {
                $def = (static fn (string $f): mixed => require $f)($file);
                if (is_callable($def)) {
                    $def = ['up' => $def];
                }
                if (!is_array($def) || !is_callable($def['up'] ?? null)) {
                    throw new \RuntimeException('the file does not return [\'up\' => callable]');
                }
                $desc = isset($def['description']) ? mb_substr((string) $def['description'], 0, 255) : null;
                ($def['up'])();
                Database::execute("INSERT INTO schema_migrations (migration, batch, checksum, status, description, duration_ms, error, applied_at)
                                   VALUES (:m, :b, :c, 'applied', :d, :ms, NULL, NOW())
                                   ON DUPLICATE KEY UPDATE batch = VALUES(batch), checksum = VALUES(checksum), status = 'applied', description = VALUES(description),
                                   duration_ms = VALUES(duration_ms), error = NULL, applied_at = NOW()",
                    [':m' => $name, ':b' => $batch, ':c' => $sum, ':d' => $desc, ':ms' => (int) ((microtime(true) - $t) * 1000)]);
                $out['applied'][] = $name;
            } catch (\Throwable $e) {
                $msg = mb_substr($e->getMessage(), 0, 1000);
                try {
                    Database::execute("INSERT INTO schema_migrations (migration, batch, checksum, status, description, duration_ms, error, applied_at)
                                       VALUES (:m, :b, :c, 'failed', :d, :ms, :e, NOW())
                                       ON DUPLICATE KEY UPDATE status = 'failed', checksum = VALUES(checksum), error = VALUES(error), applied_at = NOW()",
                        [':m' => $name, ':b' => $batch, ':c' => $sum, ':d' => $desc, ':ms' => (int) ((microtime(true) - $t) * 1000), ':e' => $msg]);
                } catch (\Throwable) {
                }
                error_log('[migrations] ' . $name . ' failed: ' . $msg);
                return ['ok' => false, 'applied' => $out['applied'], 'failed' => $name, 'error' => $msg];
            }
        }
        return $out;
    }
}
