<?php

namespace MUCRM\engine\router;

use MUCRM\engine\support\{asset_guard, session};

/**
 * Class dispatch
 *
 * Motor principal de roteamento do Framework MUCRM.
 * Responsável por capturar a uri, processar middlewares, validar atributos de entrada
 * e despachar a execução para o Controller correspondente.
 *
 * @package App\mucrm\engine\router
 */
abstract class dispatch
{
    use router_regex_trait;

    /** @var string URL base do projeto usada para contextos de roteamento. */
    protected string $projectUrl;

    /** @var string O caminho (uri) da requisição atual sendo mapeado. */
    protected string $path;

    /** @var string O método HTTP da requisição atual (ex: GET, POST). */
    protected string $httpMethod;

    /** @var array Rotas registradas organizadas por método HTTP. */
    protected array $routes = [];

    /** @var array<string, string> Mapa O(1) nome da rota => uri template. */
    protected array $namedRoutes = [];

    /** @var string|null O prefixo do grupo de rotas atualmente ativo. */
    protected ?string $group = null;

    /** @var int|null O código de erro HTTP se o roteamento falhar (ex: 404, 405). */
    protected ?int $error = null;

    /** @var array Os dados da última rota registrada, usados para encadeamento de métodos. */
    protected array $lastRoute;

    /** @var array Pilha de middlewares a serem aplicados à rota atual. */
    protected array $currentMiddleware = [];

    /** @var bool Controla se o grupo de rotas atual ignora CSRF */
    protected bool $without_csrf = false;

    /**
     * Gerencia o roteamento de requisições HTTP para os controladores apropriados.
     * Responsável por analisar a URL, aplicar middlewares e executar os handlers.
     *
     * @param string $projectUrl URL base do projeto.
     */
    public function __construct(string $projectUrl)
    {
        $this->projectUrl = rtrim($projectUrl, "/");

        $uri = filter_input(INPUT_GET, "route", FILTER_DEFAULT) ?? "/";

        $this->path = ($uri === "/" || $uri === "") ? "/" : "/" . ltrim(rtrim($uri, "/"), "/");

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
     * Executa o processo de roteamento (Despacho).
     *
     * 1. Verifica integridade de assets (asset_guard).
     * 2. Localiza a rota correspondente via Regex.
     * 3. Processa a pilha de Middlewares.
     * 4. Executa validações automáticas via Atributos #[Rule] se presentes no método.
     * 5. Chama o método do Controller enviando parâmetros dinâmicos.
     *
     * @return bool Retorna true se a rota foi executada, false em caso de erro (404, 405, 422).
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
                    http_response_code(419);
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

                /**
                 * Allowlist global da API (auth.allowed) — sempre em /api/*,
                 * sem precisar declarar middleware no grupo de rotas.
                 */
                if ($this->is_api_path() && !$this->run_api_allowlist()) {
                    return false;
                }

                /**
                 * Executa os middlewares da rota.
                 */
                if (!empty($data['middlewares'])) {
                    foreach ($data['middlewares'] as $middleware) {
                        $resolved = $this->resolve_middleware((string) $middleware);

                        if (!class_exists($resolved)) {
                            throw new \RuntimeException(
                                "middleware não encontrado: [{$middleware}] → [{$resolved}]. "
                                . "Defina protected string \$alias na classe em app/Http/Middlewares."
                            );
                        }

                        $mw = new $resolved();

                        if (!method_exists($mw, 'handle') || !$mw->handle()) {
                            return false;
                        }
                    }
                }

                /**
                 * Resolve o controller e o método da rota.
                 */
                $handler = $data['handler'];

                if ($handler instanceof \Closure) {
                    return $this->execute($data, $matches);
                }

                $controller = is_array($handler) ? $handler[0] : explode(":", $handler)[0];
                $method     = is_array($handler) ? ($handler[1] ?? 'index') : (explode(":", $handler)[1] ?? 'index');

                if (!class_exists($controller)) {
                    $candidate = "MUCRM\Http\\Controllers\\" . $controller;

                    if (class_exists($candidate)) {
                        $controller = $candidate;
                    }
                }

                /**
                 * Executa a rota diretamente sem perder tempo procurando Atributos.
                 */
                return $this->execute($data, $matches);
            }
        }

        $this->error = 404;

        return false;
    }

    /**
     * Resolve e executa fisicamente o Controller.
     *
     * @param array $routeData Dados da rota (handler, middlewares, bindings, etc).
     * @param array $params Parâmetros capturados via Regex na uri.
     * @return bool
     */
    private function execute(array $routeData, array $params): bool
    {
        $handler = $routeData['handler'];

        // Limpa e prepara os parâmetros (comum para os dois cenários)
        $cleanParams = array_filter($params, fn ($key) => is_string($key), ARRAY_FILTER_USE_KEY);
        unset($cleanParams['route']);

        if (function_exists('request')) {
            request()->set_params($cleanParams);
        }

        // SE FOR CLOSURE: Resolve e executa imediatamente, saindo do método
        if ($handler instanceof \Closure) {
            $reflection   = new \ReflectionFunction($handler);
            $dependencies = $this->resolve(null, null, $cleanParams, $routeData, $reflection);

            $result = call_user_func_array($handler, array_values($dependencies));
            $this->emit_result($result);

            return true;
        }

        // SE NÃO FOR CLOSURE: Trata como Controller (String ou Array)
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
     * Obtém o código de erro atual.
     *
     * @return int
     */
    public function get_error(): int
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
        unset($urlParams['route']);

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
     * Resolve aliases de middleware via MiddlewareRegistry.
     * Classes FQCN e aliases (admin, user, auth:api) são aceitos.
     * Se o registry estiver vazio, tenta discover() sob demanda.
     *
     * @param string $middleware
     * @return string
     */
    protected function resolve_middleware(string $middleware): string
    {
        $registry = \MUCRM\engine\http\middleware\middleware_registry::class;

        if ($registry::all() === []) {
            $registry::discover();
        }

        return $registry::resolve($middleware);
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
        $resolved = $this->resolve_middleware('api.allow');

        if (!class_exists($resolved)) {
            throw new \RuntimeException(
                "Allowlist da API não encontrada: [api.allow] → [{$resolved}]. "
                . "Verifique app/Http/Middlewares/EnsureApiAllowed.php."
            );
        }

        $mw = new $resolved();

        return method_exists($mw, 'handle') && $mw->handle();
    }
}
