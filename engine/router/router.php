<?php

namespace MUCRM\engine\router;

/**
 * API fluente de registro de rotas (usada pela facade uri).
 *
 *   uri::get('/', [home_handler::class, 'index'])->name('home');
 *
 *   uri::group(['prefix' => 'admin', 'middleware' => ['admin']], function () {
 *       uri::get('/dashboard', [dashboard_handler::class, 'index'])->name('admin.dashboard');
 *   });
 *
 * Os formatos de handler aceitos estão descritos em dispatch.
 */
class router extends dispatch
{
    protected $currentRoute;

    /**
     * Define um grupo de rotas que compartilham prefixo, middlewares e/ou isenção de CSRF.
     * Grupos podem ser aninhados: prefixos e middlewares se acumulam.
     *
     * @param array{prefix?: string, middleware?: string|list<string>, without_csrf?: bool} $attributes
     * @param \Closure $callback Registra as rotas do grupo.
     */
    public function group(array $attributes, \Closure $callback): void
    {
        // Guarda o estado atual para restaurá-lo ao sair do grupo (permite grupos aninhados)
        $previousGroup         = $this->group;
        $previousMiddleware    = $this->currentMiddleware;
        $previous_without_csrf = $this->without_csrf;

        // Acrescenta o prefixo do grupo ao prefixo atual
        if (isset($attributes['prefix'])) {
            $this->group = ($this->group ? trim($this->group, "/") : "") . "/" . trim($attributes['prefix'], "/");
        }

        // Acrescenta os middlewares do grupo aos já ativos
        if (isset($attributes['middleware'])) {
            $newMiddleware           = is_array($attributes['middleware']) ? $attributes['middleware'] : [$attributes['middleware']];
            $this->currentMiddleware = array_merge($this->currentMiddleware, $newMiddleware);
        }

        if (isset($attributes['without_csrf'])) {
            $this->without_csrf = (bool) $attributes['without_csrf'];
        }

        // Registra as rotas do grupo
        $callback($this);

        // Restaura o estado anterior ao grupo
        $this->group             = $previousGroup;
        $this->currentMiddleware = $previousMiddleware;
        $this->without_csrf      = $previous_without_csrf;
    }

    /**
     * Registra uma rota GET.
     *
     * @param string      $route   Caminho da URL; aceita parâmetros como '/perfil/{name:string}'.
     * @param mixed       $handler Handler da rota (ex.: [home_handler::class, 'index']).
     * @param string|null $name    Nome da rota (alternativa a ->name()).
     */
    public function get(string $route, $handler, ?string $name = null): router
    {
        $this->add_route("GET", $route, $handler, $name);

        return $this;
    }

    /**
     * Registra uma rota POST.
     *
     * @param string      $route   Caminho da URL (ex.: '/login').
     * @param mixed       $handler Handler da rota.
     * @param string|null $name    Nome da rota.
     */
    public function post(string $route, $handler, ?string $name = null): router
    {
        $this->add_route("POST", $route, $handler, $name);

        return $this;
    }

    /**
     * Registra uma rota DELETE (em formulários HTML, envie _method=DELETE via POST).
     *
     * @param string      $route   Caminho da URL.
     * @param mixed       $handler Handler da rota.
     * @param string|null $name    Nome da rota.
     */
    public function delete(string $route, $handler, ?string $name = null): router
    {
        $this->add_route("DELETE", $route, $handler, $name);

        return $this;
    }

    /**
     * Registra uma rota PUT (em formulários HTML, envie _method=PUT via POST).
     *
     * @param string      $route   Caminho da URL.
     * @param mixed       $handler Handler da rota.
     * @param string|null $name    Nome da rota.
     */
    public function put(string $route, $handler, ?string $name = null): router
    {
        $this->add_route("PUT", $route, $handler, $name);

        return $this;
    }

    /**
     * Registra uma rota PATCH (em formulários HTML, envie _method=PATCH via POST).
     *
     * @param string      $route   Caminho da URL.
     * @param mixed       $handler Handler da rota.
     * @param string|null $name    Nome da rota.
     */
    public function patch(string $route, $handler, ?string $name = null): router
    {
        $this->add_route("PATCH", $route, $handler, $name);

        return $this;
    }

    /**
     * Dá um nome à última rota registrada, para gerar URLs com route('nome').
     *
     * @param string $name Nome único da rota.
     */
    public function name(string $name): router
    {
        $this->last_route_name($name);

        return $this;
    }

    /**
     * Acrescenta middlewares à última rota registrada (além dos do grupo).
     *
     *   uri::get('/relatorios', [reports_handler::class, 'index'])->middleware('auth:user', 'can:reports.view');
     */
    public function middleware(string ...$middleware): router
    {
        if (isset($this->lastRoute)) {
            $method  = $this->lastRoute['method'];
            $pattern = $this->lastRoute['pattern'];
            $current = $this->routes[$method][$pattern]['middlewares'] ?? [];

            $this->routes[$method][$pattern]['middlewares'] = array_values(array_unique(array_merge($current, $middleware)));
        }

        return $this;
    }

    /**
     * Desativa a verificação de CSRF na última rota registrada (webhooks, integrações externas).
     */
    public function without_csrf(): router
    {
        if (isset($this->lastRoute)) {
            $method  = $this->lastRoute['method'];
            $pattern = $this->lastRoute['pattern'];

            $this->routes[$method][$pattern]['without_csrf'] = true;
        }

        return $this;
    }
}
