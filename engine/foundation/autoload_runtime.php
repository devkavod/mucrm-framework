<?php

namespace MUCRM\engine\foundation;

use Exception;
use MUCRM\engine\database\connection;
use MUCRM\engine\eloquent\{container, model};
use MUCRM\engine\providers\service_provider;
use MUCRM\engine\router\router;
use MUCRM\engine\support\config\config;
use MUCRM\engine\support\{exception_reporter, session};

/**
 * Starts the framework: config, session, database connection, router, providers, facades
 * and routes. It also creates and deletes the production cache.
 *
 * - boot_engine_only(): used by kernel::boot(), which loads helpers, error handling, and routes itself.
 * - boot():             full startup, used by the CLI and the installer.
 *
 * In production (system.environment = production), config and the route file list
 * come from storage/framework/cache, built by compile_cache() (php mucrm cache:compile).
 */
class autoload_runtime
{
    /** Key of the config cache with the names of the files left out of it (they have closures). */
    private const SKIPPED_FILES = '__skipped';

    private static string $basePath;

    /**
     * Starts the engine without helpers, error handling, or routes (the kernel does those):
     * facades, config, session (outside the CLI), and core services.
     *
     * @param string $basePath Project root.
     */
    public static function boot_engine_only(string $basePath): void
    {
        self::$basePath = rtrim(str_replace('\\', '/', $basePath), '/');

        if (!defined('MUCRM_BASE_PATH')) {
            define('MUCRM_BASE_PATH', self::$basePath);
        }

        if (!defined('MUCRM_APP_PATH')) {
            define('MUCRM_APP_PATH', self::$basePath . '/app');
        }

        self::register_facades();
        self::load_configurations();

        if (php_sapi_name() !== 'cli') {
            session::start();
        }

        self::register_core();
    }

    /**
     * Full startup: error handling, facades, helpers, config, session (outside
     * the CLI), core services, and routes.
     *
     * @param string $basePath Project root.
     */
    public static function boot(string $basePath): void
    {
        self::$basePath = rtrim(str_replace('\\', '/', $basePath), '/');

        if (!defined('MUCRM_BASE_PATH')) {
            define('MUCRM_BASE_PATH', self::$basePath);
        }

        if (!defined('MUCRM_APP_PATH')) {
            define('MUCRM_APP_PATH', self::$basePath . '/app');
        }

        self::register_error_handler();

        self::register_facades();

        self::load_helpers();

        self::load_configurations();

        if (php_sapi_name() !== 'cli') {
            session::start();
        }

        self::register_core();

        self::load_routes_and_plugins();
    }

    /**
     * Loads the global helper functions.
     */
    private static function load_helpers(): void
    {
        // Path based on this file: works with the engine in app/engine and in vendor/ (Composer).
        $helperFile = dirname(__DIR__) . '/core/helpers.php';

        if (file_exists($helperFile)) {
            require_once $helperFile;
        }
    }

    /**
     * Loads framework config into memory, or reads it from the cache.
     *
     * Supports files in subfolders (e.g. config/api/auth.php → api.auth.*).
     * In production, prefers storage/framework/cache/config.php when it exists.
     */
    private static function load_configurations(): void
    {
        $cacheFile  = self::$basePath . '/storage/framework/cache/config.php';
        $configPath = self::$basePath . '/config';

        // Read the cache file directly: config() still has nothing loaded at this point.
        // Never in tests: the cache has the .env database, and tests use .env.testing.
        if (file_exists($cacheFile) && !\MUCRM\engine\support\env::testing()) {
            $cachedConfigs = require $cacheFile;

            if (
                is_array($cachedConfigs)
                && ($cachedConfigs['system']['environment'] ?? null) === 'production'
            ) {
                // Files with a closure are not in the cache: read them from config/.
                // A cache without this list: read all of them.
                $skipped = $cachedConfigs[self::SKIPPED_FILES] ?? null;
                unset($cachedConfigs[self::SKIPPED_FILES]);

                if ($skipped !== []) {
                    config::load($configPath, $skipped);
                    \MUCRM\engine\core\config::load($configPath, $skipped);
                }

                foreach ($cachedConfigs as $name => $values) {
                    config::set($name, $values);
                    // The config() helper reads engine\core\config: put the same values there.
                    \MUCRM\engine\core\config::set($name, $values);
                }

                return;
            }
        }

        config::load($configPath);
        // Loads the same files for the config() helper.
        \MUCRM\engine\core\config::load($configPath);
    }

