<?php

declare(strict_types=1);

namespace App;

/**
 * The scheduled jobs, run by tools/cron.php (command-line cron: hPanel / cPanel "Cron Jobs") or by cron.php (the
 * same jobs over HTTPS with a secret token, for hosts without command-line cron and for external cron services).
 * Every minute is the intended schedule; each job also checks itself whether it is due.
 *
 *  1. publishes scheduled stories, live updates and web stories that are due; newsroom deadline reminders;
 *  2. sends queued and due push notifications (retries, log retention);
 *  3. Backup & Restore: rolls back a crashed restore, discards interrupted backups, cleans temporary files, runs a
 *     due scheduled backup, applies retention;
 *  4. CMS updates: rolls back an interrupted update, checks GitHub when due, installs when allowed;
 *  5. prunes old bulk-job reports and error-log entries; media library jobs and the Media Trash retention;
 *  6. rebuilds sitemap and feed files whose content changed; daily validation and site crawl.
 *
 * Two phases, each with its own exclusive lock, so slow work can never make the next tick miss its schedule:
 *
 *   fast  (storage/cache/cron.lock)        publishing, push notifications, the job queue (App\Jobs), media jobs.
 *                                          Bounded to about a minute; every tick runs it, even while a heavy run is working.
 *   heavy (storage/cache/cron-heavy.lock)  backups, update checks and installs, sitemaps, validation, the site crawl,
 *                                          retention. One at a time; a tick that finds it busy skips it and moves on.
 *
 * Every tick is recorded (App\Jobs\Ticks): start, end, duration, gap since the previous tick and, when the gap shows a
 * missed tick, its probable reason. Overdue jobs are picked up by the next fast phase (they are due by their time, not
 * by the tick that was meant to run them). Each step is isolated: a step that throws is logged and the others still run.
 * Heavy work that fails or is killed is not retried every minute: its attempt is stamped first and repeated after a
 * cool-down only. A web run has PHP's time limit: jobs that can take minutes (a scheduled backup, an automatic update)
 * run only when the limit can be lifted, otherwise they wait for a command-line run (Admin → Hosting & Server says so);
 * the site crawl runs from the command line only (it requests every page of the site).
 */
final class Cron
{
    /** Seconds a job needs at least before it is started in a time-limited web run. */
    private const LONG_JOB = 240;
    /** Seconds a web-called heavy phase may take at most (the host's own limit may be lower: timeBudget()). */
    private const WEB_HEAVY_MAX = 900;

    /**
     * @param array{web?:bool,validate?:bool,check_links?:int,log?:callable(string):void} $o
     * @return array{ran:bool,locked:bool,seconds:float,summary:array<string,mixed>,skipped:list<string>,log:list<string>}
     */
    public static function run(array $o = []): array
    {
        $web = !empty($o['web']);
        $lines = [];
        $log = static function (string $m) use (&$lines, $o): void {
            $lines[] = $m;
            if (isset($o['log']) && is_callable($o['log'])) {
                ($o['log'])($m);
            }
        };
        $dir = APP_ROOT . '/storage/cache';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $source = $web ? 'web' : 'cli';
        $lock = @fopen($dir . '/cron.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            try {
                Jobs\Ticks::locked($source);
            } catch (\Throwable) {
            }
            return ['ran' => false, 'locked' => true, 'seconds' => 0.0, 'summary' => [], 'skipped' => [], 'log' => ['another cron run is still working']];
        }
        $started = microtime(true);
        $summary = [];
        $skipped = [];
        $failures = 0;
        if ($web) {
            @ignore_user_abort(true);                         // a cron service that hangs up early does not stop the jobs
            if (Hosting::canCall('set_time_limit')) {
                @set_time_limit(self::WEB_HEAVY_MAX + 60);
            }
        }
        $hostBudget = $web ? Hosting::timeBudget() : 0;       // 0 = no limit from the host
        $budget = $web ? ($hostBudget === 0 ? self::WEB_HEAVY_MAX : $hostBudget) : 0;   // 0 = no limit (command line)
        $left = static fn (): float => $budget === 0 ? INF : $budget - (microtime(true) - $started) - 5;
        $long = static fn (): bool => $left() >= self::LONG_JOB;

