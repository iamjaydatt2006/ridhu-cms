<?php

declare(strict_types=1);

namespace App\Bulk;

use App\Auth;
use App\Categories;
use App\Database;
use App\SitemapStore;
use App\Tags;

/** Categories: switch on / off, show in / hide from the menu, delete empty ones. */
final class CategoryResource extends Resource
{
    public function key(): string { return 'categories'; }
    public function nouns(): array { return ['category', 'categories']; }
    protected function table(): string { return 'categories'; }

    public function allowed(): bool { return Auth::can('categories'); }

    public function actions(): array
    {
        return [
            'activate'   => ['label' => 'Activate', 'icon' => 'fa-toggle-on', 'group' => 'status', 'when' => ['inactive']],
            'deactivate' => ['label' => 'Deactivate', 'icon' => 'fa-toggle-off', 'group' => 'status', 'when' => ['active'],
                'confirm' => 'Deactivate the selected categories? Their pages and menu entries are hidden from readers.'],
            'menu_show'  => ['label' => 'Show in Menu', 'icon' => 'fa-bars', 'group' => 'flags', 'when' => ['not-in-menu']],
            'menu_hide'  => ['label' => 'Hide from Menu', 'icon' => 'fa-eye-slash', 'group' => 'flags', 'when' => ['in-menu']],
            'delete'     => ['label' => 'Delete', 'icon' => 'fa-trash-can', 'group' => 'trash', 'when' => ['empty'], 'danger' => true, 'typed' => true,
                'confirm' => 'Delete the selected categories permanently? Only categories without stories or sub-categories are deleted; the others are kept and reported.'],
            'export'     => ['label' => 'Export (CSV)', 'icon' => 'fa-file-csv', 'group' => 'export'],
        ];
    }

    public function filterSql(array $filters): array
    {
        return ['1 = 1', []];                                  // the list has no filters
    }

    public function load(array $ids): array
    {
        return self::byId('SELECT t.*, (SELECT COUNT(*) FROM articles a WHERE a.category_id = t.id) AS article_count,
                (SELECT COUNT(*) FROM categories k WHERE k.parent_id = t.id) AS child_count FROM categories t WHERE t.id IN {in}', $ids);
    }

    public function states(array $row): array
    {
        return [(int) $row['is_active'] === 1 ? 'active' : 'inactive', (int) $row['show_in_menu'] === 1 ? 'in-menu' : 'not-in-menu',
            (int) $row['article_count'] === 0 && (int) $row['child_count'] === 0 ? 'empty' : 'has-stories'];
    }

    public function title(array $row): string
    {
        return '“' . (string) $row['name'] . '”';
    }

    public function apply(array $row, string $action, array $params, int $seq): string
    {
        $id = (int) $row['id'];
        switch ($action) {
            case 'activate':
            case 'deactivate':
                Database::execute('UPDATE categories SET is_active = :v WHERE id = :id', [':v' => $action === 'activate' ? 1 : 0, ':id' => $id]);
                return '';
            case 'menu_show':
            case 'menu_hide':
                Database::execute('UPDATE categories SET show_in_menu = :v WHERE id = :id', [':v' => $action === 'menu_show' ? 1 : 0, ':id' => $id]);
                return '';
            case 'delete':
                if ((int) Database::scalar('SELECT COUNT(*) FROM categories WHERE parent_id = :id', [':id' => $id]) > 0) {
                    throw new \RuntimeException('kept: it has sub-categories.');
                }
                if (!Categories::delete($id)) {
                    throw new \RuntimeException('kept: it still has stories. Move them to another category first.');
                }
                Database::execute('DELETE FROM article_category WHERE category_id = :id', [':id' => $id]);
                return 'deleted';
        }
        throw new \RuntimeException('unknown action.');
    }

    public function finish(string $action, int $ok, int $jobId): void
    {
        SitemapStore::dirty(['category', 'page']);
        \App\Nav::flush();                  // menus follow category status
        foreach (glob(APP_ROOT . '/storage/cache/*.cache') ?: [] as $f) {
            if (!str_starts_with(basename($f), 'api_rl_')) { @unlink($f); }
        }
    }

    public function exportColumns(): array
    {
        return ['ID', 'Name', 'Slug', 'Parent', 'Position', 'Active', 'In menu', 'Stories', 'Description'];
    }

    public function exportRow(array $row): array
    {
        return [(int) $row['id'], (string) $row['name'], (string) $row['slug'], $row['parent_id'] !== null ? (int) $row['parent_id'] : '', (int) $row['position'],
            (int) $row['is_active'] === 1 ? 'yes' : 'no', (int) $row['show_in_menu'] === 1 ? 'yes' : 'no', (int) $row['article_count'], (string) ($row['description'] ?? '')];
    }
}
