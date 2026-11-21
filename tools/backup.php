<?php

declare(strict_types=1);

/**
 * Backup & Restore from the command line (the same services as Admin → System → Backup & Restore).
 *
 *   php tools/backup.php list
 *   php tools/backup.php status
 *   php tools/backup.php create [--name="Before the redesign"] [--encrypt] [--scope=full|database|files] [--parts=database,uploads,media-trash,configuration,application]
 *   php tools/backup.php verify ID [--quick]      every check; --quick skips the test restore into isolated tables
 *   php tools/backup.php verify ID
 *   php tools/backup.php details ID
 *   php tools/backup.php import FILE.zip [--name=...]
 *   php tools/backup.php restore ID --yes [--parts=database|uploads,media-trash|application] [--keep-env|--take-env] [--trust-application]
 *                                           --trust-application: also install the application files of a backup that was
 *                                           not made by this installation (only on the command line, e.g. a new server)
 *   php tools/backup.php delete ID
 *   php tools/backup.php recover            roll back an interrupted restore, discard interrupted backups
 *   php tools/backup.php tick               what cron runs: recovery, cleanup, due scheduled backup, retention
 *
 * Passwords (encrypted backups) are read from the environment variable RIDHU_BACKUP_PASSWORD, or asked for on the
 * terminal without echo. They are never accepted as an argument (arguments are visible in the process list).
 * Exit code 0 = success, 1 = the operation failed, 2 = wrong usage.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/includes/bootstrap.php';

use App\Backup\Lock;
use App\Backup\Manager;
use App\Backup\Paths;
use App\Backup\Restore;
use App\Backup\Scheduler;
use App\Backup\Validator;
use App\Database;

$args = array_slice($argv, 1);
$cmd = (string) array_shift($args);
$opt = [];
$pos = [];
foreach ($args as $a) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $a, $m)) { $opt[$m[1]] = $m[2] ?? true; } else { $pos[] = $a; }
}
$say = static function (string $m): void { fwrite(STDOUT, $m . PHP_EOL); };
$fail = static function (string $m, int $code = 1): never { fwrite(STDERR, 'Error: ' . $m . PHP_EOL); exit($code); };
$h = static fn (int $b): string => Validator::human($b);
$password = static function (bool $confirm = false): ?string {
    $env = getenv('RIDHU_BACKUP_PASSWORD');
    if (is_string($env) && $env !== '') { return $env; }
    if (!stream_isatty(STDIN)) { return null; }
    $ask = static function (string $prompt): string {
        fwrite(STDOUT, $prompt);
        @shell_exec('stty -echo 2>/dev/null');
        $v = rtrim((string) fgets(STDIN), "\r\n");
        @shell_exec('stty echo 2>/dev/null');
        fwrite(STDOUT, PHP_EOL);
        return $v;
    };
    $p = $ask('Backup password: ');
    if ($confirm && $p !== $ask('Repeat the password: ')) { fwrite(STDERR, "The passwords are different.\n"); exit(1); }
    return $p === '' ? null : $p;
};
$needId = static function () use ($pos, $fail): array {
    $b = Manager::find((int) ($pos[0] ?? 0));
    if ($b === null) { $fail('Backup not found. Use: php tools/backup.php list', 2); }
    return $b;
};

switch ($cmd) {
    case 'list':
        $rows = Database::select('SELECT * FROM backups ORDER BY created_at DESC, id DESC LIMIT 200');
        if ($rows === []) { $say('No backups.'); break; }
        $say(sprintf('%-5s %-19s %-12s %-10s %-10s %9s  %s', 'ID', 'Created', 'Type', 'Status', 'Verified', 'Size', 'Name'));
        foreach ($rows as $b) {
            $say(sprintf('%-5d %-19s %-12s %-10s %-10s %9s  %s%s', $b['id'], $b['created_at'], $b['type'], $b['status'], $b['verify_status'],
                $b['status'] === 'completed' ? $h((int) $b['bytes']) : '-', $b['name'], (int) $b['encrypted'] === 1 ? ' [encrypted]' : ''));
        }
        break;

    case 'status':
        $s = Lock::state();
        $st = Manager::stats();
        $say('Lock: ' . ($s === null ? 'none' : $s['kind'] . ' #' . $s['id'] . (Lock::active() ? ' (running)' : ' (STALE: the process is gone)') . (!empty($s['maintenance']) ? ', maintenance mode on' : '')));
        $say('Backups: ' . $st['count'] . ' completed, ' . $h($st['archive_bytes']) . ' stored');
        $say('Last: ' . ($st['last'] ? '#' . $st['last']['id'] . ' ' . $st['last']['created_at'] : 'none'));
        $say('Database: ' . $h($st['db_bytes']) . ', media: ' . $h($st['files_bytes']) . ', free: ' . ($st['free'] !== null ? $h($st['free']) : 'unknown'));
        break;

    case 'create':
        $pw = isset($opt['encrypt']) ? $password(true) : null;
        if (isset($opt['encrypt']) && $pw === null) { $fail('--encrypt needs a password (RIDHU_BACKUP_PASSWORD or the terminal).', 2); }
        $parts = isset($opt['parts']) ? App\Backup\Catalog::normaliseParts((string) $opt['parts'])
            : (App\Backup\Catalog::PRESETS[(string) ($opt['scope'] ?? 'full')][1] ?? null);
        if ($parts === null || $parts === []) { $fail('Unknown --scope or --parts.', 2); }
        $id = Manager::create('manual', (string) ($opt['name'] ?? ''), null, $pw !== null, $parts);
        $say('Creating backup #' . $id . '…');
        $r = Manager::run($id, $pw);
        if (!$r['ok']) { $fail($r['error']); }
        $b = Manager::find($id);
        $say('Backup #' . $id . ' completed and verified: ' . $h((int) $b['bytes']) . ', ' . $b['files_count'] . ' files, ' . $b['tables_count'] . ' tables, ' . $b['rows_count'] . ' rows.');
        break;

    case 'verify':
        $b = $needId();
        $pw = (int) $b['encrypted'] === 1 ? $password() : null;
        $r = Manager::verify((int) $b['id'], $pw, !isset($opt['quick']));
        foreach ((array) ($r['report']['checks'] ?? []) as $k => $c) {
            $say(sprintf('  %-22s %-14s %s', Manager::CHECKS[$k] ?? $k, strtoupper(str_replace('_', ' ', (string) $c['status'])), (string) $c['detail']));
        }
        if (!$r['ok']) { $fail("Backup #{$b['id']} failed verification:\n  " . implode("\n  ", $r['errors'])); }
        $say("Backup #{$b['id']} passed every check ({$r['entries']} entries).");
        break;

    case 'details':
        $b = $needId();
        $say(json_encode(json_decode((string) $b['manifest'], true), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        break;

    case 'import':
        $src = (string) ($pos[0] ?? '');
        if (!is_file($src)) { $fail('Give the path of a backup ZIP file.', 2); }
        $tmp = Paths::dir('incoming') . '/' . bin2hex(random_bytes(16)) . '.part';
        if (!@copy($src, $tmp)) { $fail('The file could not be copied into storage/backups/incoming.'); }
        $r = Validator::inspect($tmp, $password(), true);
        if (!$r['ok']) { @unlink($tmp); $fail("The archive was rejected; nothing was imported:\n  " . implode("\n  ", $r['errors'])); }
        foreach ($r['warnings'] as $w) { $say('Note: ' . $w); }
        try {
            $id = Manager::import($tmp, $r, (string) ($opt['name'] ?? ''), null);
        } catch (App\Backup\BackupException $e) {
            @unlink($tmp);
            $fail($e->getMessage());
        }
        $say('Imported as backup #' . $id . '. Restore it with: php tools/backup.php restore ' . $id . ' --yes');
        break;

    case 'restore':
        $b = $needId();
        if (!isset($opt['yes'])) { $fail('Restoring replaces the whole site. Add --yes to confirm.', 2); }
        $pw = (int) $b['encrypted'] === 1 ? $password() : null;
        Restore::$trustApplication = isset($opt['trust-application']);   // e.g. a new server: install the backup's code although another installation signed it
        $rid = Restore::start((int) $b['id'], null, isset($opt['parts']) ? App\Backup\Catalog::normaliseParts((string) $opt['parts']) : null,
            isset($opt['keep-env']) ? true : (isset($opt['take-env']) ? false : null));
        $say('Restore #' . $rid . ' of backup #' . $b['id'] . ' (' . $b['name'] . ')…');
        $r = Restore::run($rid, $pw);
        foreach ($r['warnings'] as $w) { $say('Note: ' . $w); }
        if (!$r['ok']) { $fail($r['error'] . ($r['rolled_back'] ? ' The site was rolled back to its state before the restore.' : ' ROLLBACK INCOMPLETE: see Admin → Backup & Restore.')); }
        $rr = Restore::find($rid);
        $say('');
        $say(Restore::reportText((array) json_decode((string) $rr['report'], true)));
        $say('Recovery snapshot of the previous site: backup #' . $rr['snapshot_id'] . '.');
        break;

    case 'delete':
        $b = $needId();
        $r = Manager::delete((int) $b['id'], null);
        if (!$r['ok']) { $fail($r['error']); }
        $say('Backup #' . $b['id'] . ' deleted.');
        break;

    case 'recover':
        $r = Restore::recover();
        $n = Manager::recoverStale();
        $say($r['message'] . ($n > 0 ? " $n interrupted backup(s) discarded." : ''));
        exit($r['ok'] ? 0 : 1);

    case 'tick':
        $r = Scheduler::tick();
        $say(json_encode($r, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        break;

    default:
        fwrite(STDERR, "Usage: php tools/backup.php list|status|create|verify ID|details ID|import FILE|restore ID --yes|delete ID|recover|tick\n");
        exit(2);
}
exit(0);
