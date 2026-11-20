<?php

declare(strict_types=1);

namespace App\Integrations;

use App\Database;
use App\Http;

/**
 * "Test configuration": checks the saved settings, then fetches the live homepage, one article and /ads.txt over HTTP
 * and counts what is really on the page (each library once, Tag Manager in <head> and its noscript right after
 * <body>, structured data still present). It cannot tell whether Google accepted a verification, approved an AdSense
 * site or receives Analytics hits: that only shows in the Google products themselves, and the report says so.
 */
final class Checker
{
    /** @return list<array{level:string,area:string,text:string}> level: ok | warn | error | info */
    public static function config(): array
    {
        $r = [];
        $add = static function (string $level, string $area, string $text) use (&$r): void { $r[] = ['level' => $level, 'area' => $area, 'text' => $text]; };
        if (Config::on('int_kill')) {
            $add('warn', 'advanced', 'The emergency switch is on: no integration runs on the website.');
        }
        // AdSense
        if (Config::on('int_adsense_on')) {
            if (Config::adsenseClient() === '') {
                $add('error', 'adsense', 'AdSense is on but the Publisher ID is missing or invalid.');
            } else {
                $add('ok', 'adsense', 'AdSense loader for ' . Config::adsenseClient() . (Config::on('int_adsense_auto') ? ' on every page with ads allowed (Auto ads).' : ' only on pages with an AdSense unit.'));
                $txt = AdsTxt::physical() ?? Config::get('int_ads_txt');
                if (!AdsTxt::hasGoogleLine($txt)) {
                    $add('warn', 'adsense', 'ads.txt has no line for ' . substr(Config::adsenseClient(), 3) . '. Google shows “Earnings at risk” without it. Add: ' . AdsTxt::googleLine());
                }
                if (Config::consentOn() && Config::get('int_adsense_consent') === 'npa') {
                    $add('info', 'adsense', 'Before consent, AdSense is asked for non-personalised ads. For visitors in the EEA, UK and Switzerland Google requires a Google-certified consent platform (for example AdSense → Privacy & messaging); this website\'s banner is not one.');
                }
            }
        }
        if (AdsTxt::physical() !== null) {
            $add('warn', 'adstxt', 'A file named ads.txt exists in the website folder. The web server sends that file, not the text saved here. Import it or delete it on the server.');
        }
        $r2 = AdsTxt::validate(AdsTxt::physical() ?? Config::get('int_ads_txt'));
        foreach ($r2['errors'] as $e) { $add('error', 'adstxt', $e); }
        // Analytics / Tag Manager
        if (Config::on('int_ga_on') && Config::gaId() === '') {
            $add('error', 'analytics', 'Google Analytics is on but the Measurement ID is missing or invalid.');
        } elseif (Config::gaOn()) {
            $add('ok', 'analytics', 'Google Analytics 4 tag ' . Config::gaId() . (Config::consentOn() ? (Config::get('int_ga_consent') === 'basic' ? ', loaded after analytics consent.' : ', loaded at once with Consent Mode (denied until consent).') : '.'));
        }
        if (Config::on('int_gtm_on') && Config::gtmId() === '') {
            $add('error', 'gtm', 'Tag Manager is on but the Container ID is missing or invalid.');
        } elseif (Config::gtmOn()) {
            $add('ok', 'gtm', 'Tag Manager container ' . Config::gtmId() . ' in <head>' . (Config::on('int_gtm_noscript') ? ' and its noscript part after <body>.' : '.'));
        }
        if (Config::gaOn() && Config::gtmOn()) {
            $add('warn', 'gtm', 'Analytics and Tag Manager are both on. If the container also has a GA4 tag for ' . Config::gaId() . ', every page view is counted twice.');
        }
        if ((Config::gaOn() || Config::gtmOn() || Config::adsenseOn()) && !Config::consentOn()) {
            $add('info', 'consent', 'No cookie banner: analytics and ads load for every visitor. Where the law asks for consent first (for example the EU, UK, and India\'s DPDP Act), turn on Cookie consent.');
        }
        // custom code
        foreach (Snippets::all() as $s) {
            if (!(int) $s['is_active']) { continue; }
            [$err, $warn] = Snippets::analyse((string) $s['code'], (string) $s['placement'], (int) $s['id']);
            foreach ($err as $e) { $add('error', 'snippet', '“' . $s['name'] . '”: ' . $e); }
            foreach ($warn as $w) { $add('warn', 'snippet', '“' . $s['name'] . '”: ' . $w); }
            if ($s['consent'] !== 'necessary' && !Config::consentOn()) {
                $add('info', 'snippet', '“' . $s['name'] . '” is set to wait for consent, but the banner is off, so it runs for everyone.');
            }
        }
        // ads
        $off = (int) Database::scalar("SELECT COUNT(*) FROM advertisements WHERE is_active = 1 AND ad_type = 'adsense'");
        if ($off > 0 && !Config::adsenseOn()) {
            $add('warn', 'ads', $off . ' active AdSense ad unit' . ($off === 1 ? ' is' : 's are') . ' hidden because Google AdSense is off.');
        }
        if (!Config::on('int_ads_on')) {
            $add('info', 'ads', 'Advertisements are turned off for the whole website.');
        }
        foreach (Config::verificationTags() as $name => $v) {
            if ($name !== 'google-adsense-account') {
                $add('ok', 'verification', 'Meta tag ' . $name . ' is on every public page. Whether the service accepted it shows only in that service.');
            }
        }
        return $r;
    }

