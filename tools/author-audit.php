<?php

declare(strict_types=1);

/**
 * Author audit (read only): checks every staff account that can appear as a byline and lists what an editor should
 * look at. Nothing is changed.
 *
 *   php tools/author-audit.php            report
 *   php tools/author-audit.php --json     the same as JSON
 *
 * Checks:
 *   placeholder    a name that looks like a test, demo or fictional byline (e.g. "Test User", "Admin", a cartoon name)
 *   role-title     the public designation is an account role ("Administrator", "Admin", "User") instead of a job title
 *   renamed        the account published under other names before (article revisions keep the name at the time)
 *   no-stories     a public profile without any published story (a reader finds an empty author page)
 *   no-bio         a public profile without a biography
 *   no-photo       a public profile without a picture
 *   no-designation a public profile without a role / job title
 *   hidden-byline  stories are credited to an account whose profile is not public (bylines show the name unlinked)
 * Exit code 0 when nothing needs attention, 1 when something does (useful in CI on a copy of the data).
 */

if (PHP_SAPI !== 'cli') {
    exit("Command line only.\n");
}
require dirname(__DIR__) . '/includes/bootstrap.php';

use App\Authors;
use App\Database;

$json = in_array('--json', $argv, true);

// names newsrooms use while testing, and fictional names that have been used as bylines here before
const AUDIT_PLACEHOLDER = '/^(test|demo|sample|dummy|admin|administrator|user|guest|author|writer|reporter|editor|lorem|ipsum|john doe|jane doe|anonymous|unknown)\b|\b(test|demo|dummy|lorem)\b|^user ?\d+$/i';
const AUDIT_FICTIONAL = ['tanjiro kamado', 'naruto uzumaki', 'monkey d luffy', 'goku', 'son goku', 'light yagami', 'eren yeager', 'tony stark', 'bruce wayne', 'peter parker', 'clark kent', 'harry potter'];
const AUDIT_ROLE_TITLES = ['administrator', 'admin', 'super admin', 'superadmin', 'user', 'subscriber', 'account', 'staff account', 'webmaster'];

$stories = static fn (string $id): string => "(SELECT COUNT(*) FROM articles a WHERE a.status = 'published' AND a.published_at <= NOW() AND " . App\Collab\Credits::creditsSqlFor($id) . ')';
$rows = Database::select("SELECT u.id, u.name, u.username, u.role, u.status, u.designation, u.bio, u.avatar, u.author_public, u.author_slug,
                                 (" . Authors::eligibleSql() . ") AS is_public, {$stories('u.id')} AS stories
                            FROM users u WHERE u.role IN ('admin','editor','reporter','author') ORDER BY u.id");

$old = [];
try {
    foreach (Database::select("SELECT r.user_id, r.user_name, COUNT(*) AS n, MAX(r.created_at) AS last FROM article_revisions r
                                 WHERE r.user_id IS NOT NULL AND r.user_name IS NOT NULL AND r.user_name <> '' GROUP BY r.user_id, r.user_name") as $r) {
        $old[(int) $r['user_id']][] = $r;
    }
} catch (\Throwable) {
    // no revisions table on this install
}

$report = [];
$problems = 0;
foreach ($rows as $u) {
    $id = (int) $u['id'];
    $name = trim((string) $u['name']);
    $public = (int) $u['is_public'] === 1;
    $n = (int) $u['stories'];
    $issues = [];
    if ($name === '' || preg_match(AUDIT_PLACEHOLDER, $name) || in_array(mb_strtolower($name), AUDIT_FICTIONAL, true)) {
        $issues[] = ['placeholder', 'The name "' . $name . '" looks like a test or fictional byline: use the real reporter\'s name, or a desk account such as "' . site_name() . ' News Desk".'];
    }
    $desig = trim((string) $u['designation']);
    if ($desig !== '' && in_array(mb_strtolower($desig), AUDIT_ROLE_TITLES, true)) {
        $issues[] = ['role-title', 'The public designation is "' . $desig . '", an account role: readers see it next to the byline. Use the person\'s newsroom title (e.g. Editor, Senior Reporter, Founder).'];
    }
    foreach ($old[$id] ?? [] as $r) {
        if (mb_strtolower(trim((string) $r['user_name'])) !== mb_strtolower($name)) {
            $fict = in_array(mb_strtolower(trim((string) $r['user_name'])), AUDIT_FICTIONAL, true) || preg_match(AUDIT_PLACEHOLDER, (string) $r['user_name']);
            $issues[] = ['renamed', 'Edited stories as "' . $r['user_name'] . '" (' . (int) $r['n'] . ' revision(s), last ' . substr((string) $r['last'], 0, 10) . ')'
                . ($fict ? ': that name looks fictional. Revisions keep it as history; check that no published byline still uses it.' : '. Revisions keep the old name as history.')];
        }
    }
    if ($public) {
        if ($n === 0) {
            $issues[] = ['no-stories', 'Public profile ' . Authors::url((string) $u['author_slug']) . ' has no published story: readers find an empty page. Credit them on their stories, or hide the profile until they publish.'];
        }
        if (trim((string) $u['bio']) === '') {
            $issues[] = ['no-bio', 'No biography on the public profile.'];
        }
        if (trim((string) $u['avatar']) === '') {
            $issues[] = ['no-photo', 'No picture on the public profile.'];
        }
        if ($desig === '') {
            $issues[] = ['no-designation', 'No designation (job title) on the public profile.'];
        }
    } elseif ($n > 0 && (string) $u['status'] === 'active') {
        $issues[] = ['hidden-byline', $n . ' published stor' . ($n === 1 ? 'y is' : 'ies are') . ' credited to this account, but its profile is not public: the byline shows the name without a link.'];
    }
    $problems += count(array_filter($issues, static fn (array $i): bool => $i[0] !== 'renamed' || str_contains($i[1], 'fictional')));
    $report[] = ['id' => $id, 'name' => $name, 'role' => (string) $u['role'], 'status' => (string) $u['status'], 'designation' => $desig,
                 'public' => $public, 'stories' => $n, 'issues' => array_map(static fn (array $i): array => ['check' => $i[0], 'note' => $i[1]], $issues)];
}

if ($json) {
    echo json_encode(['accounts' => $report, 'attention' => $problems], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
} else {
    printf("Author audit: %d staff account(s)\n\n", count($report));
    foreach ($report as $r) {
        printf("#%d %s (%s%s, %s, %d published %s)\n", $r['id'], $r['name'], $r['role'], $r['designation'] !== '' ? ' / ' . $r['designation'] : '',
            $r['public'] ? 'public profile' : 'no public profile', $r['stories'], $r['stories'] === 1 ? 'story' : 'stories');
        foreach ($r['issues'] as $i) {
            printf("   - [%s] %s\n", $i['check'], $i['note']);
        }
        if ($r['issues'] === []) {
            echo "   ok\n";
        }
    }
    echo "\n", $problems === 0 ? "Nothing needs attention.\n" : "$problems item(s) need an editor's attention. Nothing was changed.\n";
}
exit($problems === 0 ? 0 : 1);
