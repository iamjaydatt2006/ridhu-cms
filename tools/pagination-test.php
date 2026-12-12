<?php

declare(strict_types=1);

/**
 * Pagination of every public article listing, over HTTP, against a controlled dataset:
 *
 *   php tools/pagination-test.php --yes --base=http://127.0.0.1:8099 [--any-db]
 *
 * Fixture: 53 published stories in a new category, tag and author (groups of them share one publication second, so the
 * id has to break the tie), plus a draft, a scheduled story and a trashed story that must never be listed.
 *
 * For /article/, the category, the tag, the author and the search results, every page is fetched and the article ids it
 * lists are compared with the order computed here with plain SQL (published_at DESC, id DESC):
 *  - the pages together list every eligible story exactly once, in that order (nothing repeated, nothing missing);
 *  - each page holds the page size (the last one the rest), consecutive pages never share a story;
 *  - "?page=1" answers 301 to the clean address, page 0, a word or one past the end answer 404 (never a copy of a page);
 *  - every page's canonical address is its own address; no Load More markup is sent.
 * Cache: pages answered a second time come from the page cache (no database connection); a story published while
 * page 2 is cached is on page 1 at once and pages 1 and 2 still share nothing; unpublishing it puts every page back.
 *
 * Needs a disposable database (its name contains "test", or --any-db). Everything it adds is removed. Exit 1 on failure.
 */
if (PHP_SAPI !== 'cli') { exit(2); }
$o = getopt('', ['yes', 'base:', 'any-db']);
require dirname(__DIR__) . '/includes/bootstrap.php';

use App\Database;

if (!isset($o['yes'], $o['base'])) { fwrite(STDERR, "usage: php tools/pagination-test.php --yes --base=URL [--any-db]\n"); exit(2); }
if (!isset($o['any-db']) && !str_contains((string) config('db.name', ''), 'test')) { fwrite(STDERR, "The database name must contain \"test\" (or --any-db).\n"); exit(2); }
$base = rtrim((string) $o['base'], '/');

$pass = 0;
$fail = 0;
$check = static function (bool $ok, string $what, string $detail = '') use (&$pass, &$fail): bool {
    $ok ? $pass++ : $fail++;
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . ($detail !== '' && !$ok ? "\n         " . mb_substr((string) preg_replace('/\s+/', ' ', $detail), 0, 400) : '') . "\n";
    return $ok;
};
/** @return array{code:int,body:string,location:string,cache:string} */
$get = static function (string $url): array {
    $c = curl_init($url);
    $h = [];
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 60,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $l) use (&$h): int { if (str_contains($l, ':')) { [$k, $v] = explode(':', $l, 2); $h[strtolower(trim($k))] = trim($v); } return strlen($l); }]);
    $b = (string) curl_exec($c);
    return ['code' => (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE), 'body' => $b, 'location' => $h['location'] ?? '', 'cache' => $h['x-ridhu-cache'] ?? ''];
};

// ---------------------------------------------------------------- fixture
$tag = 'pg' . bin2hex(random_bytes(3));
$made = ['articles' => [], 'category' => 0, 'tag' => 0, 'user' => 0];
$cleanup = static function () use (&$made): void {
    foreach ($made['articles'] as $id) {
        foreach (['article_tag', 'article_category', 'article_authors'] as $t) { Database::execute("DELETE FROM $t WHERE article_id = :i", [':i' => $id]); }
        Database::execute('DELETE FROM articles WHERE id = :i', [':i' => $id]);
    }
    if ($made['tag']) { Database::execute('DELETE FROM tags WHERE id = :i', [':i' => $made['tag']]); }
    if ($made['category']) { Database::execute('DELETE FROM categories WHERE id = :i', [':i' => $made['category']]); }
    if ($made['user']) { Database::execute('DELETE FROM users WHERE id = :i', [':i' => $made['user']]); }
    App\PageCache::flush('pagination-test');
};
register_shutdown_function($cleanup);

Database::execute("INSERT INTO categories (name, slug, is_active, show_in_menu, position) VALUES (:n, :s, 1, 0, 999)", [':n' => 'Pagination ' . $tag, ':s' => $tag . '-cat']);
$made['category'] = $catId = Database::lastInsertId();
Database::execute('INSERT INTO tags (name, slug) VALUES (:n, :s)', [':n' => 'Pagination ' . $tag, ':s' => $tag . '-tag']);
$made['tag'] = $tagId = Database::lastInsertId();
Database::execute("INSERT INTO users (name, username, email, password_hash, role, status, author_slug, created_at)
                   VALUES (:n, :u, :e, '!disabled', 'reporter', 'active', :s, NOW())",
    [':n' => 'Pagination Writer ' . $tag, ':u' => $tag . '-writer', ':e' => $tag . '@test.invalid', ':s' => $tag . '-writer']);
