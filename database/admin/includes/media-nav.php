<?php
declare(strict_types=1);

defined('APP_ROOT') || exit;   // a page fragment: only included by admin pages (after includes/guard.php)

/**
 * Shared sub-navigation of the media section (Library, Galleries, Trash, Settings).
 * Counts are real: active files and items waiting in the Trash.
 */
function media_tabs(string $active): string
{
    $trash = (int) App\Database::scalar("SELECT COUNT(*) FROM media_trash WHERE status = 'trashed'");
    $tabs = [
        'library'   => ['media.php', 'Library', 'fa-images', (int) App\Database::scalar("SELECT COUNT(*) FROM media WHERE status = 'active'")],
        'galleries' => ['media-galleries.php', 'Galleries', 'fa-table-cells', (int) App\Database::scalar('SELECT COUNT(*) FROM media_galleries')],
        'trash'     => ['media-trash.php', 'Trash', 'fa-trash-can', $trash],
    ];
    if (App\Auth::isAdmin()) {
        $tabs['settings'] = ['media-settings.php', 'Settings & jobs', 'fa-sliders', null];
    }
    $h = '<nav class="tabs ml-tabs" aria-label="Media sections">';
    foreach ($tabs as $k => [$href, $label, $ic, $n]) {
        $on = $k === $active;
        $h .= '<a href="' . e($href) . '"' . ($on ? ' class="on" aria-current="page"' : '') . '><i class="fa-solid ' . e($ic) . '" aria-hidden="true"></i>' . e($label)
            . ($n !== null ? ' <span class="count">' . number_format($n) . '</span>' : '') . '</a>';
    }
    return $h . '</nav>';
}

/** Status badge for an asset's optimisation state. */
function media_opt_pill(string $s, ?string $err = null): string
{
    [$cls, $label] = match ($s) {
        'done'       => ['p-pub', 'Optimised'],
        'pending'    => ['p-pend', 'Queued'],
        'processing' => ['p-sched', 'Processing'],
        'failed'     => ['p-rej', 'Failed'],
        'skipped'    => ['p-draft', 'As uploaded'],
        default      => ['p-draft', 'Not optimised'],
    };
    return '<span class="pill ' . $cls . '"' . ($err ? ' title="' . e($err) . '"' : '') . '>' . $label . '</span>';
}
