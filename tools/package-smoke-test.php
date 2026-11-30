<?php

declare(strict_types=1);

/**
 * Black-box test of an installed site, over HTTP only (it never loads the site's code, so it tests exactly what a
 * visitor and an editor get from a release package):
 *
 *   php tools/package-smoke-test.php BASE_URL --user=ADMIN --pass=PASSWORD [--image=FILE.png] [--tag=NAME]
 *
 * Signs in to the admin, creates and publishes a story through the article editor form, uploads an image through the
 * media library, and checks the public site: home page, the story page, the sitemaps and the feed, private files
 * refused, and the installer closed. The last line is "RESULT <story slug> <image path>", so a later step can check
 * that a restore brought both back. Exit 1 on the first failure.
 */

$args = [];
foreach (array_slice($argv, 2) as $a) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/s', $a, $m)) { $args[$m[1]] = $m[2] ?? '1'; }
}
$base = rtrim((string) ($argv[1] ?? ''), '/');
if (!preg_match('#^https?://#', $base) || !isset($args['user'], $args['pass'])) {
    fwrite(STDERR, "usage: php tools/package-smoke-test.php BASE_URL --user=ADMIN --pass=PASSWORD [--image=FILE] [--tag=NAME]\n");
    exit(2);
}
$tag = preg_replace('/[^a-z0-9]/', '', strtolower((string) ($args['tag'] ?? bin2hex(random_bytes(3))))) ?: 'smoke';

$pass = 0;
function ok(bool $c, string $what, string $detail = ''): void
{
    global $pass;
    if (!$c) { fwrite(STDERR, "FAIL: $what" . ($detail !== '' ? "\n      " . substr(preg_replace('/\s+/', ' ', $detail), 0, 700) : '') . "\n"); exit(1); }
    $pass++;
    echo "ok   $what\n";
}

final class Http
{
    private string $jar;
    public function __construct(private string $base) { $this->jar = (string) tempnam(sys_get_temp_dir(), 'smoke'); }
    public function __destruct() { @unlink($this->jar); }
    /** @return array{code:int,body:string,type:string,location:string} */
    public function req(string $method, string $path, $post = null, array $headers = [], bool $follow = false): array
    {
        $c = curl_init(str_starts_with($path, 'http') ? $path : $this->base . $path);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_HEADER => true,
            CURLOPT_FOLLOWLOCATION => $follow, CURLOPT_TIMEOUT => 120, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers]);
        if ($post !== null) { curl_setopt($c, CURLOPT_POSTFIELDS, $post); }
        $raw = (string) curl_exec($c);
        $hs = (int) curl_getinfo($c, CURLINFO_HEADER_SIZE);
        $head = substr($raw, 0, $hs);
        return ['code' => (int) curl_getinfo($c, CURLINFO_HTTP_CODE), 'body' => substr($raw, $hs), 'type' => (string) curl_getinfo($c, CURLINFO_CONTENT_TYPE),
            'location' => preg_match('/^Location:\s*(\S+)/mi', $head, $m) ? $m[1] : ''];
    }
}

/** Every successful (named) form field of the first form that holds $marker, as the browser would send it. */
function form_fields(string $html, string $marker): array
{
    $d = new DOMDocument();
    @$d->loadHTML('<?xml encoding="utf-8"?>' . $html);
    foreach ($d->getElementsByTagName('form') as $f) {
        if (!str_contains($d->saveHTML($f), $marker)) { continue; }
        $out = [];
        foreach ((new DOMXPath($d))->query('.//input|.//textarea|.//select', $f) as $el) {
            /** @var DOMElement $el */
            $n = $el->getAttribute('name');
            if ($n === '' || $el->hasAttribute('disabled')) { continue; }
            $t = strtolower($el->getAttribute('type'));
            if ($el->tagName === 'input' && in_array($t, ['submit', 'button', 'file', 'image', 'reset'], true)) { continue; }
            if ($el->tagName === 'input' && in_array($t, ['checkbox', 'radio'], true) && !$el->hasAttribute('checked')) { continue; }
            if ($el->tagName === 'select') {
                $v = null;
                foreach ($el->getElementsByTagName('option') as $o) {
                    if ($v === null || $o->hasAttribute('selected')) { $v = $o->getAttribute('value'); }   // the selected option, else the first
                    if ($o->hasAttribute('selected')) { break; }
                }
                $v = (string) $v;
                $out[] = [$n, $v];
            } else {
                $out[] = [$n, $el->tagName === 'textarea' ? $el->textContent : $el->getAttribute('value')];
            }
        }
        return $out;
    }
    return [];
}

