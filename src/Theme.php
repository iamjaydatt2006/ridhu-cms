<?php

declare(strict_types=1);

namespace App;

/**
 * Website colour theme from Admin → Settings → Branding. Five independent colours, each with its own CSS variable:
 *
 *   brand_color    --color-primary   accents, links, tags, category labels, active states
 *   button_color   --color-button    every button (primary, submit, subscribe, load more, read more …)
 *   icon_color     --color-icon      social, share, contact and small meta icons
 *   footer_color   --color-footer    footer background (the footer text adapts to stay readable)
 *   heading_color  --color-heading   headings and news titles
 *
 * Stored value per key: a hex colour; '' = the default of the site identity (config/brand.php, or the demo identity);
 * "primary" (button and icon only) = explicitly follow the primary brand colour. No colour is ever derived from
 * another one unless it is set to "primary". Hover, active and focus shades are computed from the button colour
 * alone; the text on buttons and in the footer is chosen for contrast (WCAG AA).
 */
final class Theme
{
    public const KEYS = [
        'brand_color'   => ['--color-primary', 'Primary brand colour', 'Accents, links, tags, category labels and highlights'],
        'button_color'  => ['--color-button', 'Button colour', 'All buttons and button backgrounds'],
        'icon_color'    => ['--color-icon', 'Icon colour', 'Social, share, contact and small icons'],
        'footer_color'  => ['--color-footer', 'Footer colour', 'Footer background'],
        'heading_color' => ['--color-heading', 'Heading text colour', 'Headings and news titles'],
    ];
    /** Keys that may be set to follow the primary brand colour. */
    public const CAN_FOLLOW = ['button_color', 'icon_color'];
    /** Used when neither the settings nor the site identity give a colour (same as assets/css/site.css). */
    public const FALLBACK = ['brand_color' => '#1a3e8c', 'button_color' => '#111111', 'icon_color' => '#2b2b2b', 'footer_color' => '#ffffff', 'heading_color' => '#111111'];

    public static function hex(?string $c): string
    {
        $c = strtolower(trim((string) $c));
        if (preg_match('/^#([0-9a-f])([0-9a-f])([0-9a-f])$/', $c, $m)) {
            return '#' . $m[1] . $m[1] . $m[2] . $m[2] . $m[3] . $m[3];
        }
        return preg_match('/^#[0-9a-f]{6}$/', $c) ? $c : '';
    }

    /** What is saved for a key: a hex colour, 'primary', or '' (default). */
    public static function stored(string $key): string
    {
        $v = strtolower(trim((string) (Settings::raw($key) ?? '')));
        if ($v === 'primary') {
            return in_array($key, self::CAN_FOLLOW, true) ? 'primary' : '';
        }
        return self::hex($v);
    }

    /** The default colour of a key (site identity), or 'primary'. */
    public static function defaultOf(string $key): string
    {
        $d = strtolower(trim(Settings::brand($key, '')));
        if ($d === 'primary' && in_array($key, self::CAN_FOLLOW, true)) {
            return 'primary';
        }
        return self::hex($d) ?: self::FALLBACK[$key];
    }

    /** @return array<string,array{value:string,source:string}> resolved colour of every key and where it comes from */
    public static function resolve(): array
    {
        $out = [];
        foreach (array_keys(self::KEYS) as $k) {
            $s = self::stored($k);
            $out[$k] = $s !== '' ? ['value' => $s, 'source' => 'saved'] : ['value' => self::defaultOf($k), 'source' => 'default'];
        }
        foreach (self::CAN_FOLLOW as $k) {
            if ($out[$k]['value'] === 'primary') {
                $out[$k] = ['value' => $out['brand_color']['value'], 'source' => $out[$k]['source'] === 'saved' ? 'primary' : 'default-primary'];
            }
        }
        return $out;
    }

