<?php

namespace MUCRM\engine\http\web;

/**
 * Router simples: rotas GET, POST, PUT e DELETE com parâmetros {nome} e middlewares.
 *
 * Faz parte da pilha HTTP mínima de http\web (router, request, response e dispatcher).
 * O roteamento da aplicação usa MUCRM\engine\router (facade uri); request e response
 * desta pilha são usados pelo helper module() ao chamar handlers de módulos.
 */
final class router
{
    /** @var array<int, array<string, mixed>> */
    private array $routes = [];

    /** @var array<int, class-string> */
    private array $globalMiddleware = [];

    /**
     * Registra uma rota GET.
     *
     * @param string                                                         $uri     Caminho; aceita parâmetros {nome}.
     * @param callable|array{0: class-string|object, 1: string}|class-string $handler Handler da rota.
     */
    public function get(string $uri, callable|array|string $handler): Route
    {
        return $this->add('GET', $uri, $handler);
    }

    /**
     * Registra uma rota POST.
     *
     * @param string                                                         $uri     Caminho; aceita parâmetros {nome}.
     * @param callable|array{0: class-string|object, 1: string}|class-string $handler Handler da rota.
     */
    public function post(string $uri, callable|array|string $handler): Route
    {
        return $this->add('POST', $uri, $handler);
    }

    /**
     * Registra uma rota PUT.
     *
     * @param string                                                         $uri     Caminho; aceita parâmetros {nome}.
     * @param callable|array{0: class-string|object, 1: string}|class-string $handler Handler da rota.
     */
    public function put(string $uri, callable|array|string $handler): Route
    {
        return $this->add('PUT', $uri, $handler);
    }

    /**
     * Registra uma rota DELETE.
     *
     * @param string                                                         $uri     Caminho; aceita parâmetros {nome}.
     * @param callable|array{0: class-string|object, 1: string}|class-string $handler Handler da rota.
     */
    public function delete(string $uri, callable|array|string $handler): Route
    {
        return $this->add('DELETE', $uri, $handler);
    }

    /**
     * Adiciona um middleware aplicado a todas as rotas.
     *
     * @param class-string $middleware
     */
    public function middleware(string $middleware): self
    {
        $this->globalMiddleware[] = $middleware;

        return $this;
    }

    /**
     * Primeira rota que corresponde ao método e ao caminho.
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
     * @param string                                                         $method  Método HTTP.
     * @param string                                                         $uri     Caminho.
     * @param callable|array{0: class-string|object, 1: string}|class-string $handler Handler da rota.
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
