<?php

declare(strict_types=1);

namespace App;

/**
 * Story tags. An article's tags are typed in its "Tags" field (stored in
 * articles.meta_keywords, comma separated); sync() mirrors them into `tags` /
 * `article_tag` so they can be listed, managed and given their own /tag/{slug} page.
 * Renaming or deleting a tag here also rewrites the Tags field of its stories.
 */
final class Tags
{
    /** Tag names from a comma-separated field, trimmed and de-duplicated (case-insensitive). */
    public static function parse(string $csv): array
    {
        $out = [];
        foreach (explode(',', $csv) as $t) {
            $t = trim(preg_replace('/\s+/u', ' ', ltrim(trim($t), '#')) ?? '');
            if ($t !== '' && mb_strlen($t) <= 100 && !isset($out[mb_strtolower($t)])) {
                $out[mb_strtolower($t)] = $t;
            }
        }
        return array_values($out);
    }

    /** Tag id for a name, creating it when new (tags with the same slug are one tag). */
    public static function idFor(string $name): int
    {
        $slug = slugify($name);
        $id = (int) Database::scalar('SELECT id FROM tags WHERE slug = :s', [':s' => $slug]);
        if ($id > 0) {
            return $id;
        }
        Database::execute('INSERT INTO tags (name, slug) VALUES (:n, :s)', [':n' => $name, ':s' => $slug]);
        return Database::lastInsertId();
    }

    /** Link an article to exactly the tags in its Tags field. */
    public static function sync(int $articleId, string $csv): void
    {
        Database::execute('DELETE FROM article_tag WHERE article_id = :a', [':a' => $articleId]);
        foreach (self::parse($csv) as $name) {
            Database::execute(
                'INSERT IGNORE INTO article_tag (article_id, tag_id) VALUES (:a, :t)',
                [':a' => $articleId, ':t' => self::idFor($name)]
            );
        }
    }

    public static function find(int $id): ?array
    {
        return Database::selectOne('SELECT * FROM tags WHERE id = :id', [':id' => $id]);
    }

    public static function bySlug(string $slug): ?array
    {
        return Database::selectOne('SELECT * FROM tags WHERE slug = :s', [':s' => $slug]);
    }

    /** Tags with their story counts (all statuses), most used first; optional name/slug search. */
    public static function adminList(string $q = '', int $limit = 50, int $offset = 0): array
    {
        [$where, $params] = self::searchWhere($q);
        return Database::select(
            "SELECT t.id, t.name, t.slug, COUNT(at.article_id) AS posts
               FROM tags t LEFT JOIN article_tag at ON at.tag_id = t.id
              $where
              GROUP BY t.id, t.name, t.slug
              ORDER BY posts DESC, t.name ASC, t.id ASC
              LIMIT " . max(1, $limit) . ' OFFSET ' . max(0, $offset),
            $params
        );
    }

    public static function adminCount(string $q = ''): int
    {
        [$where, $params] = self::searchWhere($q);
        return (int) Database::scalar("SELECT COUNT(*) FROM tags t $where", $params);
    }

    /** All tag names, most used first — for the editor's suggestions. */
    public static function names(int $limit = 500): array
    {
        return array_column(Database::select(
            'SELECT t.name FROM tags t LEFT JOIN article_tag at ON at.tag_id = t.id
              GROUP BY t.id, t.name ORDER BY COUNT(at.article_id) DESC, t.name LIMIT ' . max(1, $limit)
        ), 'name');
    }

    public static function create(string $name): int
    {
        SitemapStore::dirty(['tag']);   // sitemaps and feeds follow content changes
        $name = self::parse($name)[0] ?? '';
        return $name === '' ? 0 : self::idFor($name);
    }