    /**
     * Fetch pages of the live website and count integrations in the HTML.
     * @return array{pages:list<array>,adstxt:array,notes:list<string>}
     */
    public static function live(): array
    {
        $urls = ['Homepage' => base_url()];
        $slug = (string) Database::scalar("SELECT slug FROM articles WHERE status = 'published' AND published_at <= NOW() AND ads_off = 0 ORDER BY published_at DESC LIMIT 1");
        if ($slug !== '') {
            $urls['Latest article'] = article_url($slug);
        }
        $pages = [];
        foreach ($urls as $label => $u) {
            $res = Http::get($u, 'GET', 10);
            if ($res === null) {
                // the server cannot reach its own address (firewall, DNS, or a single-worker server busy with this request): stop here
                $pages[] = ['label' => $label, 'url' => $u, 'code' => 0, 'checks' => [['error', 'The page did not answer within 10 seconds. The server may not be able to reach its own address; open the page in a browser and use “View source” instead.']]];
                return ['pages' => $pages, 'adstxt' => ['url' => base_url('ads.txt'), 'code' => 0, 'type' => '', 'google' => false], 'notes' => ['The live check stopped because the website did not answer its own request.']];
            }
            $pages[] = ['label' => $label, 'url' => $u, 'code' => $res['code'], 'checks' => self::inspect($res['body'], (string) ($res['headers']['content-security-policy'] ?? ''))];
        }
        $ads = Http::get(base_url('ads.txt'), 'GET', 8);
        $adstxt = ['url' => base_url('ads.txt'), 'code' => $ads['code'] ?? 0, 'type' => (string) ($ads['headers']['content-type'] ?? ''), 'google' => $ads !== null && AdsTxt::hasGoogleLine($ads['body'])];
        return ['pages' => $pages, 'adstxt' => $adstxt, 'notes' => [
            'Google confirms Search Console verification, AdSense site approval and Analytics data only in its own products. This test shows what the website sends, not what Google decided.',
        ]];
    }

