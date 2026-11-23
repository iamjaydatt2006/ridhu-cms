<?php

declare(strict_types=1);

namespace App\Update;

/**
 * Release notes (GitHub Markdown) as safe HTML for Admin → Updates. Everything is escaped first; only a small set of
 * constructs becomes markup: headings, paragraphs, bullet and numbered lists, fenced and inline code, bold, italic,
 * and links to http(s) addresses (opened in a new tab, rel="noopener noreferrer nofollow"). Raw HTML in the notes is
 * shown as text, never interpreted.
 */
final class Markdown
{
    public static function render(string $md, int $maxBytes = 60000): string
    {
        $md = str_replace(["\r\n", "\r"], "\n", mb_substr($md, 0, $maxBytes));
        // the notes sit under the page's h2: their top heading level becomes h3, the others follow (no skipped level)
        $top = preg_match_all('/^(#{1,6})\s+\S/m', $md, $hm) ? min(array_map('strlen', $hm[1])) : 1;
        $out = [];
        $para = [];
        $list = null;              // 'ul' | 'ol'
        $code = null;              // lines of an open fenced block
        $flushPara = static function () use (&$para, &$out): void {
            if ($para !== []) { $out[] = '<p>' . implode('<br>', array_map([self::class, 'inline'], $para)) . '</p>'; $para = []; }
        };
        $closeList = static function () use (&$list, &$out): void {
            if ($list !== null) { $out[] = '</' . $list . '>'; $list = null; }
        };
        foreach (explode("\n", $md) as $line) {
            if ($code !== null) {
                if (preg_match('/^\s*```/', $line)) { $out[] = '<pre><code>' . self::esc(implode("\n", $code)) . '</code></pre>'; $code = null; }
                else { $code[] = $line; }
                continue;
            }
            if (preg_match('/^\s*```/', $line)) { $flushPara(); $closeList(); $code = []; continue; }
            if (trim($line) === '') { $flushPara(); $closeList(); continue; }
            if (preg_match('/^(#{1,6})\s+(.+?)\s*#*\s*$/', $line, $m)) {
                $flushPara(); $closeList();
                $lvl = min(6, strlen($m[1]) - $top + 3);
                $out[] = '<h' . $lvl . '>' . self::inline($m[2]) . '</h' . $lvl . '>';
                continue;
            }
            if (preg_match('/^\s*([-*+])\s+(.*)$/', $line, $m) || preg_match('/^\s*(\d+)[.)]\s+(.*)$/', $line, $m)) {
                $flushPara();
                $type = ctype_digit($m[1]) ? 'ol' : 'ul';
                if ($list !== $type) { $closeList(); $out[] = '<' . $type . '>'; $list = $type; }
                $out[] = '<li>' . self::inline($m[2]) . '</li>';
                continue;
            }
            if (preg_match('/^\s*(-{3,}|\*{3,}|_{3,})\s*$/', $line)) { $flushPara(); $closeList(); $out[] = '<hr>'; continue; }
            if ($list !== null && preg_match('/^\s{2,}\S/', $line)) {   // continuation of a list item
                $last = array_pop($out);
                $out[] = substr((string) $last, 0, -5) . ' ' . self::inline(trim($line)) . '</li>';
                continue;
            }
            $closeList();
            $para[] = preg_replace('/^>\s?/', '', $line);
        }
        if ($code !== null) { $out[] = '<pre><code>' . self::esc(implode("\n", $code)) . '</code></pre>'; }
        $flushPara();
        $closeList();
        return implode("\n", $out);
    }

    public static function inline(string $s): string
    {
        $codes = [];
        $s = (string) preg_replace_callback('/`([^`]+)`/', static function (array $m) use (&$codes): string {
            $codes[] = '<code>' . self::esc($m[1]) . '</code>';
            return "\x01" . (count($codes) - 1) . "\x02";
        }, $s);
        $links = [];
        $s = (string) preg_replace_callback('/\[([^\]]{1,300})\]\((https?:\/\/[^\s)]{1,2000})\)/', static function (array $m) use (&$links): string {
            $links[] = '<a href="' . self::esc($m[2]) . '" target="_blank" rel="noopener noreferrer nofollow">' . self::esc($m[1]) . '</a>';
            return "\x03" . (count($links) - 1) . "\x04";
        }, $s);
        $s = (string) preg_replace_callback('/\bhttps?:\/\/[^\s<>"\x01-\x04]+[^\s<>".,;:!?)\]\x01-\x04]/', static function (array $m) use (&$links): string {
            $links[] = '<a href="' . self::esc($m[0]) . '" target="_blank" rel="noopener noreferrer nofollow">' . self::esc($m[0]) . '</a>';
            return "\x03" . (count($links) - 1) . "\x04";
        }, $s);
        $s = self::esc($s);
        $s = (string) preg_replace('/\*\*(.+?)\*\*|__(.+?)__/', '<strong>$1$2</strong>', $s);
        $s = (string) preg_replace('/(?<![\w*])\*(?!\s)(.+?)(?<!\s)\*(?![\w*])|(?<![\w_])_(?!\s)(.+?)(?<!\s)_(?![\w_])/', '<em>$1$2</em>', $s);
        $s = (string) preg_replace_callback('/\x03(\d+)\x04/', static fn (array $m): string => $links[(int) $m[1]] ?? '', $s);
        return (string) preg_replace_callback('/\x01(\d+)\x02/', static fn (array $m): string => $codes[(int) $m[1]] ?? '', $s);
    }

    private static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
