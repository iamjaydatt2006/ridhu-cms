<?php

declare(strict_types=1);

namespace App;

use PDO;
use Throwable;

/**
 * MySQL / MariaDB differences in one place. One Ridhu CMS release runs on both: the schema (database/install.sql,
 * the migrations, the CREATE TABLE statements in src/) uses only syntax and types both servers share (InnoDB,
 * utf8mb4 / utf8mb4_unicode_ci, plain column types, no JSON column type, no generated columns, no engine-specific
 * options). Where a server writes something else into its own SHOW CREATE TABLE output, or a dump from one server
 * meets the other, the difference is handled here, explicitly and with a note for every change, never by skipping.
 *
 * Standalone (PDO only): used by the installer, the backup restore and tools/db-migrate.php before the CMS is running.
 *
 * Support policy
 *   supported    MySQL 8.0 or newer, MariaDB 10.6 or newer (newer major versions included)
 *   untested     MySQL 5.7 and MariaDB 10.4 / 10.5: still accepted (the schema works), not part of the test matrix
 *   refused      anything older
 */
final class DbCompat
{
    public const SUPPORTED = ['mysql' => '8.0', 'mariadb' => '10.6'];
    public const MINIMUM   = ['mysql' => '5.7', 'mariadb' => '10.4'];

    /**
     * @return array{engine:string,version:string,number:string,level:string,note:string}
     *         level: supported | untested | refused
     */
    public static function parseVersion(string $raw): array
    {
        $raw = (string) preg_replace('/^5\.5\.5-/', '', trim($raw));          // MariaDB behind a MySQL-compatible handshake
        $engine = stripos($raw, 'mariadb') !== false ? 'mariadb' : 'mysql';
        $num = preg_match('/^(\d+\.\d+(?:\.\d+)?)/', $raw, $m) ? $m[1] : '0';
        $name = $engine === 'mariadb' ? 'MariaDB' : 'MySQL';
        if (version_compare($num, self::SUPPORTED[$engine], '>=')) {
            return ['engine' => $engine, 'version' => $raw, 'number' => $num, 'level' => 'supported', 'note' => ''];
        }
        if (version_compare($num, self::MINIMUM[$engine], '>=')) {
            return ['engine' => $engine, 'version' => $raw, 'number' => $num, 'level' => 'untested',
                'note' => $name . ' ' . $num . ' works but is not tested; ' . $name . ' ' . self::SUPPORTED[$engine] . ' or newer is supported.'];
        }
        return ['engine' => $engine, 'version' => $raw, 'number' => $num, 'level' => 'refused',
            'note' => $name . ' ' . $num . ' is too old; Ridhu CMS needs ' . $name . ' ' . self::MINIMUM[$engine] . ' or newer (' . self::SUPPORTED[$engine] . '+ recommended).'];
    }

    /** @return array{engine:string,version:string,number:string,level:string,note:string} */
    public static function server(PDO $pdo): array
    {
        return self::parseVersion((string) $pdo->query('SELECT VERSION()')->fetchColumn());
    }

    /** @return array<string,true> collations the server knows */
    public static function collations(PDO $pdo): array
    {
        $out = [];
        foreach ($pdo->query('SHOW COLLATION')->fetchAll(PDO::FETCH_NUM) as $r) {
            $out[strtolower((string) $r[0])] = true;
        }
        return $out;
    }

    /**
     * A collation the target server has, standing in for one it lacks (utf8mb4_0900_ai_ci exists only on MySQL 8,
     * utf8mb4_uca1400_ai_ci only on MariaDB 11.4+). Ridhu CMS tables use utf8mb4_unicode_ci, which both have.
     *
     * @param array<string,true> $available
     */
    public static function mapCollation(string $collation, array $available): ?string
    {
        $c = strtolower($collation);
        if (isset($available[$c])) {
            return $c;
        }
        if (!preg_match('/^(utf8mb4|utf8mb3|utf8)_/', $c, $m)) {
            return null;
        }
        $cs = $m[1];
        $want = match (true) {
            str_ends_with($c, '_bin') => $cs . '_bin',
            str_contains($c, '_cs') || str_contains($c, '_as_cs') => $cs . '_bin',   // case-sensitive: the closest ordering both servers have
            default => $cs . '_unicode_ci',
        };
        return isset($available[$want]) ? $want : null;
    }

