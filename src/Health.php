<?php

declare(strict_types=1);

namespace App;

/**
 * Real health information for Admin → System → Reliability. Nothing here runs on public requests.
 *
 * report() is cheap (a handful of indexed queries, file reads and one local disk query) and cached for 60 seconds, so
 * opening or refreshing the admin page cannot add load. report(true) also runs the live checks (a TCP connection to the
 * SMTP server, a cache write/read round trip); it is run only when an administrator asks for it.
 *
 * Each component answers: status (healthy | warning | critical), a one-line detail with the actual numbers, and the
 * fix when it is not healthy.
 */
final class Health
{
    public const OK = 'healthy';
    public const WARN = 'warning';
    public const CRIT = 'critical';

    /**
     * @return array{at:string,live:bool,overall:string,components:array<string,array{label:string,status:string,detail:string,fix:string}>,cron:array<string,mixed>,jobs:array<string,mixed>,app:array<string,mixed>,circuits:list<array<string,mixed>>}
     */
    public static function report(bool $live = false): array
    {
        if (!$live) {
            $hit = Cache::get('health_report_v1');
            if (is_array($hit)) {
                return $hit;
            }
        }
        $c = [];
        $put = static function (string $key, string $label, string $status, string $detail, string $fix = '') use (&$c): void {
            $c[$key] = ['label' => $label, 'status' => $status, 'detail' => $detail, 'fix' => $fix];
        };
        $safe = static function (string $key, string $label, callable $fn) use ($put): void {
            try {
                $fn($put);
            } catch (\Throwable $e) {
                $put($key, $label, self::CRIT, 'The check itself failed: ' . AppErrors::redact($e->getMessage()), 'See Error Pages → Application errors.');
            }
        };

        $since = time() - 86400;
        $ev = AppErrors::summary($since);
        $cron = [];
        $jobs = [];
        $circuits = [];

        $safe('php', 'PHP runtime', static function (callable $put) use ($ev): void {
            $mem = self::bytes((string) ini_get('memory_limit'));
            $peak = memory_get_peak_usage(true);
            $missing = array_values(array_filter(['pdo_mysql', 'mbstring', 'json', 'openssl'], static fn (string $x): bool => !extension_loaded($x)));
            $fatals = (int) ($ev['by_category']['php'] ?? 0);
            $detail = 'PHP ' . PHP_VERSION . ', memory limit ' . ($mem > 0 ? self::mb($mem) : 'unlimited') . ', time limit ' . ((int) ini_get('max_execution_time') ?: 'none') . ' s, this request used ' . self::mb($peak)
                . ($fatals > 0 ? ', ' . $fatals . ' PHP error(s) in 24 h' : '');
            if ($missing !== []) {
                $put('php', 'PHP runtime', self::CRIT, $detail . '. Missing extensions: ' . implode(', ', $missing), 'Enable them in hPanel → PHP Configuration.');
            } elseif (PHP_VERSION_ID < 80100) {
                $put('php', 'PHP runtime', self::WARN, $detail, 'Use PHP 8.1 or newer (8.3 recommended).');
            } elseif ($fatals > 0) {
                $put('php', 'PHP runtime', self::WARN, $detail, 'Open Error Pages → Application errors for the file and line.');
            } elseif ($mem > 0 && $mem < 128 * 1048576) {
                $put('php', 'PHP runtime', self::WARN, $detail, 'Raise memory_limit to at least 128M in hPanel → PHP Configuration.');
            } else {
                $put('php', 'PHP runtime', self::OK, $detail);
            }
        });

        $safe('database', 'Database connection', static function (callable $put) use ($ev): void {
            $t = microtime(true);
            Database::scalar('SELECT 1');
            $ms = (int) round((microtime(true) - $t) * 1000);
            $detail = 'Connected, answered in ' . $ms . ' ms';
            $fix = '';
            $level = $ms > 1000 ? self::CRIT : ($ms > 200 ? self::WARN : self::OK);
            // This account's sessions and the whole server's are two different numbers, never compared (see dbSessions()).
            $ss = self::dbSessions();
            if ($ss['total'] === null) {
                $detail .= '; open sessions of this account: not available on this hosting environment';
            } else {
                $detail .= '; this account: ' . $ss['total'] . ' open session(s), ' . $ss['busy'] . ' working, ' . $ss['idle_long'] . ' idle for over a minute'
                    . ($ss['limit'] !== null && $ss['limit'] > 0 ? ' (limit ' . $ss['limit'] . ' for this account)' : ($ss['limit'] === null ? ' (the account limit is not available on this hosting environment)' : ' (no per-account limit reported)'));
            }
            if ($ss['server_threads'] !== null) {
                $detail .= '; whole database server, all accounts: ' . $ss['server_threads'] . ' session(s)' . ($ss['server_limit'] !== null ? ' (server limit ' . $ss['server_limit'] . ')' : '');
            }
            if ($ss['total'] !== null && (int) $ss['limit'] > 0 && $ss['total'] / $ss['limit'] >= 0.8) {
                $level = self::worse($level, self::WARN);
                $fix = $ss['idle_long'] > $ss['total'] / 2
                    ? 'Most of these sessions are idle for over a minute: they are held by something that does not close its connection (another application using the same database user, or a stuck process). Hostinger closes them after wait_timeout.'
                    : 'This account is close to its limit of simultaneous connections. Look for long requests (Reliability → slow requests) and long cron work.';
            }
            $fails = (int) ($ev['by_category']['database'] ?? 0);
            if ($fails > 0) {
                $detail .= '; ' . $fails . ' database error(s) in 24 h';
                $level = self::worse($level, self::WARN);
                $fix = $fix ?: 'Open Error Pages → Application errors (category database).';
            }
            $put('database', 'Database connection', $level, $detail, $fix);
        });

        $safe('queries', 'Database queries', static function (callable $put) use ($ev): void {
            $t = microtime(true);
            Database::select("SELECT id, title, slug FROM articles WHERE status = 'published' ORDER BY published_at DESC LIMIT 20");
            $a = (int) round((microtime(true) - $t) * 1000);
            $t = microtime(true);
            Database::scalar("SELECT COUNT(*) FROM jobs WHERE status IN ('pending','scheduled','retry_pending') AND available_at <= NOW()");
            $b = (int) round((microtime(true) - $t) * 1000);
            $slow = (int) ($ev['by_category']['slow'] ?? 0);
            $detail = 'Latest-stories query ' . $a . ' ms, job queue query ' . $b . ' ms; ' . $slow . ' slow request(s) in 24 h';
            $lvl = max($a, $b) > 1000 ? self::CRIT : (max($a, $b) > 250 || $slow >= 20 ? self::WARN : self::OK);
            $put('queries', 'Database queries', $lvl, $detail, $lvl === self::OK ? '' : 'Slow queries on an idle site usually mean the database server is overloaded: check hPanel → Databases and the account resource usage.');
        });

        $safe('cron', 'Cron execution', static function (callable $put) use (&$cron): void {
            $cron = Jobs\Ticks::summary();
            $age = $cron['age_seconds'];
            if ($age === null) {
                $put('cron', 'Cron execution', self::WARN, 'No cron tick has been recorded yet.', 'Add the cron job from Admin → Hosting & Server (every minute).');
                return;
            }
            $detail = 'Last good tick ' . self::ago((int) $age) . ' ago (' . $cron['last_ok']['source'] . ', ' . $cron['last_ok']['seconds'] . ' s); ' . $cron['missed_24h'] . ' missed, ' . $cron['aborted_24h'] . ' aborted, ' . $cron['locked_24h'] . ' skipped as busy in 24 h';
            $int = Jobs\Ticks::interval();
            if ($age > max(600, $int * 10)) {
                $put('cron', 'Cron execution', self::CRIT, $detail, 'The cron job is not running. Check hPanel → Advanced → Cron Jobs; scheduled stories and queued jobs wait until it runs (they are not lost).');
            } elseif ($age > $int * 3 || $cron['aborted_24h'] > 0 || $cron['missed_24h'] > 3) {
                $put('cron', 'Cron execution', self::WARN, $detail, 'Ticks arrive late or runs are being stopped. A run that is killed usually hit a time or resource limit: see the tick list below.');
            } else {
                $put('cron', 'Cron execution', self::OK, $detail);
            }
        });

        $safe('jobs', 'Background jobs', static function (callable $put) use (&$jobs): void {
            $jobs = Jobs\Queue::stats();
            $n = $jobs['counts'];
            $stale = (int) Database::scalar("SELECT COUNT(*) FROM jobs WHERE status = 'processing' AND lease_expires_at < NOW()");
            $jobs['stale_processing'] = $stale;
            $detail = $n['pending'] + $n['scheduled'] . ' waiting, ' . $n['processing'] . ' running, ' . $n['retry_pending'] . ' retrying, ' . $n['failed'] . ' failed, ' . $n['dead_letter'] . ' dead letter, ' . $jobs['overdue'] . ' overdue; average run ' . $jobs['avg_ms'] . ' ms';
            if ($stale > 0 || $jobs['overdue'] > 20) {
                $put('jobs', 'Background jobs', self::CRIT, $detail, 'Jobs are not being picked up. Check Cron execution; stale jobs are recovered on the next tick.');
            } elseif ($jobs['overdue'] > 0 || $n['failed'] + $n['dead_letter'] > 0) {
                $put('jobs', 'Background jobs', self::WARN, $detail, 'Open the job list below: failed and dead-letter jobs keep their data and can be retried.');
            } else {
                $put('jobs', 'Background jobs', self::OK, $detail);
            }
        });

        $safe('publishing', 'Publishing queue', static function (callable $put) use (&$circuits): void {
            $late = (int) Database::scalar("SELECT COUNT(*) FROM articles WHERE status = 'scheduled' AND published_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE)");
            $next = Database::scalar("SELECT MIN(published_at) FROM articles WHERE status = 'scheduled' AND published_at > NOW()");
            $social = Database::selectOne("SELECT SUM(status IN ('failed','dead_letter')) bad, SUM(status IN ('pending','scheduled','retry_pending')) waiting FROM jobs WHERE type = 'social.publish'");
            $circuits = Jobs\Circuit::all();
            $open = array_values(array_filter($circuits, static fn (array $r): bool => $r['state'] !== 'closed'));
            $detail = $late . ' scheduled stor' . ($late === 1 ? 'y' : 'ies') . ' overdue, next scheduled: ' . ($next ? (string) $next : 'none')
                . '; social posts: ' . (int) ($social['waiting'] ?? 0) . ' waiting, ' . (int) ($social['bad'] ?? 0) . ' need attention'
                . ($open ? '; paused services: ' . implode(', ', array_map(static fn (array $r): string => (string) $r['service'], $open)) : '');
            if ($late > 0) {
                $put('publishing', 'Publishing queue', self::CRIT, $detail, 'Scheduled stories are published by cron (or by the next page visit). Check Cron execution.');
            } elseif ((int) ($social['bad'] ?? 0) > 0 || $open) {
                $put('publishing', 'Publishing queue', self::WARN, $detail, 'A post failed or a service is paused after repeated failures. Failed posts keep their caption and image: fix the cause, then retry.');
            } else {
                $put('publishing', 'Publishing queue', self::OK, $detail);
            }
        });
        $circuits = $circuits ?: self::circuitsSafe();

        $safe('media', 'Media storage', static function (callable $put): void {
            $dir = APP_ROOT . '/assets/uploads';
            $free = @disk_free_space($dir) ?: 0;
            $total = @disk_total_space($dir) ?: 0;
            $writable = is_dir($dir) && is_writable($dir);
            // a failed job for a file that is no longer in the library (trashed or deleted since) is not a media problem
            $failed = (int) Database::scalar("SELECT COUNT(*) FROM media_jobs j JOIN media m ON m.id = j.media_id AND m.status = 'active' WHERE j.status = 'failed'");
            $obsolete = (int) Database::scalar("SELECT COUNT(*) FROM media_jobs j LEFT JOIN media m ON m.id = j.media_id WHERE j.status = 'failed' AND (m.id IS NULL OR m.status <> 'active')");
            $pct = $total > 0 ? $free / $total * 100 : 100;
            $detail = 'Uploads folder ' . ($writable ? 'writable' : 'NOT writable') . ', ' . ($total > 0 ? self::mb((int) $free) . ' free (' . round($pct) . ' %)' : 'free space unknown') . ', ' . $failed . ' failed media job(s)' . ($obsolete > 0 ? ' (' . $obsolete . ' more for files no longer in the library: not a problem, shown in Media Library → Jobs)' : '');
            if (!$writable || ($total > 0 && ($pct < 3 || $free < 100 * 1048576))) {
                $put('media', 'Media storage', self::CRIT, $detail, !$writable ? 'Make assets/uploads writable (permissions 755/775).' : 'Free disk space: delete unused uploads and old backups.');
            } elseif (($total > 0 && ($pct < 10 || $free < 500 * 1048576)) || $failed > 0) {
                $put('media', 'Media storage', self::WARN, $detail, $failed > 0 ? 'Open Media Library → Jobs for the failed image jobs.' : 'Disk space is getting low.');
            } else {
                $put('media', 'Media storage', self::OK, $detail);
            }
        });

        $safe('smtp', 'SMTP', static function (callable $put) use ($live, $ev): void {
            $m = Mailer::config();
            $bad = (int) ($ev['by_category']['smtp'] ?? 0);
            if ($m['transport'] !== 'smtp') {
                $put('smtp', 'SMTP', self::OK, 'No SMTP server configured: e-mail goes through PHP mail(). Publishing never depends on e-mail.');
                return;
            }
            $detail = $m['host'] . ':' . $m['port'] . ' (' . $m['encryption'] . ')' . ($bad > 0 ? ', ' . $bad . ' send failure(s) in 24 h' : '');
            if ($live) {
                $errno = 0;
                $err = '';
                $t = microtime(true);
                $fp = @stream_socket_client(($m['encryption'] === 'ssl' ? 'ssl://' : 'tcp://') . $m['host'] . ':' . $m['port'], $errno, $err, 4);
                if ($fp === false) {
                    $put('smtp', 'SMTP', self::WARN, $detail . '; connection failed: ' . $err . ' (' . $errno . ')', 'Check the mail server settings in Hosting & Server → Email. Articles still publish.');
                    return;
                }
                fclose($fp);
                $detail .= '; connected in ' . (int) round((microtime(true) - $t) * 1000) . ' ms';
            } else {
                $detail .= '; connection is tested on "Run live checks"';
            }
            $put('smtp', 'SMTP', $bad > 0 ? self::WARN : self::OK, $detail, $bad > 0 ? 'Open Error Pages → Application errors (category smtp).' : '');
        });

        $safe('cache', 'Cache', static function (callable $put) use ($live): void {
            $dir = APP_ROOT . '/storage/cache';
            $ok = is_dir($dir) && is_writable($dir);
            $n = 0;
            if (is_dir($dir)) {
                foreach (new \FilesystemIterator($dir, \FilesystemIterator::SKIP_DOTS) as $f) {
                    if (++$n >= 20000) {
                        break;
                    }
                }
            }
            $detail = 'storage/cache ' . ($ok ? 'writable' : 'NOT writable') . ', ' . ($n >= 20000 ? '20000+' : $n) . ' entries';
            if ($live && $ok) {
                $k = 'health_probe_' . bin2hex(random_bytes(3));
                Cache::put($k, ['v' => 1], 30);
                $round = Cache::get($k) === ['v' => 1];
                Cache::forget($k);
                $detail .= $round ? '; write/read test passed' : '; write/read test FAILED';
                $ok = $ok && $round;
            }
            $put('cache', 'Cache', $ok ? ($n >= 20000 ? self::WARN : self::OK) : self::WARN, $detail . ($ok ? '' : '. The site works without cache, only slower'), $ok ? ($n >= 20000 ? 'Clear the cache in System → Cache Management.' : '') : 'Make storage/cache writable.');
        });

        $safe('updates', 'Update service', static function (callable $put): void {
            $s = Update\Checker::status();
            if (!Update\Config::autoCheck()) {
                $put('updates', 'Update service', self::OK, 'Automatic update checks are off.');
                return;
            }
            $at = (int) ($s['checked_at'] ?? 0);
            $err = (string) ($s['error'] ?? '');
            $detail = $at > 0 ? 'Last check ' . self::ago(time() - $at) . ' ago' : 'Never checked';
            if ($err !== '') {
                $put('updates', 'Update service', self::WARN, $detail . '; last answer: ' . mb_substr($err, 0, 160) . '. The site runs normally; the check is repeated automatically.', 'Usually a temporary GitHub or network problem.');
            } elseif ($at > 0 && time() - $at > 7 * 86400) {
                $put('updates', 'Update service', self::WARN, $detail, 'No check for a week: cron may not be running.');
            } else {
                $put('updates', 'Update service', self::OK, $detail);
            }
        });

        $safe('crawlers', 'Search-engine access', static function (callable $put): void {
            $r = Database::selectOne("SELECT COALESCE(SUM(occurrences), 0) n, MAX(last_seen) last FROM error_log_entries
                                       WHERE code = 403 AND last_seen > DATE_SUB(NOW(), INTERVAL 7 DAY)
                                         AND url IN ('/', '/robots.txt', '/sitemap.xml', '/news-sitemap.xml', '/feed', '/feed.xml')");
            $n = (int) ($r['n'] ?? 0);
            if ($n === 0) {
                $put('crawlers', 'Search-engine access', self::OK, 'The home page, robots.txt and the sitemaps were not refused in the last 7 days.');
                return;
            }
            $put('crawlers', 'Search-engine access', self::WARN, $n . ' request(s) for the home page, robots.txt or a sitemap were answered 403 in 7 days (last ' . (string) $r['last'] . ').',
                'The CMS never answers 403 for these. The web server, Hostinger\'s bot or AI-crawler protection or a firewall (ModSecurity / Imunify360) did, before the CMS ran. Error Pages → Error log shows the browser or robot name; if it is Googlebot or Bingbot, allow it in hPanel → Security.');
        });

        $safe('sessions', 'Sign-in & sessions', static function (callable $put): void {
            $fails = (int) Database::scalar('SELECT COUNT(*) FROM login_attempts WHERE created_at > DATE_SUB(NOW(), INTERVAL 1 DAY)');
            $detail = $fails . ' failed sign-in(s) in 24 h; session idle limit ' . (int) ini_get('session.gc_maxlifetime') . ' s';
            $ranges = TrustedProxies::ranges();
            // Evidence, not a guess from this request's headers: how many different CONNECTING addresses the site's own
            // requests came from in 24 hours (salted hashes in the request statistics). Behind a proxy or CDN almost every
            // request arrives from a handful of addresses; without one, visitors arrive from many.
            $st = DbStats::summary(24);
            $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
            $forwarded = (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '') !== '' || (string) ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? '') !== '';
            $behind = $st['requests'] >= 200 && $st['remotes'] > 0 && $st['remotes'] <= 3;
            $trustedHere = $ranges !== [] && TrustedProxies::contains($remote, $ranges);
            $evidence = $st['requests'] > 0 ? $st['requests'] . ' requests in 24 h came from ' . $st['remotes'] . ' different connecting address(es)' : 'no request statistics yet';
            if ($ranges === [] && $behind) {
                $put('sessions', 'Sign-in & sessions', self::WARN, $detail . '; ' . $evidence . ': a proxy or CDN is in front of the site and no trusted proxy is set',
                    'Every visitor is then seen with the proxy\'s address, so sign-in throttling is shared by all of them. Add the proxy\'s ranges in Hosting & Server → Trusted proxies (for Cloudflare: "Load Cloudflare ranges"); ask the host for its proxy ranges otherwise.');
            } elseif ($ranges === [] && $forwarded) {
                $put('sessions', 'Sign-in & sessions', self::OK, $detail . '; ' . $evidence . ', so no proxy is in front of the site. Your own request carries a forwarded-address header from '
                    . $remote . ': that comes from your network (an office or provider proxy), not from the site; it is ignored, which is correct. Do not add it as a trusted proxy.');
            } elseif ($ranges !== [] && $behind && !$trustedHere && $remote !== '') {
                $put('sessions', 'Sign-in & sessions', self::WARN, $detail . '; ' . count($ranges) . ' trusted proxy range(s) set, but this request came from ' . $remote . ', which is not one of them, and ' . $evidence,
                    'The proxy in front of the site may use other addresses than the ones listed. Check Hosting & Server → Trusted proxies.');
            } else {
                $put('sessions', 'Sign-in & sessions', $fails > 100 ? self::WARN : self::OK, $detail . ($ranges !== [] ? '; ' . count($ranges) . ' trusted proxy range(s)' . ($trustedHere ? ', this request came through one of them' : '') : ($st['requests'] >= 200 ? '; no trusted proxy (none needed: ' . $evidence . ')' : '; no trusted proxy (' . $evidence . ', too few to tell whether a proxy is in front)')),
                    $fails > 100 ? 'Many failed sign-ins: likely automated guessing; throttling is active per address.' : '');
            }
        });

        $statuses = array_column($c, 'status');
        $overall = in_array(self::CRIT, $statuses, true) ? self::CRIT : (in_array(self::WARN, $statuses, true) ? self::WARN : self::OK);

        $app = [
            'window_hours' => 24,
            'http_500' => (int) ($ev['by_status'][500] ?? 0),
            'http_503' => (int) ($ev['by_status'][503] ?? 0),
            'database_failures' => (int) ($ev['by_category']['database'] ?? 0),
            'slow_requests' => (int) ($ev['by_category']['slow'] ?? 0),
            'failed_jobs' => (int) ($ev['by_category']['job'] ?? 0),
            'cron_errors' => (int) ($ev['by_category']['cron'] ?? 0),
            'auth_infrastructure' => (int) ($ev['by_category']['auth'] ?? 0),
            'failed_logins' => (int) self::safeScalar('SELECT COUNT(*) FROM login_attempts WHERE created_at > DATE_SUB(NOW(), INTERVAL 1 DAY)'),
        ];

        $out = ['at' => date('c'), 'live' => $live, 'overall' => $overall, 'components' => $c, 'cron' => $cron, 'jobs' => $jobs, 'app' => $app, 'circuits' => $circuits];
        if (!$live) {
            Cache::put('health_report_v1', $out, 60);
        }
        return $out;
    }

