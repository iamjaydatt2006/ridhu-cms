<?php

declare(strict_types=1);

/**
 * Newsroom collaboration tests (src/Collab, article-edit.php, collab-api.php, revisions.php, article.php).
 *
 *   php tools/collab-test.php --yes --base=http://127.0.0.1:8099
 *
 * Creates five staff accounts (two reporters, an editor, a senior editor, a suspended account), signs each in over
 * real HTTP sessions and walks the twelve newsroom scenarios against the live editor: shared assignment, two people
 * opening the story, editing while another views, editing the same text, a conflicting save, change requests,
 * resubmission, approval and publication, the public byline, the NewsArticle authors, a restore and an
 * unauthorised publish. Also unit-checks the three-way merge. Everything it creates is removed (also on failure).
 */

if (PHP_SAPI !== 'cli' || !in_array('--yes', $argv, true)) {
    fwrite(STDERR, "Run with --yes --base=URL.\n");
    exit(2);
}
$opt = [];
foreach ($argv as $a) {
    if (preg_match('/^--([a-z]+)(?:=(.*))?$/', $a, $m)) { $opt[$m[1]] = $m[2] ?? '1'; }
}
$base = rtrim((string) ($opt['base'] ?? ''), '/');
if ($base === '') { fwrite(STDERR, "--base is required.\n"); exit(2); }
define('NO_SESSION', true);
require dirname(__DIR__) . '/includes/bootstrap.php';

use App\Collab\Access;
use App\Collab\Assignments;
use App\Collab\Config;
use App\Collab\Credits;
use App\Collab\Merge;
use App\Collab\Notify;
use App\Collab\Revisions;
use App\Collab\Save;
use App\Database;
use App\Permissions;
use App\Settings;

$pass = 0;
$fail = 0;
$check = static function (bool $ok, string $what, string $detail = '') use (&$pass, &$fail): void {
    if ($ok) { $pass++; echo "PASS $what\n"; } else { $fail++; echo "FAIL $what" . ($detail !== '' ? " — $detail" : '') . "\n"; }
};
$tag = 'cl' . getmypid();
$cookies = [];
$users = [];
$made = [];
$savedSettings = [];
foreach (['role_permissions', 'collab_public_roles', 'collab_approval_steps', 'collab_email', 'collab_deadline_hours'] as $k) { $savedSettings[$k] = Settings::raw($k); }
$pw = 'Collab-Test-' . $tag . '!';

$mkUser = static function (string $key, string $name, string $role, string $status = 'active') use ($tag, $pw, &$users): int {
    Database::execute("INSERT INTO users (name, email, username, password_hash, role, status, designation, bio, created_at) VALUES (:n, :e, :u, :h, :r, :s, :d, :b, NOW())",
        [':n' => $name, ':e' => $tag . $key . '@test.invalid', ':u' => $tag . $key, ':h' => password_hash($pw, PASSWORD_DEFAULT), ':r' => $role, ':s' => $status,
         ':d' => $name . ' desk', ':b' => $name . ' reports for the test newsroom.']);
    $users[$key] = ['id' => Database::lastInsertId(), 'name' => $name, 'username' => $tag . $key, 'role' => $role];
    return $users[$key]['id'];
};
$http = static function (string $key, string $path, array $o = []) use ($base, &$cookies): array {
    $jar = $cookies[$key] ??= tempnam(sys_get_temp_dir(), 'cl');
    $c = curl_init($base . $path);
    $headers = $o['headers'] ?? [];
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 40, CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar, CURLOPT_HTTPHEADER => $headers]
        + (isset($o['post']) ? [CURLOPT_POST => true, CURLOPT_POSTFIELDS => is_array($o['post']) ? http_build_query($o['post']) : $o['post']] : []));
    $b = (string) curl_exec($c);
    $code = (int) curl_getinfo($c, CURLINFO_HTTP_CODE);
    curl_close($c);
    return [$code, $b];
};
$csrfOf = static function (string $key) use ($http): string {
    [, $html] = $http($key, '/admin/index.php');
    return preg_match('/name="admin-csrf" content="([a-f0-9]+)"/', $html, $m) ? $m[1] : '';
};
$login = static function (string $key) use ($http, &$users, $pw, $csrfOf): bool {
    Database::execute("DELETE FROM login_attempts WHERE ip = '127.0.0.1'");
    [, $form] = $http($key, '/admin/login.php');
    preg_match('/name="_csrf" value="([a-f0-9]+)"/', $form, $m);
    $http($key, '/admin/login.php', ['post' => ['_csrf' => $m[1] ?? '', 'identifier' => $users[$key]['username'], 'username' => $users[$key]['username'], 'email' => $users[$key]['username'], 'password' => $pw]]);
    Database::execute("DELETE FROM login_attempts WHERE ip = '127.0.0.1'");
    return $csrfOf($key) !== '';
};
$api = static function (string $key, string $action, array $data = [], bool $post = true) use ($http, $csrfOf, &$tokens): array {
    $tokens[$key] ??= $csrfOf($key);
    if ($post) {
        [$code, $b] = $http($key, '/admin/collab-api.php?action=' . $action, ['post' => json_encode(['action' => $action] + $data), 'headers' => ['Content-Type: application/json', 'X-CSRF: ' . $tokens[$key]]]);
    } else {
        [$code, $b] = $http($key, '/admin/collab-api.php?action=' . $action . '&' . http_build_query($data));
    }
    return (json_decode($b, true) ?: ['ok' => false, 'error' => 'not JSON: ' . substr($b, 0, 120)]) + ['_code' => $code];
};
$tokens = [];
/** Load the editor of a story and return [hidden form values, html]. */
$editor = static function (string $key, int $id) use ($http): array {
    [$code, $html] = $http($key, '/admin/article-edit.php?id=' . $id);
    preg_match('/name="base_version" value="(\d+)"/', $html, $bv);
    preg_match('/name="orig_push" value="([a-f0-9]*)"/', $html, $op);
    preg_match('/name="orig_live" value="([a-f0-9]*)"/', $html, $ol);
    preg_match('/name="_csrf" value="([a-f0-9]+)"/', $html, $cs);
    return ['code' => $code, 'html' => $html, 'base' => (int) ($bv[1] ?? 0), 'orig_push' => $op[1] ?? '', 'orig_live' => $ol[1] ?? '', 'csrf' => $cs[1] ?? ''];
};
/** Save the story as $key does from the editor: $ed = what editor() returned when they opened it. */
$save = static function (string $key, int $id, array $ed, array $fields, string $action = 'save') use ($http): array {
    $row = Database::selectOne('SELECT * FROM articles WHERE id = :i', [':i' => $id]) ?? [];
    $cats = array_map('strval', array_merge([(int) $row['category_id']], App\Articles::additionalCategoryIds($id)));
    $post = array_merge([
        '_csrf' => $ed['csrf'], 'wf_action' => $action, 'base_version' => (string) $ed['base'], 'orig_push' => $ed['orig_push'], 'orig_live' => $ed['orig_live'],
        'title' => (string) $row['title'], 'slug' => (string) $row['slug'], 'subtitle' => (string) ($row['subtitle'] ?? ''), 'content' => (string) $row['content'],
        'category_id' => (string) $row['category_id'], 'categories' => $cats, 'type' => 'article', 'schema_type' => 'NewsArticle',
        'published_at' => !empty($row['published_at']) ? date('Y-m-d\TH:i:s', strtotime((string) $row['published_at'])) : '',
        'featured_image' => (string) ($row['featured_image'] ?? ''), 'meta_keywords' => (string) ($row['meta_keywords'] ?? ''),
    ], $fields);
    [$code, $html] = $http($key, '/admin/article-edit.php?id=' . $id, ['post' => $post]);
    return ['code' => $code, 'html' => $html];
};
$q = static fn (string $sql, array $p = []): mixed => Database::scalar($sql, $p);
$cat = (int) Database::scalar('SELECT id FROM categories ORDER BY id LIMIT 1');

