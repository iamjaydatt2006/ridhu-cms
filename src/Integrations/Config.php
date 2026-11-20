<?php

declare(strict_types=1);

namespace App\Integrations;

use App\Cache;
use App\Settings;

/**
 * Integration settings, stored in the CMS settings table. Earlier keys keep their names (ga_measurement_id,
 * google_ads_id, google_site_verification, bing_site_verification, facebook_domain_verification), so nothing
 * configured before is lost. Every save is validated here and written to the activity log (Log) with the values
 * before and after; secrets never reach the log.
 */
final class Config
{
    /**
     * area => key => [label, type, default]
     * types: bool, text, textarea, select:<a|b|c>, int:<min>:<max>, secret
     */
    public const AREAS = [
        'adsense' => [
            'int_adsense_on'      => ['Google AdSense', 'bool', '0'],
            'int_adsense_client'  => ['Publisher ID', 'text', ''],
            'int_adsense_auto'    => ['Auto ads', 'bool', '1'],
            'int_adsense_meta'    => ['Account meta tag (google-adsense-account)', 'bool', '1'],
            'int_adsense_status'  => ['Account status', 'select:not_connected|getting_ready|ready|needs_attention', 'not_connected'],
            'int_adsense_consent' => ['Before a visitor consents to advertising cookies', 'select:npa|wait|ignore', 'npa'],
        ],
        'ads' => [
            'int_ads_on'               => ['Advertisements on the website', 'bool', '1'],
            'int_ads_label'            => ['Label above ads', 'text', 'Advertisement'],
            'int_ads_exclude_cats'     => ['No ads in these categories (IDs)', 'text', ''],
            'int_ads_inarticle_on'     => ['Automatic in-article ads', 'bool', '1'],
            'int_ads_inarticle_after'  => ['First in-article ad after paragraph', 'int:1:20', '3'],
            'int_ads_inarticle_every'  => ['Then every … paragraphs (0 = only once)', 'int:0:30', '0'],
            'int_ads_inarticle_max'    => ['At most … in-article ads per story', 'int:1:5', '1'],
            'int_ads_inarticle_words'  => ['Only in stories with at least … words', 'int:0:5000', '250'],
        ],
        'analytics' => [
            'int_ga_on'          => ['Google Analytics 4', 'bool', '0'],
            'ga_measurement_id'  => ['Measurement ID', 'text', ''],
            'int_ga_consent'     => ['Consent', 'select:basic|advanced', 'basic'],
            'google_ads_id'      => ['Google Ads tag ID (conversion tracking, optional)', 'text', ''],
            'ga_api_secret'      => ['Measurement Protocol API secret (server side only)', 'secret', ''],
        ],
        'gtm' => [
            'int_gtm_on'        => ['Google Tag Manager', 'bool', '0'],
            'int_gtm_id'        => ['Container ID', 'text', ''],
            'int_gtm_consent'   => ['Consent', 'select:basic|advanced', 'advanced'],
            'int_gtm_noscript'  => ['noscript iframe after <body>', 'bool', '1'],
            'int_gtm_datalayer' => ['Initial dataLayer values (JSON object)', 'textarea', ''],
        ],
        'verification' => [
            'google_site_verification'     => ['Google Search Console', 'text', ''],
            'bing_site_verification'       => ['Bing Webmaster Tools', 'text', ''],
            'facebook_domain_verification' => ['Meta (Facebook) domain verification', 'text', ''],
            'int_verify_pinterest'         => ['Pinterest', 'text', ''],
            'int_verify_yandex'            => ['Yandex Webmaster', 'text', ''],
            'int_verify_files'             => ['Verification files', 'textarea', ''],
            'int_verify_status'            => ['Verification status (your own record)', 'textarea', ''],
        ],
        'consent' => [
            'int_consent_on'       => ['Cookie consent banner', 'bool', '0'],
            'int_consent_title'    => ['Banner title', 'text', 'Your privacy'],
            'int_consent_text'     => ['Banner text', 'textarea', 'We use necessary cookies to run this website. With your permission we also use cookies for analytics and advertising. You can change your choice at any time under “Cookie preferences”.'],
            'int_consent_policy'   => ['Privacy policy URL', 'text', '/privacy-policy.php'],
            'int_consent_functional' => ['Offer “Functional” as a category', 'bool', '1'],
            'int_consent_version'  => ['Consent version', 'int:1:999', '1'],
        ],
        'advanced' => [
            'int_kill'              => ['Turn off every integration (emergency switch)', 'bool', '0'],
            'int_skip_preview'      => ['Not on preview pages', 'bool', '1'],
            'int_skip_errors'       => ['Not on error pages (404, 410, 500)', 'bool', '1'],
            'int_csp_snippet_hosts' => ['Allow the script hosts used by active custom code', 'bool', '1'],
            'int_csp_script'        => ['Extra allowed script hosts', 'textarea', ''],
            'int_csp_frame'         => ['Extra allowed frame hosts', 'textarea', ''],
            'int_csp_connect'       => ['Extra allowed connection hosts', 'textarea', ''],
        ],
        'adstxt' => [
            'int_ads_txt' => ['ads.txt', 'textarea', ''],
        ],
    ];

