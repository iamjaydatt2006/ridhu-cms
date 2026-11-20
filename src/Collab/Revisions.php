<?php

declare(strict_types=1);

namespace App\Collab;

use App\Articles;
use App\Auth;
use App\Database;
use App\ArticleKit\Extras;
use App\Html;

/**
 * Revision history of stories.
 *
 * articles.version is the document version. Every saved change (editor save, merge, restore, accepted suggestion,
 * bulk edit) raises it by one and writes one article_revisions row with the full tracked state of the new version
 * (snapshot) plus one article_revision_fields row per changed field with its previous and new value. Nothing is
 * deleted: restoring an old version writes a new version. A save that conflicts with a newer version is kept as a
 * 'conflict' row (no version number) so neither person's work is lost.
 */
final class Revisions
{
    /** tracked field => label */
    public const FIELDS = [
        'title' => 'Headline', 'subtitle' => 'Summary', 'content' => 'Story text', 'slug' => 'URL slug',
        'featured_image' => 'Featured image', 'image_caption' => 'Image caption', 'image_alt' => 'Image alt text', 'image_credit' => 'Image credit',
        'category_id' => 'Main category', 'categories' => 'Other categories', 'author_id' => 'Primary author', 'authors' => 'Byline',
        'meta_title' => 'SEO title', 'meta_desc' => 'Meta description', 'meta_keywords' => 'Tags', 'focus_keyword' => 'Focus keyword',
        'og_title' => 'Social title', 'og_desc' => 'Social description', 'og_image' => 'Social image',
        'twitter_title' => 'X title', 'twitter_desc' => 'X description', 'twitter_image' => 'X image',
        'canonical_url' => 'Canonical URL', 'robots' => 'Indexing', 'schema_type' => 'Structured data type',
        'is_breaking' => 'Breaking', 'is_featured' => 'Featured', 'is_trending' => 'Trending', 'ads_off' => 'No ads',
        'video_url' => 'Video URL', 'source' => 'Source', 'type' => 'Story type', 'published_at' => 'Publish date',
        'kit' => 'Article experience (takeaways, corrections, switches)', 'status' => 'Status',
    ];

    /** Fields a save may change (status changes only through the workflow, never by merging). */
    public const MERGE_FIELDS = [
        'title', 'subtitle', 'content', 'slug', 'featured_image', 'image_caption', 'image_alt', 'image_credit',
        'category_id', 'categories', 'author_id', 'authors', 'meta_title', 'meta_desc', 'meta_keywords', 'focus_keyword',
        'og_title', 'og_desc', 'og_image', 'twitter_title', 'twitter_desc', 'twitter_image', 'canonical_url', 'robots',
        'schema_type', 'is_breaking', 'is_featured', 'is_trending', 'ads_off', 'video_url', 'source', 'type', 'published_at', 'kit',
    ];

    public const KINDS = ['baseline' => 'Before history', 'save' => 'Saved', 'merge' => 'Merged', 'restore' => 'Restored',
        'suggestion' => 'Suggestion accepted', 'bulk' => 'Bulk edit', 'conflict' => 'Conflicting save'];

    /* ------------------------------------------------------------------ snapshots */

    /** @return array<string,string> tracked state of a story as stored now */
    public static function snapshot(int $id): array
    {
        $a = Database::selectOne('SELECT * FROM articles WHERE id = :id', [':id' => $id]);
        if ($a === null) {
            return [];
        }
        $cats = Articles::additionalCategoryIds($id);
        sort($cats);
        $out = [];
        foreach (array_keys(self::FIELDS) as $f) {
            $out[$f] = match ($f) {
                'categories' => implode(',', $cats),
                'authors' => Credits::canonical(Credits::forArticle($id)),
                'kit' => self::kitCanonical(Extras::load($id), Extras::corrections($id, false)),
                default => (string) ($a[$f] ?? ''),
            };
        }
        return self::normalise($out);
    }

