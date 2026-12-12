<?php

declare(strict_types=1);

namespace App;

/**
 * Hosting compatibility checks (Admin → Hosting & Server, php tools/hosting-check.php): what this server offers and
 * what the CMS needs, each with a result and how to fix it in the host's control panel.
 *
 * report() reads the PHP process and the database (fast, every page view). httpChecks() requests this site over HTTP
 * like a visitor (URL rewriting, private folders, script execution in uploads, directory listings, HTTPS); it takes
 * a few seconds, so the admin runs it with a button and the result is kept (setting hosting_http_checks).
 *
 * A check: [label, status pass|warn|fail|info, detail, how to fix ('' = nothing to do)].
 */
final class HostingCheck
{
    public const PASS = 'pass';
    public const WARN = 'warn';
    public const FAIL = 'fail';
    public const INFO = 'info';

    /** Paths that must never answer 200 with content (relative to the site address). */
    public const PRIVATE_PATHS = [
        'config/config.php' => 'configuration (database password)',
        'config/mail.php' => 'SMTP settings',
        'database/install.sql' => 'database schema',
        'storage/backups/' => 'backup archives',
        'storage/cache/' => 'cache',
        'src/Cms.php' => 'application code',
        'includes/bootstrap.php' => 'application code',
        'tools/cron.php' => 'command-line tools',
        'lib/' => 'libraries',
        '.git/config' => 'version control',
        'composer.json' => 'package file',
        'CHANGELOG.md' => 'documentation',
    ];

    /** @return array<string,list<array{0:string,1:string,2:string,3:string}>> group => checks */
    public static function report(): array
    {
        $p = Hosting::panelName();
        $g = [];
        $g['Server'] = self::server($p);
        $g['PHP extensions'] = self::extensions($p);
        $g['PHP limits'] = self::limits($p);
        $g['Files and folders'] = self::folders();
        $g['Scheduled tasks (cron)'] = self::cron($p);
        $g['Email'] = self::email();
        $g['Images'] = self::images();
        $g['Backups and updates'] = self::backups();
        $g['Security'] = self::security();
        $http = self::lastHttp();
        $g['Web server'] = $http !== null ? $http['checks'] : [['Web server checks', self::INFO, 'Not run yet: press “Run web server checks” to test URL rewriting, private folders and HTTPS from outside.', '']];
        return $g;
    }

    /** @return array{pass:int,warn:int,fail:int,info:int} */
    public static function tally(array $groups): array
    {
        $t = ['pass' => 0, 'warn' => 0, 'fail' => 0, 'info' => 0];
        foreach ($groups as $rows) {
            foreach ($rows as $r) {
                $t[$r[1]]++;
            }
        }
        return $t;
    }

    // ------------------------------------------------------------------ groups

