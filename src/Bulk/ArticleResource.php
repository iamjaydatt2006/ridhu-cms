<?php

declare(strict_types=1);

namespace App\Bulk;

use App\Articles;
use App\Auth;
use App\Cache;
use App\Database;
use App\IndexNow;
use App\SitemapStore;
use App\Tags;
use App\Workflow;

/**
 * Bulk actions for All News. Status changes go through App\Workflow (the same rules, history and side effects as the
 * editor); trash is a workflow status, permanent deletion uses Articles::delete() and is offered only in the Trash.
 */
final class ArticleResource extends Resource
{
    private const LIVE = ['published', 'scheduled', 'archived'];
    private const NOT_TRASH = ['draft', 'pending', 'approved', 'scheduled', 'published', 'archived', 'rejected'];

    public function key(): string { return 'articles'; }
    public function nouns(): array { return ['article', 'articles']; }
    protected function table(): string { return 'articles'; }
    protected function alias(): string { return 'a'; }

    public function allowed(): bool
    {
        return Auth::check();                                  // every staff role works with stories; records are filtered per user
    }

    private function contributor(): bool
    {
        return Auth::isContributor();
    }

    public function actions(): array
    {
        $pub = Auth::can('publish');
        $a = [];
        if ($pub) {
            $a['publish'] = ['label' => 'Publish', 'icon' => 'fa-globe', 'group' => 'status', 'when' => ['draft', 'pending', 'approved', 'rejected', 'scheduled'],
                'confirm' => 'Publish the selected stories now? They appear on the site immediately. Push notifications are not sent for bulk publishing.'];
            $a['unpublish'] = ['label' => 'Unpublish', 'icon' => 'fa-eye-slash', 'group' => 'status', 'when' => ['published', 'scheduled'],
                'confirm' => 'Take the selected stories off the site? They go back to draft.'];
        }
        $a['draft'] = ['label' => 'Move to Draft', 'icon' => 'fa-file-pen', 'group' => 'status', 'when' => ['pending', 'approved', 'rejected', 'archived']];
        if ($pub) {
            $a['schedule'] = ['label' => 'Schedule', 'icon' => 'fa-clock', 'group' => 'status', 'when' => ['draft', 'pending', 'approved', 'rejected', 'scheduled'],
                'params' => [
                    'at' => ['type' => 'datetime', 'label' => 'Publish date and time', 'required' => true],
                    'every' => ['type' => 'number', 'label' => 'Space them out by (minutes)', 'min' => 0, 'max' => 1440, 'hint' => '0 = all at the same time; otherwise in the order shown'],
                ]];
        }
        $a['trash'] = ['label' => 'Move to Trash', 'icon' => 'fa-trash', 'group' => 'trash', 'when' => self::NOT_TRASH, 'danger' => true,
            'confirm' => 'Move the selected stories to the Trash? They leave the site and can be restored from the Trash.'];
        if ($pub) {
            $a['restore'] = ['label' => 'Restore', 'icon' => 'fa-rotate-left', 'group' => 'trash', 'when' => ['trash'],
                'confirm' => 'Restore the selected stories from the Trash? They come back as drafts.'];
        }
        $a['delete'] = ['label' => 'Delete Permanently', 'icon' => 'fa-trash-can', 'group' => 'trash', 'when' => ['trash'], 'danger' => true, 'typed' => true,
            'confirm' => 'Delete the selected stories permanently? This cannot be undone: the stories, their category links and their history are removed. Published addresses answer “410 Gone”.'];
        $a['category'] = ['label' => 'Change Category', 'icon' => 'fa-folder-tree', 'group' => 'edit', 'when' => self::NOT_TRASH,
            'params' => ['category_id' => ['type' => 'select', 'label' => 'Main category', 'required' => true, 'options' => $this->categoryOptions()]]];
        if ($pub && !$this->contributor()) {
            $a['author'] = ['label' => 'Change Author', 'icon' => 'fa-user-pen', 'group' => 'edit', 'when' => self::NOT_TRASH,
                'params' => ['author_id' => ['type' => 'select', 'label' => 'Author', 'required' => true, 'options' => $this->authorOptions()]]];
        }
        $a['tags_add'] = ['label' => 'Add Tags', 'icon' => 'fa-tag', 'group' => 'edit', 'when' => self::NOT_TRASH,
            'params' => ['tags' => ['type' => 'text', 'label' => 'Tags (comma separated)', 'required' => true, 'max' => 500]]];
        $a['tags_remove'] = ['label' => 'Remove Tags', 'icon' => 'fa-tags', 'group' => 'edit', 'when' => ['tagged'],
            'params' => ['tags' => ['type' => 'text', 'label' => 'Tags to remove (comma separated)', 'required' => true, 'max' => 500]]];
        if ($pub) {
            $a['feature'] = ['label' => 'Feature', 'icon' => 'fa-star', 'group' => 'flags', 'when' => ['unfeatured']];
            $a['unfeature'] = ['label' => 'Unfeature', 'icon' => 'fa-star-half-stroke', 'group' => 'flags', 'when' => ['featured']];
        }
        $a['comments_on'] = ['label' => 'Enable Comments', 'icon' => 'fa-comment', 'group' => 'flags', 'when' => ['comments-closed']];
        $a['comments_off'] = ['label' => 'Disable Comments', 'icon' => 'fa-comment-slash', 'group' => 'flags', 'when' => ['comments-open']];
        $a['export'] = ['label' => 'Export (CSV)', 'icon' => 'fa-file-csv', 'group' => 'export'];
        return $a;
    }

