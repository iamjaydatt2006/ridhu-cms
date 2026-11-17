<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';

use App\Articles;
use App\Auth;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    redirect(base_url('admin/articles.php'));
}
csrf_check();

$id  = (int) ($_POST['id'] ?? 0);
$art = $id > 0 ? Articles::adminFind($id) : null;
if ($art === null) {
    $_SESSION['_admin_flash'] = 'Article not found.';
} elseif (Auth::isContributor() && (int) $art['author_id'] !== (int) Auth::id()) {
    // A reporter may only delete their OWN articles (matches the edit-page guard).
    http_response_code(403);
    exit('You can only delete your own articles.');
} else {
    Articles::delete($id);
    $_SESSION['_admin_flash'] = 'Article deleted.';
}
redirect(base_url('admin/articles.php'));
