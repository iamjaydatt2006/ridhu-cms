<?php

declare(strict_types=1);

/**
 * Admin → SEO & Distribution → Structured Data: fetch any public page of this site as a visitor would,
 * show its JSON-LD graph (entities, references) and run the same checks as the CLI validator (App\PageAudit).
 * Links open the page in Google's Rich Results Test and the Schema.org validator; those run on Google's side.
 */
require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Database;
use App\PageAudit;

Auth::requirePermission('seo');
$origin = rtrim(base_url(), '/');
$picks = array_filter([
    'Home page'          => '/',
    'Latest article'     => ($s = Database::scalar("SELECT slug FROM articles WHERE status = 'published' AND published_at <= NOW() ORDER BY published_at DESC, id DESC LIMIT 1")) ? (string) parse_url(article_url((string) $s), PHP_URL_PATH) : null,
    'Live blog'          => ($s = Database::scalar("SELECT slug FROM articles WHERE type = 'live_blog' AND status = 'published' AND published_at <= NOW() ORDER BY published_at DESC LIMIT 1")) ? '/live/' . $s : null,
    'Category'           => ($s = Database::scalar("SELECT c.slug FROM categories c JOIN articles a ON a.category_id = c.id AND a.status = 'published' WHERE c.is_active = 1 GROUP BY c.id, c.slug ORDER BY COUNT(*) DESC LIMIT 1")) ? '/category/' . $s : null,
    'Tag'                => ($s = Database::scalar("SELECT t.slug FROM tags t JOIN article_tag x ON x.tag_id = t.id JOIN articles a ON a.id = x.article_id AND a.status = 'published' GROUP BY t.id, t.slug ORDER BY COUNT(*) DESC LIMIT 1")) ? '/tag/' . $s : null,
    'Author'             => ($s = Database::scalar("SELECT u.username FROM users u JOIN articles a ON a.author_id = u.id AND a.status = 'published' GROUP BY u.id, u.username ORDER BY COUNT(*) DESC LIMIT 1")) ? '/author/' . $s : null,
    'All articles'       => '/article/',
    'Web Stories'        => '/web-stories/',
    'About page'         => '/about-us.php',
]);

$path = '';
$res = null;
$code = 0;
$fetchError = '';
if (isset($_GET['url']) && is_string($_GET['url']) && trim($_GET['url']) !== '') {
    $raw = trim($_GET['url']);
    if (str_starts_with($raw, $origin)) {
        $raw = substr($raw, strlen($origin));
    }
    // only paths of this site (no other hosts: this is not a proxy)
    if (!preg_match('#^/[^\s]*$#', $raw) || preg_match('#^/(admin|api)(/|$)#', $raw)) {
        $fetchError = 'Enter a public address of this site, such as /article/your-story.';
    } else {
        $path = $raw;
        $r = App\Http::get($origin . $path, 'GET', 20);
        $code = (int) ($r['code'] ?? 0);
        if ($r === null) {
            $fetchError = 'The page could not be loaded from the server.';
        } elseif ($code !== 200) {
            $fetchError = 'The page answered HTTP ' . $code . (isset($r['headers']['location']) ? ' (redirects to ' . $r['headers']['location'] . ')' : '') . '. Structured data is checked on pages that answer 200.';
        } else {
            $res = PageAudit::inspect((string) $r['body'], (string) strtok($path, '#'));
        }
    }
}
$errors = $res ? array_values(array_filter($res['findings'], static fn ($f) => $f[0] === 'ERROR')) : [];
$warns = $res ? array_values(array_filter($res['findings'], static fn ($f) => $f[0] !== 'ERROR')) : [];
$publicUrl = $path !== '' ? App\Seo::canonical($path) : '';

$adminTitle  = 'Structured Data';
$adminActive = 'seo-schema';
require __DIR__ . '/includes/head.php';
?>
<div class="page-head"><div><h1>Structured Data</h1><p>See the JSON-LD a page publishes (one connected <code>@graph</code> built by the SEO engine from the database) and check it: valid JSON, known types, unique <code>@id</code>s, no dangling references, ISO dates, required article properties, breadcrumb matching the visible one.</p></div></div>

