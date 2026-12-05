<?php

namespace MUCRM\engine\http\web;

use MUCRM\engine\template\view;

/**
 * Executa a rota de http\web\router que corresponde à requisição: middlewares,
 * verificação de CSRF (POST, PUT, PATCH e DELETE) e handler.
 *
 * Faz parte da pilha HTTP mínima de http\web (router, request, response e dispatcher).
 * O roteamento da aplicação usa MUCRM\engine\router (facade uri); request e response
 * desta pilha são usados pelo helper module() ao chamar handlers de módulos.
 */
final class dispatcher
{
    /**
     * @param router   $router   Rotas registradas.
     * @param request  $request  Requisição atual.
     * @param response $response Resposta a enviar.
     */
    public function __construct(
        private readonly router $router,
        private readonly request $request,
        private readonly response $response,
    ) {
    }

    /**
     * Responde 404 quando nenhuma rota corresponde e 419 quando o token CSRF é inválido.
     * Um handler que devolve string tem o retorno enviado como HTML.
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
            $this->response->status(419)->html(view('errors/419', [
                'message' => 'Token CSRF inválido ou expirado.',
            ]));
        }

        $result = $this->invoke($match['handler'], $match['params']);

        if (is_string($result)) {
            $this->response->html($result);
        }
    }

    /**
     * Chama o handler com request, response e os parâmetros da rota.
     *
     * @param callable|array|string $handler Closure, [classe, método] ou classe invocável.
     * @param array<string, mixed>  $params  Parâmetros da rota.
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
