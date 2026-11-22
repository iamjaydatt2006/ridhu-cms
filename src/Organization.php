<?php

declare(strict_types=1);

namespace App;

/**
 * The publication as an organisation: its postal address and contact points, read from Site Settings
 * (Admin → Settings → Organization address / Contact information; plain rows in the settings table, no own storage).
 *
 * Used by the Organization entity in the structured data (Seo::organization), the footer, the contact page and the
 * {{contact_address}} page placeholder, so a saved change shows everywhere on the next request.
 */
final class Organization
{
    /** schema.org PostalAddress property => setting key */
    public const ADDRESS_KEYS = [
        'streetAddress'   => 'contact_street',
        'addressLocality' => 'contact_locality',
        'addressRegion'   => 'contact_region',
        'postalCode'      => 'contact_postal_code',
        'addressCountry'  => 'contact_country',
    ];

    /** Longest value accepted per address field (characters). */
    public const MAX = ['contact_street' => 200, 'contact_locality' => 100, 'contact_region' => 100, 'contact_postal_code' => 12, 'contact_country' => 2];

    /** Postal code formats checked for these countries (others: 2-12 letters, digits, spaces or dashes). */
    private const POSTAL = [
        'IN' => ['/^[1-9][0-9]{5}$/', 'an Indian PIN code has 6 digits and does not start with 0, e.g. 431003'],
        'US' => ['/^[0-9]{5}(-[0-9]{4})?$/', 'a US ZIP code has 5 digits, or 5+4 (12345-6789)'],
        'CA' => ['/^[A-Z][0-9][A-Z] ?[0-9][A-Z][0-9]$/', 'a Canadian postal code looks like K1A 0B1'],
        'GB' => ['/^[A-Z]{1,2}[0-9][A-Z0-9]? ?[0-9][A-Z]{2}$/', 'a UK postcode looks like SW1A 1AA'],
        'AU' => ['/^[0-9]{4}$/', 'an Australian postcode has 4 digits'],
        'DE' => ['/^[0-9]{5}$/', 'a German postcode has 5 digits'],
        'FR' => ['/^[0-9]{5}$/', 'a French postcode has 5 digits'],
        'JP' => ['/^[0-9]{3}-?[0-9]{4}$/', 'a Japanese postal code looks like 100-0001'],
        'NP' => ['/^[0-9]{5}$/', 'a Nepali postal code has 5 digits'],
        'BD' => ['/^[0-9]{4}$/', 'a Bangladeshi postal code has 4 digits'],
        'PK' => ['/^[0-9]{5}$/', 'a Pakistani postal code has 5 digits'],
        'LK' => ['/^[0-9]{5}$/', 'a Sri Lankan postal code has 5 digits'],
        'AE' => ['/^[0-9]{0,6}$/', 'the UAE uses no postal codes (leave it empty) or a P.O. box number'],
    ];

    /**
     * One address value ('' when not set). A value saved in Site Settings wins even when it is empty (the field was
     * cleared on purpose); the bundled default identity (config/brand.php) only applies to a setting never saved.
     */
    public static function value(string $key): string
    {
        $raw = Settings::raw($key);
        return trim($raw !== null ? $raw : Settings::brand($key));
    }

    /**
     * The saved address as schema.org properties, only those that are set.
     * @return array<string,string>
     */
    public static function address(): array
    {
        $out = [];
        foreach (self::ADDRESS_KEYS as $prop => $key) {
            $v = self::value($key);
            if ($prop === 'addressCountry') {
                $v = strtoupper($v);
                if (!isset(self::countries()[$v])) {
                    continue;                              // never publish an unknown country code
                }
            }
            if ($v !== '') {
                $out[$prop] = $v;
            }
        }
        return $out;
    }

    /**
     * PostalAddress for the Organization entity, or null when nothing is saved. The separate fields win; a site
     * that only has the older one-line "Office address" publishes that line as the street address (as before).
     */
    public static function postalAddress(): ?array
    {
        $a = self::address();
        $structured = array_diff_key($a, ['addressCountry' => true]);
        if ($structured === []) {
            $legacy = self::value('contact_address');
            if ($legacy === '') {
                return null;
            }
            $a = ['streetAddress' => $legacy] + $a;
        }
        return ['@type' => 'PostalAddress'] + $a;
    }

    /**
     * The address as one line for people (footer, contact page): the "Office address" text when one is saved,
     * otherwise the separate fields, e.g. "Chh. N-6, CIDCO, Chhatrapati Sambhajinagar, Maharashtra 431003, India".
     */
    public static function displayAddress(): string
    {
        $line = self::value('contact_address');
        if ($line !== '') {
            return $line;
        }
        $a = self::address();
        $regionPin = trim(($a['addressRegion'] ?? '') . ' ' . ($a['postalCode'] ?? ''));
        $parts = [$a['streetAddress'] ?? '', $a['addressLocality'] ?? '', $regionPin, isset($a['addressCountry']) ? self::countries()[$a['addressCountry']] : ''];
        return implode(', ', array_filter($parts, static fn (string $p): bool => $p !== ''));
    }