    /**
     * Rewrite one SHOW CREATE TABLE statement (from either server) for the target server.
     *
     * @param array{engine:string,collations:array<string,true>} $target
     * @param list<string> $notes receives one line for every change made (nothing is changed silently)
     * @return string|null the statement, or null when it cannot be made to work (the reason is in $notes)
     */
    public static function adaptDdl(string $ddl, array $target, array &$notes): ?string
    {
        $table = preg_match('/^CREATE TABLE `((?:[^`]|``)+)`/', $ddl, $m) ? $m[1] : '?';
        $note = static function (string $s) use (&$notes, $table): void {
            $notes[] = $table . ': ' . $s;
        };

        // executable comments written for the other server
        if ($target['engine'] === 'mariadb') {
            // MySQL 8 writes e.g. /*!80016 DEFAULT ENCRYPTION='N' */ and index /*!80000 INVISIBLE */; MariaDB would run them
            $ddl = (string) preg_replace_callback('~/\*!(8\d{4}|9\d{4})\s+(.*?)\*/~s', static function (array $x) use ($note): string {
                $note('removed the MySQL-only clause "' . trim($x[2]) . '"');
                return '';
            }, $ddl);
            $ddl = (string) preg_replace_callback('/\s+(ENGINE_ATTRIBUTE|SECONDARY_ENGINE_ATTRIBUTE|SECONDARY_ENGINE|AUTOEXTEND_SIZE)\s*=?\s*(?:\'[^\']*\'|\w+)/i', static function (array $x) use ($note): string {
                $note('removed the MySQL-only option ' . $x[1]);
                return '';
            }, $ddl);
        } else {
            $ddl = (string) preg_replace_callback('/\s+(PAGE_CHECKSUM|TRANSACTIONAL)\s*=\s*\w+/i', static function (array $x) use ($note): string {
                $note('removed the MariaDB-only option ' . $x[1]);
                return '';
            }, $ddl);
            $ddl = (string) preg_replace_callback('/\s+ROW_FORMAT\s*=\s*(PAGE|TOKUDB\w*)/i', static function (array $x) use ($note): string {
                $note('removed the MariaDB-only ROW_FORMAT=' . $x[1]);
                return '';
            }, $ddl);
            if (preg_match('/\bWITH SYSTEM VERSIONING\b|\bPERIOD FOR\b/i', $ddl)) {
                $note('uses system-versioned or period tables, which MySQL does not have');
                return null;
            }
        }

        // storage engine: the CMS schema is InnoDB (foreign keys, transactions); other engines are converted, loudly
        $ddl = (string) preg_replace_callback('/\bENGINE\s*=\s*(\w+)/i', static function (array $x) use ($note): string {
            if (strtolower($x[1]) === 'innodb') {
                return $x[0];
            }
            $note('storage engine ' . $x[1] . ' converted to InnoDB');
            return 'ENGINE=InnoDB';
        }, $ddl);

        // collations the target does not have
        $failed = false;
        $ddl = (string) preg_replace_callback('/\bCOLLATE(\s*=?\s*)([A-Za-z0-9_]+)/', static function (array $x) use ($target, $note, &$failed): string {
            $to = self::mapCollation($x[2], $target['collations']);
            if ($to === null) {
                $note('collation ' . $x[2] . ' does not exist on the target server and has no safe replacement');
                $failed = true;
                return $x[0];
            }
            if ($to !== strtolower($x[2])) {
                $note('collation ' . $x[2] . ' replaced by ' . $to);
            }
            return 'COLLATE' . $x[1] . $to;
        }, $ddl);
        if ($failed) {
            return null;
        }
        return trim($ddl);
    }

    /** DEFINER and SQL SECURITY clauses refer to accounts of the source server; the importing account owns the object. */
    public static function stripDefiner(string $sql, array &$notes, string $what): string
    {
        $out = (string) preg_replace('/\bDEFINER\s*=\s*(?:`[^`]*`|\'[^\']*\'|[^\s@]+)@(?:`[^`]*`|\'[^\']*\'|[^\s]+)/i', '', $sql);
        $out = (string) preg_replace('/\bSQL SECURITY (DEFINER|INVOKER)\b/i', '', $out);
        $out = (string) preg_replace('/\bALGORITHM\s*=\s*\w+/i', '', $out);
        if ($out !== $sql) {
            $notes[] = $what . ': definer, algorithm and SQL SECURITY clauses removed (the importing account owns it)';
        }
        return (string) preg_replace('/[ \t]{2,}/', ' ', $out);
    }

