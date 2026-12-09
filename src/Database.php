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
    private static int $budgetUsed = 0;
    /** Tests only: behave as a web request (true) or the command line (false); null = decide from PHP_SAPI. */
    public static ?bool $web = null;
    /** @var list<string> fallback connection strings this process has tried */
    private static array $triedDsn = [];
    private static ?string $workingDsn = null;
    /** @var list<float> times of the command line's recent attempts */
    private static array $cliAttempts = [];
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
                // the cron could not even start: say so in a file the Reliability page reads (there is no database to write to)
                @file_put_contents(dirname(__DIR__) . '/storage/logs/cli-connect-failures.log', date('c') . '|' . (string) PHP_BINARY . '|' . PHP_VERSION . '|'
                    . mb_substr((string) preg_replace('/\s+/', ' ', AppErrors::redact($last->getMessage())), 0, 200) . "\n", FILE_APPEND | LOCK_EX);
                fwrite(STDERR, "Database connection failed: " . AppErrors::redact($last->getMessage()) . "\n");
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

    /** @return array{until:int,fails:int,since:int} */
    private static function cooldownState(): array
    {
        $f = self::cooldownFile();
        $d = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;
        return is_array($d) ? ['until' => (int) ($d['until'] ?? 0), 'fails' => (int) ($d['fails'] ?? 0), 'since' => (int) ($d['since'] ?? 0)] : ['until' => 0, 'fails' => 0, 'since' => 0];
    }

    private static function attempts(): int
    {
        return max(1, (int) (self::$cfg['connect_attempts'] ?? 2));
    }

    /**
     * Open a new connection (retrying transient errors briefly) and make it the current one. Throws PDOException when
     * no connection can be made. A wrong password or a missing database is not retried.
     */
    /**
     * Open a new connection and make it the current one. Throws PDOException when no connection can be made.
     *
     * Retry policy (why it looks like this). Hostinger answers "SQLSTATE[HY000] [2002] Operation not permitted" when the
     * plan has made 20 new connections in the current second. Every retry is a NEW connection attempt that counts against
     * the same limit, so retries must never multiply a burst:
     *
     *  - Retry budget per process. A web request may make at most `db.connect_budget` attempts in total (default 2: the
     *    first and one retry), whatever asks for them: the first statement, a reconnect after a dropped connection, a
     *    helper that reconnects again. A command-line process (cron, tools) may make `db.cli_connect_budget` attempts per
     *    minute (default 6). An exhausted budget fails at once, without an attempt.
     *  - One probe for the whole site (web). The first request that is refused takes an exclusive, non-blocking file lock
     *    (storage/cache/db-probe.lock) and becomes the only one that retries; it starts a cooldown first. Requests refused at
     *    the same moment that do not get the lock do not retry, and requests that start during the cooldown do not even
     *    try: they are answered from the page cache (an older copy) or with 503 and Retry-After. A burst of N refused
     *    requests therefore costs N + 1 attempts, not 3N as in 1.7.0. The cooldown starts at 1 s and doubles to
     *    `db.cooldown_max` (30 s) while the probes keep failing; a successful connection by anyone ends it.
     *  - Only transient errors are retried (too many connections, refused, not permitted, server gone, lock wait); a wrong
     *    password, an unknown database or a bad host name is tried once.
     *  - The back-off: `db.connect_retry_ms` (150 ms; 600 ms for "Operation not permitted", which only clears in a later
     *    second) times 2^n, with +-50 % jitter, at most 2 s.
     *  - The command line has no cooldown (cron must not be stopped by visitors' failures) but has its budget.
     */
    private static function open(): PDO
    {
        $cfg = self::$cfg;
        $dsn = self::$workingDsn ?? self::dsn($cfg);       // a fallback that worked once in this process is used again
        $web = self::$web ?? (PHP_SAPI !== 'cli' && !defined('RIDHU_LONG_REQUEST'));
        $cool = $web ? self::cooldownState() : ['until' => 0, 'fails' => 0, 'since' => 0];
        if ($cool['until'] > time()) {
            throw new DatabaseCooldown('Connection cooldown: the database refused connections a moment ago; not tried again yet');
        }
        $perOpen = self::attempts();
        $last = null;
        $probe = null;                                     // the probe lock, when this process holds it
        try {
            for ($i = 1; $i <= $perOpen; $i++) {
                if (!self::spend($web)) {
                    throw $last ?? new DatabaseCooldown('The connection retry budget of this ' . ($web ? 'request' : 'process') . ' is used up; not tried again');
                }
                if ($i > 1) {
                    DbStats::$retries++;
                }
                $t0 = microtime(true);
                DbStats::$attempts++;
                try {
                    $pdo = new DbConnection($dsn, $cfg['user'] ?? '', $cfg['pass'] ?? '', [
                        PDO::ATTR_STATEMENT_CLASS    => [DbStatement::class],        // every write reports itself (page cache invalidation)
                        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                        PDO::ATTR_EMULATE_PREPARES   => false,
                        PDO::ATTR_STRINGIFY_FETCHES  => false,
                        PDO::ATTR_PERSISTENT         => false,                       // never: a persistent connection stays open between requests and counts against the account's limit while idle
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
                    if ($dsn !== self::dsn($cfg)) {
                        self::$workingDsn = $dsn;
                    }
                    if ($web && strtolower((string) ($cfg['host'] ?? '')) === 'localhost') {
                        self::rememberSocket();
                    }
                    DbStats::$opened++;
                    DbStats::$connectMs += (microtime(true) - $t0) * 1000;
                    DbStats::markConnected();
                    if ($web && ($cool['fails'] > 0 || $probe !== null)) {
                        @unlink(self::cooldownFile());   // the database answers again: end the cooldown for everybody
                    }
                    return $pdo;
                } catch (PDOException $e) {
                    $last = $e;
                    DbStats::$failures++;
                    // "localhost" means a Unix socket, and the command-line PHP can look for it somewhere else than the
                    // web server's PHP (another php.ini): SQLSTATE[HY000] [2002] No such file or directory. That is not a
                    // busy server, so it is not retried as such: the next attempt uses the socket the web server used,
                    // else TCP to 127.0.0.1 on the same port. Each counts against the budget.
                    if (!$web && ($alt = self::socketFallback($cfg, $e, $dsn)) !== null) {
                        self::incident('The database socket for "localhost" was not found by the command-line PHP (' . self::shortMessage($e) . '); trying ' . $alt['label'], 'warning');
                        $dsn = $alt['dsn'];
                        $perOpen = max($perOpen, $i + 1);
                        continue;
                    }
                    if (!self::isTransient($e) || $i >= $perOpen) {
                        break;
                    }
                    if ($web && $probe === null) {
                        // Only one request in the whole site retries (the probe); everybody else gives up now. A request
                        // that fails while a cooldown is already running (another request probed a moment ago) does not
                        // retry either.
                        if (self::cooldownState()['until'] > time()) {
                            break;
                        }
                        $probe = self::takeProbe();
                        if ($probe === false) {
                            break;
                        }
                        self::startCooldown();
                    }
                    $base = (int) ($cfg['connect_retry_ms'] ?? (stripos($e->getMessage(), 'not permitted') !== false ? 600 : 150));
                    $ms = (int) ($base * (2 ** ($i - 1)) * (0.5 + mt_rand(0, 1000) / 1000));
                    usleep(min(2000, max(20, $ms)) * 1000);
                }
            }
            if ($web && $last !== null && self::isTransient($last) && !$last instanceof DatabaseCooldown) {
                self::startCooldown();
            }
        } finally {
            if (is_resource($probe)) {
                flock($probe, LOCK_UN);
                fclose($probe);
            }
        }
        self::$pdo = null;
        throw $last ?? new PDOException('Database connection failed');
    }

    /** @param array<string,mixed> $cfg */
    private static function dsn(array $cfg, ?string $socket = null, ?string $host = null): string
    {
        $name = (string) $cfg['name'];
        $charset = (string) ($cfg['charset'] ?? 'utf8mb4');
        if ($socket !== null) {
            return 'mysql:unix_socket=' . $socket . ';dbname=' . $name . ';charset=' . $charset;
        }
        if (!empty($cfg['socket']) && $host === null) {
            return 'mysql:unix_socket=' . $cfg['socket'] . ';dbname=' . $name . ';charset=' . $charset;   // db.socket in the configuration
        }
        return sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $host ?? $cfg['host'], (int) ($cfg['port'] ?? 3306), $name, $charset);
    }

    private static function socketFile(): string
    {
        return dirname(__DIR__) . '/storage/cache/db-socket.json';
    }

    /** A web request that connected to "localhost" writes down which socket its PHP uses (for the command-line cron). */
    private static function rememberSocket(): void
    {
        $sock = (string) (ini_get('pdo_mysql.default_socket') ?: ini_get('mysqli.default_socket') ?: '');
        $f = self::socketFile();
        if ($sock === '' || !str_starts_with($sock, '/') || (is_file($f) && time() - (int) @filemtime($f) < 3600)) {
            return;
        }
        $tmp = $f . '.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, (string) json_encode(['socket' => $sock, 'php' => PHP_VERSION, 'at' => date('c')]), LOCK_EX) !== false) {
            @rename($tmp, $f) || @unlink($tmp);
        }
    }

    /** @return array{dsn:string,label:string}|null the next way to reach "localhost" after a missing socket */
    private static function socketFallback(array $cfg, PDOException $e, string $tried): ?array
    {
        if (strtolower((string) ($cfg['host'] ?? '')) !== 'localhost' || !empty($cfg['socket']) || !preg_match('/No such file or directory|Can.t connect to local/i', $e->getMessage())) {
            return null;
        }
        $known = json_decode((string) @file_get_contents(self::socketFile()), true);
        $sock = is_array($known) ? (string) ($known['socket'] ?? '') : '';
        $candidates = [];
        if ($sock !== '' && str_starts_with($sock, '/') && @file_exists($sock)) {
            $candidates[] = ['dsn' => self::dsn($cfg, $sock), 'label' => 'the socket the web server uses (' . $sock . ')'];
        }
        $candidates[] = ['dsn' => self::dsn($cfg, null, '127.0.0.1'), 'label' => 'TCP to 127.0.0.1:' . (int) ($cfg['port'] ?? 3306)];
        foreach ($candidates as $c) {
            if ($c['dsn'] !== $tried && !in_array($c['dsn'], self::$triedDsn, true)) {
                self::$triedDsn[] = $c['dsn'];
                return $c;
            }
        }
        return null;
    }

    /** Spend one connection attempt from this process's budget. False when it is used up. */
    private static function spend(bool $web): bool
    {
        if ($web) {
            $max = max(1, (int) (self::$cfg['connect_budget'] ?? 2));
            if (self::$budgetUsed >= $max) {
                return false;
            }
            self::$budgetUsed++;
            return true;
        }
        $max = max(1, (int) (self::$cfg['cli_connect_budget'] ?? 6));
        $now = microtime(true);
        self::$cliAttempts = array_values(array_filter(self::$cliAttempts, static fn (float $t): bool => $t > $now - 60));
        if (count(self::$cliAttempts) >= $max) {
            return false;
        }
        self::$cliAttempts[] = $now;
        return true;
    }

    /** @return resource|false the probe lock, or false when another request is already probing */
    private static function takeProbe()
    {
        $dir = dirname(__DIR__) . '/storage/cache';
        $fh = (is_dir($dir) || @mkdir($dir, 0775, true)) ? @fopen($dir . '/db-probe.lock', 'c') : false;
        if ($fh === false) {
            return false;                                  // no lock file: be conservative, do not retry
        }
        if (!flock($fh, LOCK_EX | LOCK_NB)) {
            fclose($fh);
            return false;
        }
        return $fh;
    }

    private static function cooldownFile(): string
    {
        return dirname(__DIR__) . '/storage/cache/db-cooldown.json';
    }

    /** Start (or lengthen) the cooldown: 1 s, doubling to db.cooldown_max while refusals continue, plus up to 1 s of jitter. */
    private static function startCooldown(): void
    {
        $c = self::cooldownState();
        if ($c['until'] > time()) {
            return;                                        // already running (another request started it)
        }
        $fails = $c['fails'] + 1;
        $wait = min(max(1, (int) (self::$cfg['cooldown_max'] ?? 30)), 2 ** min(5, $fails - 1)) + mt_rand(0, 1000) / 1000;
        $f = self::cooldownFile();
        $tmp = $f . '.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, (string) json_encode(['until' => (int) ceil(time() + $wait), 'fails' => $fails, 'since' => $c['fails'] > 0 ? ($c['since'] ?? time()) : time()]), LOCK_EX) !== false) {
            @rename($tmp, $f) || @unlink($tmp);
        }
    }

    /**
     * Close this process's connection now (long work without the database follows: a site crawl, a backup upload, an
     * external API call). The session slot on the server is freed instead of idling until wait_timeout closes it under
     * us ("server has gone away"); the next statement opens a new connection (within the budget).
     */
    public static function release(): void
    {
        if (self::$pdo instanceof PDO && !self::$pdo->inTransaction()) {
            self::$pdo = null;
            self::$memo = [];
        }
    }

    /** Tests: forget this process's spent budget. */
    public static function resetBudget(): void
    {
        self::$budgetUsed = 0;
        self::$cliAttempts = [];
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

    /** Is a connection open right now (without opening one)? */
    public static function isOpen(): bool
    {
        return self::$pdo instanceof PDO;
    }

    /** Is the database configured in this process (configure() or connect() ran)? */
    public static function isConfigured(): bool
    {
        return self::$cfg !== [];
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
        'article_activity_logs', 'article_revisions', 'article_revision_fields', 'robots_history', 'article_assignments', 'article_comments', 'article_comment_replies',
        // editorial bookkeeping and image variants that are not part of any page; comments drop only their story (Comments::syncCount)
        'article_events', 'article_collaborators', 'media_metadata', 'media_derivatives', 'media_trash', 'media_folders', 'media_categories', 'media_category_map', 'comments'];
    /** Columns that only count: a reader's view or like changes no page worth rebuilding. */
    private const COUNTERS = ['views', 'likes', 'shares', 'comment_count', 'last_login', 'push_sent_at', 'hits', 'last_hit',
        'optimize_status', 'optimized_at', 'optimize_error', 'updated_at'];   // the media queue's own progress marks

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

    /** True for read-only statements, session settings, transaction control and read-only CTE SELECTs. */
    private static function isReadStatement(string $sql): bool
    {
        $s = ltrim($sql);
        if (preg_match('/^(SELECT|SHOW|SET|DESCRIBE|EXPLAIN|START|BEGIN|COMMIT|ROLLBACK|SAVEPOINT|RELEASE|DO|CREATE)\b/i', $s)) {
            return true;
        }
        if (!preg_match('/^WITH\b/i', $s)) {
            return false;
        }
        // Walk past WITH [RECURSIVE] name AS (...), ... and inspect the main keyword after the final ')'.
        $len = strlen($s);
        $depth = 0;
        $seenParen = false;
        $quote = '';
        for ($i = 0; $i < $len; $i++) {
            $ch = $s[$i];
            if ($quote !== '') {
                if ($ch === '\\' && $quote !== '`') {
                    $i++;
                } elseif ($ch === $quote) {
                    if ($i + 1 < $len && $s[$i + 1] === $quote) {
                        $i++;
                    } else {
                        $quote = '';
                    }
                }
                continue;
            }
            if ($ch === '\'' || $ch === '"' || $ch === '`') {
                $quote = $ch;
            } elseif ($ch === '(') {
                $depth++;
                $seenParen = true;
            } elseif ($ch === ')') {
                if ($depth > 0) {
                    $depth--;
                }
                if ($seenParen && $depth === 0) {
                    $rest = ltrim(substr($s, $i + 1));
                    // Skip the optional column list `cte(col, ...)` before `AS (...)` and comma-separated CTEs.
                    if ($rest !== '' && ($rest[0] === ',' || preg_match('/^AS\b/i', $rest))) {
                        continue;
                    }
                    return (bool) preg_match('/^(?:\(\s*)?SELECT\b/i', $rest);
                }
            }
        }
        return false;
    }

    /** Forget remembered reads after a write, and drop cached pages when the write changes what readers see. Called for every statement. */
    public static function afterWrite(string $sql): void
    {
        if (self::isReadStatement($sql)) {
            return;                                       // reads, session settings, transaction control, CREATE TABLE IF NOT EXISTS, WITH ... SELECT
        }
        self::$memo = [];
        if (self::$quiet) {
            return;
        }
        if (preg_match('/^\s*(RENAME|DROP|TRUNCATE|ALTER|LOAD\s+DATA)\b/i', $sql)) {
            if (class_exists(PageCache::class)) {
                PageCache::flush('schema');               // a restore swapping tables, a migration: everything may have changed
            }
            return;
        }
        // Every real write shape this codebase uses: plain, `db`.`table`-qualified, aliased and multi-table forms, and
        // DELETE with an alias list (DELETE x FROM …). Leading comments are skipped. Anything still unrecognised is
        // logged (caller + redacted statement) and flushed globally: correct by default, visible in the log.
        $lead = preg_replace('/^\s*(?:--[^\n]*\n\s*)?(?:\/\*.*?\*\/\s*)*/', '', $sql) ?? $sql;
        $tbl = '`?(?:[a-z0-9_]+\.)?([a-z0-9_]+)`?';
        if (!preg_match('/^\s*(?:INSERT(?:\s+IGNORE)?\s+INTO|REPLACE\s+INTO|UPDATE(?:\s+IGNORE)?|DELETE\s+FROM)\s+' . $tbl . '/i', $lead, $m)
            && !preg_match('/^\s*DELETE\s+(?:`?[a-z0-9_]+`?\s+(?:`?[a-z0-9_]+`?\s*,?\s*)*FROM\s+)?' . $tbl . '/i', $lead, $m)
            && !preg_match('/^\s*INSERT\s+INTO\s+' . $tbl . '/i', $lead, $m)) {
            if (class_exists(PageCache::class)) {
                self::noteUnparsedWrite($sql);
                PageCache::flush('write:unparsed');       // a write this parser does not understand: be safe, and say so (below)
            }
            return;
        }
        $table = strtolower($m[1]);
        // Request-scoped slug maps (Pages::bySlug, Categories::findBySlug) must not outlive a write to their table.
        if ($table === 'pages' && class_exists(Pages::class)) {
            Pages::forgetBySlugCache();
        } elseif ($table === 'categories' && class_exists(Categories::class)) {
            Categories::forgetBySlugCache();
        }
        if (in_array($table, self::INVISIBLE_TABLES, true) || str_starts_with($table, 'rt_') || !class_exists(PageCache::class)) {
            return;
        }
        if (StoryInvalidation::absorbs($table)) {
            return;                                       // inside a story change: StoryInvalidation drops what it made stale, once, when it ends
        }
        if (preg_match('/^\s*UPDATE\b/i', $sql)) {
            // UPDATE ... SET views = views + 1 (or only counter columns): not a content change. (The old
            // stripos()===0 test missed leading whitespace/comments and flushed the whole site for a counter tick.)
            if (preg_match('/\bSET\s+(.*?)(?:\bWHERE\b|$)/is', $sql, $sm)) {
                $cols = [];
                foreach (explode(',', $sm[1]) as $assign) {
                    if (preg_match('/^\s*`?(?:[a-z0-9_]+\.)?([a-z0-9_]+)`?\s*=/i', $assign, $cm)) {
                        $cols[] = strtolower($cm[1]);
                    }
                }
                if ($cols !== [] && array_diff($cols, self::COUNTERS) === []) {
                    return;
                }
            }
        }
        PageCache::flush('write:' . $table);
    }

    /** Log a write the classifier could not place (caller + redacted, truncated statement) so it can be taught — never values. */
    private static function noteUnparsedWrite(string $sql): void
    {
        try {
            $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 12);
            $caller = '';
            foreach ($trace as $f) {
                $file = (string) ($f['file'] ?? '');
                if ($file !== '' && !str_ends_with($file, '/Database.php') && !str_ends_with($file, '/DbStatement.php')) {
                    $caller = basename($file) . ':' . (int) ($f['line'] ?? 0);
                    break;
                }
            }
            $short = AppErrors::redact(mb_substr((string) preg_replace('/\s+/', ' ', trim($sql)), 0, 160));
            @file_put_contents(dirname(__DIR__) . '/storage/logs/unparsed-writes.log', date('c') . '|' . $caller . '|' . $short . "\n", FILE_APPEND | LOCK_EX);
        } catch (\Throwable) {
        }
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
