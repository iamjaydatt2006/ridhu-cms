<?php

declare(strict_types=1);

namespace App;

/**
 * Drops from the page cache only the pages a story change can alter.
 *
 * Without it every write to `articles`, `article_tag` or `tags` dropped every cached page (Database::afterWrite), and one
 * editor save is a dozen such writes. A site that publishes a few stories an hour then rebuilt its whole cache thousands of
 * times a day and answered most visits from the database.
 *
 * Use: wrap the writes of a story change in around(), or in begin() and end() where a closure does not fit (the editor's
 * transaction):
 *
 *     StoryInvalidation::around($id, fn () => ...writes...);
 *
 *     $before = StoryInvalidation::begin($id);        // null for a new story
 *     $ok = false;
 *     try { ...writes...; $ok = true; } finally { StoryInvalidation::end($before, $id, $ok); }
 *
 * While a block is open, writes to the story tables only mark it dirty. At the end (after the outermost block, so after
 * the commit of the caller's transaction) the story is compared with its state before:
 *
 *  - neither state is public (a draft saved, a story sent for review): nothing readers see changed, nothing is dropped;
 *  - a public story is edited or a story becomes public: the story's own page, the home page, the pages of its categories
 *    (and their parents), authors and tags, the archive pages (scope "content") and the stored 404s that this story may
 *    now answer ("missing:article", "missing:tag"). Other pages keep their copy until their time to live ends: a sidebar
 *    that lists latest stories can show an old headline for a few minutes, which the old whole-site flush also allowed
 *    for every page in the data caches;
 *  - a public story is removed or hidden, or a breaking story changes (the ticker is in every page header): every page is
 *    dropped, because other pages may link to it.
 *
 * A block that ends in an exception drops everything: what was written before the failure is not known.
 * Writes outside a block keep the old behaviour (Database::afterWrite drops everything), so a code path that has not been
 * converted stays correct.
 */
final class StoryInvalidation
{
    /** Tables whose writes belong to a story change while a block is open. */
    private const TABLES = ['articles', 'article_tag', 'article_category', 'tags', 'article_authors', 'article_redirects', 'article_extras', 'article_corrections'];

    private const NOTHING = ['visible' => false, 'breaking' => false, 'categories' => [], 'authors' => [], 'tags' => []];

    private static int $depth = 0;
    private static bool $dirty = false;
    private static bool $failed = false;
    /** @var list<array{0:array,1:?int}> */
    private static array $touched = [];

    /**
     * Run the writes of one story change in a block. $writes receives a callable that reports the id of a story it created.
     * @param callable(callable(int):void):void $writes
     */
    public static function around(?int $articleId, callable $writes): void
    {
        $before = self::begin($articleId);
        $completed = false;
        try {
            $writes(static function (int $newId) use (&$articleId): void { $articleId = $newId; });
            $completed = true;
        } finally {
            self::end($before, $articleId, $completed);
        }
    }

    /** Open a block. @return array<string,mixed> the story as readers see it now (nothing for a story that does not exist yet) */
    public static function begin(?int $articleId): array
    {
        self::$depth++;
        return $articleId !== null && $articleId > 0 ? self::snapshot($articleId) : self::NOTHING;
    }

    /** Close the block opened by begin(). The outermost block drops what the change made stale. */
    public static function end(array $before, ?int $articleId, bool $completed = true): void
    {
        self::$depth = max(0, self::$depth - 1);
        self::$touched[] = [$before, $articleId];
        self::$failed = self::$failed || !$completed;
        if (self::$depth > 0) {
            return;
        }
        $touched = self::$touched;
        $changed = self::$dirty || self::$failed;
        $failed = self::$failed;
        self::$touched = [];
        self::$dirty = false;
        self::$failed = false;
        if (!$changed) {
            return;
        }
        if ($failed) {
            Cache::forgetHome();
            return;
        }
        try {
            self::apply($touched);
        } catch (\Throwable) {
            Cache::forgetHome();                          // the comparison failed: dropping everything is always correct
        }
    }

