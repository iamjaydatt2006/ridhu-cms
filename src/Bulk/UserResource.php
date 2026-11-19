<?php

declare(strict_types=1);

namespace App\Bulk;

use App\Ads;
use App\Auth;
use App\Database;
use App\SitemapStore;
use App\Users;

/** Staff accounts (administrators only): activate, suspend, change role. Never the signed-in account itself. */
final class UserResource extends Resource
{
    private const ROLES = ['admin' => 'Administrator', 'editor' => 'Editor', 'reporter' => 'Reporter', 'author' => 'Author'];

    public function key(): string { return 'users'; }
    public function nouns(): array { return ['user', 'users']; }
    protected function table(): string { return 'users'; }

    public function allowed(): bool { return Auth::isAdmin(); }

    public function actions(): array
    {
        return [
            'activate' => ['label' => 'Activate', 'icon' => 'fa-user-check', 'group' => 'status', 'when' => ['suspended']],
            'suspend'  => ['label' => 'Suspend', 'icon' => 'fa-user-slash', 'group' => 'status', 'when' => ['active'], 'danger' => true,
                'confirm' => 'Suspend the selected accounts? They can no longer sign in. Their stories stay on the site. Your own account is never changed.'],
            'role'     => ['label' => 'Change Role', 'icon' => 'fa-user-shield', 'group' => 'edit',
                'params' => ['role' => ['type' => 'select', 'label' => 'New role', 'required' => true, 'options' => self::ROLES]],
                'confirm' => 'Change the role of the selected accounts? Their permissions change immediately.'],
            'export'   => ['label' => 'Export (CSV)', 'icon' => 'fa-file-csv', 'group' => 'export'],
        ];
    }

    public function filterSql(array $filters): array
    {
        [$where, $p] = Users::filter(mb_substr(trim((string) ($filters['q'] ?? '')), 0, 100), (string) ($filters['role'] ?? ''));
        return [substr($where, strlen('WHERE ')), $p];
    }

    public function load(array $ids): array
    {
        return self::byId("SELECT t.id, t.name, t.email, t.username, t.role, t.designation, t.status, t.last_login, t.created_at,
                (SELECT COUNT(*) FROM articles a WHERE a.author_id = t.id) AS article_count
            FROM users t WHERE t.id IN {in} AND t.role IN ('admin','editor','reporter','author')", $ids);
    }

    public function states(array $row): array
    {
        return [(string) $row['status'], (string) $row['role']];
    }

    public function title(array $row): string
    {
        return (string) $row['name'] . ' (@' . (string) $row['username'] . ')';
    }

    public function apply(array $row, string $action, array $params, int $seq): string
    {
        $id = (int) $row['id'];
        if (!Auth::isAdmin()) {
            throw new \RuntimeException('only administrators manage accounts.');
        }
        if ($id === (int) Auth::id()) {
            throw new Skip('your own account is never changed by a bulk action.');
        }
        Database::scalar('SELECT id FROM users WHERE id = :id FOR UPDATE', [':id' => $id]);
        $lastAdmin = static fn (): bool => $row['role'] === 'admin' && (int) Database::scalar("SELECT COUNT(*) FROM users WHERE role = 'admin' AND status = 'active' AND id <> :id", [':id' => $id]) === 0;
        switch ($action) {
            case 'activate':
            case 'suspend':
                if ($action === 'suspend' && $lastAdmin()) {
                    throw new \RuntimeException('kept: the last active administrator cannot be suspended.');
                }
                Database::execute('UPDATE users SET status = :s WHERE id = :id', [':s' => $action === 'activate' ? 'active' : 'suspended', ':id' => $id]);
                SitemapStore::dirty(['author']);
                return '';
            case 'role':
                $role = (string) $params['role'];
                if ($row['role'] === $role) {
                    throw new Skip('already ' . strtolower(self::ROLES[$role]) . '.');
                }
                if ($lastAdmin()) {
                    throw new \RuntimeException('kept: the last active administrator keeps the administrator role.');
                }
                Database::execute('UPDATE users SET role = :r WHERE id = :id', [':r' => $role, ':id' => $id]);
                return 'was ' . strtolower(self::ROLES[$row['role']] ?? (string) $row['role']);
        }
        throw new \RuntimeException('unknown action.');
    }

    public function exportColumns(): array
    {
        return ['ID', 'Name', 'Username', 'Email', 'Role', 'Designation', 'Status', 'Stories', 'Last sign-in', 'Created'];
    }

    public function exportRow(array $row): array
    {
        return [(int) $row['id'], (string) $row['name'], (string) $row['username'], (string) $row['email'], (string) $row['role'], (string) ($row['designation'] ?? ''),
            (string) $row['status'], (int) $row['article_count'], (string) ($row['last_login'] ?? ''), (string) ($row['created_at'] ?? '')];
    }
}
