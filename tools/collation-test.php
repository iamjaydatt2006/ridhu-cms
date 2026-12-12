<?php

declare(strict_types=1);

/**
 * Collation regression test (error 1267 "Illegal mix of collations"), against the real MySQL / MariaDB server of an
 * INSTALLED disposable copy that is served over HTTP:
 *
 *   php tools/collation-test.php --yes --base=http://127.0.0.1:8099 --user=ADMIN --pass=PASSWORD \
 *       --root-user=root --root-pass=SECRET [--any-db]
 *
 * It recreates what shared hosts do: a database user without SUPER, and sessions whose collation_connection
 * (utf8mb4_unicode_ci) differs from the client character set's default (servers with collation-server and
 * skip-character-set-client-handshake; here SET GLOBAL init_connect, which only applies to non-SUPER users). On MariaDB
 * that gives bound parameters utf8mb4_general_ci and literals utf8mb4_unicode_ci. It also turns the CMS tables into a
 * legacy mix (articles in utf8mb4_general_ci, one column of tags as well). Then, connected as that user:
 *   - the session after App\Database::connect has utf8mb4_unicode_ci and parameter-vs-literal comparisons work
 *   - Articles::duplicates in ten cases (identical, similar, letter case, apostrophes, special characters, accents,
 *     Devanagari, empty optional fields, other categories, statuses incl. trash), the SEO audit, the media job queue
 *   - over HTTP (config/config.local.php points the site at the limited user for the duration): the article editor
 *     for existing and new stories, publishing through the editor (tools/package-smoke-test.php), and that a failing
 *     SEO audit no longer stops the editor
 *   - tools/db-collation.php: report, refusal without a verified backup, conversion after one, rows unchanged
 * Everything is restored afterwards (user, init_connect, collations, test rows, config.local.php).
 * The database name must contain "test" (or --any-db). Exit 1 on the first failure.
 */
if (PHP_SAPI !== 'cli') { exit(2); }
$o = getopt('', ['yes', 'base:', 'user:', 'pass:', 'root-user:', 'root-pass:', 'any-db']);
require dirname(__DIR__) . '/includes/bootstrap.php';

use App\Articles;
use App\Database;
use App\SeoAudit;

if (!isset($o['yes'], $o['base'], $o['user'], $o['pass'], $o['root-user'])) {
    fwrite(STDERR, "usage: php tools/collation-test.php --yes --base=URL --user=ADMIN --pass=PASSWORD --root-user=root --root-pass=…\n");
    exit(2);
}
$cfg = (array) config('db');
if (!isset($o['any-db']) && !str_contains((string) $cfg['name'], 'test')) { fwrite(STDERR, "The database name must contain \"test\" (or --any-db).\n"); exit(2); }
if (is_file(APP_ROOT . '/config/config.local.php')) { fwrite(STDERR, "config/config.local.php exists already; use a copy without it.\n"); exit(2); }
$base = rtrim((string) $o['base'], '/');

