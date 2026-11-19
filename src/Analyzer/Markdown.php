<?php

declare(strict_types=1);

namespace App\Analyzer;

/**
 * Small, safe Markdown → HTML converter for the analyzer (CommonMark subset): ATX headings, paragraphs,
 * ordered and unordered lists, blockquotes, fenced code, images, links, bold, italic, inline code, rules.
 * All text is escaped first; only http(s), root-relative and #anchor URLs survive, so the output can
 * never carry script. The result is analysed, not published.
 */
final class Markdown
{
    public static function toHtml(string $md): string
    {
        $lines = preg_split('/\r\n|\r|\n/', $md) ?: [];
        $out = [];
        $para = [];
        $list = null;   // 'ul' | 'ol'
        $inCode = false;
        $code = [];
        $flushPara = static function () use (&$para, &$out): void {
            if ($para !== []) { $out[] = '<p>' . self::inline(implode(' ', $para)) . '</p>'; $para = []; }
        };
        $closeList = static function () use (&$list, &$out): void {
            if ($list !== null) { $out[] = '</' . $list . '>'; $list = null; }
        };
        foreach ($lines as $line) {
            if (preg_match('/^\s*(```|~~~)/', $line)) {
                if ($inCode) { $out[] = '<pre><code>' . htmlspecialchars(implode("\n", $code), ENT_QUOTES) . '</code></pre>'; $code = []; $inCode = false; }
                else { $flushPara(); $closeList(); $inCode = true; }
                continue;
            }
            if ($inCode) { $code[] = $line; continue; }
            if (trim($line) === '') { $flushPara(); $closeList(); continue; }
            if (preg_match('/^(#{1,6})\s+(.+?)\s*#*\s*$/', $line, $m)) {
                $flushPara(); $closeList();
                $out[] = '<h' . strlen($m[1]) . '>' . self::inline($m[2]) . '</h' . strlen($m[1]) . '>';
                continue;
            }
            if (preg_match('/^\s*([-*_])(\s*\1){2,}\s*$/', $line)) { $flushPara(); $closeList(); $out[] = '<hr>'; continue; }
            if (preg_match('/^\s*>\s?(.*)$/', $line, $m)) { $flushPara(); $closeList(); $out[] = '<blockquote><p>' . self::inline($m[1]) . '</p></blockquote>'; continue; }
            if (preg_match('/^\s*([-*+]|\d+[.)])\s+(.+)$/', $line, $m)) {
                $flushPara();
                $type = ctype_digit(rtrim($m[1], '.)')) ? 'ol' : 'ul';
                if ($list !== $type) { $closeList(); $out[] = '<' . $type . '>'; $list = $type; }
                $out[] = '<li>' . self::inline($m[2]) . '</li>';
                continue;
            }
            $closeList();
            $para[] = trim($line);
        }
        if ($inCode) { $out[] = '<pre><code>' . htmlspecialchars(implode("\n", $code), ENT_QUOTES) . '</code></pre>'; }
        $flushPara();
        $closeList();
        return implode("\n", $out);
    }

    private static function url(string $u): string
    {
        $u = trim(html_entity_decode($u, ENT_QUOTES));
        return preg_match('#^(https?://|/|\#)#i', $u) ? htmlspecialchars($u, ENT_QUOTES) : '#';
    }

    private static function inline(string $s): string
    {
        $s = htmlspecialchars($s, ENT_QUOTES);
        $codes = [];
        $s = (string) preg_replace_callback('/`([^`]+)`/', static function ($m) use (&$codes) { $codes[] = '<code>' . $m[1] . '</code>'; return "\x01" . (count($codes) - 1) . "\x01"; }, $s);
        $s = (string) preg_replace_callback('/!\[([^\]]*)\]\(\s*([^)\s]+)(?:\s+&quot;([^&]*)&quot;)?\s*\)/', static fn ($m) =>
            '<img src="' . self::url($m[2]) . '" alt="' . $m[1] . '"' . (($m[3] ?? '') !== '' ? ' title="' . $m[3] . '"' : '') . '>', $s);
        $s = (string) preg_replace_callback('/\[([^\]]+)\]\(\s*([^)\s]+)(?:\s+&quot;([^&]*)&quot;)?\s*\)/', static fn ($m) =>
            '<a href="' . self::url($m[2]) . '"' . (($m[3] ?? '') !== '' ? ' title="' . $m[3] . '"' : '') . '>' . $m[1] . '</a>', $s);
        $s = (string) preg_replace('/(\*\*|__)(?=\S)(.+?)(?<=\S)\1/', '<strong>$2</strong>', $s);
        $s = (string) preg_replace('/(?<![*\w])([*_])(?=\S)(.+?)(?<=\S)\1(?![*\w])/', '<em>$2</em>', $s);
        return (string) preg_replace_callback("/\x01(\d+)\x01/", static fn ($m) => $codes[(int) $m[1]], $s);
    }
}