    /**
     * The same tracked state built from the editor's validated form (what a save is about to write).
     * @param array<string,mixed> $form article-edit.php form after validation and normalisation
     * @param list<int> $extraCats
     * @param list<array{user_id:int,role:string}> $credits
     * @return array<string,string>
     */
    public static function fromForm(array $form, array $extraCats, array $credits, bool $adsOff, array $kit, array $kitCorrections): array
    {
        $cats = array_values(array_unique(array_map('intval', $extraCats)));
        $cats = array_values(array_filter($cats, static fn (int $c): bool => $c > 0 && $c !== (int) $form['category_id']));
        sort($cats);
        $out = [];
        foreach (array_keys(self::FIELDS) as $f) {
            $out[$f] = match ($f) {
                'categories' => implode(',', $cats),
                'authors' => Credits::canonical($credits),
                'ads_off' => $adsOff ? '1' : '0',
                'kit' => self::kitCanonical($kit, $kitCorrections),
                default => (string) ($form[$f] ?? ''),
            };
        }
        return self::normalise($out);
    }

    /** One spelling per value, so equal states compare equal (NULL = '', flags 0/1, dates to the second). */
    public static function normalise(array $s): array
    {
        foreach (['is_breaking', 'is_featured', 'is_trending', 'ads_off'] as $f) {
            $s[$f] = !empty($s[$f]) && $s[$f] !== '0' ? '1' : '0';
        }
        $s['category_id'] = (string) (int) ($s['category_id'] ?? 0);
        $s['author_id'] = (string) (int) ($s['author_id'] ?? 0);
        $s['robots'] = ($s['robots'] ?? '') === 'noindex' ? 'noindex' : '';
        $s['schema_type'] = in_array($s['schema_type'] ?? '', ['', 'NewsArticle'], true) ? '' : (string) $s['schema_type'];
        $s['published_at'] = ($s['published_at'] ?? '') !== '' && ($t = strtotime((string) $s['published_at'])) ? date('Y-m-d H:i:s', $t) : '';
        foreach ($s as $k => $v) {
            $s[$k] = $k === 'content' ? (string) $v : trim((string) $v);
        }
        return $s;
    }