        /**
         * One isolated step: its failure is logged and counted, the run goes on. Before a step the connection is tested
         * and replaced when a long step before it (a crawl, a backup, an HTTP call) let the server close it. When the
         * database cannot be reached at all, the remaining steps are skipped at once instead of each waiting for its
         * own connection timeout; nothing is lost: queued jobs and due stories wait in the database for the next tick.
         */
        $dbDown = false;
        $step = static function (string $name, callable $fn) use (&$failures, &$dbDown, $log) {
            if ($dbDown) {
                $log($name . ' skipped: the database is unreachable');
                return null;
            }
            try {
                Database::ensureAlive();
                return $fn();
            } catch (\Throwable $e) {
                $failures++;
                $log($name . ' FAILED: ' . $e->getMessage());
                AppErrors::event('cron', 'error', 'Cron step "' . $name . '" failed: ' . get_class($e) . ': ' . $e->getMessage(), ['at' => basename($e->getFile()) . ':' . $e->getLine()]);
                if ($e instanceof \PDOException && !$e instanceof DatabaseOutcomeUnknown && Database::isTransient($e)) {
                    try {
                        Database::reconnect();                // one try; if the server is really down the next steps are skipped
                    } catch (\Throwable) {
                        $dbDown = true;
                    }
                }
                return null;
            }
        };

