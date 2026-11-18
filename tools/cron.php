<?php

declare(strict_types=1);

/**
 * Scheduled jobs. Run every minute from cron for exact publish times:
 *   * * * * * php /path/to/site/tools/cron.php >/dev/null 2>&1
 * Without cron, page requests publish due stories (at most once a minute).
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/includes/bootstrap.php';

$ids = App\Workflow::publishDue();
echo date('c') . ' published ' . count($ids) . ($ids ? ': ' . implode(', ', $ids) : '') . PHP_EOL;
