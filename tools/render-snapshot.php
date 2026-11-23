<?php

declare(strict_types=1);

/**
 * How stored content renders, for comparing two versions of the HTML sanitiser and renderer (existing-content
 * compatibility). Read-only: it renders every story, page and live update the way the site does and writes the
 * result to a JSON file; with --compare it reports every item whose output changed and how.
 *
 *   php tools/render-snapshot.php --out=/tmp/before.json
 *   … change the code …
 *   php tools/render-snapshot.php --out=/tmp/after.json --compare=/tmp/before.json [--show=5]
 *
 * Rendering: stories through App\Html::clean (with the headline as image alt fallback), article_toc and
 * App\MediaGalleries::embed, as article.php does; pages through page_body(); live updates through App\Html::clean.
 */
if (PHP_SAPI !== 'cli') { exit(2); }
$o = getopt('', ['out:', 'compare:', 'show:']);
require dirname(__DIR__) . '/includes/bootstrap.php';

use App\Database;

if (empty($o['out'])) {
    fwrite(STDERR, "usage: php tools/render-snapshot.php --out=FILE [--compare=EARLIER_FILE] [--show=N]\n");
    exit(2);
}
$snap = [];
foreach (Database::select('SELECT id, title, content FROM articles ORDER BY id') as $a) {
    $html = article_toc(App\Html::clean((string) $a['content'], (string) $a['title']))['html'];
    $snap['article:' . $a['id']] = App\MediaGalleries::embed((string) $html);
}
try {
    foreach (Database::select('SELECT slug, content FROM pages ORDER BY slug') as $p) {
        $snap['page:' . $p['slug']] = page_body((string) $p['content']);
    }
} catch (Throwable) {
}
try {
    foreach (Database::select('SELECT id, body FROM live_updates ORDER BY id') as $u) {
        $snap['live:' . $u['id']] = App\Html::clean((string) $u['body']);
    }
} catch (Throwable) {
}
// editor output of every kind the site already stores (the dev databases hold plain paragraphs only)
foreach (glob(__DIR__ . '/fixtures/legacy-*.html') ?: [] as $f) {
    $snap['fixture:' . basename($f)] = App\Html::clean((string) file_get_contents($f), 'Fixture');
}
file_put_contents((string) $o['out'], json_encode($snap, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
echo count($snap) . ' items rendered → ' . $o['out'] . "\n";

if (!empty($o['compare'])) {
    $old = json_decode((string) file_get_contents((string) $o['compare']), true) ?: [];
    $changed = [];
    foreach ($snap as $k => $v) {
        if (!array_key_exists($k, $old)) { $changed[$k] = 'new item'; continue; }
        if ($old[$k] !== $v) { $changed[$k] = $v; }
    }
    $gone = array_diff_key($old, $snap);
    $show = (int) ($o['show'] ?? 5);
    echo count($changed) . ' of ' . count($snap) . ' items render differently' . ($gone !== [] ? ', ' . count($gone) . ' missing' : '') . "\n";
    $text = static fn (string $h): string => trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($h), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    $lostText = 0;
    foreach ($changed as $k => $v) {
        if ($v !== 'new item' && $text((string) $old[$k]) !== $text((string) $v)) { $lostText++; }
    }
    echo $lostText . " items whose visible text changed\n";
    foreach (array_slice($changed, 0, $show, true) as $k => $v) {
        if ($v === 'new item') { echo "  $k: new\n"; continue; }
        $a = (string) $old[$k];
        $b = (string) $v;
        $i = 0;
        while ($i < min(strlen($a), strlen($b)) && $a[$i] === $b[$i]) { $i++; }
        echo "  $k: first difference at byte $i\n    before: " . substr($a, max(0, $i - 60), 160) . "\n    after:  " . substr($b, max(0, $i - 60), 160) . "\n";
    }
    exit($lostText === 0 ? 0 : 1);
}
