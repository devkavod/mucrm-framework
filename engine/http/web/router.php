<?php

namespace MUCRM\engine\http\web;

final class router
{
    /** @var array<int, array<string, mixed>> */
    private array $routes = [];

    /** @var array<int, class-string> */
    private array $globalMiddleware = [];

    /** @param callable|array{0: class-string|object, 1: string}|class-string $handler */
    public function get(string $uri, callable|array|string $handler): Route
    {
        return $this->add('GET', $uri, $handler);
    }

    /** @param callable|array{0: class-string|object, 1: string}|class-string $handler */
    public function post(string $uri, callable|array|string $handler): Route
    {
        return $this->add('POST', $uri, $handler);
    }

    /** @param callable|array{0: class-string|object, 1: string}|class-string $handler */
    public function put(string $uri, callable|array|string $handler): Route
    {
        return $this->add('PUT', $uri, $handler);
    }

    /** @param callable|array{0: class-string|object, 1: string}|class-string $handler */
    public function delete(string $uri, callable|array|string $handler): Route
    {
        return $this->add('DELETE', $uri, $handler);
    }

    /** @param class-string $middleware */
    public function middleware(string $middleware): self
    {
        $this->globalMiddleware[] = $middleware;

        return $this;
    }

    /** @return array<string, mixed>|null */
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

    /** @param callable|array{0: class-string|object, 1: string}|class-string $handler */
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
