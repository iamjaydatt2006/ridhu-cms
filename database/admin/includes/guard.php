<?php

declare(strict_types=1);

/**
 * Admin guard — every admin page (except login/logout) requires this first.
 * Boots the app and enforces an authenticated session with one of the
 * allowed roles: admin, editor, reporter or author.
 */
require dirname(__DIR__, 2) . '/includes/bootstrap.php';
header('X-Robots-Tag: noindex, nofollow');   // private: never indexed, even if linked

App\Auth::requireRole('admin', 'editor', 'reporter', 'author');
require __DIR__ . '/bulk.php';   // bulk selection helpers for admin lists
