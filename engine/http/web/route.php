<?php

namespace MUCRM\engine\http\web;

/**
 * Route registered on http\web\router; lets you name it and add middleware.
 */
final class route
{
    /** @param array<string, mixed> $route */
    public function __construct(private array &$route)
    {
    }

    /** Names the route. */
    public function name(string $name): self
    {
        $this->route['name'] = $name;

        return $this;
    }

    /**
     * Adds a middleware to the route.
     *
     * @param class-string $middleware
     */
    public function middleware(string $middleware): self
    {
        $this->route['middleware'][] = $middleware;

        return $this;
    }
}
