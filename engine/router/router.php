<?php

namespace MUCRM\engine\router;

/**
 * Class router
 *
 * Interface fluida para definição de rotas no framework MUCRM.
 * Estende as funcionalidades de despacho para fornecer métodos simplificados de registro.
 *
 * @package App\mucrm\engine\router
 */
class router extends dispatch
{
    protected $currentRoute;

    /**
     * Define um grupo de rotas com prefixo e/ou middleware.
     * * @param array $attributes ['prefix' => 'admin', 'middleware' => 'auth']
     * @param \Closure $callback
     */
    public function group(array $attributes, \Closure $callback): void
    {
        // Salva o que estava antes para restaurar depois (permite grupos dentro de grupos!)
        $previousGroup         = $this->group;
        $previousMiddleware    = $this->currentMiddleware;
        $previous_without_csrf = $this->without_csrf;

        // Aplica o novo prefixo
        if (isset($attributes['prefix'])) {
            $this->group = ($this->group ? trim($this->group, "/") : "") . "/" . trim($attributes['prefix'], "/");
        }

        // Aplica os novos middlewares (mescla com os que já existiam)
        if (isset($attributes['middleware'])) {
            $newMiddleware           = is_array($attributes['middleware']) ? $attributes['middleware'] : [$attributes['middleware']];
            $this->currentMiddleware = array_merge($this->currentMiddleware, $newMiddleware);
        }

        if (isset($attributes['without_csrf'])) {
            $this->without_csrf = (bool) $attributes['without_csrf']; // <--- Aplica flag no grupo
        }

        // Executa as rotas dentro do grupo
        $callback($this);

        // RESTAURA o estado anterior (Saiu do grupo, limpa tudo)
        $this->group             = $previousGroup;
        $this->currentMiddleware = $previousMiddleware;
        $this->without_csrf      = $previous_without_csrf;
    }

    /**
     * Registra uma rota utilizando o método HTTP GET.
     *
     * @param string $route O caminho da URL (ex: '/contato').
     * @param mixed $handler O controlador e método (ex: 'UserController:index').
     * @param string|null $name Nome opcional para identificação da rota.
     *
     * @return self
     */
    public function get(string $route, $handler, ?string $name = null): router
    {
        $this->add_route("GET", $route, $handler, $name);

        return $this;
    }

    /**
     * Registra uma rota utilizando o método HTTP POST.
     *
     * @param string $route O caminho da URL (ex: '/login').
     * @param mixed $handler O controlador e método.
     * @param string|null $name Nome opcional.
     *
     * @return self
     */
    public function post(string $route, $handler, ?string $name = null): router
    {
        $this->add_route("POST", $route, $handler, $name);

        return $this;
    }

    /**
     * Registra uma rota utilizando o método HTTP DELETE.
     *
     * @param string $route O caminho da URL (ex: '/delete').
     * @param mixed $handler O controlador e método.
     * @param string|null $name Nome opcional.
     *
     * @return self
     */
    public function delete(string $route, $handler, ?string $name = null): router
    {
        $this->add_route("DELETE", $route, $handler, $name);

        return $this;
    }

    /**
     * Registra uma rota utilizando o método HTTP PUT.
     *
     * @param string $route O caminho da URL (ex: '/update').
     * @param mixed $handler O controlador e método.
     * @param string|null $name Nome opcional.
     *
     * @return self
     */
    public function put(string $route, $handler, ?string $name = null): router
    {
        $this->add_route("PUT", $route, $handler, $name);

        return $this;
    }

    /**
     * Registra uma rota utilizando o método HTTP PATCH.
     *
     * @param string $route O caminho da URL (ex: '/update').
     * @param mixed $handler O controlador e método.
     * @param string|null $name Nome opcional.
     *
     * @return self
     */
    public function patch(string $route, $handler, ?string $name = null): router
    {
        $this->add_route("PATCH", $route, $handler, $name);

        return $this;
    }

    /**
     * Atribui um nome amigável à última rota definida.
     *
     * Útil para geração de URLs dinâmicas e redirecionamentos.
     *
     * @param string $name Nome único da rota.
     *
     * @return self
     */
    public function name(string $name): router
    {
        $this->last_route_name($name);

        return $this;
    }

    /**
     * Desabilita a verificação de token CSRF para a rota.
     *
     * Útil para rotas de Webhook ou APIs externas.
     *
     * @return self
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