    /** @return list<array{0:string,1:string}> [level, text] */
    public static function inspect(string $html, string $csp = ''): array
    {
        $c = [];
        $head = (string) (preg_match('#<head\b[^>]*>(.*?)</head>#is', $html, $m) ? $m[1] : '');
        // inert templates hold consent-gated copies: count what runs at once, and the gated ones separately
        $live = (string) preg_replace('#<template\b[^>]*data-rt-run[^>]*>.*?</template>#is', '', $html);
        $count = static fn (string $re, string $h): int => preg_match_all($re, $h);
        $n = $count('#pagead2\.googlesyndication\.com/pagead/js/adsbygoogle\.js#i', $live);
        $g = $count('#<template\b[^>]*data-rt-run[^>]*>(?:(?!</template>).)*adsbygoogle\.js#is', $html);
        if (Config::adsenseOn()) {
            $c[] = $n + $g === 1 ? ['ok', 'AdSense library: once' . ($g ? ' (waits for consent)' : '') . '.'] : ($n + $g === 0 ? ['info', 'AdSense library: not on this page (no ads allowed here, or no unit with Auto ads off).'] : ['error', 'AdSense library: ' . ($n + $g) . ' times. It must load once.']);
        } elseif ($n > 0) {
            $c[] = ['warn', 'AdSense library is on the page although AdSense is off (custom code or ad code loads it).'];
        }
        $units = $count('#<ins\b[^>]*class="adsbygoogle"#i', $html);
        if ($units > 0) { $c[] = ['info', $units . ' AdSense ad unit' . ($units === 1 ? '' : 's') . ' on the page.']; }
        $gt = $count('#googletagmanager\.com/gtag/js#i', $html);
        if (Config::gaOn() || Config::adsId() !== '') {
            $c[] = $gt === 1 ? ['ok', 'Google tag (gtag.js): once.'] : ['error', 'Google tag (gtag.js): ' . $gt . ' times.'];
            foreach (array_filter([Config::gaOn() ? Config::gaId() : '', Config::adsId()]) as $id) {
                $cfg = $count("#gtag\\(\\s*'config'\\s*,\\s*'" . preg_quote($id, '#') . "'#", $html);
                $c[] = $cfg === 1 ? ['ok', $id . ' is configured once (one page view per load).'] : ['error', $id . ' is configured ' . $cfg . ' times: page views would be counted ' . $cfg . ' times.'];
            }
        }
        if (Config::gtmOn()) {
            $id = Config::gtmId();
            $inHead = $count("#'" . preg_quote($id, '#') . "'\\)#", $head);
            $total = $count("#gtm\\.js\\?id='\\+i\\+dl;f\\.parentNode[^<]*'" . preg_quote($id, '#') . "'#", $html);
            $c[] = $inHead >= 1 && $total === 1 ? ['ok', 'Tag Manager ' . $id . ': once, inside <head>.'] : ['error', 'Tag Manager ' . $id . ': ' . $total . ' container script(s), ' . ($inHead ? 'in <head>' : 'not in <head>') . '.'];
            $ns = $count('#googletagmanager\.com/ns\.html\?id=' . preg_quote($id, '#') . '#', $html);
            if (Config::on('int_gtm_noscript') && !(Config::consentOn() && Config::get('int_gtm_consent') === 'basic')) {
                $after = (bool) preg_match('#<body\b[^>]*>\s*<!-- Google Tag Manager \(noscript\) -->#i', $html);
                $c[] = $ns === 1 && $after ? ['ok', 'Tag Manager noscript: once, right after <body>.'] : ['error', 'Tag Manager noscript: ' . $ns . ' time(s)' . ($after ? '' : ', not right after <body>') . '.'];
            }
            $dl = $count('#window\.dataLayer\s*=\s*window\.dataLayer\s*\|\|\s*\[\]#', $live);
            $c[] = ['info', 'dataLayer is created with “window.dataLayer = window.dataLayer || []” ' . $dl . ' time(s); that form never replaces earlier values.'];
        }
        foreach (Config::verificationTags() as $name => $v) {
            $c[] = str_contains($head, 'name="' . $name . '" content="' . $v . '"') ? ['ok', 'Meta tag ' . $name . ' in <head>.'] : ['error', 'Meta tag ' . $name . ' is missing from <head>.'];
        }
        $ld = $count('#<script type="application/ld\+json"#', $head);
        $c[] = $ld >= 1 ? ['ok', 'Structured data (JSON-LD) still in <head>: ' . $ld . ' block(s).'] : ['warn', 'No JSON-LD in <head>.'];
        $c[] = str_contains($head, 'rel="canonical"') ? ['ok', 'Canonical link still in <head>.'] : ['warn', 'No canonical link in <head>.'];
        $gated = $count('#<template\b[^>]*data-rt-run#i', $html);
        if ($gated > 0) { $c[] = ['info', $gated . ' block(s) wait for consent or a screen size (run by integrations.js).']; }
        if (Config::adsenseOn() && $csp !== '' && !str_contains($csp, 'pagead2.googlesyndication.com')) {
            $c[] = ['error', 'The Content-Security-Policy header does not allow pagead2.googlesyndication.com: the browser would block AdSense.'];
        }
        return $c;
    }
}
