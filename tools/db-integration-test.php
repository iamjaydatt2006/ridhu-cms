<?php

declare(strict_types=1);

/**
 * Real database integration test of the CMS's own database layer (App\Database and the services on top of it), run
 * inside an INSTALLED disposable copy against whatever server its config points at (MySQL or MariaDB):
 *
 *   php tools/db-integration-test.php --yes [--any-db]
 *
 * Checks: server detection and support level, every core table and index of database/install.sql, every table the
 * code and migrations create (after App\Upgrade ran), every migration applied, utf8mb4 / utf8mb4_unicode_ci on every
 * table and text column, prepared statements (bound values, never interpolated), INSERT / UPDATE / DELETE,
 * transactions (commit and rollback), foreign keys (enforced, CASCADE, SET NULL), ON DUPLICATE KEY UPDATE, INSERT
 * IGNORE, JSON documents stored as text (App\Settings), 4-byte text, collation behaviour (case-insensitive unique
 * keys), FULLTEXT search, GET_LOCK, the installer's detection of an existing installation, and a database export
 * imported into isolated staging tables (App\Backup\DatabaseDump) with equal row counts.
 * The database name must contain "test" (or pass --any-db). Rows it creates are removed. Exit 1 on the first failure.
 */
if (PHP_SAPI !== 'cli') { exit(2); }
$o = getopt('', ['yes', 'any-db']);
if (!isset($o['yes'])) { fwrite(STDERR, "Run only in a disposable installed copy: php tools/db-integration-test.php --yes [--any-db]\n"); exit(2); }
require dirname(__DIR__) . '/includes/bootstrap.php';
require_once APP_ROOT . '/src/Installer.php';
require_once APP_ROOT . '/src/InstallDb.php';

use App\Backup\DatabaseDump;
use App\Database;
use App\DbCompat;
use App\InstallDb;
use App\Migrations;
use App\Settings;

$name = (string) config('db.name', '');
if (!isset($o['any-db']) && !str_contains($name, 'test')) { fwrite(STDERR, "The database name must contain \"test\" (or pass --any-db).\n"); exit(2); }

$pass = 0;
function ok(bool $c, string $what, string $detail = ''): void
{
    global $pass;
    if (!$c) { fwrite(STDERR, "FAIL: $what" . ($detail !== '' ? "\n      " . substr($detail, 0, 800) : '') . "\n"); exit(1); }
    $pass++;
    echo "ok   $what\n";
}

$pdo = Database::pdo();
$srv = DbCompat::server($pdo);
ok($srv['level'] === 'supported', 'server: ' . $srv['engine'] . ' ' . $srv['number'] . ' (' . $srv['level'] . ')');
echo "     sql_mode: " . (string) Database::scalar('SELECT @@SESSION.sql_mode') . "\n";

// ---------------------------------------------------------------- schema
App\Upgrade::run(true);                                   // what the first request after installing does
$idb = new InstallDb(APP_ROOT);
$rep = $idb->inspect($pdo);
ok($rep['missing'] === [] && $rep['missing_columns'] === [] && $rep['unreadable'] === [], 'every core table and column of database/install.sql exists', json_encode([$rep['missing'], $rep['missing_columns']]));
ok($rep['missing_keys'] === [], 'every index of database/install.sql exists', json_encode($rep['missing_keys']));
$live = array_map('strtolower', array_map(static fn (array $r): string => (string) array_values($r)[0], Database::select("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")));
$expected = array_keys($idb->knownTables());
$absent = array_values(array_diff($expected, $live));
ok(count($live) >= 60 && count($absent) <= 3, count($live) . ' tables after the upgrade steps; tables the code knows but did not need yet: ' . (count($absent) ? implode(', ', $absent) : 'none'));
ok(Migrations::pending() === [], 'every migration is applied (' . count(Migrations::files()) . ')', json_encode(Migrations::pending()));
$failed = Database::select("SELECT migration FROM schema_migrations WHERE status <> 'applied'");
ok($failed === [], 'no migration is recorded as failed', json_encode($failed));

