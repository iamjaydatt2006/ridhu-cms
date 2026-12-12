<?php

declare(strict_types=1);

namespace App\Backup;

use App\Database;
use App\DbCompat;
use PDO;

/**
 * Database export and staged import.
 *
 * Export: a dedicated connection opens START TRANSACTION WITH CONSISTENT SNAPSHOT (InnoDB), so every table is read at
 * the same instant while the site keeps working; rows are streamed (unbuffered) and written in batches, so memory does
 * not grow with the database. Format (one statement per line, values quoted by PDO, so no raw newlines):
 *
 *   -- ridhu-cms-dump 1
 *   -- table `articles` rows 70
 *   CREATE TABLE `articles` (...);
 *   INSERT INTO `articles` (`id`,`title`,...) VALUES (...),(...);
 *   -- end 45 tables
 *
 * Import: into staging tables (`_rs_<name>`) without their foreign keys; the keys are returned so the restore can add
 * them, with their original names, after the atomic swap.
 */
final class DatabaseDump
{
    public const FORMAT = 1;
    public const STAGE = '_rs_';
    public const OLD = '_old_';
    /** isolated test restore of a verification (never renamed into place, always dropped) */
    public const TEST = '_vt_';
    private const BATCH_BYTES = 1048576;

    private static function connect(bool $buffered): PDO
    {
        $c = (array) config('db', []);
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $c['host'] ?? '127.0.0.1', (int) ($c['port'] ?? 3306), $c['name'] ?? '', $c['charset'] ?? 'utf8mb4');
        $pdo = new PDO($dsn, (string) ($c['user'] ?? ''), (string) ($c['pass'] ?? ''), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_NUM,
            PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => $buffered, PDO::ATTR_EMULATE_PREPARES => true,
            PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,      // one statement per exec(): a dump line can never chain a second one
        ]);
        $pdo->exec('SET NAMES utf8mb4 COLLATE ' . Database::COLLATION);   // as the site's own connection
        return $pdo;
    }

    /** @return array{engine:string,version:string} */
    public static function server(): array
    {
        $v = (string) Database::scalar('SELECT VERSION()');
        return ['engine' => stripos($v, 'mariadb') !== false ? 'MariaDB' : 'MySQL', 'version' => $v];
    }

    /** Size of the CMS tables in bytes (data + indexes, as reported by the server). */
    public static function size(): int
    {
        $t = Catalog::tables();
        if ($t === []) {
            return 0;
        }
        try { Database::pdo()->exec('SET SESSION information_schema_stats_expiry = 0'); } catch (\Throwable) {}   // MySQL 8 caches sizes for 24 h
        $in = implode(',', array_map(static fn ($n) => Database::pdo()->quote($n), $t));
        return (int) Database::scalar("SELECT COALESCE(SUM(data_length + index_length), 0) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ($in)");
    }

    /**
     * @param callable(string,int,int):void|null $tick (table, tables done, total tables)
     * @return array{tables:array<string,int>,bytes:int,sha256:string}
     */
    /** @param callable(PDO):array|null $inSnapshot run inside the same consistent snapshot (facts about the content) */
    public static function export(string $file, ?callable $tick = null, array $withhold = [], ?callable $inSnapshot = null): array
    {
        $withhold = array_fill_keys($withhold, true);              // settings rows written with an empty value (secrets)
        $tables = Catalog::tables();
        $out = fopen($file, 'xb');
        if ($out === false) {
            throw new BackupException('The database export file could not be created.');
        }
        $pdo = self::connect(true);
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');   // one point in time for every table
        // a failed write (disk full, quota) stops the export instead of producing a short file that looks complete;
        // the shared write loop (Infrastructure\Fs via Archive::writeAll): a short write is retried,
        // a genuine failure stops the export instead of producing a short file that looks complete
        $put = static function (string $x) use ($out): void {
            if (!\App\Infrastructure\Fs::writeAll($out, $x)) {
                throw new BackupException('Writing the database export failed (the disk is full or over its quota).');
            }
        };
        $counts = [];
        $hashes = [];
        try {
            $put("-- ridhu-cms-dump " . self::FORMAT . "\n-- server " . str_replace("\n", ' ', (string) $pdo->query('SELECT VERSION()')->fetchColumn()) . "\n");
            foreach ($tables as $i => $t) {
                if ($tick !== null) { $tick($t, $i, count($tables)); }
                $q = '`' . str_replace('`', '``', $t) . '`';
                $ddl = (string) $pdo->query("SHOW CREATE TABLE $q")->fetch()[1];
                $rows = (int) $pdo->query("SELECT COUNT(*) FROM $q")->fetchColumn();
                $cols = array_map(static fn ($r) => (string) $r[0], $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = " . $pdo->quote($t) . " AND (extra IS NULL OR extra NOT REGEXP '(VIRTUAL|STORED|PERSISTENT) GENERATED') ORDER BY ordinal_position")->fetchAll());
                $counts[$t] = $rows;
                $put("-- table $q rows $rows\n" . str_replace(["\r\n", "\n", "\r"], ' ', $ddl) . ";\n");
                $h = hash_init('sha256');
                if ($rows === 0) {
                    $hashes[$t] = hash_final($h);
                    continue;
                }
                $colList = '(' . implode(',', array_map(static fn ($c) => '`' . str_replace('`', '``', $c) . '`', $cols)) . ')';
                $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
                $st = $pdo->query('SELECT ' . implode(',', array_map(static fn ($c) => '`' . str_replace('`', '``', $c) . '`', $cols)) . " FROM $q" . self::orderBy($pdo, $t));
                $buf = '';
                $seen = 0;
                $quote = static function ($v) use ($pdo): string {
                    if ($v === null) { return 'NULL'; }
                    if (is_int($v) || is_float($v)) { return (string) $v; }
                    return $pdo->quote((string) $v);
                };
                $keyCol = $t === 'settings' && $withhold !== [] ? array_search('setting_key', $cols, true) : false;
                $valCol = $keyCol !== false ? array_search('setting_value', $cols, true) : false;
                while (($r = $st->fetch()) !== false) {
                    if ($keyCol !== false && $valCol !== false && isset($withhold[(string) $r[$keyCol]])) {
                        $r[$valCol] = '';                         // the row stays (same row count), its secret value does not
                    }
                    $tuple = '(' . implode(',', array_map($quote, $r)) . ')';
                    hash_update($h, $tuple . "\n");
                    $buf .= ($buf === '' ? '' : ',') . $tuple;
                    $seen++;
                    if (strlen($buf) >= self::BATCH_BYTES) {
                        $put("INSERT INTO $q $colList VALUES $buf;\n");
                        $buf = '';
                    }
                }
                if ($buf !== '') {
                    $put("INSERT INTO $q $colList VALUES $buf;\n");
                }
                $st->closeCursor();
                $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
                if ($seen !== $rows) {
                    throw new BackupException("Table $t changed size inside the snapshot ($seen of $rows rows read).");
                }
                $hashes[$t] = hash_final($h);
            }
            $put('-- end ' . count($tables) . " tables\n");
            $facts = $inSnapshot !== null ? $inSnapshot($pdo) : [];
            $pdo->exec('COMMIT');
        } catch (\Throwable $e) {
            $pdo->exec('ROLLBACK');
            fclose($out);
            @unlink($file);
            throw $e instanceof BackupException ? $e : new BackupException('The database export failed: ' . $e->getMessage());
        }
        fclose($out);
        return ['tables' => $counts, 'bytes' => (int) filesize($file), 'sha256' => (string) hash_file('sha256', $file), 'table_sha256' => $hashes, 'facts' => $facts];
    }

    /** ORDER BY the primary key (the clustered order InnoDB reads anyway), so a table's content hash is repeatable. */
    private static function orderBy(PDO $pdo, string $table): string
    {
        $st = $pdo->prepare("SELECT column_name FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = 'PRIMARY' ORDER BY seq_in_index");
        $st->execute([$table]);
        $pk = $st->fetchAll(PDO::FETCH_COLUMN);
        return $pk === [] ? '' : ' ORDER BY ' . implode(',', array_map(static fn ($c) => '`' . str_replace('`', '``', (string) $c) . '`', $pk));
    }

    /**
     * SHA-256 of a live table's rows exactly as export() hashes them (same connection settings, columns, order and
     * quoting): equal to the backup's value when the restored table holds the same data.
     */
    public static function tableHash(string $table): string
    {
        static $pdo = null;
        $pdo ??= self::connect(true);
        $q = '`' . str_replace('`', '``', $table) . '`';
        $cols = array_map(static fn ($r) => (string) $r[0], $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = " . $pdo->quote($table) . " AND (extra IS NULL OR extra NOT REGEXP '(VIRTUAL|STORED|PERSISTENT) GENERATED') ORDER BY ordinal_position")->fetchAll());
        $h = hash_init('sha256');
        if ($cols === []) {
            return hash_final($h);
        }
        $quote = static function ($v) use ($pdo): string {
            if ($v === null) { return 'NULL'; }
            if (is_int($v) || is_float($v)) { return (string) $v; }
            return $pdo->quote((string) $v);
        };
        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        $st = $pdo->query('SELECT ' . implode(',', array_map(static fn ($c) => '`' . str_replace('`', '``', $c) . '`', $cols)) . " FROM $q" . self::orderBy($pdo, $table));
        while (($r = $st->fetch()) !== false) {
            hash_update($h, '(' . implode(',', array_map($quote, $r)) . ")\n");
        }
        $st->closeCursor();
        return hash_final($h);
    }

    /**
     * Load a dump into staging tables (_rs_<name>). Each statement is checked against the dump format first: only
     * CREATE TABLE and INSERT INTO for the tables listed in the manifest are executed, nothing else.
     * @param list<string> $expected table names from the manifest
     * @param callable(string,int):void|null $tick
     * @return array{rows:array<string,int>,fks:array<string,list<string>>} foreign keys per table, to add after the swap
     */
    public static function importToStaging(string $file, array $expected, ?callable $tick = null, string $prefix = self::STAGE): array
    {
        if (!in_array($prefix, [self::STAGE, self::TEST], true)) {
            throw new BackupException('Unknown staging prefix.');
        }
        $in = fopen($file, 'rb');
        if ($in === false) {
            throw new BackupException('The database file of the backup cannot be read.');
        }
        $pdo = self::connect(true);
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $pdo->exec("SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'");
        $allowed = array_fill_keys($expected, true);
        self::dropPrefixed($prefix, $pdo);
        $fks = [];
        $declared = [];
        $line = 0;
        $first = fgets($in);
        if ($first === false || !str_starts_with($first, '-- ridhu-cms-dump ')) {
            fclose($in);
            throw new BackupException('The database file is not a Ridhu CMS dump.');
        }
        if ((int) substr($first, 18) > self::FORMAT) {
            fclose($in);
            throw new BackupException('The database dump uses a newer format than this CMS supports.');
        }
        $ended = null;
        try {
            while (($l = fgets($in)) !== false) {
                $line++;
                $l = rtrim($l, "\r\n");
                if ($l === '' ) { continue; }
                if ($ended !== null) {
                    throw new BackupException("The database file has content after its end marker (line $line).");
                }
                if (str_starts_with($l, '-- ')) {
                    if (preg_match('/^-- end (\d+) tables$/', $l, $em)) { $ended = (int) $em[1]; }
                    continue;
                }
                if (!str_ends_with($l, ';')) {
                    throw new BackupException("The database file is damaged (line $line is incomplete).");
                }
                if (preg_match('/^CREATE TABLE `((?:[^`]|``)+)` \(/', $l, $m)) {
                    $t = str_replace('``', '`', $m[1]);
                    if (!isset($allowed[$t]) || isset($declared[$t])) {
                        throw new BackupException("The database file contains an unexpected table definition ($t).");
                    }
                    if (!self::safeDdl($l)) {
                        throw new BackupException("The table definition of $t contains clauses that are not allowed (line $line).");
                    }
                    $declared[$t] = true;
                    // keep the foreign keys aside (constraint names are unique per database), create the staging table without them
                    $fks[$t] = [];
                    $ddl = (string) preg_replace_callback('/,\s*(CONSTRAINT `[^`]+` FOREIGN KEY \([^)]*\) REFERENCES `[^`]+` \([^)]*\)(?: ON (?:DELETE|UPDATE) (?:CASCADE|SET NULL|SET DEFAULT|RESTRICT|NO ACTION))*)/',
                        static function ($mm) use (&$fks, $t): string { $fks[$t][] = $mm[1]; return ''; }, $l);
                    if (preg_match('/\bFOREIGN KEY\b/i', $ddl)) {
                        throw new BackupException("A foreign key of table $t could not be read.");
                    }
                    $ddl = '`' . str_replace('`', '``', $prefix . $t) . '`' . substr($ddl, strlen($m[0]) - 2);   // keeps ' (' and the column list
                    // a dump from the other kind of server (MySQL <-> MariaDB): collations, options and engines the target lacks are converted
                    $target ??= ['engine' => DbCompat::server($pdo)['engine'], 'collations' => DbCompat::collations($pdo)];
                    $notes = [];
                    $adapted = DbCompat::adaptDdl('CREATE TABLE ' . $ddl, $target, $notes);
                    if ($adapted === null) {
                        throw new BackupException("The table definition of $t cannot be used on this database server (" . implode('; ', $notes) . ').');
                    }
                    // the CMS's own tables always get its collation (a dump from MySQL 8 carries utf8mb4_0900_ai_ci)
                    if (in_array($t, Catalog::tables(), true)) {
                        $adapted = DbCompat::normalizeCollation($adapted, \App\Database::COLLATION, $notes);
                    }
                    $pdo->exec($adapted);
                    if ($tick !== null) { $tick($t, count($declared)); }
                } elseif (preg_match('/^INSERT INTO `((?:[^`]|``)+)` \(/', $l, $m)) {
                    $t = str_replace('``', '`', $m[1]);
                    if (!isset($declared[$t])) {
                        throw new BackupException("The database file inserts into an undeclared table ($t).");
                    }
                    if (!self::literalValues($l, strlen($m[0]) - 1)) {
                        throw new BackupException("Line $line of the database file contains something other than plain values.");
                    }
                    $pdo->exec('INSERT INTO `' . str_replace('`', '``', $prefix . $t) . '` ' . substr($l, strlen($m[0]) - 1));
                } else {
                    throw new BackupException("The database file contains a statement that is not allowed (line $line).");
                }
            }
        } catch (\PDOException $e) {
            fclose($in);
            throw new BackupException('Importing the database failed at line ' . $line . ': ' . mb_substr($e->getMessage(), 0, 240));
        }
        fclose($in);
        if ($ended === null) {
            throw new BackupException('The database file is truncated (its end marker is missing).');
        }
        if ($ended !== count($declared)) {
            throw new BackupException("The database file's end marker counts $ended tables, but it defines " . count($declared) . '.');
        }
        $missing = array_diff($expected, array_keys($declared));
        if ($missing !== []) {
            throw new BackupException('The database file lacks tables listed in the manifest: ' . implode(', ', $missing) . '.');
        }
        $rows = [];
        foreach (array_keys($declared) as $t) {
            $rows[$t] = (int) $pdo->query('SELECT COUNT(*) FROM `' . str_replace('`', '``', $prefix . $t) . '`')->fetchColumn();
        }
        return ['rows' => $rows, 'fks' => $fks];
    }

    /**
     * Read the whole dump without executing anything: header, one statement per line, only CREATE TABLE / INSERT for
     * the expected tables, plain literal values, row counts in the "-- table … rows N" lines, end marker.
     * @param list<string> $expected
     * @return array{tables:array<string,int>,lines:int}
     */
    public static function check(string $file, array $expected): array
    {
        $in = @fopen($file, 'rb');
        if ($in === false) {
            throw new BackupException('The database file of the backup cannot be read.');
        }
        $first = fgets($in);
        if ($first === false || !str_starts_with($first, '-- ridhu-cms-dump ')) {
            fclose($in);
            throw new BackupException('The database file is not a Ridhu CMS dump.');
        }
        if ((int) substr($first, 18) > self::FORMAT) {
            fclose($in);
            throw new BackupException('The database dump uses a newer format than this CMS supports.');
        }
        $allowed = array_fill_keys($expected, true);
        $declared = [];
        $headerRows = [];
        $line = 1;
        $ended = null;
        while (($l = fgets($in)) !== false) {
            $line++;
            $l = rtrim($l, "\r\n");
            if ($l === '') { continue; }
            if ($ended !== null) { fclose($in); throw new BackupException("The database file has content after its end marker (line $line)."); }
            if (str_starts_with($l, '-- ')) {
                if (preg_match('/^-- end (\d+) tables$/', $l, $em)) { $ended = (int) $em[1]; }
                elseif (preg_match('/^-- table `((?:[^`]|``)+)` rows (\d+)$/', $l, $hm)) { $headerRows[str_replace('``', '`', $hm[1])] = (int) $hm[2]; }
                continue;
            }
            if (!str_ends_with($l, ';')) { fclose($in); throw new BackupException("The database file is damaged (line $line is incomplete)."); }
            if (preg_match('/^CREATE TABLE `((?:[^`]|``)+)` \(/', $l, $m)) {
                $t = str_replace('``', '`', $m[1]);
                if (!isset($allowed[$t]) || isset($declared[$t])) { fclose($in); throw new BackupException("The database file contains an unexpected table definition ($t)."); }
                if (!self::safeDdl($l)) { fclose($in); throw new BackupException("The table definition of $t contains clauses that are not allowed (line $line)."); }
                $declared[$t] = true;
            } elseif (preg_match('/^INSERT INTO `((?:[^`]|``)+)` \(/', $l, $m)) {
                $t = str_replace('``', '`', $m[1]);
                if (!isset($declared[$t])) { fclose($in); throw new BackupException("The database file inserts into an undeclared table ($t)."); }
                if (!self::literalValues($l, strlen($m[0]) - 1)) { fclose($in); throw new BackupException("Line $line of the database file contains something other than plain values."); }
            } else {
                fclose($in);
                throw new BackupException("The database file contains a statement that is not allowed (line $line).");
            }
        }
        fclose($in);
        if ($ended === null) { throw new BackupException('The database file is truncated (its end marker is missing).'); }
        if ($ended !== count($declared)) { throw new BackupException("The database file's end marker counts $ended tables, but it defines " . count($declared) . '.'); }
        $missing = array_diff($expected, array_keys($declared));
        if ($missing !== []) { throw new BackupException('The database file lacks tables listed in the manifest: ' . implode(', ', $missing) . '.'); }
        return ['tables' => $headerRows, 'lines' => $line];
    }

    /** String literals as MySQL writes them ('…' with backslash or doubled-quote escapes), matched without backtracking. */
    private const STRING_LITERAL = "/'(?:[^'\\\\]++|\\\\.|'')*+'/s";

    /**
     * A CREATE TABLE from SHOW CREATE TABLE: no SELECT (CREATE … AS SELECT), no DATA/INDEX DIRECTORY, no TABLESPACE,
     * no partitioning by expression. Checked with string literals (comments, defaults) removed.
     */
    private static function safeDdl(string $l): bool
    {
        $bare = preg_replace(self::STRING_LITERAL, "''", $l);
        if (!is_string($bare) || preg_match('/\b(SELECT|DIRECTORY|TABLESPACE|PARTITION|UNION|LIKE|CONNECTION)\b|;./i', $bare)) {
            return false;
        }
        return !preg_match('/\bENGINE\s*=\s*(\w+)/i', $bare, $e) || in_array(strtolower($e[1]), ['innodb', 'myisam', 'aria', 'memory'], true);
    }

    /** INSERT … (columns) VALUES (…),(…); with nothing but literals (strings, numbers, NULL, hex) in the tuples. */
    private static function literalValues(string $l, int $colStart): bool
    {
        $close = strpos($l, ') VALUES (', $colStart);
        if ($close === false || !preg_match('/^\((?:`(?:[^`]|``)+`,?)+$/', substr($l, $colStart, $close - $colStart))) {
            return false;
        }
        $vals = preg_replace(self::STRING_LITERAL, 'S', substr($l, $close + 9));
        if (!is_string($vals)) {
            return false;                                 // too complex to check: refuse (fails closed)
        }
        $rest = preg_replace('/\bNULL\b|0x[0-9a-fA-F]++|-?\d++(?:\.\d++)?(?:[eE][+-]?\d++)?|S/', '', $vals);
        return is_string($rest) && preg_match('/^[(),\s]*;$/', $rest) === 1;
    }

    /** Drop leftover staging or old tables with a prefix. */
    public static function dropPrefixed(string $prefix, ?PDO $pdo = null): void
    {
        $pdo ??= Database::pdo();
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $like = str_replace('_', '\\_', $prefix) . '%';
        foreach ($pdo->query('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE ' . $pdo->quote($like))->fetchAll(PDO::FETCH_COLUMN) as $t) {
            $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '``', (string) $t) . '`');
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    }

    /** Foreign keys of a live table as "CONSTRAINT `name` FOREIGN KEY ..." clauses, plus their names. @return list<array{name:string,sql:string}> */
    public static function foreignKeys(string $table): array
    {
        $ddl = (string) (Database::pdo()->query('SHOW CREATE TABLE `' . str_replace('`', '``', $table) . '`')->fetch(PDO::FETCH_NUM)[1] ?? '');
        $out = [];
        if (preg_match_all('/CONSTRAINT `([^`]+)` FOREIGN KEY \([^)]*\) REFERENCES `[^`]+` \([^)]*\)(?: ON (?:DELETE|UPDATE) (?:CASCADE|SET NULL|SET DEFAULT|RESTRICT|NO ACTION))*/', $ddl, $m, PREG_SET_ORDER)) {
            foreach ($m as $x) { $out[] = ['name' => $x[1], 'sql' => $x[0]]; }
        }
        return $out;
    }
}
