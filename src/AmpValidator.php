<?php

declare(strict_types=1);

namespace App;

/**
 * Runs the official AMP validator (tools/amp/validate.mjs, package amphtml-validator) on a story.
 * It needs Node.js on the server and `npm install` in tools/amp. When either is missing the answer is
 * "not tested", never "valid".
 */
final class AmpValidator
{
    private static function node(): string
    {
        foreach (['/usr/bin/node', '/usr/local/bin/node', '/opt/homebrew/bin/node'] as $p) {
            if (is_file($p) && is_executable($p)) {
                return $p;
            }
        }
        return '';
    }

    /** @return array{ok:bool,reason:string} whether the validator can run here */
    public static function available(): array
    {
        if (!function_exists('proc_open')) {
            return ['ok' => false, 'reason' => 'PHP may not start programs on this server (proc_open is disabled).'];
        }
        if (self::node() === '') {
            return ['ok' => false, 'reason' => 'Node.js was not found on the server.'];
        }
        if (!is_dir(APP_ROOT . '/tools/amp/node_modules/amphtml-validator')) {
            return ['ok' => false, 'reason' => 'The AMP validator is a development tool and is not part of the release package. To use it on this server, copy tools/amp/ from the source repository and run "npm ci" in it.'];
        }
        return ['ok' => true, 'reason' => ''];
    }

    /**
     * Validate one story's AMP HTML and store the result on its row.
     * @return array{status:string,errors:list<array<string,mixed>>,reason:string}
     */
    public static function run(array $story): array
    {
        $html = StoryAmp::render($story, ['preview' => true]);
        $res = self::validateHtml($html);
        Database::execute(
            'UPDATE web_stories SET amp_status = :s, amp_checked_at = NOW(), amp_report = :r, amp_hash = :h WHERE id = :id',
            [':s' => $res['status'], ':r' => (string) json_encode($res, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), ':h' => sha1(StoryAmp::render($story, ['preview' => false])), ':id' => (int) $story['id']]
        );
        return $res;
    }

    /** @return array{status:string,errors:list<array<string,mixed>>,reason:string} status: PASS | FAIL | NOT_TESTED */
    public static function validateHtml(string $html): array
    {
        $av = self::available();
        if (!$av['ok']) {
            return ['status' => 'NOT_TESTED', 'errors' => [], 'reason' => $av['reason']];
        }
        $cmd = [self::node(), APP_ROOT . '/tools/amp/validate.mjs', '--stdin', '--json'];
        $p = @proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, APP_ROOT . '/tools/amp', ['PATH' => '/usr/bin:/usr/local/bin', 'HOME' => sys_get_temp_dir()]);
        if (!is_resource($p)) {
            return ['status' => 'NOT_TESTED', 'errors' => [], 'reason' => 'The validator could not be started.'];
        }
        fwrite($pipes[0], $html);
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        $out = '';
        $end = microtime(true) + 90;
        while (microtime(true) < $end) {
            $out .= (string) stream_get_contents($pipes[1]);
            $st = proc_get_status($p);
            if (!$st['running']) {
                $out .= (string) stream_get_contents($pipes[1]);
                break;
            }
            usleep(100000);
        }
        $running = proc_get_status($p)['running'];
        if ($running) {
            proc_terminate($p, 9);
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($p);
        $j = json_decode($out, true);
        if ($running || !is_array($j) || !isset($j[0]['status'])) {
            return ['status' => 'NOT_TESTED', 'errors' => [], 'reason' => $running ? 'The validator timed out.' : 'The validator gave no result.'];
        }
        $r = $j[0];
        if ($r['status'] === 'NOT_TESTED') {
            return ['status' => 'NOT_TESTED', 'errors' => [], 'reason' => (string) ($r['reason'] ?? 'The validator could not load its rules (no internet?).')];
        }
        return ['status' => $r['status'] === 'PASS' ? 'PASS' : 'FAIL', 'errors' => array_slice((array) ($r['errors'] ?? []), 0, 30), 'reason' => ''];
    }
}