    private static function server(string $p): array
    {
        $r = [];
        $v = PHP_VERSION;
        $r[] = ['PHP version', version_compare($v, '8.2.0', '>=') ? self::PASS : (version_compare($v, '8.1.0', '>=') ? self::WARN : self::FAIL),
            'PHP ' . $v . ' (' . PHP_SAPI . '). Ridhu CMS needs 8.1 or newer; 8.2 or newer is recommended.',
            version_compare($v, '8.2.0', '>=') ? '' : 'Choose PHP 8.2 or newer in ' . $p . ($p === 'hPanel' ? ' → Advanced → PHP Configuration → PHP versions' : ' (PHP version / MultiPHP Manager)') . '.'];
        $r[] = ['Web server', self::INFO, Hosting::webServer() . ' · control panel: ' . $p, ''];
        $op = function_exists('opcache_get_status') ? @opcache_get_status(false) : false;
        $r[] = ['OPcache', is_array($op) && !empty($op['opcache_enabled']) ? self::PASS : self::WARN,
            is_array($op) && !empty($op['opcache_enabled']) ? 'On: PHP files are compiled once and kept in memory.' : 'Off or not available: every page compiles its PHP files again (slower).',
            is_array($op) && !empty($op['opcache_enabled']) ? '' : 'Turn on the OPcache extension in ' . $p . ($p === 'hPanel' ? ' → Advanced → PHP Configuration → PHP extensions' : '') . '.'];
        try {
            $ver = (string) Database::scalar('SELECT VERSION()');
            $maria = stripos($ver, 'mariadb') !== false;
            $num = preg_match('/(\d+\.\d+(?:\.\d+)?)/', $ver, $m) ? $m[1] : '0';
            $ok = $maria ? version_compare($num, '10.4', '>=') : version_compare($num, '5.7', '>=');
            $rec = $maria ? version_compare($num, '10.6', '>=') : version_compare($num, '8.0', '>=');
            $r[] = ['Database server', $ok ? ($rec ? self::PASS : self::WARN) : self::FAIL, ($maria ? 'MariaDB ' : 'MySQL ') . $num . ' (MySQL 8.0+ or MariaDB 10.6+ recommended; MySQL 5.7 / MariaDB 10.4 minimum)',
                $ok ? '' : 'Ask your host for a newer database server.'];
            $cs = (string) Database::scalar("SELECT DEFAULT_CHARACTER_SET_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = DATABASE()");
            $r[] = ['Database character set', $cs === 'utf8mb4' ? self::PASS : self::WARN, $cs !== '' ? $cs : 'unknown',
                $cs === 'utf8mb4' ? '' : 'New tables use utf8mb4 anyway; the database default can be changed in phpMyAdmin → Operations → Collation (utf8mb4_unicode_ci).'];
            // collations: the session, and the CMS tables / columns that differ from utf8mb4_unicode_ci
            $cr = DbCompat::collationReport(Database::pdo(), \App\Backup\Catalog::tables(), Database::COLLATION);
            $conn = $cr['connection'];
            $r[] = ['Database connection collation', $cr['param_probe'] === 'ok' && $conn['collation'] === $cr['collation'] ? self::PASS : self::FAIL,
                'client ' . $conn['client'] . ', connection ' . $conn['collation'] . ', results ' . $conn['results'] . ' · database default ' . $cr['database']
                    . ($cr['param_probe'] === 'ok' ? ' · parameters and literals compare without errors' : ' · comparing a parameter with a literal fails: ' . $cr['param_probe']),
                $cr['param_probe'] === 'ok' ? '' : 'Upload src/Database.php of this version again (it sets the session collation after connecting).'];
            $n = count($cr['tables']) + count($cr['columns']);
            $sample = array_slice(array_merge(array_map(static fn (array $t): string => $t[0] . ' (' . $t[1] . ')', $cr['tables']),
                array_map(static fn (array $c): string => $c[0] . '.' . $c[1] . ' (' . $c[2] . ')', $cr['columns'])), 0, 8);
            $r[] = ['Table and column collations', $n === 0 ? self::PASS : self::WARN,
                $n === 0 ? 'Every Ridhu CMS table and text column uses ' . $cr['collation']
                    : count($cr['tables']) . ' tables and ' . count($cr['columns']) . ' text columns use another collation: ' . implode(', ', $sample) . ($n > 8 ? ', …' : ''),
                $n === 0 ? '' : 'Comparisons between two such columns can fail with “Illegal mix of collations”. The cron job converts these tables on its own, at most an hour after a verified database backup exists (Backup & Restore → Create backup, at least the database); the result appears in the SEO log. By hand: php tools/db-collation.php --fix --backup=ID.'];
            // limits that decide how the connection layer behaves (read-only; some hosts deny SHOW VARIABLES: then the row says so)
            try {
                $v = [];
                foreach (Database::select("SHOW VARIABLES WHERE Variable_name IN ('wait_timeout','max_allowed_packet','max_connections','max_user_connections','sql_mode','default_storage_engine')") as $x) {
                    $v[(string) $x['Variable_name']] = (string) $x['Value'];
                }
                $packet = (int) ($v['max_allowed_packet'] ?? 0);
                $wait = (int) ($v['wait_timeout'] ?? 0);
                $conns = (int) (($v['max_user_connections'] ?? '0') ?: ($v['max_connections'] ?? 0));
                $warn = [];
                if ($packet > 0 && $packet < 4 * 1048576) { $warn[] = 'max_allowed_packet is ' . round($packet / 1048576, 1) . ' MB: a story, a setting or a backup row bigger than that fails to save'; }
                if ($conns > 0 && $conns < 15) { $warn[] = 'only ' . $conns . ' simultaneous database connections: a traffic or crawler burst ends in HTTP 503'; }
                $r[] = ['Database limits', $warn === [] ? self::PASS : self::WARN,
                    'wait_timeout ' . ($wait ?: '?') . ' s (idle connections are tested and replaced automatically), max_allowed_packet ' . ($packet ? round($packet / 1048576, 1) . ' MB' : '?')
                        . ', connections ' . ($conns ?: '?') . ', engine ' . ($v['default_storage_engine'] ?? '?') . ', this request replaced ' . Database::reconnects() . ' connection(s)',
                    $warn === [] ? '' : implode('; ', $warn) . '. Ask the host to raise it, or reduce load (Admin → Reliability & Jobs).'];
            } catch (\Throwable) {
                $r[] = ['Database limits', self::INFO, 'The database user may not read server variables; the connection layer still tests idle connections and replaces dead ones.', ''];
            }
            $r[] = ['Database time zone', self::INFO, 'PHP: ' . date_default_timezone_get() . ' · database session: ' . (string) Database::scalar('SELECT @@session.time_zone'), ''];
        } catch (\Throwable $e) {
            $r[] = ['Database server', self::FAIL, 'Not reachable: ' . mb_substr($e->getMessage(), 0, 120), 'Check the database details in config/config.php.'];
        }
        return $r;
    }