    /** @return list<array<string,mixed>> */
    private static function circuitsSafe(): array
    {
        try {
            return Jobs\Circuit::all();
        } catch (\Throwable) {
            return [];
        }
    }

    private static function safeScalar(string $sql): mixed
    {
        try {
            return Database::scalar($sql);
        } catch (\Throwable) {
            return 0;
        }
    }

    private static function bytes(string $v): int
    {
        $v = trim($v);
        if ($v === '' || $v === '-1') {
            return 0;
        }
        $n = (int) $v;
        return match (strtolower(substr($v, -1))) {
            'g' => $n * 1073741824,
            'm' => $n * 1048576,
            'k' => $n * 1024,
            default => $n,
        };
    }

    private static function mb(int $b): string
    {
        return $b >= 1073741824 ? round($b / 1073741824, 1) . ' GB' : round($b / 1048576) . ' MB';
    }

    private static function ago(int $s): string
    {
        return $s < 90 ? $s . ' s' : ($s < 5400 ? round($s / 60) . ' min' : ($s < 172800 ? round($s / 3600, 1) . ' h' : round($s / 86400) . ' days'));
    }

    /** The worse of two statuses. */
    private static function worse(string $a, string $b): string
    {
        $rank = [self::OK => 0, self::WARN => 1, self::CRIT => 2];
        return $rank[$a] >= $rank[$b] ? $a : $b;
    }