        // ------------------------------------------------------------------ fast phase
        $tick = null;
        $jobsRun = $jobsFailed = $overdue = 0;
        try {
            try {
                $tick = Jobs\Ticks::begin($source);
                if ($tick['missed']) {
                    $log('missed tick recorded: ' . $tick['reason']);
                    AppErrors::event('cron', 'warning', 'Missed cron tick: ' . $tick['reason'], ['gap_s' => $tick['gap']]);
                }
            } catch (\Throwable $e) {                          // tables not created yet, or the database is struggling: the work itself still runs
                $log('tick log unavailable: ' . $e->getMessage());
            }

            $step('publishing', static function () use (&$summary, $log): void {
                $ids = Workflow::publishDue();
                $log('published ' . count($ids) . ($ids ? ': ' . implode(', ', $ids) : ''));
                $summary['published'] = count($ids);
            });
            $step('live updates and web stories', static function () use ($log): void {
                $lu = LiveBlogs::publishDue();
                $ws = WebStories::publishDue();
                $log('live updates published: ' . $lu . ', web stories published: ' . $ws);
            });

            // Newsroom: one reminder per assignment whose deadline is near (Admin → Newsroom Collaboration sets how near)
            $step('deadline reminders', static function () use ($log): void {
                $dl = Collab\Assignments::remindDeadlines();
                Collab\Notify::flush();
                if ($dl > 0) {
                    $log('deadline reminders: ' . $dl);
                }
            });

            // Push notifications: scheduled ones become due, the queue is sent (rate-limited, retries), old logs pruned daily.
            $step('push', static function () use ($left, $log): void {
                Settings::set('push_cron_last', date('c'));
                $pr = Push\Sender::run(min(40.0, max(5.0, $left() / 3)));
                if ($pr['notifications'] > 0) {
                    $log("push: {$pr['notifications']} notification(s), {$pr['sent']} delivered, {$pr['retry']} to retry, {$pr['failed']} failed, {$pr['expired']} expired");
                }
                if ((int) (Settings::raw('push_cleanup_at') ?? 0) < time() - 86400) {
                    Settings::set('push_cleanup_at', (string) time());
                    $log('push cleanup: ' . json_encode(Push\Notifications::cleanup()));
                }
            });

            // The job queue: due jobs, overdue jobs of a missed tick, retries, jobs left behind by a dead worker. Bounded.
            $step('job queue', static function () use (&$jobsRun, &$jobsFailed, &$overdue, $tick, $left, $log): void {
                $r = Jobs\Worker::run([
                    'seconds' => min(30.0, max(5.0, $left() / 3)), 'max_jobs' => 25,
                    'reason' => $tick !== null && $tick['missed'] ? $tick['reason'] : 'Not started at its scheduled time; picked up late by the next worker run',
                ]);
                $jobsRun = $r['run'];
                $jobsFailed = $r['failed'];
                $overdue = $r['overdue'];
                if ($r['run'] > 0 || $r['recovered'] > 0 || $r['overdue'] > 0 || $r['deferred'] > 0) {
                    $log('jobs: ' . $r['run'] . ' run, ' . $r['failed'] . ' failed or retrying, ' . $r['recovered'] . ' recovered after a lost worker, ' . $r['overdue'] . ' were overdue, ' . $r['deferred'] . ' deferred (service cooling down)');
                }
            });

            // Addresses that had a 404 / 410 entry and answered 200 since: their entries are marked resolved
            $step('error log status', static function () use ($log): void {
                $n = ErrorPages::applyResolved();
                if ($n > 0) {
                    $log('error log: ' . $n . ' entr' . ($n === 1 ? 'y' : 'ies') . ' now answer without an error');
                }
            });

            // Readings counted while pages came from the page cache are added to the stories' view counts
            $step('view counts', static function () use ($log): void {
                $n = ViewBuffer::flush();
                if ($n > 0) {
                    $log('view counts: ' . $n . ' reading(s) added');
                }
            });

            // Media library: background jobs (optimise, sizes, conversions, usage scans)
            $step('media jobs', static function () use ($left, $log): void {
                $ran = MediaJobs::run(40, min(30.0, max(5.0, $left() / 3)));
                if ($ran !== []) {
                    $failed = count(array_filter($ran, static fn ($j) => $j['status'] !== 'completed'));
                    $log('media jobs: ' . count($ran) . ' run, ' . $failed . ' failed or retrying');
                }
            });
        } finally {
            $fastSecs = round(microtime(true) - $started, 1);
            if ($tick !== null) {
                try {
                    Database::ensureAlive();
                    Jobs\Ticks::finish($tick['id'], $failures === 0 ? 'ok' : 'partial', $fastSecs, $jobsRun, $jobsFailed, $overdue, $failures > 0 ? $failures . ' step(s) failed; see the log' : '');
                } catch (\Throwable) {
                }
            }
            try {
                Database::ensureAlive();
                Settings::set('seo_cron_last', date('c'));     // "cron is alive": written as soon as the fast phase is done
            } catch (\Throwable) {
            }
            flock($lock, LOCK_UN);                            // the next tick may start its fast phase while the heavy phase works
            fclose($lock);
        }

        // ------------------------------------------------------------------ heavy phase
        $heavyLock = @fopen($dir . '/cron-heavy.lock', 'c');
        $heavyRan = false;
        if ($heavyLock !== false && flock($heavyLock, LOCK_EX | LOCK_NB)) {
            $heavyRan = true;
            try {
                self::heavy($o, $web, $budget, $left, $long, $step, $log, $summary, $skipped, $failures);
            } finally {
                flock($heavyLock, LOCK_UN);
                fclose($heavyLock);
            }
        } else {
            if ($heavyLock !== false) {
                fclose($heavyLock);
            }
            $log('heavy work (backups, updates, sitemaps, crawl) is still running from an earlier tick; skipped this time');
        }

