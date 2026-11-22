<?php

declare(strict_types=1);

/**
 * Service tests of the newsroom desk changes: outgoing mail (App\Mailer over SMTP, against tools/fake-smtp.php),
 * contact messages (search, filters, counts, replies with their real result, exact deletion, bulk filter), the
 * assignment desk (search, tab counts), image integrity checks and the AVIF / JPEG copies, push notifications sent
 * to nobody. Creates its own records and removes them. Disposable databases only ("test" in the name, or --any-db).
 *
 *   php tools/desk-test.php --yes [--any-db]
 * The browser flows (dialogs, uploads with progress, inbox on phones) are in tools/a11y/ui-flows.mjs; real push
 * delivery through Google and Mozilla is in tools/a11y/push-real.mjs.
 */
if (PHP_SAPI !== 'cli') { exit(2); }
$o = getopt('', ['yes', 'any-db']);
require dirname(__DIR__) . '/includes/bootstrap.php';

use App\Collab\Assignments;
use App\ContactMessages;
use App\Database;
use App\ImageEngine;
use App\Mailer;
use App\Media;

$db = (string) config('db.name', '');
if (!isset($o['yes']) || (!str_contains(strtolower($db), 'test') && !isset($o['any-db']))) {
    fwrite(STDERR, "Run in a disposable copy: php tools/desk-test.php --yes (database \"$db\")\n");
    exit(2);
}
$pass = 0;
$fail = 0;
$check = static function (bool $ok, string $what, string $detail = '') use (&$pass, &$fail): void {
    $ok ? $pass++ : $fail++;
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . ($detail !== '' ? ' — ' . $detail : '') . "\n";
};
App\Upgrade::run();
$admin = (int) Database::scalar("SELECT id FROM users WHERE role = 'admin' AND status = 'active' ORDER BY id LIMIT 1");
$_SESSION[(new ReflectionClassConstant(App\Auth::class, 'SESSION_KEY'))->getValue()] = $admin;      // signed in as an administrator
$tmp = sys_get_temp_dir() . '/desktest-' . bin2hex(random_bytes(4));
mkdir($tmp . '/mail', 0700, true);

/* ------------------------------------------------------------------ mail */
echo "\n[mail over SMTP]\n";
$port = 25000 + random_int(0, 3000);
$srv = proc_open([PHP_BINARY, __DIR__ . '/fake-smtp.php', '--port=' . $port, '--dir=' . $tmp . '/mail', '--reject=bounce@test.local', '--auth=desk@test.local:right-pass', '--pidfile=' . $tmp . '/smtp.pid'],
    [1 => ['file', $tmp . '/smtp.log', 'a'], 2 => ['file', $tmp . '/smtp.log', 'a']], $pipes);
for ($i = 0; $i < 100; $i++) {                         // wait until the test server accepts connections (up to 10 s on a busy machine)
    $probe = @stream_socket_client('tcp://127.0.0.1:' . $port, $en, $es, 0.2);
    if ($probe) { fclose($probe); break; }
    usleep(100000);
}
$GLOBALS['app_config']['mail'] = ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => $port, 'encryption' => 'none', 'username' => 'desk@test.local',
    'password' => 'right-pass', 'from_email' => 'desk@test.local', 'from_name' => 'Desk, "Ridhu" Times'];
