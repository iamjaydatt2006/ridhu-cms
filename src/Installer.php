<?php

declare(strict_types=1);

namespace App;

use PDO;
use Throwable;

/**
 * Installation logic for install.php (the wizard is the presentation; everything that checks, connects or writes is
 * here). Runs before the site is configured: no bootstrap, no autoloader, no App\Database. Only PasswordPolicy is used.
 *
 * Installation stages (STAGES) are real server operations, run one request each by the wizard (or all in one request
 * without JavaScript). Every stage can be repeated safely:
 *   validate  every value again (the server decides, not the browser) and the server requirements
 *   connect   connect, check the server version and privileges, create the database only when asked, refuse to
 *             replace existing tables unless that was confirmed
 *   schema    import database/install.sql (DROP + CREATE of the CMS tables only), then demo.sql when chosen
 *   admin     the administrator account (prepared statements; only a bcrypt hash is ever kept) + site settings
 *   config    write config/config.php atomically (temporary file + rename, mode 0640); never over an existing file
 *   finalize  write config/install.lock, verify the account and the lock
 * The installer refuses to run when config/config.php, config/config.local.php or config/install.lock exists.
 */
final class Installer
{
    public const STAGES = [
        'validate' => 'Validating configuration',
        'connect'  => 'Connecting to database',
        'schema'   => 'Importing database schema',
        'admin'    => 'Creating administrator account',
        'config'   => 'Saving configuration',
        'finalize' => 'Finalizing installation',
    ];

    /** Site languages the CMS supports (Admin » SEO » Default language uses the same codes). Left-to-right only. */
    public const LANGUAGES = [
        'en' => 'English', 'hi' => 'Hindi (हिन्दी)', 'mr' => 'Marathi (मराठी)', 'gu' => 'Gujarati (ગુજરાતી)',
        'bn' => 'Bengali (বাংলা)', 'pa' => 'Punjabi (ਪੰਜਾਬੀ)', 'ta' => 'Tamil (தமிழ்)', 'te' => 'Telugu (తెలుగు)',
        'kn' => 'Kannada (ಕನ್ನಡ)', 'ml' => 'Malayalam (മലയാളം)', 'or' => 'Odia (ଓଡ଼ିଆ)',
    ];

    public function __construct(private string $root)
    {
    }

    public function configFile(): string { return $this->root . '/config/config.php'; }
    public function lockFile(): string { return $this->root . '/config/install.lock'; }
    public function schemaFile(): string { return $this->root . '/database/install.sql'; }
    public function demoFile(): string { return $this->root . '/database/demo/demo.sql'; }

    /** Fail closed: any configuration or the lock means the site is installed. */
    public function installed(): bool
    {
        return is_file($this->configFile()) || is_file($this->lockFile()) || is_file($this->root . '/config/config.local.php');
    }

    // ------------------------------------------------------------------ step 1: requirements

