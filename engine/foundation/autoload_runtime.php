<?php

namespace MUCRM\engine\foundation;

use Exception;
use MUCRM\engine\database\connection;
use MUCRM\engine\eloquent\{container, model};
use MUCRM\engine\http\http;
use MUCRM\engine\providers\service_provider;
use MUCRM\engine\router\router;
use MUCRM\engine\support\config\config;
use MUCRM\engine\support\{log, session, session_provider};
use MUCRM\engine\template\view;

class autoload_runtime
{
    private static string $basePath;

    private static string $configurationPath;

    /**
     * Inicializa o ecossistema MUCRM, preparando ambiente, configurações e serviços principais.
     *
     * @param string $basePath Caminho raiz da aplicação (__DIR__)
     * @return void
     */
    public static function boot_engine_only(string $basePath): void
    {
        self::$basePath = rtrim(str_replace('\\', '/', $basePath), '/');
        self::$configurationPath = self::$basePath . '/storage/framework/cache/session_meta_data.cache';

        if (!defined('MUCRM_BASE_PATH')) {
            define('MUCRM_BASE_PATH', self::$basePath);
        }

        if (!defined('MUCRM_APP_PATH')) {
            define('MUCRM_APP_PATH', self::$basePath . '/app');
        }

        self::register_facades();
        self::load_configurations();
        self::establish_runtime_context();

        if (php_sapi_name() !== 'cli') {
            session::start();
        }

        self::register_core();
    }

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

        $hiddenName = 'session_meta_data.cache';

        self::$configurationPath = self::$basePath . '/storage/framework/cache/' . $hiddenName;

        self::register_facades();

        self::load_helpers();

        self::load_configurations();

        self::establish_runtime_context();

        if (php_sapi_name() !== 'cli') {
            session::start();
        }

        self::register_core();