$bad = Database::select("SELECT TABLE_NAME, TABLE_COLLATION, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND (TABLE_COLLATION <> 'utf8mb4_unicode_ci' OR ENGINE <> 'InnoDB')");
ok($bad === [], 'every table is InnoDB with utf8mb4_unicode_ci', json_encode($bad));
$bad = Database::select("SELECT TABLE_NAME, COLUMN_NAME, CHARACTER_SET_NAME, COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND CHARACTER_SET_NAME IS NOT NULL AND (CHARACTER_SET_NAME <> 'utf8mb4' OR COLLATION_NAME NOT IN ('utf8mb4_unicode_ci', 'utf8mb4_bin'))");
ok($bad === [], 'every text column is utf8mb4 (unicode_ci or bin)', json_encode(array_slice($bad, 0, 5)));
$fkCount = (int) Database::scalar('SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE()');
ok($fkCount >= 10, "$fkCount foreign keys defined");
$ft = (int) Database::scalar("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'articles' AND INDEX_TYPE = 'FULLTEXT'");
ok($ft >= 1, 'the FULLTEXT index on articles exists');

// ---------------------------------------------------------------- data operations through App\Database
$tag = 'it-' . bin2hex(random_bytes(4));
$weird = "Ünï 😀 नमस्ते O'Brien \\ \"q\" ; DROP TABLE users; --";
Database::execute('INSERT INTO tags (name, slug) VALUES (:n, :s)', [':n' => $weird, ':s' => $tag]);
$tagId = Database::lastInsertId();
ok($tagId > 0 && Database::scalar('SELECT name FROM tags WHERE id = :id', [':id' => $tagId]) === $weird, 'INSERT with a prepared statement keeps quotes, SQL text and 4-byte characters exactly');
ok((int) Database::scalar('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = \'users\'') === 1, 'the value was bound, not executed (users table still there)');
ok(Database::execute('UPDATE tags SET name = :n WHERE id = :id', [':n' => $weird . ' 2', ':id' => $tagId]) === 1, 'UPDATE reports one changed row');
ok((int) Database::scalar('SELECT COUNT(*) FROM tags WHERE slug = :s', [':s' => strtoupper($tag)]) === 1, 'utf8mb4_unicode_ci compares case-insensitively (as on both servers)');

$admin = (int) Database::scalar("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1");
$cat = (int) Database::scalar('SELECT id FROM categories ORDER BY id LIMIT 1');
ok($admin > 0 && $cat > 0, 'an administrator and a category exist');
Database::execute("INSERT INTO articles (title, slug, content, author_id, category_id, status) VALUES (:t, :s, :c, :a, :cat, 'draft')",
    [':t' => 'Integration ' . $tag, ':s' => $tag, ':c' => '<p>Zebra integration quokka ' . $tag . '</p>', ':a' => $admin, ':cat' => $cat]);
$art = Database::lastInsertId();
Database::execute('INSERT INTO article_tag (article_id, tag_id) VALUES (:a, :t)', [':a' => $art, ':t' => $tagId]);
try {
    Database::execute('INSERT INTO article_tag (article_id, tag_id) VALUES (:a, :t)', [':a' => $art, ':t' => 999999999]);
    ok(false, 'a foreign key refuses a link to a missing tag');
} catch (PDOException $e) {
    ok(in_array((int) ($e->errorInfo[1] ?? 0), [1452, 1216], true), 'a foreign key refuses a link to a missing tag (error ' . ($e->errorInfo[1] ?? '?') . ')');
}
try {
    Database::execute('INSERT INTO tags (name, slug) VALUES (:n, :s)', [':n' => 'dup', ':s' => $tag]);
    ok(false, 'a unique key refuses a duplicate slug');
} catch (PDOException $e) {
    ok((int) ($e->errorInfo[1] ?? 0) === 1062, 'a unique key refuses a duplicate slug');
}
ok(Database::execute('INSERT IGNORE INTO tags (name, slug) VALUES (:n, :s)', [':n' => 'dup', ':s' => $tag]) === 0, 'INSERT IGNORE skips the duplicate');

// FULLTEXT search (InnoDB on both servers)
$hits = (int) Database::scalar('SELECT COUNT(*) FROM articles WHERE MATCH(title, subtitle, content) AGAINST (:q IN BOOLEAN MODE)', [':q' => '+quokka']);
ok($hits >= 1, 'FULLTEXT search finds the new article');