    /** Every colour variable for :root (also used by the admin preview). @return array<string,string> */
    public static function variables(?array $resolved = null): array
    {
        $r = $resolved ?? self::resolve();
        $p = $r['brand_color']['value'];
        $b = $r['button_color']['value'];
        $i = $r['icon_color']['value'];
        $f = $r['footer_color']['value'];
        $h = $r['heading_color']['value'];
        $btnText = self::readableOn($b);
        $v = [
            '--color-primary' => $p,
            '--color-primary-dark' => self::mix($p, '#000000', 0.18),
            '--color-primary-soft' => self::mix($p, '#ffffff', 0.88),
            '--color-button' => $b,
            '--color-button-text' => $btnText,
            // hover and active: a step darker (lighter for a very dark button), derived from the button colour only
            '--color-button-hover' => self::luminance($b) < 0.03 ? self::mix($b, '#ffffff', 0.18) : self::mix($b, '#000000', 0.14),
            '--color-button-active' => self::luminance($b) < 0.03 ? self::mix($b, '#ffffff', 0.30) : self::mix($b, '#000000', 0.26),
            // the button colour as text or border on white (outline buttons): darkened until it reaches 4.5:1
            '--color-button-ink' => self::onWhite($b),
            '--color-icon' => $i,
            '--color-heading' => $h,
            '--color-footer' => $f,
        ];
        // --brand: the accent variable the admin panel (admin.css) and older styles use; always the primary colour
        return $v + self::footerText($f) + ['--brand' => $p];
    }

    /** The effective footer background is dark (light text, and the footer logo for dark backgrounds). */
    public static function footerIsDark(): bool
    {
        $bg = self::variables()['--color-footer'];
        return self::contrast('#ffffff', $bg) >= self::contrast('#111111', $bg);
    }

    /**
     * The web fonts of the site, one request: Montserrat (interface) and Faustina (headlines and article text), both
     * with a metric-matched local fallback in assets/css/site.css so text does not jump when they arrive.
     */
    public static function fontLink(): string
    {
        return '<link rel="preconnect" href="https://fonts.googleapis.com">' . "\n"
            . '<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>' . "\n"
            . '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400..800&amp;family=Faustina:ital,wght@0,400..700;1,400..700&amp;display=swap">' . "\n";
    }

    /** <style> with the theme variables (site, admin and login page). */
    public static function css(): string
    {
        $vars = self::variables();
        $css = ':root{';
        foreach ($vars as $k => $val) {
            $css .= $k . ':' . $val . ';';
        }
        return '<style id="theme-colors">' . $css . '}</style>';
    }

    /** Text colours for the footer background: light on dark, dark on light. */
    private static function footerText(string $bg): array
    {
        $p = self::resolve()['brand_color']['value'];
        if (self::contrast('#ffffff', $bg) >= self::contrast('#111111', $bg)) {
            $t = ['--color-footer-text' => '#d4d4d4', '--color-footer-strong' => '#ffffff', '--color-footer-line' => 'rgba(255,255,255,.18)', '--color-footer-line-2' => 'rgba(255,255,255,.32)'];
        } else {
            $t = ['--color-footer-text' => '#555555', '--color-footer-strong' => '#111111', '--color-footer-line' => '#e5e5e5', '--color-footer-line-2' => '#cfcfcf'];
        }
        // links hover in the primary colour when it is readable on the footer, otherwise in the strong text colour
        $t['--color-footer-accent'] = self::contrast($p, $bg) >= 4.5 ? $p : $t['--color-footer-strong'];
        return $t;
    }

    public static function readableOn(string $bg): string
    {
        return self::contrast('#ffffff', $bg) >= 4.5 || self::contrast('#ffffff', $bg) >= self::contrast('#111111', $bg) ? '#ffffff' : '#111111';
    }

    private static function onWhite(string $c): string
    {
        for ($i = 0; $i < 12 && self::contrast($c, '#ffffff') < 4.5; $i++) {
            $c = self::mix($c, '#000000', 0.12);
        }
        return $c;
    }

    public static function mix(string $a, string $b, float $t): string
    {
        [$ar, $ag, $ab] = self::rgb($a);
        [$br, $bg, $bb] = self::rgb($b);
        return sprintf('#%02x%02x%02x', (int) round($ar + ($br - $ar) * $t), (int) round($ag + ($bg - $ag) * $t), (int) round($ab + ($bb - $ab) * $t));
    }

    /** @return array{0:int,1:int,2:int} */
    private static function rgb(string $hex): array
    {
        $h = self::hex($hex) ?: '#000000';
        return [hexdec(substr($h, 1, 2)), hexdec(substr($h, 3, 2)), hexdec(substr($h, 5, 2))];
    }

    public static function luminance(string $hex): float
    {
        $l = static fn (int $c): float => ($v = $c / 255) <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        [$r, $g, $b] = self::rgb($hex);
        return 0.2126 * $l($r) + 0.7152 * $l($g) + 0.0722 * $l($b);
    }

    public static function contrast(string $a, string $b): float
    {
        $x = self::luminance($a);
        $y = self::luminance($b);
        return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
    }
}