    /**
     * Check and tidy the address fields posted from Site Settings.
     * @param array<string,string> $in setting key => raw value
     * @return array{0:array<string,string>,1:array<string,string>} [clean values, errors per key]
     */
    public static function validate(array $in): array
    {
        $clean = [];
        $err   = [];
        $tidy  = static fn (string $v): string => trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[\x00-\x1F\x7F]/u', ' ', $v)));
        // the postal code is checked against the country that will be stored: the posted one, or the saved one when
        // the posted country is not sent or not valid
        $country = strtoupper($tidy((string) ($in['contact_country'] ?? self::value('contact_country'))));
        if ($country !== '' && !isset(self::countries()[$country])) {
            $country = strtoupper(self::value('contact_country'));
        }
        foreach (self::ADDRESS_KEYS as $key) {
            if (!array_key_exists($key, $in)) {
                continue;
            }
            $v = $tidy((string) $in[$key]);
            if (!mb_check_encoding($v, 'UTF-8')) {
                $err[$key] = 'Contains characters that are not valid text.';
                continue;
            }
            if (mb_strlen($v) > self::MAX[$key]) {
                $err[$key] = 'At most ' . self::MAX[$key] . ' characters.';
                continue;
            }
            switch ($key) {
                case 'contact_street':
                    // letters in any script, digits and the punctuation addresses use (no markup characters)
                    if ($v !== '' && !preg_match('~^[\p{L}\p{M}\p{N}\s.,;:\'’"#&()/\\\\°ºª+–—-]+$~u', $v)) {
                        $err[$key] = 'Use letters, numbers and normal address punctuation (. , ; : \' # & ( ) / -).';
                    }
                    break;
                case 'contact_locality':
                case 'contact_region':
                    if ($v !== '' && !preg_match('~^[\p{L}\p{M}][\p{L}\p{M}\p{N}\s.,\'’()–-]*$~u', $v)) {
                        $err[$key] = 'Use letters (any language), spaces and . , \' ( ) - only.';
                    }
                    break;
                case 'contact_postal_code':
                    $v = strtoupper($v);
                    if ($v === '') {
                        break;
                    }
                    [$re, $help] = self::POSTAL[$country] ?? ['/^[A-Z0-9][A-Z0-9 -]{0,10}[A-Z0-9]$/', 'use 2-12 letters, digits, spaces or dashes'];
                    $test = $country === 'IN' ? str_replace(' ', '', $v) : $v;   // "431 003" is the same PIN
                    if (!preg_match($re, $test)) {
                        $err[$key] = 'Not a valid postal code' . ($country !== '' && isset(self::POSTAL[$country]) ? ' for ' . self::countries()[$country] : '') . ': ' . $help . '.';
                    } else {
                        $v = $test;
                    }
                    break;
                case 'contact_country':
                    $v = strtoupper($v);
                    if ($v !== '' && !isset(self::countries()[$v])) {
                        $err[$key] = 'Choose a country from the list.';
                    }
                    break;
            }
            if (!isset($err[$key])) {
                $clean[$key] = $v;
            }
        }
        return [$clean, $err];
    }

    /** Postal code patterns for the form's live check (country code => [JS regex source, help text]). */
    public static function postalHints(): array
    {
        $out = [];
        foreach (self::POSTAL as $cc => [$re, $help]) {
            $out[$cc] = [trim($re, '/^$'), $help];
        }
        return $out;
    }

    /**
     * ISO 3166-1 alpha-2 country codes and English short names.
     * @return array<string,string>
     */
    public static function countries(): array
    {
        static $list = null;
        if ($list !== null) {
            return $list;
        }
        $list = [];
        foreach (explode('|', self::COUNTRIES) as $pair) {
            [$code, $name] = explode(':', $pair, 2);
            $list[$code] = $name;
        }
        asort($list, SORT_STRING | SORT_FLAG_CASE);
        return $list;
    }

