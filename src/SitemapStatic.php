<?php

declare(strict_types=1);

namespace App;

/**
 * Static copies of the sitemaps, the sitemap stylesheet and robots.txt in the website folder.
 *
 * Why: on many shared and cPanel hosts a front server (nginx in front of Apache, LiteSpeed cache, a CDN) answers
 * requests for "static" extensions such as .xml and .txt itself. When no such file exists it returns its own 404
 * page and the request never reaches Apache, .htaccess or PHP, so /sitemap.xml and /robots.txt fail while every
 * other page works. A real file with the same content fixes that without any server configuration.
 *
 * Where Apache or nginx do route these URLs (.htaccess, INSTALL.md §6, router.php), the rewrite rules run before a
 * file is looked up, so the dynamic answer still wins; the copies are only a fallback. They are refreshed by cron
 * (tools/cron.php) and by Admin → SEO → Sitemap Manager.
 *
 * Only files this class wrote (listed in storage/cache/seo/static.json) are ever replaced or deleted; an existing
 * file the CMS did not write (e.g. a hand-made robots.txt) is left alone and reported.
 */
final class SitemapStatic
{
    public const SETTING = 'sitemap_static_copies';

    public static function enabled(): bool
    {
        return (string) (Settings::raw(self::SETTING) ?? '0') === '1';
    }

    private static function manifestFile(): string
    {
        return APP_ROOT . '/storage/cache/seo/static.json';
    }

    /** @return array<string,array{sha256:string,at:int}> files this class wrote */
    public static function written(): array
    {
        $m = json_decode((string) @file_get_contents(self::manifestFile()), true);
        return is_array($m) ? $m : [];
    }

    private static function save(array $m): void
    {
        $f = self::manifestFile();
        @mkdir(dirname($f), 0775, true);
        @file_put_contents($f . '.tmp', json_encode($m, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
        @rename($f . '.tmp', $f);
    }

    /** name => content of every file to publish now. */
    private static function contents(): array
    {
        $out = [];
        foreach (array_merge([['name' => 'sitemap.xml']], Sitemap::plan()) as $f) {
            $p = Sitemap::file((string) $f['name']);
            if ($p !== null && is_file($p)) { $out[(string) $f['name']] = (string) file_get_contents($p); }
        }
        $x = static fn (string $s): string => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $site = $x(Seo::siteName());
        $origin = $x(Seo::origin());
        $view = $x(Seo::origin() . '/sitemap/');
        ob_start();
        include APP_ROOT . '/includes/partials/sitemap-xsl.php';
        $out['sitemap.xsl'] = (string) ob_get_clean();
        if (!Seo::isLocalHost()) {
            $out['robots.txt'] = RobotsTxt::render();             // never a development host's "Disallow: /"
        }
        return $out;
    }

    /**
     * Write or refresh every copy (only changed files are written), and delete copies that are no longer needed.
     * @return array{written:list<string>,unchanged:int,removed:list<string>,errors:list<string>}
     */
    public static function sync(): array
    {
        $r = ['written' => [], 'unchanged' => 0, 'removed' => [], 'errors' => []];
        $mine = self::written();
        $want = self::contents();
        foreach ($want as $name => $body) {
            $dst = APP_ROOT . '/' . $name;
            $sha = hash('sha256', $body);
            if (is_file($dst) && !isset($mine[$name])) {
                $r['errors'][] = $name . ' already exists and was not written by the CMS; it was left as it is.';
                continue;
            }
            if (is_file($dst) && hash_equals((string) ($mine[$name]['sha256'] ?? ''), $sha) && hash_file('sha256', $dst) === $sha) {
                $r['unchanged']++;
                continue;
            }
            $tmp = $dst . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (@file_put_contents($tmp, $body, LOCK_EX) === false || !@chmod($tmp, 0644) || !@rename($tmp, $dst)) {
                @unlink($tmp);
                $r['errors'][] = $name . ' could not be written: the website folder is not writable by PHP.';
                continue;
            }
            $mine[$name] = ['sha256' => $sha, 'at' => time()];
            $r['written'][] = $name;
        }
        foreach (array_keys($mine) as $name) {                    // e.g. post-sitemap-3.xml after articles were removed
            if (!isset($want[$name]) && self::ownName($name)) {
                if (!is_file(APP_ROOT . '/' . $name) || @unlink(APP_ROOT . '/' . $name)) {
                    unset($mine[$name]);
                    $r['removed'][] = $name;
                } else {
                    $r['errors'][] = $name . ' is no longer needed but could not be deleted.';
                }
            }
        }
        self::save($mine);
        Settings::set('sitemap_static_synced', date('c'));
        if ($r['errors'] !== []) {
            SeoLog::add('warning', 'sitemap', 'Static copies: ' . implode(' ', array_slice($r['errors'], 0, 3)));
        }
        return $r;
    }

    /** Delete every copy this class wrote (when the option is turned off). @return list<string> deleted */
    public static function remove(): array
    {
        $out = [];
        $mine = self::written();
        foreach (array_keys($mine) as $name) {
            if (self::ownName($name) && (!is_file(APP_ROOT . '/' . $name) || @unlink(APP_ROOT . '/' . $name))) {
                unset($mine[$name]);
                $out[] = $name;
            }
        }
        self::save($mine);
        return $out;
    }

    /** Names this class may write in the website folder (nothing else, never a path). */
    private static function ownName(string $name): bool
    {
        return (bool) preg_match('/^((?:[a-z]+-)?sitemap(?:-[a-z0-9-]+)?\.xml|sitemap\.xsl|robots\.txt)$/', $name);
    }
}
