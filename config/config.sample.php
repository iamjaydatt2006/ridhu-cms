<?php

declare(strict_types=1);

/**
 * Ridhu CMS — environment configuration (TEMPLATE).
 *
 * SETUP:
 *   1. Copy this file to "config.php" in the same folder (install.php writes it for you).
 *   2. Fill in your real database credentials and production base URL.
 *   3. Never commit the real config.php — it holds secrets.
 *
 * The website's own identity (name, logo, colours, contact details) is not configured here:
 * set it in Admin → Settings (defaults: config/brand.php).
 *
 * @return array<string,mixed>
 */
return [
    'db' => [
        'host'    => '127.0.0.1',
        'port'    => 3306,
        'name'    => 'ridhu',
        'user'    => 'root',
        'pass'    => '',
        'charset' => 'utf8mb4',
    ],

    'app' => [
        'name'     => '',            // optional; the website name comes from Admin → Settings
        // true ONLY on local/dev. MUST be false in production (hides error details).
        'debug'    => false,
        // Absolute site URL, no trailing slash. Leave '' to auto-detect from the request.
        'base_url' => 'https://example.com',
        'timezone' => 'UTC',
        'locale'   => 'en',
    ],

    // Outgoing email (replies to contact messages from Admin → Messages). Without 'host', PHP mail() is used, which
    // cannot confirm delivery. Hostinger: smtp.hostinger.com, port 465, encryption ssl, the mailbox address and password.
    'mail' => [
        'host'       => '',          // e.g. smtp.hostinger.com
        'port'       => 465,         // 465 = ssl, 587 = tls (STARTTLS)
        'encryption' => 'ssl',       // ssl | tls | none
        'username'   => '',          // the mailbox, e.g. desk@example.com
        'password'   => '',
        'from_email' => '',          // defaults to the username
        'from_name'  => '',          // defaults to the site name
    ],

    // Product name of the CMS in the admin, on the login page and in the installer (white-label).
    'cms' => [
        'name' => 'Ridhu CMS',
    ],
];