$r = Mailer::send('reader@test.local', "Re: question\r\nBcc: evil@test.local", ".starts with a dot\nline two\n.\nafter a lone dot", ['reply_to' => 'news@test.local']);
$files = glob($tmp . '/mail/*.eml') ?: [];
$raw = $files ? (string) file_get_contents($files[0]) : '';
$check($r['ok'] && $r['transport'] === 'smtp' && count($files) === 1, 'accepted by the SMTP server and reported as sent', json_encode($r));
$check(str_contains($raw, 'X-Fake-To: reader@test.local') && !preg_match('/^Bcc:/mi', $raw) && preg_match('/^Subject: Re: question Bcc: evil@test.local\r?$/m', $raw) === 1, 'a line break in the subject cannot add a header (no Bcc injection)');
preg_match('/\r\n\r\n(.*)$/s', $raw, $mb);
$check(str_contains(base64_decode(trim($mb[1] ?? '')), "after a lone dot") && str_contains(base64_decode(trim($mb[1] ?? '')), ".starts with a dot"), 'the whole body arrives (dot-stuffing)');
$check(str_contains($raw, 'From: "Desk, \"Ridhu\" Times" <desk@test.local>') && str_contains($raw, 'Reply-To: <news@test.local>'), 'From is quoted, Reply-To set');
$r = Mailer::send('bounce@test.local', 'Hello', 'Body');
$check(!$r['ok'] && str_contains((string) $r['error'], 'recipient'), 'a refused recipient is reported as a failure', (string) $r['error']);
$r = Mailer::send('not-an-address', 'Hello', 'Body');
$check(!$r['ok'] && str_contains((string) $r['error'], 'not a valid'), 'an invalid address is refused before connecting');
$GLOBALS['app_config']['mail']['password'] = 'wrong';
$r = Mailer::send('reader@test.local', 'Hello', 'Body');
$check(!$r['ok'] && str_contains((string) $r['error'], 'user name and password'), 'a wrong password is reported', (string) $r['error']);
$GLOBALS['app_config']['mail']['password'] = 'right-pass';
$GLOBALS['app_config']['mail']['port'] = 1;
$r = Mailer::send('reader@test.local', 'Hello', 'Body');
$check(!$r['ok'] && str_contains((string) $r['error'], 'Could not connect'), 'an unreachable server is reported', (string) $r['error']);
$GLOBALS['app_config']['mail']['port'] = $port;
$check(!str_contains(Mailer::describe(), 'right-pass'), 'the description never contains the password');

/* ------------------------------------------------------------------ messages */
echo "\n[messages]\n";
Database::execute("DELETE FROM contact_messages WHERE subject LIKE 'DESKTEST%'");
$ids = [];
for ($i = 1; $i <= 12; $i++) {
    $ids[] = ContactMessages::create(['name' => 'Desk Tester ' . $i, 'email' => $i === 12 ? 'bounce@test.local' : "t$i@test.local", 'subject' => 'DESKTEST ' . $i . ($i % 3 === 0 ? ' 100%_off' : ''), 'body' => 'Body ' . $i, 'ip' => '127.0.0.1']);
}
Database::execute('UPDATE contact_messages SET is_read = 1 WHERE id IN (' . implode(',', array_slice($ids, 0, 4)) . ')');
$c = ContactMessages::counts('DESKTEST');
$check($c === ['all' => 12, 'unread' => 8, 'read' => 4], 'counts for all / unread / read with a search', json_encode($c));
$check(ContactMessages::count('unread', 'DESKTEST') === 8 && count(ContactMessages::search('unread', 'DESKTEST', 5, 5)) === 3, 'filter and pages (offset) are applied in SQL');
$check(ContactMessages::count('all', '100%_') === 4 && ContactMessages::count('all', '%') === 4, 'LIKE wildcards in a search are literal', (string) ContactMessages::count('all', '%'));
$resource = App\Bulk\Registry::get('messages');
$check($resource !== null && $resource->countMatching(['status' => 'unread', 'q' => 'DESKTEST']) === 8, 'bulk "all matching" uses the same filter and search as the list');
$total = (int) Database::scalar('SELECT COUNT(*) FROM contact_messages');
$check(ContactMessages::delete($ids[5]) && (int) Database::scalar('SELECT COUNT(*) FROM contact_messages') === $total - 1 && ContactMessages::find($ids[6]) !== null, 'delete removes exactly one message');
$check(!ContactMessages::delete($ids[5]) && !ContactMessages::delete(0), 'deleting a missing message reports it and touches nothing');
$r = ContactMessages::reply($ids[6], 'Re: DESKTEST', 'Thanks for writing.', null);
$rep = ContactMessages::replies($ids[6]);
$check($r['ok'] && count($rep) === 1 && $rep[0]['status'] === 'sent' && (int) ContactMessages::find($ids[6])['is_read'] === 1, 'a reply is sent, recorded and marks the message read');
$r = ContactMessages::reply($ids[11], 'Re: DESKTEST', 'This bounces.', null);
$rep = ContactMessages::replies($ids[11]);
$check(!$r['ok'] && $rep[0]['status'] === 'failed' && $rep[0]['error'] !== null, 'a refused reply is recorded as failed with the reason');
$r = ContactMessages::reply($ids[7], '', 'x', null);
$check(!$r['ok'] && ContactMessages::replies($ids[7]) === [], 'an empty subject is refused and nothing is recorded');
ContactMessages::delete($ids[6]);
$check((int) Database::scalar('SELECT COUNT(*) FROM contact_message_replies WHERE message_id = :m', [':m' => $ids[6]]) === 0, 'deleting a message removes its replies (foreign key)');
Database::execute("DELETE FROM contact_messages WHERE subject LIKE 'DESKTEST%'");
$stopSmtp = static function () use ($srv, $tmp): void {
    $pid = (int) @file_get_contents($tmp . '/smtp.pid');      // PHP_BINARY may be a wrapper script: stop the server itself
    if ($pid > 0 && function_exists('posix_kill')) { @posix_kill($pid, 15); } elseif ($pid > 0) { @exec('kill ' . $pid); }
    proc_terminate($srv);
};
$stopSmtp();