function encode(array $pairs): string
{
    return implode('&', array_map(static fn (array $p): string => rawurlencode($p[0]) . '=' . rawurlencode((string) $p[1]), $pairs));
}

$h = new Http($base);

// ---------------------------------------------------------------- the installer is closed, private files are refused
$i = $h->req('GET', '/install.php');
ok($i['code'] === 404 || ($i['code'] === 200 && str_contains($i['body'], 'Already installed') && !str_contains($i['body'], 'Connect the database')), 'the installer is closed (HTTP ' . $i['code'] . ')');
foreach (['/config/config.php', '/config/install.lock', '/database/install.sql', '/src/Cms.php', '/storage/', '/release.json', '/includes/bootstrap.php'] as $p) {
    $r = $h->req('GET', $p);
    ok(in_array($r['code'], [403, 404], true) && !str_contains($r['body'], "'pass'"), "$p is refused (HTTP {$r['code']})");
}

// ---------------------------------------------------------------- sign in
$l = $h->req('GET', '/admin/login.php');
ok($l['code'] === 200 && preg_match('/name="_csrf" value="([^"]+)"/', $l['body'], $m) === 1, 'the sign-in page opens');
$r = $h->req('POST', '/admin/login.php', encode([['_csrf', html_entity_decode($m[1])], ['identifier', $args['user']], ['password', $args['pass'] . 'x']]));
ok($r['location'] === '' || !str_contains($r['location'], 'index.php'), 'a wrong password is refused');
$l = $h->req('GET', '/admin/login.php');
preg_match('/name="_csrf" value="([^"]+)"/', $l['body'], $m);
$r = $h->req('POST', '/admin/login.php', encode([['_csrf', html_entity_decode($m[1])], ['identifier', $args['user']], ['password', $args['pass']]]));
ok(str_contains($r['location'], 'index.php'), 'the administrator signs in', $r['location'] . ' ' . $r['code']);
$dash = $h->req('GET', '/admin/index.php');
ok($dash['code'] === 200 && str_contains($dash['body'], 'logout'), 'the dashboard opens');

// ---------------------------------------------------------------- create and publish a story through the editor
$e = $h->req('GET', '/admin/article-edit.php', null, [], true);
ok($e['code'] === 200 && str_contains($e['body'], 'name="title"'), 'the article editor opens');
$fields = form_fields($e['body'], 'name="title"');
ok($fields !== [], 'the editor form has its fields');
preg_match_all('/name="categories\[\]" value="(\d+)"/', $e['body'], $cm);
ok(($cm[1] ?? []) !== [], 'categories are offered');
$cat = (int) $cm[1][0];
$title = 'Release check ' . $tag;
$slug = 'release-check-' . $tag;
$set = ['title' => $title, 'slug' => $slug, 'subtitle' => 'Published by the release package test', 'category_id' => (string) $cat,
    'content' => '<p>This story was written through the editor of the installed release package (' . $tag . '). Ünïcödé 😀 नमस्ते.</p><p>Second paragraph.</p>'];
$out = [];
foreach ($fields as [$n, $v]) {
    if (array_key_exists($n, $set) || $n === 'categories[]' || $n === 'wf_action') { continue; }
    $out[] = [$n, $v];
}
foreach ($set as $n => $v) { $out[] = [$n, $v]; }
$out[] = ['categories[]', (string) $cat];
$out[] = ['wf_action', 'publish'];
$out[] = ['confirm_duplicate', '1'];
$s = $h->req('POST', '/admin/article-edit.php', encode($out));
if ($s['code'] === 200 && preg_match_all('#<(?:li|p)[^>]*class="[^"]*(?:error|err)[^"]*"[^>]*>(.*?)</#s', $s['body'], $em)) {
    fwrite(STDERR, 'editor said: ' . strip_tags(implode(' | ', array_slice($em[1], 0, 5))) . "\n");
}
ok(in_array($s['code'], [302, 303], true) && str_contains($s['location'], 'article-edit.php'), 'the story is saved and published through the editor (HTTP ' . $s['code'] . ')', $s['location']);
// the CMS may make the address unique (it adds a number): take the public address from the saved story's editor page
$ed = $h->req('GET', $s['location'], null, [], true);
if (preg_match('#href="(?:https?://[^/"]+)?/article/(' . preg_quote($slug, '#') . '[a-z0-9-]*)"#', $ed['body'] . $h->req('GET', '/')['body'], $sm1)) {
    $slug = $sm1[1];
}
$pub = $h->req('GET', '/article/' . $slug);
ok($pub['code'] === 200 && str_contains($pub['body'], $title) && str_contains($pub['body'], 'नमस्ते'), 'the story page renders on the public site with its text');

