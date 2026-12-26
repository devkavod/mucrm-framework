<?php

namespace MUCRM\engine\http\web;

use MUCRM\engine\template\view;

/**
 * Runs the http\web\router route that matches the request: middleware,
 * CSRF check (POST, PUT, PATCH, and DELETE), and the handler.
 *
 * Part of the small http\web group of classes (router, request, response, and dispatcher).
 * Application routing uses MUCRM\engine\router (the uri facade); request and response
 * from this group are what the module() helper uses when calling module handlers.
 */
final class dispatcher
{
    /**
     * @param router   $router   Registered routes.
     * @param request  $request  Current request.
     * @param response $response Response to send.
     */
    public function __construct(
        private readonly router $router,
        private readonly request $request,
        private readonly response $response,
    ) {
    }

    /**
     * Answers 404 when no route matches and 419 when the CSRF token is invalid.
     * A handler that returns a string has that return sent as HTML.
     */
    public function dispatch(): void
    {
        $match = $this->router->match($this->request->method(), $this->request->path());

        if ($match === null) {
            $this->not_found();

            return;
        }

        foreach ($match['middleware'] as $middlewareClass) {
            $middleware = new $middlewareClass();

            if (!method_exists($middleware, 'handle')) {
                continue;
            }

            $middleware->handle($this->request, $this->response);
        }

        if (in_array($this->request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)
            && !$this->request->validate_csrf()) {
            $this->response->status(419)->html(view::render_error(419));
        }

        $result = $this->invoke($match['handler'], $match['params']);

        if (is_string($result)) {
            $this->response->html($result);
        }
    }

    /**
     * Calls the handler with request, response, and the route parameters.
     *
     * @param callable|array|string $handler Closure, [class, method], or an invokable class.
     * @param array<string, mixed>  $params  Route parameters.
     */
    private function invoke(callable|array|string $handler, array $params): mixed
    {
        if (is_callable($handler)) {
            return $handler($this->request, $this->response, ...array_values($params));
        }

        if (is_string($handler)) {
            if (!class_exists($handler)) {
                throw new \RuntimeException("Handler inválido: {$handler}");
            }

            $handler = [new $handler(), '__invoke'];
        }

        [$class, $method] = $handler;
        $instance         = is_object($class) ? $class : new $class();

        return $instance->{$method}($this->request, $this->response, ...array_values($params));
    }

    private function not_found(): void
    {
        $file = base_path('app/shared/views/errors/404.php');

        if (is_file($file)) {
            $this->response->status(404)->html(view::render($file, [
                'message' => 'Página não encontrada.',
            ]));

            return;
        }

        $this->response->status(404)->html('<h1>404</h1>');
    }
}
