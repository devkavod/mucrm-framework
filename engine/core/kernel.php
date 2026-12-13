<?php

namespace MUCRM\engine\core;

use MUCRM\engine\foundation\asset_server;
use MUCRM\engine\template\{theme_preview, view};

/**
 * Ponto de entrada da aplicação web.
 *
 *   // bootstrap/app.php
 *   kernel::boot(dirname(__DIR__));
 *
 *   // public/index.php
 *   $app = require __DIR__ . '/../bootstrap/app.php';
 *   $app::handle_request();
 */
final class kernel
{
    private static string $base_path = '';

    /** @var list<string> */
    private static array $middleware = [];

    /** Requisição rodada dentro do PHPUnit (testing\test_case): terminate() lança em vez de exit. */
    private static bool $in_process = false;

    /** Buffers de saída abaixo deste nível não são do kernel (no teste, são do PHPUnit). */
    private static int $output_floor = 0;

    /**
     * Requisição em andamento, para fechar o span raiz e gravar as métricas uma vez só
     * (terminate, erro ou shutdown, o que vier primeiro).
     *
     * @var array{start: int|float, method: string, root: ?\MUCRM\engine\telemetry\span, router: ?object, route: ?string}|null
     */
    private static ?array $request = null;

    /**
     * Middlewares de todas as rotas, executados antes dos middlewares da própria rota.
     *
     *   // bootstrap/app.php
     *   kernel::middleware([handle_inertia_requests::class]);
     *
     * @param list<string> $middleware Classes ou aliases.
     */
    public static function middleware(array $middleware): void
    {
        foreach ($middleware as $item) {
            $item = trim((string) $item);

            if ($item !== '' && !in_array($item, self::$middleware, true)) {
                self::$middleware[] = $item;
            }
        }
    }

    /** @return list<string> */
    public static function global_middleware(): array
    {
        return self::$middleware;
    }

    /**
     * Inicializa a aplicação: define MUCRM_BASE_PATH e MUCRM_APP_PATH, registra a página
     * de erro 500, carrega helpers e configurações, inicia a sessão, inicializa o engine
     * (autoload_runtime::boot_engine_only) e carrega as rotas.
     *
     * @param string $base_path Raiz do projeto.
     */
    public static function boot(string $base_path): void
    {
        self::$base_path = rtrim(str_replace('\\', '/', $base_path), '/');

        if (!defined('MUCRM_BASE_PATH')) {
            define('MUCRM_BASE_PATH', self::$base_path);
        }

        if (!defined('MUCRM_APP_PATH')) {
            define('MUCRM_APP_PATH', self::$base_path . '/app');
        }

        // CSS/JS/imagens de temas e módulos: entregues antes de sessão, config e rotas.
        if (asset_server::serve(self::$base_path)) {
            exit;
        }

        if (php_sapi_name() !== 'cli' && ob_get_level() === 0) {
            ob_start();
        }

        self::register_error_handler();
        self::load_helpers();
        self::load_configuration();
        self::start_session();
        self::boot_engine();
        // Depois do boot_engine: ele recarrega a configuração.
        theme_preview::apply();
        self::discover_routes();

        // CSP, HSTS e frame-ancestors em toda resposta HTML (sem o app registrar).
        self::middleware([
            \MUCRM\engine\http\middleware\security_headers::class,
            \MUCRM\engine\http\middleware\idempotency::class,
        ]);
        \MUCRM\engine\http\security_headers::register();
    }

    /**
     * Caminho absoluto dentro da raiz do projeto, com barras normais.
     *
     * Antes do boot, a raiz vem de MUCRM_BASE_PATH, MUCRM_ROOT ou MUCRM_APP_PATH
     * (nessa ordem) e, no CLI, do diretório atual quando ele contém app/ e themes/.
     *
     * @param string $path Caminho relativo à raiz (ex.: 'storage/logs').
     */
    public static function base_path(string $path = ''): string
    {
        $base = self::$base_path;

        if ($base === '' && defined('MUCRM_BASE_PATH') && MUCRM_BASE_PATH !== '') {
            $base = rtrim(str_replace('\\', '/', (string) MUCRM_BASE_PATH), '/');
            self::$base_path = $base;
        }

        if ($base === '' && defined('MUCRM_ROOT') && MUCRM_ROOT !== '') {
            $base = rtrim(str_replace('\\', '/', (string) MUCRM_ROOT), '/');
            self::$base_path = $base;
        }

        // Composer já define MUCRM_APP_PATH — deriva a raiz do site a partir dele
        if ($base === '' && defined('MUCRM_APP_PATH') && MUCRM_APP_PATH !== '') {
            $base = rtrim(str_replace('\\', '/', dirname((string) MUCRM_APP_PATH)), '/');
            self::$base_path = $base;
        }

        // CLI/cron: último recurso
        if ($base === '' && PHP_SAPI === 'cli') {
            $cwd = getcwd();

            if (is_string($cwd) && $cwd !== '' && is_dir($cwd . '/themes') && is_dir($cwd . '/app')) {
                $base = rtrim(str_replace('\\', '/', $cwd), '/');
                self::$base_path = $base;
            }
        }

        $path = ltrim(str_replace('\\', '/', $path), '/');

        if ($path === '') {
            return $base;
        }

        if ($base === '') {
            return $path;
        }

        return $base . '/' . $path;
    }

