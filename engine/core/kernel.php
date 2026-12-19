<?php

namespace MUCRM\engine\core;

use MUCRM\engine\foundation\asset_server;
use MUCRM\engine\template\{theme_preview, view};

/**
 * Entry point of the web application.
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

    /** Request running inside PHPUnit (testing\test_case): terminate() throws instead of calling exit. */
    private static bool $in_process = false;

    /** Output buffers below this level are not the kernel's (in tests, they belong to PHPUnit). */
    private static int $output_floor = 0;

    /**
     * Request in progress, so the root span is closed and metrics are written once
     * (terminate, error, or shutdown, whichever comes first).
     *
     * @var array{start: int|float, method: string, root: ?\MUCRM\engine\telemetry\span, router: ?object, route: ?string}|null
     */
    private static ?array $request = null;

    /**
     * Middleware for every route, run before the route's own middleware.
     *
     *   // bootstrap/app.php
     *   kernel::middleware([handle_inertia_requests::class]);
     *
     * @param list<string> $middleware Classes or aliases.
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
     * Boots the application: defines MUCRM_BASE_PATH and MUCRM_APP_PATH, registers the
     * 500 error page, loads helpers and config, starts the session, boots the engine
     * (autoload_runtime::boot_engine_only), and loads routes.
     *
     * @param string $base_path Project root.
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

        // Theme and module CSS/JS/images: served before session, config, and routes.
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
        // After boot_engine: it reloads configuration.
        theme_preview::apply();
        self::discover_routes();

        // CSP, HSTS, and frame-ancestors on every HTML response (the app does not register them).
        self::middleware([
            \MUCRM\engine\http\middleware\security_headers::class,
            \MUCRM\engine\http\middleware\idempotency::class,
        ]);
        \MUCRM\engine\http\security_headers::register();
    }

    /**
     * Absolute path inside the project root, with forward slashes.
     *
     * Before boot, the root comes from MUCRM_BASE_PATH, MUCRM_ROOT, or MUCRM_APP_PATH
     * (in that order) and, on the CLI, from the current directory when it contains app/ and themes/.
     *
     * @param string $path Path relative to the root (for example 'storage/logs').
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

        // Composer already defines MUCRM_APP_PATH; derive the site root from it.
        if ($base === '' && defined('MUCRM_APP_PATH') && MUCRM_APP_PATH !== '') {
            $base = rtrim(str_replace('\\', '/', dirname((string) MUCRM_APP_PATH)), '/');
            self::$base_path = $base;
        }

        // CLI/cron: last resort.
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
     * Dispatches the current request through the router and ends the script. If no route
     * matches, shows the matching error page (404 by default). In maintenance mode
     * (php mucrm down), responds 503 before the router. GET /up answers the health
     * route (foundation\health), unless the project defines its own /up.
     */
    public static function handle_request(): void
    {
        \MUCRM\engine\support\request_context::start();
        \MUCRM\engine\support\translator::boot_from_config();

        // If the caller sent a traceparent, continue that trace.
        \MUCRM\engine\telemetry\tracer::continue_from(
            is_string($_SERVER['HTTP_TRACEPARENT'] ?? null) ? $_SERVER['HTTP_TRACEPARENT'] : null
        );

        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

        $root = \MUCRM\engine\telemetry\tracer::start('http.request', [
            'http.method' => $method,
            'http.target' => (string) ($_SERVER['REQUEST_URI'] ?? '/'),
        ]);

        self::$request = ['start' => hrtime(true), 'method' => $method, 'root' => $root, 'router' => null, 'route' => null];

        // exit that skips terminate() (a handler that ends on its own): close on shutdown.
        if (!self::$in_process) {
            register_shutdown_function(static fn () => self::finish_request());
        }

        try {
            // 404 and error pages also get the headers (no route middleware).
            \MUCRM\engine\http\security_headers::register();

            // CORS from config/cors.php: preflight returns 204 here, with no router or middleware.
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

            // The router is created at boot; in tests, several requests share it.
            if (method_exists($router, 'prepare_request')) {
                $router->prepare_request();
            }

            // GET /up: are the site and the database up? (uptime monitor and deploy)
            if (\MUCRM\engine\foundation\health::intercept($router)) {
                self::$request['route'] = \MUCRM\engine\foundation\health::PATH;
                self::terminate();
            }

            // GET /metrics: Prometheus-format metrics (only when system.metrics.enabled).
            if (\MUCRM\engine\telemetry\metrics::intercept(
                $method,
                \MUCRM\engine\support\url_manager::request_path(),
                method_exists($router, 'get_routes') ? $router->get_routes() : []
            )) {
                self::$request['route'] = \MUCRM\engine\telemetry\metrics::PATH;
                self::terminate();
            }

            // Links from storage::temporary_url() on local disks (/_files/...).
            if (\MUCRM\engine\foundation\temporary_files::intercept()) {
                self::terminate();
            }

            // GET /_websocket: address and token for the page to receive notifications.
            if (\MUCRM\engine\websocket\endpoint::intercept()) {
                self::$request['route'] = \MUCRM\engine\websocket\endpoint::PATH;
                self::terminate();
            }

            // "Stay signed in": before the router, which checks the CSRF token first.
            \MUCRM\engine\auth\remember_login::resume();

            if (!$router->dispatch()) {
                $errorCode = method_exists($router, 'get_error') ? $router->get_error() : 404;

                // Middleware stopped the request and already responded (403 from signed, 429 from
                // throttle, JSON from verified): that response stands, with no error page.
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
            // Normal end of a test request: not an error.
            throw $finished;
        } catch (\Throwable $e) {
            // Report here, while request_id and the trace still exist; the global
            // handler shows the error page and does not report again.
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
     * Closes the request: records http_requests_total and http_request_duration_ms (when
     * metrics are on) and ends the root span. Only the first call counts.
     *
     * @param int|null $status Response status; null reads whatever was sent.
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
            // A metric that fails to write must not take down the response.
            \MUCRM\engine\support\log::warning('Métricas da requisição não gravadas: ' . $e->getMessage());
        }

        \MUCRM\engine\telemetry\tracer::end($request['root'], ['http.status_code' => $status]);
        \MUCRM\engine\telemetry\tracer::forget_remote();
    }

    /**
     * Route label for metrics: the declared pattern (/orders/{id}), so each id does not
     * create its own series. The label is "nenhuma" when nothing matched (404, CORS, maintenance).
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
     * Drops open output buffers (before error pages). In tests, PHPUnit's buffers stay:
     * only the request's buffers are dropped.
     */
    public static function flush_output_buffers(): void
    {
        while (ob_get_level() > self::$output_floor) {
            ob_end_clean();
        }

        // In tests, the floor buffer captures the response: only empty it.
        if (self::$in_process && self::$output_floor > 0 && ob_get_level() === self::$output_floor) {
            ob_clean();
        }
    }

    /**
     * Ends the request: exit on a real request; in tests, throws
     * http\response_finished so test_case can build the response.
     */
    public static function terminate(): never
    {
        // exit skips finally blocks: close the request first.
        self::finish_request();

        if (self::$in_process) {
            throw new \MUCRM\engine\http\response_finished();
        }

        exit;
    }

    /**
     * Turns PHPUnit in-process request mode on or off. Used by
     * testing\test_case: $outputFloor is the buffer level that already existed.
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
        // Relative to the engine itself: works in app/engine (folder) and in vendor/ (Composer).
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
