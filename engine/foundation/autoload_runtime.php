<?php

namespace MUCRM\engine\foundation;

use Exception;
use MUCRM\engine\database\connection;
use MUCRM\engine\eloquent\{container, model};
use MUCRM\engine\providers\service_provider;
use MUCRM\engine\router\router;
use MUCRM\engine\support\config\config;
use MUCRM\engine\support\{exception_reporter, session};
use MUCRM\engine\template\view;

/**
 * Inicialização do engine: configurações, sessão, conexão, router, providers,
 * facades e rotas; também gera e limpa o cache de produção.
 *
 * - boot_engine_only(): usada por kernel::boot(), que cuida de helpers, erros e rotas.
 * - boot():             inicialização completa, usada pelo CLI e pelo instalador.
 *
 * Em produção (system.environment = production), configurações e lista de arquivos
 * de rotas vêm de storage/framework/cache, gerado por compile_cache() (php mucrm cache:compile).
 */
class autoload_runtime
{
    private static string $basePath;

    /**
     * Inicializa o engine sem helpers, tratamento de erros nem rotas (o kernel cuida deles):
     * facades, configurações, sessão (fora do CLI) e serviços principais.
     *
     * @param string $basePath Raiz do projeto.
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
     * Inicialização completa: tratamento de erros, facades, helpers, configurações,
     * sessão (fora do CLI), serviços principais e rotas.
     *
     * @param string $basePath Raiz do projeto.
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
     * Carrega as funções globais de auxílio (helpers).
     */
    private static function load_helpers(): void
    {
        // Relativo ao próprio engine: funciona em app/engine (pasta) e em vendor/ (Composer).
        $helperFile = dirname(__DIR__) . '/core/helpers.php';

        if (file_exists($helperFile)) {
            require_once $helperFile;
        }
    }

    /**
     * Carrega as configurações do framework na memória ou recupera do cache.
     *
     * Suporta arquivos em subpastas (ex: config/api/auth.php → api.auth.*).
     * Em produção, prioriza storage/framework/cache/config.php quando existir.
     */
    private static function load_configurations(): void
    {
        $cacheFile  = self::$basePath . '/storage/framework/cache/config.php';
        $configPath = self::$basePath . '/config';

        // Lê o cache compilado sem depender de config() (evita chicken-and-egg). Nos
        // testes, nunca: o cache tem o banco do .env, e o teste usa o do .env.testing.
        if (file_exists($cacheFile) && !\MUCRM\engine\support\env::testing()) {
            $cachedConfigs = require $cacheFile;

            if (
                is_array($cachedConfigs)
                && ($cachedConfigs['system']['environment'] ?? null) === 'production'
            ) {
                foreach ($cachedConfigs as $name => $values) {
                    config::set($name, $values);
                    // helper config() usa engine\core\config — precisa estar espelhado
                    \MUCRM\engine\core\config::set($name, $values);
                }

                return;
            }
        }

        config::load($configPath);
        // Mantém mucrm_config (helper config()) sincronizado com support\config
        \MUCRM\engine\core\config::load($configPath);
    }

    /**
     * Registra os componentes principais, configurações padrão e singletons no container.
     */
    private static function register_core(): void
    {
        model::boot_config();

        // system.timezone (novo) ou system.timestamp (chave usada pelos projetos existentes).
        date_default_timezone_set(config("system.timezone") ?: config("system.timestamp") ?: 'UTC');

        $baseUrl = \MUCRM\engine\support\url_manager::get_base_url();

        // A conexão só abre no primeiro uso do banco: páginas que não consultam o banco
        // (ou o Welcome de um projeto novo) funcionam mesmo com o banco fora do ar.
        container::factory('db', static fn () => connection::get_instance());
        container::set('router', new router($baseUrl));
        container::factory('flag', static fn () => new \MUCRM\engine\support\flag());

        self::register_providers([
            \MUCRM\engine\providers\auth_service_provider::class,
        ]);
    }

    /**
     * Registra e inicializa os Service Providers da Engine.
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
     * Registra os aliases globais da aplicação (facades).
     */
    private static function register_facades(): void
    {
        class_alias(\MUCRM\engine\support\facades\db::class, 'DB');
        class_alias(config::class, 'config');
        class_alias(\MUCRM\engine\support\facades\cache::class, 'Cache');
        class_alias(\MUCRM\engine\support\facades\crypt::class, 'Crypt');
    }

    /**
     * Inclui as rotas da aplicação e as rotas dos plugins carregados.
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
     * Carrega as rotas listadas no cache compilado (somente em produção).
     *
     * @return bool false quando não há cache ou o ambiente não é produção.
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

        foreach ($routeFiles as $file) {
            if (is_string($file) && is_file($file)) {
                require_once $file;
            }
        }

        return true;
    }

    /**
     * Arquivos de rotas: routes/*.php e app/modules/{módulo}/routes*.php.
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
     * Remove os caches compilados de produção (routes.php e config.php).
     *
     * @param string|null $basePath Raiz do projeto; padrão: MUCRM_BASE_PATH.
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

    /** O valor (ou algo dentro dele) é uma closure. */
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
     * Registra os manipuladores globais de erros e exceções da aplicação.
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

            // Log com stack trace e report_to (o kernel HTTP já relatou com o request_id; não repete).
            exception_reporter::report($exception);

            if (php_sapi_name() === 'cli' || defined('STDIN')) {
                echo "\n\e[41m MUCRM FATAL EXCEPTION \e[0m\n";
                echo "Mensagem: " . $exception->getMessage() . "\n";
                echo "Arquivo: " . $exception->getFile() . " na linha " . $exception->getLine() . "\n";
                echo "Trace:\n" . $exception->getTraceAsString() . "\n";

                exit(1);
            }

            if (!headers_sent()) {
                \MUCRM\engine\http\status::send(500);
            }

            echo view::render_error('500', [
                'message' => $exception->getMessage(),
                'file'    => $exception->getFile(),
                'line'    => $exception->getLine(),
                'trace'   => $exception->getTraceAsString(),
            ]);

            exit;
        });

        register_shutdown_function(function () {
            $error = error_get_last();

            if ($error !== null && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR])) {
                while (ob_get_level() > 0) {
                    ob_end_clean();
                }

                // Erro fatal não tem objeto de exceção: monta um para o relato.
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

                if (!headers_sent()) {
                    \MUCRM\engine\http\status::send(500);
                }

                echo view::render_error('500', [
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
     * Gera storage/framework/cache/config.php (configurações) e routes.php (lista de
     * arquivos de rotas), usados quando system.environment é production.
     *
     * @param string|null $basePath Raiz do projeto; padrão: MUCRM_BASE_PATH.
     */
    public static function compile_cache(?string $basePath = null): void
    {
        $basePath = self::resolve_base_path($basePath);
        $cacheDir = self::ensure_cache_directory($basePath);

        config::load($basePath . '/config');

        // Um arquivo com fn () => ... (ex.: 'shared' do config/inertia.php) não cabe no
        // cache: fica de fora e continua sendo lido de config/ a cada requisição.
        $cacheable = array_filter(config::all(), static fn ($values): bool => !self::has_closure($values));

        file_put_contents(
            $cacheDir . '/config.php',
            '<?php return ' . var_export($cacheable, true) . ';'
        );

        $routeFiles = self::discover_route_files($basePath);

        file_put_contents(
            $cacheDir . '/routes.php',
            '<?php return ' . var_export($routeFiles, true) . ';'
        );
    }
}
