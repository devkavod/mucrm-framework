<?php

namespace MUCRM\engine\router;

use MUCRM\engine\support\{asset_guard, session, url_manager};

/**
 * MUCRM router: matches the request, applies CSRF and middleware, and runs
 * the handler.
 *
 * Accepted handler formats:
 *   [home_handler::class, 'index']   class and method
 *   'home_handler:index'             "class:method" string
 *   gate_handler::class              invokable class (__invoke)
 *   function () { ... }              closure
 */
abstract class dispatch
{
    use router_regex_trait;

    /** Project base URL used for routing context. */
    protected string $projectUrl;

    /** Path (URI) of the request currently being matched. */
    protected string $path;

    /** HTTP method of the current request (e.g. GET, POST). */
    protected string $httpMethod;

    /** Registered routes, grouped by HTTP method. */
    protected array $routes = [];

    /** @var array<string, string> Mapa O(1) nome da rota => uri template. */
    protected array $namedRoutes = [];

    /** Prefix of the route group currently open. */
    protected ?string $group = null;

    /** HTTP error code when routing fails (e.g. 404, 405). */
    protected ?int $error = null;

    /** Data for the last registered route, used by the fluent methods. */
    protected array $lastRoute;

    /** Middleware stack to apply to the route being registered. */
    protected array $currentMiddleware = [];

    /** Whether the current route group skips CSRF. */
    protected bool $without_csrf = false;

    /** Name of the route that matched (null before dispatch, or on an unnamed route). */
    protected ?string $currentRouteName = null;

    /** Pattern of the route that matched (e.g. /orders/{id}), or null. */
    protected ?string $currentRouteUri = null;

    /**
     * Reads the URL path and HTTP method of the current request.
     * On POST, accepts _method = PUT, PATCH, or DELETE (HTML forms).
     *
     * @param string $projectUrl Project base URL.
     */
    public function __construct(string $projectUrl)
    {
        $this->projectUrl = rtrim($projectUrl, "/");

        $this->prepare_request();
    }

    /**
     * Reads the path and method again and forgets the previous request's error and route.
     * The kernel calls this before each request: in tests, several share one router.
     */
    public function prepare_request(): void
    {
        $this->error            = null;
        $this->currentRouteName = null;
        $this->currentRouteUri  = null;

        $this->path = url_manager::request_path();

        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

        if ($method === 'POST' && isset($_POST['_method'])) {
            $spoofed = strtoupper($_POST['_method']);

            if (in_array($spoofed, ['PUT', 'PATCH', 'DELETE'])) {
                $method = $spoofed;
            }
        }

        $this->httpMethod = $method;
    }

    /**
     * Adds a route.
     *
     * @param string $method HTTP method.
     * @param string $route Route path.
     * @param mixed $handler Route handler.
     * @param string|null $name Route name.
     */
    protected function add_route(string $method, string $route, $handler, ?string $name = null): void
    {
        $route = ($this->group ? "/" . trim($this->group, "/") : "") . "/" . trim($route, "/");

        $route = $route === "//" ? "/" : rtrim($route, "/");

        if (empty($route)) {
            $route = "/";
        }

        $pattern = $this->parse_route($route);

        if ($pattern === "") {
            $pattern = "/";
        }

        $this->routes[$method][$pattern] = [
            'handler'      => $handler,
            'name'         => $name,
            'middlewares'  => $this->currentMiddleware,
            'uri'          => $route,
            'bindings'     => $this->currentBindings,
            'without_csrf' => $this->without_csrf,
        ];

        if ($name) {
            $this->namedRoutes[$name] = $route;
        }

        $this->lastRoute = ['method' => $method, 'pattern' => $pattern];
    }

    /**
     * Sets the name of the last route added.
     *
     * @param string $name Route name.
     */
    public function last_route_name(string $name): void
    {
        if (isset($this->lastRoute)) {
            $method  = $this->lastRoute['method'];
            $pattern = $this->lastRoute['pattern'];

            $this->routes[$method][$pattern]['name'] = $name;
            $this->namedRoutes[$name]                = $this->routes[$method][$pattern]['uri'];
        }
    }

    /**
     * Name of the route matching the current request (e.g. admin.products.index), or null
     * before dispatch, on an unnamed route, or when nothing matched.
     */
    public function current_route_name(): ?string
    {
        return $this->currentRouteName;
    }

    /**
     * Pattern of the route matching the current request, as declared (e.g. /orders/{id}),
     * or null before dispatch or when nothing matched. Metrics use it to group by route
     * without a series per id.
     */
    public function current_route_uri(): ?string
    {
        return $this->currentRouteUri;
    }