    private static function extensions(string $p): array
    {
        $fix = static fn (string $e): string => 'Enable “' . $e . '” in ' . $p . ($p === 'hPanel' ? ' → Advanced → PHP Configuration → PHP extensions' : ' → Select PHP Version → Extensions') . '.';
        $r = [];
        foreach (['pdo_mysql' => 'database connection', 'mbstring' => 'text in every language', 'json' => 'settings, API and editors', 'ctype' => 'input checks', 'fileinfo' => 'checking uploaded files', 'session' => 'signing in'] as $e => $why) {
            $r[] = [$e, extension_loaded($e) ? self::PASS : self::FAIL, (extension_loaded($e) ? 'Installed' : 'Missing') . ' · ' . $why, extension_loaded($e) ? '' : $fix($e)];
        }
        $img = extension_loaded('imagick') ? 'Imagick' : (extension_loaded('gd') ? 'GD' : '');
        $r[] = ['imagick or gd', $img !== '' ? self::PASS : self::FAIL, $img !== '' ? $img . ' resizes images and makes WebP copies' . (extension_loaded('imagick') && extension_loaded('gd') ? ' (GD is the fallback)' : '') : 'Neither is installed: images are stored as uploaded', $img !== '' ? '' : $fix('gd')];
        foreach (['zip' => ['backups, restores and updates', self::FAIL], 'openssl' => ['HTTPS requests, push notifications, encrypted backups, SMTP over SSL/TLS', self::FAIL],
                  'sodium' => ['checking the signature of CMS updates', self::WARN], 'curl' => ['outgoing requests: push, IndexNow, link checks, SEO audit (a slower fallback exists for some)', self::WARN],
                  'exif' => ['turning photos upright', self::WARN], 'dom' => ['sitemap and SEO checks', self::WARN], 'intl' => ['better text handling (optional)', self::INFO]] as $e => [$why, $miss]) {
            $r[] = [$e, extension_loaded($e) ? self::PASS : $miss, (extension_loaded($e) ? 'Installed' : 'Missing') . ' · ' . $why, extension_loaded($e) ? '' : $fix($e)];
        }
        return $r;
    }