    /**
     * Requirement groups: [title => list of [label, status pass|warn|fail, detail, how to fix]].
     * Paths are shown relative to the website folder (no server paths in the page).
     */
    public function requirements(): array
    {
        $ext = static fn (string $e): bool => extension_loaded($e);
        $bytes = static function (string $v): int {
            $v = trim($v);
            if ($v === '' || $v === '-1') { return -1; }
            $n = (int) $v;
            return match (strtolower(substr($v, -1))) { 'g' => $n * 1073741824, 'm' => $n * 1048576, 'k' => $n * 1024, default => $n };
        };
        $phpFix = 'Choose PHP 8.1 or newer in cPanel » MultiPHP Manager (or ask your host).';
        $extFix = static fn (string $e): string => 'Enable the “' . $e . '” extension in cPanel » Select PHP Version » Extensions (or ask your host).';

        $server = [];
        $server[] = ['PHP version', version_compare(PHP_VERSION, '8.1.0', '>=') ? 'pass' : 'fail', 'PHP ' . PHP_VERSION . ' (8.1 or newer required)', $phpFix];
        $server[] = ['Database driver (pdo_mysql)', $ext('pdo_mysql') ? 'pass' : 'fail', $ext('pdo_mysql') ? 'Installed: connects to MySQL 5.7+ / MariaDB 10.4+' : 'Not installed: the site cannot connect to MySQL', $extFix('pdo_mysql')];
        $server[] = ['Unicode text (mbstring)', $ext('mbstring') ? 'pass' : 'fail', $ext('mbstring') ? 'Installed' : 'Not installed', $extFix('mbstring')];
        $server[] = ['File type detection (fileinfo)', $ext('fileinfo') ? 'pass' : 'fail', $ext('fileinfo') ? 'Installed: checks uploaded files' : 'Not installed: uploads cannot be checked', $extFix('fileinfo')];
        $img = $ext('imagick') ? 'Imagick' : ($ext('gd') ? 'GD' : '');
        $server[] = ['Image library (Imagick or GD)', $img !== '' ? 'pass' : 'fail', $img !== '' ? $img . ' is available' : 'Neither Imagick nor GD is installed: images cannot be resized', $extFix('imagick') . ' GD also works.'];
        $server[] = ['Encryption (openssl)', $ext('openssl') ? 'pass' : 'warn', $ext('openssl') ? 'Installed' : 'Not installed: push notifications and encrypted backups will not work', $extFix('openssl')];
        $server[] = ['ZIP archives (zip)', $ext('zip') ? 'pass' : 'warn', $ext('zip') ? 'Installed' : 'Not installed: backups and ZIP downloads will not work', $extFix('zip')];
        $server[] = ['Outgoing connections (curl)', $ext('curl') ? 'pass' : 'warn', $ext('curl') ? 'Installed' : 'Not installed: IndexNow, YouTube and link checks use a slower fallback', $extFix('curl')];
        $server[] = ['Photo data (exif)', $ext('exif') ? 'pass' : 'warn', $ext('exif') ? 'Installed' : 'Not installed: photos are not turned upright automatically', $extFix('exif')];
        $server[] = ['XML (dom)', $ext('dom') ? 'pass' : 'warn', $ext('dom') ? 'Installed' : 'Not installed: sitemap and SEO checks are limited', $extFix('dom')];
        $mem = $bytes((string) ini_get('memory_limit'));
        $server[] = ['Memory limit', $mem === -1 || $mem >= 128 * 1048576 ? 'pass' : 'warn', (string) ini_get('memory_limit') . ' (128M or more recommended for image processing)', 'Raise memory_limit in cPanel » MultiPHP INI Editor.'];
        $up = $bytes((string) ini_get('upload_max_filesize'));
        $server[] = ['Upload size limit', $up === -1 || $up >= 8 * 1048576 ? 'pass' : 'warn', (string) ini_get('upload_max_filesize') . ' per file (8M or more recommended)', 'Raise upload_max_filesize and post_max_size in cPanel » MultiPHP INI Editor.'];
        $https = self::isHttps();
        $local = self::isLocalHost();
        $server[] = ['Secure connection (HTTPS)', $https ? 'pass' : ($local ? 'pass' : 'warn'), $https ? 'This page was opened over HTTPS' : ($local ? 'Local test server: HTTPS not needed' : 'This page was opened over plain HTTP: passwords you enter here are not encrypted'), 'Install an SSL certificate (cPanel » SSL/TLS Status » Run AutoSSL) and open https://your-domain/install.php.'];

        $files = [];
        $dir = function (string $rel, string $why, bool $required) use (&$files): void {
            $abs = $this->root . '/' . $rel;
            $ok = is_dir($abs) ? is_writable($abs) : (is_dir(dirname($abs)) && is_writable(dirname($abs)));
            $detail = is_dir($abs) ? ($ok ? 'Writable · ' . $why : 'Not writable · ' . $why) : ($ok ? 'Will be created · ' . $why : 'Missing · ' . $why);
            $files[] = [$rel . '/', $ok ? 'pass' : ($required ? 'fail' : 'warn'), $detail,
                'In cPanel » File Manager, make sure the folder ' . $rel . '/ exists, belongs to your account and has permission 755. Never use 777.'];
        };
        $dir('config', 'the installer saves config/config.php here', true);
        $dir('assets/uploads', 'uploaded images and files', true);
        $dir('storage', 'cache, logs and backups', true);
        $dir('errors', 'generated error pages', false);
        $sql = is_file($this->schemaFile()) && is_readable($this->schemaFile());
        $files[] = ['database/install.sql', $sql ? 'pass' : 'fail', $sql ? 'Database schema found' : 'Missing: the database cannot be created', 'Upload the complete Ridhu CMS package again (or deploy it with cPanel Git Version Control).'];
        $demo = is_file($this->demoFile());
        $files[] = ['database/demo/demo.sql', $demo ? 'pass' : 'warn', $demo ? 'Demo content available (optional)' : 'Missing: the demo content option is not available', 'Upload database/demo/ from the package if you want the demo content.'];
        $admin = is_file($this->root . '/admin/login.php');
        $files[] = ['admin/', $admin ? 'pass' : 'warn', $admin ? 'Admin panel found' : 'Missing: the admin panel will not open after installation', 'Upload the folder database/admin/ as admin/ in the website folder (cPanel deployments do this automatically).'];

        return ['Server' => $server, 'Files and folders' => $files];
    }

