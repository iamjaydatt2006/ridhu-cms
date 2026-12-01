<?php

declare(strict_types=1);

namespace App\Jobs;

use App\AppErrors;
use App\Database;

/**
 * Runs due jobs inside one cron tick, within a time and job budget (shared hosting kills long requests). Each job is
 * isolated: whatever one job throws, the next one still runs. Anything not reached stays queued for the next tick.
 */
final class Worker
{
    /**
     * @param array{seconds?:float,max_jobs?:int,types?:list<string>,reason?:string} $o
     * @return array{run:int,failed:int,recovered:int,overdue:int,deferred:int,results:list<array{id:int,type:string,state:string}>}
     */
    public static function run(array $o = []): array
    {
        $budget = (float) ($o['seconds'] ?? 40.0);
        $max = max(1, (int) ($o['max_jobs'] ?? 25));
        $started = microtime(true);
        $worker = substr((php_uname('n') ?: 'host') . ':' . getmypid() . ':' . bin2hex(random_bytes(3)), 0, 64);
        $out = ['run' => 0, 'failed' => 0, 'recovered' => 0, 'overdue' => 0, 'deferred' => 0, 'results' => []];

        $out['recovered'] = Queue::recoverStale();
        $out['overdue'] = Queue::markOverdue((string) ($o['reason'] ?? 'Not started at its scheduled time; picked up late by the next worker run'));

        $blocked = [];
        while ($out['run'] + $out['deferred'] < $max && microtime(true) - $started < $budget) {
            $jobs = Queue::claim($worker, 1, (array) ($o['types'] ?? []));
            if ($jobs === []) {
                break;
            }
            $job = $jobs[0];
            $reg = Registry::get((string) $job['type']);
            $service = (string) ($job['service'] !== '' ? $job['service'] : ($reg['service'] ?? ''));

            if ($reg === null) {
                Queue::fail($job, new PermanentException('No handler is registered for job type "' . $job['type'] . '".', 'no_handler'), 0);
                $out['failed']++;
                continue;
            }
            if (($wait = Circuit::wait($service)) > 0 || isset($blocked[$service])) {
                $wait = max($wait, 30);
                Queue::release($job, $wait, 'Service "' . $service . '" is cooling down after repeated failures; retrying in ' . $wait . ' s');
                $blocked[$service] = true;
                $out['deferred']++;
                continue;
            }

            $t0 = microtime(true);
            try {
                $res = ($reg['handler'])($job);
                $ms = (int) round((microtime(true) - $t0) * 1000);
                try {
                    Queue::complete($job, is_array($res) ? $res : [], $ms);   // tests the connection first: the handler may have taken long
                } catch (\PDOException $e) {
                    // The work is done (a post exists) but the database would not record it. The job stays "processing"
                    // with verify_first set; when its lease expires it is recovered and looks the result up. Stop here.
                    AppErrors::event('job', 'error', 'Job #' . $job['id'] . ' finished but its result could not be saved (' . $e->getMessage() . '); it will be verified, not repeated', ['job' => (int) $job['id']]);
                    $out['failed']++;
                    $out['results'][] = ['id' => (int) $job['id'], 'type' => (string) $job['type'], 'state' => 'unsaved'];
                    break;
                }
                Circuit::success($service);
                $state = Queue::COMPLETED;
            } catch (\Throwable $e) {
                $ms = (int) round((microtime(true) - $t0) * 1000);
                try {
                    $state = Queue::fail($job, $e, $ms);
                } catch (\PDOException $db) {
                    AppErrors::event('job', 'error', 'Job #' . $job['id'] . ' failed and the database would not record it (' . $db->getMessage() . '); it is recovered when its lease expires', ['job' => (int) $job['id']]);
                    $out['failed']++;
                    break;
                }
                $out['failed']++;
                // the service is blamed only for failures that point at the service (not for rejected content or an expired token)
                if ($e instanceof TransientException) {
                    try {
                        Circuit::failure($service, $e->getMessage());
                    } catch (\PDOException) {
                    }
                }
            }
            $out['run']++;
            $out['results'][] = ['id' => (int) $job['id'], 'type' => (string) $job['type'], 'state' => $state];
        }
        return $out;
    }
}