$pass = 0;
function ok(bool $c, string $what, string $detail = ''): void
{
    global $pass;
    if (!$c) { fwrite(STDERR, "FAIL: $what" . ($detail !== '' ? "\n      " . substr(preg_replace('/\s+/', ' ', $detail), 0, 700) : '') . "\n"); throw new RuntimeException('test failed'); }
    $pass++;
    echo "ok   $what\n";
}
function http(string $url, ?array $post = null, ?string $jar = null): array
{
    $c = curl_init($url);
    $h = [];
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $l) use (&$h): int { if (str_contains($l, ':')) { [$k, $v] = explode(':', $l, 2); $h[strtolower(trim($k))] = trim($v); } return strlen($l); }]);
    if ($jar !== null) { curl_setopt_array($c, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]); }
    if ($post !== null) { curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post)); }
    $b = (string) curl_exec($c);
    return ['code' => (int) curl_getinfo($c, CURLINFO_HTTP_CODE), 'body' => $b, 'headers' => $h];
}
/** Point App\Database at other credentials (the class keeps one connection per process). */
function reconnect(array $c): void
{
    $r = new ReflectionClass(Database::class);
    $r->getProperty('pdo')->setValue(null, null);
    Database::connect($c);
}
$dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $cfg['host'], (int) ($cfg['port'] ?? 3306), $cfg['name']);
$root = new PDO($dsn, (string) $o['root-user'], (string) ($o['root-pass'] ?? ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$ver = (string) $root->query('SELECT VERSION()')->fetchColumn();
$maria = stripos($ver, 'mariadb') !== false;
echo "server: $ver\n";

$user = 'ridhu_coll_' . bin2hex(random_bytes(3));
$upass = 'Coll-' . bin2hex(random_bytes(12));
$limited = ['host' => $cfg['host'], 'port' => (int) ($cfg['port'] ?? 3306), 'name' => $cfg['name'], 'user' => $user, 'pass' => $upass, 'charset' => 'utf8mb4'];
$oldInit = (string) $root->query('SELECT @@GLOBAL.init_connect')->fetchColumn();
$made = [];
$local = APP_ROOT . '/config/config.local.php';
$legacy = false;
$exit = 0;

/** Order-independent content hash of a table (to prove that a conversion changed no value). */
$content = static function (PDO $p, string $t): string {
    $acc = 0;
    foreach ($p->query("SELECT * FROM `$t`", PDO::FETCH_NUM) as $r) { $acc = ($acc + hexdec(substr(sha1(json_encode($r)), 0, 13))) % 0x3FFFFFFFFFFFFF; }
    return dechex($acc);
};

try {
    // ---------------------------------------------------------------- the hosting conditions
    // an account without CREATE USER / SUPER (a local test server): the site's own user, without the init command
    $simulated = true;
    try {
        foreach (['%', 'localhost'] as $hostPart) {
            $root->exec("CREATE USER '$user'@'$hostPart' IDENTIFIED BY " . $root->quote($upass));
            $root->exec("GRANT ALL PRIVILEGES ON `" . str_replace('`', '', (string) $cfg['name']) . "`.* TO '$user'@'$hostPart'");
        }
        $root->exec("SET GLOBAL init_connect = 'SET collation_connection = utf8mb4_unicode_ci'");
    } catch (PDOException $e) {
        $simulated = false;
        foreach (['%', 'localhost'] as $hostPart) { try { $root->exec("DROP USER '$user'@'$hostPart'"); } catch (Throwable) {} }
        $user = (string) $o['root-user'];
        $upass = (string) ($o['root-pass'] ?? '');
        $limited['user'] = $user;
        $limited['pass'] = $upass;
        echo "     note: this account cannot create users or set init_connect (" . mb_substr($e->getMessage(), 0, 80) . "); the hosting session is not simulated here\n";
    }
    $raw = new PDO($dsn, $user, $upass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
    $sess = $raw->query('SELECT @@character_set_client, @@collation_connection')->fetch(PDO::FETCH_NUM);
    $st = $raw->prepare("SELECT COLLATION(?), COLLATION('')");
    $st->execute(['x']);
    [$pColl, $lColl] = $st->fetch(PDO::FETCH_NUM);
    $st->closeCursor();
    $repro = '';
    try { $s2 = $raw->prepare("SELECT (? <> '')"); $s2->execute(['x']); $s2->closeCursor(); } catch (PDOException $e) { $repro = $e->getMessage(); }
    echo "     plain connection as the limited user: client {$sess[0]}, collation_connection {$sess[1]}; parameter $pColl, literal $lColl\n";
    if ($maria && str_contains($repro, '1267')) {
        ok($pColl !== $lColl, 'the reported error is reproduced on MariaDB without the fix (parameter ' . $pColl . ' vs literal ' . $lColl . ')', $repro);
    } elseif ($maria && $pColl !== $lColl) {
        // e.g. stock MariaDB 11.8: parameters get utf8mb4_uca1400_ai_ci, which this version compares with unicode_ci
        echo "     the collations differ (parameter $pColl, literal $lColl) but this server version resolves the mix: " . ($repro === '' ? 'no error' : $repro) . "\n";
    } else {
        echo '     ' . ($maria ? 'not simulated on this server' : 'MySQL gives parameters the connection collation') . ': the error does not occur here (' . ($repro === '' ? 'no error' : $repro) . ")\n";
    }
    $raw = null;

    // legacy mix of collations, as found on databases created by other tools
    $before = ['articles' => $content($root, 'articles'), 'tags' => $content($root, 'tags')];
    $root->exec('ALTER TABLE articles CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci');
    $root->exec('ALTER TABLE tags MODIFY name VARCHAR(' . (int) $root->query("SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tags' AND COLUMN_NAME = 'name'")->fetchColumn() . ') CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL');
    $legacy = true;
    ok($content($root, 'articles') === $before['articles'], 'legacy mix set up (articles and tags.name in utf8mb4_general_ci), no value changed');

    // ---------------------------------------------------------------- the CMS's own connection as that user
    reconnect($limited);
    $row = Database::selectOne('SELECT @@character_set_client c, @@collation_connection k');
    ok($row['c'] === 'utf8mb4' && $row['k'] === Database::COLLATION, 'App\Database sets the session to utf8mb4 / ' . Database::COLLATION . ' (after the server\'s own init command)', json_encode($row));
    ok((int) Database::scalar("SELECT (:h <> '')", [':h' => 'x']) === 1, 'a bound parameter compared with a string literal works');
    ok((int) Database::scalar("SELECT COUNT(*) FROM articles WHERE title = :t OR :x = 'y'", [':t' => '-none-', ':x' => 'y']) >= 0, 'a legacy (general_ci) column and parameter/literal comparisons in one query work');

    // ---------------------------------------------------------------- duplicate detection, ten cases
    $tag = bin2hex(random_bytes(3));
    $admin = (int) Database::scalar("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1");
    $cats = array_map('intval', array_column(Database::select('SELECT id FROM categories ORDER BY id LIMIT 2'), 'id'));
    $catB = $cats[1] ?? $cats[0];
    $add = static function (string $title, string $content, string $status = 'draft', string $meta = '', ?int $cat = null) use ($admin, $cats, &$made, $tag): int {
        Database::execute("INSERT INTO articles (title, slug, content, author_id, category_id, status, meta_desc, content_hash) VALUES (:t, :s, :c, :a, :cat, :st, :m, :h)",
            [':t' => $title, ':s' => 'coll-' . $tag . '-' . count($made), ':c' => $content, ':a' => $admin, ':cat' => $cat ?? $cats[0], ':st' => $status, ':m' => $meta !== '' ? $meta : null,
             ':h' => trim(App\Seo::plain($content)) !== '' ? App\Seo::contentHash($content) : null]);
        return $made[] = Database::lastInsertId();
    };
    $ids = static fn (array $d): array => array_map(static fn (array $x): int => $x['id'], $d);
    $reasons = static fn (array $d, int $id): string => (string) (array_values(array_filter($d, static fn (array $x): bool => $x['id'] === $id))[0]['reason'] ?? '');

    $a1 = $add("Collation Test Alpha Story $tag", "<p>Alpha body $tag one.</p>");
    $a2 = $add("Collation Test Alpha Story $tag", "<p>Alpha body $tag two.</p>", 'published');
    $d = Articles::duplicates("Collation Test Alpha Story $tag", "<p>New text $tag.</p>", $a1);
    ok(in_array($a2, $ids($d), true) && $reasons($d, $a2) === 'same headline', '1. identical headline is found');
    $d = Articles::duplicates("Collation Test Alpha Stories $tag", "<p>Other $tag.</p>");
    ok(!array_intersect([$a1, $a2], $ids($d)), '2. a similar but different headline is not a duplicate');
    $d = Articles::duplicates("COLLATION test alpha STORY $tag", "<p>Other $tag.</p>");
    ok(count(array_intersect([$a1, $a2], $ids($d))) === 2 && $reasons($d, $a2) === 'same headline', '3. different capitalization is found');
    $ap = $add("O'Brien's \"Special\" Report $tag", "<p>Apostrophes $tag.</p>");
    $d = Articles::duplicates("O'Brien's \"Special\" Report $tag", '');
    ok($ids($d) === [$ap], "4. apostrophes and quotes");
    $sp = $add("Rs 18.25 Crore & 50% — “Quoted” <b>; DROP TABLE x; -- $tag", "<p>Special $tag.</p>");
    $d = Articles::duplicates("Rs 18.25 Crore & 50% — “Quoted” <b>; DROP TABLE x; -- $tag", '');
    ok($ids($d) === [$sp], '5. special characters (&, %, dashes, curly quotes, SQL text)');
    $ac = $add("Café Résumé Naïve $tag", "<p>Accents $tag.</p>");
    $d = Articles::duplicates("Cafe Resume Naive $tag", '');
    ok($ids($d) === [$ac] && str_contains($reasons($d, $ac), 'ignoring case and accents'), '6. accented characters match their plain letters (the column collation), with that reason', json_encode($d));
    $d = Articles::duplicates("Café Résumé Naïve $tag", '');
    ok($ids($d) === [$ac] && $reasons($d, $ac) === 'same headline', '6b. the same accented headline: "same headline"');
    $hi = $add("नमस्ते दुनिया 😀 समाचार $tag", "<p>यूनिकोड $tag</p>");
    $d = Articles::duplicates("नमस्ते दुनिया 😀 समाचार $tag", '');
    ok($ids($d) === [$hi], '7. Devanagari and emoji');
    $body = "<p>Shared body text for the duplicate test $tag.</p>";
    $e1 = $add("Empty fields one $tag", $body);
    $d = Articles::duplicates("Different headline $tag", $body, 0, '');
    ok(in_array($e1, $ids($d), true) && $reasons($d, $e1) === 'same article text', '8. empty optional fields: the same text is found, an empty description matches nothing');
    $d = Articles::duplicates("Nothing like it $tag", '', 0, '');
    ok(array_intersect($made, $ids($d)) === [], '8b. empty text and empty description match nothing');
    $m1 = $add("Meta one $tag", "<p>m1 $tag</p>", 'draft', "A shared meta description $tag");
    $d = Articles::duplicates("Meta two $tag", "<p>m2 $tag</p>", 0, "A shared meta description $tag");
    ok(in_array($m1, $ids($d), true) && $reasons($d, $m1) === 'same meta description', '8c. the same meta description is found');
    $c2 = $add("Category Story $tag", "<p>c $tag</p>", 'published', '', $catB);
    $d = Articles::duplicates("Category Story $tag", '', 0);
    ok(in_array($c2, $ids($d), true), '9. a story in another category is still a duplicate');
    $st = [];
    foreach (['draft', 'pending', 'scheduled', 'published', 'trash'] as $status) { $st[$status] = $add("Status Story $tag", "<p>s $status $tag</p>", $status); }
    $d = Articles::duplicates("Status Story $tag", '', 0);
    ok(!in_array($st['trash'], $ids($d), true) && count(array_intersect([$st['draft'], $st['pending'], $st['scheduled'], $st['published']], $ids($d))) === 4, '10. every status but trash is compared');
    $idx = Articles::duplicateIndex();
    $d = Articles::duplicates("Collation Test Alpha Story $tag", "<p>New $tag.</p>", $a1, '', $idx);
    ok(in_array($a2, $ids($d), true), 'the in-memory index (SEO audit of many stories) finds the same duplicate');

    $audit = SeoAudit::article(Database::selectOne('SELECT * FROM articles WHERE id = :i', [':i' => $a1]), $a1);
    ok((bool) array_filter($audit, static fn (array $f): bool => str_contains($f['msg'], 'Possible duplicate of #' . $a2)), 'the SEO audit runs and reports the duplicate');

    // the media job queue: a failing job sets finished_at (the query compared a parameter with a literal)
    $hasJobs = (bool) Database::scalar("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'media_jobs'");
    if ($hasJobs) {
        Database::execute("INSERT INTO media_jobs (type, media_id, payload, status, attempts, max_attempts, available_at, created_at) VALUES ('coll-test-unknown', NULL, '{}', 'pending', 0, 1, NOW(), NOW())");
        $jid = Database::lastInsertId();
        Database::execute("UPDATE media_jobs SET available_at = DATE_ADD(NOW(), INTERVAL 1 DAY) WHERE status = 'pending' AND id <> :i", [':i' => $jid]);
        App\MediaJobs::run(5, 10.0);
        $j = Database::selectOne('SELECT status, finished_at FROM media_jobs WHERE id = :i', [':i' => $jid]);
        Database::execute('DELETE FROM media_jobs WHERE id = :i', [':i' => $jid]);
        Database::execute("UPDATE media_jobs SET available_at = NOW() WHERE status = 'pending'");
        ok($j['status'] === 'failed' && $j['finished_at'] !== null, 'a failed media job is closed with its finish time (no 1267)', json_encode($j));
    }

    // ---------------------------------------------------------------- over HTTP, the site as the limited user
    file_put_contents($local, "<?php\n\$c = require __DIR__ . '/config.php';\n\$c['db']['user'] = " . var_export($user, true) . ";\n\$c['db']['pass'] = " . var_export($upass, true) . ";\nreturn \$c;\n");
    @chmod($local, 0640);
    if (function_exists('opcache_reset')) { @opcache_reset(); }
    $appErrors = static fn (): array => array_values(array_filter(array_map(static fn (string $l): mixed => json_decode($l, true), (array) @file(App\AppErrors::file(), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)), 'is_array'));   // records in storage/logs/app-errors.log
    $errBefore = count($appErrors());
    $jar = (string) tempnam(sys_get_temp_dir(), 'coll');
    $l = http($base . '/admin/login.php', null, $jar);
    preg_match('/name="_csrf" value="([^"]+)"/', $l['body'], $m);
    http($base . '/admin/login.php', ['_csrf' => html_entity_decode($m[1] ?? ''), 'identifier' => $o['user'], 'password' => $o['pass']], $jar);
    $existing = array_map('intval', array_column(Database::select("SELECT id FROM articles WHERE id NOT IN (" . implode(',', $made) . ") AND status <> 'trash' ORDER BY id DESC LIMIT 15"), 'id'));
    $bad = [];
    foreach (array_merge($existing, [$a1, $a2, $ac, $hi, $st['scheduled'], $st['pending']]) as $id) {
        $r = http($base . '/admin/article-edit.php?id=' . $id, null, $jar);
        if ($r['code'] !== 200 || !str_contains($r['body'], 'name="title"')) { $bad[] = "$id: HTTP {$r['code']}" . (isset($r['headers']['x-error-ref']) ? ' ref ' . $r['headers']['x-error-ref'] : ''); }
    }
    ok($bad === [], 'the article editor opens for ' . (count($existing) + 6) . ' stories (existing ones and the test cases) with the limited user and legacy collations', implode('; ', $bad));
    $r = http($base . '/admin/article-edit.php?id=' . $a1, null, $jar);
    ok(str_contains($r['body'], 'Possible duplicate of #' . $a2), 'the editor\'s SEO panel shows the duplicate warning');
    ok(count($appErrors()) === $errBefore, 'no application error was recorded while editing');
    $smoke = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(APP_ROOT . '/tools/package-smoke-test.php') . ' ' . escapeshellarg($base) . ' --user=' . escapeshellarg((string) $o['user'])
        . ' --pass=' . escapeshellarg((string) $o['pass']) . ' --tag=coll' . $tag . ' 2>&1; echo "exit=$?"');
    ok(str_contains((string) $smoke, 'exit=0'), 'a new story is written, saved, published and shown through the editor (tools/package-smoke-test.php)', (string) $smoke);
    if (preg_match('/^RESULT (\S+)/m', (string) $smoke, $sm)) {
        foreach (Database::select('SELECT id FROM articles WHERE slug = :s', [':s' => $sm[1]]) as $x) { $made[] = (int) $x['id']; }
    }

    // a failing SEO audit no longer stops the editor
    $root->exec('ALTER TABLE articles RENAME COLUMN content_hash TO content_hash_off');
    try {
        $r = http($base . '/admin/article-edit.php?id=' . $a2, null, $jar);
        ok($r['code'] === 200 && str_contains($r['body'], 'name="title"') && preg_match('/The SEO checks could not run this time \(error reference ([0-9A-F]{8})\)/', $r['body'], $rm) === 1,
            'with a broken duplicate query the editor still opens, and the SEO panel names the error reference', 'HTTP ' . $r['code']);
        ok(array_filter($appErrors(), static fn (array $r): bool => ($r['ref'] ?? '') === $rm[1]) !== [], 'that failure is recorded under its reference');
    } finally {
        $root->exec('ALTER TABLE articles RENAME COLUMN content_hash_off TO content_hash');
    }
    @unlink($local);

    // ---------------------------------------------------------------- tools/db-collation.php
    reconnect($cfg);
    $run = static fn (string $args): array => [(string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(APP_ROOT . '/tools/db-collation.php') . ' ' . $args . ' 2>&1; echo "exit=$?"')];
    [$rep] = $run('');
    ok(str_contains($rep, 'table  articles: utf8mb4_general_ci') && str_contains($rep, 'tags.name') && str_contains($rep, 'Nothing was changed') && str_contains($rep, 'exit=1'), 'db-collation.php lists the legacy table and column and changes nothing', $rep);
    [$rep] = $run('--fix --backup=999999');
    ok(str_contains($rep, 'Not converted') && str_contains($rep, 'exit=2'), '--fix without a valid backup is refused', $rep);
    $bk = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(APP_ROOT . '/tools/backup.php') . ' create --scope=database --name=' . escapeshellarg('Before collation fix') . ' 2>&1');
    ok(preg_match('/Backup #(\d+) completed and verified/', $bk, $bm) === 1, 'a verified database backup is made', $bk);
    $rows = ['articles' => (int) $root->query('SELECT COUNT(*) FROM articles')->fetchColumn(), 'tags' => (int) $root->query('SELECT COUNT(*) FROM tags')->fetchColumn()];
    $hashA = $content($root, 'articles');
    [$rep] = $run('--fix --backup=' . $bm[1]);
    ok(str_contains($rep, 'converted articles') && str_contains($rep, 'converted tags') && str_contains($rep, 'now uses') && str_contains($rep, 'exit=0'), '--fix with that backup converts the two tables', $rep);
    $legacy = false;
    ok($content($root, 'articles') === $hashA && (int) $root->query('SELECT COUNT(*) FROM articles')->fetchColumn() === $rows['articles'] && (int) $root->query('SELECT COUNT(*) FROM tags')->fetchColumn() === $rows['tags'], 'no row and no value changed');
    $coll = $root->query("SELECT GROUP_CONCAT(DISTINCT COLLATION_NAME) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('articles','tags') AND COLLATION_NAME IS NOT NULL")->fetchColumn();
    $keys = (int) $root->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'articles'")->fetchColumn();
    $fks = (int) $root->query("SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'articles'")->fetchColumn();
    ok($coll === Database::COLLATION && $keys > 0 && $fks > 0, "articles and tags are $coll again; indexes ($keys entries) and foreign keys ($fks) kept");
    [$rep] = $run('');
    ok(str_contains($rep, 'Every Ridhu CMS table and text column uses') && str_contains($rep, 'exit=0'), 'the report is clean');
    shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(APP_ROOT . '/tools/backup.php') . ' delete ' . (int) $bm[1] . ' 2>&1');
} catch (Throwable $e) {
    if ($e->getMessage() !== 'test failed') { fwrite(STDERR, 'ERROR: ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n"); }
    $exit = 1;
} finally {
    @unlink($local);
    if ($simulated ?? false) {
        try { $root->exec('SET GLOBAL init_connect = ' . $root->quote($oldInit)); } catch (Throwable) {}
        foreach (['%', 'localhost'] as $hostPart) { try { $root->exec("DROP USER '$user'@'$hostPart'"); } catch (Throwable) {} }
    }
    if ($legacy) {
        $root->exec('ALTER TABLE articles CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $root->exec('ALTER TABLE tags MODIFY name VARCHAR(' . (int) $root->query("SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tags' AND COLUMN_NAME = 'name'")->fetchColumn() . ') CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL');
    }
    if ($made !== []) {
        // with foreign key checks on, so every table that refers to these stories follows its ON DELETE rule (rows
        // removed or set to NULL) and no orphan is left behind
        $in = implode(',', array_map('intval', $made));
        foreach (['article_category', 'article_tag', 'article_authors', 'article_revisions', 'article_events', 'article_activity_logs'] as $t) { try { $root->exec("DELETE FROM `$t` WHERE article_id IN ($in)"); } catch (Throwable) {} }
        try { $root->exec("DELETE FROM articles WHERE id IN ($in)"); } catch (Throwable $e) { fwrite(STDERR, 'cleanup: ' . $e->getMessage() . "\n"); }
    }
}
echo $exit === 0 ? "\n$pass checks passed\n" : "\nFAILED after $pass checks\n";
exit($exit);
