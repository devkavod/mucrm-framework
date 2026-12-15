<?php

namespace MUCRM\engine\eloquent;

use ArrayIterator;
use Countable;
use IteratorAggregate;
use MUCRM\engine\eloquent\relations\collection;
use MUCRM\engine\template\view;

/**
 * Paginated result, returned by paginate().
 *
 *   $news = news::query()->order_by('id', 'desc')->paginate(10);
 *
 *   foreach ($news as $item) { ... }
 *   echo $news->links();            // HTML for the page navigation
 *
 * The current page comes from ?page= when it is not passed in.
 */
class pagination implements IteratorAggregate, Countable
{
    public Collection $items;

    public int $total;

    public int $perPage;

    public int $currentPage;

    public int $lastPage;

    /**
     * @param mixed $items       Items on this page (collection or array).
     * @param int   $total       Total records across all pages.
     * @param int   $perPage     Items per page.
     * @param int   $currentPage Current page (starting at 1).
     */
    public function __construct(mixed $items, int $total, int $perPage, int $currentPage)
    {
        if ($items instanceof Collection) {
            $this->items = $items;
        } else {
            $this->items = new Collection($items);
        }

        $this->total       = $total;
        $this->perPage     = max(1, $perPage);
        $this->currentPage = max(1, $currentPage);
        $this->lastPage    = max(1, (int) ceil($total / $this->perPage));
    }

    /**
     * Lets you use the object directly in foreach.
     * Example: foreach ($amors as $amor)
     */
    public function getIterator(): ArrayIterator
    {
        return new ArrayIterator($this->items->getArrayCopy());
    }

    /**
     * Lets you use count($pagination).
     */
    public function count(): int
    {
        return count($this->items);
    }

    /**
     * Whether there are more pages.
     */
    public function has_more_pages(): bool
    {
        return $this->currentPage < $this->lastPage;
    }

    /**
     * Returns the pagination as an array.
     * @return array{current_page: int, data: array, has_more: bool, last_page: int, per_page: int, total: int}
     */
    public function to_array(): array
    {
        return [
            'data'         => $this->items,
            'total'        => $this->total,
            'current_page' => $this->currentPage,
            'last_page'    => $this->lastPage,
            'per_page'     => $this->perPage,
            'has_more'     => $this->currentPage < $this->lastPage,
        ];
    }

    /**
     * Returns the pagination as JSON.
     * @return string
     */
    public function to_json(): string
    {
        return json_encode($this->to_array());
    }

    /**
     * Returns the page numbers.
     * @return array<int|string>
     */
    public function get_page_numbers(): array
    {
        $pages    = [];
        $maxPages = 5;

        if ($this->lastPage <= $maxPages) {
            for ($i = 1; $i <= $this->lastPage; $i++) {
                $pages[] = $i;
            }
        } else {
            $startPage = max(1, $this->currentPage - 2);
            $endPage   = min($this->lastPage, $this->currentPage + 2);

            if ($startPage > 1) {
                $pages[] = 1;

                if ($startPage > 2) {
                    $pages[] = '...';
                }
            }

            for ($i = $startPage; $i <= $endPage; $i++) {
                $pages[] = $i;
            }

            if ($endPage < $this->lastPage) {
                if ($endPage < $this->lastPage - 1) {
                    $pages[] = '...';
                }
                $pages[] = $this->lastPage;
            }
        }

        return array_values(array_unique($pages, SORT_REGULAR));
    }

    /**
     * Returns the pagination links.
     *
     * No argument → {engine}/interval/views/pagination/default.mucrm.php
     * With a name → themes/{theme}/pagination/{name}.mucrm.php (or interval)
     */
    public function links(?string $view = null): string
    {
        if ($this->lastPage <= 1) {
            return '';
        }

        $data = [
            'paginator' => $this,
        ];

        if ($view === null || $view === '' || $view === 'pagination-default' || $view === 'default') {
            return view::render('pagination.default', $data);
        }

        $name = str_contains($view, '.') ? $view : "pagination.{$view}";

        return view::render($name, $data);
    }

    /**
     * Used by the view to build the URL with the current query parameters.
     * @param int $page
     * @return string
     */
    public function get_url(int $page): string
    {
        $baseUrl = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);

        $queryParams  = $_GET;
        $ignoreParams = ['url', '_method'];

        foreach ($ignoreParams as $param) {
            unset($queryParams[$param]);
        }

        // Set the new page
        $queryParams['page'] = $page;

        // Build the URL with the parameters
        $queryStr = http_build_query($queryParams);

        // Escape special characters in the URL
        $finalUrl = "{$baseUrl}?{$queryStr}";

        return htmlspecialchars($finalUrl, ENT_QUOTES, 'UTF-8');
    }

}
