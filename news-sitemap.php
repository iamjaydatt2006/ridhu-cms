<?php

declare(strict_types=1);

/**
 * Google News sitemap (/news-sitemap.xml): stories published in the last 48 hours (max 1,000), in the
 * site language. Submit it once in Google Search Console. See App\Sitemap::news().
 */
require __DIR__ . '/includes/bootstrap.php';

header('Content-Type: application/xml; charset=utf-8');
header('X-Robots-Tag: noindex');
echo App\Cache::remember('sitemap_news', 120, static fn (): string => App\Sitemap::renderNews());