// ---------------------------------------------------------------- upload an image
$img = (string) ($args['image'] ?? '');
if ($img === '' || !is_file($img)) {
    $img = sys_get_temp_dir() . '/smoke-' . $tag . '.png';
    if (function_exists('imagecreatetruecolor')) {
        $g = imagecreatetruecolor(1200, 800);
        imagefilledrectangle($g, 0, 0, 1199, 799, (int) imagecolorallocate($g, 30, 90, 160));
        imagefilledellipse($g, 600, 400, 500, 500, (int) imagecolorallocate($g, 240, 200, 40));
        imagepng($g, $img);
    } else {
        file_put_contents($img, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
    }
}
$ml = $h->req('GET', '/admin/media.php', null, [], true);
$csrf = preg_match('/name="csrf-token" content="([^"]+)"/', $ml['body'], $mm) || preg_match('/name="_csrf" value="([^"]+)"/', $ml['body'], $mm) ? html_entity_decode($mm[1]) : '';
ok($ml['code'] === 200 && $csrf !== '', 'the media library opens');
$u = $h->req('POST', '/admin/media-upload.php', ['file' => new CURLFile($img, 'image/png', 'release-check-' . $tag . '.png'), 'hint' => 'release check'], ['X-CSRF: ' . $csrf]);
$uj = json_decode($u['body'], true);
ok($u['code'] === 200 && is_array($uj) && !empty($uj['url']), 'an image uploads to the media library', $u['code'] . ' ' . $u['body']);
$file = $h->req('GET', (string) $uj['url']);
ok($file['code'] === 200 && str_starts_with($file['type'], 'image/') && strlen($file['body']) > 60, 'the uploaded image is served (' . $file['type'] . ', ' . strlen($file['body']) . ' bytes)');
$evil = sys_get_temp_dir() . '/smoke-evil.png';
file_put_contents($evil, "<?php echo 'x';");
$bad = $h->req('POST', '/admin/media-upload.php', ['file' => new CURLFile($evil, 'image/png', 'evil.png')], ['X-CSRF: ' . $csrf]);
ok($bad['code'] >= 400, 'a PHP file disguised as an image is refused (HTTP ' . $bad['code'] . ')');
@unlink($evil);
$nocsrf = $h->req('POST', '/admin/media-upload.php', ['file' => new CURLFile($img, 'image/png', 'x.png')]);
ok(in_array($nocsrf['code'], [400, 403, 419], true), 'an upload without the CSRF token is refused (HTTP ' . $nocsrf['code'] . ')');

// ---------------------------------------------------------------- public site
$anon = new Http($base);
$home = $anon->req('GET', '/');
ok($home['code'] === 200 && str_contains($home['body'], '</html>') && str_contains($home['body'], $title), 'the home page renders and lists the new story');
$sm = $anon->req('GET', '/sitemap.xml');
ok($sm['code'] === 200 && str_contains($sm['type'], 'xml'), 'sitemap.xml answers');
$posts = $anon->req('GET', '/post-sitemap-1.xml');
ok($posts['code'] === 200 && str_contains($posts['body'], '/article/' . $slug), 'the post sitemap lists the new story');
$feed = $anon->req('GET', '/feed.xml');
ok($feed['code'] === 200 && str_contains($feed['body'], $slug), 'the feed lists the new story');
$nf = $anon->req('GET', '/article/does-not-exist-' . $tag);
ok($nf['code'] === 404, 'a missing story answers 404');
$adm = $anon->req('GET', '/admin/index.php');
ok(in_array($adm['code'], [302, 303], true), 'the admin needs a session (HTTP ' . $adm['code'] . ')');

echo "\n$pass checks passed\nRESULT $slug " . strtok((string) $uj['url'], '?') . "\n";
