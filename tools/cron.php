<?php

declare(strict_types=1);

/**
 * Scheduled jobs (App\Cron), from a command-line cron job. Every minute:
 *   * * * * * /usr/bin/php /path/to/site/tools/cron.php --quiet
 * hPanel (Hostinger) → Advanced → Cron Jobs, cPanel → Cron Jobs: Admin → Hosting & Server shows the exact command
 * for this installation. Hosts without command-line cron can call https://your-site/cron.php?token=… instead.
 *
 *   --quiet            no output (cron mails every line otherwise)
 *   --validate         validate every sitemap and feed now (otherwise once a day)
 *   --check-links[=N]  request N random sitemap URLs on the live site and report those that do not answer 200
 *
 * Without cron, page requests still publish due stories and the sitemaps rebuild on demand.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
// Not configured (a fresh upload, or a reinstall between removing the old files and finishing install.php): nothing
// to run. Without this the bootstrap falls back to config.sample.php and every tick logs a refused database login.
if (!is_file(dirname(__DIR__) . '/config/config.php') && !is_file(dirname(__DIR__) . '/config/config.local.php')) {
    if (!in_array('--quiet', $argv, true)) {
        echo "Ridhu CMS is not configured yet (config/config.php is missing): nothing to run until install.php has finished.\n";
    }
    exit(0);
}
require dirname(__DIR__) . '/includes/bootstrap.php';

$opts = getopt('', ['check-links::', 'validate', 'quiet']);
$quiet = isset($opts['quiet']);
App\Cron::run([
    'validate' => isset($opts['validate']),
    'check_links' => isset($opts['check-links']) ? ((int) $opts['check-links'] ?: 25) : 0,
    'log' => static function (string $m) use ($quiet): void {
        if (!$quiet) {
            echo date('c') . ' ' . $m . PHP_EOL;
        }
    },
]);