    /** Called by Database::afterWrite: true when a block is open and the write belongs to it (the caller must not drop everything). */
    public static function absorbs(string $table): bool
    {
        if (self::$depth === 0 || !in_array($table, self::TABLES, true)) {
            return false;
        }
        self::$dirty = true;
        return true;
    }

    /** @param list<array{0:array,1:?int}> $touched */
    private static function apply(array $touched): void
    {
        $scopes = [];
        foreach ($touched as [$before, $id]) {
            $after = $id !== null && $id > 0 ? self::snapshot($id) : self::NOTHING;
            if (!$before['visible'] && !$after['visible']) {
                continue;                                  // a draft: readers see nothing of it
            }
            if (($before['visible'] && !$after['visible']) || ($before['visible'] && $before['breaking']) || ($after['visible'] && $after['breaking'])) {
                Cache::forgetHome();                       // hidden or removed, or on the ticker: pages elsewhere link to it
                return;
            }
            $tags = array_values(array_unique(array_merge($before['tags'], $after['tags'])));
            $scopes = array_merge($scopes, ['content', 'home', 'missing:article'], $id ? ['article:' . $id] : [],
                $tags !== [] ? ['missing:tag'] : [],
                array_map(static fn (int $c): string => 'category:' . $c, array_merge($before['categories'], $after['categories'])),
                array_map(static fn (int $a): string => 'author:' . $a, array_merge($before['authors'], $after['authors'])),
                array_map(static fn (int $t): string => 'tag:' . $t, $tags));
        }
        if ($scopes !== []) {
            Cache::dropHomeData();                         // the home bundles, menus and ticker are rebuilt from the new state
            PageCache::invalidate(array_values(array_unique($scopes)), 'story');
        }
    }

    /**
     * What readers can see of a story: whether it is public, whether it is breaking, and the categories (with their parents),
     * authors and tags whose pages list it.
     * @return array{visible:bool,breaking:bool,categories:list<int>,authors:list<int>,tags:list<int>}
     */
    private static function snapshot(int $articleId): array
    {
        $row = Database::selectOne('SELECT status, category_id, author_id, is_breaking FROM articles WHERE id = :id', [':id' => $articleId]);
        if ($row === null) {
            return self::NOTHING;
        }
        $categories = [(int) $row['category_id']];
        foreach (Database::select('SELECT category_id FROM article_category WHERE article_id = :id', [':id' => $articleId]) as $c) {
            $categories[] = (int) $c['category_id'];
        }
        $authors = [(int) $row['author_id']];
        try {
            foreach (Database::select('SELECT user_id FROM article_authors WHERE article_id = :id', [':id' => $articleId]) as $a) {
                $authors[] = (int) $a['user_id'];
            }
        } catch (\PDOException) {
            // the credits table is created on first use; without it the primary author is the only author
        }
        $tags = array_map('intval', array_column(Database::select('SELECT tag_id FROM article_tag WHERE article_id = :id', [':id' => $articleId]), 'tag_id'));
        return [
            'visible'    => in_array((string) $row['status'], ['published', 'archived'], true),
            'breaking'   => (int) $row['is_breaking'] === 1,
            'categories' => self::withParents($categories),
            'authors'    => array_values(array_unique($authors)),
            'tags'       => $tags,
        ];
    }

    /** @param list<int> $ids @return list<int> the categories and every parent above them */
    private static function withParents(array $ids): array
    {
        $parents = array_column(Database::select('SELECT id, parent_id FROM categories'), 'parent_id', 'id');
        $all = [];
        foreach ($ids as $id) {
            for ($depth = 0; $id > 0 && !in_array($id, $all, true) && $depth < 8; $depth++) {
                $all[] = $id;
                $id = (int) ($parents[$id] ?? 0);
            }
        }
        return $all;
    }
}
