<?php

declare(strict_types=1);

defined('APP_ROOT') || exit;   // a page fragment: only included by admin pages (after includes/guard.php)

/**
 * Bulk selection for admin lists (App\Bulk + bulk.js + bulk-api.php).
 *
 *   $bulk = bulk_resource('articles');                       // null when the user may not use bulk actions here
 *   $states = bulk_states($bulk, $rowIds);                    // id => state tokens (what each action applies to)
 *   <th class="bulk-cell"><?= bulk_check_all() ?></th>        // header: select the page
 *   <td class="bulk-cell"><?= bulk_check($bulk, $id, $states, $label) ?></td>
 *   <?= bulk_toolbar($bulk, $filters, $total) ?>             // toolbar + configuration, once per page
 */

use App\Bulk\Registry;
use App\Bulk\Resource;

function bulk_resource(string $key): ?Resource
{
    return Registry::get($key);
}

/** @param list<int> $ids @return array<int,list<string>> */
function bulk_states(?Resource $r, array $ids): array
{
    if ($r === null || $ids === []) {
        return [];
    }
    $out = [];
    foreach ($r->load($ids) as $id => $row) {
        $out[$id] = $r->states($row);
    }
    return $out;
}

function bulk_check_all(string $label = 'Select every row on this page'): string
{
    return '<input type="checkbox" class="bulk-all" aria-label="' . e($label) . '" title="' . e($label) . '">';
}

/** @param array<int,list<string>> $states */
function bulk_check(?Resource $r, int $id, array $states, string $label): string
{
    if ($r === null || !isset($states[$id])) {
        return '';
    }
    return '<input type="checkbox" class="bulk-check" value="' . $id . '" data-states="' . e(implode(' ', $states[$id])) . '" aria-label="Select ' . e($label) . '">';
}

/**
 * Toolbar placeholder and configuration. $filters are the list filters that define "all matching" (the server
 * validates them again); $total is the number of records matching them.
 */
function bulk_toolbar(?Resource $r, array $filters, int $total): string
{
    if ($r === null) {
        return '';
    }
    $actions = [];
    foreach ($r->actions() as $k => $a) {
        $params = [];
        foreach ($a['params'] ?? [] as $pk => $p) {
            $params[] = ['name' => $pk, 'type' => $p['type'], 'label' => $p['label'] ?? $pk, 'required' => !empty($p['required']), 'hint' => $p['hint'] ?? '',
                'min' => $p['min'] ?? null, 'max' => $p['max'] ?? null,
                'options' => isset($p['options']) ? array_map(static fn ($v, $l) => [(string) $v, (string) $l], array_keys($p['options']), array_values($p['options'])) : null];
        }
        $actions[] = ['key' => $k, 'label' => $a['label'], 'icon' => $a['icon'] ?? 'fa-check', 'group' => $a['group'] ?? 'other', 'when' => array_values($a['when'] ?? []),
            'danger' => !empty($a['danger']), 'typed' => !empty($a['typed']), 'confirm' => $a['confirm'] ?? null, 'params' => $params];
    }
    $filters = array_filter(array_map(static fn ($v) => is_scalar($v) ? (string) $v : '', $filters), static fn ($v) => $v !== '');
    ksort($filters);
    [$one, $many] = $r->nouns();
    $cfg = ['resource' => $r->key(), 'api' => 'bulk-api.php', 'csrf' => csrf_token(), 'filters' => (object) $filters,
        'sig' => md5(json_encode($filters)), 'total' => $total, 'one' => $one, 'many' => $many, 'actions' => $actions, 'max' => App\Bulk\Jobs::MAX_ITEMS];
    static $js = false;
    $script = $js ? '' : '<script src="bulk.js?v=' . filemtime(dirname(__DIR__) . '/bulk.js') . '" defer></script>';
    $js = true;
    return '<div class="bulk-bar" data-bulk-bar hidden role="region" aria-label="Bulk actions"></div>'
        . '<script type="application/json" data-bulk-config>' . json_encode($cfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . '</script>' . $script;
}