    public const AREA_LABELS = [
        'adsense' => 'Google AdSense', 'ads' => 'Advertising', 'analytics' => 'Google Analytics', 'gtm' => 'Google Tag Manager',
        'verification' => 'Verification', 'consent' => 'Cookie consent', 'advanced' => 'Advanced', 'adstxt' => 'ads.txt', 'snippet' => 'Custom code', 'ad' => 'Advertisement',
    ];

    /** @var array<string,string>|null */
    private static ?array $memo = null;

    public static function get(string $key): string
    {
        if (self::$memo === null) {
            self::$memo = [];
        }
        if (!array_key_exists($key, self::$memo)) {
            $v = Settings::raw($key);
            self::$memo[$key] = $v ?? self::default($key);
        }
        return self::$memo[$key];
    }

    public static function on(string $key): bool
    {
        return self::get($key) === '1';
    }

    public static function forget(): void
    {
        self::$memo = null;
    }

    public static function default(string $key): string
    {
        foreach (self::AREAS as $keys) {
            if (isset($keys[$key])) {
                return $keys[$key][2];
            }
        }
        return '';
    }

    /** @return array<string,string> current values of an area (secrets masked) */
    public static function area(string $area, bool $mask = true): array
    {
        $out = [];
        foreach (self::AREAS[$area] ?? [] as $k => [, $type]) {
            $v = self::get($k);
            $out[$k] = $mask && $type === 'secret' ? ($v !== '' ? '••••••' : '') : $v;
        }
        return $out;
    }

    /* ---------------------------------------------------------------- IDs */

    public static function adsenseClient(): string
    {
        $v = strtolower(trim(self::get('int_adsense_client')));
        if (preg_match('/^pub-\d{16}$/', $v)) {
            $v = 'ca-' . $v;
        }
        return preg_match('/^ca-pub-\d{16}$/', $v) ? $v : '';
    }

    public static function gaId(): string
    {
        $v = strtoupper(trim(self::get('ga_measurement_id')));
        return preg_match('/^G-[A-Z0-9]{4,15}$/', $v) ? $v : '';
    }

    public static function adsId(): string
    {
        $v = strtoupper(trim(self::get('google_ads_id')));
        return preg_match('/^(AW|G|DC)-[A-Z0-9]{4,15}$/', $v) ? $v : '';
    }

    public static function gtmId(): string
    {
        $v = strtoupper(trim(self::get('int_gtm_id')));
        return preg_match('/^GTM-[A-Z0-9]{4,12}$/', $v) ? $v : '';
    }

    public static function adsenseOn(): bool { return self::on('int_adsense_on') && self::adsenseClient() !== ''; }
    public static function gaOn(): bool { return self::on('int_ga_on') && self::gaId() !== ''; }
    public static function gtmOn(): bool { return self::on('int_gtm_on') && self::gtmId() !== ''; }
    public static function consentOn(): bool { return self::on('int_consent_on'); }