        self::load_routes_and_plugins();
    }

    /**
     * Carrega as funções globais de auxílio (helpers).
     *
     * @return void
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
     * Estabelece o contexto interno da aplicação e gerencia as permissões locais.
     *
     * @return void
     */
    private static function establish_runtime_context(): void
    {
        $masterKey = config('system.license.master_key');

        if (!is_string($masterKey) || $masterKey === '') {
            $masterKey = config::get('system.license.master_key');
        }

        if (!is_string($masterKey) || $masterKey === '') {
            self::halt(
                'Licença não configurada',
                'Defina system.license.master_key em config/system.php.'
            );
        }

        if (($_GET['mucrm_action'] ?? '') === 'sync_license') {

            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);

                exit(json_encode(['status' => 'error', 'message' => 'Method Not Allowed. Use POST.']));
            }

            $headers = function_exists('getallheaders') ? getallheaders() : [];
            $token   = $headers['X-Engine-Token'] ?? $headers['x-engine-token'] ?? $headers['Authorization'] ?? $headers['authorization'] ?? null;

            if (is_string($token) && str_starts_with($token, 'Bearer ')) {
                $token = substr($token, 7);
            }

            $token     = is_string($token) ? $token : '';
            $masterKey = is_string($masterKey) ? $masterKey : '';

            if ($masterKey !== '' && hash_equals($masterKey, $token)) {
                if (file_exists(self::$configurationPath)) {
                    @unlink(self::$configurationPath);
                }

                exit(json_encode([
                    'status'  => 'success',
                    'message' => 'Engine license synchronized and cache purged.',
                ]));
            }

            http_response_code(403);

            exit(json_encode(['status' => 'error', 'message' => 'Invalid authorization token.']));
        }

        $shouldUpdate = !file_exists(self::$configurationPath);

        if (!$shouldUpdate) {
            try {
                $current = session_provider::validate(self::$configurationPath);
                config::set('license', $current);
                \MUCRM\engine\core\config::set('license', $current);

                $expireDate = $current['expires'] ?? 'now';
                $savedToken = $current['token_api'] ?? '';

                $expiresTs     = is_string($expireDate) ? strtotime($expireDate) : false;
                $isExpired     = ($expireDate !== 'lifetime' && $expiresTs !== false && time() > $expiresTs);
                $tokenMismatch = !hash_equals((string) $masterKey, (string) $savedToken);

                if ($isExpired || $tokenMismatch) {
                    $shouldUpdate = true;
                }
            } catch (Exception $e) {
                // Domínio/autorização: reconsultar o endpoint não resolve — evita loop infinito
                if ((int) $e->getCode() === 403 || str_contains(strtolower($e->getMessage()), 'domínio')) {
                    self::halt('Licença inválida', $e->getMessage());
                }

                $shouldUpdate = true;
            }
        }

        if ($shouldUpdate) {
            self::synchronize_core_environment($masterKey);
        }
    }

    /**
     * Sincroniza o ecossistema interno com o barramento do Core.
     *
     * @param string $masterKey Chave de validação do barramento.
     * @return void
     */
    private static function synchronize_core_environment(string $masterKey): void
    {
        try {
            $cleanDomain = \MUCRM\engine\support\url_manager::get_domain();

            $response = Http::with_headers([
                'Authorization' => 'Bearer ' . $masterKey,
                'Accept'        => 'application/json',
            ])->post("https://mucrm.com.br/webhooks/license", ['domain' => $cleanDomain ?? 'localhost',]);

            if ($response->failed() || $response->json('status') === 'error') {
                self::halt(
                    "Assinatura Inválida",
                    $response->json('message') ?? "Sua licença não pôde ser validada. Verifique seu painel."
                );
            }

            $apiData = $response->json();

            $apiData['token_api'] = $masterKey;

            if (time() > strtotime($apiData['expires'])) {
                self::halt("Assinatura Expirada", "Sua licença venceu. Renove no painel.");
            }

            $newKey = session_provider::generate($apiData);
            @mkdir(dirname(self::$configurationPath), 0755, true);
            $written = @file_put_contents(self::$configurationPath, $newKey);

            if ($written === false) {
                self::halt(
                    'Falha de Licença',
                    'Não foi possível validar sua assinatura. Contate o suporte MUCRM.'
                );
            }

            config::set('license', $apiData);
            \MUCRM\engine\core\config::set('license', $apiData);
        } catch (Exception $e) {
            self::halt("Falha de Conexão", "Não foi possível validar sua licença com o servidor MUCRM.");
        }
    }

    /**
     * Carrega as configurações do framework na memória ou recupera do cache.
     *
     * Suporta arquivos em subpastas (ex: bootstrap/config/api/auth.php → api.auth.*).
     * Em produção, prioriza storage/framework/cache/config.php quando existir.
     *
     * @return void
     */
    private static function load_configurations(): void
    {
        $cacheFile  = self::$basePath . '/storage/framework/cache/config.php';
        $configPath = self::$basePath . '/config';

        // Lê o cache compilado sem depender de config() (evita chicken-and-egg)
        if (file_exists($cacheFile)) {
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
     *
     * @return void
     */
    private static function register_core(): void
    {
        model::boot_config();

        // system.timezone (novo) ou system.timestamp (chave usada pelos projetos existentes).
        date_default_timezone_set(config("system.timezone") ?: config("system.timestamp") ?: 'UTC');

        $baseUrl = \MUCRM\engine\support\url_manager::get_base_url();

        container::set('db', connection::get_instance());
        container::set('router', new router($baseUrl));

        self::register_providers([
            \MUCRM\engine\providers\auth_service_provider::class,
        ]);
    }

    /**
     * Registra e inicializa os Service Providers da Engine.
     *
     * @param array<class-string<service_provider>> $providers
     * @return void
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
     *
     * @return void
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
     *
     * @return void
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
     * Carrega rotas do cache compilado quando o ambiente é produção.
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
     * Remove os caches compilados de produção.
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

        if (!is_dir($cacheDir) && !mkdir($cacheDir, 0755, true) && !is_dir($cacheDir)) {
            throw new \RuntimeException("Não foi possível criar o diretório de cache [{$cacheDir}].");
        }

        return $cacheDir;
    }

    /**
     * Registra os manipuladores globais de erros e exceções da aplicação.
     *
     * @return void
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

            if (php_sapi_name() === 'cli' || defined('STDIN')) {
                echo "\n\e[41m MUCRM FATAL EXCEPTION \e[0m\n";
                echo "Mensagem: " . $exception->getMessage() . "\n";
                echo "Arquivo: " . $exception->getFile() . " na linha " . $exception->getLine() . "\n";
                echo "Trace:\n" . $exception->getTraceAsString() . "\n";

                exit(1);
            }

            if (!headers_sent()) {
                http_response_code(500);
            }

            log::error('Fatal Exception', [
                'message' => $exception->getMessage(),
                'file'    => $exception->getFile(),
                'line'    => $exception->getLine(),
                'trace'   => $exception->getTraceAsString(),
            ]);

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

                if (php_sapi_name() === 'cli' || defined('STDIN')) {
                    echo "\n\e[41m MUCRM FATAL SHUTDOWN \e[0m\n";
                    echo "Mensagem: " . $error['message'] . "\n";
                    echo "Arquivo: " . $error['file'] . " na linha " . $error['line'] . "\n";

                    exit(1);
                }

                if (!headers_sent()) {
                    http_response_code(500);
                }

                log::error('Fatal Shutdown Error', [
                    'type'    => $error['type'],
                    'message' => $error['message'],
                    'file'    => $error['file'],
                    'line'    => $error['line'],
                ]);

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
     * Interrompe totalmente a execução da aplicação exibindo um erro interno.
     *
     * @param string $title Título do erro a ser exibido.
     * @param string $message Mensagem detalhada do erro.
     * @return void
     */
    private static function halt(string $title, string $message): void
    {
        if (ob_get_level() > 0) {
            ob_end_clean();
        }
        @unlink(self::$configurationPath);

        // View interna do engine (app/engine ou vendor/).
        $file = dirname(__DIR__) . '/interval/views/license.mucrm.php';

        die(view::render($file, ['title' => $title, 'message' => $message]));
    }

    /**
     * Compila os caches de configuração e roteamento em arquivos estáticos PHP para eficiência em produção.
     */
    public static function compile_cache(?string $basePath = null): void
    {
        $basePath = self::resolve_base_path($basePath);
        $cacheDir = self::ensure_cache_directory($basePath);

        config::load($basePath . '/config');

        file_put_contents(
            $cacheDir . '/config.php',
            '<?php return ' . var_export(config::all(), true) . ';'
        );

        $routeFiles = self::discover_route_files($basePath);

        file_put_contents(
            $cacheDir . '/routes.php',
            '<?php return ' . var_export($routeFiles, true) . ';'
        );
    }
}
