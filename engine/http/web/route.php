<?php

namespace MUCRM\engine\http\web;

/**
 * Rota registrada em http\web\router; permite nomear e adicionar middlewares.
 */
final class route
{
    /** @param array<string, mixed> $route */
    public function __construct(private array &$route)
    {
    }

    /** Dá um nome à rota. */
    public function name(string $name): self
    {
        $this->route['name'] = $name;

        return $this;
    }

    /**
     * Adiciona um middleware à rota.
     *
     * @param class-string $middleware
     */
    public function middleware(string $middleware): self
    {
        $this->route['middleware'][] = $middleware;

        return $this;
    }
}