    private const COUNTRIES = 'AD:Andorra|AE:United Arab Emirates|AF:Afghanistan|AG:Antigua and Barbuda|AI:Anguilla|AL:Albania|AM:Armenia|AO:Angola|AQ:Antarctica|AR:Argentina|AS:American Samoa|AT:Austria|AU:Australia|AW:Aruba|AX:Åland Islands|AZ:Azerbaijan'
        . '|BA:Bosnia and Herzegovina|BB:Barbados|BD:Bangladesh|BE:Belgium|BF:Burkina Faso|BG:Bulgaria|BH:Bahrain|BI:Burundi|BJ:Benin|BL:Saint Barthélemy|BM:Bermuda|BN:Brunei Darussalam|BO:Bolivia|BQ:Bonaire, Sint Eustatius and Saba|BR:Brazil|BS:Bahamas|BT:Bhutan|BV:Bouvet Island|BW:Botswana|BY:Belarus|BZ:Belize'
        . '|CA:Canada|CC:Cocos (Keeling) Islands|CD:Congo (Democratic Republic)|CF:Central African Republic|CG:Congo|CH:Switzerland|CI:Côte d’Ivoire|CK:Cook Islands|CL:Chile|CM:Cameroon|CN:China|CO:Colombia|CR:Costa Rica|CU:Cuba|CV:Cabo Verde|CW:Curaçao|CX:Christmas Island|CY:Cyprus|CZ:Czechia'
        . '|DE:Germany|DJ:Djibouti|DK:Denmark|DM:Dominica|DO:Dominican Republic|DZ:Algeria|EC:Ecuador|EE:Estonia|EG:Egypt|EH:Western Sahara|ER:Eritrea|ES:Spain|ET:Ethiopia'
        . '|FI:Finland|FJ:Fiji|FK:Falkland Islands|FM:Micronesia|FO:Faroe Islands|FR:France|GA:Gabon|GB:United Kingdom|GD:Grenada|GE:Georgia|GF:French Guiana|GG:Guernsey|GH:Ghana|GI:Gibraltar|GL:Greenland|GM:Gambia|GN:Guinea|GP:Guadeloupe|GQ:Equatorial Guinea|GR:Greece|GS:South Georgia and the South Sandwich Islands|GT:Guatemala|GU:Guam|GW:Guinea-Bissau|GY:Guyana'
        . '|HK:Hong Kong|HM:Heard Island and McDonald Islands|HN:Honduras|HR:Croatia|HT:Haiti|HU:Hungary|ID:Indonesia|IE:Ireland|IL:Israel|IM:Isle of Man|IN:India|IO:British Indian Ocean Territory|IQ:Iraq|IR:Iran|IS:Iceland|IT:Italy'
        . '|JE:Jersey|JM:Jamaica|JO:Jordan|JP:Japan|KE:Kenya|KG:Kyrgyzstan|KH:Cambodia|KI:Kiribati|KM:Comoros|KN:Saint Kitts and Nevis|KP:Korea (North)|KR:Korea (South)|KW:Kuwait|KY:Cayman Islands|KZ:Kazakhstan'
        . '|LA:Lao People’s Democratic Republic|LB:Lebanon|LC:Saint Lucia|LI:Liechtenstein|LK:Sri Lanka|LR:Liberia|LS:Lesotho|LT:Lithuania|LU:Luxembourg|LV:Latvia|LY:Libya'
        . '|MA:Morocco|MC:Monaco|MD:Moldova|ME:Montenegro|MF:Saint Martin (French part)|MG:Madagascar|MH:Marshall Islands|MK:North Macedonia|ML:Mali|MM:Myanmar|MN:Mongolia|MO:Macao|MP:Northern Mariana Islands|MQ:Martinique|MR:Mauritania|MS:Montserrat|MT:Malta|MU:Mauritius|MV:Maldives|MW:Malawi|MX:Mexico|MY:Malaysia|MZ:Mozambique'
        . '|NA:Namibia|NC:New Caledonia|NE:Niger|NF:Norfolk Island|NG:Nigeria|NI:Nicaragua|NL:Netherlands|NO:Norway|NP:Nepal|NR:Nauru|NU:Niue|NZ:New Zealand|OM:Oman'
        . '|PA:Panama|PE:Peru|PF:French Polynesia|PG:Papua New Guinea|PH:Philippines|PK:Pakistan|PL:Poland|PM:Saint Pierre and Miquelon|PN:Pitcairn|PR:Puerto Rico|PS:Palestine|PT:Portugal|PW:Palau|PY:Paraguay|QA:Qatar'
        . '|RE:Réunion|RO:Romania|RS:Serbia|RU:Russian Federation|RW:Rwanda'
        . '|SA:Saudi Arabia|SB:Solomon Islands|SC:Seychelles|SD:Sudan|SE:Sweden|SG:Singapore|SH:Saint Helena, Ascension and Tristan da Cunha|SI:Slovenia|SJ:Svalbard and Jan Mayen|SK:Slovakia|SL:Sierra Leone|SM:San Marino|SN:Senegal|SO:Somalia|SR:Suriname|SS:South Sudan|ST:Sao Tome and Principe|SV:El Salvador|SX:Sint Maarten (Dutch part)|SY:Syria|SZ:Eswatini'
        . '|TC:Turks and Caicos Islands|TD:Chad|TF:French Southern Territories|TG:Togo|TH:Thailand|TJ:Tajikistan|TK:Tokelau|TL:Timor-Leste|TM:Turkmenistan|TN:Tunisia|TO:Tonga|TR:Türkiye|TT:Trinidad and Tobago|TV:Tuvalu|TW:Taiwan|TZ:Tanzania'
        . '|UA:Ukraine|UG:Uganda|UM:United States Minor Outlying Islands|US:United States|UY:Uruguay|UZ:Uzbekistan|VA:Holy See|VC:Saint Vincent and the Grenadines|VE:Venezuela|VG:Virgin Islands (British)|VI:Virgin Islands (U.S.)|VN:Viet Nam|VU:Vanuatu'
        . '|WF:Wallis and Futuna|WS:Samoa|YE:Yemen|YT:Mayotte|ZA:South Africa|ZM:Zambia|ZW:Zimbabwe';
}
