<?php

declare(strict_types=1);

namespace App\Update;

use App\Backup\Archive;
use App\Cms;
use App\Database;
use App\Infrastructure\Fs;
use ZipArchive;

/**
 * Release packages (ridhu-cms-vX.Y.Z.zip, built by tools/package.sh): verification and safe extraction.
 *
 * The package holds the site files at its root and release.json: name, version, tag, channel, requirements (PHP,
 * extensions, MySQL / MariaDB), the versions it upgrades from, the newest migration, a security flag and the SHA-256
 * of every file. A package is refused when it is corrupt, not the expected version, a downgrade, incompatible with
 * this server, has an entry outside the site (absolute path, "..", backslash, control characters, symlink, device),
 * holds a file the manifest does not list (or misses one it lists), or ships configuration, secrets, dumps or user data.
 */
final class Package
{
    public const MAX_ZIP = 300 * 1024 * 1024;      // download size cap
    public const MAX_UNPACKED = 800 * 1024 * 1024;
    public const MAX_ENTRIES = 20000;

    /** Files that must be in every package. */
    public const REQUIRED = ['index.php', 'includes/bootstrap.php', 'includes/helpers.php', 'src/Cms.php', 'src/Upgrade.php', 'src/Update/Updater.php',
        'admin/login.php', 'admin/updates.php', '.htaccess', 'release.json'];

    /** Never in a package (configuration, secrets, dumps, user data, development files). */
    public static function forbidden(string $p): bool
    {
        if (preg_match('#^storage/(?:[a-z-]+/)?(\.gitkeep|\.htaccess|index\.html)$#', $p)) {
            return false;                              // the empty runtime folders and their protection files
        }
        return (bool) preg_match('#^(config/(config|config\.local|mail)\.php|config/install\.lock|\.git/|\.github/|\.env|node_modules/|storage/(backups|cache|logs|sessions|updates|media-trash)/|reference/|dist/)#', $p)
            || (bool) preg_match('#(^|/)\.env(\.|$)|\.(pem|key|log|bak|swp)$#i', $p)
            || (preg_match('#\.sql(\.gz)?$#i', $p) === 1 && !in_array($p, ['database/install.sql', 'database/demo/demo.sql'], true));
    }

