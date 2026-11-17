<?php

declare(strict_types=1);

/**
 * Blue Tick News — environment configuration (TEMPLATE).
 *
 * SETUP:
 *   1. Copy this file to "config.php" in the same folder.
 *   2. Fill in your real database credentials and production base URL.
 *   3. Never commit the real config.php — it holds secrets.
 *
 * @return array<string,mixed>
 */
return [
    'db' => [
        'host'    => '127.0.0.1',
        'port'    => 3306,
        'name'    => 'blueticknews',
        'user'    => 'root',
        'pass'    => '',
        'charset' => 'utf8mb4',
    ],

    'app' => [
        'name'     => 'Blue Tick News',
        // true ONLY on local/dev. MUST be false in production (hides error details).
        'debug'    => false,
        // Absolute site URL, no trailing slash. Leave '' to auto-detect from the request.
        'base_url' => 'https://blueticknews.com',
        'timezone' => 'Asia/Kolkata',
        'locale'   => 'en_IN',
    ],
];
