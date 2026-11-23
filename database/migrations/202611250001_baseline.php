<?php

declare(strict_types=1);

/*
 * Baseline. Every schema change up to Ridhu CMS 1.2 is a flag-guarded step of App\Upgrade (it runs before the
 * migrations on every installation), so this first migration changes nothing: it records the point from which
 * versioned migrations take over.
 */
return [
    'description' => 'Baseline: the schema of Ridhu CMS 1.2 (App\\Upgrade steps)',
    'up' => static function (): void {
    },
];
