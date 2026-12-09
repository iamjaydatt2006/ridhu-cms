<?php
// Self-contained 500 page — must not depend on bootstrap (it may run mid-failure).
// Opened directly via HTTP, it answers 404 so nobody can make the site serve a fake 500.
if (!defined('APP_ROOT')) {
    http_response_code(404);
    require __DIR__ . '/404.php';
    exit;
}
if (!headers_sent()) {
    http_response_code(500);
    header('Content-Type: text/html; charset=utf-8');
}
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Something Went Wrong</title>
<style>
  *,*::before,*::after{box-sizing:border-box}
  body{margin:0;padding:16px;font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;background:#fff;color:#111;display:flex;min-height:100vh;min-height:100dvh;align-items:center;justify-content:center;text-align:center}
  .box{width:100%;max-width:460px;padding:32px 20px;border-top:2px solid #111}
  .code{font-size:clamp(42px,10vw,56px);font-weight:700;line-height:1;letter-spacing:-.02em}
  h1{font-size:22px;margin:14px 0 8px}
  p{color:#5c5c5c;line-height:1.6;margin:0 0 22px}
  a{display:inline-flex;align-items:center;justify-content:center;min-height:44px;background:#111;color:#fff;text-decoration:none;padding:0 20px;font-weight:600}
  a:hover{background:#1a3e8c}
</style>
</head>
<body>
  <div class="box">
    <div class="code">500</div>
    <h1>Something Went Wrong</h1>
    <p>An unexpected technical error has occurred. Our team has been notified &mdash; please try again shortly.</p>
    <a href="/">Go to Homepage</a>
  </div>
</body>
</html>