    /** Verification meta tags: name => content (only codes that look like codes). */
    public static function verificationTags(): array
    {
        $map = [
            'google_site_verification' => 'google-site-verification', 'bing_site_verification' => 'msvalidate.01',
            'facebook_domain_verification' => 'facebook-domain-verification', 'int_verify_pinterest' => 'p:domain_verify', 'int_verify_yandex' => 'yandex-verification',
        ];
        $out = [];
        foreach ($map as $k => $name) {
            $v = self::verificationCode(self::get($k));
            if ($v !== '') {
                $out[$name] = $v;
            }
        }
        if (self::adsenseOn() && self::on('int_adsense_meta')) {
            $out['google-adsense-account'] = self::adsenseClient();
        }
        return $out;
    }

    /** Accepts the code or the whole <meta …> tag a service shows; returns the code. */
    public static function verificationCode(string $v): string
    {
        $v = trim($v);
        if (preg_match('/content\s*=\s*["\']([^"\']+)["\']/i', $v, $m)) {
            $v = $m[1];
        }
        return preg_match('/^[A-Za-z0-9_\-=.:+\/]{4,200}$/', $v) ? $v : '';
    }

    /**
     * Verification files: one per line, "filename | content". Only the names services use are served
     * (google….html, BingSiteAuth.xml, pinterest-….html, yandex_….html).
     * @return array<string,string> name => content
     */
    public static function verificationFiles(): array
    {
        $out = [];
        foreach (preg_split('/\R/', self::get('int_verify_files')) ?: [] as $line) {
            if (!str_contains($line, '|')) {
                continue;
            }
            [$name, $content] = array_map('trim', explode('|', $line, 2));
            if (self::verificationFileName($name) && $content !== '' && mb_strlen($content) <= 2000) {
                $out[$name] = $content;
            }
        }
        return $out;
    }

    public static function verificationFileName(string $name): bool
    {
        return (bool) preg_match('/^(google[0-9a-f]{16}\.html|BingSiteAuth\.xml|pinterest-[0-9a-f]{5,40}\.html|yandex_[0-9a-f]{16}\.html)$/', $name);
    }

    /* ---------------------------------------------------------------- saving */

