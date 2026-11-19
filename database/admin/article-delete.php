<?php

declare(strict_types=1);

/**
 * One story from the All News list: mode=trash moves it to the Trash (App\Workflow, restorable),
 * mode=delete removes a story that is already in the Trash for good.
 */
require __DIR__ . '/includes/guard.php';

use App\Articles;
use App\Auth;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    redirect(base_url('admin/articles.php'));
}
csrf_check();

$back = (string) ($_POST['back'] ?? 'articles.php');
if (!preg_match('#^articles\.php(\?[^\s<>"]*)?$#', $back)) {
    $back = 'articles.php';
}
$id   = (int) ($_POST['id'] ?? 0);
$mode = ($_POST['mode'] ?? 'trash') === 'delete' ? 'delete' : 'trash';
$art  = $id > 0 ? Articles::adminFind($id) : null;
$own  = $art !== null && (int) $art['author_id'] === (int) Auth::id();
if ($art === null) {
    $_SESSION['_admin_flash_err'] = 'Article not found.';
} elseif (Auth::isContributor() && !$own) {
    // A reporter may only change their OWN articles (matches the edit-page guard).
    http_response_code(403);
    exit('You can only delete your own articles.');
} elseif ($mode === 'trash') {
    try {
        App\Workflow::apply($id, 'trash');
        $_SESSION['_admin_flash'] = '“' . $art['title'] . '” moved to the Trash. Restore it from the Trash tab.';
    } catch (RuntimeException $e) {
        $_SESSION['_admin_flash_err'] = $e->getMessage();
    }
} elseif ($art['status'] !== 'trash') {
    $_SESSION['_admin_flash_err'] = 'Only stories in the Trash can be deleted permanently.';
} elseif (!$own && !Auth::can('publish')) {
    $_SESSION['_admin_flash_err'] = 'You may not delete this story.';
} else {
    App\Database::execute('DELETE FROM article_tag WHERE article_id = :id', [':id' => $id]);
    Articles::delete($id);
    App\SeoLog::add('info', 'article', 'Story #' . $id . ' (“' . $art['title'] . '”) deleted permanently', ['by' => Auth::id()]);
    $_SESSION['_admin_flash'] = 'Article deleted permanently.';
}
redirect(base_url('admin/' . $back));
