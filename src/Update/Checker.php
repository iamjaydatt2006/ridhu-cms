<?php

declare(strict_types=1);

namespace App\Update;

use App\Cms;
use App\Settings;

/**
 * Update checks: in the background from tools/cron.php (every Config::hours(), when automatic checks are on) and by
 * the "Check again" button (at most one manual check every 30 s). One check at a time (file lock). The result is kept
 * in the setting update_status, so pages never wait for GitHub.
 */
final class Checker
{
    public const STATUS_KEY = 'update_status';
    private const MANUAL_GAP = 30;

    /** @return array<string,mixed> the last check (empty array before the first one) */
    public static function status(): array
    {
        $s = json_decode((string) (Settings::raw(self::STATUS_KEY) ?? ''), true);
        return is_array($s) ? $s : [];
    }

    /** A newer version is known and notifications are on (dashboard notice, sidebar badge). */
    public static function available(): ?array
    {
        $s = self::status();
        $l = $s['latest'] ?? null;
        return is_array($l) && Version::compare((string) $l['version'], Cms::VERSION) > 0 ? $l : null;
    }

    /**
     * Ask GitHub now.
     * @return array{ok:bool,error:string,status:array<string,mixed>}
     */
    public static function check(bool $manual = false): array
    {
        $s = self::status();
        if ($manual && time() - (int) ($s['attempt_at'] ?? 0) < self::MANUAL_GAP) {
            return ['ok' => false, 'error' => 'Checked a moment ago; wait ' . (self::MANUAL_GAP - (time() - (int) $s['attempt_at'])) . ' s before checking again.', 'status' => $s];
        }
        if ((int) ($s['rate_reset'] ?? 0) > time()) {
            return ['ok' => false, 'error' => 'GitHub\'s rate limit is reached until ' . date('H:i', (int) $s['rate_reset']) . '.', 'status' => $s];
        }
        $dir = APP_ROOT . '/storage/updates';
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return ['ok' => false, 'error' => 'storage/updates is not writable.', 'status' => $s];
        }
        self::protect($dir);
        $h = @fopen($dir . '/check.lock', 'c');
        if ($h === false || !flock($h, LOCK_EX | LOCK_NB)) {
            return ['ok' => false, 'error' => 'A check is running already.', 'status' => $s];
        }
        try {
            $s['attempt_at'] = time();
            Settings::set(self::STATUS_KEY, (string) json_encode($s, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            $f = Releases::fetch();
            $s['installed'] = Cms::VERSION;
            $s['next_at'] = time() + Config::hours() * 3600;
            $s['rate_reset'] = $f['rate_reset'];
            if (!$f['ok']) {
                $s['ok'] = false;
                $s['error'] = $f['error'];
                $s['error_at'] = time();
                $s['next_at'] = $f['rate_reset'] > 0 ? $f['rate_reset'] + 60 : time() + 1800;   // rate limit: after its reset; GitHub down: in 30 minutes
            } else {
                $latest = Releases::latestEligible($f['releases'], Config::beta());
                if ($latest !== null && Version::compare($latest['version'], Cms::VERSION) > 0) {
                    // The manifest of a release never changes once published. When the previous check already read it for
                    // this same release, on this same PHP and CMS version, it is reused: a repeated "Check now" is then one
                    // conditional request to GitHub (usually 304) instead of a second download through GitHub's redirect.
                    $prev = is_array($s['latest'] ?? null) ? $s['latest'] : [];
                    $env = PHP_VERSION . '|' . Cms::VERSION;
                    if (($prev['version'] ?? '') === $latest['version'] && ($prev['tag'] ?? '') === $latest['tag'] && is_array($prev['manifest'] ?? null) && ($prev['compat_env'] ?? '') === $env) {
                        $latest['manifest'] = $prev['manifest'];
                        $latest['compat'] = $prev['compat'];
                    } else {
                        $m = $latest['assets']['manifest'] !== null ? Releases::smallAsset($latest['assets']['manifest'], 5_000_000) : null;
                        $man = $m !== null ? json_decode($m, true) : null;
                        $latest['manifest'] = is_array($man) ? Package::summary($man) : null;
                        $latest['compat'] = is_array($man) ? Package::compatibility($man) : ['ok' => false, 'problems' => ['The release has no release.json manifest.']];
                    }
                    $latest['compat_env'] = $env;
                }
                $s['ok'] = true;
                $s['error'] = '';
                $s['checked_at'] = time();
                $s['latest'] = $latest;
                $s['kind'] = $latest !== null ? Version::kind(Cms::VERSION, $latest['version']) : 'none';
                $s['releases'] = array_map(static fn (array $r): array => ['version' => $r['version'], 'tag' => $r['tag'], 'name' => $r['name'], 'published_at' => $r['published_at'],
                    'prerelease' => $r['prerelease'], 'problems' => $r['problems'], 'url' => $r['url']], array_slice($f['releases'], 0, 10));
                $s['cached'] = $f['cached'];
            }
            Settings::set(self::STATUS_KEY, (string) json_encode($s, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            return ['ok' => (bool) $s['ok'], 'error' => (string) $s['error'], 'status' => $s];
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
    }

    /**
     * Cron: check when due, and install automatically when the administrator allowed this kind of release
     * (Config::autoInstall; never a major version, never without its checks and backup).
     * @return array{checked:bool,installed:?string,error:string}
     */
    /**
     * Cron entry: check GitHub when due; install automatically when allowed. $allowInstall = false (a web-triggered
     * cron run with a short PHP time limit) only checks: an update then waits for a run that has the time.
     */
    public static function tick(bool $allowInstall = true): array
    {
        $out = ['checked' => false, 'installed' => null, 'error' => ''];
        $s = self::status();
        if (Config::autoCheck() && time() >= (int) ($s['next_at'] ?? 0)) {
            $r = self::check(false);
            $out['checked'] = true;
            $out['error'] = $r['error'];
            $s = $r['status'];
        }
        $l = $s['latest'] ?? null;
        $auto = Config::autoInstall();
        if ($allowInstall && $auto !== 'off' && is_array($l) && Version::compare((string) $l['version'], Cms::VERSION) > 0 && !empty($l['compat']['ok'])) {
            $kind = Version::kind(Cms::VERSION, (string) $l['version']);
            $security = !empty($l['manifest']['security']);
            $allowed = $kind !== 'major' && !Version::isPrerelease((string) $l['version'])
                && ($security || ($auto === 'patch' && $kind === 'patch') || ($auto === 'minor' && in_array($kind, ['patch', 'minor'], true)));
            $failedBefore = Updater::lastFailedFor((string) $l['version']);
            if ($allowed && !$failedBefore && Updater::running() === null) {
                $id = Updater::create(null, (string) $l['version'], 'auto');
                $res = Updater::run($id);
                $out['installed'] = $res['ok'] ? (string) $l['version'] : null;
                $out['error'] = $res['ok'] ? '' : $res['error'];
            }
        }
        return $out;
    }

    public static function protect(string $dir): void
    {
        \App\Hosting::protectDir($dir);
    }
}
