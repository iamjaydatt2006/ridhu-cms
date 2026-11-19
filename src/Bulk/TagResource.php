<?php

declare(strict_types=1);

namespace App\Bulk;

use App\Auth;
use App\Categories;
use App\Database;
use App\SitemapStore;
use App\Tags;

/** Tags: merge into one, delete (removed from every story's Tags field, through App\Tags). */
final class TagResource extends Resource
{
    public function key(): string { return 'tags'; }
    public function nouns(): array { return ['tag', 'tags']; }
    protected function table(): string { return 'tags'; }

    public function allowed(): bool { return Auth::can('tags'); }

    public function actions(): array
    {
        return [
            'merge'  => ['label' => 'Merge Into…', 'icon' => 'fa-code-merge', 'group' => 'edit',
                'params' => ['into' => ['type' => 'text', 'label' => 'Merge into tag (existing or new name)', 'required' => true, 'max' => 100]],
                'confirm' => 'Merge the selected tags into one? Every story using them gets the new tag instead, and the old tag pages redirect to it.'],
            'delete' => ['label' => 'Delete', 'icon' => 'fa-trash-can', 'group' => 'trash', 'danger' => true, 'typed' => true,
                'confirm' => 'Delete the selected tags permanently? They are removed from the Tags field of every story using them. This cannot be undone.'],
            'export' => ['label' => 'Export (CSV)', 'icon' => 'fa-file-csv', 'group' => 'export'],
        ];
    }

    public function prepare(string $action, array $params): void
    {
        if ($action === 'merge' && Tags::parse((string) $params['into']) === []) {
            throw new \InvalidArgumentException('Enter the name of the tag to merge into.');
        }
    }

    public function filterSql(array $filters): array
    {
        [$where, $p] = Tags::searchWhere(mb_substr((string) ($filters['q'] ?? ''), 0, 100));
        return [$where === '' ? '1 = 1' : '(' . substr($where, strlen('WHERE ')) . ')', $p];
    }

    public function load(array $ids): array
    {
        return self::byId('SELECT t.id, t.name, t.slug, (SELECT COUNT(*) FROM article_tag x WHERE x.tag_id = t.id) AS posts FROM tags t WHERE t.id IN {in}', $ids);
    }

    public function states(array $row): array
    {
        return [(int) $row['posts'] > 0 ? 'used' : 'unused'];
    }

    public function title(array $row): string
    {
        return '#' . (string) $row['name'];
    }

    public function apply(array $row, string $action, array $params, int $seq): string
    {
        $id = (int) $row['id'];
        if ($action === 'delete') {
            Tags::delete($id);
            return 'deleted (' . (int) $row['posts'] . ' stories updated)';
        }
        if ($action === 'merge') {
            $into = Tags::parse((string) $params['into'])[0];
            if (mb_strtolower((string) $row['name']) === mb_strtolower($into) && slugify($into) === (string) $row['slug']) {
                throw new Skip('this is the tag being merged into.');
            }
            if (Tags::rename($id, $into) === 0) {
                throw new \RuntimeException('the tag could not be merged.');
            }
            return 'merged into #' . $into;
        }
        throw new \RuntimeException('unknown action.');
    }

    public function finish(string $action, int $ok, int $jobId): void
    {
        SitemapStore::dirty(['tag']);
        foreach (glob(APP_ROOT . '/storage/cache/*.cache') ?: [] as $f) {
            if (!str_starts_with(basename($f), 'api_rl_')) { @unlink($f); }
        }
    }

    public function exportColumns(): array
    {
        return ['ID', 'Name', 'Slug', 'Stories', 'URL'];
    }

    public function exportRow(array $row): array
    {
        return [(int) $row['id'], (string) $row['name'], (string) $row['slug'], (int) $row['posts'], base_url('tag/' . rawurlencode((string) $row['slug']))];
    }
}