    /**
     * Registers the core services and applies the time zone.
     */
    private static function register_core(): void
    {
        model::boot_config();

        // The time zone can come from system.timezone or from system.timestamp.
        date_default_timezone_set(config("system.timezone") ?: config("system.timestamp") ?: 'UTC');

        $baseUrl = \MUCRM\engine\support\url_manager::get_base_url();

        // The connection opens on first database use: pages that never query
        // (or the Welcome page of a new project) still work when the database is down.
        container::factory('db', static fn () => connection::get_instance());
        container::set('router', new router($baseUrl));
        container::factory('flag', static fn () => new \MUCRM\engine\support\flag());
        // app('flag') reads the other container: both give the same object.
        \MUCRM\engine\core\container::factory('flag', static fn () => container::get('flag'));

        self::register_providers([
            \MUCRM\engine\providers\auth_service_provider::class,
        ]);
    }

    /**
     * Creates the framework's service providers and starts them.
     *
     * @param array<class-string<service_provider>> $providers
     */
    private static function register_providers(array $providers): void
    {
        $instances = [];

        foreach ($providers as $providerClass) {
            if (!is_subclass_of($providerClass, service_provider::class)) {
                throw new Exception("Provider inválido: {$providerClass}");
            }

            /** @var service_provider $provider */
            $provider = new $providerClass();
            $provider->register();
            $instances[] = $provider;
        }

        foreach ($instances as $provider) {
            $provider->boot();
        }
    }

    /**
     * Creates the short class names the app uses without namespace (facades).
     */
    private static function register_facades(): void
    {
        class_alias(\MUCRM\engine\support\facades\db::class, 'DB');
        class_alias(config::class, 'config');
        class_alias(\MUCRM\engine\support\facades\cache::class, 'Cache');
        class_alias(\MUCRM\engine\support\facades\crypt::class, 'Crypt');
    }

    /**
     * Loads the routes of the application and of its modules.
     */
    private static function load_routes_and_plugins(): void
    {
        if (self::load_cached_routes(self::$basePath)) {
            return;
        }

        foreach (self::discover_route_files(self::$basePath) as $file) {
            require_once $file;
        }
    }

    /**
     * Loads the routes listed in the compiled cache (production only).
     *
     * @return bool false when there is no cache, when it is old (a listed file no longer
     *              exists), or when the environment is not production.
     */
    public static function load_cached_routes(string $basePath): bool
    {
        $cacheFile = rtrim($basePath, '/') . '/storage/framework/cache/routes.php';

        if (!is_file($cacheFile) || config('system.environment') !== 'production') {
            return false;
        }

        $routeFiles = require $cacheFile;

        if (!is_array($routeFiles)) {
            return false;
        }

        // The cache was made in another folder (a copied project): look for the files again.
        foreach ($routeFiles as $file) {
            if (!is_string($file) || !is_file($file)) {
                return false;
            }
        }

        foreach ($routeFiles as $file) {
            require_once $file;
        }

        return true;
    }

    /**
     * Route files: routes/*.php and app/modules/{module}/routes*.php.
     *
     * @return list<string>
     */
    public static function discover_route_files(string $basePath): array
    {
        $basePath   = rtrim(str_replace('\\', '/', $basePath), '/');
        $routeFiles = [];

        $routesPath = $basePath . '/routes';

        if (is_dir($routesPath)) {
            foreach (glob($routesPath . '/*.php') ?: [] as $file) {
                $routeFiles[] = str_replace('\\', '/', $file);
            }
        }

        $modulesPath = $basePath . '/app/modules';

        if (is_dir($modulesPath)) {
            foreach (scandir($modulesPath) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }

                $moduleDir = $modulesPath . '/' . $entry;

                if (!is_dir($moduleDir)) {
                    continue;
                }

                foreach (glob($moduleDir . '/routes*.php') ?: [] as $routesFile) {
                    $routeFiles[] = str_replace('\\', '/', $routesFile);
                }
            }
        }

