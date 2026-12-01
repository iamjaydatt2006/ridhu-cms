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
        // Optional (defaults shown): 'connect_timeout' => 5, 'connect_attempts' => 3,
        // 'ping_after' => 3   // test a connection idle for more than this many seconds before using it (MySQL error 2006)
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

    // Optional (defaults shown): requests for software this site does not run (WordPress installers, phpMyAdmin, .env, dumps)
    // are answered with a short 404 before the site starts, counted in Admin → Error Pages → Security events, and an
    // address that sends 15 of them within 10 minutes is refused with HTTP 429 for 15 minutes (never permanent). Nobody is
    // blocked behind a proxy or CDN that is not listed in 'app' => ['trusted_proxies' => [...]].
    // 'security' => ['probes' => true, 'probe_block' => true, 'probe_threshold' => 15, 'probe_window' => 600,
    //                'probe_block_seconds' => 900, 'probe_block_max' => 3600],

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
