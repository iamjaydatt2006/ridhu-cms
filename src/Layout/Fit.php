<?php

declare(strict_types=1);

namespace App\Layout;

/**
 * Server-side height estimates of the public site's listing items, so that columns standing side by side can be given
 * about the same amount of content (App\Layout\Picker::fill) instead of a fixed number of stories each. A fixed count
 * left large empty areas: a story row with a picture and a standfirst is about 135 px tall, a headline-only line in a
 * side column about 85 px, so "6 rows beside 6 briefs beside 10 headlines" never ended at the same height.
 *
 * The numbers are the rendered sizes of assets/css/site.css on the desktop layout (container 1136 px: left column
 * 206 px, centre 566 px, side column 300 px; measured in Chrome). Headlines are wrapped word by word with an average
 * glyph width; an estimate is typically within one line of the real height, and the errors of a column's items cancel
 * out. When the CSS changes these constants should be measured again (tools: see docs/LAYOUT.md).
 */
final class Fit
{
    /** Average glyph width of the headline font, as a share of the font size (measured: 0.45–0.49). */
    private const GLYPH = 0.47;

    /** Lines a headline takes in a box $width px wide at $fontPx (greedy word wrap). */
    public static function lines(string $text, float $width, float $fontPx): int
    {
        $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
        if ($text === '') {
            return 0;
        }
        $perLine = max(8, (int) floor($width / ($fontPx * self::GLYPH)));
        $lines = 1;
        $used = 0;
        foreach (explode(' ', $text) as $w) {
            $len = mb_strlen($w);
            $need = $used === 0 ? $len : $used + 1 + $len;
            if ($need <= $perLine) {
                $used = $need;
                continue;
            }
            $lines++;
            $used = min($len, $perLine);
        }
        return $lines;
    }

    // ------------------------------------------------------------------ home top band

    /** Lead story: kicker, 36 px headline, 16:9 picture, standfirst, byline. */
    public static function lead(array $a, string $dek): float
    {
        return 18 + self::lines((string) $a['title'], 566, 36) * 43.2 + 16 + 566 * 9 / 16
            + ($dek !== '' ? 12 + self::lines($dek, 566, 16) * 24 : 0) + 26 + 25;
    }

    /** Centre story row: headline + two-line standfirst beside a 168 px thumbnail. */
    public static function row(array $a, bool $hasDek): float
    {
        $text = self::lines((string) $a['title'], 374, 18) * 23.4 + ($hasDek ? 8 + 45 : 0);
        return 33 + max(96, $text);
    }

    /** Left-column brief: section label + headline; the first one also has a picture (360:220). */
    public static function brief(array $a, bool $first): float
    {
        return 57 + self::lines((string) $a['title'], 206, 17) * 22.1 + ($first ? 12 + 206 * 220 / 360 - 16 : 0);
    }

    /** "Just In" line: time + headline. */
    public static function timeline(array $a): float
    {
        return 47 + self::lines((string) $a['title'], 300, 15) * 19.5;
    }

    // ------------------------------------------------------------------ side widgets (300 px)

    /** Widget heading (with its rule) plus the space after the widget. */
    public const WIDGET = 41 + 32;

    /** A 300×250 box advertisement with its label and spacing. */
    public const AD_BOX = 20 + 250 + 32;

    /** Numbered or plain headline line in a side widget (number column 36 px). */
    public static function rankLine(array $a): float
    {
        return 25.5 + self::lines((string) $a['title'], 264, 15) * 19.5;
    }

    // ------------------------------------------------------------------ main columns

    /** A homepage category block (includes/partials/home/section.php) with $n stories; null type = unknown. */
    public static function homeSection(string $type, array $items): float
    {
        $n = count($items);
        $head = 31 + 16 + 48;                              // heading, its space, the gap after the block
        return $head + match ($type) {
            'lead'  => max(410, 20 + array_sum(array_map(static fn (array $a): float => 26 + self::lines((string) $a['title'], 380, 17) * 22.1, array_slice($items, 1)))),
            'pair'  => 360,                                // two halves side by side: lead picture + three rows
            'list'  => array_sum(array_map(static fn (array $a): float => 30 + self::lines((string) $a['title'], 804, 17) * 22.1, $items)),
            default => ($n > 0 ? 260 : 0) + ($n > 3 ? 90 : 0),   // grid3: three pictured tiles, then a text row
        };
    }

    /** "More Beats" (includes/partials/home/beats.php): beats three per row, each a picture story and headlines. */
    public static function beats(array $secs): float
    {
        $rows = (int) ceil(count($secs) / 3);
        $tallest = 0.0;
        foreach ($secs as $s) {
            $tallest = max($tallest, 160 + max(0, count($s['items']) - 1) * 62);
        }
        return 31 + 16 + 48 + $rows * ($tallest + 32);
    }

    /** Archive card (includes/partials/_card.php): headline, standfirst, byline, share row beside a picture. */
    public static function card(array $a): float
    {
        return 66 + max(131, self::lines((string) $a['title'], 540, 18) * 23.4 + 8 + 45 + 26 + 48);
    }

    /** An article body (HTML): its text at about 18 px / 1.7 in a 760 px column, plus its pictures and embeds. */
    public static function body(string $html): float
    {
        $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
        $paras = max(1, preg_match_all('#<(p|h2|h3|li|blockquote)\b#i', $html));
        $media = preg_match_all('#<(img|iframe|video|figure)\b#i', $html);
        return mb_strlen($text) / 84 * 30.6 + $paras * 18 + $media * 380;
    }
}