    /** @return array<string,string> */
    private function categoryOptions(): array
    {
        $out = [];
        foreach (Database::select('SELECT id, name, parent_id FROM categories ORDER BY position, name') as $c) {
            $out[(string) $c['id']] = ($c['parent_id'] ? '— ' : '') . (string) $c['name'];
        }
        return $out;
    }

    /** @return array<string,string> */
    private function authorOptions(): array
    {
        $out = [];
        foreach (Database::select("SELECT id, name, role FROM users WHERE status = 'active' AND role IN ('admin','editor','reporter','author') ORDER BY name") as $u) {
            $out[(string) $u['id']] = (string) $u['name'] . ' (' . $u['role'] . ')';
        }
        return $out;
    }

    public function filterSql(array $filters): array
    {
        $status = (string) ($filters['status'] ?? '');
        if (!array_key_exists($status, Workflow::STATUSES)) {
            $status = '';
        }
        $q = mb_substr(trim((string) ($filters['q'] ?? '')), 0, 200);
        [$where, $params] = Articles::adminFilter($status, $q, $this->contributor() ? (int) Auth::id() : 0);
        return [substr($where, strlen('WHERE ')), $params];
    }

    public function stateCounts(array $filters, int $sample = 2000): array
    {
        [$where, $p] = $this->filterSql($filters);
        $out = [];
        foreach (Database::select("SELECT a.status, COUNT(*) n, SUM(a.is_featured = 1) f, SUM(a.comments_closed = 1) cc, SUM(COALESCE(a.meta_keywords, '') <> '') tg FROM articles a WHERE $where GROUP BY a.status", $p) as $r) {
            $n = (int) $r['n'];
            $out[(string) $r['status']] = $n;
            if ($r['status'] === 'trash') {
                continue;
            }
            $out['featured'] = ($out['featured'] ?? 0) + (int) $r['f'];
            $out['unfeatured'] = ($out['unfeatured'] ?? 0) + $n - (int) $r['f'];
            $out['comments-closed'] = ($out['comments-closed'] ?? 0) + (int) $r['cc'];
            $out['comments-open'] = ($out['comments-open'] ?? 0) + $n - (int) $r['cc'];
            $out['tagged'] = ($out['tagged'] ?? 0) + (int) $r['tg'];
        }
        return $out;
    }

