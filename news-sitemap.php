<?php

declare(strict_types=1);

/** /news-sitemap.xml (Google News). Served by the shared sitemap endpoint; see App\Sitemap. */
$_GET['file'] = 'news-sitemap.xml';
require __DIR__ . '/sitemap.php';
