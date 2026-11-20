<?php

declare(strict_types=1);

/**
 * Tests of the bulk selection and actions system (App\Bulk, admin/bulk-api.php). DESTRUCTIVE: it creates, changes
 * and deletes records in the site it runs in, so run it only in a disposable copy with its own database:
 *
 *   php tools/bulk-test.php --yes [--base=http://127.0.0.1:8189 --user=admin --pass=secret] [--large=3000]
 *
 * The database name must contain "test" or "bt_" (or pass --any-db). Results are checked with plain SQL, not with the
 * bulk code. Exit code 0 = every check passed.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$opts = getopt('', ['yes', 'base:', 'user:', 'pass:', 'large:', 'any-db', 'child:', 'as:']);
require dirname(__DIR__) . '/includes/bootstrap.php';

use App\Bulk\Jobs;
use App\Bulk\Registry;
use App\Bulk\Resource;
use App\Bulk\Skip;
use App\Database;

/** Act as a user (the bulk code reads the signed-in user from the session, like a web request). */
$as = static function (int $userId): void {
    $_SESSION['auth_user_id'] = $userId;
    $p = new ReflectionProperty(App\Auth::class, 'cachedUser');
    $p->setValue(null, null);
    $m = new ReflectionProperty(App\Permissions::class, 'map');
    $m->setValue(null, null);
};

// child process: run one job (concurrency test)
if (isset($opts['child'])) {
    $as((int) $opts['as']);
    $job = Jobs::find((int) $opts['child']);
    $r = Registry::get((string) $job['resource']);
    $n = 0;
    do { $s = Jobs::run($r, (int) $job['id'], 0.5); $n++; } while (!in_array($s['status'], ['done', 'cancelled'], true) && $n < 500);
    echo "RESULT:" . json_encode(['runs' => $n, 'status' => $s['status']]);
    exit(0);
}

