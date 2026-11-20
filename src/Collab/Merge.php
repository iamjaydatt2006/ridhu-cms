<?php

declare(strict_types=1);

namespace App\Collab;

/**
 * Three-way merge of two edits of the same story version (optimistic concurrency, see App\Collab\Save).
 *
 * base   = the version both people started from (its revision snapshot)
 * mine   = what the person saving now submitted
 * theirs = the version saved in the meantime by someone else
 *
 * Fields: a field changed on one side only takes that side; changed on both sides to different values is a conflict.
 * Story text: split into top-level blocks (paragraphs, headings, figures, lists, embeds) and merged block by block
 * (diff3): edits to different paragraphs combine; edits to the same paragraph (or insertions at the same place) are
 * a conflict that a person resolves. Nothing is ever dropped silently.
 *
 * Also: block + word level differences between two versions, as safe HTML (<ins>/<del> on escaped text).
 */
final class Merge
{
    /** Cells of one LCS table above which the diff falls back to "all removed, all added" (memory guard). */
    private const LCS_MAX = 250_000;

    /* ------------------------------------------------------------------ blocks */

    /** @return list<string> top-level HTML blocks of a story text */
    public static function blocks(string $html): array
    {
        $html = trim($html);
        if ($html === '') {
            return [];
        }
        $doc = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?><div id="rcroot">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $root = $doc->getElementById('rcroot');
        if ($root === null) {
            return [$html];
        }
        $out = [];
        $loose = '';
        foreach (iterator_to_array($root->childNodes) as $n) {
            if ($n instanceof \DOMElement) {
                if (trim($loose) !== '') {
                    $out[] = '<p>' . trim($loose) . '</p>';
                }
                $loose = '';
                $out[] = (string) $doc->saveHTML($n);
            } elseif ($n instanceof \DOMText) {
                $loose .= htmlspecialchars($n->nodeValue ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
            } elseif ($n instanceof \DOMComment) {
                continue;
            }
        }
        if (trim($loose) !== '') {
            $out[] = '<p>' . trim($loose) . '</p>';
        }
        return $out;
    }

    /** Plain text of a block (for comparing, excerpts and paragraph anchors). */
    public static function text(string $block): string
    {
        $t = preg_replace('/<img\b[^>]*\balt="([^"]*)"[^>]*>/i', ' [image: $1] ', $block) ?? $block;
        $t = preg_replace('/<(iframe|video|audio|oembed)\b[^>]*>/i', ' [embed] ', $t) ?? $t;
        $t = html_entity_decode(strip_tags(str_replace(['</p>', '<br>', '<br/>', '<br />', '</li>'], ["\n", "\n", "\n", "\n", "\n"], $t)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim((string) preg_replace('/[ \t\x{00A0}]+/u', ' ', $t));
    }

    /** Stable key of a paragraph (comment anchors): its normalised text. */
    public static function anchorKey(string $text): string
    {
        return sha1(mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $text))));
    }

    /* ------------------------------------------------------------------ LCS / hunks */

    /**
     * Matched index pairs of the longest common subsequence.
     * @param list<string> $a @param list<string> $b
     * @return list<array{0:int,1:int}>
     */
    public static function lcs(array $a, array $b): array
    {
        $n = count($a);
        $m = count($b);
        $pre = 0;
        while ($pre < $n && $pre < $m && $a[$pre] === $b[$pre]) {
            $pre++;
        }
        $suf = 0;
        while ($suf < $n - $pre && $suf < $m - $pre && $a[$n - 1 - $suf] === $b[$m - 1 - $suf]) {
            $suf++;
        }
        $pairs = [];
        for ($i = 0; $i < $pre; $i++) {
            $pairs[] = [$i, $i];
        }
        $a2 = array_slice($a, $pre, $n - $pre - $suf);
        $b2 = array_slice($b, $pre, $m - $pre - $suf);
        $n2 = count($a2);
        $m2 = count($b2);
        if ($n2 > 0 && $m2 > 0 && $n2 * $m2 <= self::LCS_MAX) {
            // DP table of suffix LCS lengths, one row per $a2 element
            $L = array_fill(0, $n2 + 1, array_fill(0, $m2 + 1, 0));
            for ($i = $n2 - 1; $i >= 0; $i--) {
                $row = &$L[$i];
                $next = $L[$i + 1];
                for ($j = $m2 - 1; $j >= 0; $j--) {
                    $row[$j] = $a2[$i] === $b2[$j] ? $next[$j + 1] + 1 : max($next[$j], $row[$j + 1]);
                }
                unset($row);
            }
            $i = 0;
            $j = 0;
            while ($i < $n2 && $j < $m2) {
                if ($a2[$i] === $b2[$j]) {
                    $pairs[] = [$i + $pre, $j + $pre];
                    $i++;
                    $j++;
                } elseif ($L[$i + 1][$j] >= $L[$i][$j + 1]) {
                    $i++;
                } else {
                    $j++;
                }
            }
        }
        for ($k = 0; $k < $suf; $k++) {
            $pairs[] = [$n - $suf + $k, $m - $suf + $k];
        }
        return $pairs;
    }

