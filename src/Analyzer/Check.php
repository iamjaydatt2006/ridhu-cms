<?php

declare(strict_types=1);

namespace App\Analyzer;

/**
 * One analyzer check. Every check says what was checked, what was found, why it matters and how to fix it.
 * weight: 1 minor, 2 normal, 3 important (used by the score). priority: of the fix when the check is not passed.
 */
final class Check
{
    public const CATEGORIES = [
        'keyword'   => ['Keyword optimisation', 15, 'fa-key'],
        'structure' => ['Headings and content structure', 15, 'fa-heading'],
        'geo'       => ['GEO and AI readiness', 15, 'fa-robot'],
        'links'     => ['Internal and external links', 10, 'fa-link'],
        'images'    => ['Image SEO', 10, 'fa-image'],
        'technical' => ['Technical SEO', 15, 'fa-gears'],
        'schema'    => ['Structured data', 15, 'fa-code'],
        'a11y'      => ['Accessibility', 5, 'fa-universal-access'],
    ];

    /**
     * @param array{element?:string,current?:string,recommended?:string,location?:string,fixer?:string,items?:list<string>} $x
     */
    public static function make(string $cat, string $id, string $title, string $status, int $weight, string $priority, string $found, string $why, string $fix = '', array $x = []): array
    {
        return ['cat' => $cat, 'id' => $id, 'title' => $title, 'status' => $status, 'weight' => max(1, min(3, $weight)), 'priority' => $priority,
                'found' => $found, 'why' => $why, 'fix' => $status === 'pass' || $status === 'na' ? '' : $fix,
                'element' => (string) ($x['element'] ?? ''), 'current' => mb_substr((string) ($x['current'] ?? ''), 0, 300),
                'recommended' => mb_substr((string) ($x['recommended'] ?? ''), 0, 300), 'location' => (string) ($x['location'] ?? ''),
                'fixer' => $status === 'pass' || $status === 'na' ? '' : (string) ($x['fixer'] ?? ''), 'items' => array_slice((array) ($x['items'] ?? []), 0, 25)];
    }

    /** pass | warn | fail from a condition chain */
    public static function status(bool $pass, bool $warn = false): string
    {
        return $pass ? 'pass' : ($warn ? 'warn' : 'fail');
    }
}
