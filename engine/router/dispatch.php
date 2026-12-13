<?php

namespace MUCRM\engine\router;

use MUCRM\engine\support\{asset_guard, session, url_manager};

/**
 * Motor de roteamento do MUCRM: identifica a rota da requisição, aplica CSRF e
 * middlewares e executa o handler correspondente.
 *
 * Formatos de handler aceitos:
 *   [home_handler::class, 'index']   classe e método
 *   'home_handler:index'             string "classe:método"
 *   gate_handler::class              classe invocável (__invoke)
 *   function () { ... }              closure
 */
abstract class dispatch
{
    use router_regex_trait;

    /** URL base do projeto usada para contextos de roteamento. */
    protected string $projectUrl;

    /** O caminho (uri) da requisição atual sendo mapeado. */
    protected string $path;

    /** O método HTTP da requisição atual (ex: GET, POST). */
    protected string $httpMethod;

    /** Rotas registradas organizadas por método HTTP. */
    protected array $routes = [];

    /** @var array<string, string> Mapa O(1) nome da rota => uri template. */
    protected array $namedRoutes = [];

    /** O prefixo do grupo de rotas atualmente ativo. */
    protected ?string $group = null;

    /** O código de erro HTTP se o roteamento falhar (ex: 404, 405). */
    protected ?int $error = null;

    /** Os dados da última rota registrada, usados para encadeamento de métodos. */
    protected array $lastRoute;

    /** Pilha de middlewares a serem aplicados à rota atual. */
    protected array $currentMiddleware = [];

    /** Controla se o grupo de rotas atual ignora CSRF */
    protected bool $without_csrf = false;

    /** Nome da rota que atende a requisição (null antes do dispatch ou numa rota sem nome). */
    protected ?string $currentRouteName = null;

    /** Padrão da rota que atende a requisição (ex.: /pedidos/{id}), ou null. */
    protected ?string $currentRouteUri = null;

    /**
     * Lê o caminho da URL e o método HTTP da requisição atual.
     * Em POST, aceita _method = PUT, PATCH ou DELETE (formulários HTML).
     *
     * @param string $projectUrl URL base do projeto.
     */
    public function __construct(string $projectUrl)
    {
        $this->projectUrl = rtrim($projectUrl, "/");

        $this->prepare_request();
    }

    /**
     * Lê de novo o caminho e o método e esquece o erro e a rota da requisição anterior.
     * O kernel chama antes de cada requisição: no teste, várias passam pelo mesmo roteador.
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
     * Adiciona uma rota.
     *
     * @param string $method Método HTTP.
     * @param string $route Rota.
     * @param mixed $handler Handler da rota.
     * @param string|null $name Nome da rota.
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
     * Define o nome da última rota adicionada.
     *
     * @param string $name Nome da rota.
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
     * Nome da rota que atende a requisição atual (ex.: admin.products.index), ou null
     * antes do dispatch, numa rota sem nome ou quando nenhuma rota casou.
     */
    public function current_route_name(): ?string
    {
        return $this->currentRouteName;
    }

    /**
     * Padrão da rota que atende a requisição atual, como foi declarado (ex.: /pedidos/{id}),
     * ou null antes do dispatch ou quando nenhuma rota casou. As métricas usam para agrupar
     * por rota sem criar uma série por id.
     */
    public function current_route_uri(): ?string
    {
        return $this->currentRouteUri;
    }

    /**
     * Executa o roteamento da requisição atual.
     *
     * 1. Valida o token CSRF em POST, PUT, PATCH e DELETE (exceto grupos sem CSRF) → 419.
     * 2. Responde 404 a arquivos estáticos inexistentes (.css, .png...) sem processar rotas (asset_guard).
     * 3. Localiza a rota pelo método HTTP e pelo padrão da URL → 405 / 404.
     * 4. Em /api/*, aplica a allowlist da API (api.allow).
     * 5. Executa os middlewares globais e os da rota; se algum retornar false, interrompe.
     * 6. Executa o handler, injetando os parâmetros da URL e as dependências.
     *
     * @return bool true se o handler foi executado; false em erro (consulte get_error()) ou
     *              quando um middleware interrompeu a requisição.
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
                 * Allowlist global da API (auth.allowed) — sempre em /api/*,
                 * sem precisar declarar middleware no grupo de rotas.
                 */
                if ($this->is_api_path() && !$this->run_api_allowlist()) {
                    return false;
                }

