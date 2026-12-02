<?php

declare(strict_types=1);

/**
 * EXPLAIN for the queries that run most often on public pages. Read only: it runs EXPLAIN (never the statements' effects)
 * against this site's own database, using the first tag, category and published story it finds.
 *
 *   php tools/explain-hot-queries.php          one block per query: the plan rows, and a warning for a full table scan
 *
 * Use it on the production database after a data change or an index change, and keep the output with the release notes.
 * A warning ("full scan") on a table with only a few dozen rows is normal: the optimizer prefers a scan there.
 * Exit code: 0 always when the queries could be explained, 1 when the database is not reachable.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('NO_SESSION', true);
require dirname(__DIR__) . '/includes/bootstrap.php';

use App\Database;

try {
    $tagId = (int) Database::scalar('SELECT tag_id FROM article_tag GROUP BY tag_id ORDER BY COUNT(*) DESC LIMIT 1');
    $categoryId = (int) Database::scalar('SELECT id FROM categories ORDER BY id LIMIT 1');
    $articleId = (int) Database::scalar("SELECT id FROM articles WHERE status = 'published' ORDER BY id LIMIT 1");
} catch (Throwable $e) {
    fwrite(STDERR, 'Database not reachable: ' . App\AppErrors::redact($e->getMessage()) . "\n");
    exit(1);
}

$pub = "a.status = 'published' AND a.published_at <= NOW()";
$queries = [
    'tag page: the tag' => ['SELECT * FROM tags WHERE slug = :v', [':v' => (string) Database::scalar('SELECT slug FROM tags WHERE id = :i', [':i' => $tagId])]],
    'tag page: story count' => ["SELECT COUNT(*) FROM articles a JOIN categories c ON c.id = a.category_id JOIN users u ON u.id = a.author_id WHERE $pub AND a.id IN (SELECT article_id FROM article_tag WHERE tag_id = :v)", [':v' => $tagId]],
    'tag page: one page of stories' => ["SELECT a.id, a.title, a.slug, a.subtitle, a.featured_image, a.published_at FROM articles a JOIN categories c ON c.id = a.category_id JOIN users u ON u.id = a.author_id WHERE $pub AND a.id IN (SELECT article_id FROM article_tag WHERE tag_id = :v) ORDER BY a.published_at DESC, a.id DESC LIMIT 12 OFFSET 0", [':v' => $tagId]],
    'tag page: related tags' => ["SELECT t.name, t.slug, COUNT(*) n FROM article_tag me JOIN articles a ON a.id = me.article_id AND $pub JOIN article_tag o ON o.article_id = me.article_id AND o.tag_id <> me.tag_id JOIN tags t ON t.id = o.tag_id WHERE me.tag_id = :v GROUP BY t.id, t.name, t.slug ORDER BY n DESC, t.name LIMIT 12", [':v' => $tagId]],
    'tag page: old address of a renamed tag' => ["SELECT target_id FROM taxonomy_redirects WHERE type = 'tag' AND old_slug = :v", [':v' => 'does-not-exist']],
    'category page: one page of stories' => ["SELECT a.id, a.title, a.slug FROM articles a WHERE $pub AND a.category_id = :v ORDER BY a.published_at DESC, a.id DESC LIMIT 12 OFFSET 0", [':v' => $categoryId]],
    'story page: the story by address' => ['SELECT id FROM articles WHERE slug = :v', [':v' => (string) Database::scalar('SELECT slug FROM articles WHERE id = :i', [':i' => $articleId])]],
    'story page: visible comments (recursive)' => ["WITH RECURSIVE vis(id) AS (SELECT id FROM comments WHERE article_id = :v AND parent_id IS NULL AND status IN ('approved','deleted') UNION ALL SELECT c.id FROM comments c JOIN vis ON c.parent_id = vis.id WHERE c.status IN ('approved','deleted')) SELECT id FROM vis", [':v' => $articleId]],
];

foreach ($queries as $label => [$sql, $params]) {
    echo "== $label\n";
    try {
        foreach (Database::select('EXPLAIN ' . $sql, $params) as $row) {
            $scan = ($row['type'] ?? '') === 'ALL';
            echo '   ' . str_pad((string) ($row['table'] ?? ''), 18) . ' type=' . str_pad((string) ($row['type'] ?? ''), 7) . ' key=' . str_pad((string) ($row['key'] ?? '-'), 22)
                . ' rows=' . (string) ($row['rows'] ?? '?') . ($scan ? '   <-- full scan' : '') . "\n";
        }
    } catch (Throwable $e) {
        echo '   could not be explained: ' . App\AppErrors::redact($e->getMessage()) . "\n";
    }
}