        return array_values(array_unique($routeFiles));
    }

    /**
     * Removes the compiled production caches (routes.php and config.php).
     *
     * @param string|null $basePath Project root; default: MUCRM_BASE_PATH.
     */
    public static function clear_production_cache(?string $basePath = null): void
    {
        $basePath = self::resolve_base_path($basePath);
        $cacheDir = $basePath . '/storage/framework/cache';

        foreach (['routes.php', 'config.php'] as $file) {
            $path = $cacheDir . '/' . $file;

            if (is_file($path)) {
                @unlink($path);
            }
        }
    }

    /** Is there a closure in the value, or in any array inside it? */
    private static function has_closure(mixed $value): bool
    {
        if ($value instanceof \Closure) {
            return true;
        }

        if (is_array($value)) {
            foreach ($value as $item) {
                if (self::has_closure($item)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function resolve_base_path(?string $basePath = null): string
    {
        if ($basePath !== null && $basePath !== '') {
            return rtrim(str_replace('\\', '/', $basePath), '/');
        }

        if (defined('MUCRM_BASE_PATH') && MUCRM_BASE_PATH !== '') {
            return rtrim(str_replace('\\', '/', MUCRM_BASE_PATH), '/');
        }

        throw new \RuntimeException('Base path não definido para compilar o cache de produção.');
    }

    private static function ensure_cache_directory(string $basePath): string
    {
        $cacheDir = $basePath . '/storage/framework/cache';

        if (!is_dir($cacheDir) && !mkdir($cacheDir, 0775, true) && !is_dir($cacheDir)) {
            throw new \RuntimeException("Não foi possível criar o diretório de cache [{$cacheDir}].");
        }

        return $cacheDir;
    }

    /**
     * Defines what happens with errors and exceptions that nobody caught.
     */
    private static function register_error_handler(): void
    {
        set_error_handler(function ($severity, $message, $file, $line) {
            if (!(error_reporting() & $severity)) {
                return;
            }

            throw new \ErrorException($message, 0, $severity, $file, $line);
        });

        set_exception_handler(function (\Throwable $exception) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }

            $on_cli = php_sapi_name() === 'cli' || defined('STDIN');

            // Write to the log and send to report_to (the HTTP kernel already did it for its requests).
            // On the site, a record that does not exist is a 404, not a failure.
            if ($on_cli || !$exception instanceof \MUCRM\engine\eloquent\model_not_found_exception) {
                exception_reporter::report($exception);
            }

            if ($on_cli) {
                echo "\n\e[41m MUCRM FATAL EXCEPTION \e[0m\n";
                echo "Mensagem: " . $exception->getMessage() . "\n";
                echo "Arquivo: " . $exception->getFile() . " na linha " . $exception->getLine() . "\n";
                echo "Trace:\n" . $exception->getTraceAsString() . "\n";

                exit(1);
            }

            \MUCRM\engine\http\error_response::send_exception($exception);

            exit;
        });

        register_shutdown_function(function () {
            $error = error_get_last();

            if ($error !== null && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR])) {
                while (ob_get_level() > 0) {
                    ob_end_clean();
                }

                // A fatal error has no exception object: build one for the report.
                exception_reporter::report(new \ErrorException(
                    (string) $error['message'],
                    0,
                    (int) $error['type'],
                    (string) $error['file'],
                    (int) $error['line']
                ));

                if (php_sapi_name() === 'cli' || defined('STDIN')) {
                    echo "\n\e[41m MUCRM FATAL SHUTDOWN \e[0m\n";
                    echo "Mensagem: " . $error['message'] . "\n";
                    echo "Arquivo: " . $error['file'] . " na linha " . $error['line'] . "\n";

                    exit(1);
                }

                \MUCRM\engine\http\error_response::send(500, [
                    'message' => $error['message'],
                    'file'    => $error['file'],
                    'line'    => $error['line'],
                    'trace'   => 'Stack trace not available for fatal errors.',
                ]);

                exit(1);
            }
        });
    }

    /**
     * Writes storage/framework/cache/config.php (settings) and routes.php (the
     * route file list), used when system.environment is production.
     *
     * @param string|null $basePath Project root; default: MUCRM_BASE_PATH.
     */
    public static function compile_cache(?string $basePath = null): void
    {
        $basePath = self::resolve_base_path($basePath);
        $cacheDir = self::ensure_cache_directory($basePath);

        config::load($basePath . '/config');

        // A file with fn () => ... (e.g. 'shared' in config/inertia.php) cannot go in
        // the cache: it is left out and keeps being read from config/ on each request.
        $cacheable = array_filter(config::all(), static fn ($values): bool => !self::has_closure($values));
        $skipped   = array_map('strval', array_keys(array_diff_key(config::all(), $cacheable)));

        self::write_cache_file($cacheDir . '/config.php', $cacheable + [self::SKIPPED_FILES => $skipped]);
        self::write_cache_file($cacheDir . '/routes.php', self::discover_route_files($basePath));
    }

    /**
     * Writes to a temporary file and then renames it, so a visit during a deploy reads the old
     * cache or the new one, never half a file.
     *
     * @param array<array-key, mixed> $values
     */
    private static function write_cache_file(string $path, array $values): void
    {
        $temporary = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $content   = '<?php return ' . var_export($values, true) . ';';

        if (@file_put_contents($temporary, $content) !== strlen($content)) {
            @unlink($temporary);

            throw new \RuntimeException("Não foi possível gravar o cache [{$path}].");
        }

        // Windows refuses the rename while another process is reading the file: try again.
        for ($attempt = 1; !@rename($temporary, $path); $attempt++) {
            if ($attempt === 20) {
                @unlink($temporary);

                throw new \RuntimeException("Não foi possível gravar o cache [{$path}].");
            }

            usleep(50_000);
        }

        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($path, true);
        }
    }
}