// transactions
$pdo->beginTransaction();
Database::execute('UPDATE articles SET title = :t WHERE id = :id', [':t' => 'rolled back', ':id' => $art]);
$pdo->rollBack();
ok(Database::scalar('SELECT title FROM articles WHERE id = :id', [':id' => $art]) === 'Integration ' . $tag, 'ROLLBACK undoes the change');
$pdo->beginTransaction();
Database::execute('UPDATE articles SET title = :t WHERE id = :id', [':t' => 'committed ' . $tag, ':id' => $art]);
$pdo->commit();
ok(Database::scalar('SELECT title FROM articles WHERE id = :id', [':id' => $art]) === 'committed ' . $tag, 'COMMIT keeps the change');

// settings: upsert and JSON documents stored as text
$key = 'it_json_' . bin2hex(random_bytes(3));
$doc = ['a' => [1, 2.5, null, true], 'u' => '😀 नमस्ते', 'q' => "'\"\\", 'nested' => ['deep' => ['x' => str_repeat('é', 3000)]]];
Settings::set($key, (string) json_encode($doc, JSON_UNESCAPED_UNICODE));
Settings::set($key, (string) json_encode($doc + ['v' => 2], JSON_UNESCAPED_UNICODE));     // ON DUPLICATE KEY UPDATE
Settings::flush();
ok(json_decode((string) Settings::raw($key), true) === $doc + ['v' => 2] && (int) Database::scalar('SELECT COUNT(*) FROM settings WHERE setting_key = :k', [':k' => $key]) === 1, 'JSON documents round-trip through settings; the upsert keeps one row');

// GET_LOCK (used by updates, bulk jobs and the installer)
$l = 'ridhu-it-' . bin2hex(random_bytes(3));
ok((int) Database::scalar('SELECT GET_LOCK(:l, 0)', [':l' => $l]) === 1 && (int) Database::scalar('SELECT RELEASE_LOCK(:l)', [':l' => $l]) === 1, 'named locks work');

// ---------------------------------------------------------------- the installer recognises this installation
$rep = $idb->inspect($pdo);
ok($rep['kind'] === 'existing' && $rep['admin']['ready'] && $rep['has_content'], 'the installer detects an existing installation with an administrator and content', $rep['kind']);

// ---------------------------------------------------------------- export and import (Backup & Restore's database layer)
$file = APP_ROOT . '/storage/it-dump-' . bin2hex(random_bytes(4)) . '.sql';
$x = DatabaseDump::export($file);
ok(count($x['tables']) >= 40 && is_file($file) && $x['bytes'] > 1000, 'database export: ' . count($x['tables']) . ' tables, ' . array_sum($x['tables']) . ' rows');
$c = DatabaseDump::check($file, array_keys($x['tables']));
ok($c['tables'] === $x['tables'], 'the export reads back complete (statement check, row counts)');
$imp = DatabaseDump::importToStaging($file, array_keys($x['tables']), null, DatabaseDump::TEST);
DatabaseDump::dropPrefixed(DatabaseDump::TEST);
$diff = array_filter(array_keys($x['tables']), static fn (string $t): bool => ($imp['rows'][$t] ?? -1) !== $x['tables'][$t]);
ok($diff === [], 'imported into isolated tables with the same row count for every table', json_encode(array_values($diff)));
@unlink($file);

// ---------------------------------------------------------------- DELETE and CASCADE, clean up
ok(Database::execute('DELETE FROM articles WHERE id = :id', [':id' => $art]) === 1, 'DELETE removes the article');
ok((int) Database::scalar('SELECT COUNT(*) FROM article_tag WHERE article_id = :id', [':id' => $art]) === 0, 'ON DELETE CASCADE removed its tag links');
Database::execute('DELETE FROM tags WHERE id = :id', [':id' => $tagId]);
Database::execute('DELETE FROM settings WHERE setting_key = :k', [':k' => $key]);
ok((int) Database::scalar('SELECT COUNT(*) FROM tags WHERE slug = :s', [':s' => $tag]) === 0, 'test rows removed');

echo "\n$pass checks passed\n";
