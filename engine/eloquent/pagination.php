<?php

namespace MUCRM\engine\eloquent;

use ArrayIterator;
use Countable;
use IteratorAggregate;
use MUCRM\engine\eloquent\relations\collection;
use MUCRM\engine\template\view;

/**
 * Resultado paginado, devolvido por paginate().
 *
 *   $news = news::query()->order_by('id', 'desc')->paginate(10);
 *
 *   foreach ($news as $item) { ... }
 *   echo $news->links();            // HTML da navegação entre páginas
 *
 * A página atual vem de ?page= quando não é informada.
 */
class pagination implements IteratorAggregate, Countable
{
    public Collection $items;

    public int $total;

    public int $perPage;

    public int $currentPage;

    public int $lastPage;

    /**
     * @param mixed $items       Itens da página (collection ou array).
     * @param int   $total       Total de registros em todas as páginas.
     * @param int   $perPage     Itens por página.
     * @param int   $currentPage Página atual (a partir de 1).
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
     * Permite usar o objeto direto no foreach.
     * Ex: foreach ($amors as $amor)
     */
    public function getIterator(): ArrayIterator
    {
        return new ArrayIterator($this->items->getArrayCopy());
    }

    /**
     * Permite usar o count($pagination)
     */
    public function count(): int
    {
        return count($this->items);
    }

    /**
     * Retorna se tem mais páginas.
     */
    public function has_more_pages(): bool
    {
        return $this->currentPage < $this->lastPage;
    }

    /**
     * Retorna a paginação como array.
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
     * Retorna a paginação como JSON.
     * @return string
     */
    public function to_json(): string
    {
        return json_encode($this->to_array());
    }

    /**
     * Retorna os números das páginas.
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
     * Retorna os links de paginação.
     *
     * Sem argumento → {engine}/interval/views/pagination/default.mucrm.php
     * Com nome → themes/{tema}/pagination/{nome}.mucrm.php (ou interval)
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
     * Método interno usado pela view para construir a URL correta com os parâmetros
     * @param int $page
     * @return string
     */
    public function get_url(int $page): string
    {
        $baseUrl = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);

        $queryParams  = $_GET;
        $ignoreParams = ['route', 'url', '_method'];

        foreach ($ignoreParams as $param) {
            unset($queryParams[$param]);
        }

        // Adiciona a nova página
        $queryParams['page'] = $page;

        // Monta a URL com os parâmetros
        $queryStr = http_build_query($queryParams);

        // Remove possíveis caracteres especiais na URL
        $finalUrl = "{$baseUrl}?{$queryStr}";

        return htmlspecialchars($finalUrl, ENT_QUOTES, 'UTF-8');
    }

}