    /**
     * Validate and save one area. $in = posted values (missing bool = off). Returns [errors, warnings].
     * @return array{0:list<string>,1:list<string>}
     */
    public static function save(string $area, array $in, ?int $userId): array
    {
        $defs = self::AREAS[$area] ?? null;
        if ($defs === null) {
            return [['Unknown section.'], []];
        }
        $errors = $warn = [];
        $new = [];
        foreach ($defs as $k => [$label, $type]) {
            $raw = $in[$k] ?? null;
            if ($type === 'bool') {
                $new[$k] = !empty($raw) ? '1' : '0';
                continue;
            }
            $v = is_string($raw) ? str_replace("\r\n", "\n", $raw) : '';
            if ($type === 'secret') {
                if ($v === '' || $v === '••••••') {
                    continue;                                   // unchanged; "clear" is a separate checkbox
                }
                $new[$k] = trim($v);
                continue;
            }
            if (str_starts_with($type, 'select:')) {
                $opts = explode('|', substr($type, 7));
                $new[$k] = in_array($v, $opts, true) ? $v : self::default($k);
                continue;
            }
            if (str_starts_with($type, 'int:')) {
                [, $min, $max] = explode(':', $type);
                if ($v !== '' && !preg_match('/^\d+$/', trim($v))) {
                    $errors[] = $label . ' must be a number.';
                    continue;
                }
                $new[$k] = (string) max((int) $min, min((int) $max, (int) ($v === '' ? self::default($k) : $v)));
                continue;
            }
            $new[$k] = $type === 'textarea' ? trim($v) : trim(preg_replace('/\s+/', ' ', $v) ?? '');
            if (mb_strlen($new[$k]) > ($type === 'textarea' ? 20000 : 300)) {
                $errors[] = $label . ' is too long.';
            }
        }
        foreach ((array) ($in['_clear'] ?? []) as $k) {
            if (isset($defs[$k]) && $defs[$k][1] === 'secret') {
                $new[$k] = '';
            }
        }
        // area rules
        switch ($area) {
            case 'adsense':
                $c = strtolower($new['int_adsense_client']);
                if (preg_match('/^pub-\d{16}$/', $c)) { $c = 'ca-' . $c; }
                if ($c !== '' && !preg_match('/^ca-pub-\d{16}$/', $c)) {
                    $errors[] = 'Publisher ID must look like ca-pub-1234567890123456 (16 digits).';
                }
                $new['int_adsense_client'] = $c;
                if ($new['int_adsense_on'] === '1' && $c === '') {
                    $errors[] = 'Enter the Publisher ID before turning AdSense on.';
                }
                break;
            case 'analytics':
                $g = strtoupper($new['ga_measurement_id']);
                if ($g !== '' && !preg_match('/^G-[A-Z0-9]{4,15}$/', $g)) {
                    $errors[] = 'Measurement ID must look like G-XXXXXXXXXX (Admin → Data streams in Google Analytics). “UA-” IDs belong to Universal Analytics, which Google turned off in 2024.';
                }
                $new['ga_measurement_id'] = $g;
                $a = strtoupper($new['google_ads_id']);
                if ($a !== '' && !preg_match('/^(AW|G|DC)-[A-Z0-9]{4,15}$/', $a)) {
                    $errors[] = 'Google Ads tag ID must look like AW-123456789.';
                }
                $new['google_ads_id'] = $a;
                if ($new['int_ga_on'] === '1' && $g === '') {
                    $errors[] = 'Enter the Measurement ID before turning Analytics on.';
                }
                if ($new['int_ga_on'] === '1' && self::gtmOn()) {
                    $warn[] = 'Google Tag Manager is also on. If your container has a Google Analytics tag for ' . ($g ?: 'this property') . ', every page view is counted twice: keep only one of the two.';
                }
                break;
            case 'gtm':
                $t = strtoupper($new['int_gtm_id']);
                if ($t !== '' && !preg_match('/^GTM-[A-Z0-9]{4,12}$/', $t)) {
                    $errors[] = 'Container ID must look like GTM-XXXXXXX.';
                }
                $new['int_gtm_id'] = $t;
                if ($new['int_gtm_on'] === '1' && $t === '') {
                    $errors[] = 'Enter the Container ID before turning Tag Manager on.';
                }
                if ($new['int_gtm_datalayer'] !== '') {
                    $j = json_decode($new['int_gtm_datalayer'], true);
                    if (!is_array($j) || array_is_list($j) && $j !== []) {
                        $errors[] = 'Initial dataLayer values must be a JSON object, e.g. {"site_section": "news"}.';
                    }
                }
                if ($new['int_gtm_on'] === '1' && self::gaOn()) {
                    $warn[] = 'Google Analytics 4 is also installed directly. If the container has a GA4 tag for ' . self::gaId() . ', page views are counted twice: keep only one.';
                }
                break;
            case 'verification':
                foreach (['google_site_verification', 'bing_site_verification', 'facebook_domain_verification', 'int_verify_pinterest', 'int_verify_yandex'] as $k) {
                    if ($new[$k] !== '') {
                        $code = self::verificationCode($new[$k]);
                        if ($code === '') {
                            $errors[] = $defs[$k][0] . ': paste the code (or the whole <meta> tag) the service shows.';
                        }
                        $new[$k] = $code;
                    }
                }
                foreach (preg_split('/\R/', $new['int_verify_files']) ?: [] as $i => $line) {
                    $line = trim($line);
                    if ($line === '') { continue; }
                    [$name] = array_map('trim', explode('|', $line, 2)) + [1 => ''];
                    if (!str_contains($line, '|') || !self::verificationFileName($name)) {
                        $errors[] = 'Verification file on line ' . ($i + 1) . ': use “filename | content” with a google….html, BingSiteAuth.xml, pinterest-….html or yandex_….html name.';
                    }
                }
                break;
            case 'consent':
                $p = $new['int_consent_policy'];
                if ($p !== '' && !preg_match('#^(/[^\s"<>]*|https://[^\s"<>]+)$#', $p)) {
                    $errors[] = 'Privacy policy URL must start with / or https://.';
                }
                if ($new['int_consent_text'] === '' && $new['int_consent_on'] === '1') {
                    $errors[] = 'Write the banner text.';
                }
                break;
            case 'ads':
                $ids = array_values(array_unique(array_filter(array_map('intval', preg_split('/[\s,]+/', $new['int_ads_exclude_cats']) ?: []))));
                $new['int_ads_exclude_cats'] = implode(',', $ids);
                break;
            case 'advanced':
                foreach (['int_csp_script', 'int_csp_frame', 'int_csp_connect'] as $k) {
                    $hosts = [];
                    foreach (preg_split('/[\s,]+/', $new[$k]) ?: [] as $h) {
                        if ($h === '') { continue; }
                        if (!Csp::validSource($h)) {
                            $errors[] = $defs[$k][0] . ': “' . mb_substr($h, 0, 60) . '” is not an https:// host (for example https://cdn.example.com or https://*.example.com).';
                            continue;
                        }
                        $hosts[] = $h;
                    }
                    $new[$k] = implode("\n", array_unique($hosts));
                }
                break;
            case 'adstxt':
                $r = AdsTxt::validate($new['int_ads_txt']);
                foreach ($r['errors'] as $e) { $errors[] = $e; }
                foreach ($r['warnings'] as $w) { $warn[] = $w; }
                break;
        }
        if ($errors !== []) {
            return [$errors, $warn];
        }
        $before = self::area($area, false);
        $changed = array_filter($new, static fn ($v, $k) => ($before[$k] ?? '') !== $v, ARRAY_FILTER_USE_BOTH);
        if ($changed === []) {
            return [[], $warn];
        }
        Settings::setMany($changed);
        self::forget();
        Cache::forget('integrations_csp');
        $after = self::area($area, false);
        Log::write($userId, $area, null, self::actionFor($area, $before, $after), self::summary($area, $before, $after),
            self::redact($area, $before), self::redact($area, $after));
        return [[], $warn];
    }

