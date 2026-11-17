<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Comments;

Auth::requirePermission('comments');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $id     = (int) ($_POST['id'] ?? 0);
    $action = (string) ($_POST['action'] ?? '');
    $msg    = '';
    if ($id > 0) {
        if ($action === 'delete') {
            Comments::delete($id);
            $msg = 'Comment deleted.';
        } elseif (in_array($action, ['approved', 'pending', 'spam', 'trash'], true)) {
            Comments::setStatus($id, $action);
            $msg = 'Comment marked ' . $action . '.';
        }
    }
    $_SESSION['_admin_flash'] = $msg;
    $ret = (string) ($_POST['return_status'] ?? '');
    redirect(base_url('admin/comments.php' . ($ret !== '' ? '?status=' . urlencode($ret) : '')));
}

$status = in_array($_GET['status'] ?? '', ['pending', 'approved', 'spam', 'trash'], true) ? (string) $_GET['status'] : '';
$rows   = Comments::adminList($status);
$counts = [
    ''         => Comments::countByStatus(''),
    'pending'  => Comments::countByStatus('pending'),
    'approved' => Comments::countByStatus('approved'),
    'spam'     => Comments::countByStatus('spam'),
    'trash'    => Comments::countByStatus('trash'),
];
$flash = $_SESSION['_admin_flash'] ?? null;
unset($_SESSION['_admin_flash']);

$pill = static fn (string $s): string => match ($s) {
    'approved' => '<span class="pill p-pub">Approved</span>',
    'pending'  => '<span class="pill p-pend">Pending</span>',
    'spam'     => '<span class="pill p-draft">Spam</span>',
    default    => '<span class="pill">' . e(ucfirst($s)) . '</span>',
};

$adminTitle  = 'Comments';
$adminActive = 'comments';
require __DIR__ . '/includes/head.php';
?>
<div class="page-head">
  <div><h1>Comments</h1><p><?= $counts[''] ?> total &middot; <?= $counts['pending'] ?> pending review</p></div>
</div>

<?php if ($flash !== null && $flash !== ''): ?>
<div class="alert alert-success"><?= e((string) $flash) ?></div>
<?php endif; ?>

<div class="panel">
  <div class="panel-head" style="gap:8px;flex-wrap:wrap">
    <?php foreach (['' => 'All', 'pending' => 'Pending', 'approved' => 'Approved', 'spam' => 'Spam', 'trash' => 'Trash'] as $k => $lbl): ?>
    <a href="comments.php?status=<?= $k ?>" class="btn sm<?= $status === $k ? '' : ' ghost' ?>"><?= $lbl ?> (<?= $counts[$k] ?>)</a>
    <?php endforeach; ?>
  </div>
  <div class="panel-body tbl-wrap">
    <table>
      <thead><tr><th scope="col">Comment</th><th scope="col">On Article</th><th scope="col">Status</th><th scope="col">Date</th><th scope="col">Action</th></tr></thead>
      <tbody>
      <?php if ($rows === []): ?>
        <tr><td colspan="5" style="text-align:center;padding:32px;color:var(--muted)">No comments here.</td></tr>
      <?php else: foreach ($rows as $c): ?>
        <tr>
          <td><div style="font-weight:600"><?= e($c['guest_name'] ?: 'Guest') ?></div><div style="font-size:var(--fs-sm);color:var(--muted);max-width:360px"><?= e(mb_strimwidth((string) $c['body'], 0, 170, '…')) ?></div></td>
          <td><a href="<?= e(article_url($c['article_slug'])) ?>" target="_blank" rel="noopener" style="color:inherit;font-size:var(--fs-sm)"><?= e(mb_strimwidth((string) $c['article_title'], 0, 42, '…')) ?></a></td>
          <td><?= $pill($c['status']) ?></td>
          <td><?= e(fmt_date($c['created_at'], 'M j, Y')) ?></td>
          <td><div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
            <?php
            $btn = static function (string $action, string $label, string $colour, string $title) use ($c, $status): void {
                $ic = ['approved' => 'fa-check', 'pending' => 'fa-clock', 'spam' => 'fa-ban', 'trash' => 'fa-trash-can'][$action] ?? 'fa-circle';
                if ($c['status'] === $action) { return; }
                echo '<form method="post" style="display:inline">' . csrf_field()
                   . '<input type="hidden" name="id" value="' . (int) $c['id'] . '">'
                   . '<input type="hidden" name="action" value="' . $action . '">'
                   . '<input type="hidden" name="return_status" value="' . e($status) . '">'
                   . '<button type="submit" title="' . e($title) . '" class="btn sm ghost" style="color:' . $colour . '"><i class="fa-solid ' . $ic . '" aria-hidden="true"></i>' . e($label) . '</button></form>';
            };
            $btn('approved', 'Approve', 'var(--success)', 'Approve');
            $btn('spam', 'Spam', 'var(--soft)', 'Mark as spam');
            ?>
            <form method="post" style="display:inline" onsubmit="return confirm('Delete this comment permanently?');">
              <?= csrf_field() ?>
              <input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
              <input type="hidden" name="action" value="delete">
              <input type="hidden" name="return_status" value="<?= e($status) ?>">
              <button type="submit" title="Delete" class="btn sm danger"><i class="fa-solid fa-trash" aria-hidden="true"></i>Delete</button>
            </form>
          </div></td>
        </tr>
      <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
</div>
<?php require __DIR__ . '/includes/foot.php';