    /** @return array{pass:int,warn:int,fail:int} */
    public static function tally(array $groups): array
    {
        $t = ['pass' => 0, 'warn' => 0, 'fail' => 0];
        foreach ($groups as $items) {
            foreach ($items as $i) {
                $t[$i[1]]++;
            }
        }
        return $t;
    }

    // ------------------------------------------------------------------ validation (authoritative)

    /** @return array{0:array<string,mixed>,1:array<string,string>} [clean values, field => error] */
    public static function validateDatabase(array $in): array
    {
        $v = [
            'host' => trim((string) ($in['host'] ?? '')),
            'port' => trim((string) ($in['port'] ?? '')),
            'name' => trim((string) ($in['name'] ?? '')),
            'user' => trim((string) ($in['user'] ?? '')),
            'pass' => (string) ($in['pass'] ?? ''),
        ];
        $e = [];
        if ($v['host'] === '') {
            $e['host'] = 'Enter the database host. On cPanel this is usually localhost.';
        } elseif (strlen($v['host']) > 255 || !preg_match('/^(?:[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?|\[?[0-9A-Fa-f:.]+\]?)$/', $v['host'])) {
            $e['host'] = 'Enter a host name or IP address only (for example localhost or 127.0.0.1), without http:// or a port.';
        }
        if ($v['port'] === '') {
            $v['port'] = '3306';
        }
        if (!ctype_digit($v['port']) || (int) $v['port'] < 1 || (int) $v['port'] > 65535) {
            $e['port'] = 'Enter a port number between 1 and 65535 (MySQL uses 3306).';
        }
        if ($v['name'] === '') {
            $e['name'] = 'Enter the database name.';
        } elseif (!preg_match('/^[A-Za-z0-9_$-]{1,64}$/', $v['name'])) {
            $e['name'] = 'Use up to 64 letters, numbers, underscores (_), hyphens or $.';
        }
        if ($v['user'] === '') {
            $e['user'] = 'Enter the database username.';
        } elseif (strlen($v['user']) > 80 || preg_match('/[\x00-\x1F\x7F`\'"\\\\]/', $v['user'])) {
            $e['user'] = 'The username contains characters that are not allowed.';
        }
        if (strlen($v['pass']) > 512 || str_contains($v['pass'], "\0")) {
            $e['pass'] = 'The password is not valid.';
        }
        $v['port'] = (int) $v['port'];
        return [$v, $e];
    }

    /** @return array{0:array<string,string>,1:array<string,string>} */
    public static function validateSite(array $in): array
    {
        $v = [
            'name'     => trim(preg_replace('/\s+/u', ' ', (string) ($in['name'] ?? '')) ?? ''),
            'url'      => rtrim(trim((string) ($in['url'] ?? '')), '/'),
            'timezone' => trim((string) ($in['timezone'] ?? '')),
            'lang'     => trim((string) ($in['lang'] ?? 'en')),
        ];
        $e = [];
        if ($v['name'] === '') {
            $e['name'] = 'Enter the name of your website.';
        } elseif (mb_strlen($v['name'], 'UTF-8') > 120 || preg_match('/[<>\x00-\x1F]/u', $v['name'])) {
            $e['name'] = 'Use up to 120 characters, without < or >.';
        }
        $p = $v['url'] !== '' ? parse_url($v['url']) : false;
        if ($v['url'] === '') {
            $e['url'] = 'Enter the address of your website, for example https://www.example.com.';
        } elseif (!filter_var($v['url'], FILTER_VALIDATE_URL) || !is_array($p) || !in_array(strtolower((string) ($p['scheme'] ?? '')), ['http', 'https'], true)
            || empty($p['host']) || isset($p['query']) || isset($p['fragment']) || isset($p['user']) || isset($p['pass'])) {
            $e['url'] = 'Enter a full address starting with https:// (no ?query or #fragment), for example https://www.example.com.';
        }
        if (!in_array($v['timezone'], timezone_identifiers_list(), true)) {
            $e['timezone'] = 'Choose a timezone from the list.';
        }
        if (!isset(self::LANGUAGES[$v['lang']])) {
            $e['lang'] = 'Choose a language from the list.';
        }
        return [$v, $e];
    }

