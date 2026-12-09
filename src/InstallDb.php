<?php

declare(strict_types=1);

namespace App;

use PDO;
use Throwable;

/**
 * Database inspection, recovery and backup for install.php. Runs before the site is configured: no bootstrap, no
 * autoloader, no App\Database; only a PDO connection handed in by App\Installer.
 *
 * The schema source of truth is database/install.sql (the same file the installer imports). It is parsed, never
 * re-typed, so the installer cannot drift from it. Nothing here drops or rewrites a table except reset(), which the
 * installer only calls after an explicit confirmation and a verified backup, and which only touches tables whose
 * names the CMS itself creates (the same rule as App\Backup\Catalog::knownTables).
 */
final class InstallDb
{
    /** settings key that holds the installation progress (JSON; no secrets) */
    public const STATE_KEY = 'install_state';

    /** @var array<string,array{create:string,seed:list<string>,columns:array<string,string>,keys:array<string,string>}>|null */
    private ?array $catalog = null;
    /** @var list<string>|null */
    private ?array $prelude = null;

    public function __construct(private string $root)
    {
    }

    // ------------------------------------------------------------------ the schema (parsed from install.sql)

    /** @return array<string,array{create:string,seed:list<string>,columns:array<string,string>,keys:array<string,string>}> */
    public function catalog(): array
    {
        $this->parse();
        return $this->catalog ?? [];
    }

    /** Statements that set up the session before the tables (character set, foreign key checks, SQL mode, …). @return list<string> */
    public function prelude(): array
    {
        $this->parse();
        return $this->prelude ?? [];
    }

    private function parse(): void
    {
        if ($this->catalog !== null) {
            return;
        }
        $this->catalog = [];
        $this->prelude = [];
        $sql = (string) @file_get_contents($this->root . '/database/install.sql');
        $seenTable = false;
        foreach (Installer::splitSql($sql) as $stmt) {
            $s = trim($stmt);
            if ($s === '') {
                continue;
            }
            if (preg_match('/^CREATE TABLE `([A-Za-z0-9_]+)`/', $s, $m)) {
                $seenTable = true;
                $cols = [];
                $keys = [];
                foreach (preg_split('/\R/', $s) ?: [] as $line) {
                    $line = rtrim(trim($line), ',');
                    if (preg_match('/^`([A-Za-z0-9_]+)`\s+\S/', $line, $c)) {
                        $cols[$c[1]] = $line;
                    } elseif (preg_match('/^(?:UNIQUE |FULLTEXT |SPATIAL )?KEY `([A-Za-z0-9_]+)`/', $line, $k)) {
                        $keys[$k[1]] = $line;
                    }
                }
                $this->catalog[$m[1]] = ['create' => $s, 'seed' => [], 'columns' => $cols, 'keys' => $keys];
            } elseif (preg_match('/^INSERT INTO `([A-Za-z0-9_]+)`/', $s, $m) && isset($this->catalog[$m[1]])) {
                $this->catalog[$m[1]]['seed'][] = $s;
            } elseif (!$seenTable && !str_starts_with($s, 'DROP ')) {
                $this->prelude[] = $s;        // before the first table: executable comments and SET statements
            }
        }
        // the prelude of a MySQL dump also switches foreign key checks off; make sure of it
        $this->prelude[] = 'SET FOREIGN_KEY_CHECKS=0';
    }

    /** @return list<string> the tables database/install.sql creates */
    public function schemaTables(): array
    {
        return array_keys($this->catalog());
    }