        $secs = round(microtime(true) - $started, 1);
        try {
            Database::ensureAlive();
            Settings::set('cron_last', (string) json_encode(['at' => date('c'), 'source' => $source, 'seconds' => (int) ceil($secs),
                'skipped' => $skipped, 'budget' => $budget, 'fast_seconds' => $fastSecs, 'heavy' => $heavyRan ? 'ran' : 'busy', 'failures' => $failures], JSON_UNESCAPED_SLASHES));
            if ($skipped === [] && $web === false) {
                Settings::set('cron_backup_waiting', '');
            }
        } catch (\Throwable $e) {
            $log('could not record the run: ' . $e->getMessage());
        }
        return ['ran' => true, 'locked' => false, 'seconds' => $secs, 'summary' => $summary, 'skipped' => $skipped, 'log' => $lines];
    }

    /**
     * The heavy phase. Called with the heavy lock held.
     *
     * @param array<string,mixed> $o
     * @param array<string,mixed> $summary
     * @param list<string> $skipped
     */
    private static function heavy(array $o, bool $web, int $budget, \Closure $left, \Closure $long, \Closure $step, callable $log, array &$summary, array &$skipped, int &$failures): void
    {
        $t0 = microtime(true);
        try {
            Settings::set('cron_heavy_started', (string) time());
        } catch (\Throwable) {
        }
        /** Has $key's last attempt been longer ago than $cool seconds? (an attempt that crashed still counts: no retry every minute) */
        $cooled = static fn (string $key, int $cool): bool => (int) (Settings::raw($key) ?? 0) < time() - $cool;

        // Backup & Restore: roll back a crashed restore, discard interrupted backups, clean temporary files,
        // run a due scheduled backup (only with time for it) and apply retention
        $step('backup', static function () use ($long, $budget, &$skipped, $log): void {
            $canBackup = $long();
            if (!$canBackup && Backup\Scheduler::due()) {
                $skipped[] = 'scheduled backup';
                $log('scheduled backup: due, but this web request may run only ' . $budget . ' s; it runs from a command-line cron job');
                Settings::set('cron_backup_waiting', date('c'));
            }
            $bk = Backup\Scheduler::tick($canBackup);
            if (($bk['backup'] ?? null) !== null) {
                $log('backup #' . $bk['backup']['id'] . ': ' . ($bk['backup']['ok'] ? 'created' : 'failed: ' . $bk['backup']['error']));
            }
            if ($bk['pruned'] > 0) {
                $log('backups removed by retention: ' . $bk['pruned']);
            }
        });

        // CMS updates (Admin → Updates): roll back an interrupted update, check GitHub when due, install when the
        // administrator allowed this kind of release (never a major version) and there is time for it. A GitHub outage
        // is not an application failure: Checker::tick postpones the next check itself.
        $step('updates', static function () use ($long, $log): void {
            Update\Updater::recoverStale();
            $up = Update\Checker::tick($long());
            if ($up['checked']) {
                $log('update check: ' . ($up['error'] !== '' ? 'failed: ' . $up['error'] : 'ok'));
            }
            if ($up['installed'] !== null) {
                $log('automatic update installed: ' . $up['installed']);
            } elseif (!$up['checked'] && $up['error'] !== '') {
                $log('automatic update failed: ' . $up['error']);
            }
        });

        $step('cache files', static function () use ($log): void {
            $a = PageCache::prune();
            $b = Security\RateLimit::prune();
            $c = Cache::prune();
            if ($a + $b + $c > 0) {
                $log('cache files removed: ' . $a . ' page(s), ' . $b . ' limiter counter(s), ' . $c . ' data cache file(s)');
            }
        });

        // Still-failing error-log addresses are asked again what they answer (20 an hour, paced): an old 404 for a page that
        // works now is marked resolved instead of looking like a current fault
        $step('error log recheck', static function () use ($cooled, $log): void {
            if (!$cooled('error_log_recheck_at', 3600)) {
                return;
            }
            Settings::set('error_log_recheck_at', (string) time());
            Database::release();                          // HTTP requests to the site itself follow
            $r = ErrorPages::recheck([], 20);
            if ($r['checked'] > 0) {
                $log('error log recheck: ' . $r['checked'] . ' address(es), ' . $r['resolved'] . ' answer without an error now, ' . $r['failing'] . ' still fail');
            }
        });

        $step('retention', static function () use ($log): void {
            if (($bj = Bulk\Jobs::prune(30)) > 0) {
                $log('bulk job reports removed: ' . $bj);
            }
            // Error log retention (Admin → Error Pages → Options), at most once an hour
            if ((int) (Settings::raw('error_log_pruned') ?? 0) < time() - 3600) {
                $n = ErrorPages::prune();
                Settings::set('error_log_pruned', (string) time());
                $log('error log: removed ' . $n . ' old entries');
                $j = Jobs\Queue::prune(30);
                $t = Jobs\Ticks::prune(14);
                if ($j + $t > 0) {
                    $log('job history removed: ' . $j . ' job(s), ' . $t . ' tick record(s)');
                }
            }
        });

        // Media Trash retention, then old media job rows
        $step('media trash', static function () use ($log): void {
            if (MediaTrash::due()) {
                $c = MediaTrash::cleanup();
                $log('media trash: ' . $c['purged'] . ' deleted, ' . $c['kept'] . ' kept (still used or protected)');
            }
            MediaJobs::prune(14);
        });

        // Sitemaps and feeds: only stale files (changed content or older than their lifetime) are rebuilt
        $step('sitemaps', static function () use (&$summary, $log): void {
            try {
                $n = 0;
                $rebuilt = [];
                foreach (array_merge([['name' => 'sitemap.xml']], Sitemap::plan()) as $f) {
                    $before = SitemapStore::manifest()[$f['name']]['generated'] ?? 0;
                    Sitemap::file($f['name']);
                    if ((SitemapStore::manifest()[$f['name']]['generated'] ?? 0) !== $before) {
                        $rebuilt[] = $f['name'];
                    }
                    $n++;
                }
                $summary['rebuilt'] = $rebuilt;
                foreach (['rss', 'atom', 'json'] as $fmt) {
                    Feed::file($fmt, Feed::source());
                }
                $log("sitemaps checked: $n files, rebuilt " . count($rebuilt) . ($rebuilt ? ' (' . implode(', ', $rebuilt) . ')' : '') . ', feeds refreshed');
                if (SitemapStatic::enabled()) {                  // hosts whose front server answers .xml / .txt itself
                    $st = SitemapStatic::sync();
                    $log('static copies: ' . count($st['written']) . ' written, ' . $st['unchanged'] . ' unchanged, ' . count($st['removed']) . ' removed' . ($st['errors'] ? '; ' . implode(' ', $st['errors']) : ''));
                }
            } catch (\Throwable $e) {
                SeoLog::add('error', 'cron', 'Sitemap refresh failed: ' . $e->getMessage());
                throw $e;
            }
        });

        // Validation of every sitemap and feed, once a day. The attempt is stamped first: a run that is killed does not repeat every minute.
        $step('validation', static function () use ($o, $web, $left, &$skipped, $cooled, $log): void {
            $last = SeoValidator::last();
            if ((!empty($o['validate']) || $last === null || strtotime((string) $last['at']) < time() - 86400) && ($cooled('cron_validate_attempt', 3600) || !empty($o['validate']))) {
                if ($left() > 60) {
                    Settings::set('cron_validate_attempt', (string) time());
                    $r = SeoValidator::run(true, !$web);         // the command line also compares canonical tags over HTTP
                    $log('validation: ' . ($r['ok'] ? 'passed' : $r['errors'] . ' error(s)') . ", {$r['warnings']} warning(s), {$r['checked']} files");
                } else {
                    $skipped[] = 'SEO validation';
                }
            }
        });

        // Daily site crawl (Admin → SEO → SEO Audit): broken links, redirect chains, canonical and structured-data errors.
        // It requests every page of the site, so it is paced (250 ms between requests), stops when the site stops
        // answering, runs from the command line only (a web run holds a PHP worker for the whole crawl), and its attempt
        // is stamped BEFORE it starts: a crawl that is killed is tried again after six hours, not every minute.
        $step('site crawl', static function () use ($web, $budget, $left, $long, &$skipped, $cooled, $log): void {
            $crawlLast = json_decode((string) (Settings::raw('seo_crawl_last') ?? ''), true);
            $stale = !is_array($crawlLast) || strtotime((string) ($crawlLast['at'] ?? '')) < time() - 86400;
            if (!$stale || !$cooled('cron_crawl_attempt', 6 * 3600)) {
                return;
            }
            if ($web && (string) (Settings::raw('cron_web_crawl') ?? '') !== '1') {
                $skipped[] = 'site crawl (runs from the command-line cron job)';
                return;
            }
            if (!$long()) {
                $skipped[] = 'site crawl';
            } elseif (!Http::curlUsable()) {
                $skipped[] = 'site crawl (needs PHP cURL)';
            } else {
                Settings::set('cron_crawl_attempt', (string) time());
                Database::release();                     // minutes of HTTP requests follow: free the session instead of letting it idle out
                $cr = SiteCrawler::run(Seo::origin(), ['max' => 2000, 'audit' => true, 'delay_ms' => 250, 'seconds' => $budget === 0 ? 900 : (int) max(60, $left() - 30)]);
                Settings::set('seo_crawl_last', (string) json_encode(['at' => date('c'), 'pages' => count($cr['pages']), 'codes' => array_count_values($cr['pages']), 'complete' => $cr['complete'], 'stopped' => $cr['stopped'],
                    'seconds' => $cr['seconds'], 'audited' => $cr['audited'], 'assets' => $cr['assets'], 'problems' => array_slice($cr['problems'], 0, 300), 'problem_count' => count($cr['problems'])], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
                $log('site crawl: ' . count($cr['pages']) . ' pages, ' . count($cr['problems']) . ' problem(s)' . ($cr['stopped'] !== '' ? '; stopped: ' . $cr['stopped'] : ''));
            }
        });

        $step('link check', static function () use ($o, $log): void {
            if (($want = (int) ($o['check_links'] ?? 0)) > 0) {
                self::checkLinks(max(1, min(500, $want)), $log);
            }
        });
        $step('log retention', static function (): void {
            SeoLog::prune(90);
        });

        try {
            Settings::set('cron_heavy_last', (string) json_encode(['at' => date('c'), 'seconds' => (int) ceil(microtime(true) - $t0)], JSON_UNESCAPED_SLASHES));
            if (($summary['published'] ?? 0) > 0 || ($summary['rebuilt'] ?? []) !== []) {
                SeoLog::add('info', 'cron', 'Cron run (' . ($web ? 'web' : 'command line') . '): ' . ($summary['published'] ?? 0) . ' published, ' . count($summary['rebuilt'] ?? []) . ' files rebuilt',
                    $summary + ['ms' => (int) round((microtime(true) - $t0) * 1000)]);
            }
        } catch (\Throwable) {
        }
    }

    /** Request $want random sitemap URLs on the live site and record the ones that do not answer 200. */
    private static function checkLinks(int $want, callable $log): void
    {
        $urls = [];
        foreach (Sitemap::plan() as $f) {
            if (in_array($f['section'], ['image', 'video', 'news'], true)) {
                continue;
            }
            $xml = @simplexml_load_file((string) Sitemap::file($f['name']));
            foreach ($xml->url ?? [] as $u) {
                $urls[] = (string) $u->loc;
            }
        }
        shuffle($urls);
        $sample = array_slice($urls, 0, $want);
        Database::release();
        $bad = 0;
        $logs = [];
        foreach ($sample as $u) {
            $r = Http::get($u, 'HEAD', 15);
            $code = $r['code'] ?? 0;
            if ($code !== 200) {
                $bad++;
                $log("BROKEN $code $u");
                $logs[] = [$u, $code];
            }
        }
        foreach ($logs as [$u, $code]) {
            SeoLog::add('error', 'linkcheck', "Sitemap URL answered $code: $u", ['url' => $u, 'status' => $code]);
        }
        $log('link check: ' . count($sample) . " URLs, $bad not OK");
        SeoLog::add($bad === 0 ? 'success' : 'warning', 'linkcheck', count($sample) . " sitemap URLs requested, $bad did not answer 200");
    }
}
