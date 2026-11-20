<?php

declare(strict_types=1);

namespace App\Bulk;

use App\Auth;
use App\LiveBlogs;
use App\Workflow;

/**
 * Live blogs (News → Live Blogs): change the coverage state (go live, pause, end), move to the Trash, export.
 * State changes go through LiveBlogs::setState (records the end time, tells readers' pages); the Trash goes through
 * the editorial workflow like any story.
 */
final class LiveBlogResource extends Resource
{
    public function key(): string { return 'live_blogs'; }
    public function nouns(): array { return ['live blog', 'live blogs']; }
    protected function table(): string { return 'articles'; }
    protected function alias(): string { return 'a'; }
    protected function from(): string { return 'articles a LEFT JOIN live_blogs l ON l.article_id = a.id'; }

    public function allowed(): bool
    {
        return Auth::can('live');
    }

    public function actions(): array
    {
        $a = [];
        if (Auth::can('live_publish')) {
            $a['live'] = ['label' => 'Go Live', 'icon' => 'fa-tower-broadcast', 'group' => 'state', 'when' => ['scheduled', 'paused', 'completed'],
                'confirm' => 'Set the selected live blogs to Live? Readers see the LIVE label (on published live blogs).'];
            $a['pause'] = ['label' => 'Pause', 'icon' => 'fa-pause', 'group' => 'state', 'when' => ['live']];
            $a['end'] = ['label' => 'End Coverage', 'icon' => 'fa-flag-checkered', 'group' => 'state', 'when' => ['live', 'paused', 'scheduled'],
                'confirm' => 'End coverage of the selected live blogs? The end time is recorded and readers see “Coverage ended”. You can reopen them later.'];
        }
        $a['trash'] = ['label' => 'Move to Trash', 'icon' => 'fa-trash', 'group' => 'trash', 'danger' => true,
            'confirm' => 'Move the selected live blogs to the Trash? They leave the site and can be restored from All News → Trash.'];
        $a['export'] = ['label' => 'Export (CSV)', 'icon' => 'fa-file-csv', 'group' => 'export'];
        return $a;
    }

    public function filterSql(array $filters): array
    {
        return LiveBlogs::adminWhere($filters);
    }

    public function load(array $ids): array
    {
        $rows = self::byId(
            "SELECT a.id, a.title, a.slug, a.status, a.author_id, a.created_at, COALESCE(l.state, 'upcoming') AS state, l.team,
                    CASE WHEN a.status IN ('draft','pending','approved','rejected') THEN 'draft'
                         WHEN a.status = 'archived' OR l.state = 'ended' THEN 'completed'
                         WHEN a.status = 'scheduled' OR COALESCE(l.state, 'upcoming') = 'upcoming' THEN 'scheduled'
                         ELSE l.state END AS list_status,
                    (SELECT COUNT(*) FROM live_updates x WHERE x.article_id = a.id AND x.status = 'published') AS published_n
               FROM articles a LEFT JOIN live_blogs l ON l.article_id = a.id
              WHERE a.type = 'live_blog' AND a.status <> 'trash' AND a.id IN {in}",
            $ids
        );
        if (Auth::isContributor()) {
            $me = (int) Auth::id();
            $rows = array_filter($rows, static fn (array $r): bool => (int) $r['author_id'] === $me || in_array($me, array_map('intval', explode(',', (string) $r['team'])), true));
        }
        return $rows;
    }

    public function states(array $row): array
    {
        return [(string) $row['list_status']];
    }

    public function title(array $row): string
    {
        return '“' . (string) $row['title'] . '”';
    }

    public function transactional(string $action): bool
    {
        return false;                                   // setState and the workflow use their own transactions
    }

    public function apply(array $row, string $action, array $params, int $seq): string
    {
        $id = (int) $row['id'];
        if (in_array($action, ['live', 'pause', 'end'], true)) {
            if (!Auth::can('live_publish')) {
                throw new \RuntimeException('changing the coverage state needs the “Publish live updates” permission.');
            }
            $state = ['live' => 'live', 'pause' => 'paused', 'end' => 'ended'][$action];
            $err = LiveBlogs::setState($id, $state, (int) Auth::id());
            if ($err !== '') {
                throw new \RuntimeException($err);
            }
            return '';
        }
        if ($action === 'trash') {
            if ((int) $row['author_id'] !== (int) Auth::id() && !Auth::can('publish')) {
                throw new \RuntimeException('you may only move your own live blogs to the Trash.');
            }
            Workflow::$batch = true;
            try {
                Workflow::apply($id, 'trash');
            } finally {
                Workflow::$batch = false;
            }
            return '';
        }
        throw new \RuntimeException('unknown action.');
    }

    public function exportColumns(): array
    {
        return ['ID', 'Title', 'Status', 'Coverage', 'Published updates', 'Created', 'URL'];
    }

    public function exportRow(array $row): array
    {
        return [(int) $row['id'], (string) $row['title'], (string) $row['status'], LiveBlogs::LIST_STATUSES[(string) $row['list_status']] ?? '',
                (int) $row['published_n'], (string) $row['created_at'], article_url((string) $row['slug'])];
    }
}
