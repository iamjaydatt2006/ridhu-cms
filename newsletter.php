<?php

declare(strict_types=1);

/** Footer newsletter sign-up (POST only). Stores the address; nothing is sent from here. */
require __DIR__ . '/includes/bootstrap.php';

$back = static function (): never {
    $ref  = (string) ($_SERVER['HTTP_REFERER'] ?? '');
    $host = (string) parse_url(base_url(), PHP_URL_HOST);
    $to   = $ref !== '' && parse_url($ref, PHP_URL_HOST) === $host ? strtok($ref, '#') : base_url();
    redirect($to . '#newsletter');
};

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit;
}
csrf_check();
if (trim((string) ($_POST['website'] ?? '')) !== '') {          // honeypot: pretend success
    $_SESSION['_nl_flash'] = 'Thank you for subscribing.';
    $back();
}
if (time() - (int) ($_SESSION['_nl_last'] ?? 0) < 20) {
    $_SESSION['_nl_flash'] = 'Please wait a moment before trying again.';
    $back();
}
$email = strtolower(trim((string) ($_POST['email'] ?? '')));
if (mb_strlen($email) > 190 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $_SESSION['_nl_flash'] = 'Please enter a valid email address.';
    $back();
}
$_SESSION['_nl_last'] = time();
App\Database::execute(
    'INSERT INTO newsletter_subscribers (email, status, ip_hash, created_at) VALUES (:e, \'active\', :ip, NOW())
     ON DUPLICATE KEY UPDATE status = \'active\'',
    [':e' => $email, ':ip' => hash('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? '') . date('Y-m'))]
);
$_SESSION['_nl_flash'] = 'Thank you for subscribing.';
$back();