    /**
     * Despacha a requisição atual pelo router e encerra o script. Se nenhuma rota
     * atender, mostra a página de erro correspondente (404 por padrão). Em modo
     * manutenção (php mucrm down), responde 503 antes do roteador. GET /up responde a
     * rota de saúde (foundation\health), a menos que o projeto tenha a própria /up.
     */
    public static function handle_request(): void
    {
        \MUCRM\engine\support\request_context::start();
        \MUCRM\engine\support\translator::boot_from_config();

        // Quem chamou mandou traceparent? O trace continua o dele.
        \MUCRM\engine\telemetry\tracer::continue_from(
            is_string($_SERVER['HTTP_TRACEPARENT'] ?? null) ? $_SERVER['HTTP_TRACEPARENT'] : null
        );

        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

        $root = \MUCRM\engine\telemetry\tracer::start('http.request', [
            'http.method' => $method,
            'http.target' => (string) ($_SERVER['REQUEST_URI'] ?? '/'),
        ]);

        self::$request = ['start' => hrtime(true), 'method' => $method, 'root' => $root, 'router' => null, 'route' => null];

        // exit sem passar pelo terminate() (handler que encerra sozinho): fecha no shutdown.
        if (!self::$in_process) {
            register_shutdown_function(static fn () => self::finish_request());
        }

        try {
            // 404 e páginas de erro também passam pelos cabeçalhos (sem middleware de rota).
            \MUCRM\engine\http\security_headers::register();

            // CORS de config/cors.php: o preflight volta 204 aqui, sem roteador nem middleware.
            if (\MUCRM\engine\http\cors::intercept()) {
                self::terminate();
            }

            if (\MUCRM\engine\foundation\maintenance::intercept()) {
                self::terminate();
            }

            $router = class_exists(\MUCRM\engine\eloquent\container::class)
                ? \MUCRM\engine\eloquent\container::get('router')
                : container::get('router');

            if (!method_exists($router, 'dispatch')) {
                throw new \RuntimeException('router não registrado no container.');
            }

            self::$request['router'] = $router;

            // O roteador nasce no boot; no teste, várias requisições passam pelo mesmo.
            if (method_exists($router, 'prepare_request')) {
                $router->prepare_request();
            }

            // GET /up: o site e o banco estão no ar? (para o monitor de uptime e o deploy)
            if (\MUCRM\engine\foundation\health::intercept($router)) {
                self::$request['route'] = \MUCRM\engine\foundation\health::PATH;
                self::terminate();
            }

            // GET /metrics: as métricas no formato do Prometheus (só com system.metrics.enabled).
            if (\MUCRM\engine\telemetry\metrics::intercept(
                $method,
                \MUCRM\engine\support\url_manager::request_path(),
                method_exists($router, 'get_routes') ? $router->get_routes() : []
            )) {
                self::$request['route'] = \MUCRM\engine\telemetry\metrics::PATH;
                self::terminate();
            }

            // Links de storage::temporary_url() dos discos locais (/_files/...).
            if (\MUCRM\engine\foundation\temporary_files::intercept()) {
                self::terminate();
            }

            if (!$router->dispatch()) {
                $errorCode = method_exists($router, 'get_error') ? $router->get_error() : 404;

                // Um middleware parou a requisição e já respondeu (403 do signed, 429 do
                // throttle, JSON do verified): a resposta dele fica, sem página de erro.
                if ($errorCode === null) {
                    self::terminate();
                }

                self::flush_output_buffers();

                \MUCRM\engine\http\status::send($errorCode);
                echo view::render_error($errorCode, ['error' => $errorCode]);

                self::terminate();
            }

            self::terminate();
        } catch (\MUCRM\engine\http\response_finished $finished) {
            // Fim normal de uma requisição de teste: não é erro.
            throw $finished;
        } catch (\Throwable $e) {
            // Relata aqui, enquanto o request_id e o trace ainda existem; o manipulador
            // global mostra a página de erro e não relata de novo.
            \MUCRM\engine\support\exception_reporter::report($e);

            if ($root !== null) {
                $root->error = true;
            }

            self::finish_request(500);

            throw $e;
        } finally {
            self::finish_request();
            \MUCRM\engine\support\request_context::end();
        }
    }