$made['user'] = $userId = Database::lastInsertId();

/** One story: $when is an SQL expression for published_at. */
$story = static function (int $n, string $status, string $when) use (&$made, $tag, $catId, $tagId, $userId): int {
    Database::execute("INSERT INTO articles (title, slug, subtitle, content, category_id, author_id, type, status, published_at, modified_at, created_at)
                       VALUES (:t, :s, '', '<p>Pagination fixture.</p>', :c, :u, 'article', :st, $when, $when, NOW())",
        [':t' => "Zqx$tag story $n", ':s' => "$tag-story-$n", ':c' => $catId, ':u' => $userId, ':st' => $status]);
    $id = Database::lastInsertId();
    Database::execute('INSERT INTO article_tag (article_id, tag_id) VALUES (:a, :t)', [':a' => $id, ':t' => $tagId]);
    App\Collab\Credits::ensurePrimary($id, $userId);         // the byline row an editor's save writes
    $made['articles'][] = $id;
    return $id;
};
// 53 published: in groups of up to 7 that share the same second (ties decided by the id), newest group first
for ($n = 1; $n <= 53; $n++) {
    $story($n, 'published', 'NOW() - INTERVAL ' . (2 + intdiv($n - 1, 7)) . ' HOUR');
}
$story(901, 'draft', 'NULL');
$story(902, 'scheduled', 'NOW() + INTERVAL 2 DAY');
$story(903, 'trash', 'NOW() - INTERVAL 1 HOUR');
App\PageCache::flush('pagination-test');
App\Cache::forgetHome();

// ---------------------------------------------------------------- expectations (plain SQL, independent of the code under test)
$eligible = "a.status = 'published' AND a.published_at <= NOW()";
$order = 'ORDER BY a.published_at DESC, a.id DESC';
$ids = static fn (string $sql, array $p = []): array => array_map('intval', array_column(Database::select($sql, $p), 'id'));
$per = max(4, (int) setting('posts_per_page', '12'));
$perArchive = App\Archive::perPage('archive_articles_per_page', 12);
$archives = [
    'all articles' => [base_url('article/'), $perArchive,
        static fn () => $ids("SELECT a.id FROM articles a JOIN categories c ON c.id = a.category_id JOIN users u ON u.id = a.author_id WHERE $eligible $order")],
    'category' => [category_url($tag . '-cat'), $per,
        static fn () => $ids("SELECT a.id FROM articles a WHERE $eligible AND a.category_id = :c $order", [':c' => $catId])],
    'tag' => [tag_slug_url($tag . '-tag'), $per,
        static fn () => $ids("SELECT a.id FROM articles a JOIN article_tag t ON t.article_id = a.id WHERE $eligible AND t.tag_id = :t $order", [':t' => $tagId])],
    'author' => [App\Authors::url($tag . '-writer'), $per,
        static fn () => $ids("SELECT a.id FROM articles a WHERE $eligible AND a.author_id = :u $order", [':u' => $userId])],
    'search' => [base_url('search') . '?q=' . rawurlencode('Zqx' . $tag), $per,
        static fn () => $ids("SELECT a.id FROM articles a WHERE $eligible AND a.title LIKE :q $order", [':q' => 'Zqx' . $tag . '%'])],
];
$slugToId = static function (): array {
    return array_column(Database::select('SELECT id, slug FROM articles'), 'id', 'slug');
};
$pageUrl = static fn (string $url, int $p): string => $p <= 1 ? $url : $url . (str_contains($url, '?') ? '&' : '?') . 'page=' . $p;