                /**
                 * Executa os middlewares globais (kernel::middleware) e depois os da rota.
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

                // Executa o handler da rota (a classe é resolvida em execute()).
                return $this->execute($data, $matches);
            }
        }

        $this->error = 404;

        return false;
    }

    /**
     * Executa o handler da rota (closure ou classe/método) e envia o resultado.
     *
     * @param array $routeData Dados da rota (handler, middlewares, bindings, etc).
     * @param array $params    Parâmetros capturados do padrão da URL.
     * @return bool true se o handler foi encontrado e executado.
     */
    private function execute(array $routeData, array $params): bool
    {
        $handler = $routeData['handler'];

        // Mantém só os parâmetros nomeados da URL e os expõe em request()
        $cleanParams = array_filter($params, fn ($key) => is_string($key), ARRAY_FILTER_USE_KEY);

        if (function_exists('request')) {
            request()->set_params($cleanParams);
        }

        // Closure: resolve as dependências e executa
        if ($handler instanceof \Closure) {
            $reflection   = new \ReflectionFunction($handler);
            $dependencies = $this->resolve(null, null, $cleanParams, $routeData, $reflection);

            $result = call_user_func_array($handler, array_values($dependencies));
            $this->emit_result($result);

            return true;
        }

        // Classe: [classe, método], "classe:método" ou classe invocável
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
     * Verifica se a rota atual está isenta de verificação CSRF.
     *
     * Percorre os padrões de rotas registrados e verifica se algum
     * corresponde ao path atual e possui o flag 'without_csrf' nos middlewares.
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
     * Obtém todas as rotas registradas.
     *
     * @return array
     */
    public function get_routes(): array
    {
        return $this->routes;
    }

    /**
     * Mapa nome => uri para resolução O(1) em url_manager::route().
     *
     * @return array<string, string>
     */
    public function get_named_routes(): array
    {
        return $this->namedRoutes;
    }

    /**
     * Código de erro do último dispatch() que devolveu false (404, 405, 419), ou null
     * quando quem parou foi um middleware: aí ele já respondeu (403 do signed, 429 do
     * throttle, redirect do login...) e a resposta dele vale.
     */
    public function get_error(): ?int
    {
        return $this->error;
    }

    /**
     * Resolve as dependências do método do controller.
     *
     * @param object $instance Instância do controller.
     * @param string $method Método do controller.
     * @param array $params Parâmetros da rota.
     * @param array $routeData Dados da rota.
     * @param \ReflectionMethod|null $reflection Instância de Reflection opcional para performance.
     * @return array Dependências resolvidas.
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

                    // Pega o valor da URL
                    $value = $urlParams[$name] ?? array_shift($urlParams);

                    // Define qual coluna usar (do binding da rota ou 'id' por padrão)
                    $column = $routeData['bindings'][$name] ?? 'id';

                    // Executa a busca uma única vez
                    $model = ($column === 'id')
                        ? $className::find_or_fail($value)
                        : $className::where($column, $value)->first_or_fail();

                    // Adiciona a dependência apenas uma vez
                    $dependencies[] = $model;
                } elseif (str_starts_with($className, 'MUCRM\engine\support\\')) {
                    // Se a classe já estiver no container (Singleton), pega de lá.
                    // Caso contrário, dá um 'new' automático.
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
     * Resolve aliases de middleware via middleware_registry.
     * Classes FQCN, aliases (admin, user, auth:api) e alias com parâmetros
     * (can:product.edit) são aceitos.
     * Se o registry estiver vazio, tenta discover() sob demanda.
     *
     * @param string $middleware
     * @return array{0: string, 1: list<string>} Classe e parâmetros do handle().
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
     * Rotas sob /api (allowlist auth.allowed aplica automaticamente).
     */
    protected function is_api_path(): bool
    {
        return $this->path === '/api' || str_starts_with($this->path, '/api/');
    }

    /**
     * Executa a allowlist da API (alias api.allow).
     * Falha fechado se a classe não existir.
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
