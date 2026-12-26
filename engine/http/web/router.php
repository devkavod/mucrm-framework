<?php

namespace MUCRM\engine\http\web;

/**
 * Small router: GET, POST, PUT, and DELETE routes with {name} parameters and middleware.
 *
 * Part of the small http\web group of classes (router, request, response, and dispatcher).
 * Application routing uses MUCRM\engine\router (the uri facade); request and response
 * from this group are what the module() helper uses when calling module handlers.
 */
final class router
{
    /** @var array<int, array<string, mixed>> */
    private array $routes = [];

    /** @var array<int, class-string> */
    private array $globalMiddleware = [];

    /**
     * Registers a GET route.
     *
     * @param string                                                         $uri     Path; accepts {name} parameters.
     * @param callable|array{0: class-string|object, 1: string}|class-string $handler Route handler.
     */
    public function get(string $uri, callable|array|string $handler): Route
    {
        return $this->add('GET', $uri, $handler);
    }

    /**
     * Registers a POST route.
     *
     * @param string                                                         $uri     Path; accepts {name} parameters.
     * @param callable|array{0: class-string|object, 1: string}|class-string $handler Route handler.
     */
    public function post(string $uri, callable|array|string $handler): Route
    {
        return $this->add('POST', $uri, $handler);
    }

    /**
     * Registers a PUT route.
     *
     * @param string                                                         $uri     Path; accepts {name} parameters.
     * @param callable|array{0: class-string|object, 1: string}|class-string $handler Route handler.
     */
    public function put(string $uri, callable|array|string $handler): Route
    {
        return $this->add('PUT', $uri, $handler);
    }

    /**
     * Registers a DELETE route.
     *
     * @param string                                                         $uri     Path; accepts {name} parameters.
     * @param callable|array{0: class-string|object, 1: string}|class-string $handler Route handler.
     */
    public function delete(string $uri, callable|array|string $handler): Route
    {
        return $this->add('DELETE', $uri, $handler);
    }

    /**
     * Adds a middleware applied to every route.
     *
     * @param class-string $middleware
     */
    public function middleware(string $middleware): self
    {
        $this->globalMiddleware[] = $middleware;

        return $this;
    }

    /**
     * First route that matches the method and the path.
     *
     * @return array{handler: mixed, middleware: list<class-string>, params: array<string, string|null>, name: string|null}|null
     */
    public function match(string $method, string $path): ?array
    {
        $path = '/' . trim($path, '/');

        foreach ($this->routes as $route) {
            if ($route['method'] !== $method) {
                continue;
            }

            $pattern = '#^' . preg_replace('#\{([a-zA-Z_][a-zA-Z0-9_]*)\}#', '([^/]+)', $route['uri']) . '$#';

            if (!preg_match($pattern, $path, $matches)) {
                continue;
            }

            array_shift($matches);
            preg_match_all('#\{([a-zA-Z_][a-zA-Z0-9_]*)\}#', $route['uri'], $names);
            $params = [];

            foreach ($names[1] ?? [] as $index => $name) {
                $params[$name] = $matches[$index] ?? null;
            }

            return [
                'handler'    => $route['handler'],
                'middleware' => array_merge($this->globalMiddleware, $route['middleware']),
                'params'     => $params,
                'name'       => $route['name'] ?? null,
            ];
        }

        return null;
    }

    /**
     * @param string                                                         $method  HTTP method.
     * @param string                                                         $uri     Path.
     * @param callable|array{0: class-string|object, 1: string}|class-string $handler Route handler.
     */
    private function add(string $method, string $uri, callable|array|string $handler): Route
    {
        $uri = '/' . trim($uri, '/');

        $route = [
            'method'     => $method,
            'uri'        => $uri === '/' ? '/' : $uri,
            'handler'    => $handler,
            'middleware' => [],
            'name'       => null,
        ];

        $this->routes[] = &$route;

        return new Route($route);
    }
}