    /**
     * Every table name the CMS code creates (install.sql, the CREATE TABLE statements in src/ and the migrations),
     * the rule App\Backup\Catalog::knownTables uses. Only these names are ever considered "Ridhu CMS tables".
     *
     * @return array<string,true>
     */
    public function knownTables(): array
    {
        $known = [];
        foreach ($this->schemaTables() as $t) {
            $known[strtolower($t)] = true;
        }
        $files = [];
        if (is_dir($this->root . '/src')) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root . '/src', \FilesystemIterator::SKIP_DOTS)) as $f) {
                if ($f->isFile() && str_ends_with($f->getFilename(), '.php')) {
                    $files[] = $f->getPathname();
                }
            }
        }
        foreach (array_merge(glob($this->root . '/database/migrations/*.php') ?: [], glob($this->root . '/database/migrations/*.sql') ?: []) as $f) {
            $files[] = $f;
        }
        foreach ($files as $f) {
            if (preg_match_all('/CREATE TABLE (?:IF NOT EXISTS )?`?([a-z][a-z0-9_]*_?[a-z0-9]+)`?\s*\(/i', (string) @file_get_contents($f), $m)) {
                foreach ($m[1] as $t) {
                    $known[strtolower($t)] = true;
                }
            }
        }
        return $known;
    }

    /** The code version in src/Cms.php (read as text: the class needs the application bootstrap). */
    public function codeVersion(): string
    {
        return preg_match("/const VERSION = '([^']+)'/", (string) @file_get_contents($this->root . '/src/Cms.php'), $m) ? $m[1] : '';
    }

    // ------------------------------------------------------------------ inspection

    /**
     * Read-only inspection of the selected database.
     *
     * kind: fresh        no Ridhu CMS table exists (other applications' tables do not matter)
     *       interrupted  Ridhu tables exist, but the installation was never finished and there is no site content
     *       existing     a finished installation, or one that holds site content (articles, media, comments, tags …)
     *       incompatible tables or columns of the current schema are missing in an existing installation, or a table
     *                    cannot be read
     *
     * @return array<string,mixed>
     */
    public function inspect(PDO $pdo): array
    {
        $catalog = $this->catalog();
        $known = $this->knownTables();
        $all = array_map('strval', $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN));
        $ridhu = [];
        $foreign = [];
        foreach ($all as $t) {
            if (isset($known[strtolower($t)])) {
                $ridhu[] = $t;
            } else {
                $foreign[] = $t;
            }
        }
        sort($ridhu);
        sort($foreign);
        $lower = array_map('strtolower', $ridhu);
        $missing = array_values(array_filter(array_keys($catalog), static fn (string $t): bool => !in_array(strtolower($t), $lower, true)));

        $missingCols = [];
        $missingKeys = [];
        $unreadable = [];
        foreach (array_keys($catalog) as $t) {
            if (in_array($t, $missing, true)) {
                continue;
            }
            try {
                $have = array_map('strtolower', array_map('strval', $pdo->query('SHOW COLUMNS FROM `' . $t . '`')->fetchAll(PDO::FETCH_COLUMN)));
                $lack = array_values(array_filter(array_keys($catalog[$t]['columns']), static fn (string $c): bool => !in_array(strtolower($c), $have, true)));
                if ($lack !== []) {
                    $missingCols[$t] = $lack;
                }
                $idx = [];
                foreach ($pdo->query('SHOW INDEX FROM `' . $t . '`')->fetchAll() as $r) {
                    $idx[strtolower((string) $r['Key_name'])] = true;
                }
                $lackKeys = array_values(array_filter(array_keys($catalog[$t]['keys']), static fn (string $k): bool => !isset($idx[strtolower($k)])));
                if ($lackKeys !== []) {
                    $missingKeys[$t] = $lackKeys;
                }
            } catch (Throwable $e) {
                error_log('[install] inspect ' . $t . ': ' . $e->getMessage());
                $unreadable[] = $t;
            }
        }

        $has = static fn (string $t): bool => in_array($t, $all, true) && !in_array($t, $unreadable, true);
        $count = static function (string $sql) use ($pdo): int {
            try {
                return (int) $pdo->query($sql)->fetchColumn();
            } catch (Throwable) {
                return 0;
            }
        };

        // administrator accounts: "real" = a password hash was set (the seed row holds the "!disabled" placeholder)
        $admin = ['count' => 0, 'ready' => false, 'username' => '', 'email' => ''];
        if ($has('users') && !isset($missingCols['users'])) {
            $admin['count'] = $count("SELECT COUNT(*) FROM users WHERE role = 'admin'");
            try {
                $row = $pdo->query("SELECT username, email FROM users WHERE role = 'admin' AND status = 'active' AND password_hash LIKE '$%' ORDER BY id LIMIT 1")->fetch();
            } catch (Throwable) {
                $row = false;
            }
            if (is_array($row)) {
                $admin['ready'] = true;
                $admin['username'] = (string) $row['username'];
                $admin['email'] = (string) $row['email'];
            }
        }

        $content = [];
        foreach (['articles', 'categories', 'tags', 'media', 'comments', 'pages', 'web_stories'] as $t) {
            if ($has($t)) {
                $content[$t] = $count('SELECT COUNT(*) FROM `' . $t . '`');
            }
        }
        $siteContent = ($content['articles'] ?? 0) + ($content['media'] ?? 0) + ($content['comments'] ?? 0) + ($content['tags'] ?? 0) + ($content['web_stories'] ?? 0);
        $usersTotal = $has('users') ? $count('SELECT COUNT(*) FROM users') : 0;
        $hasContent = $siteContent > 0 || $usersTotal > 1;

        $state = null;
        $setting = static function (string $k) use ($pdo, $has): ?string {
            if (!$has('settings')) {
                return null;
            }
            try {
                $st = $pdo->prepare('SELECT setting_value FROM settings WHERE setting_key = ?');
                $st->execute([$k]);
                $v = $st->fetchColumn();
                return $v === false ? null : (string) $v;
            } catch (Throwable) {
                return null;
            }
        };
        $raw = $setting(self::STATE_KEY);
        if ($raw !== null && is_array($d = json_decode($raw, true))) {
            $state = $d;
        }
        $sig = (string) ($setting('upgrade_signature') ?? '');
        $migration = '';
        if (in_array('schema_migrations', $all, true)) {
            try {
                $migration = (string) $pdo->query("SELECT MAX(migration) FROM schema_migrations WHERE status = 'applied'")->fetchColumn();
            } catch (Throwable) {
            }
        }
        $completed = !empty($state['completed_at']);

        $problems = $missing !== [] || $missingCols !== [] || $missingKeys !== [] || $unreadable !== [];
        if ($ridhu === []) {
            $kind = 'fresh';
        } elseif ($completed || ($state === null && $hasContent)) {
            $kind = $problems ? 'incompatible' : 'existing';
        } else {                                    // never finished: either empty, or this installer's own record says it was not completed
            $kind = 'interrupted';
        }

        $modes = match ($kind) {
            'fresh' => ['fresh'],
            'interrupted' => ['resume', 'reset'],
            'existing' => ['resume', 'reset'],
            default => $unreadable === [] ? ['repair', 'reset'] : ['reset'],
        };
        $stages = is_array($state['stages'] ?? null) ? array_keys(array_filter($state['stages'], static fn ($v): bool => !empty($v['ok']))) : [];

        return [
            'kind' => $kind,
            'modes' => $modes,
            'default_mode' => $modes[0],
            'tables' => count($all),
            'ridhu' => $ridhu,
            'foreign' => $foreign,
            'expected' => count($catalog),
            'present' => count($catalog) - count($missing),
            'missing' => $missing,
            'missing_columns' => $missingCols,
            'missing_keys' => $missingKeys,
            'unreadable' => $unreadable,
            'admin' => $admin,
            'content' => $content,
            'has_content' => $hasContent,
            'stages' => $stages,
            'state' => $state,
            'completed' => $completed,
            'code_version' => $this->codeVersion(),
            'db_version' => $sig !== '' ? explode('|', $sig)[0] : '',
            'migration' => $migration,
        ];
    }

    /** One sentence for the person installing. */
    public static function describe(array $r): string
    {
        $n = count($r['ridhu']);
        $parts = [];
        switch ($r['kind']) {
            case 'fresh':
                return 'No Ridhu CMS tables were found. A new installation can be made here' . ($r['foreign'] !== [] ? '; the ' . count($r['foreign']) . ' other tables in this database are not touched.' : '.');
            case 'interrupted':
                $parts[] = 'An earlier installation was interrupted: ' . $n . ' Ridhu CMS ' . ($n === 1 ? 'table exists' : 'tables exist') . ' and the installation was never finished.';
                break;
            case 'existing':
                $parts[] = 'This database holds an existing Ridhu CMS website (' . $n . ' tables' . ($r['db_version'] !== '' ? ', version ' . $r['db_version'] : '') . ').';
                break;
            default:
                $parts[] = 'This database holds Ridhu CMS data that does not match the current schema.';
        }
        if ($r['missing'] !== []) {
            $parts[] = count($r['missing']) . ' of the ' . $r['expected'] . ' core tables are missing (' . implode(', ', array_slice($r['missing'], 0, 6)) . (count($r['missing']) > 6 ? ', …' : '') . ').';
        }
        if ($r['missing_columns'] !== []) {
            $parts[] = 'Columns are missing in: ' . implode(', ', array_keys($r['missing_columns'])) . '.';
        }
        if ($r['missing_keys'] !== []) {
            $parts[] = 'Indexes are missing in: ' . implode(', ', array_keys($r['missing_keys'])) . '.';
        }
        if ($r['unreadable'] !== []) {
            $parts[] = 'These tables cannot be read (damaged?): ' . implode(', ', $r['unreadable']) . '.';
        }
        $parts[] = $r['admin']['ready'] ? 'An administrator account exists.' : 'No administrator account has been set up yet.';
        if ($r['foreign'] !== []) {
            $parts[] = count($r['foreign']) . ' other tables belong to other applications and are never touched.';
        }
        return implode(' ', $parts);
    }

    // ------------------------------------------------------------------ progress state (settings.install_state)

    /** Record a stage in the database (settings.install_state). No secrets: names, counts and times only. */
    public function mark(PDO $pdo, string $stage, bool $ok, string $note = '', array $extra = []): void
    {
        try {
            $st = $pdo->prepare('SELECT setting_value FROM settings WHERE setting_key = ?');
            $st->execute([self::STATE_KEY]);
            $cur = $st->fetchColumn();
        } catch (Throwable) {
            return;                                           // no settings table yet: nothing to record in
        }
        $state = is_string($cur) && is_array($d = json_decode($cur, true)) ? $d : ['started_at' => date('c'), 'stages' => []];
        $state['cms_version'] = $this->codeVersion();
        $state['stages'][$stage] = ['ok' => $ok, 'at' => date('c'), 'note' => mb_substr($note, 0, 200)] + $extra;
        foreach ($extra as $k => $v) {
            if ($k === 'completed_at') {
                $state['completed_at'] = $v;
            }
        }
        $json = json_encode($state, JSON_UNESCAPED_SLASHES);
        $pdo->prepare('INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')
            ->execute([self::STATE_KEY, $json]);
    }

    // ------------------------------------------------------------------ changing the schema

    /**
     * Non-destructive completion of the schema (resume and repair): create the missing core tables (with their seed
     * rows), add missing columns and indexes. Existing tables and rows are never dropped, rewritten or truncated.
     *
     * @param bool $seedEmpty also seed core tables that exist but are empty (an interrupted install); on a live
     *                        site only users and settings are seeded, because the CMS cannot run without them
     * @return array{created:list<string>,columns:int,keys:int,seeded:list<string>,statements:int}
     */
    public function complete(PDO $pdo, array $report, bool $seedEmpty): array
    {
        $catalog = $this->catalog();
        $out = ['created' => [], 'columns' => 0, 'keys' => 0, 'seeded' => [], 'statements' => 0];
        foreach ($this->prelude() as $p) {
            $pdo->exec($p);
        }
        foreach ($report['missing'] as $t) {
            $pdo->exec($catalog[$t]['create']);
            $out['statements']++;
            $out['created'][] = $t;
            foreach ($catalog[$t]['seed'] as $ins) {
                $pdo->exec($ins);
                $out['statements']++;
            }
        }
        foreach ($report['missing_columns'] as $t => $cols) {
            foreach ($cols as $c) {
                $def = $catalog[$t]['columns'][$c];
                $pdo->exec('ALTER TABLE `' . $t . '` ADD COLUMN ' . $def);
                $out['statements']++;
                $out['columns']++;
            }
        }
        foreach ($report['missing_keys'] as $t => $keys) {
            foreach ($keys as $k) {
                try {
                    $pdo->exec('ALTER TABLE `' . $t . '` ADD ' . $catalog[$t]['keys'][$k]);
                    $out['statements']++;
                    $out['keys']++;
                } catch (Throwable $e) {
                    // a UNIQUE index can fail on existing duplicate rows; the data is never changed to force it
                    error_log('[install] index ' . $t . '.' . $k . ' not added: ' . $e->getMessage());
                }
            }
        }
        foreach ($catalog as $t => $def) {
            if ($def['seed'] === [] || in_array($t, $report['missing'], true) || in_array($t, $report['unreadable'], true)) {
                continue;
            }
            if (!$seedEmpty && !in_array($t, ['users', 'settings'], true)) {
                continue;
            }
            if ((int) $pdo->query('SELECT COUNT(*) FROM `' . $t . '`')->fetchColumn() === 0) {
                foreach ($def['seed'] as $ins) {
                    $pdo->exec(preg_replace('/^INSERT INTO/', 'INSERT IGNORE INTO', $ins) ?? $ins);
                    $out['statements']++;
                }
                $out['seeded'][] = $t;
            }
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
        return $out;
    }

    /**
     * Import database/install.sql (and optionally the demo file) into a database without Ridhu CMS tables. The DROP
     * TABLE statements of the dump are skipped on purpose: nothing is dropped here, so a repeated or concurrent run
     * can never replace tables that already exist (CREATE TABLE fails instead, and the caller reports it).
     *
     * @param list<string> $files
     * @return array{statements:int,failed:?array{file:string,statement:int,code:int}}
     */
    public function import(PDO $pdo, array $files): array
    {
        $n = 0;
        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        foreach ($files as $file) {
            $i = 0;
            foreach (Installer::splitSql((string) file_get_contents($file)) as $stmt) {
                $sql = trim($stmt);
                if ($sql === '' || str_starts_with($sql, '--') || (str_starts_with($sql, 'DROP TABLE') && basename($file) === 'install.sql')) {
                    continue;
                }
                $i++;
                try {
                    $pdo->exec($sql);
                } catch (\PDOException $e) {
                    error_log('[install] import ' . basename($file) . ' statement ' . $i . ': ' . $e->getMessage());
                    return ['statements' => $n, 'failed' => ['file' => basename($file), 'statement' => $i, 'code' => Installer::dbCode($e)]];
                }
                $n++;
            }
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
        return ['statements' => $n, 'failed' => null];
    }

    /**
     * Drop the given Ridhu CMS tables (the destructive part of "Fresh installation"). Only names that belong to the
     * CMS are accepted; anything else is refused. The caller has already verified a backup.
     *
     * @param list<string> $tables
     * @return list<string> the tables dropped
     */
    public function reset(PDO $pdo, array $tables): array
    {
        $known = $this->knownTables();
        $done = [];
        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        foreach ($tables as $t) {
            if (!isset($known[strtolower($t)]) || !preg_match('/^[A-Za-z0-9_]+$/', $t)) {
                throw new \RuntimeException('Refusing to drop a table that is not a Ridhu CMS table.');
            }
            $pdo->exec('DROP TABLE IF EXISTS `' . $t . '`');
            $done[] = $t;
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
        return $done;
    }

    // ------------------------------------------------------------------ backup

    /** Where installer backups go: outside nothing public (storage/ is denied by the root .htaccess; a local .htaccess is added too). */
    public function backupDir(): string
    {
        return $this->root . '/storage/install-backups';
    }

    /**
     * Write a complete SQL dump of the given tables (structure and rows) and verify it by reading it back.
     * The file name is random, the folder refuses web access, and the file is never offered for download.
     *
     * @param list<string> $tables
     * @return array{ok:bool,message:string,file?:string,tables?:int,rows?:int,bytes?:int}
     */
    public function backup(PDO $pdo, array $tables, array $db): array
    {
        $dir = $this->backupDir();
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            return ['ok' => false, 'message' => 'The backup folder storage/install-backups/ could not be created. Make storage/ writable (permission 755, owned by your account), then retry. Nothing was changed.'];
        }
        if (!is_writable($dir)) {
            return ['ok' => false, 'message' => 'The backup folder storage/install-backups/ is not writable. Fix its permission (755), then retry. Nothing was changed.'];
        }
        @file_put_contents($dir . '/.htaccess', "Require all denied\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n");
        @file_put_contents($dir . '/index.html', '');
        $name = 'pre-install-' . date('Ymd-His') . '-' . bin2hex(random_bytes(8)) . '.sql';
        $file = $dir . '/' . $name;
        $h = @fopen($file, 'xb');
        if ($h === false) {
            return ['ok' => false, 'message' => 'The backup file could not be created in storage/install-backups/. Nothing was changed.'];
        }
        @chmod($file, 0640);
        $rows = 0;
        $written = 0;
        // fwrite() may write fewer bytes than asked (or 0 for a transient stall): loop until every
        // byte is out, with bounded no-progress retries, instead of failing the backup on the first
        // short call (the same failure that aborted 1.9.1 updates at extract with "disk is full").
        // Duplicated here because the installer loads no Archive class (see the class docblock).
        $put = static function (string $s) use ($h, &$written): void {
            $left = $s;
            $idle = 0;
            while ($left !== '') {
                if (!is_resource($h)) {
                    throw new \RuntimeException('write failed');
                }
                $w = @fwrite($h, $left);
                if ($w === false) {
                    throw new \RuntimeException('write failed');
                }
                if ($w === 0) {
                    if (++$idle > 5) {
                        throw new \RuntimeException('write failed');
                    }
                    usleep(20000 * $idle);
                    continue;
                }
                $left = substr($left, (int) $w);
                $written += $w;
            }
        };
        try {
            $src = $this->openUnbuffered($db);
            $put("-- Ridhu CMS installer backup\n-- Created " . date('c') . "\n-- CMS " . $this->codeVersion() . "\n\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n");
            foreach ($tables as $t) {
                if (!preg_match('/^[A-Za-z0-9_]+$/', $t)) {
                    throw new \RuntimeException('bad table name');
                }
                $cs = $src->query('SHOW CREATE TABLE `' . $t . '`');
                $create = (string) ($cs->fetch(PDO::FETCH_NUM)[1] ?? '');
                $cs->closeCursor();
                if ($create === '') {
                    throw new \RuntimeException('no structure for ' . $t);
                }
                $put("-- Table `$t`\nDROP TABLE IF EXISTS `$t`;\n$create;\n");
                $st = $src->query('SELECT * FROM `' . $t . '`');
                $batch = [];
                while (($r = $st->fetch(PDO::FETCH_NUM)) !== false) {
                    $vals = [];
                    foreach ($r as $v) {
                        $vals[] = $v === null ? 'NULL' : $pdo->quote((string) $v);
                    }
                    $batch[] = '(' . implode(',', $vals) . ')';
                    $rows++;
                    if (count($batch) >= 200) {
                        $put("INSERT INTO `$t` VALUES\n" . implode(",\n", $batch) . ";\n");
                        $batch = [];
                    }
                }
                $st->closeCursor();
                if ($batch !== []) {
                    $put("INSERT INTO `$t` VALUES\n" . implode(",\n", $batch) . ";\n");
                }
                $put("\n");
            }
            $put("SET FOREIGN_KEY_CHECKS=1;\n-- End of backup: " . count($tables) . " tables, $rows rows\n");
            fclose($h);
        } catch (Throwable $e) {
            @fclose($h);
            @unlink($file);
            error_log('[install] backup failed: ' . $e->getMessage());
            return ['ok' => false, 'message' => 'The backup could not be completed, so nothing was changed. Check free disk space and that storage/ is writable, then retry.'];
        }
        // verify: complete (end marker), one CREATE TABLE per table, readable
        $text = (string) @file_get_contents($file);
        if (!str_contains($text, '-- End of backup: ' . count($tables) . ' tables, ' . $rows . ' rows') || substr_count($text, "\nCREATE TABLE ") + (str_starts_with($text, 'CREATE TABLE ') ? 1 : 0) < count($tables)) {
            @unlink($file);
            return ['ok' => false, 'message' => 'The backup file failed its check, so nothing was changed. Retry; if it repeats, make more disk space available.'];
        }
        return ['ok' => true, 'message' => 'Backup saved in storage/install-backups/ (' . count($tables) . ' tables, ' . $rows . ' rows).', 'file' => 'storage/install-backups/' . $name, 'tables' => count($tables), 'rows' => $rows, 'bytes' => $written];
    }

    private function openUnbuffered(array $db): PDO
    {
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', trim((string) $db['host'], '[]'), (int) $db['port'], $db['name']);
        $pdo = new PDO($dsn, (string) $db['user'], (string) $db['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 8,
            PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false,
        ]);
        $pdo->exec('SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci');   // literals and parameters: the tables' collation (see App\Database)
        return $pdo;
    }
}