    /**
     * Changed regions between base and one side: [baseStart, baseEnd, sideStart, sideEnd] (half-open ranges).
     * @return list<array{0:int,1:int,2:int,3:int}>
     */
    public static function hunks(array $base, array $side): array
    {
        $out = [];
        $bi = 0;
        $si = 0;
        foreach (array_merge(self::lcs($base, $side), [[count($base), count($side)]]) as [$bp, $sp]) {
            if ($bp > $bi || $sp > $si) {
                $out[] = [$bi, $bp, $si, $sp];
            }
            $bi = $bp + 1;
            $si = $sp + 1;
        }
        return $out;
    }

    private static function overlaps(int $s1, int $e1, int $s2, int $e2): bool
    {
        $empty1 = $s1 === $e1;
        $empty2 = $s2 === $e2;
        if ($empty1 && $empty2) {
            return $s1 === $s2;                      // two insertions at the same place
        }
        if ($empty1) {
            return $s2 < $s1 && $s1 < $e2;           // insertion strictly inside a change
        }
        if ($empty2) {
            return $s1 < $s2 && $s2 < $e1;
        }
        return $s2 < $e1 && $s1 < $e2;
    }

    /**
     * diff3 of block lists.
     * @param list<string> $base @param list<string> $mine @param list<string> $theirs
     * @return list<string|array{base:list<string>,mine:list<string>,theirs:list<string>}> merged blocks and conflicts
     */
    public static function diff3(array $base, array $mine, array $theirs): array
    {
        $all = [];
        foreach (self::hunks($base, $mine) as $h) {
            $all[] = ['a', ...$h];
        }
        foreach (self::hunks($base, $theirs) as $h) {
            $all[] = ['b', ...$h];
        }
        usort($all, static fn (array $x, array $y): int => [$x[1], $x[2] - $x[1] > 0 ? 1 : 0, $x[0]] <=> [$y[1], $y[2] - $y[1] > 0 ? 1 : 0, $y[0]]);
        $groups = [];
        foreach ($all as $h) {
            $g = count($groups) - 1;
            if ($g >= 0 && self::overlaps($groups[$g]['s'], $groups[$g]['e'], $h[1], $h[2])) {
                $groups[$g]['h'][] = $h;
                $groups[$g]['e'] = max($groups[$g]['e'], $h[2]);
                $groups[$g]['s'] = min($groups[$g]['s'], $h[1]);
            } else {
                $groups[] = ['s' => $h[1], 'e' => $h[2], 'h' => [$h]];
            }
        }
        $out = [];
        $cursor = 0;
        foreach ($groups as $g) {
            for (; $cursor < $g['s']; $cursor++) {
                $out[] = $base[$cursor];
            }
            $sides = array_unique(array_column($g['h'], 0));
            if (count($sides) === 1) {
                [$side, , , $ss, $se] = $g['h'][0];
                foreach (array_slice($side === 'a' ? $mine : $theirs, $ss, $se - $ss) as $blk) {
                    $out[] = $blk;
                }
            } else {
                $va = self::applySide($base, $mine, $g, 'a');
                $vb = self::applySide($base, $theirs, $g, 'b');
                if ($va === $vb) {
                    foreach ($va as $blk) {
                        $out[] = $blk;                // both made the same change
                    }
                } else {
                    $out[] = ['base' => array_slice($base, $g['s'], $g['e'] - $g['s']), 'mine' => $va, 'theirs' => $vb];
                }
            }
            $cursor = max($cursor, $g['e']);
        }
        for (; $cursor < count($base); $cursor++) {
            $out[] = $base[$cursor];
        }
        return $out;
    }

    /** One side's version of the base range of a conflict group. @return list<string> */
    private static function applySide(array $base, array $side, array $g, string $tag): array
    {
        $out = [];
        $pos = $g['s'];
        foreach ($g['h'] as [$t, $bs, $be, $ss, $se]) {
            if ($t !== $tag) {
                continue;
            }
            for (; $pos < $bs; $pos++) {
                $out[] = $base[$pos];
            }
            foreach (array_slice($side, $ss, $se - $ss) as $blk) {
                $out[] = $blk;
            }
            $pos = max($pos, $be);
        }
        for (; $pos < $g['e']; $pos++) {
            $out[] = $base[$pos];
        }
        return $out;
    }

