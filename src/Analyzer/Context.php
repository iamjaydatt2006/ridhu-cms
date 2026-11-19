<?php

declare(strict_types=1);

namespace App\Analyzer;

/** What the checks know about the thing being analysed, beyond its HTML. */
final class Context
{
    public string $mode = 'url';         // url | draft | html | markdown
    public string $keyword = '';
    public string $pageType = 'page';    // article | archive | home | author | page
    public bool $isNews = false;
    public bool $own = false;            // a page of this site
    public string $slug = '';
    public ?int $articleId = null;
    public array $article = [];          // draft / stored article fields when known
    public ?string $robotsTxt = null;    // robots.txt text of the analysed host, when fetched
    public string $robotsPath = '/';
    public array $fetch = [];            // fetch result (status, chain, final, ms, truncated)
    public int $linkLimit = 150;
    public string $template = '';        // template file responsible for the page, when known
}