    /**
     * Fecha a requisição: grava http_requests_total e http_request_duration_ms (com
     * métricas ligadas) e encerra o span raiz. Só a primeira chamada vale.
     *
     * @param int|null $status Código da resposta; null lê o que foi enviado.
     */
    public static function finish_request(?int $status = null): void
    {
        $request = self::$request;

        if ($request === null) {
            return;
        }

        self::$request = null;
        $status ??= \MUCRM\engine\http\headers::status_code();

        try {
            if (\MUCRM\engine\telemetry\metrics::enabled()) {
                $labels = ['method' => $request['method'], 'route' => self::route_label($request)];

                \MUCRM\engine\telemetry\metrics::increment('http_requests_total', $labels + ['status' => (string) $status]);
                \MUCRM\engine\telemetry\metrics::timing('http_request_duration_ms', (hrtime(true) - $request['start']) / 1_000_000, $labels);
                \MUCRM\engine\telemetry\metrics::flush();
            }
        } catch (\Throwable $e) {
            // Métrica que não grava não pode derrubar a resposta.
            \MUCRM\engine\support\log::warning('Métricas da requisição não gravadas: ' . $e->getMessage());
        }

        \MUCRM\engine\telemetry\tracer::end($request['root'], ['http.status_code' => $status]);
        \MUCRM\engine\telemetry\tracer::forget_remote();
    }

    /**
     * Rota para as métricas: o padrão declarado (/pedidos/{id}), para não criar uma série
     * por id; "nenhuma" quando nada casou (404, CORS, manutenção).
     *
     * @param array{router: ?object, route: ?string} $request
     */
    private static function route_label(array $request): string
    {
        if ($request['route'] !== null) {
            return $request['route'];
        }

        $router = $request['router'];
        $uri    = $router !== null && method_exists($router, 'current_route_uri') ? $router->current_route_uri() : null;

        return is_string($uri) ? '/' . trim($uri, '/') : 'nenhuma';
    }

    /**
     * Descarta os buffers de saída abertos (antes de páginas de erro). No teste, os
     * buffers do PHPUnit ficam: só os da requisição são descartados.
     */
    public static function flush_output_buffers(): void
    {
        while (ob_get_level() > self::$output_floor) {
            ob_end_clean();
        }

        // No teste, o buffer do chão é o que captura a resposta: só esvazia.
        if (self::$in_process && self::$output_floor > 0 && ob_get_level() === self::$output_floor) {
            ob_clean();
        }
    }

    /**
     * Encerra a requisição: exit numa requisição de verdade; no teste, lança
     * http\response_finished para o test_case montar a resposta.
     */
    public static function terminate(): never
    {
        // exit não roda os finally: fecha a requisição antes.
        self::finish_request();

        if (self::$in_process) {
            throw new \MUCRM\engine\http\response_finished();
        }

        exit;
    }

    /**
     * Liga (ou desliga) o modo de requisição dentro do PHPUnit. Usado pelo
     * testing\test_case: $outputFloor é o nível de buffer que já existia antes.
     */
    public static function in_process(bool $enabled, int $outputFloor = 0): void
    {
        self::$in_process   = $enabled;
        self::$output_floor = $enabled ? $outputFloor : 0;
    }

    public static function running_in_process(): bool
    {
        return self::$in_process;
    }

    private static function register_error_handler(): void
    {
        if (php_sapi_name() === 'cli') {
            return;
        }

        set_exception_handler(static function (\Throwable $e): void {
            \MUCRM\engine\support\exception_reporter::report($e);
            kernel::flush_output_buffers();
            \MUCRM\engine\http\status::send(500);
            echo view::render_error(500, [
                'message' => $e->getMessage(),
                'file'    => $e->getFile(),
                'line'    => $e->getLine(),
                'trace'   => $e->getTraceAsString(),
            ]);

            exit;
        });
    }

    private static function load_helpers(): void
    {
        // Relativo ao próprio engine: funciona em app/engine (pasta) e em vendor/ (Composer).
        require_once __DIR__ . '/helpers.php';
    }

    private static function load_configuration(): void
    {
        config::load(self::$base_path . '/config');
    }

    private static function start_session(): void
    {
        if (php_sapi_name() === 'cli') {
            return;
        }

        \MUCRM\engine\support\session::start();
    }

    private static function boot_engine(): void
    {
        if (class_exists(\MUCRM\engine\foundation\autoload_runtime::class)) {
            \MUCRM\engine\foundation\autoload_runtime::boot_engine_only(self::$base_path);

            return;
        }

        container::factory('router', static fn () => new \MUCRM\engine\http\web\router());
        container::factory('flag', static fn () => new \MUCRM\engine\support\flag());
    }

    private static function discover_routes(): void
    {
        $cached = class_exists(\MUCRM\engine\foundation\autoload_runtime::class)
            && \MUCRM\engine\foundation\autoload_runtime::load_cached_routes(self::$base_path);

        if (!$cached) {
            foreach (\MUCRM\engine\foundation\autoload_runtime::discover_route_files(self::$base_path) as $routesFile) {
                require $routesFile;
            }
        }
    }
}