    /** enabled / disabled / updated, from the area's main switch. */
    private static function actionFor(string $area, array $b, array $a): string
    {
        $switch = array_key_first(array_filter(self::AREAS[$area], static fn ($d) => $d[1] === 'bool'));
        if ($switch !== null && in_array($area, ['adsense', 'ads', 'analytics', 'gtm', 'consent'], true) && ($b[$switch] ?? '') !== ($a[$switch] ?? '')) {
            return $a[$switch] === '1' ? 'enabled' : 'disabled';
        }
        return 'updated';
    }

    private static function summary(string $area, array $b, array $a): string
    {
        $labels = [];
        foreach ($a as $k => $v) {
            if (($b[$k] ?? '') !== $v) {
                $labels[] = self::AREAS[$area][$k][0];
            }
        }
        return self::AREA_LABELS[$area] . ': ' . mb_strimwidth(implode(', ', $labels), 0, 200, '…');
    }

    /** Secrets are replaced by "set" / "not set" before anything is logged. */
    public static function redact(string $area, array $values): array
    {
        foreach (self::AREAS[$area] ?? [] as $k => [, $type]) {
            if ($type === 'secret' && array_key_exists($k, $values)) {
                $values[$k] = $values[$k] !== '' ? '(secret set, not logged)' : '';
            }
        }
        return $values;
    }

    /** Put an area back to a logged state (secrets are never restored: they are not in the log). */
    public static function restore(string $area, array $values, ?int $userId, int $fromLogId): string
    {
        $defs = self::AREAS[$area] ?? null;
        if ($defs === null) {
            return 'Unknown section.';
        }
        $in = [];
        foreach ($defs as $k => [, $type]) {
            if ($type === 'secret') {
                continue;
            }
            $in[$k] = (string) ($values[$k] ?? self::default($k));
            if ($type === 'bool' && $in[$k] !== '1') {
                unset($in[$k]);
            }
        }
        [$errors] = self::save($area, $in, $userId);
        if ($errors !== []) {
            return implode(' ', $errors);
        }
        Log::write($userId, $area, null, 'restored', self::AREA_LABELS[$area] . ': restored from log entry #' . $fromLogId, null, null);
        return '';
    }
}