    private static function limits(string $p): array
    {
        $ini = $p === 'hPanel' ? 'hPanel → Advanced → PHP Configuration → PHP options' : ($p === 'cPanel' ? 'cPanel → MultiPHP INI Editor' : 'the PHP settings of your hosting panel (or a .user.ini file in the website folder)');
        $mb = static fn (int $b): string => $b === -1 ? 'unlimited' : Media::humanBytes($b);
        $r = [];
        $mem = Hosting::iniBytes((string) ini_get('memory_limit'));
        $r[] = ['memory_limit', $mem === -1 || $mem >= 256 * 1048576 ? self::PASS : ($mem >= 128 * 1048576 ? self::WARN : self::FAIL), $mb($mem) . ' (256M or more recommended; large photos need it)',
            $mem === -1 || $mem >= 256 * 1048576 ? '' : 'Set memory_limit to 256M or more in ' . $ini . '.'];
        $up = Hosting::iniBytes((string) ini_get('upload_max_filesize'));
        $post = Hosting::iniBytes((string) ini_get('post_max_size'));
        $r[] = ['upload_max_filesize', $up === -1 || $up >= 16 * 1048576 ? self::PASS : ($up >= 8 * 1048576 ? self::WARN : self::FAIL), $mb($up) . ' per file (16M or more recommended) · the media library accepts ' . Media::humanBytes(MediaSettings::maxBytes()),
            $up === -1 || $up >= 16 * 1048576 ? '' : 'Raise upload_max_filesize (and post_max_size) in ' . $ini . '.'];
        $r[] = ['post_max_size', $post === -1 || $post === 0 || ($up !== -1 && $post >= $up) ? self::PASS : self::WARN, $mb($post) . ' (must be at least upload_max_filesize)',
            $post === -1 || $post === 0 || ($up !== -1 && $post >= $up) ? '' : 'Set post_max_size to at least the upload limit in ' . $ini . '.'];
        $max = (int) ini_get('max_execution_time');
        $lift = Hosting::canCall('set_time_limit');
        $r[] = ['max_execution_time', $max === 0 || $max >= 300 || $lift ? self::PASS : ($max >= 60 ? self::WARN : self::FAIL),
            ($max === 0 ? 'no limit' : $max . ' s') . ($lift ? ' · long jobs (backups, restores, updates) can raise it' : ' · cannot be raised by the CMS') ,
            $max === 0 || $max >= 300 || $lift ? '' : 'Set max_execution_time to 300 in ' . $ini . ', and add the command-line cron job: it has no time limit and runs scheduled backups.'];
        $vars = (int) ini_get('max_input_vars');
        $r[] = ['max_input_vars', $vars === 0 || $vars >= 3000 ? self::PASS : ($vars >= 1000 ? self::WARN : self::FAIL), $vars . ' (3000 or more recommended for large menus and settings pages)',
            $vars === 0 || $vars >= 3000 ? '' : 'Set max_input_vars to 3000 or more in ' . $ini . '.'];
        $dis = array_values(array_intersect(Hosting::disabledFunctions(), ['set_time_limit', 'ignore_user_abort', 'proc_open', 'curl_exec', 'curl_multi_exec', 'mail', 'fsockopen', 'stream_socket_client', 'opcache_reset', 'fastcgi_finish_request', 'escapeshellarg']));
        $r[] = ['Disabled functions', $dis === [] ? self::PASS : (array_intersect($dis, ['stream_socket_client', 'curl_exec', 'set_time_limit']) !== [] ? self::WARN : self::INFO),
            $dis === [] ? 'None of the functions the CMS uses is disabled.' : 'Disabled here: ' . implode(', ', $dis) . '. The CMS works without them (proc_open: no video uploads or ffmpeg; mail: SMTP is used instead).',
            in_array('stream_socket_client', $dis, true) ? 'SMTP email needs stream_socket_client: ask your host to allow it.' : ''];
        $fopen = filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOL);
        $r[] = ['Outgoing HTTP', Http::transport('https://api.github.com') !== '' ? self::PASS : self::FAIL,
            'Transport: ' . (Http::transport('https://api.github.com') ?: 'none') . ' · allow_url_fopen ' . ($fopen ? 'on' : 'off'),
            Http::transport('https://api.github.com') !== '' ? '' : 'Enable the curl extension or allow_url_fopen in ' . $ini . ': update checks, push and IndexNow need one of them.'];
        $ob = (string) ini_get('open_basedir');
        $r[] = ['open_basedir', self::INFO, $ob === '' ? 'Not restricted' : 'Restricted to the hosting account (normal on shared hosting)', ''];
        return $r;
    }

    private static function folders(): array
    {
        $r = [];
        foreach (['config' => 'saving SMTP settings; the installer wrote config.php here', 'storage' => 'cache, backups, updates, sessions fallback', 'storage/cache' => 'page and data cache',
                  'storage/backups' => 'backup archives', 'storage/updates' => 'CMS updates', 'assets/uploads' => 'uploaded images and files', 'errors' => 'static error pages'] as $rel => $why) {
            $abs = APP_ROOT . '/' . $rel;
            if (!is_dir($abs)) {
                @mkdir($abs, 0775, true);
            }
            $ok = is_dir($abs) && is_writable($abs);
            $r[] = [$rel . '/', $ok ? self::PASS : ($rel === 'errors' ? self::WARN : self::FAIL), ($ok ? 'Writable' : 'Not writable') . ' · ' . $why,
                $ok ? '' : 'In File Manager, set the folder ' . $rel . '/ to permission 755 (owned by your hosting account). Never use 777.'];
        }
        $free = @disk_free_space(APP_ROOT);
        $need = 0;
        try {
            $need = (int) ((Backup\DatabaseDump::size() * 1.5 + Backup\Manager::folderBytes()) * 2);
        } catch (\Throwable) {
        }
        $r[] = ['Free disk space', $free === false ? self::INFO : ($free > max($need, 1073741824) ? self::PASS : self::WARN),
            $free === false ? 'Not reported by this host' : Media::humanBytes((int) $free) . ' free' . ($need > 0 ? ' · a full backup needs about ' . Media::humanBytes($need) : ''),
            $free !== false && $free <= max($need, 1073741824) ? 'Delete old backups (Backup & Restore) or upgrade the hosting plan’s storage.' : ''];
        $sp = (string) session_save_path();
        $r[] = ['Session storage', self::INFO, str_contains($sp, '/storage/sessions') ? 'storage/sessions (PHP’s own folder was not writable)' : 'PHP default (' . ($sp !== '' ? 'host folder' : 'system temp') . ')', ''];
        return $r;
    }

    private static function cron(string $p): array
    {
        $l = Hosting::lastCron();
        $age = $l['age'];
        $r = [];
        $r[] = ['Last run', $age === null ? self::WARN : ($age <= 600 ? self::PASS : self::WARN),
            $age === null ? 'Never: scheduled backups, update checks, sitemap refreshes and the daily SEO crawl do not run. Page visits still publish scheduled stories.'
                : 'Last run ' . fmt_date($l['at'], 'j M Y, H:i') . ' (' . self::ago($age) . ' ago' . ($l['source'] !== '' ? ', ' . ($l['source'] === 'web' ? 'web cron' : 'command line') : '') . ($l['seconds'] > 0 ? ', ' . $l['seconds'] . ' s' : '') . ')',
            $age !== null && $age <= 600 ? '' : 'Add a cron job that runs every minute (below). In ' . $p . ($p === 'hPanel' ? ': Advanced → Cron Jobs.' : ': Cron Jobs.')];
        $waiting = (string) (Settings::raw('cron_backup_waiting') ?? '');
        if ($waiting !== '') {
            $r[] = ['Scheduled backup', self::WARN, 'A scheduled backup has been waiting since ' . fmt_date($waiting, 'j M Y, H:i') . ': the web cron has too little time for it on this server.',
                'Add the command-line cron job (no time limit), or create the backup by hand in Backup & Restore.'];
        }
        $tok = (string) (Settings::raw('cron_token') ?? '');
        $r[] = ['Web cron address', self::INFO, $tok !== '' ? 'On (cron.php with a secret token)' : 'Off', ''];
        return $r;
    }

    private static function email(): array
    {
        $c = Mailer::config();
        $r = [];
        if ($c['transport'] === 'smtp') {
            $r[] = ['Transport', self::PASS, Mailer::describe(), ''];
            $r[] = ['Encryption', $c['encryption'] === 'none' ? self::WARN : self::PASS, strtoupper($c['encryption']) . ' on port ' . $c['port'], $c['encryption'] === 'none' ? 'Use SSL (port 465) or TLS (port 587): the password is sent unencrypted otherwise.' : ''];
        } else {
            $r[] = ['Transport', function_exists('mail') ? self::WARN : self::FAIL, Mailer::describe(),
                'Set up SMTP below (for Hostinger Email: smtp.hostinger.com, port 465, SSL, the full mailbox address and its password). PHP mail() messages often land in spam or are blocked.'];
        }
        $t = json_decode((string) (Settings::raw('mail_test_last') ?? ''), true);
        if (is_array($t)) {
            $r[] = ['Last test email', !empty($t['ok']) ? self::PASS : self::FAIL, fmt_date((string) $t['at'], 'j M Y, H:i') . ': ' . (!empty($t['ok']) ? 'accepted by the server' : (string) ($t['error'] ?? 'failed')),
                !empty($t['ok']) ? '' : 'Check the server name, port, encryption, username and password; on Hostinger use the mailbox password, not the hPanel password.'];
        } else {
            $r[] = ['Last test email', self::INFO, 'Not sent yet', ''];
        }
        return $r;
    }

    private static function images(): array
    {
        $env = ImageEngine::environment();
        $n = ['imagick' => 'Imagick', 'gd' => 'GD', 'ffmpeg' => 'ffmpeg', '' => 'none'];
        return [
            ['Image engine', $env['active'] !== '' ? self::PASS : self::FAIL, $env['active'] !== '' ? $n[$env['active']] . ' · ' . ImageEngine::describe() : 'None: uploads are stored without resizing', $env['active'] !== '' ? '' : 'Enable GD or Imagick (PHP extensions).'],
            ['WebP', $env['webp'] !== '' ? self::PASS : self::WARN, $env['webp'] !== '' ? 'Made with ' . $n[$env['webp']] : 'Not available: images keep their uploaded format', $env['webp'] !== '' ? '' : 'A GD build with WebP support (PHP 8.1+ on most hosts has it) or Imagick.'],
            ['Video uploads (ffmpeg)', self::INFO, StoryMedia::available()['ok'] ? 'Available' : 'Not available on this server (' . StoryMedia::available()['reason'] . ') · web stories can use video addresses instead', ''],
        ];
    }

    private static function backups(): array
    {
        $r = [];
        $zip = class_exists(\ZipArchive::class);
        $r[] = ['ZIP archives', $zip ? self::PASS : self::FAIL, $zip ? 'ZipArchive available' . (defined('ZipArchive::EM_AES_256') ? ' · AES-256 encryption supported' : ' · no AES encryption (backups cannot be encrypted)') : 'The zip extension is missing: no backups, restores or updates', $zip ? '' : 'Enable the zip extension.'];
        $r[] = ['Update signature check', function_exists('sodium_crypto_sign_verify_detached') ? self::PASS : self::WARN, function_exists('sodium_crypto_sign_verify_detached') ? 'sodium available: release signatures are verified' : 'sodium missing: updates cannot be installed from the admin', ''];
        $b = Hosting::timeBudget();
        $r[] = ['Long jobs in the browser', $b === 0 ? self::PASS : ($b >= 120 ? self::WARN : self::FAIL), $b === 0 ? 'Backups, restores and updates may run as long as they need' : 'A request may run only ' . $b . ' s: large backups, restores or updates can be cut off (they roll back safely)',
            $b === 0 ? '' : 'Raise max_execution_time to 300, and use the command-line cron job for scheduled backups.'];
        $h = self::lastHttp();
        if ($h !== null) {
            $r[] = ['Site reaches itself', $h['loopback'] ? self::PASS : self::FAIL, $h['loopback'] ? 'Yes (needed by updates to run the new version’s migrations)' : 'No: this server cannot request its own address', $h['loopback'] ? '' : 'Check Settings → Site URL, the DNS of the domain and the SSL certificate.'];
        }
        return $r;
    }

    private static function security(): array
    {
        $r = [];
        $https = str_starts_with(base_url(), 'https://');
        $r[] = ['Site address uses HTTPS', $https ? self::PASS : (Seo::isLocalHost((string) parse_url(base_url(), PHP_URL_HOST)) ? self::INFO : self::FAIL), base_url(),
            $https ? '' : 'Install the free SSL certificate (hPanel → Security → SSL), then set https:// in Settings → Site URL.'];
        $inst = is_file(APP_ROOT . '/install.php');
        $r[] = ['Installer removed', $inst ? self::WARN : self::PASS, $inst ? 'install.php is still in the website folder (it is locked, but nothing needs it any more)' : 'install.php has been removed', $inst ? 'Delete install.php in File Manager.' : ''];
        $dbg = (bool) config('app.debug', false);
        $r[] = ['Debug output', $dbg ? self::WARN : self::PASS, $dbg ? "config/config.php has 'debug' => true (shown only to local requests)" : 'Off', $dbg ? "Set 'debug' => false in config/config.php." : ''];
        $de = ini_get('display_errors');
        $shown = $de && !in_array(strtolower((string) $de), ['0', 'off', 'stderr'], true);
        $r[] = ['PHP error display', $shown ? self::WARN : self::PASS, $shown ? 'display_errors is on in the host settings (the CMS switches it off for its own pages)' : 'Errors are logged, not shown', $shown ? 'Turn display_errors off in the PHP options.' : ''];
        $cfg = APP_ROOT . '/config/config.php';
        if (is_file($cfg)) {
            $perm = fileperms($cfg) & 0777;
            $r[] = ['config/config.php permissions', ($perm & 0007) === 0 ? self::PASS : self::WARN, sprintf('%04o', $perm), ($perm & 0007) === 0 ? '' : 'Set config/config.php to 640 (or 600) in File Manager: it holds the database password.'];
        }
        return $r;
    }

    // ------------------------------------------------------------------ HTTP checks (requests to this site)

    /** @return array{at:string,loopback:bool,checks:list<array{0:string,1:string,2:string,3:string}>}|null */
    public static function lastHttp(): ?array
    {
        $j = json_decode((string) (Settings::raw('hosting_http_checks') ?? ''), true);
        return is_array($j) && isset($j['checks']) ? $j : null;
    }

    /**
     * Request this site like a visitor and record what it answered.
     * @return array{at:string,loopback:bool,checks:list<array{0:string,1:string,2:string,3:string}>}
     */
    public static function httpChecks(): array
    {
        $base = rtrim(base_url(), '/');
        $p = Hosting::panelName();
        $get = static fn (string $path, string $method = 'GET') => Http::get($base . '/' . ltrim($path, '/'), $method, 10, ['verify_tls' => false]);
        $c = [];
        $home = $get('');
        $loop = $home !== null;
        $c[] = ['Home page', $home !== null && $home['code'] === 200 ? self::PASS : self::FAIL, $home !== null ? 'HTTP ' . $home['code'] : 'No answer: ' . Http::lastError(),
            $home !== null && $home['code'] === 200 ? '' : 'Check Settings → Site URL and that the domain points to this website folder.'];
        if (!$loop) {
            $out = ['at' => date('c'), 'loopback' => false, 'checks' => $c];
            Settings::set('hosting_http_checks', (string) json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            return $out;
        }
        $rob = $get('robots.txt');
        $rw = $rob !== null && $rob['code'] === 200 && stripos($rob['body'], 'user-agent') !== false;
        $art = $get('article/');
        $c[] = ['URL rewriting (.htaccess)', $rw && $art !== null && $art['code'] === 200 ? self::PASS : self::FAIL,
            $rw ? '/robots.txt and /article/ are answered by the CMS (HTTP ' . ($art['code'] ?? 0) . ')' : '/robots.txt answered HTTP ' . ($rob['code'] ?? 0) . ': clean URLs do not work',
            $rw && $art !== null && $art['code'] === 200 ? '' : 'Upload the .htaccess file from the package to the website folder (File Manager shows hidden files with “Show hidden files”). The server must allow .htaccess (Apache / LiteSpeed do).'];
        $map = $get('sitemap.xml');
        $c[] = ['XML sitemap', $map !== null && $map['code'] === 200 && str_contains($map['body'], '<?xml') ? self::PASS : self::FAIL, '/sitemap.xml answered HTTP ' . ($map['code'] ?? 0), ''];
        $leaks = [];
        foreach (self::PRIVATE_PATHS as $path => $what) {
            $r = $get($path);
            if ($r !== null && $r['code'] === 200 && trim($r['body']) !== '') {
                $leaks[] = $path . ' (' . $what . ')';
            }
        }
        $c[] = ['Private folders and files', $leaks === [] ? self::PASS : self::FAIL,
            $leaks === [] ? count(self::PRIVATE_PATHS) . ' private paths (configuration, backups, code, tools, database schema) are refused' : 'Readable from the web: ' . implode(', ', $leaks),
            $leaks === [] ? '' : 'The .htaccess files are missing or ignored. Upload .htaccess (root) and the .htaccess files of config/, storage/, src/, includes/, lib/, tools/ and database/ from the package.'];
        // a PHP file in uploads must never run: write a harmless probe, request it, remove it
        $name = 'ridhu-exec-probe-' . bin2hex(random_bytes(6)) . '.php';
        $probe = APP_ROOT . '/assets/uploads/' . $name;
        $ran = null;
        if (@file_put_contents($probe, "<?php echo 'RIDHU-EXEC-' . (6 * 7);\n") !== false) {
            try {
                $r = $get('assets/uploads/' . $name);
                $ran = $r !== null && str_contains($r['body'], 'RIDHU-EXEC-42');
            } finally {
                @unlink($probe);
            }
        }
        $c[] = ['Scripts in uploads', $ran === null ? self::INFO : ($ran ? self::FAIL : self::PASS), $ran === null ? 'Not tested (assets/uploads is not writable)' : ($ran ? 'A PHP file in assets/uploads/ was executed' : 'PHP files in assets/uploads/ are not executed'),
            $ran ? 'Upload assets/uploads/.htaccess from the package.' : ''];
        $lst = $get('assets/uploads/');
        $listing = $lst !== null && $lst['code'] === 200 && preg_match('/Index of|Directory listing/i', $lst['body']);
        $c[] = ['Directory listings', $listing ? self::FAIL : self::PASS, $listing ? '/assets/uploads/ lists its files' : 'Folders without an index page are not listed', $listing ? 'Keep “Options -Indexes” in the root .htaccess.' : ''];
        if (str_starts_with($base, 'https://')) {
            $plain = Http::get('http://' . substr($base, 8) . '/', 'GET', 10);
            $redir = $plain !== null && in_array($plain['code'], [301, 302, 307, 308], true) && str_starts_with((string) ($plain['headers']['location'] ?? ''), 'https://');
            $c[] = ['HTTP → HTTPS redirect', $redir ? self::PASS : self::WARN, $plain === null ? 'http:// did not answer' : ($redir ? 'http:// answers ' . $plain['code'] . ' to https://' : 'http:// answered ' . $plain['code'] . ' without redirecting'),
                $redir ? '' : 'Turn on “Force HTTPS” in ' . $p . ($p === 'hPanel' ? ' → Security → SSL' : '') . ', or keep the canonical block of the root .htaccess.'];
            $tls = Http::get($base . '/', 'HEAD', 10);
            $c[] = ['SSL certificate', $tls !== null ? self::PASS : self::FAIL, $tls !== null ? 'Valid for ' . parse_url($base, PHP_URL_HOST) : 'Not trusted: ' . Http::lastError(),
                $tls !== null ? '' : 'Install or renew the SSL certificate (' . $p . ($p === 'hPanel' ? ' → Security → SSL' : '') . ').'];
            $hsts = isset($home['headers']['strict-transport-security']);
            $c[] = ['HSTS header', $hsts ? self::PASS : self::INFO, $hsts ? 'Sent' : 'Not sent on this answer', ''];
        }
        // cron.php refuses a request without its token before the application starts (no database), so a CMS answer
        // here is always 403. Anything else came from in front of the CMS (web server limits, CDN, firewall): one retry
        // after a pause, then the answer is reported with who sent it.
        $cr = Http::get($base . '/cron.php', 'GET', 10, ['verify_tls' => false]);
        if ($cr !== null && $cr['code'] !== 403) {
            usleep(1500000);
            $cr = Http::get($base . '/cron.php', 'GET', 10, ['verify_tls' => false]) ?? $cr;
        }
        $byCms = $cr !== null && isset($cr['headers']['x-ridhu-cron']);
        $server = $cr !== null ? trim((string) ($cr['headers']['server'] ?? '')) : '';
        $c[] = ['Web cron without token', $cr !== null && $cr['code'] === 403 ? self::PASS : ($cr === null ? self::INFO : self::FAIL),
            $cr === null ? 'cron.php did not answer: ' . Http::lastError()
                : 'cron.php without the secret answered HTTP ' . $cr['code'] . ($cr['code'] === 403 ? ' (refused, as it should be)'
                    : ($byCms ? ' from Ridhu CMS' : ', and the answer did not come from Ridhu CMS but from ' . ($server !== '' ? '“' . mb_substr($server, 0, 40) . '”' : 'the web server or a proxy in front of it'))),
            $cr === null || $cr['code'] === 403 ? '' : ($byCms ? 'Upload cron.php from this version again.'
                : 'Your host or CDN answered for the CMS (often a limit on requests the server makes to itself, or a firewall rule). Cron jobs that call cron.php with the token are affected the same way: prefer the command-line cron job (below), or allow the server\'s own address in the firewall / CDN.')];
        $out = ['at' => date('c'), 'loopback' => true, 'checks' => $c];
        Settings::set('hosting_http_checks', (string) json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return $out;
    }

    private static function ago(int $s): string
    {
        return $s < 120 ? $s . ' s' : ($s < 7200 ? round($s / 60) . ' min' : ($s < 172800 ? round($s / 3600) . ' h' : round($s / 86400) . ' days'));
    }
}
