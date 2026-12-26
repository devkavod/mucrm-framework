<?php

namespace MUCRM\engine\foundation;

use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\core\kernel;
use MUCRM\engine\database\connection;
use MUCRM\engine\http\status;
use MUCRM\engine\queue\queue;
use MUCRM\engine\queue\reports_queue_stats;
use MUCRM\engine\schema\schema;
use MUCRM\engine\support\log;
use MUCRM\engine\support\url_manager;
use MUCRM\engine\websocket\websocket;

/**
 * Health route: GET /up, for the deploy panel, the load balancer, and uptime monitors.
 *
 *   200 {"status":"ok","database":"ok","cache":"ok","queue":"ok"}
 *   200 {"status":"degraded","database":"ok","queue":"alerta"}   delayed queue, disk almost full
 *   503 {"status":"down","database":"falhou","cache":"ok"}        something essential failed
 *
 * Built-in checks (config/system.php, 'health' => ['checks' => [...]]):
 *
 *   database  the database answers SELECT 1 (hidden when no database is configured)
 *   cache     with Redis cache: writes and reads a key (hidden for other drivers)
 *   queue     the queue answers; the oldest waiting job older than
 *             queue_max_delay_seconds (300) becomes "alerta" (does not take /up down)
 *   storage   writes and deletes a file under storage/
 *   disk      free space on the storage disk below disk_min_free_mb (500) becomes "alerta"
 *   websocket the websocket:serve process answers and is not near its limit; a problem is
 *             only an "alerta" (hidden when the WebSocket is off)
 *
 * Project checks in app/health.php (or health::register() at boot):
 *
 *   return [
 *       'erp' => fn () => http()->timeout(2)->get('https://erp.local/ping')->successful(),
 *       'nfe' => ['check' => fn () => nfe::online(), 'critical' => false],
 *   ];
 *
 * A check returns true or null (ok), false or a string (failed; the string is the reason),
 * or an array ['status' => 'ok'|'alerta'|'falhou', 'message' => ..., extra data].
 * An exception counts as failure. A critical check failing (the default) returns 503;
 * a non-critical failure, or a warning, returns 200 with status "degraded".
 *
 * GET /up?detail=1 shows the message, timing, and numbers for each check. It requires
 * the system.health.token (Authorization: Bearer, X-Health-Token, or ?token=);
 * with no token configured, the detail stays closed (401).
 *
 * In maintenance mode the response is the maintenance 503. If the project defines its
 * own GET /up, that route wins and this one does not answer. No session file is left behind.
 */
final class health
{
    public const PATH = '/up';

    public const OK     = 'ok';
    public const WARN   = 'alerta';
    public const FAIL   = 'falhou';
    public const SKIP   = 'ignorado';

    /** Checks used when config does not name any: the previous set, plus cache and queue. */
    public const DEFAULT_CHECKS = ['database', 'cache', 'queue'];

    public const BUILT_IN = ['database', 'cache', 'queue', 'storage', 'disk', 'websocket'];

    /** @var array<string, array{check: callable, critical: bool}> */
    private static array $registered = [];

    /** Result of the database check in this run: when it is down, the queue check does not try it again. */
    private static ?array $databaseThisRun = null;

    /**
     * Registers a check (at application boot). The same name replaces the previous one.
     *
     *   health::register('erp', fn () => erp::ping(), critical: false);
     */
    public static function register(string $name, callable $check, bool $critical = true): void
    {
        self::$registered[self::assert_name($name)] = ['check' => $check, 'critical' => $critical];
    }

    /** Forgets registered checks (tests). */
    public static function forget_registered(): void
    {
        self::$registered = [];
    }

    /**
     * Called by the kernel before the router. Answers /up and returns true; returns false
     * when the request is something else (or the project has its own /up route).
     */
    public static function intercept(object $router): bool
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $routes = method_exists($router, 'get_routes') ? $router->get_routes() : [];

        if (!self::handles($method, url_manager::request_path(), $routes)) {
            return false;
        }

