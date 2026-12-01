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
    private static float $lastUsed = 0.0;
    private static int $reconnects = 0;
    private static int $incidents = 0;
    /** First connection of this request made (or attempted)? Until then pdo() opens it on first use. */
    private static bool $booted = false;
    /** @var array<string,mixed> results of SELECTs already run in this request (web requests only), dropped by any write */
    private static array $memo = [];
    private static bool $memoOn = false;
    public static int $memoHits = 0;

    /**
     * MySQL / MariaDB error numbers that mean "the server is busy or restarting", not "the credentials or the SQL are
     * wrong": too many connections (1040), per-user connection limits (1203, 1226), lock wait timeout and deadlock
     * (1205, 1213), the server went away or the connection was lost (2002, 2003, 2006, 2013), the server is shutting
     * down or read-only for maintenance (1053, 1290), connection refused/timeout reported by the driver (2002).
     */
    private const TRANSIENT_CODES = [1040, 1053, 1203, 1205, 1213, 1226, 1290, 2002, 2003, 2006, 2013];

    /** True when the exception is a temporary database condition (retrying later can succeed). */
    public static function isTransient(\Throwable $e): bool
    {
        if (!$e instanceof PDOException) {
            return false;
        }
        if ($e instanceof DatabaseCooldown) {
            return true;
        }
        $code = (int) ($e->errorInfo[1] ?? 0);
        if ($code === 0) {
            $code = (int) $e->getCode();          // connect failures carry the driver code in getCode()
        }
        return in_array($code, self::TRANSIENT_CODES, true)
            || (bool) preg_match('/gone away|lost connection|too many connections|connection refused|timed out|server has gone/i', $e->getMessage());
    }

    /**
     * Open the connection once from the config['db'] array. A web request that cannot get one is answered with a 503
     * page and the command line stops with exit code 1; code that must survive a lost connection uses reconnect().
     */
    public static function connect(array $cfg): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }
        self::$cfg = $cfg;
        self::$booted = true;
        try {
            return self::open();
        } catch (PDOException $last) {
            DbStats::$outcome = $last instanceof DatabaseCooldown ? 'cooldown' : 'dbdown';
            // Never leak credentials/SQL to the visitor.
            $ref = '';
            try {
                $ref = (string) (AppErrors::event('database', 'critical', 'DB connection failed after ' . self::attempts() . ' attempt(s): ' . $last->getMessage(),
                    ['sqlstate' => (string) ($last->errorInfo[0] ?? ''), 'driver_code' => (int) ($last->errorInfo[1] ?? $last->getCode()), 'transient' => self::isTransient($last)], 503)['ref'] ?? '');
            } catch (\Throwable) {
            }
            error_log('[TOP] DB connection failed' . ($ref !== '' ? ' [ref ' . $ref . ']' : '') . ': ' . AppErrors::redact($last->getMessage()));
            if (PHP_SAPI === 'cli') {
                fwrite(STDERR, "Database connection failed.\n");
                exit(1);
            }
            // Before the 503: a cached copy of this page (even an expired one) is better than an error page for a reader.
            if (class_exists(PageCache::class)) {
                PageCache::serveStale();
            }
            ErrorPages::unavailable($ref, self::retryAfter());   // 503 + Retry-After, served without the database
        }
    }

    /**
     * Declare the connection settings without opening anything: the connection is made by the first statement. A request
     * that is answered from a cache never connects, which is how the 20-new-connections-per-second limit of the plan
     * is met: a connection is the price of a cache miss, not of every request.
     */
    public static function configure(array $cfg): void
    {
        self::$cfg = $cfg;
        self::$memoOn = PHP_SAPI !== 'cli' && !defined('RIDHU_LONG_REQUEST') && (bool) ($cfg['request_memo'] ?? true);
    }

    /** Seconds a visitor should wait before trying again after a refused connection (Retry-After). */
    private static function retryAfter(): int
    {
        $c = self::cooldownState();
        return max(5, min(120, (int) ($c['until'] ?? 0) - time() + 5));
    }

    /** @return array{until:int,fails:int} */
    private static function cooldownState(): array
    {
        $f = dirname(__DIR__) . '/storage/cache/db-cooldown.json';
        $d = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;
        return is_array($d) ? ['until' => (int) ($d['until'] ?? 0), 'fails' => (int) ($d['fails'] ?? 0)] : ['until' => 0, 'fails' => 0];
    }

    private static function attempts(): int
    {
        return max(1, (int) (self::$cfg['connect_attempts'] ?? 3));
    }

    /**
     * Open a new connection (retrying transient errors briefly) and make it the current one. Throws PDOException when
     * no connection can be made. A wrong password or a missing database is not retried.
     */
    private static function open(): PDO
    {
        $cfg = self::$cfg;
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $cfg['host'],
            (int) ($cfg['port'] ?? 3306),
            $cfg['name'],
            $cfg['charset'] ?? 'utf8mb4'
        );
        // Connection cooldown (web requests). After a refused connection the next requests do not try again for a moment
        // (1 s, doubling to 30 s while the refusals continue, plus jitter): a burst of visitors that are all refused would
        // otherwise each retry, and every retry counts against the host's limit of new connections per second. The
        // requests in the window are answered from the page cache or with a 503 and a Retry-After, without a connection.
        $web = PHP_SAPI !== 'cli' && !defined('RIDHU_LONG_REQUEST');
        $cool = $web ? self::cooldownState() : ['until' => 0, 'fails' => 0];
        if ($cool['until'] > time()) {
            throw new DatabaseCooldown('Connection cooldown: the database refused connections a moment ago; not tried again yet');
        }
        // A busy shared server answers "too many connections" or "Operation not permitted" (the plan's limit of new
        // connections per second) for a moment. The retries are bounded (db.connect_attempts, default 3), wait
        // base * 2^n milliseconds with +-50 % jitter (db.connect_retry_ms, default 150; 500 for "Operation not
        // permitted", which only passes with the next second), and only transient errors are retried.
        $attempts = self::attempts();
        $last = null;
        for ($i = 1; $i <= $attempts; $i++) {
            $t0 = microtime(true);
            DbStats::$attempts++;
            try {
                $pdo = new DbConnection($dsn, $cfg['user'] ?? '', $cfg['pass'] ?? '', [
                    PDO::ATTR_STATEMENT_CLASS    => [DbStatement::class],        // every write reports itself (page cache invalidation)
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES   => false,
                    PDO::ATTR_STRINGIFY_FETCHES  => false,
                    PDO::ATTR_TIMEOUT            => max(1, (int) ($cfg['connect_timeout'] ?? 5)),   // never wait for a dead server until PHP's time limit
                ]);
                // One collation for everything the session sends: string literals and bound parameters get the collation
                // of the CMS tables (utf8mb4_unicode_ci). The charset in the DSN is not enough: servers configured with
                // skip-character-set-client-handshake and collation-server=utf8mb4_unicode_ci (common on shared hosting)
                // give literals utf8mb4_unicode_ci but MariaDB gives bound parameters utf8mb4_general_ci, and comparing a
                // parameter with a literal then fails with error 1267 "Illegal mix of collations". SET NAMES sets both.
                $pdo->exec('SET NAMES utf8mb4 COLLATE ' . self::COLLATION);
                // Align MySQL's session timezone with PHP's so NOW() == date() (scheduled
                // publishing & "last 7 days" windows) regardless of the DB server's system zone.
                $pdo->exec("SET time_zone = '" . (new \DateTime('now'))->format('P') . "'");
                self::$pdo = $pdo;
                self::$lastUsed = microtime(true);
                DbStats::$opened++;
                DbStats::$connectMs += (microtime(true) - $t0) * 1000;
                DbStats::markConnected();
                if ($web && $cool['fails'] > 0) {
                    @unlink(dirname(__DIR__) . '/storage/cache/db-cooldown.json');
                }
                return $pdo;
            } catch (PDOException $e) {
                $last = $e;
                DbStats::$failures++;
                if ($i < $attempts && self::isTransient($e)) {
                    $base = (int) ($cfg['connect_retry_ms'] ?? (stripos($e->getMessage(), 'not permitted') !== false ? 500 : 150));
                    $ms = (int) ($base * (2 ** ($i - 1)) * (0.5 + mt_rand(0, 1000) / 1000));
                    usleep(min(2000, max(20, $ms)) * 1000);
                    continue;
                }
                break;
            }
        }
        self::$pdo = null;
        if ($web && $last !== null && self::isTransient($last)) {
            $fails = $cool['fails'] + 1;
            $wait = min(30, 2 ** min(5, $fails - 1)) + mt_rand(0, 1000) / 1000;
            $f = dirname(__DIR__) . '/storage/cache/db-cooldown.json';
            @file_put_contents($f, json_encode(['until' => (int) ceil(time() + $wait), 'fails' => $fails]), LOCK_EX);
        }
        throw $last ?? new PDOException('Database connection failed');
    }

    /**
     * Replace the current connection with a new one (the old one is dropped without being used: it may be dead).
     * Unlike connect() this throws instead of ending the request, so cron and workers can decide what to do.
     *
     * @throws PDOException when the server cannot be reached
     */
    public static function reconnect(): PDO
    {
        if (self::$cfg === []) {
            throw new RuntimeException('Database not initialised: call Database::connect() first.');
        }
        self::$pdo = null;
        self::$reconnects++;
        return self::open();
    }

    /** How many times this process had to replace its connection (tests, diagnostics). */
    public static function reconnects(): int
    {
        return self::$reconnects;
    }

    /**
     * Make sure the connection can be used, BEFORE a statement is sent on it. MySQL closes a connection that has been
     * idle for wait_timeout seconds (shared hosts often set 30 to 60), and a cron run can be busy elsewhere for much
     * longer: a site crawl, a backup, an HTTP call to a social network. The next statement then fails with error 2006
     * "MySQL server has gone away". Testing first is safe for every kind of statement, writes included, because
     * nothing of the statement has been sent yet. Cheap: one tiny round trip, and only after the connection has been
     * idle for $idleSeconds (default 3, config db.ping_after) unless $force is set. Not inside a transaction (a
     * dropped connection there has already rolled it back; the caller learns that from the failing statement).
     *
     * @return bool true when a new connection had to be opened
     * @throws PDOException when no connection can be made
     */
    public static function ensureAlive(bool $force = false): bool
    {
        if (!self::$pdo instanceof PDO) {
            if (self::$cfg === []) {
                return false;
            }
            if (!self::$booted) {
                self::connect(self::$cfg);              // the first use of this request: a refusal ends it with a 503, as before
                return true;
            }
            self::reconnect();
            return true;
        }
        if (self::$pdo->inTransaction()) {
            return false;
        }
        $idle = microtime(true) - self::$lastUsed;
        if (!$force && $idle < (float) (self::$cfg['ping_after'] ?? 3)) {
            return false;
        }
        try {
            @self::$pdo->query('SELECT 1')->fetchColumn();   // @: a dead connection also raises a PHP warning ("Packets out of order")
            self::$lastUsed = microtime(true);
            return false;
        } catch (\Throwable $e) {
            self::incident('Connection was dead after ' . (int) $idle . ' s idle (' . self::shortMessage($e) . '); replaced before the next statement', 'warning');
            self::reconnect();
            return true;
        }
    }

    /** Older name, kept for callers: true when a reconnect happened. */
    public static function reconnectIfGone(): bool
    {
        return self::ensureAlive(true);
    }

    /**
     * The raw PDO connection, for code that runs its own transactions or statements. Whatever it does is invisible to this
     * class, so the remembered reads are dropped each time it is asked for.
     */
    public static function pdo(): PDO
    {
        self::$memo = [];
        return self::handle();
    }

    /** The connection for this class's own statements (opens it on first use). */
    private static function handle(): PDO
    {
        if (!self::$pdo instanceof PDO) {
            if (self::$cfg === []) {
                throw new RuntimeException('Database not initialised: call Database::connect() or configure() first.');
            }
            if (!self::$booted) {
                self::connect(self::$cfg);
            } else {
                self::reconnect();
            }
        }
        self::ensureAlive();   // callers that run their own transactions start on a connection that works
        return self::$pdo;
    }

    /** Connections opened by this request (diagnostics and tests). */
    public static function opened(): int
    {
        return DbStats::$opened;
    }

    /** Turn the per-request memory of identical SELECTs on or off (on for web requests; tests switch it on). */
    public static function memo(bool $on): void
    {
        self::$memoOn = $on;
        self::$memo = [];
    }

    /**
     * Run $fn inside a transaction and commit. The closure must be safe to run again from the start: it is re-run (after
     * a rollback) when the server picked it as a deadlock victim or timed out a lock wait, up to $attempts times. A lost
     * connection before COMMIT means the server rolled everything back, so it is re-run once on a new connection. A
     * connection lost AT the COMMIT leaves the outcome unknown: DatabaseOutcomeUnknown is thrown, never a silent retry;
     * the caller verifies (by an idempotency key, a unique constraint or a query) what was stored.
     *
     * Keep the closure short and never make network calls inside it: locks are held until it returns.
     *
     * @template T
     * @param callable(PDO):T $fn
     * @return T
     */
    public static function transaction(callable $fn, int $attempts = 3): mixed
    {
        $attempt = 0;
        while (true) {
            $attempt++;
            $pdo = self::handle();
            $committing = false;
            try {
                $pdo->beginTransaction();
                $result = $fn($pdo);
                $committing = true;
                $pdo->commit();
                self::$lastUsed = microtime(true);
                self::$memo = [];
                return $result;
            } catch (\Throwable $e) {
                $code = $e instanceof PDOException ? (int) ($e->errorInfo[1] ?? $e->getCode()) : 0;
                $lost = $e instanceof PDOException && in_array($code, [2006, 2013], true);
                try {
                    if (!$lost && $pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                } catch (\Throwable) {
                }
                if ($lost) {
                    self::incident('Connection lost ' . ($committing ? 'while committing' : 'inside a transaction') . ': ' . self::shortMessage($e), $committing ? 'error' : 'warning');
                    self::reconnect();
                    if ($committing) {
                        throw new DatabaseOutcomeUnknown('The connection was lost while committing a transaction; whether it was stored is unknown.', 0, $e);
                    }
                    if ($attempt < 2) {
                        continue;                       // never reached COMMIT: the server rolled it back, running it again is safe
                    }
                } elseif (in_array($code, [1213, 1205], true) && $attempt < max(1, $attempts)) {
                    usleep(random_int(40, 160) * 1000 * $attempt);
                    continue;
                }
                throw $e;
            }
        }
    }

    /**
     * The same SELECT with the same values asked twice in one web request (a template and a helper both reading the
     * same menu, the same author, the same count) is sent once. Any write, a transaction, a locking read and
     * statements that depend on something other than the data (RAND, SLEEP, locks, LAST_INSERT_ID …) are never
     * remembered; cron and command-line runs never use it; the memory dies with the request.
     */
    private static function memoKey(string $kind, string $sql, array $params): ?string
    {
        if (!self::$memoOn || (self::$pdo instanceof PDO && self::$pdo->inTransaction()) || count(self::$memo) >= 300) {
            return null;
        }
        if (!preg_match('/^\s*SELECT\b/i', $sql) || preg_match('/\b(FOR\s+UPDATE|LOCK\s+IN\s+SHARE|RAND\s*\(|SLEEP\s*\(|GET_LOCK|RELEASE_LOCK|IS_FREE_LOCK|LAST_INSERT_ID|FOUND_ROWS|CONNECTION_ID|UUID\s*\(|SQL_CALC_FOUND_ROWS)/i', $sql)) {
            return null;
        }
        return $kind . '|' . sha1($sql . "\0" . serialize($params));
    }

    /** Run a prepared statement and return all rows. */
    public static function select(string $sql, array $params = []): array
    {
        $k = self::memoKey('a', $sql, $params);
        if ($k !== null && isset(self::$memo[$k])) {
            self::$memoHits++;
            return self::$memo[$k];
        }
        $rows = self::run($sql, $params)->fetchAll();
        if ($k !== null && count($rows) <= 500) {
            self::$memo[$k] = $rows;
        }
        return $rows;
    }

    /** Run a prepared statement and return the first row (or null). */
    public static function selectOne(string $sql, array $params = []): ?array
    {
        $k = self::memoKey('o', $sql, $params);
        if ($k !== null && array_key_exists($k, self::$memo)) {
            self::$memoHits++;
            return self::$memo[$k];
        }
        $row = self::run($sql, $params)->fetch();
        $row = $row === false ? null : $row;
        if ($k !== null) {
            self::$memo[$k] = $row;
        }
        return $row;
    }

    /** Fetch a single scalar column from the first row. */
    public static function scalar(string $sql, array $params = []): mixed
    {
        $k = self::memoKey('s', $sql, $params);
        if ($k !== null && array_key_exists($k, self::$memo)) {
            self::$memoHits++;
            return self::$memo[$k];
        }
        $v = self::run($sql, $params)->fetchColumn();
        if ($k !== null) {
            self::$memo[$k] = $v;
        }
        return $v;
    }

    /**
     * Run an INSERT/UPDATE/DELETE and return the affected row count.
     *
     * $idempotent = true declares that running the statement twice leaves the same state as running it once (an upsert of
     * an absolute value, a DELETE by key, a state change guarded by the current state). Only such a statement is run
     * again when the connection was lost AFTER it was sent. Any other write that fails that way throws
     * DatabaseOutcomeUnknown, because the server may already have committed it.
     */
    public static function execute(string $sql, array $params = [], bool $idempotent = false): int
    {
        return self::run($sql, $params, $idempotent)->rowCount();   // the statement reports the write itself (DbStatement)
    }

    /**
     * Tables no reader ever sees: logs, queues, statistics, sessions of the editors, notifications, private messages,
     * the system's own bookkeeping. A write to any OTHER table makes every cached page stale (PageCache::flush), so a
     * table added later is safe by default. A write to `settings` counts like any other, except the system's own
     * bookkeeping keys, which Settings::set writes inside Database::quietly(); comment counts drop only their story
     * (Comments::syncCount).
     */
    private const INVISIBLE_TABLES = ['error_log_entries', 'login_attempts', 'jobs', 'job_attempts', 'cron_ticks', 'service_circuits', 'schema_migrations',
        'seo_log', 'seo_reports', 'media_log', 'media_jobs', 'media_usage', 'bulk_jobs', 'bulk_job_items', 'cms_updates', 'backups', 'backup_restores', 'password_resets',
        'article_presence', 'article_drafts', 'article_draft_checkpoints', 'article_draft_closed', 'page_autosaves', 'article_notifications', 'collab_notification_prefs',
        'push_deliveries', 'push_notifications', 'push_subscriptions', 'push_groups', 'push_group_members', 'push_templates', 'staff_push_subscriptions',
        'integration_log', 'comment_log', 'comment_reports', 'comment_likes', 'contact_messages', 'contact_message_replies', 'newsletter_subscribers',
        'article_activity_logs', 'article_revisions', 'article_revision_fields', 'robots_history', 'article_assignments', 'article_comments', 'article_comment_replies'];
    /** Columns that only count: a reader's view or like changes no page worth rebuilding. */
    private const COUNTERS = ['views', 'likes', 'shares', 'comment_count', 'last_login', 'push_sent_at'];

    private static bool $quiet = false;

    /** Run $fn without dropping cached pages for its writes (remembered reads are still forgotten). For writes no reader sees. */
    public static function quietly(callable $fn): mixed
    {
        $was = self::$quiet;
        self::$quiet = true;
        try {
            return $fn();
        } finally {
            self::$quiet = $was;
        }
    }

    /** Forget remembered reads after a write, and drop cached pages when the write changes what readers see. Called for every statement. */
    public static function afterWrite(string $sql): void
    {
        if (preg_match('/^\s*(SELECT|SHOW|SET|DESCRIBE|EXPLAIN|START|BEGIN|COMMIT|ROLLBACK|SAVEPOINT|RELEASE|DO|CREATE)\b/i', $sql)) {
            return;                                       // reads, session settings, transaction control, CREATE TABLE IF NOT EXISTS
        }
        self::$memo = [];
        if (self::$quiet) {
            return;
        }
        if (preg_match('/^\s*(RENAME|DROP|TRUNCATE|ALTER|LOAD\s+DATA)\b/i', $sql)) {
            if (class_exists(PageCache::class)) {
                PageCache::flush();                       // a restore swapping tables, a migration: everything may have changed
            }
            return;
        }
        if (!preg_match('/^\s*(?:INSERT(?:\s+IGNORE)?\s+INTO|REPLACE\s+INTO|UPDATE(?:\s+IGNORE)?|DELETE\s+FROM)\s+`?([a-z0-9_]+)`?/i', $sql, $m)) {
            if (class_exists(PageCache::class)) {
                PageCache::flush();                       // a write this parser does not understand (multi-table UPDATE, DELETE t FROM …): be safe
            }
            return;
        }
        $table = strtolower($m[1]);
        if (in_array($table, self::INVISIBLE_TABLES, true) || str_starts_with($table, 'rt_') || !class_exists(PageCache::class)) {
            return;
        }
        if (stripos($sql, 'UPDATE') === 0 || preg_match('/^\s*UPDATE\b/i', $sql)) {
            // UPDATE ... SET views = views + 1 (or only counter columns): not a content change
            if (preg_match('/\bSET\s+(.*?)(?:\bWHERE\b|$)/is', $sql, $sm)) {
                $cols = [];
                foreach (explode(',', $sm[1]) as $assign) {
                    if (preg_match('/^\s*`?([a-z0-9_]+)`?\s*=/i', $assign, $cm)) {
                        $cols[] = strtolower($cm[1]);
                    }
                }
                if ($cols !== [] && array_diff($cols, self::COUNTERS) === []) {
                    return;
                }
            }
        }
        PageCache::flush();
    }

    public static function lastInsertId(): int
    {
        return (int) self::handle()->lastInsertId();
    }

    /**
     * Prepare and execute, with the retry rules that are safe:
     *  - the connection is tested first when it has been idle (ensureAlive), so a stale connection never costs a statement;
     *  - a failure to PREPARE with a lost connection means nothing was sent: reconnect and run it, whatever it is;
     *  - a deadlock or lock-wait timeout rolled the statement back: run it again (not inside a transaction);
     *  - a lost connection while EXECUTING: a read is run again on a new connection; a write only when it was declared
     *    idempotent; any other write throws DatabaseOutcomeUnknown (after the connection is replaced for what comes next).
     */
    private static function run(string $sql, array $params, bool $idempotent = false): PDOStatement
    {
        $try = 0;
        while (true) {
            $stage = 'prepare';
            try {
                self::ensureAlive();
                $stmt = self::handle()->prepare($sql);
                $stage = 'execute';
                $t0 = microtime(true);
                $stmt->execute($params);
                $ms = (microtime(true) - $t0) * 1000;
                self::$lastUsed = microtime(true);
                DbStats::$queries++;
                DbStats::$queryMs += $ms;
                if ($ms >= (float) (self::$cfg['slow_ms'] ?? 300)) {
                    DbStats::slow($sql, $ms);
                }
                return $stmt;
            } catch (PDOException $e) {
                $code = (int) ($e->errorInfo[1] ?? $e->getCode());
                $inTx = self::$pdo instanceof PDO && self::$pdo->inTransaction();
                if ($inTx || ++$try > 2) {
                    throw $e;
                }
                if (in_array($code, [1213, 1205], true)) {
                    usleep(random_int(40, 160) * 1000 * $try);
                    continue;
                }
                if (in_array($code, [2006, 2013], true)) {
                    $read = (bool) preg_match('/^\s*(SELECT|SHOW|DESCRIBE|EXPLAIN|SET\s+@)\b/i', $sql);
                    self::incident('Connection lost while ' . $stage . 'ing a ' . ($read ? 'read' : 'write') . ': ' . self::shortMessage($e), 'warning');
                    self::reconnect();                      // throws when the server is really gone: the caller sees that
                    if ($stage === 'prepare' || $read || $idempotent) {
                        continue;
                    }
                    throw new DatabaseOutcomeUnknown('The connection was lost while a change was being sent; whether it was stored is unknown. It was not repeated.', 0, $e);
                }
                throw $e;
            }
        }
    }

    /** Record a connection incident (never throws). */
    private static function incident(string $what, string $severity): void
    {
        self::$incidents++;
        try {
            AppErrors::event('database', $severity, $what, ['reconnects' => self::$reconnects]);
        } catch (\Throwable) {
        }
    }

    private static function shortMessage(\Throwable $e): string
    {
        return mb_substr(preg_replace('/\s+/', ' ', AppErrors::redact($e->getMessage())) ?? '', 0, 160);
    }
}