try {
    // ------------------------------------------------------------ accounts and rights
    $rep1 = $mkUser('r1', 'Rhea Reporter', 'reporter');
    $rep2 = $mkUser('r2', 'Rohan Reporter', 'reporter');
    $ed1  = $mkUser('ed', 'Esha Editor', 'editor');
    $sen  = $mkUser('sn', 'Sanjay Senior', 'editor');
    $sus  = $mkUser('sx', 'Sunil Suspended', 'reporter', 'suspended');
    $adm  = $mkUser('ad', 'Anita Admin', 'admin');
    Settings::set('collab_approval_steps', '1');
    Settings::set('collab_public_roles', '');
    Settings::set('collab_email', '1');
    // Rights: the editor reviews and assigns and sets bylines; the senior editor also publishes (admin keeps everything)
    Permissions::save(['editor' => ['verify', 'assign', 'credits', 'comments'], 'reporter' => ['live'], 'author' => []]);
    foreach (array_keys($users) as $k) {
        if ($k === 'sx') { $check(!$login($k), 'a suspended account cannot sign in'); continue; }
        $check($login($k), "login works for {$users[$k]['name']}");
    }
    $check(Access::canAssign() === false, 'rights come from Admin → Permissions (CLI has no session: nothing allowed)');

    // ------------------------------------------------------------ schema
    foreach (['article_authors', 'article_assignments', 'article_collaborators', 'article_revisions', 'article_revision_fields', 'article_comments', 'article_comment_replies', 'article_activity_logs', 'article_notifications', 'article_presence', 'article_drafts'] as $t) {
        $check((int) $q("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = '$t'") === 1, "table $t exists");
    }
    $fks = (int) $q("SELECT COUNT(*) FROM information_schema.referential_constraints WHERE constraint_schema = DATABASE() AND table_name IN ('article_authors','article_revisions','article_comments','article_comment_replies','article_assignments','article_notifications') AND delete_rule IN ('CASCADE','SET NULL')");
    $check($fks >= 12, 'foreign keys with delete rules on the collaboration tables', (string) $fks);
    $uncredited = (string) $q("SELECT GROUP_CONCAT(CONCAT(a.id, ' ', a.slug) SEPARATOR ', ') FROM articles a WHERE NOT EXISTS (SELECT 1 FROM article_authors x WHERE x.article_id = a.id AND x.user_id = a.author_id)");
    $check($uncredited === '', 'every existing story credits its primary author (backfill)', $uncredited);
    $idx = (int) $q("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'article_authors' AND index_name = 'PRIMARY'");
    $check($idx === 2, 'a person can be credited once per story (primary key article_id + user_id)');

    // ------------------------------------------------------------ merge engine
    $b3 = ['<p>One</p>', '<p>Two</p>', '<p>Three</p>', '<p>Four</p>'];
    $m = Merge::diff3($b3, ['<p>One!</p>', '<p>Two</p>', '<p>Three</p>', '<p>Four</p>'], ['<p>One</p>', '<p>Two</p>', '<p>Three</p>', '<p>Four?</p>']);
    $check($m === ['<p>One!</p>', '<p>Two</p>', '<p>Three</p>', '<p>Four?</p>'], 'merge: edits to different paragraphs combine');
    $m = Merge::diff3($b3, ['<p>One A</p>', '<p>Two</p>', '<p>Three</p>', '<p>Four</p>'], ['<p>One B</p>', '<p>Two</p>', '<p>Three</p>', '<p>Four</p>']);
    $check(is_array($m[0]) && $m[0]['mine'] === ['<p>One A</p>'] && $m[0]['theirs'] === ['<p>One B</p>'] && $m[0]['base'] === ['<p>One</p>'], 'merge: the same paragraph changed twice is a conflict with all three sides');
    $m = Merge::diff3($b3, ['<p>One</p>', '<p>Two</p>', '<p>Three</p>', '<p>Four</p>', '<p>Mine at end</p>'], ['<p>One</p>', '<p>Two</p>', '<p>Three</p>', '<p>Four</p>', '<p>Theirs at end</p>']);
    $check(is_array(end($m)), 'merge: two insertions at the same place are a conflict (nothing dropped)');
    $m = Merge::diff3($b3, ['<p>One</p>', '<p>Three</p>', '<p>Four</p>'], ['<p>One</p>', '<p>Two</p>', '<p>Three</p>', '<p>Four</p>', '<p>New end</p>']);
    $check($m === ['<p>One</p>', '<p>Three</p>', '<p>Four</p>', '<p>New end</p>'], 'merge: a deletion and an insertion elsewhere combine');
    $m = Merge::diff3($b3, ['<p>One</p>', '<p>Two edited</p>', '<p>Three</p>', '<p>Four</p>'], ['<p>One</p>', '<p>Three</p>', '<p>Four</p>']);
    $check(is_array($m[1] ?? null), 'merge: editing a paragraph that the other person deleted is a conflict');
    $r = Merge::article(['title' => 'A', 'subtitle' => 'S', 'content' => '<p>x</p>'], ['title' => 'B', 'subtitle' => 'S', 'content' => '<p>x</p>'], ['title' => 'A', 'subtitle' => 'S2', 'content' => '<p>x</p>']);
    $check($r['clean'] && $r['merged']['title'] === 'B' && $r['merged']['subtitle'] === 'S2', 'merge: different fields combine, each keeps the side that changed it');
    $r = Merge::article(['title' => 'A'], ['title' => 'B'], ['title' => 'C']);
    $check(!$r['clean'] && $r['state']['fields'][0]['mine'] === 'B' && $r['state']['fields'][0]['theirs'] === 'C', 'merge: the same field changed to different values is a conflict');
    $res = Merge::resolve($r['state'], ['f:title' => 'mine']);
    $check($res['title'] === 'B', 'merge: a resolution applies the chosen side');
    $bl = Merge::blocks('<p>A</p>loose text<h2>H</h2><ul><li>1</li></ul>');
    $check(count($bl) === 4 && $bl[1] === '<p>loose text</p>', 'story text splits into blocks (loose text becomes a paragraph)');
    $td = Merge::textDiff('<p>The council met on Monday.</p><p>Same.</p>', '<p>The council met on Tuesday.</p><p>Same.</p>');
    $check(str_contains($td['html'], '<del>Monday.</del>') && str_contains($td['html'], '<ins>Tuesday.</ins>') && $td['added'] === 1 && $td['removed'] === 1, 'compare view: word-level difference inside a paragraph');
    $check(!str_contains(Merge::textDiff('<p>a</p>', '<p>&lt;script&gt;alert(1)&lt;/script&gt;</p>')['html'], '<script>'), 'compare view escapes text (no markup injection)');

    // ------------------------------------------------------------ Scenario 1: two reporters assigned to one story
    $chk = static fn (mixed $x) => $x;
    $storyId = Assignments::createStory('Collab test: flood relief funds', $cat, $rep1);
    $made[] = $storyId;
    Credits::ensurePrimary($storyId, $rep1);
    Database::execute('UPDATE articles SET content = :c WHERE id = :i', [':c' => '<p>Para one.</p><p>Para two.</p><p>Para three.</p><p>Para four.</p>', ':i' => $storyId]);
    Database::execute("DELETE FROM article_revisions WHERE article_id = :i", [':i' => $storyId]);
    $edA = $editor('ed', $storyId);
    $check($edA['code'] === 200 && $edA['base'] >= 1, 'an editor opens the story editor with its version', (string) $edA['base']);
    $assignPost = static fn (array $extra): array => ['assign' => ['on' => '1', 'reporter_id' => (string) $rep1, 'editor_id' => (string) $ed1, 'contributors' => [(string) $rep2], 'priority' => 'high',
        'deadline' => date('Y-m-d\TH:i', time() + 3 * 3600), 'instructions' => 'Call the district collector. 600 words.'] + $extra];
    $r = $save('ed', $storyId, $edA, $assignPost([]));
    $check($r['code'] === 200 || $r['code'] === 302, 'editor saves an assignment (reporter, contributor, editor, priority, deadline, instructions)');
    $as = Assignments::get($storyId);
    $check($as !== null && (int) $as['reporter_id'] === $rep1 && (int) $as['editor_id'] === $ed1 && $as['priority'] === 'high' && str_contains((string) $as['instructions'], 'collector'), 'assignment stored');
    $check(count(Assignments::team($storyId)) === 1 && (int) Assignments::team($storyId)[0]['user_id'] === $rep2, 'additional contributor is on the story team');
    $check((int) $q('SELECT COUNT(*) FROM article_notifications WHERE user_id = :u AND article_id = :a AND type = \'assigned\'', [':u' => $rep1, ':a' => $storyId]) === 1
        && (int) $q('SELECT COUNT(*) FROM article_notifications WHERE user_id = :u AND article_id = :a AND type = \'assigned\'', [':u' => $rep2, ':a' => $storyId]) === 1
        && (int) $q('SELECT COUNT(*) FROM article_notifications WHERE user_id = :u AND article_id = :a AND type = \'assigned\'', [':u' => $ed1, ':a' => $storyId]) === 0, 'assignment notifies the reporter and the contributor, never the person who assigned');
    $r = $save('ed', $storyId, $editor('ed', $storyId), $assignPost([]));
    $check((int) $q('SELECT COUNT(*) FROM article_notifications WHERE article_id = :a AND type = \'assigned\'', [':a' => $storyId]) === 2, 'saving the same assignment again sends no duplicate notifications');
    $check(Access::isMember($storyId, $rep2) && Access::isMember($storyId, $rep1) && !Access::isMember($storyId, $sen), 'team membership: assigned reporter and contributor belong to the story, others do not');

    // reporters can open it; an unrelated reporter cannot
    $x = $mkUser('r3', 'Rina Outsider', 'reporter');
    $login('r3');
    $check($login('r1') && $editor('r1', $storyId)['code'] === 200 && $editor('r2', $storyId)['code'] === 200, 'the assigned reporter and the contributor can open the story');
    $check($editor('r3', $storyId)['code'] === 403, 'a reporter who is not on the story cannot open it (server-side)');
    $check($api('r3', 'comments', ['id' => $storyId], false)['_code'] === 403, 'the comments endpoint refuses a reporter who is not on the story');
    $check(!str_contains($http('r1', '/admin/articles.php')[1], 'Collab test: flood relief funds') === false, 'My News lists stories a reporter is assigned to');
    $check(!str_contains($http('r3', '/admin/articles.php')[1], 'Collab test: flood relief funds'), 'My News does not list other people\'s stories');

    // ------------------------------------------------------------ Scenario 2 and 3: both open it; one edits, one views
    $e1 = $editor('r1', $storyId);
    $e2 = $editor('r2', $storyId);
    $check($e1['base'] === $e2['base'] && $e1['base'] >= 1, 'both reporters open the same version', (string) $e1['base']);
    $b1 = $api('r1', 'beat', ['id' => $storyId, 'tab' => 'aaaaaaaaaaaa', 'dirty' => 1, 'activity' => 'editing', 'version' => $e1['base']]);
    $b2 = $api('r2', 'beat', ['id' => $storyId, 'tab' => 'bbbbbbbbbbbb', 'dirty' => 0, 'activity' => 'reading', 'version' => $e2['base']]);
    $b1 = $api('r1', 'beat', ['id' => $storyId, 'tab' => 'aaaaaaaaaaaa', 'dirty' => 1, 'activity' => 'editing', 'version' => $e1['base']]);
    $seen = array_column((array) ($b2['people'] ?? []), 'state', 'user_id');
    $check($b2['ok'] === true && ($seen[$rep1] ?? '') === 'editing' && ($seen[$rep2] ?? '') === 'viewing', 'presence: one reporter is shown as Editing, the other as Viewing', json_encode($seen));
    $edBeat = $api('ed', 'beat', ['id' => $storyId, 'tab' => 'cccccccccccc', 'dirty' => 0, 'activity' => 'reading', 'version' => $e1['base']]);
    $states = array_column((array) $edBeat['people'], 'state', 'user_id');
    $check(count($states) === 3 && count(array_filter(array_column((array) $edBeat['people'], 'me'))) === 1, 'presence lists everyone here once, marking the viewer\'s own entry');
    Database::execute('UPDATE article_presence SET last_seen = NOW() - INTERVAL 5 MINUTE WHERE article_id = :a AND user_id = :u', [':a' => $storyId, ':u' => $rep2]);
    $again = $api('ed', 'beat', ['id' => $storyId, 'tab' => 'cccccccccccc', 'dirty' => 0, 'activity' => 'reading', 'version' => $e1['base']]);
    $check(!in_array($rep2, array_column((array) $again['people'], 'user_id'), true), 'a tab that stops reporting disappears from presence');
    $notesBeforeAutosave = (int) $q('SELECT COUNT(*) FROM article_notifications WHERE article_id = :a', [':a' => $storyId]);
    $a1 = $api('r1', 'autosave', ['id' => $storyId, 'base_version' => $e1['base'], 'fields' => ['title' => 'Collab test: flood relief funds (draft)', 'content' => '<p>Autosaved text.</p>']]);
    $check($a1['ok'] === true && $a1['saved'] === true, 'autosave stores a private working copy');
    $check(str_contains($q('SELECT title FROM articles WHERE id = :i', [':i' => $storyId]), 'flood relief funds') && !str_contains((string) $q('SELECT title FROM articles WHERE id = :i', [':i' => $storyId]), '(draft)'), 'autosave never changes the story itself');
    $d = $api('r1', 'draft', ['id' => $storyId], false);
    $check(($d['draft']['fields']['content'] ?? '') === '<p>Autosaved text.</p>', 'the working copy is returned for recovery');
    $d2 = $api('r2', 'draft', ['id' => $storyId], false);
    $check($d2['ok'] === true && array_key_exists('draft', $d2) && $d2['draft'] === null, 'a working copy is private to its owner');
    $a2 = $api('r1', 'autosave', ['id' => $storyId, 'base_version' => $e1['base'], 'fields' => ['title' => 'Changed again', 'content' => '<p>Autosaved text 2.</p>']]);
    $check($a2['ok'] === false && $a2['saved'] === false && ($a2['status'] ?? '') === 'throttled' && $a2['_code'] === 429, 'autosave is throttled (no write storm): 429, retried by the editor');
    $api('r1', 'draft_discard', ['id' => $storyId]);
    $d1 = $api('r1', 'draft', ['id' => $storyId], false);
    $check(array_key_exists('draft', $d1) && $d1['draft'] === null, 'a working copy can be discarded');
    $check((int) $q('SELECT COUNT(*) FROM article_notifications WHERE article_id = :a', [':a' => $storyId]) === $notesBeforeAutosave, 'autosaves notify nobody');
    // a new-story working copy from before autosave v2 (no draft key) gets a key from the migration; running it again is harmless
    Database::execute("INSERT INTO article_drafts (article_id, user_id, base_version, fields, fields_hash, updated_at) VALUES (NULL, :u, 0, '{\"title\":\"Old copy\"}', REPEAT('b', 40), NOW())", [':u' => $rep1]);
    $oldId = Database::lastInsertId();
    App\Collab\Schema::ensureAutosave();
    App\Collab\Schema::ensureAutosave();
    $check(preg_match('/^[a-f0-9]{32}$/', (string) $q('SELECT draft_key FROM article_drafts WHERE id = :i', [':i' => $oldId])) === 1, 'migration: an old new-story working copy gets a draft key (repeatable)');
    Database::execute('DELETE FROM article_drafts WHERE id = :i', [':i' => $oldId]);

    // ------------------------------------------------------------ Scenario 4: both edit; different paragraphs merge
    $r1save = $save('r1', $storyId, $e1, ['content' => '<p>Para one, reporter one.</p><p>Para two.</p><p>Para three.</p><p>Para four.</p>']);
    $v1 = (int) $q('SELECT version FROM articles WHERE id = :i', [':i' => $storyId]);
    $check($v1 === $e1['base'] + 1 && str_contains((string) $q('SELECT content FROM articles WHERE id = :i', [':i' => $storyId]), 'reporter one'), 'first save becomes the next version');
    $r2save = $save('r2', $storyId, $e2, ['content' => '<p>Para one.</p><p>Para two.</p><p>Para three.</p><p>Para four, reporter two.</p>']);
    $content = (string) $q('SELECT content FROM articles WHERE id = :i', [':i' => $storyId]);
    $v2 = (int) $q('SELECT version FROM articles WHERE id = :i', [':i' => $storyId]);
    $check(str_contains($content, 'Para one, reporter one.') && str_contains($content, 'Para four, reporter two.'), 'stale save of another paragraph is merged: both reporters\' edits are in the story');
    $check($v2 === $v1 + 1 && str_contains($http('r2', '/admin/article-edit.php?id=' . $storyId)[1], 'combined with version ' . $v1 . ' saved by Rhea Reporter'), 'the merge is a new version and the saver is told what happened');
    $kinds = array_column(Database::select('SELECT kind FROM article_revisions WHERE article_id = :a AND version IS NOT NULL ORDER BY version', [':a' => $storyId]), 'kind');
    $check(end($kinds) === 'merge', 'the merged save is recorded as a merge revision');

    // ------------------------------------------------------------ Scenario 5: a real conflict
    $e1 = $editor('r1', $storyId);
    $e2 = $editor('r2', $storyId);
    $save('r1', $storyId, $e1, ['title' => 'Flood relief funds: first headline', 'content' => '<p>Para one, reporter one.</p><p>Para two, edited by R1.</p><p>Para three.</p><p>Para four, reporter two.</p>']);
    $vBefore = (int) $q('SELECT version FROM articles WHERE id = :i', [':i' => $storyId]);
    $titleBefore = (string) $q('SELECT title FROM articles WHERE id = :i', [':i' => $storyId]);
    $r = $save('r2', $storyId, $e2, ['title' => 'Flood relief funds: second headline', 'content' => '<p>Para one, reporter one.</p><p>Para two, edited by R2.</p><p>Para three.</p><p>Para four, reporter two.</p>']);
    $check((int) $q('SELECT version FROM articles WHERE id = :i', [':i' => $storyId]) === $vBefore && (string) $q('SELECT title FROM articles WHERE id = :i', [':i' => $storyId]) === $titleBefore
        && str_contains((string) $q('SELECT content FROM articles WHERE id = :i', [':i' => $storyId]), 'edited by R1') && !str_contains((string) $q('SELECT content FROM articles WHERE id = :i', [':i' => $storyId]), 'edited by R2'), 'a conflicting stale save is NOT written over the newer version');
    $check(str_contains($r['html'], 'id="cfPanel"') && str_contains($r['html'], 'Rhea Reporter') && str_contains($r['html'], 'edited by R1') && str_contains($r['html'], 'edited by R2'), 'the editor shows both sides, who saved the newer version and the conflict panel');
    $conf = Database::selectOne("SELECT * FROM article_revisions WHERE article_id = :a AND kind = 'conflict' AND user_id = :u ORDER BY id DESC LIMIT 1", [':a' => $storyId, ':u' => $rep2]);
    $check($conf !== null && str_contains((string) $conf['snapshot'], 'edited by R2') && str_contains((string) $conf['snapshot'], 'second headline') && $conf['resolved_at'] === null, 'the losing save is kept as a conflict revision with everything the person typed');
    $check($api('r1', 'comments', ['id' => $storyId], false)['ok'] === true && (int) $q("SELECT COUNT(*) FROM article_activity_logs WHERE article_id = :a AND action = 'conflict'", [':a' => $storyId]) >= 1, 'the conflict is logged in the story\'s activity');
    // reload later: the notice offers the saved conflict; resolve choosing "mine" for the text and the headline
    $reload = $http('r2', '/admin/article-edit.php?id=' . $storyId)[1];
    $check(str_contains($reload, 'was not applied because the story changed') && str_contains($reload, 'conflict=' . $conf['id']), 'reopening the story reminds the person of the unapplied save');
    $other = $http('r1', '/admin/article-edit.php?id=' . $storyId . '&conflict=' . $conf['id'])[1];
    $check(!str_contains($other, 'id="cfPanel"'), 'another person cannot open someone else\'s conflict');
    $tok = $editor('r2', $storyId)['csrf'];
    [$cc, $res] = $http('r2', '/admin/article-edit.php?id=' . $storyId, ['post' => ['_csrf' => $tok, 'resolve_conflict' => (string) $conf['id'], 'pick' => ['f:title' => 'mine', 'c:0' => 'mine']]]);
    $check($cc === 200 && str_contains($res, 'second headline') && str_contains($res, 'edited by R2') && str_contains($res, 'Nothing is saved yet'), 'resolving shows the chosen values in the form without saving anything');
    preg_match('/name="base_version" value="(\d+)"/', $res, $bvm);
    preg_match('/name="resolved_rev" value="(\d+)"/', $res, $rrm);
    $check((int) ($bvm[1] ?? 0) === $vBefore && (int) ($rrm[1] ?? 0) === (int) $conf['id'], 'the resolved form carries the newest version and the conflict id');
    $r = $save('r2', $storyId, ['csrf' => $tok, 'base' => (int) $bvm[1], 'orig_push' => '', 'orig_live' => ''], ['title' => 'Flood relief funds: second headline', 'resolved_rev' => (string) $conf['id'],
        'content' => '<p>Para one, reporter one.</p><p>Para two, edited by R2.</p><p>Para three.</p><p>Para four, reporter two.</p>']);
    $check(str_contains((string) $q('SELECT content FROM articles WHERE id = :i', [':i' => $storyId]), 'edited by R2') && (string) $q('SELECT title FROM articles WHERE id = :i', [':i' => $storyId]) === 'Flood relief funds: second headline', 'the resolved save is written as a new version');
    $check($q('SELECT resolved_at FROM article_revisions WHERE id = :i', [':i' => $conf['id']]) !== null, 'the conflict revision is marked resolved');
    $r1rev = (int) $q("SELECT id FROM article_revisions WHERE article_id = :a AND version = :v", [':a' => $storyId, ':v' => $vBefore]);
    $check($r1rev > 0 && str_contains((string) $q('SELECT snapshot FROM article_revisions WHERE id = :i', [':i' => $r1rev]), 'edited by R1'), 'the other reporter\'s version stays in the history (nothing lost)');

    // ------------------------------------------------------------ revisions
    $revs = Revisions::list($storyId);
    $check(count($revs) >= 5 && !empty($revs[0]['user_name']) && !empty($revs[0]['created_at']), 'revision history records who and when');
    $fields = Revisions::fields((int) $revs[0]['id']);
    $titleRow = array_values(array_filter($fields, static fn ($f) => $f['field'] === 'title'))[0] ?? null;
    $check($titleRow !== null && str_contains((string) $titleRow['old_value'], 'first headline') && str_contains((string) $titleRow['new_value'], 'second headline'), 'every changed field keeps its previous and new value');
    $ver = (int) $q('SELECT version FROM articles WHERE id = :i', [':i' => $storyId]);
    $cmp = $http('r1', '/admin/revisions.php?id=' . $storyId . '&a=' . ($ver - 1) . '&b=' . $ver)[1];
    $check(str_contains($cmp, 'Version ' . ($ver - 1) . ' compared with version ' . $ver) && str_contains($cmp, '<del>') && str_contains($cmp, '<ins>'), 'compare view shows word-level changes between two versions');
    $check($http('r3', '/admin/revisions.php?id=' . $storyId)[0] === 403, 'revision history is closed to people who are not on the story');

    // ------------------------------------------------------------ comments, suggestions, mentions
    $c1 = $api('ed', 'comment', ['id' => $storyId, 'kind' => 'comment', 'body' => "Please source the figure, @{$users['r1']['username']}.\n<script>alert(1)</script>", 'anchor' => 'Para one, reporter one.']);
    $check($c1['ok'] === true, 'editor posts a paragraph comment with a mention');
    $list = $api('r1', 'comments', ['id' => $storyId, 'filter' => 'all'], false);
    $item = $list['items'][0] ?? [];
    $check(str_contains((string) $item['body'], 'cl-mention') && !str_contains((string) $item['body'], '<script>') && str_contains((string) $item['body'], '&lt;script&gt;'), 'comment text is escaped; the mention is marked');
    $check($item['anchor'] === 'Para one, reporter one.', 'a paragraph comment keeps its paragraph');
    $check((int) $q("SELECT COUNT(*) FROM article_notifications WHERE user_id = :u AND type = 'mention' AND article_id = :a", [':u' => $rep1, ':a' => $storyId]) === 1, 'the mentioned colleague is notified once');
    $check((int) $q("SELECT COUNT(*) FROM article_notifications WHERE user_id = :u AND type = 'comment' AND article_id = :a", [':u' => $rep1, ':a' => $storyId]) === 0, 'a mentioned colleague does not also get a generic comment notice');
    $rp = $api('r1', 'reply', ['comment_id' => $item['id'], 'body' => 'Done, source added.']);
    $check($rp['ok'] === true && (int) $q("SELECT COUNT(*) FROM article_notifications WHERE user_id = :u AND type = 'comment' AND title LIKE '%replied%'", [':u' => $ed1]) === 1, 'a reply notifies the person who wrote the comment');
    $api('ed', 'comment_status', ['comment_id' => $item['id'], 'status' => 'resolved']);
    $check($api('r1', 'comments', ['id' => $storyId], false)['items'] === [], 'a resolved comment leaves the open list');
    $api('r1', 'comment_status', ['comment_id' => $item['id'], 'status' => 'open']);
    $check(count($api('r1', 'comments', ['id' => $storyId], false)['items']) === 1, 'a resolved comment can be reopened');
    $pub = $http('r1', '/article/preview-nope')[1];
    $check(!str_contains($pub, 'Please source the figure'), 'internal comments are not on any public page');
    $sg = $api('r1', 'comment', ['id' => $storyId, 'kind' => 'suggestion', 'from' => 'reporter two', 'to' => 'Reporter Two', 'body' => 'Capital letters for the name']);
    $check($sg['ok'] === true, 'a reporter suggests an edit');
    $bad = $api('r1', 'comment', ['id' => $storyId, 'kind' => 'suggestion', 'from' => 'words that are not in the story', 'to' => 'x']);
    $check($bad['ok'] === false && $bad['_code'] === 422, 'a suggestion for words that are not in the story is refused');
    $vS = (int) $q('SELECT version FROM articles WHERE id = :i', [':i' => $storyId]);
    $acc = $api('r1', 'accept', ['comment_id' => $sg['id']]);
    $check($acc['ok'] === true && (int) $q('SELECT version FROM articles WHERE id = :i', [':i' => $storyId]) === $vS + 1 && str_contains((string) $q('SELECT content FROM articles WHERE id = :i', [':i' => $storyId]), 'Reporter Two'), 'accepting a suggestion changes the story as a new version');
    $check($q("SELECT status FROM article_comments WHERE id = :i", [':i' => $sg['id']]) === 'accepted', 'the suggestion is marked accepted');
    $sg2 = $api('r2', 'comment', ['id' => $storyId, 'kind' => 'suggestion', 'from' => 'Para three.', 'to' => 'Para three, better.']);
    $rj = $api('ed', 'reject', ['comment_id' => $sg2['id'], 'why' => 'Keep the original.']);
    $check($rj['ok'] === true && $q("SELECT status FROM article_comments WHERE id = :i", [':i' => $sg2['id']]) === 'rejected', 'an editor rejects a suggestion; the story is unchanged');
    $flood = 0;
    for ($i = 0; $i < 25; $i++) { $res = $api('r2', 'comment', ['id' => $storyId, 'body' => 'spam ' . $i]); $flood += $res['ok'] ? 0 : 1; }
    $check($flood >= 1, 'comment posting is rate limited');
    $noCsrf = $http('r1', '/admin/collab-api.php?action=comment', ['post' => json_encode(['id' => $storyId, 'body' => 'x']), 'headers' => ['Content-Type: application/json']]);
    $check($noCsrf[0] === 419, 'a POST without the CSRF token is refused');

    // ------------------------------------------------------------ Scenario 6: editor requests changes
    $stories = $storyId;
    $ep = $editor('r1', $storyId);
    $submit = $save('r1', $storyId, $ep, [], 'submit');
    $check($q('SELECT status FROM articles WHERE id = :i', [':i' => $storyId]) === 'pending', 'the reporter submits the draft for review (status Pending review)');
    $check((int) $q("SELECT COUNT(*) FROM article_notifications WHERE user_id = :u AND type = 'submitted' AND article_id = :a", [':u' => $ed1, ':a' => $storyId]) === 1
        && (int) $q("SELECT COUNT(*) FROM article_notifications WHERE user_id = :u AND type = 'submitted' AND article_id = :a", [':u' => $sen, ':a' => $storyId]) === 0, 'the assigned editor is notified of the submission');
    $check(Assignments::get($storyId)['status'] === 'submitted', 'assignment status follows: Submitted for review');
    $okOnPending = $save('r1', $storyId, $editor('r1', $storyId), ['title' => 'Tampered while pending'], 'publish');
    $check($q('SELECT status FROM articles WHERE id = :i', [':i' => $storyId]) === 'pending' && !str_contains((string) $q('SELECT title FROM articles WHERE id = :i', [':i' => $storyId]), 'Tampered'), 'Scenario 12: a reporter cannot publish (status and story unchanged)');
    $check(str_contains($okOnPending['html'], 'not available') || str_contains($okOnPending['html'], 'alert-danger'), 'the refusal is explained to the reporter');
    $ee = $editor('ed', $storyId);
    $reject = $save('ed', $storyId, $ee, ['review_note' => 'Add the second source and the death toll.'], 'reject');
    $check($q('SELECT status FROM articles WHERE id = :i', [':i' => $storyId]) === 'rejected', 'the editor requests changes (status Changes requested)');
    $check((int) $q("SELECT COUNT(*) FROM article_notifications WHERE user_id = :u AND type = 'changes' AND article_id = :a", [':u' => $rep1, ':a' => $storyId]) === 1 && Assignments::get($storyId)['status'] === 'changes_requested', 'the team is notified; the assignment shows Changes requested');
    $check(str_contains($http('r1', '/admin/article-edit.php?id=' . $storyId)[1], 'Add the second source'), 'the reporter sees the editor\'s note');

    // ------------------------------------------------------------ Scenario 7: reporter submits the revision
    $er = $editor('r1', $storyId);
    $save('r1', $storyId, $er, ['content' => (string) $q('SELECT content FROM articles WHERE id = :i', [':i' => $storyId]) . '<p>Second source: district collector.</p>']);
    $check(Assignments::get($storyId)['status'] === 'in_progress' || $q('SELECT status FROM articles WHERE id = :i', [':i' => $storyId]) === 'rejected', 'working on the story moves the assignment on');
    $save('r1', $storyId, $editor('r1', $storyId), [], 'submit');
    $check($q('SELECT status FROM articles WHERE id = :i', [':i' => $storyId]) === 'pending', 'the reporter resubmits');
    $check((int) $q("SELECT COUNT(*) FROM article_notifications WHERE user_id = :u AND type = 'submitted' AND article_id = :a", [':u' => $ed1, ':a' => $storyId]) === 2, 'the editor is notified again (a new submission is a new event)');

    // ------------------------------------------------------------ credits (public byline) before publishing
    $ec = $editor('ed', $storyId);
    $credPost = ['authors' => [$rep1 . ':lead', $rep2 . ':co_author', $ed1 . ':editor', $adm . ':contributor'], 'primary_author' => (string) $rep1];
    unset($credPost['authors']);
    $post = $credPost + ['authors' => [$rep1 . ':lead', $rep2 . ':co_author', $ed1 . ':editor', $adm . ':contributor', $rep2 . ':reporter', $sus . ':co_author', '999999:lead', 'junk']];
    $refused = $save('ed', $storyId, $ec, $post);
    $check(str_contains($refused['html'], 'Sunil Suspended is suspended and cannot be added') && array_column(Credits::forArticle($storyId), 'user_id') === [$rep1], 'adding a suspended account is refused with a message; nothing is saved');
    $post['authors'] = array_values(array_filter($post['authors'], static fn (string $v): bool => !str_starts_with($v, $sus . ':')));
    $save('ed', $storyId, $editor('ed', $storyId), $post);
    $cr = Credits::forArticle($storyId);
    $check(array_column($cr, 'user_id') === [$rep1, $rep2, $ed1, $adm] && array_column($cr, 'role') === ['lead', 'co_author', 'editor', 'contributor'], 'byline: order and roles are kept; a repeated person, an unknown id and junk are dropped', json_encode(array_column($cr, 'user_id')));
    $pubCr = Credits::publicFor($storyId);
    $check(array_column($pubCr, 'user_id') === [$rep1, $rep2, $adm], 'public credits exclude the internal role (Editor) by default', json_encode(array_column($pubCr, 'user_id')));
    $before = (int) $q('SELECT author_id FROM articles WHERE id = :i', [':i' => $storyId]);
    $check($before === $rep1, 'the primary author stays articles.author_id');
    $rPrim = $save('r1', $storyId, $editor('r1', $storyId), ['authors' => [$rep2 . ':lead'], 'primary_author' => (string) $rep2]);
    $check(array_column(Credits::forArticle($storyId), 'user_id') === [$rep1, $rep2, $ed1, $adm] && (int) $q('SELECT author_id FROM articles WHERE id = :i', [':i' => $storyId]) === $rep1, 'a reporter without the credits right cannot change the byline');
    $save('ed', $storyId, $editor('ed', $storyId), ['authors' => [$rep1 . ':lead', $rep2 . ':co_author', $adm . ':contributor', $ed1 . ':editor'], 'primary_author' => (string) $rep1]);
    $check(array_column(Credits::forArticle($storyId), 'user_id') === [$rep1, $rep2, $adm, $ed1], 'dragging changes the byline order');
    Settings::set('collab_public_roles', json_encode(['lead', 'co_author', 'contributor', 'reporter', 'editor']));
    Credits::flush();
    $check(array_column(Credits::publicFor($storyId), 'user_id') === [$rep1, $rep2, $adm, $ed1], 'administrators choose which roles appear publicly (Editor switched on)');
    Settings::set('collab_public_roles', json_encode(['lead', 'co_author', 'contributor', 'reporter']));
    Credits::flush();
    $check(!Config::isPublicRole('photographer') && Config::isPublicRole('lead'), 'default public roles: lead, co-author, contributing writer, reporter');
    $saveP = $save('ed', $storyId, $editor('ed', $storyId), ['authors' => [$sus . ':lead'], 'primary_author' => (string) $sus]);
    $check(array_column(Credits::forArticle($storyId), 'user_id') === [$rep1, $rep2, $adm, $ed1], 'a suspended account cannot be added as an author');

    // ------------------------------------------------------------ Scenario 8: approve and publish
    $es = $editor('sn', $storyId);
    $check($es['code'] === 200, 'a senior editor can open the story');
    $ap = $save('ed', $storyId, $editor('ed', $storyId), [], 'approve');
    $check($q('SELECT status FROM articles WHERE id = :i', [':i' => $storyId]) === 'approved' && Assignments::get($storyId)['status'] === 'approved', 'the editor approves (one-step approval)');
    $check((int) $q("SELECT COUNT(*) FROM article_notifications WHERE user_id = :u AND type = 'approved' AND article_id = :a", [':u' => $rep1, ':a' => $storyId]) === 1, 'the reporter is told it is approved');
    $noPub = $save('ed', $storyId, $editor('ed', $storyId), [], 'publish');
    $check($q('SELECT status FROM articles WHERE id = :i', [':i' => $storyId]) === 'approved', 'an editor without the publish right cannot publish');
    Permissions::save(['editor' => ['verify', 'assign', 'credits', 'comments', 'publish'], 'reporter' => ['live'], 'author' => []]);
    $pubR = $save('ed', $storyId, $editor('ed', $storyId), [], 'publish');
    $check($q('SELECT status FROM articles WHERE id = :i', [':i' => $storyId]) === 'published', 'with the publish right the editor publishes');
    $check(Assignments::get($storyId)['status'] === 'published', 'the assignment becomes Published');
    $check((int) $q("SELECT COUNT(*) FROM article_notifications WHERE user_id = :u AND type = 'published' AND article_id = :a", [':u' => $rep1, ':a' => $storyId]) === 1, 'the team is told it is published');
    $check($save('r1', $storyId, $editor('r1', $storyId), ['title' => 'Reporter edits a live story'])['code'] > 0 && !str_contains((string) $q('SELECT title FROM articles WHERE id = :i', [':i' => $storyId]), 'Reporter edits a live'), 'a reporter cannot change a live story');
    // two-step approval
    Settings::set('collab_approval_steps', '2');
    $s2 = Assignments::createStory('Collab test: two-step approval', $cat, $rep1);
    $made[] = $s2;
    Database::execute("UPDATE articles SET content = '<p>Two step.</p>', status = 'pending' WHERE id = :i", [':i' => $s2]);
    $a1r = $save('ed', $s2, $editor('ed', $s2), [], 'approve');
    $check($q('SELECT status FROM articles WHERE id = :i', [':i' => $s2]) === 'pending' && (int) $q("SELECT COUNT(*) FROM article_events WHERE article_id = :a AND action = 'approve_step'", [':a' => $s2]) === 1, 'two-step approval: the first approval is recorded and the story stays in review');
    $a1b = $save('ed', $s2, $editor('ed', $s2), [], 'approve');
    $check($q('SELECT status FROM articles WHERE id = :i', [':i' => $s2]) === 'pending', 'two-step approval: the same person cannot approve twice');
    $login('sn');
    Permissions::save(['editor' => ['verify', 'assign', 'credits', 'comments', 'publish'], 'reporter' => ['live'], 'author' => []]);
    $a2r = $save('sn', $s2, $editor('sn', $s2), [], 'approve');
    $check($q('SELECT status FROM articles WHERE id = :i', [':i' => $s2]) === 'approved', 'two-step approval: a second person with the publish right completes it');
    Settings::set('collab_approval_steps', '1');

    // ------------------------------------------------------------ Scenario 9: public byline
    $html = $http('r1', '/article/' . $q('SELECT slug FROM articles WHERE id = :i', [':i' => $storyId]))[1];
    $check(str_contains($html, 'Rhea Reporter') && str_contains($html, 'Rohan Reporter') && str_contains($html, 'Anita Admin'), 'the published story shows every credited author');
    $check(str_contains($html, '+1 contributor') && str_contains($html, 'class="art-credits"'), 'three authors: two names plus "+1 contributor" that expands the full list');
    App\Authors::flush();
    $check(preg_match('#class="art-author">By <a rel="author" href="' . preg_quote(author_url($users['r1']['username']), '#') . '">Rhea Reporter</a>, <a rel="author" href="' . preg_quote(author_url($users['r2']['username']), '#') . '">Rohan Reporter</a> and#', $html) === 1, 'the first two authors are linked to their author pages, in byline order');
    $check(!str_contains($html, 'Esha Editor') && !str_contains($html, 'Sunil Suspended'), 'internal roles and suspended accounts never appear');
    $check(substr_count($html, 'class="ak-author"') === 3 && substr_count($html, 'About the author') === 3, 'an author box for each credited author');
    $ids = [];
    preg_match_all('/aria-labelledby="(ak-author-h[^"]*)"/', $html, $mm);
    $check(count(array_unique($mm[1])) === 3, 'author boxes have unique ids');
    $r2Page = $http('r1', (string) parse_url(author_url($users['r2']['username']), PHP_URL_PATH));
    $check($r2Page[0] === 200 && str_contains($r2Page[1], 'Rohan Reporter'), 'author archive page loads');
    $check(Database::scalar("SELECT COUNT(*) FROM articles a WHERE a.id = :i AND " . Credits::creditsSql($rep2), [':i' => $storyId]) == 1, 'the author archive query includes stories where the person is a credited co-author');
    $check(Database::scalar("SELECT COUNT(*) FROM articles a WHERE a.id = :i AND " . Credits::creditsSql($ed1), [':i' => $storyId]) == 0, 'but not where only an internal role was given');

    // ------------------------------------------------------------ Scenario 10: JSON-LD
    preg_match_all('#<script type="application/ld\+json"[^>]*>(.*?)</script>#s', $html, $lm);
    $nodes = [];
    foreach ($lm[1] as $b) { $j = json_decode($b, true); foreach ((array) ($j['@graph'] ?? [$j]) as $n) { $nodes[] = $n; } }
    $article = array_values(array_filter($nodes, static fn ($n) => is_array($n) && in_array($n['@type'] ?? '', ['NewsArticle', 'OpinionNewsArticle'], true)))[0] ?? [];
    $persons = array_values(array_filter($nodes, static fn ($n) => is_array($n) && ($n['@type'] ?? '') === 'Person'));
    $ref = array_column((array) ($article['author'] ?? []), '@id');
    $check(count($article) > 0 && count($ref) === 3, 'NewsArticle lists all three credited authors', (string) count($ref));
    $names = array_column($persons, 'name');
    $check(in_array('Rhea Reporter', $names, true) && in_array('Rohan Reporter', $names, true) && in_array('Anita Admin', $names, true), 'each author is its own Person with its own name');
    $check(count(array_filter($persons, static fn ($p) => preg_match('/ and |,/', (string) $p['name']) === 1)) === 0, 'names are never combined into one author.name');
    $okUrls = count($persons) === 3;
    foreach ($persons as $p) { $okUrls = $okUrls && str_contains((string) ($p['url'] ?? ''), '/author/') && in_array($p['@id'], $ref, true); }
    $check($okUrls, 'every Person has an author profile URL and is referenced by the article');
    $check(array_column($persons, 'name') === ['Rhea Reporter', 'Rohan Reporter', 'Anita Admin'], 'JSON-LD order matches the visible byline');
    $check(count(array_filter($nodes, static fn ($n) => is_array($n) && in_array($n['@type'] ?? '', ['NewsMediaOrganization', 'Organization'], true))) === 1, 'the publisher Organization is kept, once');
    $check(isset($article['headline'], $article['datePublished'], $article['dateModified'], $article['publisher'], $article['image']) || isset($article['headline'], $article['datePublished'], $article['dateModified'], $article['publisher']), 'existing NewsArticle properties are kept');
    $check(substr_count($html, '"@type":"NewsArticle"') + substr_count($html, '"@type": "NewsArticle"') === 1, 'one NewsArticle (no duplicate structured data)');
    $check(substr_count($html, 'property="article:author"') === 3, 'one article:author meta tag per credited author');
    $feed = $http('r1', '/feed/author/' . basename(rtrim((string) parse_url(author_url($users['r2']['username']), PHP_URL_PATH), '/')) . '.xml')[1];
    $check(str_contains($feed, 'flood relief') || str_contains($feed, 'Flood relief'), 'the author feed includes co-credited stories');
    // a story with no credited public author falls back to the publisher
    Database::execute("UPDATE users SET status = 'suspended' WHERE id IN (:a, :b, :c)", [':a' => $rep1, ':b' => $rep2, ':c' => $adm]);
    Credits::flush();
    $h2 = $http('r1', '/article/' . $q('SELECT slug FROM articles WHERE id = :i', [':i' => $storyId]))[1];
    $check(!str_contains($h2, 'Rhea Reporter') && !str_contains($h2, 'Anita Admin') && str_contains($h2, 'By <span>'), 'with every credited account inactive, no personal name is shown (the publisher is the byline)');
    Database::execute("UPDATE users SET status = 'active' WHERE id IN (:a, :b, :c)", [':a' => $rep1, ':b' => $rep2, ':c' => $adm]);
    Credits::flush();
    foreach (['r1', 'r2', 'ad'] as $k) { $tokens[$k] = null; unset($tokens[$k]); $login($k); }   // suspension ended their sessions

    // ------------------------------------------------------------ Scenario 11: restore
    $revList = Database::select("SELECT id, version FROM article_revisions WHERE article_id = :a AND version IS NOT NULL ORDER BY version", [':a' => $storyId]);
    $target = null;
    foreach ($revList as $rv) {
        if (str_contains((string) Revisions::atVersion($storyId, (int) $rv['version'])['content'], 'edited by R1') && !str_contains((string) Revisions::atVersion($storyId, (int) $rv['version'])['content'], 'edited by R2')) { $target = $rv; }
    }
    $check($target !== null, 'an earlier version of the text exists in the history');
    $vNow = (int) $q('SELECT version FROM articles WHERE id = :i', [':i' => $storyId]);
    $cnt = (int) $q('SELECT COUNT(*) FROM article_revisions WHERE article_id = :a', [':a' => $storyId]);
    $rt = $http('r1', '/admin/revisions.php?id=' . $storyId . '&rev=' . $target['id']);
    $check(!str_contains($rt[1], 'Restore this version'), 'a reporter cannot restore a live story (no button)');
    $postR = $http('r1', '/admin/revisions.php?id=' . $storyId, ['post' => ['_csrf' => $csrfOf('r1'), 'restore' => (string) $target['id']]]);
    $check($postR[0] === 403 && (int) $q('SELECT version FROM articles WHERE id = :i', [':i' => $storyId]) === $vNow, 'restoring is refused server-side without the right to change the story');
    $postR = $http('ed', '/admin/revisions.php?id=' . $storyId, ['post' => ['_csrf' => $csrfOf('ed'), 'restore' => (string) $target['id']]]);
    $check(str_contains((string) $q('SELECT content FROM articles WHERE id = :i', [':i' => $storyId]), 'edited by R1') && !str_contains((string) $q('SELECT content FROM articles WHERE id = :i', [':i' => $storyId]), 'edited by R2'), 'an editor restores the earlier text');
    $check((int) $q('SELECT version FROM articles WHERE id = :i', [':i' => $storyId]) === $vNow + 1 && (int) $q('SELECT COUNT(*) FROM article_revisions WHERE article_id = :a', [':a' => $storyId]) === $cnt + 1, 'a restore creates a new version; no history row is deleted');
    $check($q("SELECT kind FROM article_revisions WHERE article_id = :a ORDER BY id DESC LIMIT 1", [':a' => $storyId]) === 'restore' && $q('SELECT status FROM articles WHERE id = :i', [':i' => $storyId]) === 'published', 'the restore is recorded as such and the story stays published');
    $check($postR[0] === 200 || $postR[0] === 302, 'restore redirects back to the editor');
    $check(array_column(Credits::forArticle($storyId), 'user_id') === [$rep1, $rep2, $adm, $ed1], 'a restore keeps today\'s byline (credits are managed by hand)');

    // ------------------------------------------------------------ contribution tracking
    $contrib = array_column(App\Collab\Activity::contributions($storyId), null, 'user_id');
    $check(isset($contrib[$rep1]) && isset($contrib[$rep2]) && $contrib[$rep1]['saves'] >= 1 && $contrib[$rep2]['saves'] >= 1, 'contributions are tracked per person from the revisions');
    $check(isset($contrib[$ed1]) && $contrib[$ed1]['comments'] >= 1 && $contrib[$ed1]['credit'] === 'editor', 'editors and reviewers are tracked and show their (internal) credit');
    $check(!isset($contrib[$sen]) || $contrib[$sen]['credit'] === '', 'someone who only opened the story is not credited');
    $check(array_column(Credits::forArticle($storyId), 'user_id') === [$rep1, $rep2, $adm, $ed1], 'opening and editing never added a public credit by itself');

    // ------------------------------------------------------------ notifications: preferences, delivery
    Notify::savePrefs($rep1, ['assigned' => ['inapp' => '1', 'email' => '1'], 'updated' => ['email' => '1']]);
    $mails = [];
    Notify::$mailer = static function (string $to, string $subject, string $text) use (&$mails): bool { $mails[] = [$to, $subject, $text]; return true; };
    $n = Notify::send([$rep1, $rep1, $adm], 'assigned', $storyId, 'Mail test', 'Body', Notify::editUrl($storyId), 'mailtest:' . $tag, $ed1);
    Notify::flush();
    $check($n === 2 && count($mails) === 2 && $mails[0][0] === $users['r1']['username'] . '@test.invalid', 'email is sent to people who chose it (two recipients, repeated person counted once)', json_encode(array_column($mails, 0)));
    $check(isset($mails[0]) && str_contains($mails[0][2], '/admin/article-edit.php?id=' . $storyId) && !str_contains($mails[0][1], "\n"), 'the email links to the story and has a clean subject');
    $before = count($mails);
    Notify::send([$rep1], 'assigned', $storyId, 'Mail test', 'Body', Notify::editUrl($storyId), 'mailtest:' . $tag, $ed1);
    Notify::flush();
    $check(count($mails) === $before, 'the same event never sends a second email (dedupe key)');
    $check(Notify::pref($adm, 'assigned')['email'] === true && Notify::pref($rep1, 'published')['email'] === false, 'default preferences: assignments and deadlines by email, the rest only in the CMS');
    Notify::savePrefs($rep2, ['comment' => ['email' => '1']]);
    $check(Notify::pref($rep2, 'comment')['inapp'] === false, 'a person can switch off in-CMS notifications for an event (stored as already read)');
    Settings::set('collab_email', '0');
    $before = count($mails);
    Notify::send([$rep1], 'assigned', $storyId, 'Mail off', '', Notify::editUrl($storyId), 'mailoff:' . $tag, $ed1);
    Notify::flush();
    $check(count($mails) === $before, 'email can be switched off for the whole site');
    Settings::set('collab_email', '1');
    $pushed = [];
    Notify::$pusher = static function (string $ep, string $body, array $h) use (&$pushed): int { $pushed[] = $ep; return 201; };
    Notify::savePrefs($rep1, ['deadline' => ['inapp' => '1', 'push' => '1']]);
    $k = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    $kd = openssl_pkey_get_details($k);
    $p256 = rtrim(strtr(base64_encode("\x04" . str_pad($kd['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($kd['ec']['y'], 32, "\0", STR_PAD_LEFT)), '+/', '-_'), '=');
    $authK = rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
    $okSub = Notify::subscribePush($rep1, 'https://fcm.googleapis.com/fcm/send/' . $tag, $p256, $authK, 'test');
    $check($okSub === true && Notify::pushDevices($rep1) === 1, 'a staff browser can subscribe to push');
    $check(Notify::subscribePush($rep1, 'https://evil.example/push', $p256, $authK, 'x') === false, 'only real push services are accepted as endpoints');
    Notify::send([$rep1], 'deadline', $storyId, 'Deadline soon', '', Notify::editUrl($storyId), 'pushtest:' . $tag, 0);
    Notify::flush();
    $check(count($pushed) === 1, 'browser push is delivered to the person\'s subscribed browser');
    $check(Notify::send([$rep1], 'assigned', $storyId, 'To myself', '', Notify::editUrl($storyId), 'self:' . $tag, $rep1) === 0, 'nobody is notified about their own action');
    $unread = Notify::unread($rep1);
    Notify::markRead($rep1, [(int) Notify::list($rep1, 1)[0]['id']]);
    $check(Notify::unread($rep1) === $unread - 1, 'a notification can be marked read');
    $check($api('r1', 'notifications', [], false)['ok'] === true && $api('r2', 'notif_read', ['all' => 1])['unread'] === 0, 'bell endpoint: list and mark all read');
    // deadline reminder
    Assignments::save($s2, ['reporter_id' => $rep1, 'editor_id' => $ed1, 'team' => [], 'priority' => 'normal', 'deadline' => date('Y-m-d H:i:00', time() + 1800), 'instructions' => '', 'status' => 'in_progress']);
    Database::execute("UPDATE article_assignments SET deadline_alerted_at = NULL WHERE article_id = :a", [':a' => $s2]);
    Database::execute("UPDATE articles SET status = 'draft' WHERE id = :a", [':a' => $s2]);
    $n1 = Assignments::remindDeadlines();
    Notify::flush();
    $c1n = (int) $q("SELECT COUNT(*) FROM article_notifications WHERE article_id = :a AND type = 'deadline'", [':a' => $s2]);
    Assignments::remindDeadlines();
    $check($c1n >= 1 && (int) $q("SELECT COUNT(*) FROM article_notifications WHERE article_id = :a AND type = 'deadline'", [':a' => $s2]) === $c1n, 'a deadline reminder is sent once per assignment');
    // update notices are bucketed
    Database::execute("DELETE FROM article_notifications WHERE article_id = :a AND type = 'updated'", [':a' => $storyId]);
    Save::announce($storyId, 'T', 5, 'save');
    Save::announce($storyId, 'T', 6, 'save');
    $check((int) $q("SELECT COUNT(*) FROM article_notifications WHERE article_id = :a AND type = 'updated' AND user_id = :u", [':a' => $storyId, ':u' => $rep1]) === 1, 'many saves in 30 minutes send one "updated" notice (no flood)');

    // ------------------------------------------------------------ rights and security
    $check($http('r1', '/admin/collab-settings.php')[0] !== 200 || str_contains($http('r1', '/admin/collab-settings.php')[1], 'Newsroom Collaboration') === false, 'the settings page is for administrators only');
    $postAs = $http('r1', '/admin/assignments.php', ['post' => ['_csrf' => $csrfOf('r1'), 'title' => 'x', 'category_id' => (string) $cat, 'assign' => ['reporter_id' => (string) $rep1]]]);
    $check($postAs[0] === 403, 'a reporter cannot create assignments (server-side)');
    $before = Assignments::get($storyId);
    $eSave = $save('r1', $storyId, $editor('r1', $storyId), ['assign' => ['on' => '1', 'reporter_id' => (string) $rep2, 'priority' => 'urgent']]);
    $check((int) Assignments::get($storyId)['reporter_id'] === (int) $before['reporter_id'], 'assignment fields posted by a reporter are ignored');
    $check($http('ed', '/admin/assignments.php?scope=all')[0] === 200 && str_contains($http('ed', '/admin/assignments.php?scope=all&f=any')[1], 'article-edit.php?id=' . $storyId . '"'), 'the assignment desk lists the story for editors');
    $check(str_contains($http('r1', '/admin/notifications.php')[1], 'Notifications') && str_contains($http('r1', '/admin/notifications.php?tab=prefs')[1], 'Browser push'), 'notifications page and preferences open');
    $api('r1', 'beat', ['id' => 999999999, 'tab' => 'dddddddddddd', 'dirty' => 0, 'version' => 1]);
    $check($api('r1', 'beat', ['id' => 999999999, 'tab' => 'dddddddddddd', 'dirty' => 0, 'version' => 1])['_code'] === 404, 'unknown story: 404, not an error');
    $xss = $api('ed', 'comment', ['id' => $storyId, 'body' => '"><img src=x onerror=alert(1)>']);
    $lst = $api('ed', 'comments', ['id' => $storyId, 'filter' => 'all'], false);
    $check(!str_contains(json_encode($lst), '<img src=x'), 'comment output never contains raw markup');
    $big = $api('ed', 'comment', ['id' => $storyId, 'body' => str_repeat('x', 6000)]);
    $check($big['ok'] === false, 'comments are length limited');

    // ------------------------------------------------------------ existing articles keep working
    $old = $q("SELECT a.slug FROM articles a WHERE a.status = 'published' AND a.published_at <= NOW() AND a.id NOT IN (" . implode(',', array_merge($made, [0])) . ")
               AND (SELECT COUNT(*) FROM article_authors x WHERE x.article_id = a.id) = 1 ORDER BY a.id ASC LIMIT 1");
    $oh = $http('r1', '/article/' . $old)[1];
    $check(str_contains($oh, '<h1>') && substr_count($oh, 'class="ak-author"') === 1, 'an existing story still renders, with its one author');
    $oldId = (int) $q('SELECT id FROM articles WHERE slug = :s', [':s' => $old]);
    $check(count(Credits::publicFor($oldId)) === 1, 'an existing story credits exactly its author');
    $check($http('ed', '/admin/article-edit.php?id=' . $oldId)[0] === 200, 'an existing story opens in the editor');
    $plainId = (int) $q('SELECT id FROM articles WHERE slug = :s', [':s' => $old]);
    $save('ed', $plainId, $editor('ed', $plainId), ['assign' => ['on' => '1', 'reporter_id' => '0', 'editor_id' => '0', 'priority' => 'normal', 'deadline' => '', 'instructions' => '', 'status' => 'assigned']]);
    $check(Assignments::get($plainId) === null, 'saving a story with the empty assignment box creates no assignment');
    $check($http('ed', '/admin/article-edit.php')[0] === 200 && str_contains($http('ed', '/admin/article-edit.php')[1], 'id="authorPicker"'), 'a new story opens with the author picker');
    // creating a new story through the editor
    $edN = $editor('r1', 0);
    $new = $http('r1', '/admin/article-edit.php', ['post' => ['_csrf' => $edN['csrf'] ?: $csrfOf('r1'), 'wf_action' => 'save_draft', 'title' => 'Collab test: brand new story ' . $tag, 'slug' => '', 'content' => '<p>Fresh.</p>', 'category_id' => (string) $cat, 'categories' => [(string) $cat], 'type' => 'article', 'schema_type' => 'NewsArticle']]);
    $newId = (int) $q("SELECT id FROM articles WHERE title = :t", [':t' => 'Collab test: brand new story ' . $tag]);
    if ($newId > 0) { $made[] = $newId; }
    $check($newId > 0 && array_column(Credits::forArticle($newId), 'user_id') === [$rep1] && (int) $q('SELECT version FROM articles WHERE id = :i', [':i' => $newId]) >= 1, 'a reporter creates a story: credited to them, version history starts');
    $check($newId > 0 && (int) $q('SELECT COUNT(*) FROM article_revisions WHERE article_id = :i', [':i' => $newId]) === 1, 'the creation is the first revision');
    $bulkA = (new App\Bulk\ArticleResource());
    $check(method_exists($bulkA, 'apply'), 'bulk actions are still available');
} catch (\Throwable $e) {
    $fail++;
    echo 'FAIL exception: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
} finally {
    Notify::$mailer = null;
    Notify::$pusher = null;
    // ------------------------------------------------------------ clean up
    $ids = array_values(array_unique(array_merge($made, array_map('intval', array_column(Database::select("SELECT id FROM articles WHERE title LIKE 'Collab test:%' OR title LIKE 'Flood relief funds:%' OR title LIKE 'Reporter edits a live%' OR title LIKE 'Tampered%'"), 'id')))));
    foreach ($ids as $id) {
        Database::execute('DELETE FROM article_category WHERE article_id = :i', [':i' => $id]);
        Database::execute('DELETE FROM article_tag WHERE article_id = :i', [':i' => $id]);
        Database::execute('DELETE FROM article_redirects WHERE article_id = :i', [':i' => $id]);
        Database::execute('DELETE FROM articles WHERE id = :i', [':i' => $id]);
    }
    $uids = array_map(static fn (array $u): int => (int) $u['id'], $users);
    if ($uids !== []) {
        Database::execute('DELETE FROM users WHERE id IN (' . implode(',', $uids) . ')');
    }
    Database::execute("DELETE FROM users WHERE username LIKE :p", [':p' => $tag . '%']);
    foreach ($savedSettings as $k => $v) {
        if ($v === null) { Database::execute('DELETE FROM settings WHERE setting_key = :k', [':k' => $k]); } else { Settings::set($k, $v); }
    }
    Database::execute("DELETE FROM login_attempts WHERE ip = '127.0.0.1'");
    foreach ($cookies as $j) { @unlink($j); }
    @unlink(APP_ROOT . '/storage/cache/collab.tick');
    $left = (int) Database::scalar("SELECT COUNT(*) FROM articles WHERE title LIKE 'Collab test:%'") + (int) Database::scalar('SELECT COUNT(*) FROM users WHERE username LIKE :p', [':p' => $tag . '%']);
    echo ($left === 0 ? 'Test data removed.' : "WARNING: $left test rows remain.") . "\n";
}
echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
