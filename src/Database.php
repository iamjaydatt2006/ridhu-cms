<?php

declare(strict_types=1);

namespace App;

use PDO;
use PDOException;
use PDOStatement;
use RuntimeException;

/**
 * Thin PDO wrapper (singleton connection) for MySQL/MariaDB.
 *
 * All access goes through prepared statements, so user input is never
 * concatenated into SQL. utf8mb4 + exception mode + native prepares.
 */
final class Database
{
    /** The collation of every CMS table (database/install.sql, migrations, CREATE TABLE in src/) and of the session. */
    public const COLLATION = 'utf8mb4_unicode_ci';

    private static ?PDO $pdo = null;
    private static array $cfg = [];

    /** Open the connection once from the config['db'] array. */
    public static function connect(array $cfg): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }
        self::$cfg = $cfg;

        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $cfg['host'],
            (int) ($cfg['port'] ?? 3306),
            $cfg['name'],
            $cfg['charset'] ?? 'utf8mb4'
        );

        try {
            self::$pdo = new PDO($dsn, $cfg['user'] ?? '', $cfg['pass'] ?? '', [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::ATTR_STRINGIFY_FETCHES  => false,
            ]);
            // One collation for everything the session sends: string literals and bound parameters get the collation
            // of the CMS tables (utf8mb4_unicode_ci). The charset in the DSN is not enough: servers configured with
            // skip-character-set-client-handshake and collation-server=utf8mb4_unicode_ci (common on shared hosting)
            // give literals utf8mb4_unicode_ci but MariaDB gives bound parameters utf8mb4_general_ci, and comparing a
            // parameter with a literal then fails with error 1267 "Illegal mix of collations". SET NAMES sets both.
            self::$pdo->exec('SET NAMES utf8mb4 COLLATE ' . self::COLLATION);
            // Align MySQL's session timezone with PHP's so NOW() == date() (scheduled
            // publishing & "last 7 days" windows) regardless of the DB server's system zone.
            self::$pdo->exec("SET time_zone = '" . (new \DateTime('now'))->format('P') . "'");
        } catch (PDOException $e) {
            // Never leak credentials/SQL to the visitor.
            error_log('[TOP] DB connection failed: ' . $e->getMessage());
            if (PHP_SAPI === 'cli') {
                fwrite(STDERR, "Database connection failed.\n");
                exit(1);
            }
            ErrorPages::unavailable();   // 503 + Retry-After, served without the database
        }

        return self::$pdo;
    }

    /**
     * Long jobs (cron, large sitemaps): reopen the connection when the server dropped it
     * ("MySQL server has gone away"). Returns true when a reconnect happened.
     */
    public static function reconnectIfGone(): bool
    {
        if (!self::$pdo instanceof PDO || self::$cfg === []) {
            return false;
        }
        try {
            self::$pdo->query('SELECT 1');
            return false;
        } catch (\Throwable) {
            self::$pdo = null;
            self::connect(self::$cfg);
            return true;
        }
    }

    public static function pdo(): PDO
    {
        if (!self::$pdo instanceof PDO) {
            throw new RuntimeException('Database not initialised — call Database::connect() first.');
        }
        return self::$pdo;
    }

    /** Run a prepared statement and return all rows. */
    public static function select(string $sql, array $params = []): array
    {
        return self::run($sql, $params)->fetchAll();
    }

    /** Run a prepared statement and return the first row (or null). */
    public static function selectOne(string $sql, array $params = []): ?array
    {
        $row = self::run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    /** Fetch a single scalar column from the first row. */
    public static function scalar(string $sql, array $params = []): mixed
    {
        return self::run($sql, $params)->fetchColumn();
    }

    /** Run an INSERT/UPDATE/DELETE and return affected row count. */
    public static function execute(string $sql, array $params = []): int
    {
        return self::run($sql, $params)->rowCount();
    }

    public static function lastInsertId(): int
    {
        return (int) self::pdo()->lastInsertId();
    }

    private static function run(string $sql, array $params): PDOStatement
    {
        $stmt = self::pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }
}