<section class="panel" aria-labelledby="scPickH">
  <div class="panel-head"><h2 class="panel-title" id="scPickH">Page</h2></div>
  <div class="panel-body form-stack">
    <form method="get" class="filters" role="search"><label class="sr-only" for="scUrl">Address on this site</label>
      <input id="scUrl" name="url" value="<?= e($path) ?>" placeholder="/article/your-story" style="min-width:min(100%,420px)"><button class="btn" type="submit"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>Check</button></form>
    <p class="btn-group"><?php foreach ($picks as $l => $p): ?><a class="btn sm ghost" href="seo-schema.php?url=<?= e(rawurlencode((string) $p)) ?>"><?= e($l) ?></a><?php endforeach; ?></p>
  </div>
</section>

<?php if ($fetchError !== ''): ?><div class="alert alert-danger" role="alert"><?= e($fetchError) ?></div><?php endif; ?>
<?php if ($res !== null): $graph = $res['graph']['@graph'] ?? []; ?>
<div class="alert <?= $errors === [] ? 'alert-success' : 'alert-danger' ?>" role="status"><span><strong><?= e($path) ?></strong>: <?= count($errors) ?> error(s), <?= count($warns) ?> warning(s) in the page metadata and structured data.</span></div>
<div class="grid2">
  <section class="panel" aria-labelledby="scFindH">
    <div class="panel-head"><h2 class="panel-title" id="scFindH">Findings</h2>
      <span class="btn-group">
        <a class="btn sm ghost" href="https://search.google.com/test/rich-results?url=<?= e(rawurlencode($publicUrl)) ?>" target="_blank" rel="noopener">Rich Results Test<span class="sr-only"> (opens in a new tab)</span></a>
        <a class="btn sm ghost" href="https://validator.schema.org/#url=<?= e(rawurlencode($publicUrl)) ?>" target="_blank" rel="noopener">Schema.org validator<span class="sr-only"> (opens in a new tab)</span></a>
      </span></div>
    <?php if ($res['findings'] === []): ?><div class="empty-s">No problems found by the built-in checks.</div><?php else: ?>
    <ul class="list-r"><?php foreach ($res['findings'] as [$lvl, $msg]): ?><li><span class="pill <?= $lvl === 'ERROR' ? 'p-rej' : 'p-pend' ?>"><?= $lvl === 'ERROR' ? 'Error' : 'Warning' ?></span><span class="tx"><?= e($msg) ?></span></li><?php endforeach; ?></ul>
    <?php endif; ?>
    <div class="panel-body"><p class="hint">The external validators need the page to be reachable on the public internet<?= preg_match('#//(localhost|127\.)#', $origin) ? ' (this is a development address, so they cannot reach it)' : '' ?>.</p></div>
  </section>
  <section class="panel" aria-labelledby="scEntH">
    <div class="panel-head"><h2 class="panel-title" id="scEntH">Entities <span class="count"><?= count($graph) ?></span></h2></div>
    <div class="tbl-wrap"><table data-nosort aria-labelledby="scEntH"><thead><tr><th scope="col">Type</th><th scope="col">@id</th><th scope="col">Properties</th></tr></thead><tbody>
      <?php foreach ($graph as $n): ?><tr><td><?= e((string) ($n['@type'] ?? '')) ?></td><td class="ls-title"><code><?= e((string) ($n['@id'] ?? '—')) ?></code></td><td><?= count($n) - 2 ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
    <div class="panel-body"><dl class="ml-dl"><dt>Title</dt><dd><?= e($res['title']) ?></dd><dt>Description</dt><dd><?= e($res['description']) ?: '<span class="ml-unknown">none</span>' ?></dd><dt>Canonical</dt><dd><?= e($res['canonical']) ?: '—' ?></dd><dt>Robots</dt><dd><?= $res['noindex'] ? 'noindex' : 'index' ?></dd></dl></div>
  </section>
</div>
<section class="panel" aria-labelledby="scJsonH">
  <div class="panel-head"><h2 class="panel-title" id="scJsonH">JSON-LD</h2><button type="button" class="btn sm ghost" data-copy-json><i class="fa-solid fa-copy" aria-hidden="true"></i>Copy</button></div>
  <pre class="robots-preview" id="scJson" tabindex="0"><?= e((string) json_encode($res['graph'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) ?></pre>
</section>
<script>
document.querySelector('[data-copy-json]').addEventListener('click', function(){ navigator.clipboard.writeText(document.getElementById('scJson').textContent).then(function(){ RidhuA11y.announce('JSON-LD copied'); }); });
</script>
<?php endif; ?>
<?php require __DIR__ . '/includes/foot.php';
