<?php

declare(strict_types=1);

namespace App\Update;

/**
 * Semantic versions (https://semver.org): MAJOR.MINOR.PATCH with an optional pre-release (1.3.0-beta.2).
 * Comparison follows the specification, never string order: 1.10.0 > 1.9.0, 1.3.0 > 1.3.0-rc.1 > 1.3.0-beta.2.
 */
final class Version
{
    private const RE = '/^v?(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(?:-([0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*))?(?:\+[0-9A-Za-z.-]+)?$/';

    /** @return array{0:int,1:int,2:int,3:list<string>}|null [major, minor, patch, pre-release identifiers] */
    public static function parse(string $v): ?array
    {
        if (!preg_match(self::RE, trim($v), $m)) {
            return null;
        }
        return [(int) $m[1], (int) $m[2], (int) $m[3], isset($m[4]) && $m[4] !== '' ? explode('.', $m[4]) : []];
    }

    public static function valid(string $v): bool
    {
        return self::parse($v) !== null;
    }

    /** "1.3.0" from "v1.3.0" (null when not a version). */
    public static function normalise(string $v): ?string
    {
        $p = self::parse($v);
        return $p === null ? null : $p[0] . '.' . $p[1] . '.' . $p[2] . ($p[3] !== [] ? '-' . implode('.', $p[3]) : '');
    }

    /** -1, 0 or 1. Unparseable versions sort below every valid one. */
    public static function compare(string $a, string $b): int
    {
        $x = self::parse($a);
        $y = self::parse($b);
        if ($x === null || $y === null) {
            return $x === $y ? 0 : ($x === null ? -1 : 1);
        }
        for ($i = 0; $i < 3; $i++) {
            if ($x[$i] !== $y[$i]) {
                return $x[$i] <=> $y[$i];
            }
        }
        // a pre-release is lower than the release itself
        if ($x[3] === [] || $y[3] === []) {
            return $x[3] === $y[3] ? 0 : ($x[3] === [] ? 1 : -1);
        }
        $n = max(count($x[3]), count($y[3]));
        for ($i = 0; $i < $n; $i++) {
            if (!isset($x[3][$i])) { return -1; }
            if (!isset($y[3][$i])) { return 1; }
            $p = $x[3][$i];
            $q = $y[3][$i];
            $pn = ctype_digit($p);
            $qn = ctype_digit($q);
            if ($pn && $qn) {
                if ((int) $p !== (int) $q) { return (int) $p <=> (int) $q; }
            } elseif ($pn !== $qn) {
                return $pn ? -1 : 1;                       // numeric identifiers sort below alphanumeric ones
            } elseif ($p !== $q) {
                return strcmp($p, $q) < 0 ? -1 : 1;
            }
        }
        return 0;
    }

    public static function isPrerelease(string $v): bool
    {
        $p = self::parse($v);
        return $p !== null && $p[3] !== [];
    }

    /** 'major', 'minor', 'patch', 'prerelease' or 'none' (b is not newer than a). */
    public static function kind(string $from, string $to): string
    {
        if (self::compare($to, $from) <= 0) {
            return 'none';
        }
        $a = self::parse($from);
        $b = self::parse($to);
        if ($a === null || $b === null) {
            return 'none';
        }
        return $b[0] !== $a[0] ? 'major' : ($b[1] !== $a[1] ? 'minor' : ($b[2] !== $a[2] ? 'patch' : 'prerelease'));
    }

    /**
     * Does $v satisfy a constraint list such as ">=1.1.0 <2.0.0" (space-separated, operators >= > <= < = ^ ~)?
     * '' or '*' accepts everything.
     */
    public static function satisfies(string $v, string $constraint): bool
    {
        $constraint = trim($constraint);
        if ($constraint === '' || $constraint === '*') {
            return true;
        }
        foreach (preg_split('/\s+/', $constraint) ?: [] as $c) {
            if (!preg_match('/^(>=|<=|>|<|=|\^|~)?\s*(v?\d[\w.+-]*)$/', $c, $m)) {
                return false;
            }
            $op = $m[1] !== '' ? $m[1] : '=';
            $t = $m[2];
            $cmp = self::compare($v, $t);
            $p = self::parse($t);
            if ($p === null) {
                return false;
            }
            $ok = match ($op) {
                '>=' => $cmp >= 0, '>' => $cmp > 0, '<=' => $cmp <= 0, '<' => $cmp < 0, '=' => $cmp === 0,
                '^' => $cmp >= 0 && self::compare($v, ($p[0] + 1) . '.0.0-0') < 0,
                '~' => $cmp >= 0 && self::compare($v, $p[0] . '.' . ($p[1] + 1) . '.0-0') < 0,
            };
            if (!$ok) {
                return false;
            }
        }
        return true;
    }
}
