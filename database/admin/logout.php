<?php

declare(strict_types=1);

require dirname(__DIR__) . '/includes/bootstrap.php';

// Logout must be a CSRF-protected POST so a third-party page can't force-logout the admin.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_check();
    App\Auth::logout();
}
redirect(base_url('admin/login.php'));
