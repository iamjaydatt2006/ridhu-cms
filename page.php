<?php

declare(strict_types=1);

/**
 * A content page made in Admin → Pages: /page/{slug}. (The built-in pages have their own files: /about-us.php …)
 *
 * Readers see published pages whose publication time has come. Editors who may manage pages also see drafts and
 * scheduled pages with ?preview=1 (not indexed), and the unsaved version from the editor with ?preview={token}.
 * A deleted page answers 410 Gone; an old address of a renamed page redirects (404.php → App\Redirects).
 */
require __DIR__ . '/includes/bootstrap.php';

use App\Auth;
use App\Pages;

$slug = (string) ($_GET['slug'] ?? '');
$page = null;
$preview = false;
$mayPreview = isset($_GET['preview']) && Auth::check() && Auth::can('pages');
if ($mayPreview && preg_match('/^[a-f0-9]{24}$/', (string) $_GET['preview'])) {
    $page = $_SESSION['_page_preview'][(string) $_GET['preview']] ?? null;   // the editor's unsaved version
    $preview = $page !== null;
}
if ($page === null && preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,159}$/', $slug)) {
    $row = Pages::bySlug($slug);
    if ($row !== null && (int) $row['is_system'] === 1) {
        redirect(Pages::url($row), 301);                                      // the built-in pages live at their own address
    }
    if ($row !== null && (Pages::isPublic($row) || $mayPreview)) {
        $page = $row;
        $preview = !Pages::isPublic($row);
    }
}
if ($page === null) {
    http_response_code(App\Gone::has('/page/' . $slug) ? 410 : 404);
    require __DIR__ . '/404.php';
    exit;
}
if ($preview) {
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: private, no-store');
}

$meta = App\Seo::forPage($page, $preview);
require __DIR__ . '/includes/partials/header.php';
$state = Pages::state($page);
$img = trim((string) ($page['featured_image'] ?? ''));
$imgDim = '';
if (str_starts_with($img, '/assets/uploads/') && !str_contains($img, '..') && is_file(APP_ROOT . $img) && ($d = @getimagesize(APP_ROOT . $img))) {
    $imgDim = ' width="' . (int) $d[0] . '" height="' . (int) $d[1] . '"';   // its box is reserved before it loads
}
?>
<div class="page-body">
  <?php if ($preview): ?><p class="page-preview-note" role="status"><?= $state === 'scheduled' ? 'Scheduled for ' . e(fmt_date((string) $page['published_at'], 'j M Y, g:i A')) : ($state === 'draft' ? 'Draft' : 'Preview') ?> · only editors see this preview.</p><?php endif; ?>
  <?= breadcrumb_html($meta['breadcrumbs']) ?>
  <h1 class="page-h1"><?= e((string) $page['title']) ?></h1>
  <?php if ($img !== ''): ?><figure class="page-figure"><img src="<?= e($img) ?>" alt="<?= e(trim((string) ($page['image_alt'] ?? '')) ?: (string) $page['title']) ?>"<?= $imgDim ?><?= str_starts_with($img, '/assets/uploads/') ? img_srcset($img, '(max-width: 760px) 100vw, 720px') : '' ?> fetchpriority="high" decoding="async"></figure><?php endif; ?>
  <?= page_body((string) ($page['body'] ?? ''), (string) $page['title']) ?>
</div>
<?php require __DIR__ . '/includes/partials/footer.php';