/** The stories a listing page shows, in order: article links inside the listing, up to its pager. @return list<int> */
$listed = static function (string $html) use ($slugToId): array {
    $start = false;
    foreach (['data-listing', 'data-feed'] as $marker) {
        if (($start = strpos($html, $marker)) !== false) { break; }
    }
    if ($start === false) { return []; }
    $end = strlen($html);
    foreach (['class="dyn-pager"', 'data-load-more', '<aside'] as $stop) {
        if (($p = strpos($html, $stop, $start)) !== false && $p < $end) { $end = $p; }
    }
    preg_match_all('~href="[^"]*/article/([^"/?#]+)"~', substr($html, $start, $end - $start), $m);
    $map = $slugToId();
    $out = [];
    foreach ($m[1] as $slug) {
        $id = (int) ($map[rawurldecode($slug)] ?? 0);
        if ($id > 0 && ($out === [] || end($out) !== $id)) { $out[] = $id; }   // a card links its story twice (image, headline)
    }
    return array_values(array_unique($out));
};
$canonical = static fn (string $html): string => preg_match('#<link rel="canonical" href="([^"]+)"#', $html, $m) ? html_entity_decode($m[1]) : '';

/** Fetch every page of a listing. @return array{pages:list<list<int>>,codes:list<int>,cache:list<string>,canon:list<string>,html:list<string>} */
$walk = static function (string $url, int $pages) use ($get, $listed, $canonical, $pageUrl): array {
    $out = ['pages' => [], 'codes' => [], 'cache' => [], 'canon' => [], 'html' => []];
    for ($p = 1; $p <= $pages; $p++) {
        $r = $get($pageUrl($url, $p));
        $out['codes'][] = $r['code'];
        $out['cache'][] = $r['cache'];
        $out['pages'][] = $listed($r['body']);
        $out['canon'][] = $canonical($r['body']);
        $out['html'][] = $r['body'];
    }
    return $out;
};
$overlaps = static function (array $pages): array {
    $o = [];
    for ($i = 1; $i < count($pages); $i++) {
        if (($x = array_intersect($pages[$i - 1], $pages[$i])) !== []) { $o[] = 'pages ' . $i . '/' . ($i + 1) . ': ' . implode(',', $x); }
    }
    return $o;
};

// ---------------------------------------------------------------- every listing, every page
foreach ($archives as $name => [$url, $size, $expect]) {
    echo "\n[$name: $url]\n";
    $want = $expect();
    $pages = max(1, (int) ceil(count($want) / $size));
    $w = $walk($url, $pages);
    $flat = array_merge(...$w['pages']);
    $check(array_unique($w['codes']) === [200], "all $pages page(s) answer 200", implode(',', $w['codes']));
    $check($flat === $want, 'the pages together list every eligible story once, newest first, ties by id (' . count($want) . ' stories)',
        'missing: ' . implode(',', array_slice(array_diff($want, $flat), 0, 8)) . '; extra: ' . implode(',', array_slice(array_diff($flat, $want), 0, 8))
        . '; repeated: ' . implode(',', array_slice(array_keys(array_filter(array_count_values($flat), static fn ($c) => $c > 1)), 0, 8)));
    $check($overlaps($w['pages']) === [], 'consecutive pages share no story', implode('; ', $overlaps($w['pages'])));
    $sizes = array_map('count', $w['pages']);
    $wantSizes = array_merge(array_fill(0, $pages - 1, $size), [count($want) - ($pages - 1) * $size]);
    $check($sizes === $wantSizes, 'each page holds ' . $size . ' stories, the last one the rest', implode(',', $sizes) . ' instead of ' . implode(',', $wantSizes));
    $badCanon = [];
    foreach ($w['canon'] as $i => $c) { if ($name !== 'search' && $c !== $pageUrl($url, $i + 1)) { $badCanon[] = ($i + 1) . ': ' . $c; } }
    $check($badCanon === [], 'every page is its own canonical address', implode('; ', $badCanon));
    $check(!array_filter($w['html'], static fn (string $h): bool => str_contains($h, 'data-load-more') || str_contains($h, 'class="load-more')), 'no page sends Load More markup');
    if ($pages > 1) {
        $r = $get($pageUrl($url, 1) . (str_contains($url, '?') ? '&' : '?') . 'page=1');
        $check($r['code'] === 301 && $r['location'] === $url, '"?page=1" answers 301 to the clean address', $r['code'] . ' ' . $r['location']);
    }
    $bad = [];
    foreach ([(string) ($pages + 1), '0', 'two', '-1'] as $p) {
        $r = $get($url . (str_contains($url, '?') ? '&' : '?') . 'page=' . $p);
        if ($r['code'] !== 404) { $bad[] = "page=$p: HTTP {$r['code']}"; }
    }
    $check($bad === [], 'page 0, a word, a negative page and one past the end answer 404 (never a copy of another page)', implode('; ', $bad));
}