    /** An entry name is safe (relative, normalised, printable UTF-8, no traversal). */
    public static function badName(string $n): ?string
    {
        if ($n === '' || strlen($n) > 512) { return 'empty or too long name'; }
        if (!mb_check_encoding($n, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/', $n)) { return 'control or invalid characters'; }
        if (str_contains($n, '\\') || str_starts_with($n, '/') || preg_match('#^[A-Za-z]:#', $n)) { return 'absolute or Windows path'; }
        foreach (explode('/', rtrim($n, '/')) as $seg) {
            if ($seg === '' || $seg === '.' || $seg === '..') { return 'path traversal'; }
        }
        return null;
    }

    /** SHA-256 from the release's .sha256 asset ("<64 hex>  <file name>"); the file name must be the package's. */
    public static function checksumFrom(string $text, string $zipName): ?string
    {
        foreach (preg_split('/\R/', trim($text)) ?: [] as $line) {
            if (preg_match('/^([a-f0-9]{64})\s+\*?(\S+)$/i', trim($line), $m) && $m[2] === $zipName) {
                return strtolower($m[1]);
            }
        }
        return null;
    }

    /**
     * Signature check: Ed25519 over "ridhu-cms-release:<sha256>:<zip name>" with Cms::RELEASE_PUBLIC_KEY.
     * @return array{ok:bool,state:string,error:string} state: verified | not-configured | failed
     */
    public static function verifySignature(string $sha, string $zipName, ?string $sigText): array
    {
        $pk = Cms::RELEASE_PUBLIC_KEY;
        if ($pk === '') {
            return ['ok' => true, 'state' => 'not-configured', 'error' => ''];
        }
        if (!function_exists('sodium_crypto_sign_verify_detached')) {
            return ['ok' => false, 'state' => 'failed', 'error' => 'This server\'s PHP has no sodium extension, so the release signature cannot be checked.'];
        }
        $sig = $sigText !== null ? base64_decode(trim($sigText), true) : false;
        if ($sig === false || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return ['ok' => false, 'state' => 'failed', 'error' => 'The release has no valid signature (.sig asset).'];
        }
        $ok = sodium_crypto_sign_verify_detached($sig, 'ridhu-cms-release:' . $sha . ':' . $zipName, (string) hex2bin($pk));
        return $ok ? ['ok' => true, 'state' => 'verified', 'error' => ''] : ['ok' => false, 'state' => 'failed', 'error' => 'The release signature does not match: the package was not signed by the publisher.'];
    }

    /**
     * Open and check a downloaded package against what this update expects.
     * @return array{ok:bool,error:string,manifest:array<string,mixed>,files:array<string,string>,bytes:int}
     */
    public static function inspect(string $zipFile, string $expectVersion): array
    {
        $fail = static fn (string $e): array => ['ok' => false, 'error' => $e, 'manifest' => [], 'files' => [], 'bytes' => 0];
        if (!class_exists(ZipArchive::class)) {
            return $fail('The PHP zip extension is missing.');
        }
        $z = new ZipArchive();
        if ($z->open($zipFile, ZipArchive::CHECKCONS) !== true) {
            return $fail('The package is not a valid ZIP archive (corrupt or incomplete download).');
        }
        try {
            if ($z->numFiles < 1 || $z->numFiles > self::MAX_ENTRIES) {
                return $fail('The package has an unexpected number of entries (' . $z->numFiles . ').');
            }
            $entries = [];
            $total = 0;
            for ($i = 0; $i < $z->numFiles; $i++) {
                $st = $z->statIndex($i);
                if ($st === false) {
                    return $fail('Entry ' . $i . ' cannot be read.');
                }
                $n = (string) $st['name'];
                if (($why = self::badName($n)) !== null) {
                    return $fail('Unsafe entry in the package (' . $why . ').');
                }
                if (isset($entries[$n])) {
                    return $fail('The package lists an entry twice.');
                }
                if ($z->getExternalAttributesIndex($i, $os, $attr) && $os === ZipArchive::OPSYS_UNIX) {
                    $type = ($attr >> 16) & 0170000;
                    if ($type !== 0 && $type !== 0100000 && $type !== 0040000) {
                        return $fail('The package contains a link or special file, which is never accepted.');
                    }
                }
                $isDir = str_ends_with($n, '/');
                if (!$isDir) {
                    if (self::forbidden($n)) {
                        return $fail('The package contains a file that must never be shipped (configuration, secrets, dumps or site data).');
                    }
                    $size = (int) $st['size'];
                    if ($size > 50 * 1024 * 1024 || ((int) $st['comp_size'] > 0 && $size / max(1, (int) $st['comp_size']) > 200 && $size > 1024 * 1024)) {
                        return $fail('The package contains an oversized or suspiciously compressed file.');
                    }
                    $total += $size;
                }
                $entries[$n] = $isDir;
            }
            if ($total > self::MAX_UNPACKED) {
                return $fail('The package is too large when unpacked.');
            }
            foreach (self::REQUIRED as $req) {
                if (!isset($entries[$req]) || $entries[$req]) {
                    return $fail('The package is incomplete (' . $req . ' is missing).');
                }
            }
            $man = json_decode((string) $z->getFromName('release.json'), true);
            if (!is_array($man)) {
                return $fail('The release manifest (release.json) is not readable.');
            }
            $mv = self::manifestErrors($man, $expectVersion);
            if ($mv !== '') {
                return $fail($mv);
            }
            // every file listed with its hash, and nothing else
            $files = array_filter(array_keys($entries), static fn (string $n): bool => !$entries[$n] && $n !== 'release.json');
            $listed = (array) $man['files'];
            if (count($files) !== count($listed) || array_diff($files, array_keys($listed)) !== []) {
                return $fail('The package does not match its manifest (unlisted or missing files).');
            }
            foreach ($listed as $p => $h) {
                if (!is_string($h) || !preg_match('/^[a-f0-9]{64}$/', $h) || self::badName((string) $p) !== null) {
                    return $fail('The manifest lists an invalid file or hash.');
                }
            }
            // the code inside must be the version the manifest names
            if (!preg_match("/const VERSION = '([^']+)'/", (string) $z->getFromName('src/Cms.php'), $cm) || Version::compare($cm[1], (string) $man['version']) !== 0) {
                return $fail('The package\'s code version does not match its manifest.');
            }
            return ['ok' => true, 'error' => '', 'manifest' => $man, 'files' => $listed, 'bytes' => $total];
        } finally {
            $z->close();
        }
    }

    /** '' when the manifest is complete and names the expected version. */
    public static function manifestErrors(array $m, string $expectVersion): string
    {
        if (($m['name'] ?? '') !== Cms::PRODUCT) {
            return 'The package is not a Ridhu CMS release.';
        }
        $v = Version::normalise((string) ($m['version'] ?? ''));
        if ($v === null || Version::compare($v, $expectVersion) !== 0 || ($m['tag'] ?? '') !== 'v' . $v) {
            return 'The package is not the expected version ' . $expectVersion . '.';
        }
        if (!is_array($m['requires'] ?? null) || !isset($m['requires']['php']) || !is_array($m['files'] ?? null) || $m['files'] === []) {
            return 'The release manifest is incomplete.';
        }
        return '';
    }

    /** Short form for the status page and the update record. */
    public static function summary(array $m): array
    {
        return [
            'version' => (string) ($m['version'] ?? ''), 'channel' => (string) ($m['channel'] ?? ''), 'security' => !empty($m['security']),
            'requires' => (array) ($m['requires'] ?? []), 'upgrade_from' => (string) ($m['upgrade_from'] ?? ''), 'migration' => (string) ($m['migration'] ?? ''),
            'files' => is_array($m['files'] ?? null) ? count($m['files']) : 0, 'built_at' => (string) ($m['built_at'] ?? ''), 'commit' => (string) ($m['commit'] ?? ''),
        ];
    }

    /**
     * Can this server run that release, and may this installation upgrade to it?
     * @return array{ok:bool,problems:list<string>}
     */
    public static function compatibility(array $m, ?string $installed = null): array
    {
        $installed ??= Cms::VERSION;
        $p = [];
        $req = (array) ($m['requires'] ?? []);
        $v = (string) ($m['version'] ?? '');
        if (!Version::valid($v)) {
            $p[] = 'The release has no valid version.';
        } elseif (Version::compare($v, $installed) <= 0) {
            $p[] = 'Version ' . $v . ' is not newer than the installed ' . $installed . ' (downgrades are not offered).';
        }
        if (!empty($req['php']) && version_compare(PHP_VERSION, (string) $req['php'], '<')) {
            $p[] = 'Needs PHP ' . $req['php'] . ' or newer; this server runs ' . PHP_VERSION . '.';
        }
        foreach ((array) ($req['extensions'] ?? []) as $ext) {
            if (!extension_loaded((string) $ext) || Config::fault('missing_extension') === $ext) {
                $p[] = 'Needs the PHP extension "' . $ext . '", which is not enabled.';
            }
        }
        try {
            $db = (string) Database::scalar('SELECT VERSION()');
            $maria = stripos($db, 'mariadb') !== false;
            $need = (string) ($req[$maria ? 'mariadb' : 'mysql'] ?? '');
            if ($need !== '' && version_compare((string) preg_replace('/[^0-9.].*$/', '', $db), $need, '<')) {
                $p[] = 'Needs ' . ($maria ? 'MariaDB' : 'MySQL') . ' ' . $need . ' or newer; this server has ' . preg_replace('/-.*$/', '', $db) . '.';
            }
        } catch (\Throwable) {
            $p[] = 'The database version could not be read.';
        }
        if (!empty($m['upgrade_from']) && !Version::satisfies($installed, (string) $m['upgrade_from'])) {
            $p[] = 'Version ' . $installed . ' cannot be updated to ' . $v . ' directly (supported: ' . $m['upgrade_from'] . '); install the versions in between first.';
        }
        return ['ok' => $p === [], 'problems' => $p];
    }

    /** Unpack every listed file into $dir (empty), checking each file's SHA-256 against the manifest. */
    public static function extract(string $zipFile, string $dir, array $files): void
    {
        if (Config::fault('extract')) {
            throw new UpdateException('Extraction failed (simulated).');
        }
        $z = new ZipArchive();
        if ($z->open($zipFile) !== true) {
            throw new UpdateException('The package could not be opened for extraction.');
        }
        try {
            foreach ($files as $p => $sha) {
                $dest = $dir . '/' . $p;
                $d = dirname($dest);
                if (!Fs::ensureDir($d, 0775)) {
                    $cause = Fs::lastError()['message'] ?? '';
                    throw new UpdateException('A temporary folder could not be created (disk full or no permission' . ($cause !== '' ? ': ' . $cause : '') . ').');
                }
                try {
                    Archive::extract($z, (string) $p, $dest, (string) $sha, 50 * 1024 * 1024);
                } catch (\Throwable $e) {
                    // One retry on a fresh destination: a transient filesystem stall mid-extract
                    // (the failure that aborted 1.9.0/1.9.1 updates with a misleading "disk full")
                    // must not kill the whole update if a second attempt lands cleanly. Only a
                    // write-side failure is retried — a checksum mismatch means corrupt data.
                    $isWrite = preg_match('/Could not write|disk is full|while unpacking/', $e->getMessage()) === 1
                        && !str_contains($e->getMessage(), 'Checksum mismatch');
                    if ($isWrite) {
                        @unlink($dest);
                        try {
                            Archive::extract($z, (string) $p, $dest, (string) $sha, 50 * 1024 * 1024);
                        } catch (\Throwable $e2) {
                            throw new UpdateException('A file in the package failed its check while unpacking (' . $e2->getMessage() . ').');
                        }
                    } else {
                        throw new UpdateException('A file in the package failed its check while unpacking (' . $e->getMessage() . ').');
                    }
                }
            }
        } finally {
            $z->close();
        }
    }
}
