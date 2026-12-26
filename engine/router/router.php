<?php

namespace MUCRM\engine\router;

/**
 * Registers the routes. It is used through uri::.
 *
 *   uri::get('/', [home_handler::class, 'index'])->name('home');
 *
 *   uri::group(['prefix' => 'admin', 'middleware' => ['admin']], function () {
 *       uri::get('/dashboard', [dashboard_handler::class, 'index'])->name('admin.dashboard');
 *   });
 *
 * Accepted handler formats are described on dispatch.
 */
class router extends dispatch
{
    protected $currentRoute;

    /**
     * Groups routes that share a path prefix, middleware, and/or no CSRF check.
     * A group inside another one adds its prefix and middleware to the outer one's.
     *
     * @param array{prefix?: string, middleware?: string|list<string>, without_csrf?: bool} $attributes
     * @param \Closure $callback Registers the group's routes.
     */
    public function group(array $attributes, \Closure $callback): void
    {
        // Saves the current state so it can be restored when the group ends (allows nested groups)
        $previousGroup         = $this->group;
        $previousMiddleware    = $this->currentMiddleware;
        $previous_without_csrf = $this->without_csrf;

        // Appends the group prefix to the current prefix
        if (isset($attributes['prefix'])) {
            $this->group = trim(trim((string) $this->group, "/") . "/" . trim($attributes['prefix'], "/"), "/");
        }

        // Appends the group middleware to the ones already active
        if (isset($attributes['middleware'])) {
            $newMiddleware           = is_array($attributes['middleware']) ? $attributes['middleware'] : [$attributes['middleware']];
            $this->currentMiddleware = array_merge($this->currentMiddleware, $newMiddleware);
        }

        if (isset($attributes['without_csrf'])) {
            $this->without_csrf = (bool) $attributes['without_csrf'];
        }

        // Registers the group's routes
        $callback($this);

        // Restores the state from before the group
        $this->group             = $previousGroup;
        $this->currentMiddleware = $previousMiddleware;
        $this->without_csrf      = $previous_without_csrf;
    }

    /**
     * Registers a GET route.
     *
     * @param string      $route   URL path; accepts parameters such as '/profile/{name:string}'.
     * @param mixed       $handler Route handler (e.g. [home_handler::class, 'index']).
     * @param string|null $name    Route name (alternative to ->name()).
     */
    public function get(string $route, $handler, ?string $name = null): router
    {
        $this->add_route("GET", $route, $handler, $name);

        return $this;
    }

    /**
     * Registers a POST route.
     *
     * @param string      $route   URL path (e.g. '/login').
     * @param mixed       $handler Route handler.
     * @param string|null $name    Route name.
     */
    public function post(string $route, $handler, ?string $name = null): router
    {
        $this->add_route("POST", $route, $handler, $name);

        return $this;
    }

    /**
     * Registers a DELETE route (in HTML forms, send _method=DELETE via POST).
     *
     * @param string      $route   URL path.
     * @param mixed       $handler Route handler.
     * @param string|null $name    Route name.
     */
    public function delete(string $route, $handler, ?string $name = null): router
    {
        $this->add_route("DELETE", $route, $handler, $name);

        return $this;
    }

    /**
     * Registers a PUT route (in HTML forms, send _method=PUT via POST).
     *
     * @param string      $route   URL path.
     * @param mixed       $handler Route handler.
     * @param string|null $name    Route name.
     */
    public function put(string $route, $handler, ?string $name = null): router
    {
        $this->add_route("PUT", $route, $handler, $name);

        return $this;
    }

    /**
     * Registers a PATCH route (in HTML forms, send _method=PATCH via POST).
     *
     * @param string      $route   URL path.
     * @param mixed       $handler Route handler.
     * @param string|null $name    Route name.
     */
    public function patch(string $route, $handler, ?string $name = null): router
    {
        $this->add_route("PATCH", $route, $handler, $name);

        return $this;
    }

    /**
     * Gives a name to the last registered route, so its URL can be built with to('name').
     *
     * @param string $name Unique route name.
     */
    public function name(string $name): router
    {
        $this->last_route_name($name);

        return $this;
    }

    /**
     * Adds middleware to the last registered route (on top of the group's).
     *
     *   uri::get('/reports', [reports_handler::class, 'index'])->middleware('auth:user', 'can:reports.view');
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
     * Turns off the CSRF check on the last registered route (for calls from other systems, such as
     * webhooks).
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
