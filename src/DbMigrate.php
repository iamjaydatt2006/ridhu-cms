<?php

declare(strict_types=1);

namespace App;

use PDO;
use Throwable;

/**
 * Database export, import and migration between MySQL and MariaDB servers (either direction, same engine too).
 * Standalone (PDO only): works before the CMS is configured and on any host. Used by tools/db-migrate.php.
 *
 * The dump format ("ridhu-db-dump 2") is plain SQL, one statement per line (table definitions span lines):
 *
 *   -- ridhu-db-dump 2
 *   -- meta {…}                 source server, character set, tables with columns, indexes, foreign keys, counts
 *   -- table `articles`
 *   CREATE TABLE `articles` (…)           (foreign keys removed; they come back at the end, under their own names)
 *   INSERT INTO `articles` (`id`,…) VALUES (…),(…);
 *   -- verify {"t":"articles","rows":70,"hash":"…"}
 *   ALTER TABLE `articles` ADD CONSTRAINT … FOREIGN KEY …;
 *   -- begin-object view|trigger|routine NAME … -- end-object
 *   -- end {"tables":45,"rows":1234}
 *
 * Rules
 *  - The source is only ever read (one consistent snapshot, read only). Nothing is deleted from it.
 *  - The destination is changed only when it holds none of the dump's tables, or after --replace with the database
 *    name typed, a validated backup of exactly the tables to be replaced, and only those tables are dropped.
 *  - Differences between the servers are converted by App\DbCompat with a note for each change. What cannot be
 *    converted stops the import. Nothing is skipped silently.
 *  - A migration is reported successful only when row counts, content hashes (order independent, so a different
 *    collation cannot reorder them), columns, indexes, foreign keys (definitions and orphans) and character sets
 *    match the source snapshot. Any failure rolls the destination back (what this run created is dropped, what it
 *    replaced is restored from its backup).
 */
final class DbMigrate
{
    public const FORMAT = 2;
    private const BATCH_BYTES = 900000;
    private const BINARY = ['tinyblob', 'blob', 'mediumblob', 'longblob', 'binary', 'varbinary', 'bit'];
    private const SPATIAL = ['geometry', 'point', 'linestring', 'polygon', 'multipoint', 'multilinestring', 'multipolygon', 'geometrycollection'];

    public function __construct(private string $root)
    {
    }

    /**
     * Write every byte of $data to $o, retrying after short and empty writes. PHP's fwrite() is
     * allowed to write fewer bytes than requested and can return 0 for a transient stall, so one
     * call is never enough (the same fix as App\Backup\Archive::writeAll(); duplicated here because
     * this class is standalone and must not load the Backup classes). Bounded retries: a genuinely
     * full disk or broken handle still fails.
     * @param resource $o
     */
    private static function writeAll($o, string $data): bool
    {
        $left = $data;
        $idle = 0;
        while ($left !== '') {
            if (!is_resource($o)) {
                return false;
            }
            $w = @fwrite($o, $left);
            if ($w === false) {
                return false;
            }
            if ($w === 0) {
                if (++$idle > 5) {
                    return false;
                }
                usleep(20000 * $idle);
                continue;
            }
            $left = substr($left, $w);
        }
        return true;
    }

    // ------------------------------------------------------------------ connections and metadata