    /** @return array{0:array<string,string>,1:array<string,string>} values without the password */
    public static function validateAdmin(array $in): array
    {
        $v = [
            'user'  => trim((string) ($in['user'] ?? '')),
            'email' => trim((string) ($in['email'] ?? '')),
        ];
        $pass = (string) ($in['pass'] ?? '');
        $confirm = (string) ($in['confirm'] ?? '');
        $e = [];
        if (!preg_match('/^[A-Za-z0-9._-]{3,80}$/', $v['user'])) {
            $e['user'] = 'Use 3 to 80 letters, numbers, dots, hyphens or underscores (no spaces).';
        }
        if (strlen($v['email']) > 160 || !filter_var($v['email'], FILTER_VALIDATE_EMAIL)) {
            $e['email'] = 'Enter a valid e-mail address, for example you@example.com.';
        }
        $problems = PasswordPolicy::problems($pass, ['username' => $v['user'], 'email' => $v['email']]);
        if ($pass === '') {
            $e['pass'] = 'Choose a password.';
        } elseif ($problems !== []) {
            $e['pass'] = implode(' ', $problems);
        }
        if (!isset($e['pass']) && !hash_equals($pass, $confirm)) {
            $e['confirm'] = 'The two passwords do not match.';
        }
        return [$v, $e];
    }

    // ------------------------------------------------------------------ database

