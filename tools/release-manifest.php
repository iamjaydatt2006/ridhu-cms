<?php

declare(strict_types=1);

/**
 * Write release.json into a built package folder (tools/package.sh; the update tests). The updater refuses a
 * package whose files differ from this list in any way.
 *
 *   php tools/release-manifest.php SITE_DIR [--commit=abc1234] [--channel=stable|beta] [--security] [--upgrade-from=">=1.0.0"]
 *
 * Fields: name, version, tag (from SITE_DIR/src/Cms.php), channel, security, requires (PHP, extensions, MySQL,
 * MariaDB), upgrade_from (versions this package may update), migration (the newest database/migrations file),
 * commit, built_at, unpacked_bytes, files (every file's SHA-256, sorted).
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$args = array_slice($argv, 1);
$dir = null;
$opt = ['commit' => '', 'channel' => '', 'security' => false, 'upgrade-from' => '>=1.0.0'];
foreach ($args as $a) {
    if (preg_match('/^--(commit|channel|upgrade-from)=(.*)$/', $a, $m)) { $opt[$m[1]] = $m[2]; }
    elseif ($a === '--security') { $opt['security'] = true; }
    elseif ($dir === null) { $dir = rtrim($a, '/'); }
    else { fwrite(STDERR, "unexpected argument: $a\n"); exit(2); }
}
if ($dir === null || !is_dir($dir) || !is_file($dir . '/src/Cms.php')) {
    fwrite(STDERR, "usage: php tools/release-manifest.php SITE_DIR [--commit=…] [--channel=stable|beta] [--security] [--upgrade-from=…]\n");
    exit(2);
}
if (!preg_match("/const VERSION = '([^']+)'/", (string) file_get_contents($dir . '/src/Cms.php'), $vm)) {
    fwrite(STDERR, "could not read App\\Cms::VERSION\n");
    exit(1);
}
$version = $vm[1];
$channel = $opt['channel'] !== '' ? $opt['channel'] : (str_contains($version, '-') ? 'beta' : 'stable');

$files = [];
$bytes = 0;
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    /** @var SplFileInfo $f */
    if ($f->isLink()) { fwrite(STDERR, 'refusing a symbolic link: ' . $f->getPathname() . "\n"); exit(1); }
    if (!$f->isFile()) { continue; }
    $rel = ltrim(str_replace('\\', '/', substr($f->getPathname(), strlen($dir))), '/');
    if ($rel === 'release.json') { continue; }
    $files[$rel] = hash_file('sha256', $f->getPathname());
    $bytes += $f->getSize();
}
ksort($files, SORT_STRING);
$migrations = array_map('basename', glob($dir . '/database/migrations/*.php') ?: []);
sort($migrations, SORT_STRING);

$man = [
    'name' => 'ridhu-cms',
    'version' => $version,
    'tag' => 'v' . $version,
    'channel' => $channel,
    'security' => $opt['security'],
    'requires' => ['php' => '8.1', 'extensions' => ['pdo_mysql', 'mbstring', 'json', 'fileinfo', 'zip'], 'mysql' => '5.7', 'mariadb' => '10.4'],
    'upgrade_from' => $opt['upgrade-from'],
    'migration' => $migrations !== [] ? basename((string) end($migrations), '.php') : '',
    'commit' => $opt['commit'],
    'built_at' => gmdate('c'),
    'unpacked_bytes' => $bytes,
    'files' => $files,
];
file_put_contents($dir . '/release.json', json_encode($man, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
echo 'release.json: ' . $version . ' (' . $channel . '), ' . count($files) . " files\n";