    /* ------------------------------------------------------------------ story merge */

    /**
     * Merge two edits of a story.
     * @param array<string,string> $base   snapshot both started from (Revisions::FIELDS)
     * @param array<string,string> $mine   submitted snapshot
     * @param array<string,string> $theirs current snapshot
     * @return array{clean:bool,merged:array<string,string>,state:array<string,mixed>}
     *         merged = the result when clean; state = what a person needs to resolve the conflicts
     */
    public static function article(array $base, array $mine, array $theirs): array
    {
        $merged = $theirs;
        $conflicts = [];
        $content = null;
        foreach (Revisions::MERGE_FIELDS as $f) {
            $b = (string) ($base[$f] ?? '');
            $m = (string) ($mine[$f] ?? '');
            $t = (string) ($theirs[$f] ?? '');
            if ($f === 'content') {
                if ($m === $b || $m === $t) {
                    $merged[$f] = $t;
                    continue;
                }
                if ($t === $b) {
                    $merged[$f] = $m;
                    continue;
                }
                $content = self::diff3(self::blocks($b), self::blocks($m), self::blocks($t));
                $hasConflict = false;
                foreach ($content as $c) {
                    if (is_array($c)) {
                        $hasConflict = true;
                        break;
                    }
                }
                if (!$hasConflict) {
                    $merged[$f] = implode("\n", $content);
                    $content = null;
                }
                continue;
            }
            if ($m === $b || $m === $t) {
                $merged[$f] = $t;
            } elseif ($t === $b) {
                $merged[$f] = $m;
            } else {
                $conflicts[] = ['field' => $f, 'base' => $b, 'mine' => $m, 'theirs' => $t];
                $merged[$f] = $t;
            }
        }
        $chunks = 0;
        if ($content !== null) {
            foreach ($content as $c) {
                $chunks += is_array($c) ? 1 : 0;
            }
        }
        return [
            'clean'  => $conflicts === [] && $content === null,
            'merged' => $merged,
            'state'  => ['fields' => $conflicts, 'content' => $content, 'merged' => $merged, 'chunks' => $chunks],
        ];
    }

    /**
     * Apply a person's choices to a stored merge state.
     * @param array<string,mixed> $state from article()
     * @param array<string,string> $choices "f:title" / "c:3" => mine | theirs | both (both: text blocks only)
     * @return array<string,string> resolved snapshot
     */
    public static function resolve(array $state, array $choices): array
    {
        $out = (array) $state['merged'];
        foreach ((array) $state['fields'] as $c) {
            $pick = $choices['f:' . $c['field']] ?? 'theirs';
            $out[$c['field']] = $pick === 'mine' ? (string) $c['mine'] : (string) $c['theirs'];
        }
        if (is_array($state['content'] ?? null)) {
            $blocks = [];
            $k = 0;
            foreach ($state['content'] as $c) {
                if (!is_array($c)) {
                    $blocks[] = (string) $c;
                    continue;
                }
                $pick = $choices['c:' . $k] ?? 'theirs';
                $k++;
                $use = match ($pick) {
                    'mine' => (array) $c['mine'],
                    'both' => array_merge((array) $c['mine'], (array) $c['theirs']),
                    default => (array) $c['theirs'],
                };
                foreach ($use as $b) {
                    $blocks[] = (string) $b;
                }
            }
            $out['content'] = implode("\n", $blocks);
        }
        return $out;
    }

    /* ------------------------------------------------------------------ differences for people */

