<?php

namespace MUCRM\engine\router;

use MUCRM\engine\support\{asset_guard, session, url_manager};

/**
 * Finds the route of the current request, checks the CSRF token, runs the middleware, and then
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

    /** Base URL of the project, used to find the path of the request. */
    protected string $projectUrl;

    /** Path (URI) of the request currently being matched. */
    protected string $path;

    /** HTTP method of the current request (e.g. GET, POST). */
    protected string $httpMethod;

    /** Registered routes, grouped by HTTP method. */
    protected array $routes = [];

    /** @var array<string, string> Route name => its path, to find a named route quickly. */
    protected array $namedRoutes = [];

    /** Prefix of the route group currently open. */
    protected ?string $group = null;

    /** HTTP error code when routing fails (e.g. 404, 405). */
    protected ?int $error = null;

    /** Data for the last registered route, used by the fluent methods. */
    protected array $lastRoute;

    /** Middleware added to every route registered now (from the open groups). */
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

        if ($method === 'POST' && is_string($_POST['_method'] ?? null)) {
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
     * Path of the current route as it was declared (e.g. /orders/{id}), or null before dispatch or
     * when nothing matched. The metrics use it to count per route instead of per id.
     */
    public function current_route_uri(): ?string
    {
        return $this->currentRouteUri;
    }

    /**
     * Finds and runs the route of the current request.
     *
     * 1. Finds the route by HTTP method and URL pattern. HEAD uses the GET routes.
     * 2. No route: 404, or 405 with the Allow header when the path exists for another method.
     *    A missing static file (.css, .png...) stops here with a short 404 (asset_guard).
     * 3. Validates the CSRF token on POST, PUT, PATCH, and DELETE (except groups without CSRF) → 419.
     * 4. On /api/*, checks who may call the API (auth.allowed, middleware api.allow).
     * 5. Runs global middleware, then the route's; if one returns false, stops.
     * 6. Runs the handler with the URL values and the objects its parameters ask for.
     *
     * @return bool true when the handler ran; false on error (see get_error()) or
     *              when middleware stopped the request.
     */
    public function dispatch(): bool
    {
        $route = $this->find_route($this->httpMethod);

        // A route that accepts any address ('/{slug}') must not answer for an image that does not exist.
        if ($route === null || $this->is_catch_all((string) ($route['data']['uri'] ?? ''))) {
            asset_guard::enforce($this->path);
        }

        if ($route === null) {
            return $this->route_not_found();
        }

        if (in_array($this->httpMethod, ['POST', 'PUT', 'PATCH', 'DELETE'])) {
            if (empty($route['data']['without_csrf'])) {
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

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
            if (!isset($_SESSION['__flash_errors']) && !isset($_SESSION['errors'])) {
                session::forget('__old_post');
                session::forget('__flash_errors');
            }
        }

        $data = $route['data'];

        $this->currentRouteName = $data['name'] ?? null;
        $this->currentRouteUri  = isset($data['uri']) ? (string) $data['uri'] : null;

        /**
         * /api/* always checks the list of who may call the API (auth.allowed),
         * with no middleware declared on the route.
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

        $middlewares = array_map(fn ($middleware) => [$middleware, ...$this->resolve_middleware((string) $middleware)], $middlewares);

        // idempotency sends a stored response again, so it runs last: login, permission and
        // throttle have to approve the request first.
        $repeats     = \MUCRM\engine\http\middleware\idempotency::class;
        $last        = array_filter($middlewares, static fn (array $item): bool => is_a($item[1], $repeats, true));
        $middlewares = [...array_diff_key($middlewares, $last), ...array_slice($last, 0, 1)];

        foreach ($middlewares as [$middleware, $resolved, $parameters]) {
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

        // Run the handler of the route.
        return $this->execute($data, $route['params']);
    }

    /**
     * First route of this HTTP method whose path matches the request. A HEAD request with no route
     * of its own uses the GET one (the web server does not send the body).
     *
     * @return array{data: array<string, mixed>, params: array<string, string>}|null
     */
    protected function find_route(string $method): ?array
    {
        foreach ($this->routes[$method] ?? [] as $pattern => $data) {
            if (preg_match("~^" . $pattern . "$~iD", $this->path, $matches) !== 1) {
                continue;
            }

            // Keep only the named parameters; an optional one that was not sent stays out.
            $params = array_filter(
                $matches,
                static fn ($value, $key): bool => is_string($key) && $value !== '',
                ARRAY_FILTER_USE_BOTH
            );

            return ['data' => $data, 'params' => $params];
        }

        return $method === 'HEAD' ? $this->find_route('GET') : null;
    }

    /**
     * Nothing matched: 405 when the path exists for another method (with the Allow
     * header), 404 otherwise. OPTIONS on an existing path is answered here with 204.
     */
    private function route_not_found(): bool
    {
        $allowed = array_values(array_filter(
            array_keys($this->routes),
            fn ($method): bool => $this->find_route((string) $method) !== null
        ));

        if ($allowed === []) {
            $this->error = 404;

            return false;
        }

        if (in_array('GET', $allowed, true)) {
            $allowed[] = 'HEAD';
        }

        $allowed[] = 'OPTIONS';

        \MUCRM\engine\http\headers::set('Allow: ' . implode(', ', array_unique($allowed)));

        if ($this->httpMethod === 'OPTIONS') {
            \MUCRM\engine\http\status::send(204);

            return false;
        }

        $this->error = 405;

        return false;
    }

    /** '/{slug}' or '/{folder}/{file}': no fixed text, so it matches any address. */
    private function is_catch_all(string $uri): bool
    {
        return str_contains($uri, '{') && trim((string) preg_replace('~\{[^}]*\}~', '', $uri), '/') === '';
    }

    /**
     * Runs the route handler (closure or class/method) and sends the result.
     *
     * @param array $routeData Route data (handler, middleware, bindings, and so on).
     * @param array<string, string> $params Named parameters captured from the URL.
     * @return bool true when the handler was found and ran.
     */
    private function execute(array $routeData, array $params): bool
    {
        $handler = $routeData['handler'];

        if (function_exists('request')) {
            request()->set_params($params);
        }

        // Closure: prepare its parameters and run it
        if ($handler instanceof \Closure) {
            $reflection   = new \ReflectionFunction($handler);
            $dependencies = $this->resolve(null, null, $params, $routeData, $reflection);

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
                $dependencies = $this->resolve($instance, $method, $params, $routeData, $routeData['reflection'] ?? null);

                $result = call_user_func_array([$instance, $method], array_values($dependencies));

                // $layout = 'dashboard._layouts.app': the Vue or React page also comes from themes/dashboard.
                if ($result instanceof \MUCRM\engine\inertia\response && $instance instanceof \MUCRM\engine\foundation\f_controller) {
                    $theme = $instance->layout_theme();

                    if ($theme !== null) {
                        $result->theme($theme);
                    }
                }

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

    /** Sends what the handler returned: a response object, text, or data as JSON (an array, a model, a list or a page of models). */
    private function emit_result(mixed $result): void
    {
        if ($result instanceof \MUCRM\engine\http\responsable) {
            $result->send();

            return;
        }

        if ($result instanceof \MUCRM\engine\eloquent\pagination) {
            $result = $result->to_array();
        }

        // A model without its $hidden fields: it knows how to write itself as JSON.
        if (is_array($result) || $result instanceof \JsonSerializable) {
            request()->json($result, \MUCRM\engine\http\headers::status_code());
        }

        if (is_string($result) && $result !== '') {
            echo $result;
        }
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
     * Route name => path, used by url_manager::route().
     *
     * @return array<string, string>
     */
    public function get_named_routes(): array
    {
        return $this->namedRoutes;
    }

    /**
     * Error code when dispatch() returned false (404, 405, 419). null when a middleware stopped the
     * request: it already sent its own answer (403, 429, a redirect to the login...).
     */
    public function get_error(): ?int
    {
        return $this->error;
    }

    /**
     * Finds the value of each parameter of the handler method: models and objects by their type,
     * simple values from the URL.
     *
     * A simple parameter gets the URL value with the same name. If there is none, it gets the first
     * URL value that no other parameter uses, and then its default value.
     *
     * @param object $instance Controller instance.
     * @param string $method Controller method.
     * @param array $params Route parameters.
     * @param array $routeData Route data.
     * @param \ReflectionMethod|null $reflection Description of the method, when the caller already has it.
     * @return array The values, in the order of the parameters.
     */
    private function resolve($instance, $method, array $params, array $routeData, $reflection = null)
    {
        if (!$reflection) {
            $reflection = new \ReflectionMethod($instance, $method);
        }

        $parameters   = $reflection->getParameters();
        $dependencies = [];

        $urlParams = $params;
        $names     = array_map(static fn (\ReflectionParameter $parameter): string => $parameter->getName(), $parameters);

        // Takes the value of the parameter out of the URL list; null when there is none left.
        $take = static function (\ReflectionParameter $parameter) use (&$urlParams, $names): ?string {
            $key = $parameter->getName();

            if (!isset($urlParams[$key])) {
                $unclaimed = array_diff(array_keys($urlParams), $names);
                $key       = $unclaimed !== [] ? reset($unclaimed) : null;
            }

            if ($key === null && !$parameter->isDefaultValueAvailable()) {
                $key = array_key_first($urlParams);
            }

            if ($key === null) {
                return null;
            }

            $value = $urlParams[$key];
            unset($urlParams[$key]);

            return $value;
        };

        foreach ($parameters as $parameter) {
            $type = $parameter->getType();
            $name = $parameter->getName();

            // Only types that are a class go in here; int, string and int|string are simple values.
            if ($type instanceof \ReflectionNamedType && !$type->isBuiltin()) {
                $className = $type->getName();

                if ($className === \MUCRM\engine\support\request::class) {
                    $dependencies[] = request();
                } elseif ($className === \MUCRM\engine\support\responder::class) {
                    $dependencies[] = res();
                } elseif (is_subclass_of($className, \MUCRM\engine\eloquent\model::class)) {

                    // Take the value from the URL
                    $value = $take($parameter);

                    // Optional parameter that was not in the URL
                    if ($value === null && ($parameter->isDefaultValueAvailable() || $parameter->allowsNull())) {
                        $dependencies[] = null;

                        continue;
                    }

                    // Which column to use (the route binding, or 'id' by default)
                    $column = $routeData['bindings'][$name] ?? 'id';

                    // Read the record from the database
                    $model = ($column === 'id')
                        ? $className::find_or_fail($value)
                        : $className::where($column, $value)->first_or_fail();

                    // Use it as the value of the parameter
                    $dependencies[] = $model;
                } elseif (str_starts_with($className, 'MUCRM\engine\support\\')) {
                    // A class registered in the container: use that object.
                    // Otherwise, create a new one.
                    $dependencies[] = \MUCRM\engine\eloquent\container::has($className)
                        ? \MUCRM\engine\eloquent\container::get($className)
                        : new $className();
                } else {
                    $dependencies[] = \MUCRM\engine\eloquent\container::has($className)
                        ? \MUCRM\engine\eloquent\container::get($className)
                        : new $className();
                }
            } else {
                $dependencies[] = $take($parameter)
                    ?? ($parameter->isDefaultValueAvailable() ? $parameter->getDefaultValue() : null);
            }
        }

        return $dependencies;
    }

    /**
     * Finds the class of a middleware written on a route: a full class name, an alias (admin, user,
     * auth:api), or an alias with parameters (can:product.edit). If no alias is registered yet, it
     * looks for the app's middleware first.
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
     * Is it an /api route? (the auth.allowed list is checked on them)
     */
    protected function is_api_path(): bool
    {
        return \MUCRM\engine\support\url_manager::is_api_path($this->path);
    }

    /**
     * Checks if the caller is in the list of who may use the API (alias api.allow).
     * If the class does not exist, it throws, so nobody gets in by mistake.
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
