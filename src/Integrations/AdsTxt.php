<?php

declare(strict_types=1);

namespace App\Integrations;

/**
 * ads.txt (IAB Tech Lab ads.txt 1.1): served at /ads.txt from the text saved in Settings → Integrations → Google
 * AdSense. A physical ads.txt file in the website folder wins over the CMS (the web server serves it first), so the
 * admin page shows it and offers to import it instead of silently replacing it.
 *
 * Record: <ad system domain>, <publisher account id>, <DIRECT|RESELLER>[, <certification authority id>]
 * Variables: contact=, subdomain=, inventorypartnerdomain=, ownerdomain=, managerdomain=
 */
final class AdsTxt
{
    public const GOOGLE_CERT = 'f08c47fec0942fa0';

    /** @return array{errors:list<string>,warnings:list<string>,records:int} */
    public static function validate(string $text): array
    {
        $errors = $warn = [];
        $seen = [];
        $records = 0;
        foreach (preg_split('/\R/', $text) ?: [] as $i => $line) {
            $n = $i + 1;
            $l = trim((string) preg_replace('/#.*$/', '', $line));
            if ($l === '') {
                continue;
            }
            if (preg_match('/^(contact|subdomain|inventorypartnerdomain|ownerdomain|managerdomain)\s*=\s*(.+)$/i', $l)) {
                continue;
            }
            if (preg_match('/^[a-z]+\s*=/i', $l)) {
                $warn[] = "Line $n: unknown variable “" . mb_substr($l, 0, 40) . '”.';
                continue;
            }
            $f = array_map('trim', explode(',', $l));
            if (count($f) < 3 || count($f) > 4) {
                $errors[] = "Line $n: a record has 3 or 4 fields separated by commas (domain, account ID, DIRECT or RESELLER, optional certification ID).";
                continue;
            }
            [$dom, $acct, $rel] = $f;
            if (!preg_match('/^([a-z0-9-]+\.)+[a-z]{2,}$/i', $dom)) {
                $errors[] = "Line $n: “" . mb_substr($dom, 0, 60) . '” is not a domain name.';
            }
            if ($acct === '' || preg_match('/\s/', $acct)) {
                $errors[] = "Line $n: the account ID is missing.";
            }
            if (!in_array(strtoupper($rel), ['DIRECT', 'RESELLER'], true)) {
                $errors[] = "Line $n: the third field must be DIRECT or RESELLER.";
            }
            if (strtolower($dom) === 'google.com') {
                if (!preg_match('/^pub-\d{16}$/', $acct)) {
                    $errors[] = "Line $n: Google account IDs look like pub-1234567890123456 (without “ca-”).";
                }
                if (isset($f[3]) && $f[3] !== self::GOOGLE_CERT) {
                    $warn[] = "Line $n: Google's certification authority ID is " . self::GOOGLE_CERT . '.';
                }
            }
            $key = strtolower($dom) . ',' . strtolower($acct) . ',' . strtoupper($rel);
            if (isset($seen[$key])) {
                $warn[] = "Line $n repeats line {$seen[$key]}.";
            } else {
                $seen[$key] = $n;
            }
            $records++;
        }
        if (strlen($text) > 20000) {
            $errors[] = 'ads.txt is longer than 20,000 characters.';
        }
        return ['errors' => $errors, 'warnings' => $warn, 'records' => $records];
    }

    /** The Google AdSense record for the configured publisher ID, or ''. */
    public static function googleLine(): string
    {
        $c = Config::adsenseClient();
        return $c !== '' ? 'google.com, ' . substr($c, 3) . ', DIRECT, ' . self::GOOGLE_CERT : '';
    }

    /** Is the AdSense record in the text? */
    public static function hasGoogleLine(string $text): bool
    {
        $c = Config::adsenseClient();
        if ($c === '') {
            return false;
        }
        return (bool) preg_match('/^\s*google\.com\s*,\s*' . preg_quote(substr($c, 3), '/') . '\s*,\s*DIRECT\b/im', $text);
    }

    /** Add the AdSense record at the end (never changes or removes other lines). */
    public static function withGoogleLine(string $text): string
    {
        if (self::hasGoogleLine($text) || self::googleLine() === '') {
            return $text;
        }
        return rtrim($text) . ($text !== '' ? "\n" : '') . self::googleLine() . "\n";
    }

    /** A physical ads.txt in the website folder, which the web server serves instead of the CMS. */
    public static function physical(): ?string
    {
        $f = APP_ROOT . '/ads.txt';
        return is_file($f) ? (string) file_get_contents($f, false, null, 0, 40000) : null;
    }

    /** Body served at /ads.txt by the CMS ('' = 404). */
    public static function body(): string
    {
        $t = trim(Config::get('int_ads_txt'));
        return $t === '' ? '' : $t . "\n";
    }
}