    /**
     * Character sets and collations of the connection, the database, and the tables and text columns of $tables
     * (Ridhu CMS tables), compared with the CMS's collation. Read-only.
     *
     * Mixed collations matter where two of them meet in one comparison: a column against a column of another
     * collation (JOIN, IN (subquery)), or a bound parameter against a string literal when the session hands them
     * different collations. A column against a parameter or literal is always safe (the column's collation wins).
     *
     * @param list<string> $tables
     * @return array{collation:string,connection:array<string,string>,database:string,param_probe:string,tables:list<array{0:string,1:string}>,columns:list<array{0:string,1:string,2:string}>,ok:bool}
     */
    public static function collationReport(PDO $pdo, array $tables, string $want = 'utf8mb4_unicode_ci'): array
    {
        $v = $pdo->query('SELECT @@character_set_client, @@character_set_connection, @@collation_connection, @@character_set_results, @@collation_database')->fetch(PDO::FETCH_NUM);
        $probe = 'ok';
        try {
            $st = $pdo->prepare("SELECT (? <> '')");
            $st->execute(['x']);
            $st->closeCursor();
        } catch (Throwable $e) {
            $probe = mb_substr($e->getMessage(), 0, 200);
        }
        $in = $tables === [] ? "''" : implode(',', array_map([$pdo, 'quote'], $tables));
        $tbl = array_map(static fn (array $r): array => [(string) $r[0], (string) $r[1]], $pdo->query(
            "SELECT TABLE_NAME, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'
              AND TABLE_NAME IN ($in) AND TABLE_COLLATION <> " . $pdo->quote($want) . ' ORDER BY TABLE_NAME')->fetchAll(PDO::FETCH_NUM));
        $col = array_map(static fn (array $r): array => [(string) $r[0], (string) $r[1], (string) $r[2]], $pdo->query(
            "SELECT TABLE_NAME, COLUMN_NAME, COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ($in)
              AND COLLATION_NAME IS NOT NULL AND COLLATION_NAME NOT IN (" . $pdo->quote($want) . ", 'utf8mb4_bin') ORDER BY TABLE_NAME, ORDINAL_POSITION")->fetchAll(PDO::FETCH_NUM));
        return ['collation' => $want,
            'connection' => ['client' => (string) $v[0], 'connection' => (string) $v[1], 'collation' => (string) $v[2], 'results' => (string) $v[3]],
            'database' => (string) $v[4], 'param_probe' => $probe, 'tables' => $tbl, 'columns' => $col,
            'ok' => $probe === 'ok' && (string) $v[2] === $want && $tbl === [] && $col === []];
    }

    /**
     * $ddl (a CREATE TABLE of a Ridhu CMS table) with the CMS collation $want: any other utf8mb4 collation (MySQL 8's
     * utf8mb4_0900_ai_ci, MariaDB's uca1400, a host's general_ci) becomes $want, and a utf8mb4 table without a
     * collation gets it, so a restore or an import never leaves tables that compare with "Illegal mix of
     * collations". utf8mb4_bin stays (binary on purpose); other character sets are not touched.
     */
    public static function normalizeCollation(string $ddl, string $want, array &$notes): string
    {
        $table = preg_match('/^CREATE TABLE `((?:[^`]|``)+)`/', $ddl, $m) ? $m[1] : '?';
        $changed = [];
        $ddl = (string) preg_replace_callback('/\b(COLLATE\s*=?\s*)(utf8mb4_[A-Za-z0-9_]+)\b/', static function (array $x) use ($want, &$changed): string {
            if ($x[2] === $want || $x[2] === 'utf8mb4_bin') {
                return $x[0];
            }
            $changed[$x[2]] = true;
            return $x[1] . $want;
        }, $ddl);
        $end = strrpos($ddl, ')');
        if ($end !== false) {
            $opts = substr($ddl, $end + 1);
            if (preg_match('/\b(?:DEFAULT\s+)?(?:CHARSET|CHARACTER\s+SET)\s*=?\s*utf8mb4\b/i', $opts) && !preg_match('/\bCOLLATE\b/i', $opts)) {
                $ddl = substr($ddl, 0, $end + 1) . rtrim($opts) . ' COLLATE=' . $want;
                $changed['(server default)'] = true;
            }
        }
        if ($changed !== []) {
            $notes[] = $table . ': ' . implode(', ', array_keys($changed)) . ' → ' . $want;
        }
        return $ddl;
    }

    /**
     * Convert $tables to utf8mb4 / $want, one ALTER TABLE … CONVERT TO each (InnoDB applies it completely or not at all;
     * rows, keys and column types stay). A table whose row count changes, or that cannot be converted (a unique key
     * that would become a duplicate), is reported and left as it was.
     * @param list<string> $tables
     * @return array{converted:list<string>,failed:array<string,string>}
     */
    public static function convertCollation(PDO $pdo, array $tables, string $want): array
    {
        $out = ['converted' => [], 'failed' => []];
        foreach ($tables as $t) {
            if (!preg_match('/^[A-Za-z0-9_]+$/', $t)) {
                $out['failed'][$t] = 'unexpected table name';
                continue;
            }
            try {
                $before = (int) $pdo->query('SELECT COUNT(*) FROM `' . $t . '`')->fetchColumn();
                $pdo->exec('ALTER TABLE `' . $t . '` CONVERT TO CHARACTER SET utf8mb4 COLLATE ' . $want);
                $after = (int) $pdo->query('SELECT COUNT(*) FROM `' . $t . '`')->fetchColumn();
                if ($after !== $before) {
                    $out['failed'][$t] = "row count changed ($before → $after)";
                    continue;
                }
                $out['converted'][] = $t;
            } catch (Throwable $e) {
                $out['failed'][$t] = mb_substr($e->getMessage(), 0, 200);
            }
        }
        return $out;
    }

    /** Session settings that make a copy exact: UTC (TIMESTAMP columns), zero values kept, truncation is an error. */
    public static function prepareSession(PDO $pdo): void
    {
        $pdo->exec("SET time_zone = '+00:00'");
        $pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_AUTO_VALUE_ON_ZERO,ALLOW_INVALID_DATES'");
        $pdo->exec('SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci');
        try {
            $pdo->exec('SET SESSION information_schema_stats_expiry = 0');   // MySQL 8 caches table statistics; MariaDB has no such variable
        } catch (Throwable) {
        }
    }
}