    /** @return list<string> words and the spaces between them */
    private static function words(string $s): array
    {
        return preg_split('/(\s+)/u', $s, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /** Word-level difference of two plain texts as safe HTML. */
    public static function wordDiff(string $old, string $new): string
    {
        $a = self::words($old);
        $b = self::words($new);
        if (count($a) * count($b) > self::LCS_MAX) {
            return '<del>' . e($old) . '</del> <ins>' . e($new) . '</ins>';
        }
        $out = '';
        $ai = 0;
        $bi = 0;
        foreach (array_merge(self::lcs($a, $b), [[count($a), count($b)]]) as [$ap, $bp]) {
            if ($ap > $ai) {
                $out .= '<del>' . e(implode('', array_slice($a, $ai, $ap - $ai))) . '</del>';
            }
            if ($bp > $bi) {
                $out .= '<ins>' . e(implode('', array_slice($b, $bi, $bp - $bi))) . '</ins>';
            }
            if ($ap < count($a)) {
                $out .= e($a[$ap]);
            }
            $ai = $ap + 1;
            $bi = $bp + 1;
        }
        return $out;
    }

    /**
     * Difference of two story texts, block by block (unchanged paragraphs are kept, long unchanged runs are folded).
     * @return array{html:string,added:int,removed:int,changed:bool}
     */
    public static function textDiff(string $oldHtml, string $newHtml): array
    {
        $a = array_map([self::class, 'text'], self::blocks($oldHtml));
        $b = array_map([self::class, 'text'], self::blocks($newHtml));
        $parts = [];
        $added = 0;
        $removed = 0;
        $ai = 0;
        $bi = 0;
        $same = [];
        $flush = static function () use (&$same, &$parts): void {
            if ($same === []) {
                return;
            }
            if (count($same) > 3) {
                $parts[] = '<p class="rv-same">' . e($same[0]) . '</p>';
                $parts[] = '<p class="rv-fold">' . (count($same) - 2) . ' unchanged paragraphs</p>';
                $parts[] = '<p class="rv-same">' . e($same[count($same) - 1]) . '</p>';
            } else {
                foreach ($same as $s) {
                    $parts[] = '<p class="rv-same">' . e($s) . '</p>';
                }
            }
            $same = [];
        };
        foreach (array_merge(self::lcs($a, $b), [[count($a), count($b)]]) as [$ap, $bp]) {
            $old = array_slice($a, $ai, $ap - $ai);
            $new = array_slice($b, $bi, $bp - $bi);
            if ($old !== [] || $new !== []) {
                $flush();
            }
            $pairs = min(count($old), count($new));
            for ($k = 0; $k < $pairs; $k++) {               // a paragraph replaced by another: show the words that changed
                $parts[] = '<p class="rv-mod">' . self::wordDiff($old[$k], $new[$k]) . '</p>';
            }
            for ($k = $pairs; $k < count($old); $k++) {
                $parts[] = '<p class="rv-del"><del>' . e($old[$k]) . '</del></p>';
            }
            for ($k = $pairs; $k < count($new); $k++) {
                $parts[] = '<p class="rv-ins"><ins>' . e($new[$k]) . '</ins></p>';
            }
            [$ad, $rm] = self::countPair($old, $new);
            $added += $ad;
            $removed += $rm;
            if ($ap < count($a)) {
                $same[] = $a[$ap];
            }
            $ai = $ap + 1;
            $bi = $bp + 1;
        }
        $flush();
        return ['html' => implode('', $parts), 'added' => $added, 'removed' => $removed, 'changed' => $a !== $b];
    }

    /**
     * Words added and removed between two story texts: paragraphs are matched first, then the words inside each
     * replaced paragraph, so a one-word fix in a long story counts as one word.
     * @return array{0:int,1:int}
     */
    public static function wordCounts(string $oldHtml, string $newHtml): array
    {
        $a = array_map([self::class, 'text'], self::blocks($oldHtml));
        $b = array_map([self::class, 'text'], self::blocks($newHtml));
        $added = 0;
        $removed = 0;
        $ai = 0;
        $bi = 0;
        foreach (array_merge(self::lcs($a, $b), [[count($a), count($b)]]) as [$ap, $bp]) {
            [$ad, $rm] = self::countPair(array_slice($a, $ai, $ap - $ai), array_slice($b, $bi, $bp - $bi));
            $added += $ad;
            $removed += $rm;
            $ai = $ap + 1;
            $bi = $bp + 1;
        }
        return [$added, $removed];
    }

    /** @param list<string> $old @param list<string> $new paragraphs replaced by others @return array{0:int,1:int} */
    private static function countPair(array $old, array $new): array
    {
        $wa = preg_split('/\s+/u', implode(' ', $old), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $wb = preg_split('/\s+/u', implode(' ', $new), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($wa === [] || $wb === []) {
            return [count($wb), count($wa)];
        }
        if (count($wa) * count($wb) > self::LCS_MAX) {      // very long rewrite: compare word counts per word
            $ca = array_count_values($wa);
            $cb = array_count_values($wb);
            $add = 0;
            $rem = 0;
            foreach ($cb as $w => $n) {
                $add += max(0, $n - ($ca[$w] ?? 0));
            }
            foreach ($ca as $w => $n) {
                $rem += max(0, $n - ($cb[$w] ?? 0));
            }
            return [$add, $rem];
        }
        $common = count(self::lcs($wa, $wb));
        return [count($wb) - $common, count($wa) - $common];
    }
}
