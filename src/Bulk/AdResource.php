<?php

declare(strict_types=1);

namespace App\Bulk;

use App\Ads;
use App\Auth;
use App\Database;
use App\SitemapStore;
use App\Users;

/** Advertisements: switch on / off, delete. */
final class AdResource extends Resource
{
    public function key(): string { return 'ads'; }
    public function nouns(): array { return ['ad', 'ads']; }
    protected function table(): string { return 'advertisements'; }

    public function allowed(): bool { return Auth::can('ads'); }

    public function actions(): array
    {
        return [
            'activate'   => ['label' => 'Activate', 'icon' => 'fa-toggle-on', 'group' => 'status', 'when' => ['off']],
            'deactivate' => ['label' => 'Deactivate', 'icon' => 'fa-toggle-off', 'group' => 'status', 'when' => ['live', 'scheduled', 'expired']],
            'delete'     => ['label' => 'Delete', 'icon' => 'fa-trash-can', 'group' => 'trash', 'danger' => true, 'typed' => true,
                'confirm' => 'Delete the selected ads permanently? Their statistics are lost. This cannot be undone.'],
            'export'     => ['label' => 'Export (CSV)', 'icon' => 'fa-file-csv', 'group' => 'export'],
        ];
    }

    public function filterSql(array $filters): array
    {
        $p = (string) ($filters['placement'] ?? '');
        return in_array($p, Ads::placements(), true) ? ['t.placement = :pl', [':pl' => $p]] : ['1 = 1', []];
    }

    public function load(array $ids): array
    {
        return self::byId('SELECT t.id, t.title, t.placement, t.target_url, t.is_active, t.start_date, t.end_date, t.impressions, t.clicks, t.created_at FROM advertisements t WHERE t.id IN {in}', $ids);
    }

    public function states(array $row): array
    {
        return [Ads::state($row)];
    }

    public function title(array $row): string
    {
        return '“' . (string) $row['title'] . '”';
    }

    public function apply(array $row, string $action, array $params, int $seq): string
    {
        $id = (int) $row['id'];
        switch ($action) {
            case 'activate':
            case 'deactivate':
                $ad = Ads::find($id);
                if ($ad === null) { throw new \RuntimeException('the ad no longer exists.'); }
                $ad['is_active'] = $action === 'activate' ? 1 : 0;
                Ads::update($id, $ad, \App\Auth::id());       // logged in Integrations → Activity logs
                return '';
            case 'delete':
                Ads::delete($id, \App\Auth::id());
                return 'deleted';
        }
        throw new \RuntimeException('unknown action.');
    }

    public function finish(string $action, int $ok, int $jobId): void
    {
        foreach (glob(APP_ROOT . '/storage/cache/*.cache') ?: [] as $f) {
            if (!str_starts_with(basename($f), 'api_rl_')) { @unlink($f); }
        }
    }

    public function exportColumns(): array
    {
        return ['ID', 'Title', 'Placement', 'State', 'Start', 'End', 'Impressions', 'Clicks', 'Target URL'];
    }

    public function exportRow(array $row): array
    {
        return [(int) $row['id'], (string) $row['title'], (string) $row['placement'], Ads::state($row), (string) ($row['start_date'] ?? ''), (string) ($row['end_date'] ?? ''),
            (int) $row['impressions'], (int) $row['clicks'], (string) $row['target_url']];
    }
}