    /**
     * Rename a tag. If the new name belongs to another existing tag the two are merged.
     * Every story using it gets its Tags field rewritten. Returns the surviving tag id.
     */
    public static function rename(int $id, string $newName): int
    {
        SitemapStore::dirty(['tag']);   // sitemaps and feeds follow content changes
        $tag = self::find($id);
        $newName = self::parse($newName)[0] ?? '';
        if ($tag === null || $newName === '') {
            return 0;
        }
        $slug   = slugify($newName);
        $target = (int) Database::scalar('SELECT id FROM tags WHERE slug = :s AND id <> :id', [':s' => $slug, ':id' => $id]);

        if ($target > 0) {   // merge into the existing tag
            Database::execute('UPDATE tags SET name = :n WHERE id = :id', [':n' => $newName, ':id' => $target]);
            Database::execute(
                'INSERT IGNORE INTO article_tag (article_id, tag_id) SELECT article_id, :t FROM article_tag WHERE tag_id = :o',
                [':t' => $target, ':o' => $id]
            );
            self::rewriteArticles($id, (string) $tag['name'], $newName);
            Database::execute('DELETE FROM tags WHERE id = :id', [':id' => $id]);
            Archive::rememberSlug('tag', (string) $tag['slug'], $target);
            Database::execute("UPDATE taxonomy_redirects SET target_id = :n WHERE type = 'tag' AND target_id = :o", [':n' => $target, ':o' => $id]);
            return $target;
        }
        Database::execute('UPDATE tags SET name = :n, slug = :s WHERE id = :id', [':n' => $newName, ':s' => $slug, ':id' => $id]);
        self::rewriteArticles($id, (string) $tag['name'], $newName);
        if ($slug !== (string) $tag['slug']) {
            Archive::rememberSlug('tag', (string) $tag['slug'], $id);
        }
        return $id;
    }

    /** Delete a tag and remove it from every story's Tags field. */
    public static function delete(int $id): void
    {
        SitemapStore::dirty(['tag']);   // sitemaps and feeds follow content changes
        $tag = self::find($id);
        if ($tag === null) {
            return;
        }
        self::rewriteArticles($id, (string) $tag['name'], null);
        Database::execute('DELETE FROM tags WHERE id = :id', [':id' => $id]);
    }

    /** Create tags for every existing story (one-time backfill / repair). */
    public static function syncAll(): void
    {
        foreach (Database::select("SELECT id, meta_keywords FROM articles WHERE meta_keywords <> ''") as $a) {
            self::sync((int) $a['id'], (string) $a['meta_keywords']);
        }
    }

    /** Replace (or drop, when $new is null) a tag name inside the Tags field of the tag's stories. */
    private static function rewriteArticles(int $tagId, string $old, ?string $new): void
    {
        $rows = Database::select(
            'SELECT a.id, a.meta_keywords FROM articles a JOIN article_tag at ON at.article_id = a.id WHERE at.tag_id = :t',
            [':t' => $tagId]
        );
        foreach ($rows as $a) {
            $list = [];
            foreach (self::parse((string) $a['meta_keywords']) as $t) {
                $list[] = slugify($t) === slugify($old) ? $new : $t;
            }
            $csv = implode(', ', self::parse(implode(',', array_filter($list, static fn ($t) => $t !== null))));
            $before = Collab\Revisions::snapshot((int) $a['id']);
            Database::execute('UPDATE articles SET meta_keywords = :k WHERE id = :id', [':k' => $csv, ':id' => $a['id']]);
            Collab\Revisions::commit((int) $a['id'], $before, 'bulk', null, 'Tag ' . ($new === null ? 'deleted: ' . $old : 'renamed: ' . $old . ' → ' . $new));
            if ($new === null) {
                Database::execute('DELETE FROM article_tag WHERE article_id = :a AND tag_id = :t', [':a' => $a['id'], ':t' => $tagId]);
            }
        }
    }

    /** @return array{0:string,1:array<string,string>} */
    /** Search condition of the admin list (alias t); also used by bulk actions. */
    public static function searchWhere(string $q): array
    {
        $q = trim($q);
        return $q === '' ? ['', []] : ['WHERE t.name LIKE :q OR t.slug LIKE :q2', [':q' => '%' . $q . '%', ':q2' => '%' . $q . '%']];
    }
}