/* ------------------------------------------------------------------ assignments */
echo "\n[assignments]\n";
$cat = (int) Database::scalar('SELECT id FROM categories ORDER BY id LIMIT 1');
$made = [];
foreach (['assigned' => 'DESKTEST alpha story', 'in_progress' => 'DESKTEST beta story', 'published' => 'DESKTEST gamma story'] as $st => $t) {
    $id = Assignments::createStory($t, $cat, $admin);
    Assignments::save($id, ['reporter_id' => $admin, 'editor_id' => null, 'team' => [], 'priority' => 'normal', 'deadline' => $st === 'assigned' ? date('Y-m-d H:i:00', time() - 3600) : null, 'instructions' => '', 'status' => $st]);
    $made[] = $id;
}
$cnt = Assignments::counts('all', $admin, 'DESKTEST');
$check($cnt[''] === 3 && $cnt['open'] === 2 && $cnt['overdue'] === 1 && $cnt['assigned'] === 1 && $cnt['published'] === 1, 'tab counts (all, open, overdue, per status)', json_encode($cnt));
$check(Assignments::count('all', 'open', $admin, 'beta') === 1 && count(Assignments::list('all', '', $admin, 10, 0, 'DESKTEST')) === 3, 'search by headline in count and list');
$rname = (string) Database::scalar('SELECT name FROM users WHERE id = :i', [':i' => $admin]);
$check(Assignments::count('all', '', $admin, $rname) >= 3, 'search by the reporter\'s name');
foreach ($made as $id) {
    foreach (['article_assignments', 'article_collaborators', 'article_authors', 'article_activity_logs', 'article_revisions', 'article_events', 'article_notifications'] as $t) {
        try { Database::execute("DELETE FROM $t WHERE article_id = :a", [':a' => $id]); } catch (\Throwable) { }
    }
    Database::execute('DELETE FROM articles WHERE id = :a', [':a' => $id]);
}