        $detail = filter_var($_GET['detail'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if ($detail && !self::authorized($_SERVER, $_GET)) {
            [$code, $body] = [401, ['status' => 'unauthorized', 'message' => 'Token de saúde ausente ou inválido.']];
        } else {
            [$code, $body] = self::response($detail);
        }

        self::forget_new_session();
        kernel::flush_output_buffers();

        status::send($code);
        \MUCRM\engine\http\headers::set('Content-Type: application/json; charset=utf-8');
        \MUCRM\engine\http\headers::set('Cache-Control: no-store');

        if ($method !== 'HEAD') {
            echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return true;
    }

    /**
     * Is this GET (or HEAD) /up, and does the project have no route of its own for it?
     *
     * @param array<string, array<string, array<string, mixed>>> $routes The router's routes (get_routes()).
     */
    public static function handles(string $method, string $path, array $routes): bool
    {
        if (!in_array($method, ['GET', 'HEAD'], true) || $path !== self::PATH) {
            return false;
        }

        foreach ($routes['GET'] ?? [] as $route) {
            if (trim((string) ($route['uri'] ?? ''), '/') === trim(self::PATH, '/')) {
                return false;
            }
        }

        return true;
    }

    /**
     * Status code and response body. Without detail: the overall status and each check.
     * With detail: also 'checks', with message, timing, and numbers.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public static function response(bool $detail = false): array
    {
        $results = self::run();
        $overall = self::overall($results);
        $body    = ['status' => $overall];

        foreach ($results as $name => $result) {
            $body[$name] = $result['status'];
        }

        if ($detail) {
            $body['checks'] = $results;
        }

        return [$overall === 'down' ? 503 : 200, $body];
    }

    /**
     * Runs the checks. Ones that do not apply (no database configured, cache not on
     * Redis) are left out.
     *
     * @return array<string, array<string, mixed>> name => ['status', 'critical', 'ms', 'message'?, ...]
     */
    public static function run(): array
    {
        $results = [];

        self::$databaseThisRun = null;

        foreach (self::checks() as $name => $definition) {
            $start  = hrtime(true);
            $result = self::normalize(self::call($name, $definition['check']));

            if ($result['status'] === self::SKIP) {
                continue;
            }

            $result = ['status' => $result['status'], 'critical' => $definition['critical']]
                + array_diff_key($result, ['status' => true])
                + ['ms' => round((hrtime(true) - $start) / 1_000_000, 2)];

            if ($result['status'] === self::FAIL) {
                log::error("Saúde: a checagem [{$name}] falhou.", ['message' => $result['message'] ?? null]);
            }

            $results[$name] = $result;
        }

        self::$databaseThisRun = null;

        return $results;
    }

    /**
     * Active checks: built-ins chosen in config, then app/health.php, then ones
     * registered at boot (in that order; the same name, the last one wins).
     *
     * @return array<string, array{check: callable, critical: bool}>
     */
    public static function checks(): array
    {
        $checks = [];

        foreach (self::configured_built_ins() as $name) {
            $checks[$name] = ['check' => [self::class, 'check_' . $name], 'critical' => true];
        }

        foreach (self::app_checks() as $name => $definition) {
            $checks[$name] = $definition;
        }

        foreach (self::$registered as $name => $definition) {
            $checks[$name] = $definition;
        }

        return $checks;
    }

    /**
     * Does the database answer? Returns true, the error message, or null when the project uses no
     * database (system.database.default empty). The about command also uses it.
     */
    public static function database(): bool|string|null
    {
        if ((string) config('system.database.default') === '') {
            return null;
        }

        try {
            connection::pdo()->query('SELECT 1');

            return true;
        } catch (\Throwable $e) {
            // The connection wraps the database error in another one; the useful message is the one inside.
            return ($e->getPrevious() ?? $e)->getMessage();
        }
    }

    /**
     * Does the request carry the system.health.token? With no token configured, nobody gets through.
     *
     * @param array<string, mixed> $server
     * @param array<string, mixed> $query
     */
    public static function authorized(array $server, array $query): bool
    {
        $expected = (string) config('system.health.token', '');

        if ($expected === '') {
            return false;
        }

        $given = \MUCRM\engine\telemetry\metrics::given_token($server, $query);

        if ($given === '' && is_string($server['HTTP_X_HEALTH_TOKEN'] ?? null)) {
            $given = trim($server['HTTP_X_HEALTH_TOKEN']);
        }

        return $given !== '' && hash_equals($expected, $given);
    }

    // Built-in checks

    /** @return array<string, mixed>|bool|string|null */
    public static function check_database(): array|bool|string|null
    {
        $database = self::database();

        self::$databaseThisRun = [$database];

        if ($database === null) {
            return ['status' => self::SKIP];
        }

        return $database === true
            ? ['status' => self::OK, 'driver' => (string) config('system.database.default')]
            : $database;
    }

    /** With Redis cache: writes, reads, and deletes a key. */
    public static function check_cache(): array|bool|string
    {
        if (strtolower((string) config('system.cache.default')) !== 'redis') {
            return ['status' => self::SKIP];
        }

        $store = cache_manager::store('health');
        $value = bin2hex(random_bytes(8));

        $store->put('ping', $value, 1);
        $read = $store->get('ping');
        $store->forget('ping');

        return $read === $value ? ['status' => self::OK, 'driver' => 'redis'] : 'O Redis do cache não devolveu o que foi gravado.';
    }

    /** Does the queue answer, and how long has the oldest ready job been waiting? */
    public static function check_queue(): array|bool|string
    {
        $driver = strtolower((string) (config('system.queue.default') ?: 'database'));

        // No database, or no table: the project is not using the queue. A database
        // that is down already shows up on the database check.
        if ($driver === 'database' && !self::has_queue_table()) {
            return ['status' => self::SKIP];
        }

        $queue = queue::driver();

        if (!$queue instanceof reports_queue_stats) {
            return ['status' => self::SKIP];
        }

        $stats    = $queue->stats();
        $size     = array_sum(array_column($stats, 'size'));
        $oldest   = $stats === [] ? 0 : max(array_column($stats, 'oldest_age_seconds'));
        $maxDelay = (int) config('system.health.queue_max_delay_seconds', 300);

        $result = [
            'status'             => self::OK,
            'driver'             => $driver,
            'size'               => $size,
            'oldest_age_seconds' => $oldest,
            'queues'             => $stats,
        ];

        if ($maxDelay > 0 && $oldest > $maxDelay) {
            $result['status']  = self::WARN;
            $result['message'] = "Há job esperando há {$oldest}s (limite {$maxDelay}s): o worker está parado ou não dá conta.";
        }

        return $result;
    }

    /** Writes and deletes a file under storage/framework. */
    public static function check_storage(): array|bool|string
    {
        $dir = self::storage_dir() . '/framework';

        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return "Não foi possível criar {$dir}.";
        }

        $file  = $dir . '/health_' . bin2hex(random_bytes(6)) . '.tmp';
        $value = 'ok';

        if (@file_put_contents($file, $value) === false) {
            return "Não foi possível gravar em {$dir}.";
        }

        $read = @file_get_contents($file);
        @unlink($file);

        return $read === $value ? ['status' => self::OK, 'path' => $dir] : "O arquivo gravado em {$dir} voltou diferente.";
    }

    /** Free space on the storage disk. */
    public static function check_disk(): array|bool|string
    {
        $free = @disk_free_space(self::storage_dir());

        if ($free === false) {
            return ['status' => self::WARN, 'message' => 'Não foi possível ler o espaço livre do disco.'];
        }

        $freeMb = (int) floor($free / 1048576);
        $minMb  = (int) config('system.health.disk_min_free_mb', 500);

        $result = ['status' => self::OK, 'free_mb' => $freeMb, 'min_free_mb' => $minMb];

        if ($freeMb < $minMb) {
            $result['status']  = self::WARN;
            $result['message'] = "Só {$freeMb} MB livres no disco do storage (mínimo {$minMb} MB).";
        }

        return $result;
    }

    /** Is websocket:serve up? The site works without it, so a problem is only a warning. */
    public static function check_websocket(): array
    {
        if (!websocket::enabled()) {
            return ['status' => self::SKIP];
        }

        try {
            $server = websocket::status();
        } catch (\Throwable $e) {
            return ['status' => self::WARN, 'message' => 'O servidor WebSocket não respondeu (php mucrm websocket:serve): ' . $e->getMessage()];
        }

        $connections = (int) ($server['connections'] ?? 0);
        $limit       = (int) ($server['limit'] ?? 0);
        $result      = ['status' => self::OK, 'connections' => $connections, 'limit' => $limit];

        if ($limit > 0 && $connections >= $limit * 0.9) {
            $result['status']  = self::WARN;
            $result['message'] = "WebSocket perto do limite: {$connections} de {$limit} conexões.";
        }

        return $result;
    }

    // Internals

    private static function has_queue_table(): bool
    {
        if ((string) config('system.database.default') === '') {
            return false;
        }

        if (self::$databaseThisRun !== null && self::$databaseThisRun[0] !== true) {
            return false;
        }

        try {
            return schema::has_table('queue_jobs');
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return list<string> */
    private static function configured_built_ins(): array
    {
        $configured = config('system.health.checks');

        if (!is_array($configured)) {
            return self::DEFAULT_CHECKS;
        }

        $names = [];

        foreach ($configured as $key => $value) {
            // Accepts ['database', 'cache'] and ['database' => true, 'disk' => false].
            $name = is_int($key) ? (string) $value : (string) $key;

            if (!is_int($key) && !$value) {
                continue;
            }

            if (!in_array($name, self::BUILT_IN, true)) {
                throw new \InvalidArgumentException("Checagem de saúde desconhecida em system.health.checks: [{$name}]. Use " . implode(', ', self::BUILT_IN) . '.');
            }

            $names[] = $name;
        }

        return array_values(array_unique($names));
    }

    /** @return array<string, array{check: callable, critical: bool}> */
    private static function app_checks(): array
    {
        $file = kernel::base_path('app/health.php');

        if (!is_file($file)) {
            return [];
        }

        $definitions = require $file;

        if (!is_array($definitions)) {
            throw new \UnexpectedValueException('app/health.php deve devolver um array nome => checagem.');
        }

        $checks = [];

        foreach ($definitions as $name => $definition) {
            $name = self::assert_name((string) $name);

            if (is_callable($definition)) {
                $checks[$name] = ['check' => $definition, 'critical' => true];
                continue;
            }

            if (is_array($definition) && is_callable($definition['check'] ?? null)) {
                $checks[$name] = ['check' => $definition['check'], 'critical' => (bool) ($definition['critical'] ?? true)];
                continue;
            }

            throw new \UnexpectedValueException("app/health.php: a checagem [{$name}] precisa ser uma função ou ['check' => função, 'critical' => bool].");
        }

        return $checks;
    }

    private static function call(string $name, callable $check): mixed
    {
        try {
            return $check();
        } catch (\Throwable $e) {
            return ($e->getPrevious() ?? $e)->getMessage() ?: get_class($e);
        }
    }

    /** @return array<string, mixed> */
    private static function normalize(mixed $result): array
    {
        if ($result === true || $result === null) {
            return ['status' => self::OK];
        }

        if ($result === false) {
            return ['status' => self::FAIL];
        }

        if (is_string($result)) {
            return ['status' => self::FAIL, 'message' => $result];
        }

        if (is_array($result)) {
            $status = $result['status'] ?? self::OK;

            // English names are accepted too.
            $status = match ($status) {
                true, self::OK                    => self::OK,
                'warn', 'warning', self::WARN     => self::WARN,
                self::SKIP, 'skip', 'skipped'     => self::SKIP,
                default                           => self::FAIL,
            };

            return ['status' => $status] + $result;
        }

        return ['status' => self::FAIL, 'message' => 'A checagem devolveu um valor que não é true, false, texto nem array.'];
    }

    /**
     * @param array<string, array<string, mixed>> $results
     */
    private static function overall(array $results): string
    {
        $overall = 'ok';

        foreach ($results as $result) {
            if ($result['status'] === self::FAIL && $result['critical']) {
                return 'down';
            }

            if ($result['status'] !== self::OK) {
                $overall = 'degraded';
            }
        }

        return $overall;
    }

    private static function assert_name(string $name): string
    {
        if (preg_match('/^[a-z][a-z0-9_]*$/', $name) !== 1 || in_array($name, ['status', 'checks'], true)) {
            throw new \InvalidArgumentException("Nome de checagem de saúde inválido: [{$name}]. Use letras minúsculas, números e _.");
        }

        return $name;
    }

    private static function storage_dir(): string
    {
        return function_exists('storage_path') ? rtrim(storage_path(), '/\\') : kernel::base_path('storage');
    }

    /** Session opened only for this request (no cookie): deletes the file and the cookie. */
    private static function forget_new_session(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE || isset($_COOKIE[session_name()])) {
            return;
        }

        session_destroy();

        if (!\MUCRM\engine\http\headers::sent()) {
            \MUCRM\engine\http\headers::remove('Set-Cookie');
        }
    }
}