    /**
     * Routes the current request.
     *
     * 1. Validates the CSRF token on POST, PUT, PATCH, and DELETE (except groups without CSRF) → 419.
     * 2. Answers 404 for missing static files (.css, .png...) without walking routes (asset_guard).
     * 3. Finds the route by HTTP method and URL pattern → 405 / 404.
     * 4. On /api/*, applies the API allowlist (api.allow).
     * 5. Runs global middleware, then the route's; if one returns false, stops.
     * 6. Runs the handler, injecting URL parameters and dependencies.
     *
     * @return bool true when the handler ran; false on error (see get_error()) or
     *              when middleware stopped the request.
     */
    public function dispatch(): bool
    {
        if (in_array($this->httpMethod, ['POST', 'PUT', 'PATCH', 'DELETE'])) {
            if (!$this->is_without_csrf()) {
                $token = $_POST['_token']
                    ?? $_SERVER['HTTP_X_CSRF_TOKEN']
                    ?? $_SERVER['HTTP_X_XSRF_TOKEN']
                    ?? null;

                if (!session::validate_token(is_string($token) ? $token : null)) {
                    \MUCRM\engine\http\status::send(419);
                    $this->error = 419;

                    return false;
                }
            }
        }

        asset_guard::enforce($this->path);

        if ($_SERVER['REQUEST_METHOD'] === 'GET') {
            if (!isset($_SESSION['__flash_errors']) && !isset($_SESSION['errors'])) {
                session::forget('__old_post');
                session::forget('__flash_errors');
            }
        }

        if (empty($this->routes[$this->httpMethod])) {
            $this->error = 405;

            return false;
        }

        foreach ($this->routes[$this->httpMethod] as $pattern => $data) {
            if (preg_match("~^" . $pattern . "$~i", $this->path, $matches)) {
                array_shift($matches);

                $this->currentRouteName = $data['name'] ?? null;
                $this->currentRouteUri  = isset($data['uri']) ? (string) $data['uri'] : null;

                /**
                 * Global API allowlist (auth.allowed) — always on /api/*,
                 * with no middleware declared on the route group.
                 */
                if ($this->is_api_path() && !$this->run_api_allowlist()) {
                    return false;
                }

                /**
                 * Runs global middleware (kernel::middleware), then the route's.
                 */
                $middlewares = array_values(array_unique(array_merge(
                    \MUCRM\engine\core\kernel::global_middleware(),
                    $data['middlewares'] ?? []
                )));

                if ($middlewares !== []) {
                    foreach ($middlewares as $middleware) {
                        [$resolved, $parameters] = $this->resolve_middleware((string) $middleware);

                        if (!class_exists($resolved)) {
                            throw new \RuntimeException(
                                "middleware não encontrado: [{$middleware}] → [{$resolved}]. "
                                . "Defina protected string \$alias na classe em app/http/middlewares."
                            );
                        }

                        $mw = new $resolved();

                        // 'can:product.edit' → handle('product.edit')
                        if (!method_exists($mw, 'handle') || !$mw->handle(...$parameters)) {
                            return false;
                        }
                    }
                }

                // Runs the route handler (the class is resolved in execute()).
                return $this->execute($data, $matches);
            }
        }

        $this->error = 404;

        return false;
    }

    /**
     * Runs the route handler (closure or class/method) and sends the result.
     *
     * @param array $routeData Route data (handler, middleware, bindings, and so on).
     * @param array $params    Parameters captured from the URL pattern.
     * @return bool true when the handler was found and ran.
     */
    private function execute(array $routeData, array $params): bool
    {
        $handler = $routeData['handler'];

        // Keeps only the named URL parameters and exposes them on request()
        $cleanParams = array_filter($params, fn ($key) => is_string($key), ARRAY_FILTER_USE_KEY);

        if (function_exists('request')) {
            request()->set_params($cleanParams);
        }

        // Closure: resolve dependencies and run it
        if ($handler instanceof \Closure) {
            $reflection   = new \ReflectionFunction($handler);
            $dependencies = $this->resolve(null, null, $cleanParams, $routeData, $reflection);

            $result = call_user_func_array($handler, array_values($dependencies));
            $this->emit_result($result);

            return true;
        }

        // Class: [class, method], "class:method", or an invokable class
        $controller = null;
        $method     = null;

        if (is_array($handler)) {
            $controller = $handler[0];
            $method     = $handler[1] ?? '__invoke';
        } else {
            $parts      = explode(":", $handler);
            $controller = $parts[0];
            $method     = $parts[1] ?? '__invoke';
        }

        if (!class_exists($controller)) {
            $controller = "MUCRM\Http\\Controllers\\" . $controller;
        }

        if (class_exists($controller)) {
            $instance = new $controller();

            if (method_exists($instance, $method) || ($method === '__invoke' && is_callable($instance))) {
                $dependencies = $this->resolve($instance, $method, $cleanParams, $routeData, $routeData['reflection'] ?? null);

                $result = call_user_func_array([$instance, $method], array_values($dependencies));
                $this->emit_result($result);

                if ($instance instanceof \MUCRM\engine\foundation\f_controller) {
                    $instance->send_response();
                }

                return true;
            }

            $this->error = 405;

            return false;
        }

        $this->error = 404;

        return false;
    }

    private function emit_result(mixed $result): void
    {
        if ($result instanceof \MUCRM\engine\http\responsable) {
            $result->send();

            return;
        }

        if (is_string($result) && $result !== '') {
            echo $result;
        }
    }