    /** @param array{host:string,port?:int,name:string,user:string,pass:string} $c */
    public static function connect(array $c, bool $buffered = true): PDO
    {
        $pdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', trim((string) $c['host'], '[]'), (int) ($c['port'] ?? 3306), (string) $c['name']),
            (string) $c['user'], (string) $c['pass'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_NUM,
                PDO::ATTR_STRINGIFY_FETCHES => true,                 // every value exactly as the server sends it
                PDO::ATTR_EMULATE_PREPARES => true,
                PDO::ATTR_TIMEOUT => 15,
                PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => $buffered,
                PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,           // a dump line can never chain a second statement
            ]);
        DbCompat::prepareSession($pdo);
        return $pdo;
    }

    private static function id(string $n): string
    {
        return '`' . str_replace('`', '``', $n) . '`';
    }

    /** Ridhu CMS tables of the database ($all: every base table). @return list<string> */
    public function tables(PDO $m, bool $all = false): array
    {
        $names = array_map(static fn (array $r): string => (string) $r[0],
            $m->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME")->fetchAll());
        if ($all) {
            return $names;
        }
        $known = (new InstallDb($this->root))->knownTables();
        return array_values(array_filter($names, static fn (string $t): bool => isset($known[strtolower($t)])));
    }

    /** @return array{columns:list<array{0:string,1:string,2:?string,3:string}>,indexes:list<string>,fks:list<string>,ai:?int} */
    public function describe(PDO $m, string $t): array
    {
        $q = $m->quote($t);
        $cols = array_map(static fn (array $r): array => [(string) $r[0], strtolower((string) $r[1]), $r[2] === null ? null : strtolower((string) $r[2]), (string) $r[3]],
            $m->query("SELECT COLUMN_NAME, DATA_TYPE, CHARACTER_SET_NAME, EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = $q ORDER BY ORDINAL_POSITION")->fetchAll());
        $idx = [];
        foreach ($m->query("SELECT INDEX_NAME, NON_UNIQUE, INDEX_TYPE, COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = $q ORDER BY INDEX_NAME, SEQ_IN_INDEX")->fetchAll() as $r) {
            $idx[(string) $r[0]]['u'] = (string) $r[1] === '0' ? 'U' : 'N';
            $idx[(string) $r[0]]['t'] = strtoupper((string) $r[2]) === 'FULLTEXT' ? 'FULLTEXT' : 'KEY';
            $idx[(string) $r[0]]['c'][] = strtolower((string) $r[3]);
        }
        $sigs = [];
        foreach ($idx as $n => $d) {
            $sigs[] = strtolower($n) . '|' . $d['u'] . '|' . $d['t'] . '|' . implode(',', $d['c']);
        }
        sort($sigs);
        $fk = [];
        foreach ($m->query("SELECT k.CONSTRAINT_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME, r.UPDATE_RULE, r.DELETE_RULE
                            FROM information_schema.KEY_COLUMN_USAGE k
                            JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME
                            WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME = $q AND k.REFERENCED_TABLE_NAME IS NOT NULL ORDER BY k.CONSTRAINT_NAME, k.ORDINAL_POSITION")->fetchAll() as $r) {
            $norm = static fn (string $x): string => strtoupper($x) === 'NO ACTION' ? 'RESTRICT' : strtoupper($x);   // MySQL reports NO ACTION where MariaDB reports RESTRICT
            $n = (string) $r[0];
            $fk[$n]['c'][] = strtolower((string) $r[1]);
            $fk[$n]['t'] = strtolower((string) $r[2]);
            $fk[$n]['r'][] = strtolower((string) $r[3]);
            $fk[$n]['x'] = $norm((string) $r[4]) . '/' . $norm((string) $r[5]);
        }
        $fks = [];
        foreach ($fk as $n => $d) {
            $fks[] = strtolower($n) . '|' . implode(',', $d['c']) . '|' . $d['t'] . '|' . implode(',', $d['r']) . '|' . $d['x'];
        }
        sort($fks);
        $ai = $m->query("SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = $q")->fetchColumn();
        return ['columns' => $cols, 'indexes' => $sigs, 'fks' => $fks, 'ai' => $ai === false || $ai === null ? null : (int) $ai];
    }

    /** Order-independent content token of one row (the same on both servers whatever order or collation they use). */
    private static function token(array $row): int
    {
        $s = '';
        foreach ($row as $v) {
            $s .= $v === null ? "N;" : strlen((string) $v) . ':' . $v . ';';
        }
        return (int) hexdec(substr(hash('sha256', $s), 0, 14));
    }

    private static function add(int $acc, int $tok): int
    {
        return ($acc + $tok) % 0x3FFFFFFFFFFFFFFF;
    }

    /** @return array{rows:int,hash:string} content hash of a table as it is now (read through $pdo) */
    private function tableHash(PDO $pdo, string $t, array $cols): array
    {
        $names = implode(',', array_map(fn (array $c): string => self::id($c[0]), $cols));
        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);          // stream: memory does not grow with the table
        $st = $pdo->query("SELECT $names FROM " . self::id($t), PDO::FETCH_NUM);
        $acc = 0;
        $n = 0;
        foreach ($st as $r) {
            $acc = self::add($acc, self::token($r));
            $n++;
        }
        $st->closeCursor();
        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
        return ['rows' => $n, 'hash' => dechex($acc)];
    }

    /** @return list<array{0:string,1:string,2:?string,3:string}> the columns that hold data (not generated ones) */
    private static function dataColumns(array $desc): array
    {
        return array_values(array_filter($desc['columns'], static fn (array $c): bool => !preg_match('/\b(VIRTUAL|STORED|PERSISTENT) GENERATED\b|\bGENERATED\b/i', $c[3])));
    }

    // ------------------------------------------------------------------ export

    /**
     * Write a complete, verifiable dump of the Ridhu CMS tables (or $only) of the source database.
     *
     * @param list<string>|null $only
     * @return array{ok:bool,file:string,tables:array<string,int>,rows:int,bytes:int,sha256:string,source_changed:list<string>,server:array,notes:list<string>}
     */
    public function export(array $cfg, string $file, ?array $only = null, bool $all = false, ?callable $tick = null): array
    {
        $meta = self::connect($cfg, true);
        $data = self::connect($cfg, false);
        $server = DbCompat::server($meta);
        $tables = $only ?? $this->tables($meta, $all);
        $out = @fopen($file, 'xb');
        if ($out === false) {
            throw new \RuntimeException('The export file could not be created (does it already exist, or is the folder not writable?).');
        }
        @chmod($file, 0600);
        $notes = [];
        $desc = [];
        foreach ($tables as $t) {
            $desc[$t] = $this->describe($meta, $t);
            foreach ($desc[$t]['columns'] as $c) {
                if (in_array($c[1], self::SPATIAL, true)) {
                    fclose($out);
                    @unlink($file);
                    throw new \RuntimeException('Table ' . $t . ' has a spatial column (' . $c[0] . '), which this tool does not migrate. Nothing was written.');
                }
            }
        }
        $coll = (string) $meta->query('SELECT DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = DATABASE()')->fetchColumn();
        $header = ['engine' => $server['engine'], 'version' => $server['version'], 'created' => gmdate('c'), 'collation' => $coll,
            'sql_mode' => (string) $meta->query('SELECT @@GLOBAL.sql_mode')->fetchColumn(), 'cms' => (new InstallDb($this->root))->codeVersion(),
            'tables' => $desc];
        $data->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        try {
            $data->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
        } catch (Throwable) {
            $data->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
        }
        $put = static function (string $x) use ($out): void {
            if (!self::writeAll($out, $x)) {
                throw new \RuntimeException('Writing the export file failed (disk full or over quota).');
            }
        };
        $fks = [];
        $counts = [];
        $total = 0;
        try {
            $put('-- ridhu-db-dump ' . self::FORMAT . "\n-- meta " . json_encode($header, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
            foreach ($tables as $i => $t) {
                if ($tick !== null) { $tick($t, $i, count($tables)); }
                $ddl = (string) $meta->query('SHOW CREATE TABLE ' . self::id($t))->fetch()[1];
                [$ddl, $keys] = self::splitForeignKeys($ddl);
                foreach ($keys as $k) {
                    $fks[] = 'ALTER TABLE ' . self::id($t) . ' ADD ' . $k . ';';
                }
                $put('-- table ' . self::id($t) . "\n" . $ddl . ";\n");
                $cols = self::dataColumns($desc[$t]);
                $names = implode(',', array_map(fn (array $c): string => self::id($c[0]), $cols));
                $isBin = array_map(static fn (array $c): bool => in_array($c[1], self::BINARY, true), $cols);
                $cq = $data->query('SELECT COUNT(*) FROM ' . self::id($t));
                $expected = (int) $cq->fetchColumn();
                $cq->closeCursor();
                $st = $data->query("SELECT $names FROM " . self::id($t) . self::orderBy($meta, $t), PDO::FETCH_NUM);
                $acc = 0;
                $n = 0;
                $buf = '';
                $head = 'INSERT INTO ' . self::id($t) . ' (' . $names . ') VALUES ';
                foreach ($st as $r) {
                    $acc = self::add($acc, self::token($r));
                    $vals = [];
                    foreach ($r as $k => $v) {
                        $vals[] = $v === null ? 'NULL' : ($isBin[$k] ? ($v === '' ? "''" : '0x' . bin2hex((string) $v)) : $meta->quote((string) $v));
                    }
                    $buf .= ($buf === '' ? '' : ',') . '(' . implode(',', $vals) . ')';
                    $n++;
                    if (strlen($buf) >= self::BATCH_BYTES) {
                        $put($head . $buf . ";\n");
                        $buf = '';
                    }
                }
                $st->closeCursor();
                if ($buf !== '') {
                    $put($head . $buf . ";\n");
                }
                if ($n !== $expected) {
                    throw new \RuntimeException("Table $t changed inside the snapshot ($n of $expected rows read).");
                }
                $counts[$t] = $n;
                $total += $n;
                $put('-- verify ' . json_encode(['t' => $t, 'rows' => $n, 'hash' => dechex($acc)]) . "\n");
            }
            foreach ($fks as $f) {
                $put($f . "\n");
            }
            // triggers on the exported tables (views and routines are not Ridhu CMS objects; see plan())
            foreach ($tables as $t) {
                foreach ($meta->query('SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE = ' . $meta->quote($t))->fetchAll() as $tr) {
                    $row = $meta->query('SHOW CREATE TRIGGER ' . self::id((string) $tr[0]))->fetch();
                    $put('-- begin-object trigger ' . $tr[0] . "\n" . rtrim((string) $row[2]) . "\n-- end-object\n");
                }
            }
            $put('-- end ' . json_encode(['tables' => count($tables), 'rows' => $total]) . "\n");
            $data->exec('COMMIT');
        } catch (Throwable $e) {
            try { $data->exec('ROLLBACK'); } catch (Throwable) {}
            fclose($out);
            @unlink($file);
            throw $e;
        }
        fclose($out);
        // did the source change while it was read? (the dump itself is one snapshot; this only tells the operator)
        $changed = [];
        foreach ($tables as $t) {
            if ((int) $meta->query('SELECT COUNT(*) FROM ' . self::id($t))->fetchColumn() !== $counts[$t]) {
                $changed[] = $t;
            }
        }
        $sha = (string) hash_file('sha256', $file);
        @file_put_contents($file . '.sha256', $sha . '  ' . basename($file) . "\n");
        @chmod($file . '.sha256', 0600);
        $this->scan($file);        // the file must read back as a complete dump
        return ['ok' => true, 'file' => $file, 'tables' => $counts, 'rows' => $total, 'bytes' => (int) filesize($file), 'sha256' => $sha, 'source_changed' => $changed, 'server' => $server, 'notes' => $notes];
    }

    /** Primary-key order (repeatable files); no key: storage order. */
    private static function orderBy(PDO $m, string $t): string
    {
        $c = array_map(static fn (array $r): string => self::id((string) $r[0]),
            $m->query('SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ' . $m->quote($t) . " AND INDEX_NAME = 'PRIMARY' ORDER BY SEQ_IN_INDEX")->fetchAll());
        return $c === [] ? '' : ' ORDER BY ' . implode(',', $c);
    }

    /** @return array{0:string,1:list<string>} the statement without its foreign keys, and the keys ("CONSTRAINT `n` FOREIGN KEY …") */
    private static function splitForeignKeys(string $ddl): array
    {
        $lines = preg_split('/\R/', $ddl) ?: [];
        $keys = [];
        $keep = [];
        foreach ($lines as $l) {
            if (preg_match('/^\s*CONSTRAINT `(?:[^`]|``)+` FOREIGN KEY /', $l)) {
                $keys[] = trim(rtrim(trim($l), ','));
            } else {
                $keep[] = $l;
            }
        }
        foreach ($keep as $i => $l) {                 // the line before ") ENGINE=…" must not end with a comma
            if ($i > 0 && str_starts_with($l, ')')) {
                $keep[$i - 1] = rtrim($keep[$i - 1], ',');
            }
        }
        return [implode("\n", $keep), $keys];
    }

    // ------------------------------------------------------------------ reading a dump

    /** One pass, nothing executed: format, completeness, statement kinds. @return array{meta:array,tables:list<string>,verify:array<string,array>,end:array} */
    public function scan(string $file): array
    {
        $meta = null;
        $verify = [];
        $declared = [];
        $end = null;
        foreach ($this->statements($file) as [$kind, $text, $line]) {
            if ($end !== null) {
                throw new \RuntimeException("The dump has content after its end marker (line $line).");
            }
            switch ($kind) {
                case 'meta':
                    $meta = json_decode($text, true);
                    break;
                case 'verify':
                    $v = json_decode($text, true);
                    $verify[(string) ($v['t'] ?? '')] = $v;
                    break;
                case 'end':
                    $end = json_decode($text, true);
                    break;
                case 'create':
                    $declared[] = $text;
                    break;
            }
        }
        if (!is_array($meta) || !isset($meta['tables'])) {
            throw new \RuntimeException('The file is not a Ridhu CMS database dump (no header).');
        }
        if ($end === null) {
            throw new \RuntimeException('The dump is truncated (its end marker is missing).');
        }
        $tables = array_keys($meta['tables']);
        if ((int) ($end['tables'] ?? -1) !== count($tables) || count($declared) !== count($tables) || count($verify) !== count($tables)) {
            throw new \RuntimeException('The dump is incomplete: its header, tables and end marker do not agree.');
        }
        return ['meta' => $meta, 'tables' => $tables, 'verify' => $verify, 'end' => $end];
    }

    /** @return \Generator<int,array{0:string,1:string,2:int}> [kind, text, line] */
    private function statements(string $file): \Generator
    {
        $in = @fopen($file, 'rb');
        if ($in === false) {
            throw new \RuntimeException('The dump file cannot be read.');
        }
        $n = 0;
        $first = fgets($in);
        if ($first === false || !preg_match('/^-- ridhu-db-dump (\d+)\s*$/', $first, $m)) {
            fclose($in);
            throw new \RuntimeException('The file is not a Ridhu CMS database dump.');
        }
        if ((int) $m[1] > self::FORMAT) {
            fclose($in);
            throw new \RuntimeException('The dump uses a newer format than this version of Ridhu CMS reads.');
        }
        $buf = '';
        $obj = null;
        $start = 0;
        while (($l = fgets($in)) !== false) {
            $n++;
            $l = rtrim($l, "\r\n");
            if ($obj !== null) {
                if ($l === '-- end-object') {
                    yield ['object', json_encode(['kind' => $obj[0], 'name' => $obj[1], 'sql' => implode("\n", $obj[2])]), $n];
                    $obj = null;
                } else {
                    $obj[2][] = $l;
                }
                continue;
            }
            if ($buf === '') {
                if ($l === '') { continue; }
                if (preg_match('/^-- begin-object (trigger|view|routine) (.+)$/', $l, $o)) { $obj = [$o[1], $o[2], []]; continue; }
                if (preg_match('/^-- (meta|verify|end) (.*)$/', $l, $o)) { yield [$o[1], $o[2], $n]; continue; }
                if (str_starts_with($l, '-- ')) { continue; }
                $start = $n;
            }
            $buf .= ($buf === '' ? '' : "\n") . $l;
            if (str_ends_with($l, ';') && substr_count((string) preg_replace('/\\\\./s', '', $buf), "'") % 2 === 0) {
                $kind = str_starts_with($buf, 'CREATE TABLE ') ? 'create' : (str_starts_with($buf, 'INSERT INTO ') ? 'insert' : (str_starts_with($buf, 'ALTER TABLE ') ? 'alter' : 'other'));
                yield [$kind, substr($buf, 0, -1), $start];
                $buf = '';
            }
        }
        fclose($in);
        if ($buf !== '' || $obj !== null) {
            throw new \RuntimeException('The dump is truncated (an unfinished statement at its end).');
        }
    }

    // ------------------------------------------------------------------ import

    /**
     * Load a dump into the destination and verify it against the dump's own counts and hashes.
     *
     * @param array{replace?:bool,confirm_db?:string,backup_dir?:string,tick?:callable} $o
     * @return array<string,mixed> ok, failures[], notes[], tables[], backup, rolled_back
     */
    public function import(array $cfg, string $file, array $o = []): array
    {
        $r = ['ok' => false, 'failures' => [], 'notes' => [], 'tables' => [], 'backup' => null, 'rolled_back' => false, 'server' => null, 'converted' => []];
        try {
            $scan = $this->scan($file);
        } catch (Throwable $e) {
            $r['failures'][] = 'Dump rejected: ' . $e->getMessage();
            return $r;
        }
        $dst = self::connect($cfg, true);
        $srv = DbCompat::server($dst);
        $r['server'] = $srv;
        if ($srv['level'] === 'refused') {
            $r['failures'][] = $srv['note'];
            return $r;
        }
        if ($srv['note'] !== '') {
            $r['notes'][] = $srv['note'];
        }
        $names = $scan['tables'];
        $inDst = array_map('strtolower', $this->tables($dst, true));
        $existing = array_values(array_filter($names, static fn (string $n): bool => in_array(strtolower($n), $inDst, true)));
        $replaced = [];
        if ($existing !== []) {
            if (empty($o['replace'])) {
                $r['failures'][] = 'The destination already holds ' . count($existing) . ' of these tables (' . implode(', ', array_slice($existing, 0, 8)) . (count($existing) > 8 ? ', …' : '') . '). Nothing was changed. Use an empty database, or confirm the replacement (--replace, with the database name).';
                return $r;
            }
            if (($o['confirm_db'] ?? '') !== (string) $cfg['name']) {
                $r['failures'][] = 'Replacing tables needs the destination database name typed as confirmation. Nothing was changed.';
                return $r;
            }
            // a validated backup of exactly the tables that are about to be replaced
            $dir = (string) ($o['backup_dir'] ?? '');
            if ($dir === '' || !self::ensureDir($dir)) {
                $r['failures'][] = 'A backup folder is required to replace tables, and it is not usable. Nothing was changed.';
                return $r;
            }
            $bk = $dir . '/destination-before-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(6)) . '.sql';
            try {
                $x = $this->export($cfg, $bk, $existing);
            } catch (Throwable $e) {
                $r['failures'][] = 'The backup of the destination tables failed (' . $e->getMessage() . '). Nothing was changed.';
                return $r;
            }
            $r['backup'] = $bk;
            $replaced = $existing;
        }

        // conversions are decided before anything is executed
        $target = ['engine' => $srv['engine'], 'collations' => DbCompat::collations($dst)];
        $plan = [];
        foreach ($this->statements($file) as [$kind, $text]) {
            if ($kind === 'create') {
                $n = [];
                $adapted = DbCompat::adaptDdl($text, $target, $n);
                $r['converted'] = array_merge($r['converted'], $n);
                if ($adapted === null) {
                    $r['failures'][] = 'Cannot convert a table definition for this server: ' . implode('; ', $n) . '. Nothing was changed.';
                    return $r;
                }
                $plan[] = $adapted;
            }
        }

        $created = [];
        $objects = [];
        try {
            $dst->exec('SET FOREIGN_KEY_CHECKS = 0');
            foreach ($replaced as $t) {
                $dst->exec('DROP TABLE IF EXISTS ' . self::id($t));
            }
            $tick = $o['tick'] ?? null;
            $i = 0;
            foreach ($this->statements($file) as [$kind, $text, $line]) {
                switch ($kind) {
                    case 'create':
                        if (!preg_match('/^CREATE TABLE `((?:[^`]|``)+)` \(/', $text, $m) || !in_array(str_replace('``', '`', $m[1]), $names, true)) {
                            throw new \RuntimeException("Unexpected table definition at line $line.");
                        }
                        $dst->exec($plan[$i++]);
                        $created[] = str_replace('``', '`', $m[1]);
                        if ($tick !== null) { $tick($created[count($created) - 1], $i, count($names)); }
                        break;
                    case 'insert':
                        if (!preg_match('/^INSERT INTO `((?:[^`]|``)+)` \(/', $text, $m) || !in_array(str_replace('``', '`', $m[1]), $created, true)) {
                            throw new \RuntimeException("Unexpected INSERT at line $line.");
                        }
                        $dst->exec($text);
                        break;
                    case 'alter':
                        if (!preg_match('/^ALTER TABLE `((?:[^`]|``)+)` ADD CONSTRAINT `(?:[^`]|``)+` FOREIGN KEY \(/', $text, $m)) {
                            throw new \RuntimeException("Unexpected ALTER statement at line $line.");
                        }
                        if (!isset($fkOn)) { $dst->exec('SET FOREIGN_KEY_CHECKS = 1'); $fkOn = true; }   // existing rows are checked against each key
                        $dst->exec($text);
                        break;
                    case 'object':
                        $ob = json_decode($text, true);
                        if (!empty($o['skip_triggers']) && $ob['kind'] === 'trigger') {
                            $r['notes'][] = 'Trigger ' . $ob['name'] . ' was not migrated (skipped on request).';
                            break;
                        }
                        $sql = DbCompat::stripDefiner((string) $ob['sql'], $r['converted'], $ob['kind'] . ' ' . $ob['name']);
                        $dst->exec($sql);
                        $objects[] = [$ob['kind'], $ob['name']];
                        break;
                    case 'other':
                        throw new \RuntimeException("The dump contains a statement that is not allowed (line $line).");
                }
            }
            $dst->exec('SET FOREIGN_KEY_CHECKS = 1');
            $r['tables'] = $this->verify($dst, $scan, $r['failures']);
        } catch (Throwable $e) {
            $r['failures'][] = 'Import stopped: ' . self::clean($e->getMessage());
        }
        if ($r['failures'] === []) {
            $r['ok'] = true;
            return $r;
        }
        // roll back: remove what this run created, restore what it replaced
        try {
            $dst->exec('SET FOREIGN_KEY_CHECKS = 0');
            foreach ($objects as [$k, $n]) {
                try { $dst->exec('DROP ' . strtoupper($k === 'routine' ? 'PROCEDURE' : $k) . ' IF EXISTS ' . self::id($n)); } catch (Throwable) {}
            }
            foreach ($created as $t) {
                $dst->exec('DROP TABLE IF EXISTS ' . self::id($t));
            }
            $dst->exec('SET FOREIGN_KEY_CHECKS = 1');
            if ($r['backup'] !== null) {
                $back = $this->import($cfg, $r['backup'], []);
                $r['notes'][] = $back['ok'] ? 'The replaced tables were restored from the backup.' : 'RESTORE FROM THE BACKUP FAILED: ' . implode('; ', $back['failures']) . ' The backup file is kept.';
                $r['rolled_back'] = $back['ok'];
            } else {
                $r['rolled_back'] = true;
            }
        } catch (Throwable $e) {
            $r['notes'][] = 'Rollback incomplete: ' . self::clean($e->getMessage());
        }
        return $r;
    }

    /**
     * Compare the destination with the dump (itself a snapshot of the source).
     * @param list<string> $failures
     * @return array<string,array{rows_src:int,rows_dst:int,hash_ok:bool}>
     */
    private function verify(PDO $dst, array $scan, array &$failures): array
    {
        $out = [];
        $have = array_map('strtolower', $this->tables($dst, true));
        foreach ($scan['meta']['tables'] as $t => $d) {
            $v = $scan['verify'][$t];
            if (!in_array(strtolower($t), $have, true)) {
                $failures[] = "Table $t is missing in the destination.";
                continue;
            }
            $dd = $this->describe($dst, $t);
            $h = $this->tableHash($dst, $t, self::dataColumns($d));
            $ok = $h['rows'] === (int) $v['rows'] && $h['hash'] === (string) $v['hash'];
            $out[$t] = ['rows_src' => (int) $v['rows'], 'rows_dst' => $h['rows'], 'hash_ok' => $ok];
            if ($h['rows'] !== (int) $v['rows']) {
                $failures[] = "Table $t: {$v['rows']} rows in the source, {$h['rows']} in the destination.";
            } elseif (!$ok) {
                $failures[] = "Table $t: the row contents differ from the source (same row count, different data).";
            }
            if (array_column($dd['columns'], 0) !== array_column($d['columns'], 0)) {
                $failures[] = "Table $t: the columns differ from the source.";
            }
            foreach (['indexes' => 'indexes', 'fks' => 'foreign keys'] as $k => $label) {
                if ($dd[$k] !== $d[$k]) {
                    $failures[] = "Table $t: the $label differ from the source (" . implode('; ', array_merge(array_diff($d[$k], $dd[$k]), array_diff($dd[$k], $d[$k]))) . ').';
                }
            }
            foreach ($d['columns'] as $i => $c) {
                $dc = $dd['columns'][$i] ?? null;
                if ($dc !== null && $c[2] !== null && $dc[2] !== $c[2]) {
                    $failures[] = "Table $t, column {$c[0]}: character set {$dc[2]} in the destination, {$c[2]} in the source.";
                }
            }
            // an empty table is reported as 1 by MariaDB and as NULL by MySQL: both mean "starts at 1"
            if ($d['ai'] !== null && max(1, (int) $dd['ai']) < max(1, (int) $d['ai'])) {
                $failures[] = "Table $t: the next auto-increment value is " . max(1, (int) $dd['ai']) . ", lower than the source's {$d['ai']}.";
            }
        }
        // foreign keys: no row may point at a missing parent
        foreach ($scan['meta']['tables'] as $t => $d) {
            foreach ($this->foreignKeyRows($dst, $t) as [$cols, $ref, $rcols, $name]) {
                $on = implode(' AND ', array_map(static fn (string $c, string $rc): string => 'c.' . self::id($c) . ' = p.' . self::id($rc), $cols, $rcols));
                $nn = implode(' AND ', array_map(static fn (string $c): string => 'c.' . self::id($c) . ' IS NOT NULL', $cols));
                $orphans = (int) $dst->query('SELECT COUNT(*) FROM ' . self::id($t) . ' c LEFT JOIN ' . self::id($ref) . " p ON $on WHERE $nn AND p." . self::id($rcols[0]) . ' IS NULL')->fetchColumn();
                if ($orphans > 0) {
                    $failures[] = "Foreign key $name of $t: $orphans rows point at a missing row of $ref.";
                }
            }
        }
        return $out;
    }

    /** @return list<array{0:list<string>,1:string,2:list<string>,3:string}> */
    private function foreignKeyRows(PDO $m, string $t): array
    {
        $g = [];
        foreach ($m->query('SELECT CONSTRAINT_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '
            . $m->quote($t) . ' AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY CONSTRAINT_NAME, ORDINAL_POSITION')->fetchAll() as $r) {
            $g[(string) $r[0]][0][] = (string) $r[1];
            $g[(string) $r[0]][1] = (string) $r[2];
            $g[(string) $r[0]][2][] = (string) $r[3];
        }
        $out = [];
        foreach ($g as $n => [$c, $ref, $rc]) {
            $out[] = [$c, $ref, $rc, (string) $n];
        }
        return $out;
    }

    // ------------------------------------------------------------------ migration (export + import + verification)

    /**
     * Compatibility check of source and destination. Changes nothing.
     *
     * @return array{ok:bool,source:array,destination:array,tables:int,blocking:list<string>,notes:list<string>,conflicts:list<string>}
     */
    public function plan(array $src, array $dst, bool $all = false, bool $skipTriggers = false): array
    {
        $s = self::connect($src);
        $d = self::connect($dst);
        $ss = DbCompat::server($s);
        $ds = DbCompat::server($d);
        $blocking = [];
        $notes = [];
        foreach ([['source', $ss], ['destination', $ds]] as [$w, $x]) {
            if ($x['level'] === 'refused') { $blocking[] = ucfirst($w) . ': ' . $x['note']; }
            elseif ($x['note'] !== '') { $notes[] = ucfirst($w) . ': ' . $x['note']; }
        }
        $tables = $this->tables($s, $all);
        if ($tables === []) {
            $blocking[] = 'The source database holds no Ridhu CMS tables.';
        }
        $target = ['engine' => $ds['engine'], 'collations' => DbCompat::collations($d)];
        foreach ($tables as $t) {
            $n = [];
            $ddl = (string) $s->query('SHOW CREATE TABLE ' . self::id($t))->fetch()[1];
            if (DbCompat::adaptDdl($ddl, $target, $n) === null) { $blocking[] = implode('; ', $n); }
            else { $notes = array_merge($notes, $n); }
            foreach ($this->describe($s, $t)['columns'] as $c) {
                if (in_array($c[1], self::SPATIAL, true)) { $blocking[] = "$t.{$c[0]}: spatial columns are not migrated."; }
            }
        }
        $trg = [];
        foreach ($tables as $t) {
            foreach ($s->query('SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE = ' . $s->quote($t))->fetchAll() as $r) {
                $trg[] = (string) $r[0];
            }
        }
        if ($trg !== []) {
            if ($skipTriggers) {
                $notes[] = 'TRIGGERS NOT MIGRATED (you asked to skip them): ' . implode(', ', $trg) . '. Recreate them on the destination by hand.';
            } else {
                $probe = '_ridhu_probe_' . bin2hex(random_bytes(4));
                try {
                    $d->exec("CREATE TABLE `$probe` (a INT)");
                    try {
                        $d->exec("CREATE TRIGGER `{$probe}_t` BEFORE INSERT ON `$probe` FOR EACH ROW SET NEW.a = 1");
                        $d->exec("DROP TRIGGER `{$probe}_t`");
                    } finally {
                        $d->exec("DROP TABLE `$probe`");
                    }
                    $notes[] = 'The source has triggers (' . implode(', ', $trg) . '); they are recreated on the destination.';
                } catch (Throwable $e) {
                    $blocking[] = 'The source has triggers (' . implode(', ', $trg) . ') but the destination account cannot create triggers (' . self::clean($e->getMessage()) . '). Grant the TRIGGER privilege (and, with binary logging, log_bin_trust_function_creators=1 or SUPER), or migrate without triggers (--skip-triggers) and recreate them by hand.';
                }
            }
        }
        foreach ([['VIEW', "SELECT COUNT(*) FROM information_schema.VIEWS WHERE TABLE_SCHEMA = DATABASE()"], ['stored routine', "SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE()"], ['EVENT', "SELECT COUNT(*) FROM information_schema.EVENTS WHERE EVENT_SCHEMA = DATABASE()"]] as [$what, $sql]) {
            try {
                if ((int) $s->query($sql)->fetchColumn() > 0) {
                    $notes[] = "The source database has {$what}s. Ridhu CMS does not create any, so they are not migrated (they would have to be recreated by hand).";
                }
            } catch (Throwable) {
            }
        }
        $conflicts = array_values(array_intersect(array_map('strtolower', $tables), array_map('strtolower', $this->tables($d, true))));
        if ($ss['engine'] !== $ds['engine']) {
            $notes[] = 'Migrating ' . $ss['engine'] . ' ' . $ss['number'] . ' to ' . $ds['engine'] . ' ' . $ds['number'] . ': table definitions are converted where needed (listed above).';
        }
        return ['ok' => $blocking === [], 'source' => $ss, 'destination' => $ds, 'tables' => count($tables), 'blocking' => array_values(array_unique($blocking)), 'notes' => array_values(array_unique($notes)), 'conflicts' => $conflicts];
    }

    /**
     * Back up the source, load it into the destination, verify, and report. Never reports success when verification fails.
     *
     * @param array{replace?:bool,confirm_db?:string,backup_dir?:string,all?:bool,skip_triggers?:bool,tick?:callable} $o
     * @return array<string,mixed>
     */
    public function migrate(array $src, array $dst, array $o = []): array
    {
        $rep = ['ok' => false, 'steps' => [], 'failures' => [], 'notes' => []];
        $dir = (string) ($o['backup_dir'] ?? $this->root . '/storage/db-migration');
        if (!self::ensureDir($dir)) {
            $rep['failures'][] = 'The backup folder is not usable (create it or make it writable). Nothing was changed.';
            return $rep;
        }
        $o['backup_dir'] = $dir;
        try {
            $plan = $this->plan($src, $dst, !empty($o['all']), !empty($o['skip_triggers']));
        } catch (Throwable $e) {
            $rep['failures'][] = 'Cannot connect or inspect: ' . self::clean($e->getMessage());
            return $rep;
        }
        $rep['plan'] = $plan;
        $rep['steps'][] = 'Checked source (' . $plan['source']['engine'] . ' ' . $plan['source']['number'] . ') and destination (' . $plan['destination']['engine'] . ' ' . $plan['destination']['number'] . '): ' . $plan['tables'] . ' tables';
        if (!$plan['ok']) {
            $rep['failures'] = $plan['blocking'];
            return $rep;
        }
        if ($plan['conflicts'] !== [] && empty($o['replace'])) {
            $rep['failures'][] = 'The destination already holds ' . count($plan['conflicts']) . ' of the tables. Nothing was changed. Use an empty database, or confirm the replacement.';
            return $rep;
        }
        $file = $dir . '/source-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(6)) . '.sql';
        try {
            $x = $this->export($src, $file, null, !empty($o['all']), $o['tick'] ?? null);
        } catch (Throwable $e) {
            $rep['failures'][] = 'The backup of the source failed: ' . self::clean($e->getMessage()) . ' Nothing was changed.';
            return $rep;
        }
        $rep['backup'] = ['file' => basename($file), 'tables' => count($x['tables']), 'rows' => $x['rows'], 'bytes' => $x['bytes'], 'sha256' => $x['sha256']];
        $rep['steps'][] = 'Backed up the source: ' . count($x['tables']) . ' tables, ' . $x['rows'] . ' rows (' . basename($file) . ')';
        if ($x['source_changed'] !== []) {
            $rep['notes'][] = 'The source changed while it was being read (' . implode(', ', $x['source_changed']) . '). The copy is a consistent snapshot from the start of the run; put the site in maintenance mode for the final migration.';
        }
        $i = $this->import($dst, $file, $o);
        $rep['steps'][] = $i['ok'] ? 'Loaded and verified the destination' : 'Loading the destination failed';
        $rep['tables'] = $i['tables'];
        $rep['converted'] = $i['converted'];
        $rep['notes'] = array_merge($rep['notes'], $plan['notes'], $i['notes']);
        $rep['destination_backup'] = $i['backup'] !== null ? basename((string) $i['backup']) : null;
        $rep['rolled_back'] = $i['rolled_back'];
        $rep['failures'] = $i['failures'];
        $rep['ok'] = $i['ok'] && $i['failures'] === [];
        return $rep;
    }

    /** Compare two live databases (tables, counts, content hashes, schema). Both are only read. @return array{ok:bool,failures:list<string>,tables:array} */
    public function compare(array $src, array $dst, bool $all = false): array
    {
        $s = self::connect($src);
        $d = self::connect($dst);
        $failures = [];
        $res = [];
        $st = $this->tables($s, $all);
        $dt = array_map('strtolower', $this->tables($d, true));
        foreach ($st as $t) {
            if (!in_array(strtolower($t), $dt, true)) { $failures[] = "Table $t is missing in the destination."; continue; }
            $a = $this->describe($s, $t);
            $b = $this->describe($d, $t);
            $ha = $this->tableHash($s, $t, self::dataColumns($a));
            $hb = $this->tableHash($d, $t, self::dataColumns($b));
            $res[$t] = ['rows_src' => $ha['rows'], 'rows_dst' => $hb['rows'], 'hash_ok' => $ha === $hb];
            if ($ha['rows'] !== $hb['rows']) { $failures[] = "Table $t: {$ha['rows']} rows in the source, {$hb['rows']} in the destination."; }
            elseif ($ha['hash'] !== $hb['hash']) { $failures[] = "Table $t: the row contents differ."; }
            if (array_column($a['columns'], 0) !== array_column($b['columns'], 0)) { $failures[] = "Table $t: the columns differ."; }
            if ($a['indexes'] !== $b['indexes']) { $failures[] = "Table $t: the indexes differ."; }
            if ($a['fks'] !== $b['fks']) { $failures[] = "Table $t: the foreign keys differ."; }
        }
        return ['ok' => $failures === [], 'failures' => $failures, 'tables' => $res];
    }

    // ------------------------------------------------------------------ helpers

    /** A folder for backups that the web server never serves. */
    public static function ensureDir(string $dir): bool
    {
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return false;
        }
        if (!is_writable($dir)) {
            return false;
        }
        @file_put_contents($dir . '/.htaccess', "Require all denied\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n");
        @file_put_contents($dir . '/index.html', '');
        return true;
    }

    /** Error text without credentials (driver messages can name the user and host). */
    private static function clean(string $m): string
    {
        $m = (string) preg_replace("/for user '[^']*'@'[^']*'/i", "for the database user", $m);
        return mb_substr((string) preg_replace('/\s+/', ' ', $m), 0, 300);
    }
}
