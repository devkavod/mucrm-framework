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

        $root = \MUCRM\engine\telemetry\tracer::start('http.request', [
            'http.method' => (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            'http.target' => (string) ($_SERVER['REQUEST_URI'] ?? '/'),
        ]);

        try {
            // 404 e páginas de erro também passam pelos cabeçalhos (sem middleware de rota).
            \MUCRM\engine\http\security_headers::register();

            if (\MUCRM\engine\foundation\maintenance::intercept()) {
                exit;
            }

            $router = class_exists(\MUCRM\engine\eloquent\container::class)
                ? \MUCRM\engine\eloquent\container::get('router')
                : container::get('router');

            if (!method_exists($router, 'dispatch')) {
                throw new \RuntimeException('router não registrado no container.');
            }

            // GET /up: o site e o banco estão no ar? (para o monitor de uptime e o deploy)
            if (\MUCRM\engine\foundation\health::intercept($router)) {
                exit;
            }

            if (!$router->dispatch()) {
                $errorCode = method_exists($router, 'get_error') ? ($router->get_error() ?? 404) : 404;

                self::flush_output_buffers();

                \MUCRM\engine\http\status::send($errorCode);
                echo view::render_error($errorCode, ['error' => $errorCode]);

                exit;
            }

            exit;
        } finally {
            \MUCRM\engine\telemetry\tracer::end($root);
            \MUCRM\engine\support\request_context::end();
        }
    }

    /**
     * Descarta todos os buffers de saída abertos (antes de páginas de erro).
     */
    public static function flush_output_buffers(): void
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
    }

    private static function register_error_handler(): void
    {
        if (php_sapi_name() === 'cli') {
            return;
        }

        set_exception_handler(static function (\Throwable $e): void {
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
