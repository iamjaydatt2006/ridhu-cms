<?php

declare(strict_types=1);

namespace App\Backup;

/**
 * Pause points for tools/backup-test.php (command line only, never in a web request): a test process started with
 * RIDHU_TEST_PAUSE_AT=<point> writes its process id to RIDHU_TEST_PAUSE_FILE and waits there until the test deletes
 * that file (or 10 minutes), so the test can kill it at an exact step (an interrupted backup or restore), or change
 * the environment and let it continue (a real failure in a later step).
 */
final class TestHook
{
    public static function pause(string $point): void
    {
        if (PHP_SAPI !== 'cli' || getenv('RIDHU_TEST_PAUSE_AT') !== $point) {
            return;
        }
        $f = (string) getenv('RIDHU_TEST_PAUSE_FILE');
        if ($f === '') {
            return;
        }
        @file_put_contents($f, (string) getmypid());
        for ($i = 0; $i < 6000 && is_file($f); $i++) {
            usleep(100000);
            clearstatcache(true, $f);
        }
    }
}