    public function connect(array $db, bool $useDatabase = true): PDO
    {
        $dsn = sprintf('mysql:host=%s;port=%d;charset=utf8mb4', trim((string) $db['host'], '[]'), (int) $db['port']);
        if ($useDatabase) {
            $dsn .= ';dbname=' . $db['name'];
        }
        return new PDO($dsn, (string) $db['user'], (string) $db['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 8,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }

    /** Tables install.sql replaces (DROP TABLE IF EXISTS + CREATE). @return list<string> */
    public function schemaTables(): array
    {
        preg_match_all('/^DROP TABLE IF EXISTS `([A-Za-z0-9_]+)`/m', (string) @file_get_contents($this->schemaFile()), $m);
        return array_values(array_unique($m[1]));
    }

    /**
     * Test the connection and the target database. Read-only, except: CREATE DATABASE when $create (explicitly
     * chosen) and the database is missing; a uniquely named probe table that is created and dropped to prove the
     * user may create tables.
     *
     * @return array{ok:bool,message:string,missing?:bool,version?:string,created?:bool,tables?:int,conflicts?:list<string>}
     */
    public function inspectDatabase(array $db, bool $create = false): array
    {
        try {
            $pdo = $this->connect($db, false);
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => self::dbError($e)];
        }
        $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
        if (($why = self::versionProblem($version)) !== '') {
            return ['ok' => false, 'message' => $why, 'version' => $version];
        }
        $name = (string) $db['name'];
        $created = false;
        try {
            $pdo->exec('USE `' . str_replace('`', '', $name) . '`');
        } catch (Throwable $e) {
            $code = self::dbCode($e);
            if ($code !== 1049) {
                return ['ok' => false, 'message' => self::dbError($e), 'version' => $version];
            }
            if (!$create) {
                return ['ok' => false, 'missing' => true, 'version' => $version, 'message' => 'The connection works, but the database “' . $name . '” does not exist. '
                    . 'Create it in cPanel » MySQL Databases (and add this user to it with All Privileges), then test again. '
                    . 'If your database user may create databases, you can also let the installer try.'];
            }
            try {
                $pdo->exec('CREATE DATABASE `' . str_replace('`', '', $name) . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
                $pdo->exec('USE `' . str_replace('`', '', $name) . '`');
                $created = true;
            } catch (Throwable $e2) {
                self::log($e2);
                return ['ok' => false, 'missing' => true, 'version' => $version, 'message' => 'The database “' . $name . '” does not exist and this user is not allowed to create it. '
                    . 'Create it in cPanel » MySQL Databases, add the user to it with All Privileges, then test again.'];
            }
        }
        $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        $conflicts = array_values(array_intersect($this->schemaTables(), array_map('strval', $tables)));
        // prove CREATE / DROP privileges on a table name nobody else uses
        $probe = 'ridhu_install_probe_' . bin2hex(random_bytes(4));
        try {
            $pdo->exec("CREATE TABLE `{$probe}` (id INT) ENGINE=InnoDB");
            $pdo->exec("DROP TABLE `{$probe}`");
        } catch (Throwable $e) {
            self::log($e);
            return ['ok' => false, 'version' => $version, 'message' => 'The database user can connect but is not allowed to create tables. In cPanel » MySQL Databases, add the user to the database with All Privileges.'];
        }
        return ['ok' => true, 'version' => $version, 'created' => $created, 'tables' => count($tables), 'conflicts' => $conflicts,
            'message' => 'Connected to ' . self::serverName($version) . ($created ? '. The database was created.' : '.')];
    }

    private static function versionProblem(string $v): string
    {
        $num = preg_match('/(\d+\.\d+(?:\.\d+)?)-mariadb/i', $v, $m) || preg_match('/^(\d+\.\d+(?:\.\d+)?)/', $v, $m) ? $m[1] : '0';
        if (stripos($v, 'mariadb') !== false) {
            return version_compare($num, '10.4', '>=') ? '' : 'The database server is MariaDB ' . $num . '. Ridhu CMS needs MariaDB 10.4 or newer.';
        }
        return version_compare($num, '5.7', '>=') ? '' : 'The database server is MySQL ' . $num . '. Ridhu CMS needs MySQL 5.7 or newer.';
    }

    private static function serverName(string $v): string
    {
        $num = preg_match('/(\d+\.\d+(?:\.\d+)?)-mariadb/i', $v, $m) || preg_match('/^(\d+\.\d+(?:\.\d+)?)/', $v, $m) ? $m[1] : $v;
        return (stripos($v, 'mariadb') !== false ? 'MariaDB ' : 'MySQL ') . $num;
    }

    /** MySQL error number of a PDO exception (connection errors only carry it in the message). */
    public static function dbCode(Throwable $e): int
    {
        if ($e instanceof \PDOException && isset($e->errorInfo[1]) && is_int($e->errorInfo[1])) {
            return $e->errorInfo[1];
        }
        return preg_match('/\[(\d{4})\]/', $e->getMessage(), $m) ? (int) $m[1] : 0;
    }

    /** A message for the person installing: never the raw driver text (it names users and hosts); that goes to the log. */
    public static function dbError(Throwable $e): string
    {
        self::log($e);
        $code = self::dbCode($e);
        return match ($code) {
            1045 => 'The database server rejected the username or password. Check both. On cPanel the username starts with your account name, for example account_user.',
            1044, 1142 => 'This database user has no access to the database. In cPanel » MySQL Databases, add the user to the database with All Privileges.',
            1049 => 'The database does not exist. Check the name (on cPanel it starts with your account name, for example account_ridhu).',
            2002, 2003, 2006, 2013 => 'Could not reach a database server at this host and port. On cPanel the host is usually localhost and the port 3306.',
            2005 => 'The database host name is unknown. On cPanel use localhost.',
            1040 => 'The database server has too many connections right now. Wait a minute and try again.',
            default => 'The database server returned an error' . ($code ? ' (code ' . $code . ')' : '') . '. Check the details and try again; the server error log has more information.',
        };
    }

    private static function log(Throwable $e): void
    {
        error_log('[install] ' . get_class($e) . ' ' . self::dbCode($e) . ': ' . $e->getMessage());
    }

    /**
     * Split a SQL dump into statements on ";" outside strings and comments. "-- " and "#" line comments are dropped;
     * /* ... *\/ blocks (including MySQL's executable /*! ... *\/) are kept verbatim, so quotes or semicolons inside
     * comments can not cut a statement in two.
     */
    public static function splitSql(string $sql): array
    {
        $out = []; $cur = ''; $len = strlen($sql); $inStr = false; $q = '';
        for ($i = 0; $i < $len; $i++) {
            $ch = $sql[$i];
            if ($inStr) {
                $cur .= $ch;
                if ($ch === '\\') { $cur .= ($sql[$i + 1] ?? ''); $i++; continue; }
                if ($ch === $q) { $inStr = false; }
                continue;
            }
            $next = $sql[$i + 1] ?? '';
            $lineStart = $i === 0 || $sql[$i - 1] === "\n" || trim(substr($cur, (int) strrpos("\n" . $cur, "\n"))) === '';
            if (($ch === '-' && $next === '-' && in_array($sql[$i + 2] ?? "\n", [' ', "\t", "\n", "\r"], true)) || ($ch === '#' && $lineStart)) {
                $e = strpos($sql, "\n", $i);
                $i = $e === false ? $len : $e;
                $cur .= "\n";
                continue;
            }
            if ($ch === '/' && $next === '*') {
                $e = strpos($sql, '*/', $i + 2);
                $e = $e === false ? $len : $e + 2;
                $cur .= substr($sql, $i, $e - $i);
                $i = $e - 1;
                continue;
            }
            if ($ch === "'" || $ch === '"' || $ch === '`') { $inStr = true; $q = $ch; $cur .= $ch; }
            elseif ($ch === ';') { $out[] = $cur; $cur = ''; }
            else { $cur .= $ch; }
        }
        if (trim($cur) !== '') { $out[] = $cur; }
        return $out;
    }

    // ------------------------------------------------------------------ installation stages

    /**
     * Run one stage. $s = the wizard state: db, site, admin (user, email, hash), options (demo, create_db,
     * replace_confirmed), done (stage => true).
     *
     * @return array{ok:bool,message:string}
     */
    public function runStage(string $stage, array $s): array
    {
        if (!isset(self::STAGES[$stage])) {
            return ['ok' => false, 'message' => 'Unknown installation step.'];
        }
        @set_time_limit(300);
        try {
            return match ($stage) {
                'validate' => $this->stageValidate($s),
                'connect'  => $this->stageConnect($s),
                'schema'   => $this->stageSchema($s),
                'admin'    => $this->stageAdmin($s),
                'config'   => $this->stageConfig($s),
                'finalize' => $this->stageFinalize($s),
            };
        } catch (\PDOException $e) {
            return ['ok' => false, 'message' => self::dbError($e)];
        } catch (Throwable $e) {
            error_log('[install] ' . $stage . ': ' . get_class($e) . ': ' . $e->getMessage());
            return ['ok' => false, 'message' => 'An unexpected error stopped this step. The server error log has the details.'];
        }
    }

    private function stageValidate(array $s): array
    {
        if (is_file($this->configFile()) || is_file($this->root . '/config/config.local.php')) {
            return ['ok' => false, 'message' => 'A configuration file already exists. The installer never overwrites an existing configuration.'];
        }
        $fails = [];
        foreach ($this->requirements() as $items) {
            foreach ($items as $i) {
                if ($i[1] === 'fail') { $fails[] = $i[0]; }
            }
        }
        if ($fails !== []) {
            return ['ok' => false, 'message' => 'Server requirements are not met: ' . implode(', ', $fails) . '. Go back to step 1.'];
        }
        [, $e1] = self::validateDatabase($s['db'] ?? []);
        [, $e2] = self::validateSite($s['site'] ?? []);
        $admin = $s['admin'] ?? [];
        $bad = $e1 + $e2;
        if (!preg_match('/^[A-Za-z0-9._-]{3,80}$/', (string) ($admin['user'] ?? '')) || !filter_var((string) ($admin['email'] ?? ''), FILTER_VALIDATE_EMAIL)
            || !str_starts_with((string) ($admin['hash'] ?? ''), '$2y$')) {
            $bad['admin'] = 'administrator account';
        }
        if ($bad !== []) {
            return ['ok' => false, 'message' => 'Some details are missing or invalid. Go back and check the database, website and administrator steps.'];
        }
        if (!empty($s['options']['demo']) && !is_file($this->demoFile())) {
            return ['ok' => false, 'message' => 'Demo content was chosen, but database/demo/demo.sql is missing.'];
        }
        return ['ok' => true, 'message' => 'All details and server requirements checked.'];
    }

    private function stageConnect(array $s): array
    {
        $r = $this->inspectDatabase($s['db'], !empty($s['options']['create_db']));
        if (!$r['ok']) {
            return ['ok' => false, 'message' => $r['message']];
        }
        if (($r['conflicts'] ?? []) !== [] && empty($s['options']['replace_confirmed'])) {
            return ['ok' => false, 'message' => 'The database already contains ' . count($r['conflicts']) . ' Ridhu CMS tables, and replacing them was not confirmed. Go back to step 2.'];
        }
        return ['ok' => true, 'message' => $r['message'] . ' The user may create tables.'];
    }

    private function stageSchema(array $s): array
    {
        $pdo = $this->connect($s['db']);
        $files = ['database schema' => $this->schemaFile()];
        if (!empty($s['options']['demo'])) {
            $files['demo content'] = $this->demoFile();
        }
        $count = 0;
        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        foreach ($files as $what => $file) {
            $n = 0;
            foreach (self::splitSql((string) file_get_contents($file)) as $stmt) {
                $sql = trim($stmt);
                if ($sql === '' || str_starts_with($sql, '--')) {
                    continue;
                }
                $n++;
                try {
                    $pdo->exec($sql);
                } catch (\PDOException $e) {
                    self::log($e);
                    return ['ok' => false, 'message' => 'Importing the ' . $what . ' stopped at statement ' . $n . ' (database error ' . self::dbCode($e) . '). '
                        . 'Nothing outside the Ridhu CMS tables was changed. Fix the cause and retry this step.'];
                }
            }
            $count += $n;
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
        $tables = count(array_intersect($this->schemaTables(), $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN)));
        return ['ok' => true, 'message' => $tables . ' tables created' . (!empty($s['options']['demo']) ? ', demo content imported' : '') . ' (' . $count . ' statements).'];
    }

    private function stageAdmin(array $s): array
    {
        $pdo = $this->connect($s['db']);
        $a = $s['admin'];
        $id = (int) $pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn();
        if ($id === 0) {
            return ['ok' => false, 'message' => 'The imported data has no administrator row. Retry the “Importing database schema” step.'];
        }
        $st = $pdo->prepare('SELECT username, email FROM users WHERE (username = ? OR email = ?) AND id <> ? LIMIT 1');
        $st->execute([$a['user'], $a['email'], $id]);
        if ($clash = $st->fetch()) {
            $what = strcasecmp((string) $clash['username'], (string) $a['user']) === 0 ? 'username' : 'e-mail address';
            return ['ok' => false, 'message' => 'The ' . $what . ' is already used by another account in the demo content. Go back to step 4 and choose another one.'];
        }
        $pdo->prepare("UPDATE users SET username = ?, email = ?, password_hash = ?, status = 'active' WHERE id = ?")
            ->execute([$a['user'], $a['email'], $a['hash'], $id]);
        $set = $pdo->prepare('INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
        $set->execute(['site_name', $s['site']['name']]);
        $set->execute(['site_lang', $s['site']['lang']]);
        return ['ok' => true, 'message' => 'Administrator “' . $a['user'] . '” created; website name and language saved.'];
    }

    private function stageConfig(array $s): array
    {
        $file = $this->configFile();
        if (is_file($file)) {
            return ['ok' => false, 'message' => 'config/config.php already exists. The installer never overwrites an existing configuration.'];
        }
        $db = $s['db'];
        $site = $s['site'];
        $php = "<?php\n\ndeclare(strict_types=1);\n\n/** Generated by install.php on " . date('Y-m-d H:i') . ". Holds the database password: keep it private, never commit it. */\nreturn [\n"
            . "    'db' => [\n"
            . "        'host'    => " . var_export((string) $db['host'], true) . ",\n"
            . "        'port'    => " . (int) $db['port'] . ",\n"
            . "        'name'    => " . var_export((string) $db['name'], true) . ",\n"
            . "        'user'    => " . var_export((string) $db['user'], true) . ",\n"
            . "        'pass'    => " . var_export((string) $db['pass'], true) . ",\n"
            . "        'charset' => 'utf8mb4',\n"
            . "    ],\n"
            . "    'app' => [\n"
            . "        'name'     => " . var_export((string) $site['name'], true) . ",\n"
            . "        'debug'    => false,\n"
            . "        'base_url' => " . var_export((string) $site['url'], true) . ",\n"
            . "        'timezone' => " . var_export((string) $site['timezone'], true) . ",\n"
            . "        'locale'   => " . var_export((string) $site['lang'], true) . ",\n"
            . "    ],\n"
            . "    // Product name shown in the admin, on the login page and here (white-label: change it freely)\n"
            . "    'cms' => ['name' => 'Ridhu CMS'],\n"
            . "];\n";
        $tmp = dirname($file) . '/.config-' . bin2hex(random_bytes(6)) . '.tmp';
        if (@file_put_contents($tmp, $php, LOCK_EX) !== strlen($php)) {
            @unlink($tmp);
            return ['ok' => false, 'message' => 'config/config.php could not be written. Make the config/ folder writable (permission 755, owned by your account) and retry.'];
        }
        @chmod($tmp, 0640);
        // link() fails when the target exists: never replaces a configuration created in the meantime
        if (!@link($tmp, $file) && (is_file($file) || !@rename($tmp, $file))) {
            @unlink($tmp);
            return ['ok' => false, 'message' => is_file($file) ? 'config/config.php appeared while installing. It was not overwritten.' : 'config/config.php could not be saved. Check the permissions of config/ and retry.'];
        }
        @unlink($tmp);
        $check = (static fn (string $f) => include $f)($file);
        if (!is_array($check) || ($check['db']['name'] ?? null) !== $db['name']) {
            return ['ok' => false, 'message' => 'config/config.php was written but could not be read back. Check the file in File Manager.'];
        }
        return ['ok' => true, 'message' => 'config/config.php saved (readable only by your account) and verified.'];
    }

    private function stageFinalize(array $s): array
    {
        if (!is_file($this->lockFile())) {
            if (@file_put_contents($this->lockFile(), 'installed ' . date('c') . "\n", LOCK_EX) === false) {
                return ['ok' => false, 'message' => 'config/install.lock could not be written. The site is installed (config/config.php exists, so the installer stays closed), but check the config/ folder permissions.'];
            }
            @chmod($this->lockFile(), 0640);
        }
        $pdo = $this->connect($s['db']);
        $st = $pdo->prepare("SELECT COUNT(*) FROM users WHERE username = ? AND password_hash = ? AND role = 'admin' AND status = 'active'");
        $st->execute([$s['admin']['user'], $s['admin']['hash']]);
        if ((int) $st->fetchColumn() !== 1) {
            return ['ok' => false, 'message' => 'The administrator account could not be verified. Retry the “Creating administrator account” step.'];
        }
        return ['ok' => true, 'message' => 'Installation locked (config/install.lock) and the administrator account verified.'];
    }

    // ------------------------------------------------------------------ environment

    public static function isHttps(): bool
    {
        return (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
            || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443'
            || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    }

    public static function isLocalHost(): bool
    {
        $h = strtolower(explode(':', (string) ($_SERVER['HTTP_HOST'] ?? ''))[0]);
        return $h === 'localhost' || str_starts_with($h, '127.') || $h === '[' || str_ends_with($h, '.test') || str_ends_with($h, '.local');
    }

    /** The address this installer was opened at, as the default website URL (folder installs included). */
    public static function guessUrl(): string
    {
        $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
        if (!preg_match('/^[A-Za-z0-9.:\[\]-]{1,255}$/', $host)) {
            $host = 'localhost';
        }
        $dir = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/install.php'))), '/');
        return (self::isHttps() ? 'https' : 'http') . '://' . $host . $dir;
    }

    /** cPanel prefixes database and user names with the account name: guessed from the owner of this file. */
    public function accountPrefix(): string
    {
        $owner = function_exists('posix_getpwuid') && ($pw = @posix_getpwuid((int) @fileowner($this->root . '/install.php'))) ? (string) $pw['name'] : (string) @get_current_user();
        return preg_match('/^[a-z][a-z0-9]{1,15}$/', $owner) && !in_array($owner, ['root', 'www', 'nobody', 'apache', 'nginx', 'daemon'], true) && !str_starts_with($owner, 'www') ? $owner : '';
    }
}
