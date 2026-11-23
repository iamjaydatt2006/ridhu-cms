<?php

declare(strict_types=1);

namespace App\Integrations;

use App\Cache;
use App\Database;

/**
 * The Content-Security-Policy header. The base policy is the CMS's own (what every page had before); public pages
 * add the hosts their enabled integrations need (AdSense, Tag Manager), the script and frame hosts of active custom
 * code and code ads (Advanced → on by default), and the hosts an admin lists in Advanced. Admin pages never get
 * the integration hosts: no third-party code runs there.
 */
final class Csp
{
    private const BASE = [
        'default-src' => ["'self'"],
        'script-src'  => ["'self'", "'unsafe-inline'", 'https://cdn.ampproject.org', 'https://static.cloudflareinsights.com', 'https://www.googletagmanager.com', 'https://www.googleadservices.com',
                          'https://googleads.g.doubleclick.net', 'https://platform.twitter.com', 'https://www.instagram.com', 'https://www.tiktok.com', 'https://connect.facebook.net', 'https://embed.redditmedia.com', 'https://telegram.org'],
        'style-src'   => ["'self'", "'unsafe-inline'", 'https://fonts.googleapis.com', 'https://cdn.ampproject.org'],
        'font-src'    => ["'self'", 'https://fonts.gstatic.com', 'data:'],
        'img-src'     => ["'self'", 'data:', 'blob:', 'https:'],
        // article embeds (must mirror App\Html's provider allow-list)
        'frame-src'   => ["'self'", 'https://www.youtube-nocookie.com', 'https://www.youtube.com', 'https://td.doubleclick.net', 'https://player.vimeo.com', 'https://www.dailymotion.com', 'https://geo.dailymotion.com',
                          'https://platform.twitter.com', 'https://www.instagram.com', 'https://www.facebook.com', 'https://open.spotify.com', 'https://www.tiktok.com', 'https://embed.redditmedia.com',
                          'https://www.google.com/maps/', 'https://maps.google.com', 'https://www.bing.com/maps/'],   // map embeds (paths only)
        'connect-src' => ["'self'", 'https://cdn.ampproject.org', 'https://cloudflareinsights.com', 'https://ad.doubleclick.net', 'https://www.googletagmanager.com', 'https://www.google-analytics.com',
                          'https://*.google-analytics.com', 'https://*.analytics.google.com', 'https://www.googleadservices.com', 'https://googleads.g.doubleclick.net', 'https://stats.g.doubleclick.net',
                          'https://www.google.com', 'https://cdn.syndication.twimg.com'],
        'object-src'  => ["'none'"],
        'base-uri'    => ["'self'"],
        'form-action' => ["'self'"],
        'frame-ancestors' => ["'self'"],
    ];

    /** Hosts Google AdSense uses (support.google.com/adsense: content security policy). */
    private const ADSENSE = [
        'script-src'  => ['https://pagead2.googlesyndication.com', 'https://*.googlesyndication.com', 'https://adservice.google.com', 'https://adservice.google.co.in',
                          'https://*.adtrafficquality.google', 'https://fundingchoicesmessages.google.com', 'https://www.google.com', 'https://*.gstatic.com', 'https://partner.googleadservices.com'],
        'frame-src'   => ['https://googleads.g.doubleclick.net', 'https://*.doubleclick.net', 'https://tpc.googlesyndication.com', 'https://*.googlesyndication.com', 'https://www.google.com',
                          'https://*.adtrafficquality.google', 'https://fundingchoicesmessages.google.com'],
        'connect-src' => ['https://pagead2.googlesyndication.com', 'https://*.googlesyndication.com', 'https://*.adtrafficquality.google', 'https://csi.gstatic.com', 'https://adservice.google.com',
                          'https://adservice.google.co.in', 'https://*.doubleclick.net', 'https://fundingchoicesmessages.google.com'],
    ];

    private const GTM = [
        'script-src' => ['https://tagmanager.google.com', 'https://*.googletagmanager.com'],
        'frame-src'  => ['https://www.googletagmanager.com'],
        'connect-src' => ['https://*.googletagmanager.com'],
    ];

    public static function header(bool $public): string
    {
        $d = self::BASE;
        if ($public) {
            try {
                foreach (Cache::remember('integrations_csp', 300, [self::class, 'extra']) as $dir => $srcs) {
                    $d[$dir] = array_values(array_unique(array_merge($d[$dir] ?? [], $srcs)));
                }
            } catch (\Throwable) {
                // settings or tables not ready (fresh install): the base policy
            }
        }
        $parts = [];
        foreach ($d as $k => $v) {
            $parts[] = $k . ' ' . implode(' ', $v);
        }
        return implode('; ', $parts);
    }

    /** Integration hosts (cached; App\Integrations\Config::save and Snippets::save clear the cache). @return array<string,list<string>> */
    public static function extra(): array
    {
        $out = ['script-src' => [], 'frame-src' => [], 'connect-src' => []];
        $merge = static function (array $set) use (&$out): void {
            foreach ($set as $k => $v) { $out[$k] = array_merge($out[$k], $v); }
        };
        if (Config::on('int_kill')) {
            return $out;
        }
        if (Config::adsenseOn() || self::adsUseAdsense()) {
            $merge(self::ADSENSE);
        }
        if (Config::gtmOn()) {
            $merge(self::GTM);
        }
        if (Config::on('int_csp_snippet_hosts')) {
            $codes = array_column(Database::select('SELECT code FROM integration_snippets WHERE is_active = 1'), 'code');
            $codes = array_merge($codes, array_column(Database::select("SELECT html_code FROM advertisements WHERE is_active = 1 AND html_code IS NOT NULL AND html_code <> ''"), 'html_code'));
            foreach ($codes as $c) {
                $h = Snippets::hosts((string) $c);
                $out['script-src'] = array_merge($out['script-src'], $h['script']);
                $out['frame-src'] = array_merge($out['frame-src'], $h['frame']);
            }
        }
        foreach (['int_csp_script' => 'script-src', 'int_csp_frame' => 'frame-src', 'int_csp_connect' => 'connect-src'] as $k => $dir) {
            foreach (preg_split('/\s+/', Config::get($k)) ?: [] as $h) {
                if (self::validSource($h)) { $out[$dir][] = $h; }
            }
        }
        foreach ($out as $k => $v) {
            $out[$k] = array_values(array_unique(array_filter($v, [self::class, 'validSource'])));
        }
        return $out;
    }

    private static function adsUseAdsense(): bool
    {
        return (bool) Database::scalar("SELECT 1 FROM advertisements WHERE is_active = 1 AND (ad_type = 'adsense' OR html_code LIKE '%googlesyndication%') LIMIT 1");
    }

    /** https://host, https://*.host (no paths, no quotes, no 'unsafe-…'). */
    public static function validSource(string $s): bool
    {
        return (bool) preg_match('#^https://(\*\.)?([a-z0-9-]+\.)+[a-z]{2,}(:\d{2,5})?$#i', $s);
    }
}