// ---------------------------------------------------------------- the other lists on the same engine
echo "\n[the other lists: directories, live blogs, web stories, home]\n";
foreach ([base_url('category/'), base_url('tag/'), App\Authors::directoryUrl(), base_url('live/'), base_url('web-stories/')] as $url) {
    $one = $get($url);
    $far = $get($url . (str_contains($url, '?') ? '&' : '?') . 'page=9999');
    $first = $get($url . (str_contains($url, '?') ? '&' : '?') . 'page=1');
    $check($one['code'] === 200 && $far['code'] === 404 && $first['code'] === 301,
        parse_url($url, PHP_URL_PATH) . ': page 1 answers 200, "?page=1" 301, a page past the end 404', "{$one['code']} / {$first['code']} / {$far['code']}");
    $check(!str_contains($one['body'], 'data-load-more'), parse_url($url, PHP_URL_PATH) . ': no Load More markup');
}
$home = $get(base_url());
$check($home['code'] === 200 && !str_contains($home['body'], 'data-load-more'), 'the home page answers 200 without Load More markup');
$js = (string) @file_get_contents(APP_ROOT . '/assets/js/main.js');
$check(!str_contains($js, 'data-load-more') && !str_contains($js, "'partial'") && !str_contains($js, 'IntersectionObserver'),
    'the public script fetches no list pages (no Load More, no infinite scrolling)');

// ---------------------------------------------------------------- page cache
echo "\n[page cache]\n";
[$url, $size, $expect] = $archives['all articles'];
$pages = max(1, (int) ceil(count($expect()) / $size));
$walk($url, $pages);                                         // fill
$again = $walk($url, min(3, $pages));
$check(array_unique($again['cache']) === ['HIT'], 'pages asked for a second time come from the page cache (no database connection)', implode(',', $again['cache']));

foreach (['all articles', 'category', 'tag'] as $name) {
    [$url, $size, $expect] = $archives[$name];
    $fresh = $story(990 + array_search($name, ['all articles', 'category', 'tag'], true), 'draft', 'NULL');   // a draft nobody sees yet
    App\PageCache::flush('pagination-test');                  // the raw fixture insert above is not an editor's save: start clean
    $get($pageUrl($url, 2));                                  // page 2 is cached first, as a crawler or a reader would leave it
    App\Articles::setStatus($fresh, 'published');             // then the editor publishes (StoryInvalidation, the real path)
    $p1 = $listed($get($url)['body']);
    $p2 = $listed($get($pageUrl($url, 2))['body']);
    $want = $expect();
    $check(($p1[0] ?? 0) === $fresh, "$name: a story published while page 2 is cached is first on page 1", 'page 1 starts with ' . ($p1[0] ?? 'nothing'));
    $check(array_intersect($p1, $p2) === [] && array_merge($p1, $p2) === array_slice($want, 0, 2 * $size),
        "$name: pages 1 and 2 still list consecutive stories with nothing repeated or skipped",
        'shared: ' . implode(',', array_intersect($p1, $p2)) . '; page 2 starts with ' . ($p2[0] ?? '-') . ', expected ' . ($want[$size] ?? '-'));
    App\Articles::setStatus($fresh, 'trash');
    $w = $walk($url, max(1, (int) ceil(count($expect()) / $size)));
    $check(array_merge(...$w['pages']) === $expect(), "$name: after the story is unpublished every page is back to the stories before it");
}

// Every listing must follow a story change by itself, through the scope StoryInvalidation drops ("content" and the
// listing's own), never by relying on some other code path flushing the whole page cache as a side effect.
echo "\n[listings follow the selective invalidation]\n";
foreach ($archives as $name => [$url, $size]) {
    if ($name === 'search') { continue; }                     // search results are never stored in the page cache
    App\PageCache::flush('pagination-test');
    $get($pageUrl($url, 2));
    $warm = $get($pageUrl($url, 2))['cache'];
    App\PageCache::invalidate(['content', 'category:' . $catId, 'tag:' . $tagId, 'author:' . $userId], 'pagination-test');
    $after = $get($pageUrl($url, 2))['cache'];
    $check($warm === 'HIT' && $after !== 'HIT', "$name: page 2 is dropped when stories change (selective invalidation alone)", "before: $warm, after: $after");
}

echo "\n" . ($fail === 0 ? "ALL $pass CHECKS PASSED" : "$fail FAILED, $pass passed") . "\n";
exit($fail === 0 ? 0 : 1);
