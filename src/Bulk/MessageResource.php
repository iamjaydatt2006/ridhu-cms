<?php

declare(strict_types=1);

namespace App\Bulk;

use App\Ads;
use App\Auth;
use App\Database;
use App\SitemapStore;
use App\Users;

/** Contact-form messages: mark read / unread, delete. */
final class MessageResource extends Resource
{
    public function key(): string { return 'messages'; }
    public function nouns(): array { return ['message', 'messages']; }
    protected function table(): string { return 'contact_messages'; }

    public function allowed(): bool { return Auth::can('messages'); }

    public function actions(): array
    {
        return [
            'read'   => ['label' => 'Mark as Read', 'icon' => 'fa-envelope-open', 'group' => 'status', 'when' => ['unread']],
            'unread' => ['label' => 'Mark as Unread', 'icon' => 'fa-envelope', 'group' => 'status', 'when' => ['read']],
            'delete' => ['label' => 'Delete', 'icon' => 'fa-trash-can', 'group' => 'trash', 'danger' => true, 'typed' => true,
                'confirm' => 'Delete the selected messages permanently? This cannot be undone.'],
            'export' => ['label' => 'Export (CSV)', 'icon' => 'fa-file-csv', 'group' => 'export'],
        ];
    }

    public function filterSql(array $filters): array
    {
        // the same filter and search as the Messages list (App\ContactMessages), so "every matching message" is exactly what the list shows
        $w = ['1 = 1'];
        $p = [];
        $st = (string) ($filters['status'] ?? '');
        if ($st === 'unread') { $w[] = 't.is_read = 0'; }
        if ($st === 'read') { $w[] = 't.is_read = 1'; }
        $q = trim(mb_substr((string) ($filters['q'] ?? ''), 0, 100));
        if ($q !== '') {
            $like = '%' . addcslashes($q, '\\%_') . '%';
            $w[] = '(t.name LIKE :bq1 OR t.email LIKE :bq2 OR t.subject LIKE :bq3 OR t.body LIKE :bq4)';
            $p = [':bq1' => $like, ':bq2' => $like, ':bq3' => $like, ':bq4' => $like];
        }
        return [implode(' AND ', $w), $p];
    }

    public function load(array $ids): array
    {
        return self::byId('SELECT t.id, t.name, t.email, t.subject, t.body, t.is_read, t.ip, t.created_at FROM contact_messages t WHERE t.id IN {in}', $ids);
    }

    public function states(array $row): array
    {
        return [(int) $row['is_read'] === 1 ? 'read' : 'unread'];
    }

    public function title(array $row): string
    {
        return 'Message #' . (int) $row['id'] . ' from ' . (string) $row['name'];
    }

    public function apply(array $row, string $action, array $params, int $seq): string
    {
        $id = (int) $row['id'];
        switch ($action) {
            case 'read':
            case 'unread':
                Database::execute('UPDATE contact_messages SET is_read = :r WHERE id = :id', [':r' => $action === 'read' ? 1 : 0, ':id' => $id]);
                return '';
            case 'delete':
                Database::execute('DELETE FROM contact_messages WHERE id = :id LIMIT 1', [':id' => $id]);
                return 'deleted';
        }
        throw new \RuntimeException('unknown action.');
    }

    public function exportColumns(): array
    {
        return ['ID', 'Name', 'Email', 'Subject', 'Read', 'IP', 'Received', 'Message'];
    }

    public function exportRow(array $row): array
    {
        return [(int) $row['id'], (string) $row['name'], (string) $row['email'], (string) $row['subject'], (int) $row['is_read'] === 1 ? 'yes' : 'no',
            (string) $row['ip'], (string) $row['created_at'], (string) $row['body']];
    }
}