/* ------------------------------------------------------------------ images */
echo "\n[image integrity and format copies]\n";
$im = imagecreatetruecolor(1400, 900);
for ($i = 0; $i < 20000; $i++) { imagesetpixel($im, random_int(0, 1399), random_int(0, 899), random_int(0, 0xFFFFFF)); }
imagejpeg($im, $tmp . '/ok.jpg', 90);
imagepng($im, $tmp . '/ok.png');
imagewebp($im, $tmp . '/ok.webp', 80);
foreach (['jpg', 'png', 'webp'] as $f) {
    $d = (string) file_get_contents($tmp . "/ok.$f");
    file_put_contents($tmp . "/cut.$f", substr($d, 0, (int) (strlen($d) * 0.6)));
    $check(ImageEngine::integrity($tmp . "/ok.$f", $f, 1400, 900) === null, "a complete $f passes");
    $check(ImageEngine::probe($tmp . "/cut.$f") !== null && ImageEngine::integrity($tmp . "/cut.$f", $f, 1400, 900) !== null, "a cut-off $f passes the header check but fails the integrity check");
}
$threw = '';
try { Media::storeFile($tmp . '/cut.jpg', 'cut.jpg', ['keep_source' => true]); } catch (\RuntimeException $e) { $threw = $e->getMessage(); }
$check(str_contains($threw, 'damaged or incomplete'), 'the library refuses a damaged upload', $threw);
copy($tmp . '/ok.jpg', $tmp . '/desktest-copy.jpg');
$up = Media::storeFile($tmp . '/desktest-copy.jpg', 'desktest-copy.jpg', ['keep_source' => true, 'allow_duplicate' => true, 'sync' => true]);
$kinds = array_keys(Media::derivatives((int) $up['id']));
$m = Media::find((int) $up['id']);
$check(in_array('fallback', $kinds, true) && $m['format'] === 'webp', 'an optimised WebP gets a JPEG fallback copy', implode(',', $kinds));
$check(in_array('avif', $kinds, true) || !ImageEngine::canWrite('avif') || str_contains((string) Database::scalar("SELECT GROUP_CONCAT(message) FROM media_log WHERE media_id = :m", [':m' => $up['id']]), 'AVIF'), 'an AVIF copy is made where the server can encode AVIF', implode(',', $kinds));
$srcset = img_srcset('/' . $m['url']);
$check(!str_contains($srcset, '.avif') && !str_contains($srcset, '-fallback.'), 'format copies never enter srcset (one format per srcset)', $srcset);
foreach (Media::derivatives((int) $up['id']) as $d) { $check(is_file(APP_ROOT . '/' . $d['url']), 'file exists: ' . $d['kind']); }
// remove it
foreach (array_merge(array_column(Media::derivatives((int) $up['id']), 'url'), [(string) $m['url'], (string) ($m['original_url'] ?? '')], array_column(Database::select('SELECT path FROM media_trash WHERE media_id = :m', [':m' => $up['id']]), 'path')) as $f) {
    if ($f !== '') { @unlink(APP_ROOT . '/' . $f); }
}
foreach (['media_derivatives', 'media_metadata', 'media_log', 'media_trash', 'media_jobs', 'media_usage'] as $t) { try { Database::execute("DELETE FROM $t WHERE media_id = :m", [':m' => $up['id']]); } catch (\Throwable) { } }
Database::execute('DELETE FROM media WHERE id = :m', [':m' => $up['id']]);

/* ------------------------------------------------------------------ push to nobody */
echo "\n[push notifications to nobody]\n";
App\Push\Schema::ready();
$aud = App\Push\Notifications::audience(['devices' => ['tablet'], 'browsers' => ['samsung'], 'groups' => [], 'test' => true]);
$check(App\Push\Notifications::audienceCount($aud) === 0, 'the test audience matches nobody');
$spec = App\Push\Payload::blank(); $spec['title'] = 'DESKTEST nobody';
$nid = App\Push\Notifications::create($spec, $aud, 'now', null, ['source' => 'manual']);
Database::execute("UPDATE push_notifications SET title = 'DESKTEST nobody' WHERE id = :i", [':i' => $nid]);
App\Push\Sender::run(10.0, $nid);
$n = App\Push\Notifications::find($nid);
$check($n['status'] === 'failed' && $n['sent_at'] === null && str_contains((string) $n['last_error'], 'no active subscriber'), 'a notification that reached nobody is "failed / not sent", never "sent"', $n['status'] . ' ' . $n['last_error']);
Database::execute('DELETE FROM push_deliveries WHERE notification_id = :i', [':i' => $nid]);
Database::execute('DELETE FROM push_notifications WHERE id = :i', [':i' => $nid]);

exec('rm -rf ' . escapeshellarg($tmp));
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
