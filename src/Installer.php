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
 * without JavaScript). Every stage can be repeated safely, and the database remembers what finished
 * (settings.install_state, see App\InstallDb):
 *   validate  every value again (the server decides, not the browser), the server requirements, and write access to
 *             config/ (found now, before any table exists)
 *   connect   connect, check the server version and privileges, inspect the database; the recovery mode chosen in
 *             step 2 (new, resume, repair, reset) must be valid for what the database holds now
 *   schema    new: import database/install.sql; resume/repair: create only what is missing (backup first when
 *             anything is changed); reset: verified backup, drop only Ridhu CMS tables, import
 *   admin     the administrator account (prepared statements; only a bcrypt hash is ever kept) + site settings;
 *             updates the existing account in place; an existing live site's accounts are not changed
 *   config    config/config.php via App\InstallConfig (atomic, verified, never over a different file)
 *   finalize  verify the account and the saved configuration, write config/install.lock, mark the installation done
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

    /** 'hostinger' | 'cpanel' | 'plesk' | 'generic', from the installation path (the same rules as App\Hosting::panel). */
    public function panel(): string
    {
        $root = str_replace('\\', '/', (string) (realpath($this->root) ?: $this->root));
        return match (true) {
            (bool) preg_match('#^/home/u\d+/(?:domains/[^/]+/)?public_html#', $root) || is_dir('/opt/hostinger') => 'hostinger',
            (bool) preg_match('#^/var/www/vhosts/#', $root) => 'plesk',
            is_dir('/usr/local/cpanel') || (bool) preg_match('#^/home\d*/[a-z][a-z0-9]{0,15}/public_html#', $root) => 'cpanel',
            default => 'generic',
        };
    }

    /** Where to do something in this host's control panel ($what: php, ext, ini, ssl, files, db). */
    public function where(string $what): string
    {
        $map = [
            'hostinger' => ['php' => 'hPanel » Websites » Manage » Advanced » PHP Configuration » PHP versions', 'ext' => 'hPanel » Advanced » PHP Configuration » PHP extensions',
                'ini' => 'hPanel » Advanced » PHP Configuration » PHP options', 'ssl' => 'hPanel » Security » SSL', 'files' => 'hPanel » Files » File Manager', 'db' => 'hPanel » Databases » Management'],
            'cpanel' => ['php' => 'cPanel » MultiPHP Manager', 'ext' => 'cPanel » Select PHP Version » Extensions', 'ini' => 'cPanel » MultiPHP INI Editor',
                'ssl' => 'cPanel » SSL/TLS Status » Run AutoSSL', 'files' => 'cPanel » File Manager', 'db' => 'cPanel » MySQL Databases'],
            'plesk' => ['php' => 'Plesk » PHP Settings', 'ext' => 'Plesk » PHP Settings', 'ini' => 'Plesk » PHP Settings', 'ssl' => 'Plesk » SSL/TLS Certificates',
                'files' => 'Plesk » File Manager', 'db' => 'Plesk » Databases'],
        ];
        return $map[$this->panel()][$what] ?? ['php' => 'the PHP version setting of your hosting control panel', 'ext' => 'the PHP extensions setting of your hosting control panel',
            'ini' => 'the PHP options of your hosting control panel (or a .user.ini file)', 'ssl' => 'the SSL section of your hosting control panel',
            'files' => 'your hosting file manager', 'db' => 'the databases section of your hosting control panel'][$what];
    }

    /** Messages for database errors use the host's own wording (set by install.php). */
    public static string $dbPanel = 'cpanel';

    /** [where databases are managed, an example database name, the panel's name] for the database messages. */
    private static function dbHelp(): array
    {
        return match (self::$dbPanel) {
            'hostinger' => ['hPanel » Databases » Management', 'u123456789_ridhu', 'Hostinger'],
            'plesk' => ['Plesk » Databases', 'ridhu', 'Plesk'],
            'generic' => ['the databases section of your hosting control panel', 'ridhu', 'most hosts'],
            default => ['cPanel » MySQL Databases', 'account_ridhu', 'cPanel'],
        };
    }

    /** The admin panel (admin/) is missing but its source (database/admin/) is there and can be copied. */
    public function adminCopyable(): bool
    {
        return !is_file($this->root . '/admin/login.php') && is_file($this->root . '/database/admin/login.php')
            && (is_dir($this->root . '/admin') ? is_writable($this->root . '/admin') : is_writable($this->root));
    }

    /**
     * Set up admin/ from database/admin/ (a source download has only database/admin/; release packages and cPanel
     * deployments already have admin/). Copies files only, never overwrites a file that exists.
     */
    public function installAdmin(): bool
    {
        if (!$this->adminCopyable()) {
            return is_file($this->root . '/admin/login.php');
        }
        $src = $this->root . '/database/admin';
        $dst = $this->root . '/admin';
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        if (!is_dir($dst) && !@mkdir($dst, 0755)) {
            return false;
        }
        foreach ($it as $f) {
            $rel = substr($f->getPathname(), strlen($src) + 1);
            $to = $dst . '/' . $rel;
            if ($f->isDir()) {
                if (!is_dir($to) && !@mkdir($to, 0755)) {
                    return false;
                }
            } elseif (!is_file($to) && !@copy($f->getPathname(), $to)) {
                return false;
            } else {
                @chmod($to, 0644);
            }
        }
        return is_file($dst . '/login.php');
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
        $phpFix = 'Choose PHP 8.2 or newer in ' . $this->where('php') . ' (or ask your host).';
        $extFix = fn (string $e): string => 'Enable the “' . $e . '” extension in ' . $this->where('ext') . ' (or ask your host).';
        $ini = $this->where('ini');

        $server = [];
        $server[] = ['PHP version', version_compare(PHP_VERSION, '8.2.0', '>=') ? 'pass' : (version_compare(PHP_VERSION, '8.1.0', '>=') ? 'warn' : 'fail'),
            'PHP ' . PHP_VERSION . ' (8.1 or newer required, 8.2 or newer recommended)', $phpFix];
        $server[] = ['Database driver (pdo_mysql)', $ext('pdo_mysql') ? 'pass' : 'fail', $ext('pdo_mysql') ? 'Installed: connects to MySQL 5.7+ / MariaDB 10.4+' : 'Not installed: the site cannot connect to MySQL', $extFix('pdo_mysql')];
        foreach (['json' => 'Settings and editors (json)', 'ctype' => 'Input checks (ctype)', 'session' => 'Signing in (session)'] as $e => $label) {
            $server[] = [$label, $ext($e) ? 'pass' : 'fail', $ext($e) ? 'Installed' : 'Not installed', $extFix($e)];
        }
        $server[] = ['Unicode text (mbstring)', $ext('mbstring') ? 'pass' : 'fail', $ext('mbstring') ? 'Installed' : 'Not installed', $extFix('mbstring')];
        $server[] = ['File type detection (fileinfo)', $ext('fileinfo') ? 'pass' : 'fail', $ext('fileinfo') ? 'Installed: checks uploaded files' : 'Not installed: uploads cannot be checked', $extFix('fileinfo')];
        $img = $ext('imagick') ? 'Imagick' : ($ext('gd') ? 'GD' : '');
        $server[] = ['Image library (Imagick or GD)', $img !== '' ? 'pass' : 'fail', $img !== '' ? $img . ' is available' : 'Neither Imagick nor GD is installed: images cannot be resized', $extFix('imagick') . ' GD also works.'];
        $server[] = ['Encryption (openssl)', $ext('openssl') ? 'pass' : 'warn', $ext('openssl') ? 'Installed' : 'Not installed: push notifications and encrypted backups will not work', $extFix('openssl')];
        $server[] = ['ZIP archives (zip)', $ext('zip') ? 'pass' : 'warn', $ext('zip') ? 'Installed' : 'Not installed: backups and ZIP downloads will not work', $extFix('zip')];
        $server[] = ['Outgoing connections (curl)', $ext('curl') ? 'pass' : 'warn', $ext('curl') ? 'Installed' : 'Not installed: IndexNow, YouTube and link checks use a slower fallback', $extFix('curl')];
        $server[] = ['Update signatures (sodium)', function_exists('sodium_crypto_sign_verify_detached') ? 'pass' : 'warn', function_exists('sodium_crypto_sign_verify_detached') ? 'Installed' : 'Not installed: CMS updates cannot be installed from the admin', $extFix('sodium')];
        $server[] = ['Photo data (exif)', $ext('exif') ? 'pass' : 'warn', $ext('exif') ? 'Installed' : 'Not installed: photos are not turned upright automatically', $extFix('exif')];
        $server[] = ['XML (dom)', $ext('dom') ? 'pass' : 'warn', $ext('dom') ? 'Installed' : 'Not installed: sitemap and SEO checks are limited', $extFix('dom')];
        $mem = $bytes((string) ini_get('memory_limit'));
        $server[] = ['Memory limit', $mem === -1 || $mem >= 128 * 1048576 ? 'pass' : 'warn', (string) ini_get('memory_limit') . ' (128M or more recommended for image processing)', 'Raise memory_limit to 256M in ' . $ini . '.'];
        $up = $bytes((string) ini_get('upload_max_filesize'));
        $server[] = ['Upload size limit', $up === -1 || $up >= 8 * 1048576 ? 'pass' : 'warn', (string) ini_get('upload_max_filesize') . ' per file (8M or more recommended)', 'Raise upload_max_filesize and post_max_size in ' . $ini . '.'];
        $maxT = (int) ini_get('max_execution_time');
        $liftT = function_exists('set_time_limit') && !in_array('set_time_limit', array_map('trim', explode(',', (string) ini_get('disable_functions'))), true);
        $server[] = ['Time limit per request', $maxT === 0 || $maxT >= 120 || $liftT ? 'pass' : 'warn', ($maxT === 0 ? 'No limit' : $maxT . ' seconds') . ($liftT ? ' (the installer and backups can extend it)' : ''),
            'Raise max_execution_time to 300 in ' . $ini . ': importing the database and large backups need time.'];
        $https = self::isHttps();
        $local = self::isLocalHost();
        $server[] = ['Secure connection (HTTPS)', $https ? 'pass' : ($local ? 'pass' : 'warn'), $https ? 'This page was opened over HTTPS' : ($local ? 'Local test server: HTTPS not needed' : 'This page was opened over plain HTTP: passwords you enter here are not encrypted'), 'Install the SSL certificate (' . $this->where('ssl') . ') and open https://your-domain/install.php.'];

        $files = [];
        $dir = function (string $rel, string $why, bool $required) use (&$files): void {
            $abs = $this->root . '/' . $rel;
            $ok = is_dir($abs) ? is_writable($abs) : (is_dir(dirname($abs)) && is_writable(dirname($abs)));
            $detail = is_dir($abs) ? ($ok ? 'Writable · ' . $why : 'Not writable · ' . $why) : ($ok ? 'Will be created · ' . $why : 'Missing · ' . $why);
            $files[] = [$rel . '/', $ok ? 'pass' : ($required ? 'fail' : 'warn'), $detail,
                'In ' . $this->where('files') . ', make sure the folder ' . $rel . '/ exists, belongs to your account and has permission 755. Never use 777.'];
        };
        $dir('config', 'the installer saves config/config.php here', true);
        $dir('assets/uploads', 'uploaded images and files', true);
        $dir('storage', 'cache, logs and backups', true);
        $dir('errors', 'generated error pages', false);
        $sql = is_file($this->schemaFile()) && is_readable($this->schemaFile());
        $files[] = ['database/install.sql', $sql ? 'pass' : 'fail', $sql ? 'Database schema found' : 'Missing: the database cannot be created', 'Upload the complete Ridhu CMS package again (the ZIP from the release page, extracted in ' . $this->where('files') . ').'];
        $demo = is_file($this->demoFile());
        $files[] = ['database/demo/demo.sql', $demo ? 'pass' : 'warn', $demo ? 'Demo content available (optional)' : 'Missing: the demo content option is not available', 'Upload database/demo/ from the package if you want the demo content.'];
        $admin = is_file($this->root . '/admin/login.php');
        $copy = !$admin && $this->adminCopyable();
        $files[] = ['admin/', $admin || $copy ? 'pass' : 'warn', $admin ? 'Admin panel found' : ($copy ? 'Not set up yet: it is copied from database/admin/ when you continue' : 'Missing: the admin panel will not open after installation'),
            'Upload the folder database/admin/ as admin/ in the website folder (release packages already contain admin/).'];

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
            $e['host'] = 'Enter the database host. On ' . self::dbHelp()[2] . ' this is usually localhost.';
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
        $pdo = new PDO($dsn, (string) $db['user'], (string) $db['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 8,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci');   // literals and parameters: the tables' collation (see App\Database)
        return $pdo;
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
     * @return array{ok:bool,message:string,missing?:bool,version?:string,created?:bool,tables?:int,conflicts?:list<string>,report?:array<string,mixed>}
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
                    . 'Create it in ' . self::dbHelp()[0] . ' (and add this user to it with All Privileges), then test again. '
                    . 'If your database user may create databases, you can also let the installer try.'];
            }
            try {
                $pdo->exec('CREATE DATABASE `' . str_replace('`', '', $name) . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
                $pdo->exec('USE `' . str_replace('`', '', $name) . '`');
                $created = true;
            } catch (Throwable $e2) {
                self::log($e2);
                return ['ok' => false, 'missing' => true, 'version' => $version, 'message' => 'The database “' . $name . '” does not exist and this user is not allowed to create it. '
                    . 'Create it in ' . self::dbHelp()[0] . ', add the user to it with All Privileges, then test again.'];
            }
        }
        try {
            $report = $this->db()->inspect($pdo);
        } catch (Throwable $e) {
            self::log($e);
            return ['ok' => false, 'version' => $version, 'message' => 'The database could not be inspected (the user may lack the SELECT privilege on it). In ' . self::dbHelp()[0] . ', give the user all privileges on the database.'];
        }
        // prove CREATE / DROP privileges on a table name nobody else uses
        $probe = 'ridhu_install_probe_' . bin2hex(random_bytes(4));
        try {
            $pdo->exec("CREATE TABLE `{$probe}` (id INT) ENGINE=InnoDB");
            $pdo->exec("DROP TABLE `{$probe}`");
        } catch (Throwable $e) {
            self::log($e);
            return ['ok' => false, 'version' => $version, 'message' => 'The database user can connect but is not allowed to create tables. In ' . self::dbHelp()[0] . ', give the user all privileges on the database.'];
        }
        $info = DbCompat::parseVersion($version);
        return ['ok' => true, 'version' => $version, 'engine' => $info['engine'], 'created' => $created, 'tables' => $report['tables'], 'conflicts' => $report['ridhu'], 'report' => $report,
            'message' => 'Connected to ' . self::serverName($version) . ($created ? '. The database was created.' : '.') . ($info['note'] !== '' ? ' ' . $info['note'] : '')];
    }

    /** '' when the server is usable (see App\DbCompat for the support policy), else why not. */
    private static function versionProblem(string $v): string
    {
        $i = DbCompat::parseVersion($v);
        return $i['level'] === 'refused' ? $i['note'] : '';
    }

    private static function serverName(string $v): string
    {
        $i = DbCompat::parseVersion($v);
        return ($i['engine'] === 'mariadb' ? 'MariaDB ' : 'MySQL ') . $i['number'];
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
            1045 => 'The database server rejected the username or password. Check both' . (self::$dbPanel === 'generic' ? '.' : ': on ' . self::dbHelp()[2] . ' the username starts with the same prefix as the database name, for example ' . self::dbHelp()[1] . '.'),
            1044, 1142 => 'This database user has no access to the database. In ' . self::dbHelp()[0] . ', give the user all privileges on the database.',
            1049 => 'The database does not exist. Check the name (for example ' . self::dbHelp()[1] . '), as shown in ' . self::dbHelp()[0] . '.',
            2002, 2003, 2006, 2013 => 'Could not reach a database server at this host and port. On ' . self::dbHelp()[2] . ' the host is usually localhost and the port 3306.',
            2005 => 'The database host name is unknown. On ' . self::dbHelp()[2] . ' use localhost.',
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

    /** Labels of the recovery modes chosen in step 2. */
    public const MODES = [
        'fresh'  => 'New installation',
        'resume' => 'Resume installation (keep the existing tables and data)',
        'repair' => 'Repair the database (back up, then add what is missing)',
        'reset'  => 'Fresh installation (replace the Ridhu CMS tables)',
    ];

    /** A failed stage: [ok=false, message, category, fix, retry_safe, manual] (see InstallConfig::fail). */
    private static function fail(string $category, string $message, string $fix = '', bool $manual = false, bool $retrySafe = true): array
    {
        return InstallConfig::fail($category, $message, $fix, $manual, $retrySafe);
    }

    private function db(): InstallDb
    {
        return new InstallDb($this->root);
    }

    /** Take a database-wide lock so two requests (tabs, double clicks, retries) never run the same stage together. */
    private function dbLock(PDO $pdo, array $db): bool
    {
        $name = 'ridhu-install:' . substr(md5((string) $db['name']), 0, 16);
        try {
            // a short wait: the lock of the previous stage is released explicitly (runStage), but a server can take a
            // moment to free the lock of a connection that just closed
            $ok = (int) $pdo->query("SELECT GET_LOCK('" . $name . "', 3)")->fetchColumn() === 1;
        } catch (Throwable) {
            return true;                                          // a server without GET_LOCK: the file lock of install.php still applies
        }
        if ($ok) {
            $this->lock = [$pdo, $name];
        }
        return $ok;
    }

    /** @var array{0:PDO,1:string}|null the stage's database lock, released when the stage ends */
    private ?array $lock = null;

    private function dbUnlock(): void
    {
        if ($this->lock !== null) {
            try {
                $this->lock[0]->query("SELECT RELEASE_LOCK('" . $this->lock[1] . "')")->fetchColumn();
            } catch (Throwable) {
            }
            $this->lock = null;
        }
    }

    /**
     * Run one stage. $s = the wizard state: db, site, admin (user, email, hash), options (demo, create_db, mode,
     * kind, replace_confirmed), done (stage => message).
     *
     * @return array{ok:bool,message:string,category?:string,fix?:string,retry_safe?:bool,manual?:bool}
     */
    public function runStage(string $stage, array $s): array
    {
        if (!isset(self::STAGES[$stage])) {
            return self::fail('request', 'Unknown installation step.', '', true, false);
        }
        if (InstallConfig::can('set_time_limit')) {
            @set_time_limit(300);
        }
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
            return self::fail('database', self::dbError($e), 'Check the database details and the database user\'s privileges in ' . self::dbHelp()[0] . ', then retry this step.');
        } catch (Throwable $e) {
            // the full trace goes to the protected server log; the page only names the stage and the error class
            error_log('[install] ' . $stage . ': ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . basename($e->getFile()) . ':' . $e->getLine());
            return self::fail('unexpected', 'An unexpected error stopped the step “' . self::STAGES[$stage] . '” (' . (new \ReflectionClass($e))->getShortName() . '). The server error log has the details.',
                'Retrying this step is safe: finished steps are not repeated.', false, true);
        } finally {
            $this->dbUnlock();
        }
    }

    private function stageValidate(array $s): array
    {
        if (is_file($this->configFile()) || is_file($this->root . '/config/config.local.php')) {
            return self::fail('existing_config', 'A configuration file already exists. The installer never overwrites an existing configuration.', 'If this is a leftover of a failed attempt, rename config/config.php in ' . $this->where('files') . ' and retry.', true);
        }
        // a folder problem is found now, with its real cause, before anything is written to the database (the tables
        // must never be created by a run that is certain to fail at "Saving configuration")
        if (($d = InstallConfig::preflight($this->root, $this->where('files'))) !== null) {
            return $d;
        }
        $fails = [];
        foreach ($this->requirements() as $items) {
            foreach ($items as $i) {
                if ($i[1] === 'fail') { $fails[] = $i[0]; }
            }
        }
        if ($fails !== []) {
            return self::fail('requirements', 'Server requirements are not met: ' . implode(', ', $fails) . '. Go back to step 1.', 'Fix the failed items in step 1.', true);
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
            return self::fail('validation', 'Some details are missing or invalid. Go back and check the database, website and administrator steps.', 'Re-enter the details in steps 2 to 4 (the session may have expired).', true);
        }
        if (!empty($s['options']['demo']) && !is_file($this->demoFile())) {
            return self::fail('files', 'Demo content was chosen, but database/demo/demo.sql is missing.', 'Upload database/demo/ from the package or switch demo content off in step 5.', true);
        }
        if (!empty($s['options']['demo']) && !$this->demoAllowed($s)) {
            return self::fail('validation', 'Demo content replaces users, settings and pages, so it is only installed into a new database. Switch it off in step 5 to keep your existing data.', '', true);
        }
        return ['ok' => true, 'message' => 'All details, server requirements and write access to config/ checked.'];
    }

    /** Demo content (DELETE + INSERT of users, settings, pages …) only goes into a new database, a reset, or an installation that was never finished. */
    private function demoAllowed(array $s): bool
    {
        $mode = (string) ($s['options']['mode'] ?? '');
        $kind = (string) ($s['options']['kind'] ?? 'fresh');
        return $mode === 'reset' || $mode === 'fresh' || ($mode === 'resume' && $kind === 'interrupted') || $mode === '';
    }

    private function stageConnect(array $s): array
    {
        $r = $this->inspectDatabase($s['db'], !empty($s['options']['create_db']));
        if (!$r['ok']) {
            return self::fail('database_connection', $r['message'], 'Check the details in step 2 and test the connection again.', true);
        }
        $rep = $r['report'];
        $mode = (string) ($s['options']['mode'] ?? '');
        if ($mode === '' && $rep['kind'] === 'fresh') {
            $mode = 'fresh';
        }
        if (!in_array($mode, $rep['modes'], true)) {
            return self::fail('database_state', $rep['kind'] === 'fresh' || $mode === ''
                ? 'The database contains Ridhu CMS tables, and no way of continuing was chosen. Go back to step 2.'
                : 'The database has changed since step 2 (it is now: ' . $rep['kind'] . '), so the chosen option no longer applies. Go back to step 2 and choose again.',
                'Step 2 inspects the database again and offers Resume, Repair or Fresh installation. Nothing was changed.', true);
        }
        if ($mode === 'reset' && empty($s['options']['replace_confirmed'])) {
            return self::fail('confirmation', 'Replacing the ' . count($rep['ridhu']) . ' Ridhu CMS tables was not confirmed. Go back to step 2.', 'Choose Resume to keep the data, or confirm the replacement in step 2.', true);
        }
        return ['ok' => true, 'message' => $r['message'] . ' The user may create tables. Mode: ' . self::MODES[$mode] . '.'];
    }

    private function stageSchema(array $s): array
    {
        $pdo = $this->connect($s['db']);
        if (!$this->dbLock($pdo, $s['db'])) {
            return self::fail('concurrent', 'Another installation step is already working on this database (another tab or a double click).', 'Wait a minute, then retry. Nothing was repeated.');
        }
        $idb = $this->db();
        $rep = $idb->inspect($pdo);
        $mode = (string) ($s['options']['mode'] ?? ($rep['kind'] === 'fresh' ? 'fresh' : ''));
        if (!in_array($mode, ['fresh', 'resume', 'repair', 'reset'], true)) {
            return self::fail('database_state', 'No way of continuing was chosen for the existing tables. Go back to step 2.', '', true);
        }
        if ($mode === 'fresh' && $rep['kind'] !== 'fresh') {
            // an earlier run of this step (or another tab) already created tables: never import over them
            if ($rep['kind'] !== 'interrupted') {
                return self::fail('database_state', 'The database now holds Ridhu CMS data that was not there when you checked it. Go back to step 2.', 'Nothing was changed.', true, false);
            }
            $mode = 'resume';
        }
        $demo = !empty($s['options']['demo']);
        $files = ['database schema' => $this->schemaFile()] + ($demo ? ['demo content' => $this->demoFile()] : []);

        // ---- new installation
        if ($mode === 'fresh') {
            $r = $idb->import($pdo, array_values($files));
            if ($r['failed'] !== null) {
                $idb->mark($pdo, 'schema', false, 'import stopped at statement ' . $r['failed']['statement']);
                return self::fail('schema_import', 'Importing ' . $r['failed']['file'] . ' stopped at statement ' . $r['failed']['statement'] . ' (database error ' . $r['failed']['code'] . '). Nothing outside the Ridhu CMS tables was changed.',
                    'Fix the cause (see the server error log) and retry: the tables that were created are reused, not imported again.');
            }
            $tables = count(array_intersect($idb->schemaTables(), $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN)));
            $idb->mark($pdo, 'schema', true, $tables . ' tables, ' . $r['statements'] . ' statements', ['mode' => 'fresh', 'demo' => $demo]);
            return ['ok' => true, 'message' => $tables . ' tables created' . ($demo ? ', demo content imported' : '') . ' (' . $r['statements'] . ' statements).'];
        }

        // ---- fresh installation over existing Ridhu tables: explicit confirmation + verified backup + only Ridhu tables
        if ($mode === 'reset') {
            if (empty($s['options']['replace_confirmed'])) {
                return self::fail('confirmation', 'Replacing the existing Ridhu CMS tables was not confirmed. Go back to step 2.', '', true);
            }
            $bk = $idb->backup($pdo, $rep['ridhu'], $s['db']);
            if (!$bk['ok']) {
                return self::fail('backup', $bk['message'], 'No table was dropped. Fix the cause and retry.', true);
            }
            $dropped = $idb->reset($pdo, $rep['ridhu']);
            $r = $idb->import($pdo, array_values($files));
            if ($r['failed'] !== null) {
                $idb->mark($pdo, 'schema', false, 'import stopped at statement ' . $r['failed']['statement']);
                return self::fail('schema_import', 'The old tables were replaced (backup: ' . $bk['file'] . '), but importing ' . $r['failed']['file'] . ' stopped at statement ' . $r['failed']['statement'] . ' (database error ' . $r['failed']['code'] . ').',
                    'Retry: the installer resumes and creates what is missing.');
            }
            $idb->mark($pdo, 'schema', true, 'replaced ' . count($dropped) . ' tables', ['mode' => 'reset', 'backup' => $bk['file'], 'demo' => $demo]);
            return ['ok' => true, 'message' => count($dropped) . ' Ridhu CMS tables backed up (' . $bk['file'] . ') and replaced by ' . count($idb->schemaTables()) . ' new tables; other tables untouched.'];
        }

        // ---- resume / repair: nothing is dropped; existing tables and rows are kept
        $change = $rep['missing'] !== [] || $rep['missing_columns'] !== [] || $rep['missing_keys'] !== [];
        if ($mode === 'resume' && $rep['kind'] === 'incompatible') {
            return self::fail('database_state', 'This database needs repair (see step 2). Resume cannot continue with missing tables or columns.', 'Go back to step 2 and choose “Repair the database”.', true);
        }
        $bk = null;
        if (($mode === 'repair' || $change) && $rep['ridhu'] !== []) {
            $bk = $idb->backup($pdo, array_values(array_diff($rep['ridhu'], $rep['unreadable'])), $s['db']);
            if (!$bk['ok']) {
                return self::fail('backup', $bk['message'], 'No table was changed. Fix the cause and retry.', true);
            }
        }
        $done = $idb->complete($pdo, $rep, $rep['kind'] === 'interrupted');
        $note = [];
        if ($demo && $rep['kind'] === 'interrupted' && $this->demoAllowed($s) && empty($rep['state']['stages']['schema']['demo'])) {
            $r = $idb->import($pdo, [$this->demoFile()]);
            if ($r['failed'] !== null) {
                return self::fail('schema_import', 'Importing the demo content stopped at statement ' . $r['failed']['statement'] . ' (database error ' . $r['failed']['code'] . ').', 'Retry this step: the demo import starts again safely.');
            }
            $note[] = 'demo content imported';
        }
        $reused = $rep['present'];
        $idb->mark($pdo, 'schema', true, $reused . ' tables reused, ' . count($done['created']) . ' created', ['mode' => $mode, 'created' => $done['created'], 'columns_added' => $done['columns'], 'backup' => $bk['file'] ?? null]);
        $msg = $reused . ' of ' . $rep['expected'] . ' core tables already existed and were reused (no SQL repeated for them)';
        if ($done['created'] !== []) { $msg .= '; created ' . count($done['created']) . ' missing: ' . implode(', ', $done['created']); }
        if ($done['columns'] > 0) { $msg .= '; added ' . $done['columns'] . ' missing columns'; }
        if ($done['keys'] > 0) { $msg .= '; added ' . $done['keys'] . ' missing indexes'; }
        if ($done['seeded'] !== []) { $msg .= '; seeded ' . implode(', ', $done['seeded']); }
        if ($bk !== null) { $msg .= '. Backup: ' . $bk['file']; }
        return ['ok' => true, 'message' => $msg . ($note !== [] ? ', ' . implode(', ', $note) : '') . '.'];
    }

    private function stageAdmin(array $s): array
    {
        $pdo = $this->connect($s['db']);
        if (!$this->dbLock($pdo, $s['db'])) {
            return self::fail('concurrent', 'Another installation step is already working on this database (another tab or a double click).', 'Wait a minute, then retry. Nothing was repeated.');
        }
        $idb = $this->db();
        $a = $s['admin'];
        $mode = (string) ($s['options']['mode'] ?? '');
        $keep = in_array((string) ($s['options']['kind'] ?? 'fresh'), ['existing', 'incompatible'], true) && $mode !== 'reset';
        $rep = $idb->inspect($pdo);
        if ($keep && $rep['admin']['ready']) {
            // a live installation: its administrators, settings and content are not changed by the installer
            $idb->mark($pdo, 'admin', true, 'existing administrator kept');
            return ['ok' => true, 'message' => 'The existing administrator account (“' . $rep['admin']['username'] . '”) was kept. No account was created or changed; sign in with it, or use the password reset.'];
        }
        // the account to set up: the one that already has this username or e-mail, else the first administrator row
        $st = $pdo->prepare("SELECT id FROM users WHERE role = 'admin' AND (username = ? OR email = ?) ORDER BY id LIMIT 1");
        $st->execute([$a['user'], $a['email']]);
        $id = (int) $st->fetchColumn();
        if ($id === 0) {
            $id = (int) $pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn();
        }
        if ($id !== 0) {
            $st = $pdo->prepare('SELECT username, email FROM users WHERE (username = ? OR email = ?) AND id <> ? LIMIT 1');
            $st->execute([$a['user'], $a['email'], $id]);
            if ($clash = $st->fetch()) {
                $what = strcasecmp((string) $clash['username'], (string) $a['user']) === 0 ? 'username' : 'e-mail address';
                return self::fail('admin_conflict', 'The ' . $what . ' is already used by another account in this database. Go back to step 4 and choose another one.', '', true);
            }
            $pdo->prepare("UPDATE users SET username = ?, email = ?, password_hash = ?, status = 'active', role = 'admin' WHERE id = ?")
                ->execute([$a['user'], $a['email'], $a['hash'], $id]);
            $what = 'updated (no second account was created)';
        } else {
            $st = $pdo->prepare('SELECT COUNT(*) FROM users WHERE username = ? OR email = ?');
            $st->execute([$a['user'], $a['email']]);
            if ((int) $st->fetchColumn() > 0) {
                return self::fail('admin_conflict', 'The username or e-mail address is already used by a non-administrator account. Go back to step 4 and choose another one.', '', true);
            }
            $pdo->prepare("INSERT INTO users (name, email, username, password_hash, role, status) VALUES (?, ?, ?, ?, 'admin', 'active')")
                ->execute([$a['user'], $a['email'], $a['user'], $a['hash']]);
            $what = 'created';
        }
        if (!$keep) {
            $set = $pdo->prepare('INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
            $set->execute(['site_name', $s['site']['name']]);
            $set->execute(['site_lang', $s['site']['lang']]);
        }
        $idb->mark($pdo, 'admin', true, 'administrator ' . ($id !== 0 ? 'updated' : 'created'));
        return ['ok' => true, 'message' => 'Administrator “' . $a['user'] . '” ' . $what . (!$keep ? '; website name and language saved.' : '.')];
    }

    private function stageConfig(array $s): array
    {
        $r = InstallConfig::save($this->root, $s['db'], $s['site'], $this->where('files'));
        if ($r['ok'] ?? false) {
            try {
                $this->db()->mark($this->connect($s['db']), 'config', true, 'config/config.php saved');
            } catch (Throwable $e) {
                error_log('[install] state: ' . $e->getMessage());       // the progress note is secondary; the file is what matters
            }
        } else {
            error_log('[install] config stage failed: ' . ($r['category'] ?? '?') . ' - ' . ($r['message'] ?? ''));
        }
        return $r;
    }

    private function stageFinalize(array $s): array
    {
        $cfg = InstallConfig::load($this->configFile());
        if ($cfg === null) {
            return self::fail('config_missing', 'config/config.php is missing or unreadable, so the installation cannot be finished.', 'Retry “Saving configuration”: it is created again from the details of this session.', false, true);
        }
        try {
            $pdo = InstallConfig::connect($cfg);
        } catch (Throwable $e) {
            return self::fail('database_connection', 'The saved configuration cannot connect to the database (' . (self::dbCode($e) ?: 'connection error') . ').', 'Check the database user and password in ' . self::dbHelp()[0] . '.', true);
        }
        $idb = $this->db();
        $q = $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND status = 'active' AND password_hash LIKE '$%'");
        if ((int) $q->fetchColumn() < 1) {
            return self::fail('admin_missing', 'There is no active administrator account with a password in the database.', 'Retry the step “Creating administrator account”.');
        }
        if (isset($s['admin']['user'], $s['admin']['hash']) && in_array((string) ($s['options']['kind'] ?? 'fresh'), ['fresh', 'interrupted'], true)) {
            $st = $pdo->prepare("SELECT COUNT(*) FROM users WHERE username = ? AND password_hash = ? AND role = 'admin' AND status = 'active'");
            $st->execute([$s['admin']['user'], $s['admin']['hash']]);
            if ((int) $st->fetchColumn() !== 1) {
                return self::fail('admin_missing', 'The administrator account could not be verified.', 'Retry the step “Creating administrator account”.');
            }
        }
        $lockNote = '';
        if (!is_file($this->lockFile())) {
            if (@file_put_contents($this->lockFile(), 'installed ' . gmdate('c') . "\n", LOCK_EX) === false) {
                $lockNote = ' config/install.lock could not be written; the installer stays closed because config/config.php exists, but make config/ writable and keep an eye on it.';
            } elseif (InstallConfig::can('chmod')) {
                @chmod($this->lockFile(), 0640);
            }
        }
        $idb->mark($pdo, 'finalize', true, 'installation finished', ['completed_at' => gmdate('c')]);
        return ['ok' => true, 'message' => 'Installation locked (config/install.lock), configuration verified and the administrator account verified.' . $lockNote];
    }

    // ------------------------------------------------------------------ recovery after the configuration was saved

    /**
     * config/config.php exists but config/install.lock does not, and the database says the installation was never
     * finished: the last stage (or the page after it) was interrupted. Returns what is left to do, or null.
     *
     * @return array{stages:list<string>}|null
     */
    public function unfinished(): ?array
    {
        if (!is_file($this->configFile()) || is_file($this->lockFile()) || is_file($this->root . '/config/config.local.php')) {
            return null;
        }
        $cfg = InstallConfig::load($this->configFile());
        if ($cfg === null) {
            return null;
        }
        try {
            $r = $this->db()->inspect(InstallConfig::connect($cfg));
        } catch (Throwable) {
            return null;
        }
        // only an installation that this installer started and did not finish (a state record without completion)
        return $r['stages'] !== [] && !$r['completed'] ? ['stages' => $r['stages']] : null;
    }

    /** Finish an installation whose configuration is already saved (the database settings come from config/config.php, never from the request). */
    public function finishUnfinished(): array
    {
        if ($this->unfinished() === null) {
            return self::fail('request', 'There is no unfinished installation to complete.', '', true, false);
        }
        $cfg = InstallConfig::load($this->configFile());
        return $this->runStage('finalize', ['db' => $cfg['db'] ?? [], 'options' => ['kind' => 'existing']]);
    }

    /**
     * A simple request limit that works without a database (a small file, shared by all visitors of the same address).
     * Fails open: when nothing can be written, the limit is skipped rather than blocking the installation.
     */
    public function throttle(string $bucket, int $max, int $windowSeconds): bool
    {
        $dirs = [$this->root . '/storage/cache', $this->root . '/storage', sys_get_temp_dir()];
        $key = hash('sha256', $bucket . '|' . (string) ($_SERVER['REMOTE_ADDR'] ?? '') . '|' . $this->root);
        foreach ($dirs as $d) {
            if (!is_dir($d) || !is_writable($d)) {
                continue;
            }
            $f = $d . '/.install-rl-' . substr($key, 0, 24);
            $now = time();
            $hits = is_file($f) ? array_filter(array_map('intval', explode(',', (string) @file_get_contents($f))), static fn (int $t): bool => $t > $now - $windowSeconds) : [];
            if (count($hits) >= $max) {
                return false;
            }
            $hits[] = $now;
            @file_put_contents($f, implode(',', $hits), LOCK_EX);
            return true;
        }
        return true;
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

    /** cPanel prefixes database and user names with the account name, Hostinger with uNNNNNNNNN_: guessed from the path or the owner of this file. */
    public function accountPrefix(): string
    {
        if (preg_match('#^/home/(u\d+)/#', str_replace('\\', '/', (string) (realpath($this->root) ?: $this->root)), $m)) {
            return $m[1];
        }
        $owner = function_exists('posix_getpwuid') && ($pw = @posix_getpwuid((int) @fileowner($this->root . '/install.php'))) ? (string) $pw['name'] : (string) @get_current_user();
        return preg_match('/^[a-z][a-z0-9]{1,15}$/', $owner) && !in_array($owner, ['root', 'www', 'nobody', 'apache', 'nginx', 'daemon'], true) && !str_starts_with($owner, 'www') ? $owner : '';
    }
}
