<?php

declare(strict_types=1);

namespace App;

/**
 * The pagination of every list: the page numbers, the offset and the shown range, computed in one place.
 *
 * Public listings (/article/, categories, tags, authors, search, live blogs, web stories, the directories) use
 * request(): it reads "?page=" and answers the request itself when the address is not a page of this list:
 *  - "?page=1" answers 301 to the clean address (page 1 has one address);
 *  - a page that is not a positive whole number, or one past the last page, answers a real 404 (never a soft 404, never
 *    a redirect to page 1 and never a copy of another page under a second address);
 *  - the script file itself (/article-archive.php…) answers 301 to the list's address.
 * The admin lists use window() through paginate() (they keep a page past the end on the last page instead).
 *
 * Lists are ordered by their query with a unique last sort key (the row id), so OFFSET pages never repeat or skip a row
 * for an unchanged list. The page links are plain HTML anchors (pager()), so every page works without JavaScript and can
 * be crawled.
 */
final class Pagination
{
    /** @param \Closure(int):string $url */
    private function __construct(
        public readonly int $page,
        public readonly int $pages,
        public readonly int $perPage,
        public readonly int $total,
        public readonly int $offset,
        private readonly \Closure $url,
    ) {
    }

    /**
     * Page numbers for $total rows shown $perPage at a time, with $page brought inside 1..pages.
     * @return array{page:int,pages:int,per_page:int,offset:int,total:int,from:int,to:int}
     */
    public static function window(int $total, int $perPage, int $page): array
    {
        $total = max(0, $total);
        $perPage = max(1, $perPage);
        $pages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($page, $pages));
        $offset = ($page - 1) * $perPage;
        return ['page' => $page, 'pages' => $pages, 'per_page' => $perPage, 'offset' => $offset, 'total' => $total,
            'from' => $total > 0 ? $offset + 1 : 0, 'to' => min($total, $offset + $perPage)];
    }

    /**
     * The page of a public list asked for in "?page=", or the request is answered here (301 or 404, see above).
     * @param callable(int):string $url address of a page (page 1 = the clean address), keeping the list's filters
     */
    public static function request(int $total, int $perPage, callable $url): self
    {
        $url = \Closure::fromCallable($url);
        $w = self::window($total, $perPage, 1);
        $raw = $_GET['page'] ?? null;
        if (preg_match('#/[a-z]+-archive\.php$#', (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH))) {
            header('Location: ' . $url(is_string($raw) && ctype_digit($raw) && (int) $raw >= 1 && (int) $raw <= $w['pages'] ? (int) $raw : 1), true, 301);
            exit;
        }
        if ($raw !== null) {
            if (!is_string($raw) || !preg_match('/^[1-9]\d{0,5}$/', $raw) || (int) $raw > $w['pages']) {
                http_response_code(404);
                require APP_ROOT . '/404.php';
                exit;
            }
            if ($raw === '1') {
                header('Location: ' . $url(1), true, 301);
                exit;
            }
            $w = self::window($total, $perPage, (int) $raw);
        }
        return new self($w['page'], $w['pages'], $w['per_page'], $w['total'], $w['offset'], $url);
    }

    /** Number of the first row shown (1-based), 0 when the list is empty. */
    public function from(): int
    {
        return $this->total > 0 ? $this->offset + 1 : 0;
    }

    /** Number of the last row shown. */
    public function to(): int
    {
        return min($this->total, $this->offset + $this->perPage);
    }

    public function url(int $page): string
    {
        return ($this->url)($page);
    }

    /**
     * The one pagination block of public lists: "Showing 13–24 of 678 articles · page 2 of 57" and the numbered page links.
     * '' for an empty list; only the summary when everything fits on one page.
     */
    public function nav(string $noun = 'stories', string $label = 'Pagination'): string
    {
        if ($this->total === 0) {
            return '';
        }
        return '<div class="pg-block">' . \pager_summary(['total' => $this->total, 'from' => $this->from(), 'to' => $this->to(), 'pages' => $this->pages, 'page' => $this->page], $noun)
            . \pager($this->page, $this->pages, $this->url, $label) . '</div>';
    }
}