    /**
     * Article experience data of a story as one comparable value (ids of corrections left out: a correction keeps
     * its meaning when it is stored again under a new id).
     * @param array<string,mixed> $x Extras::load() / fromPost() @param list<array<string,mixed>> $corrections
     */
    public static function kitCanonical(array $x, array $corrections): string
    {
        $settings = (array) ($x['settings'] ?? []);
        ksort($settings);
        $ads = array_values((array) ($x['ads_off'] ?? []));
        sort($ads);
        $cor = array_map(static fn (array $c): array => [
            'kind' => (string) ($c['kind'] ?? 'update'), 'title' => (string) ($c['title'] ?? ''), 'body' => (string) ($c['body'] ?? ''),
            'occurred_at' => ($t = strtotime((string) ($c['occurred_at'] ?? ''))) ? date('Y-m-d H:i', $t) : '',
            'editor_id' => (int) ($c['editor_id'] ?? 0), 'is_visible' => (int) ($c['is_visible'] ?? 0),
        ], $corrections);
        return (string) json_encode([
            'settings' => $settings, 'takeaways' => array_values((array) ($x['takeaways'] ?? [])), 'reviewed' => (bool) ($x['takeaways_reviewed'] ?? true),
            'audio' => (string) ($x['audio_url'] ?? ''), 'ads_off' => $ads, 'corrections' => $cor,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @return array{0:array<string,mixed>,1:list<array<string,mixed>>} kit data from kitCanonical() for Extras::save */
    public static function kitFromCanonical(string $v): array
    {
        $d = json_decode($v, true);
        if (!is_array($d)) {
            return [['settings' => [], 'takeaways' => [], 'takeaways_reviewed' => true, 'audio_url' => '', 'ads_off' => []], []];
        }
        $cor = array_map(static fn (array $c): array => ['id' => 0, 'kind' => (string) $c['kind'], 'title' => (string) $c['title'], 'body' => (string) $c['body'],
            'occurred_at' => ($t = strtotime((string) $c['occurred_at'])) ? date('Y-m-d H:i:s', $t) : date('Y-m-d H:i:s'), 'editor_id' => (int) $c['editor_id'], 'is_visible' => (int) $c['is_visible']],
            array_values(array_filter((array) ($d['corrections'] ?? []), 'is_array')));
        return [['settings' => (array) ($d['settings'] ?? []), 'takeaways' => array_values(array_map('strval', (array) ($d['takeaways'] ?? []))),
            'takeaways_reviewed' => (bool) ($d['reviewed'] ?? true), 'audio_url' => (string) ($d['audio'] ?? ''), 'ads_off' => array_values(array_map('strval', (array) ($d['ads_off'] ?? [])))], $cor];
    }

    /** @return list<string> fields whose value differs */
    public static function changed(array $a, array $b, ?array $only = null): array
    {
        $out = [];
        foreach ($only ?? array_keys(self::FIELDS) as $f) {
            if ((string) ($a[$f] ?? '') !== (string) ($b[$f] ?? '')) {
                $out[] = $f;
            }
        }
        return $out;
    }

    /* ------------------------------------------------------------------ writing */

    public static function version(int $id, bool $lock = false): int
    {
        return (int) Database::scalar('SELECT version FROM articles WHERE id = :id' . ($lock ? ' FOR UPDATE' : ''), [':id' => $id]);
    }

    /** The first revision of a story that had none: its state before the first tracked change. */
    private static function ensureBaseline(int $id, array $before, int $version): void
    {
        if ((int) Database::scalar('SELECT COUNT(*) FROM article_revisions WHERE article_id = :a AND version IS NOT NULL', [':a' => $id]) > 0) {
            return;
        }
        Database::execute(
            "INSERT INTO article_revisions (article_id, version, kind, user_id, user_name, note, changed_fields, snapshot, created_at)
             VALUES (:a, :v, 'baseline', NULL, '', 'State before revision history started', '', :s, NOW())",
            [':a' => $id, ':v' => $version, ':s' => self::encode($before)]
        );
    }

    /**
     * Record the change a write made (call after the write, inside the same transaction).
     * Raises articles.version and stores the revision; returns the new version, or null when nothing tracked changed.
     * @param array<string,string> $before snapshot() taken before the write
     */
    public static function commit(int $id, array $before, string $kind = 'save', ?int $baseVersion = null, string $note = '', ?int $userId = null): ?int
    {
        $after = self::snapshot($id);
        $changed = self::changed($before, $after);
        $first = (int) Database::scalar('SELECT COUNT(*) FROM article_revisions WHERE article_id = :a AND version IS NOT NULL', [':a' => $id]) === 0;
        if ($changed === [] && !$first && $kind !== 'restore') {
            return null;
        }
        if ($changed === [] && $first) {
            $cur = self::version($id);
            self::ensureBaseline($id, $after, $cur);   // a story's first save without changes still gets its history started
            return null;
        }
        $cur = self::version($id, true);
        self::ensureBaseline($id, $before, $cur);
        $new = $cur + 1;
        Database::execute('UPDATE articles SET version = :v WHERE id = :id', [':v' => $new, ':id' => $id]);
        $uid = $userId ?? (Auth::id() ?: null);
        $name = $uid ? (string) (Database::scalar('SELECT name FROM users WHERE id = :u', [':u' => $uid]) ?: '') : 'System';
        [$wa, $wr] = in_array('content', $changed, true) ? Merge::wordCounts($before['content'] ?? '', $after['content'] ?? '') : [0, 0];
        Database::execute(
            'INSERT INTO article_revisions (article_id, version, base_version, kind, user_id, user_name, note, changed_fields, words_added, words_removed, snapshot, created_at)
             VALUES (:a, :v, :b, :k, :u, :n, :note, :cf, :wa, :wr, :s, NOW())',
            [':a' => $id, ':v' => $new, ':b' => $baseVersion, ':k' => $kind, ':u' => $uid, ':n' => $name, ':note' => $note !== '' ? mb_substr($note, 0, 255) : null,
             ':cf' => mb_substr(implode(',', $changed), 0, 600), ':wa' => $wa, ':wr' => $wr, ':s' => self::encode($after)]
        );
        $rid = Database::lastInsertId();
        foreach ($changed as $f) {
            Database::execute(
                'INSERT INTO article_revision_fields (revision_id, field, old_value, new_value) VALUES (:r, :f, :o, :nv)',
                [':r' => $rid, ':f' => $f, ':o' => (string) ($before[$f] ?? ''), ':nv' => (string) ($after[$f] ?? '')]
            );
        }
        return $new;
    }

    /**
     * Keep a save that could not be applied (it conflicts with a newer version). Returns the revision id.
     * @param array<string,string> $mine @param array<string,mixed> $state Merge::article()['state']
     */
    public static function conflict(int $id, array $mine, int $baseVersion, int $theirsVersion, array $state): int
    {
        $uid = Auth::id() ?: null;
        Database::execute(
            "INSERT INTO article_revisions (article_id, version, base_version, kind, user_id, user_name, note, changed_fields, snapshot, merge_state, created_at)
             VALUES (:a, NULL, :b, 'conflict', :u, :n, :note, :cf, :s, :m, NOW())",
            [':a' => $id, ':b' => $baseVersion, ':u' => $uid, ':n' => (string) (Auth::user()['name'] ?? ''),
             ':note' => 'Started from version ' . $baseVersion . '; version ' . $theirsVersion . ' was saved in the meantime',
             ':cf' => mb_substr(implode(',', array_merge(array_column((array) $state['fields'], 'field'), $state['content'] !== null ? ['content'] : [])), 0, 600),
             ':s' => self::encode($mine), ':m' => json_encode($state + ['theirs_version' => $theirsVersion], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)]
        );
        $rid = Database::lastInsertId();
        Activity::log($id, 'conflict', 'Conflicting save kept as revision #' . $rid . ' (from version ' . $baseVersion . ', current ' . $theirsVersion . ')');
        return $rid;
    }

    /**
     * Write a tracked state into the story (restore, accepted suggestion, resolved conflict). Status is never changed.
     * Call inside a transaction, between snapshot() and commit().
     * @param array<string,string> $snap
     */
    public static function apply(int $id, array $snap, bool $keepByline = false): void
    {
        if ($keepByline) {
            unset($snap['authors'], $snap['author_id']);   // attribution is managed by hand: a restore keeps today's byline
        }
        $row = Articles::adminFind($id);
        if ($row === null) {
            throw new \RuntimeException('Story not found.');
        }
        $form = $row;
        foreach (self::MERGE_FIELDS as $f) {
            if (array_key_exists($f, $snap) && !in_array($f, ['categories', 'authors', 'ads_off', 'kit'], true)) {
                $form[$f] = (string) $snap[$f];
            }
        }
        $form['status'] = (string) $row['status'];
        $form['content'] = Html::forStorage((string) $form['content']);
        $form['reading_time'] = max(1, (int) ceil(text_word_count((string) $form['content']) / 200));
        if ((int) Database::scalar('SELECT COUNT(*) FROM categories WHERE id = :c', [':c' => (int) $form['category_id']]) === 0) {
            $form['category_id'] = (int) $row['category_id'];          // a category deleted since: keep the current one
        }
        $credits = !array_key_exists('authors', $snap) ? [] : array_values(array_filter(Credits::parseCanonical((string) $snap['authors']),
            static fn (array $c): bool => (int) Database::scalar('SELECT COUNT(*) FROM users WHERE id = :u', [':u' => $c['user_id']]) > 0));
        $primary = (int) $form['author_id'];
        if ((int) Database::scalar("SELECT COUNT(*) FROM users WHERE id = :u AND status = 'active'", [':u' => $primary]) === 0) {
            $primary = (int) $row['author_id'];                       // never make a removed or suspended account primary again
        }
        $form['author_id'] = array_key_exists('author_id', $snap) ? $primary : (int) $row['author_id'];
        Articles::update($id, $form);
        $cats = array_values(array_filter(array_map('intval', explode(',', (string) ($snap['categories'] ?? '')))));
        $cats = array_values(array_filter($cats, static fn (int $c): bool => (int) Database::scalar('SELECT COUNT(*) FROM categories WHERE id = :c', [':c' => $c]) > 0));
        Articles::setCategories($id, $cats, (int) $form['category_id']);
        Articles::setSchemaType($id, (string) ($snap['schema_type'] ?? '') ?: 'NewsArticle');
        Database::execute('UPDATE articles SET ads_off = :o WHERE id = :id', [':o' => ($snap['ads_off'] ?? '0') === '1' ? 1 : 0, ':id' => $id]);
        if ($credits !== []) {
            Credits::save($id, $credits, $primary, Auth::id() ?: null);
        }
        if (isset($snap['kit']) && $snap['kit'] !== '' && $snap['kit'] !== self::kitCanonical(Extras::load($id), Extras::corrections($id, false))) {
            [$x, $cor] = self::kitFromCanonical((string) $snap['kit']);
            Extras::save($id, $x, $cor, (int) (Auth::id() ?: 0));
        }
    }

    /**
     * Restore an older version as a new version (the history stays complete). Access is checked by the caller.
     * @return int the new version
     */
    public static function restore(int $id, int $revisionId): int
    {
        $rev = self::get($revisionId);
        if ($rev === null || (int) $rev['article_id'] !== $id || $rev['kind'] === 'conflict') {
            throw new \RuntimeException('That revision does not belong to this story.');
        }
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            self::version($id, true);
            $before = self::snapshot($id);
            self::apply($id, (array) $rev['data'], true);
            $v = self::commit($id, $before, 'restore', (int) $rev['version'], 'Restored version ' . (int) $rev['version']);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        Activity::log($id, 'restore', 'Version ' . (int) $rev['version'] . ' restored as version ' . (int) $v);
        return (int) $v;
    }

    /* ------------------------------------------------------------------ reading */

    /** @return list<array<string,mixed>> newest first (no snapshots) */
    public static function list(int $id, int $limit = 50, int $offset = 0): array
    {
        return Database::select(
            'SELECT r.id, r.version, r.base_version, r.kind, r.user_id, r.user_name, r.note, r.changed_fields, r.words_added, r.words_removed,
                    r.resolved_at, r.created_at, u.username, u.avatar
               FROM article_revisions r LEFT JOIN users u ON u.id = r.user_id
              WHERE r.article_id = :a ORDER BY r.created_at DESC, r.id DESC LIMIT ' . max(1, min(200, $limit)) . ' OFFSET ' . max(0, $offset),
            [':a' => $id]
        );
    }

    public static function count(int $id): int
    {
        return (int) Database::scalar('SELECT COUNT(*) FROM article_revisions WHERE article_id = :a', [':a' => $id]);
    }

    /** @return array<string,mixed>|null with 'data' = decoded snapshot, 'fields' = changed field rows */
    public static function get(int $revisionId): ?array
    {
        $r = Database::selectOne('SELECT * FROM article_revisions WHERE id = :id', [':id' => $revisionId]);
        if ($r === null) {
            return null;
        }
        $r['data'] = self::decode((string) $r['snapshot']);
        $r['state'] = $r['merge_state'] !== null ? json_decode((string) $r['merge_state'], true) : null;
        return $r;
    }

    /** @return array<string,string>|null tracked state of a version */
    public static function atVersion(int $id, int $version): ?array
    {
        $s = Database::scalar('SELECT snapshot FROM article_revisions WHERE article_id = :a AND version = :v', [':a' => $id, ':v' => $version]);
        return is_string($s) ? self::decode($s) : null;
    }

    /** @return list<array<string,mixed>> */
    public static function fields(int $revisionId): array
    {
        return Database::select('SELECT field, old_value, new_value FROM article_revision_fields WHERE revision_id = :r', [':r' => $revisionId]);
    }

    /** Latest version row (who saved it, when). */
    public static function latest(int $id): ?array
    {
        return Database::selectOne(
            "SELECT r.version, r.user_id, r.user_name, r.created_at, r.kind FROM article_revisions r
              WHERE r.article_id = :a AND r.version IS NOT NULL ORDER BY r.version DESC LIMIT 1",
            [':a' => $id]
        );
    }

    /** Unresolved conflicting saves of a person on a story. @return list<array<string,mixed>> */
    public static function openConflicts(int $id, int $userId): array
    {
        return Database::select(
            "SELECT id, base_version, created_at, changed_fields FROM article_revisions
              WHERE article_id = :a AND kind = 'conflict' AND user_id = :u AND resolved_at IS NULL ORDER BY id DESC LIMIT 5",
            [':a' => $id, ':u' => $userId]
        );
    }

    public static function markResolved(int $revisionId): void
    {
        Database::execute('UPDATE article_revisions SET resolved_at = NOW() WHERE id = :id AND resolved_at IS NULL', [':id' => $revisionId]);
    }

    private static function encode(array $s): string
    {
        return (string) json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** @return array<string,string> */
    private static function decode(string $s): array
    {
        $d = json_decode($s, true);
        return is_array($d) ? array_map('strval', $d) : [];
    }

    /** Human-readable value of a field (revision views). */
    public static function display(string $field, string $value): string
    {
        if ($value === '') {
            return '—';
        }
        switch ($field) {
            case 'category_id':
                return (string) (Database::scalar('SELECT name FROM categories WHERE id = :c', [':c' => (int) $value]) ?: '#' . $value);
            case 'categories':
                $ids = array_filter(array_map('intval', explode(',', $value)));
                if ($ids === []) {
                    return '—';
                }
                $names = array_column(Database::select('SELECT name FROM categories WHERE id IN (' . implode(',', $ids) . ') ORDER BY name'), 'name');
                return implode(', ', $names);
            case 'author_id':
                return Credits::names([(int) $value])[(int) $value] ?? '#' . $value;
            case 'authors':
                return Credits::describeList(Credits::parseCanonical($value));
            case 'is_breaking': case 'is_featured': case 'is_trending': case 'ads_off':
                return $value === '1' ? 'Yes' : 'No';
            case 'robots':
                return $value === 'noindex' ? 'Hidden from search (noindex)' : 'Indexed';
            case 'content':
                return Merge::text($value);
            case 'kit':
                $d = json_decode($value, true) ?: [];
                $parts = [];
                if (!empty($d['takeaways'])) { $parts[] = count($d['takeaways']) . ' takeaways: ' . implode(' / ', array_map('strval', $d['takeaways'])); }
                if (!empty($d['corrections'])) { $parts[] = count($d['corrections']) . ' corrections / updates: ' . implode(' / ', array_map(static fn ($c): string => (string) ($c['title'] ?? ''), $d['corrections'])); }
                if (!empty($d['settings'])) { $parts[] = 'Switches: ' . implode(', ', array_map(static fn ($k, $v): string => $k . ' ' . $v, array_keys($d['settings']), $d['settings'])); }
                if (!empty($d['audio'])) { $parts[] = 'Recorded audio: ' . $d['audio']; }
                if (!empty($d['ads_off'])) { $parts[] = 'Ad placements off: ' . implode(', ', $d['ads_off']); }
                return $parts === [] ? 'Site defaults, no takeaways or corrections' : implode("\n", $parts);
            default:
                return $value;
        }
    }
}
