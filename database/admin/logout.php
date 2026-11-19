<?php

declare(strict_types=1);

require dirname(__DIR__) . '/includes/bootstrap.php';

// Logout must be a CSRF-protected POST so a third-party page can't force-logout the admin.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!App\Auth::check()) {
        redirect(base_url('admin/login.php'));               // the session already ended: nothing to sign out of
    }
    csrf_check();
    App\Auth::logout();
    redirect(base_url('admin/login.php?signed_out=1'));   // the sign-in page confirms it
}
redirect(base_url('admin/login.php'));