    /**
     * Database sessions, each value null when this hosting does not let the account read it (PROCESSLIST and SHOW
     * VARIABLES can be denied on shared hosting).
     *  - total / busy / idle_long / max_idle / hosts: this database user's own sessions (information_schema.PROCESSLIST
     *    shows an account without the PROCESS privilege only its own), against limit = max_user_connections;
     *  - server_threads / server_limit: Threads_connected and max_connections of the whole server, every customer on it.
     *    On shared hosting that is mostly other accounts; it is information, never compared with this account's limit.
     * @return array{total:?int,busy:?int,idle_long:?int,max_idle:?int,hosts:?int,limit:?int,server_threads:?int,server_limit:?int}
     */
    public static function dbSessions(): array
    {
        $o = ['total' => null, 'busy' => null, 'idle_long' => null, 'max_idle' => null, 'hosts' => null, 'limit' => null, 'server_threads' => null, 'server_limit' => null];
        $try = static function (callable $f) {
            try {
                return $f();
            } catch (\Throwable) {
                return null;
            }
        };
        $own = $try(static fn () => Database::selectOne("SELECT COUNT(*) total, SUM(COMMAND <> 'Sleep') busy, SUM(COMMAND = 'Sleep' AND TIME >= 60) idle_long,
            MAX(CASE WHEN COMMAND = 'Sleep' THEN TIME ELSE 0 END) max_idle, COUNT(DISTINCT SUBSTRING_INDEX(HOST, ':', 1)) hosts
            FROM information_schema.PROCESSLIST WHERE USER = SUBSTRING_INDEX(CURRENT_USER(), '@', 1)"));
        if (is_array($own) && (int) ($own['total'] ?? 0) > 0) {   // 0 rows means the list is hidden: this request itself is a session
            foreach (['total', 'busy', 'idle_long', 'max_idle', 'hosts'] as $k) {
                $o[$k] = (int) ($own[$k] ?? 0);
            }
        }
        $var = static fn (string $sql) => $try(static fn () => Database::selectOne($sql));
        $uc = $var("SHOW VARIABLES WHERE Variable_name = 'max_user_connections'");
        $mx = $var("SHOW VARIABLES WHERE Variable_name = 'max_connections'");
        $th = $var("SHOW STATUS WHERE Variable_name = 'Threads_connected'");
        $o['limit'] = is_array($uc) ? (int) $uc['Value'] : null;
        $o['server_limit'] = is_array($mx) ? (int) $mx['Value'] : null;
        $o['server_threads'] = is_array($th) ? (int) $th['Value'] : null;
        return $o;
    }
}