    public function load(array $ids): array
    {
        $own = $this->contributor() ? ' AND ' . \App\Collab\Access::memberSql((int) Auth::id()) : '';
        return self::byId("SELECT a.id, a.title, a.slug, a.status, a.author_id, a.category_id, a.is_featured, a.comments_closed, a.meta_keywords,
                a.published_at, a.created_at, a.views, a.comment_count, c.name AS category_name, u.name AS author_name
            FROM articles a LEFT JOIN categories c ON c.id = a.category_id LEFT JOIN users u ON u.id = a.author_id
            WHERE a.id IN {in}$own", $ids);
    }

    public function states(array $row): array
    {
        if ($row['status'] === 'trash') {
            return ['trash'];                                  // in the Trash only restore, delete and export apply
        }
        $s = [(string) $row['status'], (int) $row['is_featured'] === 1 ? 'featured' : 'unfeatured', (int) $row['comments_closed'] === 1 ? 'comments-closed' : 'comments-open'];
        if (trim((string) ($row['meta_keywords'] ?? '')) !== '') { $s[] = 'tagged'; }
        return $s;
    }

    public function title(array $row): string
    {
        return '“' . mb_strimwidth((string) $row['title'], 0, 70, '…') . '”';
    }

    public function prepare(string $action, array $params): void
    {
        if ($action === 'schedule') {
            $t = Workflow::parseLocal((string) $params['at']);
            if ($t === null || $t <= time() + 60) {
                throw new \InvalidArgumentException('Choose a publish date and time at least a minute in the future.');
            }
        }
        if (in_array($action, ['tags_add', 'tags_remove'], true) && Tags::parse((string) $params['tags']) === []) {
            throw new \InvalidArgumentException('Enter at least one tag.');
        }
    }

    private function owner(array $row): bool
    {
        return (int) $row['author_id'] === (int) Auth::id() || \App\Collab\Access::isMember((int) $row['id']);
    }

    /** May change the story's fields (not its status): its author or an editor; a live story needs the publish right. */
    private function mayEdit(array $row): void
    {
        if (!$this->owner($row) && !Auth::can('verify') && !Auth::can('publish')) {
            throw new \RuntimeException('you may only change your own stories.');
        }
        if (in_array($row['status'], self::LIVE, true) && !Auth::can('publish')) {
            throw new \RuntimeException('changing a published or scheduled story needs the “Publish directly” right.');
        }
    }

    /** Actions that change fields tracked in the revision history (they raise the story's version). */
    private const TRACKED = ['category', 'author', 'tags_add', 'tags_remove', 'feature', 'unfeature'];

    public function apply(array $row, string $action, array $params, int $seq): string
    {
        if (!in_array($action, self::TRACKED, true)) {
            return $this->applyInner($row, $action, $params, $seq);
        }
        // a bulk edit is a new version like any save, so an editor who has the story open merges with it on save
        $id = (int) $row['id'];
        $before = \App\Collab\Revisions::snapshot($id);
        $msg = $this->applyInner($row, $action, $params, $seq);
        if ($action === 'author') {
            \App\Collab\Credits::replacePrimary($id, (int) $row['author_id'], (int) $params['author_id']);
        }
        \App\Collab\Revisions::commit($id, $before, 'bulk', null, 'Bulk action: ' . $action . ' (' . $msg . ')');
        return $msg;
    }

    private function applyInner(array $row, string $action, array $params, int $seq): string
    {
        $id = (int) $row['id'];
        $wf = static function (string $a, array $ctx = []) use ($id): string {
            Workflow::$batch = true;
            try {
                return Workflow::apply($id, $a, $ctx);
            } finally {
                Workflow::$batch = false;
            }
        };
        switch ($action) {
            case 'publish':
            case 'unpublish':
            case 'trash':
            case 'restore':
                $this->lockRow($id);
                $wf($action);
                return '';
            case 'draft':
                $this->lockRow($id);
                $wf(in_array($row['status'], ['archived', 'rejected'], true) && Workflow::can('restore', (string) $row['status'], $this->owner($row)) ? 'restore' : 'save_draft');
                return '';
            case 'schedule':
                $this->lockRow($id);
                $at = (int) Workflow::parseLocal((string) $params['at']) + max(0, $seq - 1) * 60 * (int) ($params['every'] ?? 0);
                $wf('schedule', ['published_at' => date('Y-m-d H:i:s', $at)]);
                return 'scheduled for ' . date('M j, Y H:i', $at);
            case 'delete':
                $this->lockRow($id);
                if ((string) Database::scalar('SELECT status FROM articles WHERE id = :id', [':id' => $id]) !== 'trash') {
                    throw new Skip('only stories in the Trash can be deleted permanently.');
                }
                if (!$this->owner($row) && !Auth::can('publish')) {
                    throw new \RuntimeException('you may not delete this story.');
                }
                Database::execute('DELETE FROM article_tag WHERE article_id = :id', [':id' => $id]);
                Articles::delete($id);
                return 'deleted permanently';
            case 'category':
                $this->mayEdit($row);
                $cat = (int) $params['category_id'];
                if ((int) $row['category_id'] === $cat) {
                    throw new Skip('already in this category.');
                }
                $extras = array_values(array_diff(Articles::additionalCategoryIds($id), [$cat]));
                Database::execute('UPDATE articles SET category_id = :c WHERE id = :id', [':c' => $cat, ':id' => $id]);
                Articles::setCategories($id, $extras, $cat);
                return 'moved from ' . ($row['category_name'] ?? '?');
            case 'author':
                if (!Auth::can('publish') || $this->contributor()) {
                    throw new \RuntimeException('you may not change authors.');
                }
                $uid = (int) $params['author_id'];
                if ((int) $row['author_id'] === $uid) {
                    throw new Skip('already by this author.');
                }
                if ((int) Database::scalar("SELECT COUNT(*) FROM users WHERE id = :u AND status = 'active' AND role IN ('admin','editor','reporter','author')", [':u' => $uid]) === 0) {
                    throw new \RuntimeException('the chosen author is not an active staff member.');
                }
                Database::execute('UPDATE articles SET author_id = :u WHERE id = :id', [':u' => $uid, ':id' => $id]);
                SitemapStore::dirtyArticle($id);
                return 'was by ' . ($row['author_name'] ?? '?');
            case 'tags_add':
            case 'tags_remove':
                $this->mayEdit($row);
                $current = Tags::parse((string) ($row['meta_keywords'] ?? ''));
                $given = Tags::parse((string) $params['tags']);
                $lower = array_map('mb_strtolower', $current);
                if ($action === 'tags_add') {
                    $add = array_values(array_filter($given, static fn ($t) => !in_array(mb_strtolower($t), $lower, true)));
                    if ($add === []) { throw new Skip('already has these tags.'); }
                    $next = array_merge($current, $add);
                    $note = 'added ' . implode(', ', $add);
                } else {
                    $drop = array_map('mb_strtolower', $given);
                    $next = array_values(array_filter($current, static fn ($t) => !in_array(mb_strtolower($t), $drop, true)));
                    if (count($next) === count($current)) { throw new Skip('has none of these tags.'); }
                    $note = 'removed ' . (count($current) - count($next));
                }
                $csv = implode(', ', $next);
                Database::execute('UPDATE articles SET meta_keywords = :k WHERE id = :id', [':k' => $csv !== '' ? $csv : null, ':id' => $id]);
                Tags::sync($id, $csv);
                SitemapStore::dirtyArticle($id);
                return $note;
            case 'feature':
            case 'unfeature':
                if (!Auth::can('publish')) {
                    throw new \RuntimeException('featuring stories needs the “Publish directly” right.');
                }
                Database::execute('UPDATE articles SET is_featured = :f WHERE id = :id', [':f' => $action === 'feature' ? 1 : 0, ':id' => $id]);
                return '';
            case 'comments_on':
            case 'comments_off':
                $this->mayEdit($row);
                Database::execute('UPDATE articles SET comments_closed = :c WHERE id = :id', [':c' => $action === 'comments_off' ? 1 : 0, ':id' => $id]);
                return '';
        }
        throw new \RuntimeException('unknown action.');
    }

    /** Lock the story's row for this transaction: two jobs (or an editor) changing it at once are serialised. */
    private function lockRow(int $id): void
    {
        Database::scalar('SELECT id FROM articles WHERE id = :id FOR UPDATE', [':id' => $id]);
    }

    public function finish(string $action, int $ok, int $jobId): void
    {
        Cache::forget('home_data_v1');
        if (in_array($action, ['category', 'tags_add', 'tags_remove', 'author', 'delete'], true)) {
            SitemapStore::dirty(['category', 'tag', 'author']);
        }
        if ($action === 'publish' && $ok > 0 && IndexNow::enabled()) {
            // one IndexNow request for the whole batch instead of one per story
            $urls = [];
            foreach (array_chunk(Jobs::okIds($jobId), 500) as $chunk) {
                foreach (Database::select("SELECT slug, type FROM articles WHERE status = 'published' AND published_at <= NOW() AND id IN " . self::inList($chunk)) as $r) {
                    $urls[] = article_url((string) $r['slug'], (string) $r['type']);
                }
            }
            foreach (array_chunk($urls, 1000) as $u) {
                try { IndexNow::submit($u); } catch (\Throwable $e) { error_log('[bulk] IndexNow: ' . $e->getMessage()); }
            }
        }
    }

    public function exportColumns(): array
    {
        return ['ID', 'Title', 'Status', 'Category', 'Author', 'Tags', 'Featured', 'Comments', 'Views', 'Published', 'Created', 'URL'];
    }

    public function exportRow(array $row): array
    {
        return [(int) $row['id'], (string) $row['title'], Workflow::STATUSES[$row['status']] ?? (string) $row['status'], (string) ($row['category_name'] ?? ''),
            (string) ($row['author_name'] ?? ''), (string) ($row['meta_keywords'] ?? ''), (int) $row['is_featured'] === 1 ? 'yes' : 'no',
            (int) $row['comments_closed'] === 1 ? 'closed (' . (int) $row['comment_count'] . ')' : 'open (' . (int) $row['comment_count'] . ')', (int) $row['views'],
            (string) ($row['published_at'] ?? ''), (string) ($row['created_at'] ?? ''), article_url((string) $row['slug'])];
    }
}