$db = (string) config('db.name', '');
if (!isset($opts['yes']) || (!preg_match('/test|bt_/i', $db) && !isset($opts['any-db']))) {
    fwrite(STDERR, "This test changes and deletes records in the database \"$db\". Run it only in a disposable copy, with --yes (the database name must contain \"test\" or \"bt_\", or add --any-db).\n");
    exit(2);
}
$passed = $failed = 0;
$check = static function (bool $ok, string $what) use (&$passed, &$failed): void {
    if ($ok) { $passed++; echo "    ok   $what\n"; } else { $failed++; echo "    FAIL $what\n"; }
};
$test = static function (string $name, callable $fn) use (&$failed): void {
    echo "\n[$name]\n";
    $t = microtime(true);
    try { $fn(); } catch (Throwable $e) { $failed++; echo '    FAIL exception: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . "\n"; }
    printf("    (%.1f s)\n", microtime(true) - $t);
};

// ---------------------------------------------------------------- fixtures
$admin = (int) Database::scalar("SELECT id FROM users WHERE role = 'admin' AND status = 'active' ORDER BY id LIMIT 1");
$mkUser = static function (string $role, string $name) {
    Database::execute("INSERT INTO users (name, email, username, password_hash, role, status, created_at) VALUES (:n, :e, :u, :h, :r, 'active', NOW())",
        [':n' => $name, ':e' => strtolower($name) . bin2hex(random_bytes(3)) . '@bulk.test', ':u' => strtolower($name) . bin2hex(random_bytes(2)), ':h' => password_hash('Bulk-Test-1!', PASSWORD_DEFAULT), ':r' => $role]);
    return Database::lastInsertId();
};
$editor = $mkUser('editor', 'BulkEditor');
$author = $mkUser('author', 'BulkAuthor');
$other = $mkUser('author', 'BulkOther');
$cat1 = (int) Database::scalar('SELECT id FROM categories ORDER BY id LIMIT 1');
$cat2 = (int) Database::scalar('SELECT id FROM categories WHERE id <> :c ORDER BY id LIMIT 1', [':c' => $cat1]);
$mkArticle = static function (string $title, string $status = 'draft', ?int $by = null, string $tags = '') use ($cat1, $admin): int {
    $slug = slugify($title) . '-' . bin2hex(random_bytes(4));
    Database::execute("INSERT INTO articles (title, slug, content, category_id, author_id, status, meta_keywords, published_at, created_at) VALUES (:t, :s, '<p>Bulk test body.</p>', :c, :a, :st, :k, :p, NOW())",
        [':t' => $title, ':s' => $slug, ':c' => $cat1, ':a' => $by ?? $admin, ':st' => $status, ':k' => $tags !== '' ? $tags : null, ':p' => $status === 'published' ? date('Y-m-d H:i:s', time() - 3600) : null]);
    $id = Database::lastInsertId();
    if ($tags !== '') { App\Tags::sync($id, $tags); }
    return $id;
};
$run = static function (Resource $r, string $action, array $params, array $sel): array {
    $id = Jobs::create($r, $action, $params, $sel);
    $n = 0;
    do { $s = Jobs::run($r, $id, 2.0); $n++; } while (!in_array($s['status'], ['done', 'cancelled'], true) && $n < 1000);
    return $s + ['runs' => $n];
};
$col = static function (int $id, string $c) { $v = Database::scalar("SELECT `$c` FROM articles WHERE id = :id", [':id' => $id]); return $v === false ? null : $v; };
$items = static fn (array $s, string $status) => array_values(array_filter($s['items'], static fn ($i) => $i['status'] === $status));

echo "Bulk action tests in database $db\n";
// the test's stories, categories and tags: removed before the run (an earlier run's leftovers would match the filters
// below) and after it (the stories are inserted directly, without author credits, and must not reach later suites)
$cleanup = static function (): void {
    foreach (Database::select("SELECT id FROM articles WHERE title LIKE 'Bulk%' OR title LIKE '=cmd%'") as $old) { Database::execute('DELETE FROM article_tag WHERE article_id = :a', [':a' => $old['id']]); App\Articles::delete((int) $old['id']); }
    Database::execute("DELETE FROM categories WHERE slug = 'bulk-empty'");
    Database::execute("DELETE FROM tags WHERE slug IN ('bulkt1','bulkt2','bulkmerged','alpha','gamma')");
};
$cleanup();

$test('Selection: validation, duplicates, all matching, visibility', static function () use ($check, $as, $admin, $author, $other, $mkArticle, $col, $items) {
    $as($admin);
    $r = Registry::get('articles');
    $a = $mkArticle('BulkSel one');
    $b = $mkArticle('BulkSel two');
    $check(Jobs::resolve($r, ['ids' => [$a, $a, (string) $b, $a]]) === [$a, $b], 'duplicate ids are processed once (order kept)');
    foreach ([['0'], ['-3'], ['1 OR 1=1'], [['x']], ['12abc']] as $bad) {
        try { Jobs::resolve($r, ['ids' => $bad]); $check(false, 'invalid id ' . json_encode($bad) . ' rejected'); }
        catch (InvalidArgumentException) { $check(true, 'invalid id ' . json_encode($bad) . ' rejected'); }
    }
    $ids = Jobs::resolve($r, ['all' => true, 'filters' => ['q' => 'BulkSel'], 'exclude' => [$b]]);
    $check($ids === [$a], 'all matching the filters, minus an unticked row');
    $check($r->countMatching(['q' => 'BulkSel']) === 2, 'count of matching records');
    $own = $mkArticle('BulkSel mine', 'draft', $author);
    $mkArticle('BulkSel theirs', 'draft', $other);
    $as($author);
    $r = Registry::get('articles');
    $check(Jobs::resolve($r, ['all' => true, 'filters' => ['q' => 'BulkSel']]) === [$own], 'a contributor\'s "all matching" contains only their own stories');
    $check(array_keys($r->load([$a, $b, $own])) === [$own], 'a contributor cannot load other people\'s stories');
    $check(!isset($r->actions()['publish']) && !isset($r->actions()['author']) && !isset($r->actions()['feature']), 'contributors are not offered publish, change author or feature');
    try { Jobs::create($r, 'publish', [], ['ids' => [$own]]); $check(false, 'a contributor cannot start a publish job'); }
    catch (InvalidArgumentException $e) { $check(true, 'a contributor cannot start a publish job: ' . $e->getMessage()); }
    $s = (function () use ($r, $a, $own) { $id = Jobs::create($r, 'trash', [], ['ids' => [$a, $own]]); return Jobs::run($r, $id); })();
    $check($s['succeeded'] === 1 && $s['failed'] === 1 && $col($a, 'status') === 'draft' && $col($own, 'status') === 'trash', 'per-record check: the contributor\'s own story is trashed, someone else\'s fails and is unchanged');
    $check(str_contains($items($s, 'failed')[0]['message'] ?? '', 'may not change it'), 'the failure is reported: ' . ($items($s, 'failed')[0]['message'] ?? ''));
    $as($admin);
});

$test('Article status actions', static function () use ($check, $as, $admin, $mkArticle, $run, $col, $items) {
    $as($admin);
    $r = Registry::get('articles');
    $d = [$mkArticle('BulkSt d1'), $mkArticle('BulkSt d2'), $mkArticle('BulkSt d3')];
    $p = $mkArticle('BulkSt pub', 'published');
    $s = $run($r, 'publish', [], ['ids' => array_merge($d, [$p])]);
    $check($s['succeeded'] === 3 && $s['skipped'] === 1 && $col($d[0], 'status') === 'published' && $col($d[0], 'published_at') !== null, "publish: 3 published, the already published one skipped ({$s['succeeded']}/{$s['skipped']})");
    $check(str_contains($items($s, 'skipped')[0]['message'] ?? '', 'does not apply'), 'skip reason: ' . ($items($s, 'skipped')[0]['message'] ?? ''));
    $pushCol = (int) Database::scalar("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'articles' AND column_name = 'push_sent_at'") > 0;   // created on first push use
    $check(!$pushCol || (int) Database::scalar("SELECT COUNT(*) FROM articles WHERE id IN (" . implode(',', $d) . ") AND push_sent_at IS NOT NULL") === 0, 'no push notification is sent for bulk publishing');
    $check((int) Database::scalar("SELECT COUNT(*) FROM article_events WHERE action = 'publish' AND article_id IN (" . implode(',', $d) . ")") === 3, 'each change is in the story history (article_events), once');
    $s = $run($r, 'unpublish', [], ['ids' => $d]);
    $check($s['succeeded'] === 3 && $col($d[1], 'status') === 'draft', 'unpublish → draft');
    Database::execute("UPDATE articles SET status = 'pending' WHERE id = :id", [':id' => $d[2]]);
    $s = $run($r, 'draft', [], ['ids' => [$d[2]]]);
    $check($s['succeeded'] === 1 && $col($d[2], 'status') === 'draft', 'move to draft (from pending review)');
    $at = date('Y-m-d\TH:i', time() + 86400);
    $s = $run($r, 'schedule', ['at' => $at, 'every' => '15'], ['ids' => $d]);
    $t0 = strtotime((string) $col($d[0], 'published_at')); $t2 = strtotime((string) $col($d[2], 'published_at'));
    $check($s['succeeded'] === 3 && $col($d[0], 'status') === 'scheduled' && $t2 - $t0 === 1800, 'schedule, spaced by 15 minutes in the selection order');
    try { $run($r, 'schedule', ['at' => date('Y-m-d\TH:i', time() - 60)], ['ids' => $d]); $check(false, 'a time in the past is refused'); }
    catch (InvalidArgumentException $e) { $check(true, 'a schedule time in the past is refused before anything changes: ' . $e->getMessage()); }
    $s = $run($r, 'trash', [], ['ids' => array_merge($d, [$p])]);
    $check($s['succeeded'] === 4 && $col($p, 'status') === 'trash', 'move to trash (including a published story)');
    $check((int) Database::scalar("SELECT COUNT(*) FROM articles a WHERE a.id = :id AND a.status <> 'trash'", [':id' => $p]) === 0 && $r->countMatching(['q' => 'BulkSt']) === 0 && $r->countMatching(['q' => 'BulkSt', 'status' => 'trash']) === 4, '"All" no longer lists them; the Trash tab does');
    $s = $run($r, 'restore', [], ['ids' => [$d[0], $d[1]]]);
    $check($s['succeeded'] === 2 && $col($d[0], 'status') === 'draft', 'restore from the trash → draft');
    $s = $run($r, 'delete', [], ['ids' => [$d[0], $d[2], $p]]);
    $check($s['succeeded'] === 2 && $s['skipped'] === 1 && $col($d[0], 'id') !== null && $col($d[2], 'id') === null && $col($p, 'id') === null, 'permanent delete only removes stories in the trash (a draft is skipped)');
});

$test('Article field actions', static function () use ($check, $as, $admin, $author, $mkArticle, $run, $col, $cat1, $cat2) {
    $as($admin);
    $r = Registry::get('articles');
    $x = [$mkArticle('BulkF a', 'draft', null, 'Alpha, Beta'), $mkArticle('BulkF b', 'published', null, 'Beta'), $mkArticle('BulkF c')];
    Database::execute('INSERT IGNORE INTO article_category (article_id, category_id) VALUES (:a, :c)', [':a' => $x[0], ':c' => $cat2]);
    $s = $run($r, 'category', ['category_id' => (string) $cat2], ['ids' => $x]);
    $check($s['succeeded'] === 3 && (int) $col($x[0], 'category_id') === $cat2 && (int) Database::scalar('SELECT COUNT(*) FROM article_category WHERE article_id = :a AND category_id = :c', [':a' => $x[0], ':c' => $cat2]) === 0, 'change category (the new main category is not kept as an extra)');
    try { $run($r, 'category', ['category_id' => '999999'], ['ids' => $x]); $check(false, 'unknown category refused'); } catch (InvalidArgumentException) { $check(true, 'an unknown category is refused'); }
    $s = $run($r, 'author', ['author_id' => (string) $author], ['ids' => $x]);
    $check($s['succeeded'] === 3 && (int) $col($x[2], 'author_id') === $author, 'change author');
    $check((int) Database::scalar('SELECT COUNT(*) FROM article_authors WHERE article_id IN (' . implode(',', $x) . ') AND user_id = :u', [':u' => $author]) === 3
        && (int) Database::scalar('SELECT COUNT(*) FROM article_authors WHERE article_id IN (' . implode(',', $x) . ') AND user_id = :u', [':u' => $admin]) === 0, 'change author: the byline credit follows (new author credited, old one removed)');
    $s = $run($r, 'tags_add', ['tags' => 'Gamma, beta'], ['ids' => $x]);
    $check($s['succeeded'] === 3 && $col($x[0], 'meta_keywords') === 'Alpha, Beta, Gamma' && $col($x[2], 'meta_keywords') === 'Gamma, beta', 'add tags (no duplicates, case-insensitive)');
    $check((int) Database::scalar("SELECT COUNT(*) FROM article_tag at JOIN tags t ON t.id = at.tag_id WHERE at.article_id = :a AND t.slug = 'gamma'", [':a' => $x[0]]) === 1, 'tag links (article_tag) follow');
    $s = $run($r, 'tags_remove', ['tags' => 'BETA'], ['ids' => $x]);
    $check($s['succeeded'] === 3 && $col($x[0], 'meta_keywords') === 'Alpha, Gamma' && $col($x[1], 'meta_keywords') === 'Gamma', 'remove tags');
    $s = $run($r, 'feature', [], ['ids' => $x]);
    $check($s['succeeded'] === 3 && (int) $col($x[1], 'is_featured') === 1, 'feature');
    $s = $run($r, 'unfeature', [], ['ids' => [$x[1]]]);
    $check($s['succeeded'] === 1 && (int) $col($x[1], 'is_featured') === 0, 'unfeature');
    $s = $run($r, 'comments_off', [], ['ids' => $x]);
    $check($s['succeeded'] === 3 && (int) $col($x[1], 'comments_closed') === 1, 'disable comments');
    $res = App\Comments::submit($x[1], null, ['name' => 'Reader', 'email' => 'r@example.org', 'body' => 'A comment that must be refused.'], ['hash' => str_repeat('a', 64), 'user_id' => null, 'staff' => false], '203.0.113.9');
    $check(!$res['ok'] && str_contains((string) ($res['errors']['form'] ?? ''), 'closed'), 'readers cannot comment on a story with comments disabled: ' . ($res['errors']['form'] ?? ''));
    $s = $run($r, 'comments_on', [], ['ids' => [$x[1]]]);
    $check($s['succeeded'] === 1 && (int) $col($x[1], 'comments_closed') === 0, 'enable comments');
});

$test('Partial failures, retry, cancel, interruption', static function () use ($check, $as, $admin, $mkArticle, $run, $col, $mkUser, $items) {
    $as($admin);
    $r = Registry::get('articles');
    $target = $mkUser('author', 'BulkTarget');
    $x = [$mkArticle('BulkR a'), $mkArticle('BulkR b'), $mkArticle('BulkR c')];
    $job = Jobs::create($r, 'author', ['author_id' => (string) $target], ['ids' => $x]);
    Database::execute("UPDATE users SET status = 'suspended' WHERE id = :u", [':u' => $target]);     // the target becomes invalid before the run
    do { $s = Jobs::run($r, $job); } while ($s['status'] !== 'done');
    $check($s['failed'] === 3 && str_contains($items($s, 'failed')[0]['message'], 'not an active staff member'), 'every record fails with its reason: ' . $items($s, 'failed')[0]['message']);
    $check((int) $col($x[0], 'author_id') !== $target, 'failed records are unchanged');
    Database::execute("UPDATE users SET status = 'active' WHERE id = :u", [':u' => $target]);
    $retry = Jobs::retry($r, $job);
    do { $s2 = Jobs::run($r, $retry); } while ($s2['status'] !== 'done');
    $check($s2['succeeded'] === 3 && $s2['retry_of'] === $job && (int) $col($x[2], 'author_id') === $target, 'retry processes exactly the failed records');
    try { Jobs::retry($r, $retry); $check(false, 'nothing to retry'); } catch (InvalidArgumentException $e) { $check(true, 'a job without failures cannot be retried: ' . $e->getMessage()); }

    // a change that fails half-way is rolled back together with its item status (transaction per record)
    $fake = new class extends Resource {
        public function key(): string { return 'articles'; }
        public function nouns(): array { return ['article', 'articles']; }
        public function allowed(): bool { return true; }
        public function actions(): array { return ['boom' => ['label' => 'Boom']]; }
        protected function table(): string { return 'articles'; }
        public function filterSql(array $f): array { return ['1 = 1', []]; }
        public function load(array $ids): array { return self::byId('SELECT id, title, status FROM articles t WHERE id IN {in}', $ids); }
        public function states(array $row): array { return [(string) $row['status']]; }
        public function title(array $row): string { return '#' . $row['id']; }
        public function apply(array $row, string $action, array $params, int $seq): string {
            Database::execute("UPDATE articles SET title = 'CHANGED' WHERE id = :id", [':id' => $row['id']]);
            if ($seq === 2) { throw new RuntimeException('simulated failure after a partial change'); }
            return '';
        }
    };
    $job = Jobs::create($fake, 'boom', [], ['ids' => [$x[0], $x[1]]]);
    $s = Jobs::run($fake, $job);
    $check($s['succeeded'] === 1 && $s['failed'] === 1 && $col($x[0], 'title') === 'CHANGED' && $col($x[1], 'title') === 'BulkR b', 'a failure mid-change rolls back that record only (transaction per record)');

    // cancel
    $many = []; for ($i = 0; $i < 60; $i++) { $many[] = $mkArticle('BulkCancel ' . $i); }
    $job = Jobs::create($r, 'feature', [], ['ids' => $many]);
    Jobs::run($r, $job, 0.0001);                                                   // one record or a few
    $s = Jobs::cancel($r, $job);
    $done = (int) Database::scalar('SELECT COUNT(*) FROM articles WHERE is_featured = 1 AND id IN (' . implode(',', $many) . ')');
    $check($s['status'] === 'cancelled' && $s['succeeded'] === $done && $s['succeeded'] + $s['skipped'] === 60 && $done < 60, "cancel: {$s['succeeded']} done stay done, the other " . (60 - $s['succeeded']) . ' are reported as not processed');

    // an item left "running" by a dead process is reported, never guessed
    $job = Jobs::create($r, 'unfeature', [], ['ids' => [$many[0], $many[1]]]);
    Database::execute("UPDATE bulk_job_items SET status = 'running' WHERE job_id = :j AND record_id = :r", [':j' => $job, ':r' => $many[0]]);
    $s = Jobs::run($r, $job);
    $check($s['failed'] === 1 && str_contains($items($s, 'failed')[0]['message'], 'interrupted'), 'an interrupted record is reported for checking and retry');
});

$test('Duplicate processing and concurrency', static function () use ($check, $as, $admin, $mkArticle) {
    $as($admin);
    $r = Registry::get('articles');
    $ids = []; for ($i = 0; $i < 120; $i++) { $ids[] = $mkArticle('BulkConc ' . $i); }
    $job = Jobs::create($r, 'publish', [], ['ids' => array_merge($ids, $ids)]);
    $check((int) Jobs::find($job)['total'] === 120, 'the same record selected twice is one item');
    $procs = [];
    for ($k = 0; $k < 3; $k++) {
        $procs[] = proc_open([PHP_BINARY, __FILE__, '--child=' . $job, '--as=' . $admin], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes[$k], APP_ROOT);
    }
    foreach ($procs as $k => $p) { stream_get_contents($pipes[$k][1]); proc_close($p); }
    $events = (int) Database::scalar("SELECT COUNT(*) FROM article_events WHERE action = 'publish' AND article_id IN (" . implode(',', $ids) . ')');
    $s = Jobs::status($job);
    $check($s['status'] === 'done' && $s['succeeded'] === 120 && $events === 120, "3 processes ran the job at once: every story published exactly once ($events history entries)");
});

$test('Large selection (server-side batches)', static function () use ($check, $as, $admin, $opts, $cat1) {
    $as($admin);
    $n = (int) ($opts['large'] ?? 3000);
    $vals = [];
    for ($i = 0; $i < $n; $i++) { $vals[] = "('BulkLarge $i', 'bulklarge-$i-" . bin2hex(random_bytes(3)) . "', '<p>x</p>', $cat1, $admin, 'draft', NOW())"; }
    foreach (array_chunk($vals, 500) as $c) { Database::execute('INSERT INTO articles (title, slug, content, category_id, author_id, status, created_at) VALUES ' . implode(',', $c)); }
    $r = Registry::get('articles');
    $t = microtime(true);
    $job = Jobs::create($r, 'comments_off', [], ['all' => true, 'filters' => ['q' => 'BulkLarge']]);
    $created = microtime(true) - $t;
    $runs = 0;
    do { $s = Jobs::run($r, $job, 3.0); $runs++; } while ($s['status'] !== 'done' && $runs < 2000);
    $closed = (int) Database::scalar("SELECT COUNT(*) FROM articles WHERE title LIKE 'BulkLarge %' AND comments_closed = 1");
    $check($s['total'] === $n && $s['succeeded'] === $n && $closed === $n, sprintf('%s records matched by filter: job created in %.2f s, processed in %d requests of at most 3 s (%.1f s in all), every record changed', number_format($n), $created, $runs, microtime(true) - $t));
    try { Jobs::resolve($r, ['ids' => range(1, Jobs::MAX_ITEMS + 1)]); $check(false, 'limit'); } catch (InvalidArgumentException $e) { $check(true, 'selections above ' . number_format(Jobs::MAX_ITEMS) . ' are refused: ' . $e->getMessage()); }
});

$test('Comments', static function () use ($check, $as, $admin, $mkArticle, $run) {
    $as($admin);
    $r = Registry::get('comments');
    $art = $mkArticle('BulkCm story', 'published');
    $mk = static function (string $status, ?int $parent = null) use ($art): int {
        Database::execute("INSERT INTO comments (article_id, parent_id, root_id, depth, guest_name, guest_email, body, status, created_at) VALUES (:a, :p, :r, :d, 'Guest', 'g@example.org', 'Bulk comment', :s, NOW())",
            [':a' => $art, ':p' => $parent, ':r' => $parent, ':d' => $parent ? 1 : 0, ':s' => $status]);
        return Database::lastInsertId();
    };
    $c = [$mk('pending'), $mk('pending'), $mk('spam')];
    $s = $run($r, 'approve', [], ['ids' => $c]);
    $check($s['succeeded'] === 3 && (int) Database::scalar("SELECT COUNT(*) FROM comments WHERE status = 'approved' AND id IN (" . implode(',', $c) . ')') === 3, 'approve (pending and spam)');
    $check((int) Database::scalar('SELECT comment_count FROM articles WHERE id = :a', [':a' => $art]) === 3, 'the story\'s comment count is updated');
    $reply = $mk('approved', $c[0]);
    $s = $run($r, 'delete', [], ['ids' => [$c[0], $c[1]]]);
    $check($s['succeeded'] === 2, 'delete (soft, restorable)');
    $s = $run($r, 'purge', [], ['ids' => [$c[0], $c[1], $c[2]]]);
    $check($s['succeeded'] === 1 && $s['failed'] === 1 && $s['skipped'] === 1 && (int) Database::scalar('SELECT COUNT(*) FROM comments WHERE id = :i', [':i' => $c[0]]) === 1 && $reply > 0,
        'permanent delete: the deleted comment without replies is removed; the one with a reply is kept and reported; the approved one is skipped');
    $s = $run($r, 'restore', [], ['ids' => [$c[0]]]);
    $check($s['succeeded'] === 1, 'restore');
    $check((int) Database::scalar("SELECT COUNT(*) FROM comment_log WHERE comment_id = :c AND action = 'restore'", [':c' => $c[0]]) === 1, 'moderation log records the bulk change');
});

$test('Categories, tags, users, ads, messages', static function () use ($check, $as, $admin, $editor, $author, $mkArticle, $run, $mkUser) {
    $as($admin);
    Database::execute("INSERT INTO categories (name, slug, color, position, is_active, show_in_menu) VALUES ('Bulk Empty', 'bulk-empty', '#000000', 99, 1, 1)");
    $empty = Database::lastInsertId();
    $used = (int) Database::scalar('SELECT category_id FROM articles GROUP BY category_id ORDER BY COUNT(*) DESC LIMIT 1');
    $r = Registry::get('categories');
    $s = $run($r, 'deactivate', [], ['ids' => [$empty]]);
    $check($s['succeeded'] === 1 && (int) Database::scalar('SELECT is_active FROM categories WHERE id = :i', [':i' => $empty]) === 0, 'category: deactivate');
    $s = $run($r, 'delete', [], ['ids' => [$empty, $used]]);
    $check($s['succeeded'] === 1 && $s['skipped'] === 1 && !in_array(Database::scalar('SELECT id FROM categories WHERE id = :i', [':i' => $used]), [null, false], true), 'category: only empty categories are deleted, a used one is skipped');

    $r = Registry::get('tags');
    $a1 = $mkArticle('BulkTag a', 'draft', null, 'BulkT1, Keep');
    $a2 = $mkArticle('BulkTag b', 'draft', null, 'BulkT2');
    $t1 = (int) Database::scalar("SELECT id FROM tags WHERE slug = 'bulkt1'"); $t2 = (int) Database::scalar("SELECT id FROM tags WHERE slug = 'bulkt2'");
    $s = $run($r, 'merge', ['into' => 'BulkMerged'], ['ids' => [$t1, $t2]]);
    $check($s['succeeded'] === 2 && str_contains((string) Database::scalar('SELECT meta_keywords FROM articles WHERE id = :a', [':a' => $a1]), 'BulkMerged')
        && (string) Database::scalar('SELECT meta_keywords FROM articles WHERE id = :a', [':a' => $a2]) === 'BulkMerged', 'tags: merge two tags into one (stories rewritten)');
    $tm = (int) Database::scalar("SELECT id FROM tags WHERE slug = 'bulkmerged'");
    $s = $run($r, 'delete', [], ['ids' => [$tm]]);
    $check($s['succeeded'] === 1 && !str_contains((string) Database::scalar('SELECT meta_keywords FROM articles WHERE id = :a', [':a' => $a1]), 'BulkMerged'), 'tags: delete removes it from stories');

    $r = Registry::get('users');
    $u1 = $mkUser('reporter', 'BulkU1'); $u2 = $mkUser('author', 'BulkU2');
    $s = $run($r, 'suspend', [], ['ids' => [$u1, $u2, $admin]]);
    $check($s['succeeded'] === 2 && $s['skipped'] === 1 && (string) Database::scalar('SELECT status FROM users WHERE id = :i', [':i' => $admin]) === 'active', 'users: suspend; your own account is skipped');
    $s = $run($r, 'role', ['role' => 'editor'], ['ids' => [$u1]]);
    $check($s['succeeded'] === 1 && (string) Database::scalar('SELECT role FROM users WHERE id = :i', [':i' => $u1]) === 'editor', 'users: change role');
    $as($editor);
    $check(Registry::get('users') === null, 'users: an editor has no access');
    $as($author);
    $check(Registry::get('categories') === null && Registry::get('comments') === null && Registry::get('ads') === null, 'an author has no access to categories, comments or ads');
    $as($admin);

    $r = Registry::get('ads');
    Database::execute("INSERT INTO advertisements (title, placement, image, target_url, is_active, created_at) VALUES ('Bulk ad', 'footer', '/x.png', '', 1, NOW())");
    $ad = Database::lastInsertId();
    $s = $run($r, 'deactivate', [], ['ids' => [$ad]]);
    $check($s['succeeded'] === 1 && (int) Database::scalar('SELECT is_active FROM advertisements WHERE id = :i', [':i' => $ad]) === 0, 'ads: deactivate');
    $s = $run($r, 'delete', [], ['ids' => [$ad]]);
    $check($s['succeeded'] === 1 && in_array(Database::scalar('SELECT id FROM advertisements WHERE id = :i', [':i' => $ad]), [null, false], true), 'ads: delete');

    $r = Registry::get('messages');
    $m = App\ContactMessages::create(['name' => 'Bulk', 'email' => 'b@example.org', 'subject' => 'S', 'body' => 'B', 'ip' => '127.0.0.1']);
    $s = $run($r, 'read', [], ['ids' => [$m]]);
    $check($s['succeeded'] === 1 && (int) Database::scalar('SELECT is_read FROM contact_messages WHERE id = :i', [':i' => $m]) === 1, 'messages: mark read');
    $s = $run($r, 'delete', [], ['ids' => [$m]]);
    $check($s['succeeded'] === 1 && in_array(Database::scalar('SELECT id FROM contact_messages WHERE id = :i', [':i' => $m]), [null, false], true), 'messages: delete');
    $log = Database::selectOne("SELECT * FROM seo_log WHERE event = 'bulk' ORDER BY id DESC LIMIT 1");
    $check($log !== null && str_contains((string) $log['message'], 'Bulk “Delete” on 1 message'), 'every finished job is in the activity log: ' . ($log['message'] ?? 'none'));
});

// ---------------------------------------------------------------- HTTP
$base = rtrim((string) ($opts['base'] ?? ''), '/');
if ($base !== '' && isset($opts['user'], $opts['pass'])) {
    $test('HTTP endpoint: authentication, CSRF, ownership, export', static function () use ($check, $base, $opts, $as, $admin, $mkArticle, $author) {
        $jar = sys_get_temp_dir() . '/bulk-test-' . bin2hex(random_bytes(4));
        $req = static function (string $method, string $path, ?array $body = null, array $h = [], ?string $cookies = null) use ($base): array {
            $c = curl_init($base . $path);
            curl_setopt_array($c, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 120]
                + ($cookies ? [CURLOPT_COOKIEFILE => $cookies, CURLOPT_COOKIEJAR => $cookies] : []) + ($body !== null ? [CURLOPT_POSTFIELDS => $body] : []));
            $b = (string) curl_exec($c);
            return ['code' => (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE), 'type' => (string) curl_getinfo($c, CURLINFO_CONTENT_TYPE), 'body' => $b, 'json' => json_decode($b, true)];
        };
        $login = static function (string $u, string $p, string $jar) use ($req): string {
            $page = $req('GET', '/admin/login.php', null, [], $jar);
            preg_match('/name="_csrf" value="([^"]+)"/', $page['body'], $m);
            $req('POST', '/admin/login.php', ['_csrf' => $m[1] ?? '', 'identifier' => $u, 'password' => $p], [], $jar);
            preg_match('/name="admin-csrf" content="([^"]+)"/', $req('GET', '/admin/articles.php', null, [], $jar)['body'], $m2);
            return $m2[1] ?? '';
        };
        $r = $req('POST', '/admin/bulk-api.php', ['action' => 'summary', 'resource' => 'articles']);
        $check($r['code'] === 401, 'no session → 401');
        $tok = $login((string) $opts['user'], (string) $opts['pass'], $jar);
        $check($tok !== '', 'signed in');
        $r = $req('POST', '/admin/bulk-api.php', ['action' => 'summary', 'resource' => 'articles'], [], $jar);
        $check($r['code'] === 419, 'no CSRF token → 419');
        $a = $mkArticle('=cmd|calc BulkHttp', 'draft');
        $b = $mkArticle('BulkHttp two', 'draft');
        $r = $req('POST', '/admin/bulk-api.php', ['action' => 'summary', 'resource' => 'articles', 'filters' => json_encode(['q' => 'BulkHttp']), 'ids' => json_encode([$a, 99999999])], ['X-CSRF: ' . $tok], $jar);
        $check(($r['json']['count'] ?? 0) === 2 && isset($r['json']['known'][(string) $a]) && !isset($r['json']['known']['99999999']), 'summary: matching count, states, and a deleted id dropped');
        $r = $req('POST', '/admin/bulk-api.php', ['action' => 'start', 'resource' => 'articles', 'bulk_action' => 'nonsense', 'selection' => json_encode(['ids' => [$a]])], ['X-CSRF: ' . $tok], $jar);
        $check($r['code'] === 422, 'unknown action → 422');
        $r = $req('POST', '/admin/bulk-api.php', ['action' => 'start', 'resource' => 'evil', 'bulk_action' => 'delete', 'selection' => json_encode(['ids' => [$a]])], ['X-CSRF: ' . $tok], $jar);
        $check($r['code'] === 403, 'unknown section → 403');
        $r = $req('POST', '/admin/bulk-api.php', ['action' => 'start', 'resource' => 'articles', 'bulk_action' => 'feature', 'selection' => json_encode(['ids' => [$a, $b]])], ['X-CSRF: ' . $tok], $jar);
        $job = (int) ($r['json']['id'] ?? 0);
        do { $s = $req('POST', '/admin/bulk-api.php', ['action' => 'run', 'job' => (string) $job], ['X-CSRF: ' . $tok], $jar)['json']; } while (($s['status'] ?? 'done') !== 'done');
        $check(($s['succeeded'] ?? 0) === 2, 'start + run over HTTP' . (($s['succeeded'] ?? 0) === 2 ? '' : ': ' . json_encode($r['json']) . ' ' . json_encode($s)));
        // another user may not see or run this job
        Database::execute("UPDATE users SET password_hash = :h WHERE id = :u", [':h' => password_hash('Bulk-Test-1!', PASSWORD_DEFAULT), ':u' => $author]);
        $jar2 = $jar . '-b';
        $tok2 = $login((string) Database::scalar('SELECT username FROM users WHERE id = :u', [':u' => $author]), 'Bulk-Test-1!', $jar2);
        $r = $req('POST', '/admin/bulk-api.php', ['action' => 'status', 'job' => (string) $job], ['X-CSRF: ' . $tok2], $jar2);
        $check($r['code'] === 404, 'another user cannot read someone else\'s job (404)');
        $r = $req('POST', '/admin/bulk-api.php', ['action' => 'start', 'resource' => 'users', 'bulk_action' => 'suspend', 'selection' => json_encode(['ids' => [$admin]])], ['X-CSRF: ' . $tok2], $jar2);
        $check($r['code'] === 403, 'an author cannot use bulk actions on users (403)');
        $r = $req('POST', '/admin/bulk-api.php', ['action' => 'start', 'resource' => 'articles', 'bulk_action' => 'trash', 'selection' => json_encode(['ids' => [$a]])], ['X-CSRF: ' . $tok2], $jar2);
        $j2 = (int) ($r['json']['id'] ?? 0);
        $s = $req('POST', '/admin/bulk-api.php', ['action' => 'run', 'job' => (string) $j2], ['X-CSRF: ' . $tok2], $jar2)['json'];
        $check(($s['failed'] ?? 0) === 1 && (string) Database::scalar('SELECT status FROM articles WHERE id = :a', [':a' => $a]) === 'draft', 'an author cannot trash an editor\'s story: reported as failed, unchanged');
        $r = $req('POST', '/admin/bulk-api.php', ['action' => 'export', 'resource' => 'articles', 'selection' => json_encode(['all' => true, 'filters' => ['q' => 'BulkHttp']]), '_csrf' => $tok], [], $jar);
        $lines = array_values(array_filter(explode("\n", trim($r['body']))));
        $check($r['code'] === 200 && str_starts_with($r['type'], 'text/csv') && count($lines) === 3, 'export: CSV with a header and 2 rows');
         $check(str_contains($r['body'], ",'=cmd|calc BulkHttp,") || str_contains($r['body'], ",\"'=cmd|calc BulkHttp\","), 'export: a cell starting with “=” is neutralised (no spreadsheet formula)');
        @unlink($jar); @unlink($jar2);
    });
} else {
    echo "\n[HTTP endpoint] not run (pass --base, --user and --pass)\n";
}

$cleanup();
$check((int) Database::scalar("SELECT COUNT(*) FROM articles WHERE title LIKE 'Bulk%' OR title LIKE '=cmd%'") === 0, 'clean-up: no test stories are left behind');

echo "\n" . str_repeat('-', 60) . "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