    /**
     * Whether the current route is exempt from CSRF verification.
     *
     * Walks the registered route patterns and checks whether one matches the
     * current path and has the 'without_csrf' flag.
     *
     * @return bool
     */
    protected function is_without_csrf(): bool
    {
        if (empty($this->routes[$this->httpMethod])) {
            return false;
        }

        foreach ($this->routes[$this->httpMethod] as $pattern => $data) {
            if (preg_match("~^" . $pattern . "$~i", $this->path)) {
                return !empty($data['without_csrf']);
            }
        }

        return false;
    }

    /**
     * All registered routes.
     *
     * @return array
     */
    public function get_routes(): array
    {
        return $this->routes;
    }

    /**
     * Name => uri map for O(1) lookup in url_manager::route().
     *
     * @return array<string, string>
     */
    public function get_named_routes(): array
    {
        return $this->namedRoutes;
    }

    /**
     * Error code from the last dispatch() that returned false (404, 405, 419), or null
     * when middleware stopped it: that middleware already answered (signed 403, throttle
     * 429, login redirect...) and its response stands.
     */
    public function get_error(): ?int
    {
        return $this->error;
    }

    /**
     * Resolves the controller method's dependencies.
     *
     * @param object $instance Controller instance.
     * @param string $method Controller method.
     * @param array $params Route parameters.
     * @param array $routeData Route data.
     * @param \ReflectionMethod|null $reflection Optional Reflection instance, for speed.
     * @return array Resolved dependencies.
     */
    private function resolve($instance, $method, array $params, array $routeData, $reflection = null)
    {
        if (!$reflection) {
            $reflection = new \ReflectionMethod($instance, $method);
        }

        $parameters   = $reflection->getParameters();
        $dependencies = [];

        $urlParams = array_filter($params, fn ($k) => is_string($k), ARRAY_FILTER_USE_KEY);

        foreach ($parameters as $parameter) {
            $type = $parameter->getType();
            $name = $parameter->getName();

            if ($type && !$type->isBuiltin()) {
                $className = $type->getName();

                if ($className === \MUCRM\engine\support\request::class) {
                    $dependencies[] = request();
                } elseif ($className === \MUCRM\engine\support\responder::class) {
                    $dependencies[] = res();
                } elseif (is_subclass_of($className, \MUCRM\engine\eloquent\model::class)) {

                    // Take the value from the URL
                    $value = $urlParams[$name] ?? array_shift($urlParams);

                    // Which column to use (the route binding, or 'id' by default)
                    $column = $routeData['bindings'][$name] ?? 'id';

                    // Run the lookup once
                    $model = ($column === 'id')
                        ? $className::find_or_fail($value)
                        : $className::where($column, $value)->first_or_fail();

                    // Add the dependency once
                    $dependencies[] = $model;
                } elseif (str_starts_with($className, 'MUCRM\engine\support\\')) {
                    // If the class is already in the container (singleton), take it from there.
                    // Otherwise, new it up.
                    $dependencies[] = \MUCRM\engine\eloquent\container::has($className)
                        ? \MUCRM\engine\eloquent\container::get($className)
                        : new $className();
                } else {
                    $dependencies[] = \MUCRM\engine\eloquent\container::has($className)
                        ? \MUCRM\engine\eloquent\container::get($className)
                        : new $className();
                }
            } else {
                if (isset($urlParams[$name])) {
                    $dependencies[] = $urlParams[$name];
                    unset($urlParams[$name]);
                } else {
                    $dependencies[] = array_shift($urlParams);
                }
            }
        }

        return $dependencies;
    }

    /**
     * Resolves middleware aliases through middleware_registry.
     * FQCN classes, aliases (admin, user, auth:api), and aliases with parameters
     * (can:product.edit) are all accepted.
     * If the registry is empty, tries discover() on demand.
     *
     * @param string $middleware
     * @return array{0: string, 1: list<string>} Class and handle() parameters.
     */
    protected function resolve_middleware(string $middleware): array
    {
        $registry = \MUCRM\engine\http\middleware\middleware_registry::class;

        if ($registry::all() === []) {
            $registry::discover();
        }

        return $registry::parse($middleware);
    }

    /**
     * Routes under /api (the auth.allowed allowlist applies on its own).
     */
    protected function is_api_path(): bool
    {
        return $this->path === '/api' || str_starts_with($this->path, '/api/');
    }

    /**
     * Runs the API allowlist (alias api.allow).
     * Fails closed if the class does not exist.
     */
    protected function run_api_allowlist(): bool
    {
        [$resolved] = $this->resolve_middleware('api.allow');

        if (!class_exists($resolved)) {
            throw new \RuntimeException(
                "Allowlist da API não encontrada: [api.allow] → [{$resolved}]. "
                . "Verifique app/http/middlewares/ensure_api_allowed.php."
            );
        }

        $mw = new $resolved();

        return method_exists($mw, 'handle') && $mw->handle();
    }
}
