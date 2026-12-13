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

/**
 * Rota de saúde: GET /up, para o painel de deploy, o balanceador e o monitor de uptime.
 *
 *   200 {"status":"ok","database":"ok","cache":"ok","queue":"ok"}
 *   200 {"status":"degraded","database":"ok","queue":"alerta"}   fila atrasada, disco quase cheio
 *   503 {"status":"down","database":"falhou","cache":"ok"}        algo essencial caiu
 *
 * Checagens prontas (config/system.php, 'health' => ['checks' => [...]]):
 *
 *   database  o banco responde a um SELECT 1 (sem banco configurado, não aparece)
 *   cache     com cache no Redis: grava e lê uma chave (outro driver, não aparece)
 *   queue     a fila responde; o job mais velho esperando há mais de
 *             queue_max_delay_seconds (300) vira "alerta" (sem derrubar o /up)
 *   storage   grava e apaga um arquivo em storage/
 *   disk      espaço livre no disco do storage abaixo de disk_min_free_mb (500) vira "alerta"
 *
 * Checagens do projeto em app/health.php (ou health::register() no boot):
 *
 *   return [
 *       'erp' => fn () => http()->timeout(2)->get('https://erp.local/ping')->successful(),
 *       'nfe' => ['check' => fn () => nfe::online(), 'critical' => false],
 *   ];
 *
 * Uma checagem devolve true ou null (ok), false ou um texto (falhou, o texto é o motivo),
 * ou um array ['status' => 'ok'|'alerta'|'falhou', 'message' => ..., outros dados].
 * Exceção conta como falha. Falha de checagem crítica (o padrão) dá 503; de não crítica,
 * ou um alerta, dá 200 com status "degraded".
 *
 * GET /up?detail=1 mostra a mensagem, o tempo e os números de cada checagem. Pede o
 * token de system.health.token (Authorization: Bearer, X-Health-Token ou ?token=);
 * sem token configurado, o detalhe fica fechado (401).
 *
 * Em modo manutenção a resposta é o 503 da manutenção. Se o projeto tiver uma rota GET
 * /up própria, a do projeto vale e esta não responde. Não deixa arquivo de sessão.
 */
final class health
{
    public const PATH = '/up';

    public const OK     = 'ok';
    public const WARN   = 'alerta';
    public const FAIL   = 'falhou';
    public const SKIP   = 'ignorado';

    /** Checagens quando o config não diz quais: as mesmas de antes, mais cache e fila. */
    public const DEFAULT_CHECKS = ['database', 'cache', 'queue'];

    public const BUILT_IN = ['database', 'cache', 'queue', 'storage', 'disk'];

    /** @var array<string, array{check: callable, critical: bool}> */
    private static array $registered = [];

    /** Resultado do banco nesta rodada: a fila não tenta conectar de novo num banco fora. */
    private static ?array $databaseThisRun = null;

    /**
     * Registra uma checagem (no boot da aplicação). Mesmo nome substitui.
     *
     *   health::register('erp', fn () => erp::ping(), critical: false);
     */
    public static function register(string $name, callable $check, bool $critical = true): void
    {
        self::$registered[self::assert_name($name)] = ['check' => $check, 'critical' => $critical];
    }

    /** Esquece as checagens registradas (testes). */
    public static function forget_registered(): void
    {
        self::$registered = [];
    }

    /**
     * Chamado pelo kernel antes do roteador. Responde /up e devolve true; devolve false
     * quando a requisição é outra (ou o projeto tem a própria rota /up).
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
     * A requisição é o GET (ou HEAD) /up, e o projeto não tem rota própria para ele?
     *
     * @param array<string, array<string, array<string, mixed>>> $routes As rotas do router (get_routes()).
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
     * Código e corpo da resposta. Sem detalhe: o status geral e o de cada checagem.
     * Com detalhe: também 'checks' com mensagem, tempo e números.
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
     * Roda as checagens. As que não se aplicam (banco não configurado, cache fora do
     * Redis) ficam de fora.
     *
     * @return array<string, array<string, mixed>> nome => ['status', 'critical', 'ms', 'message'?, ...]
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
     * Checagens ativas: as prontas escolhidas no config, as de app/health.php e as
     * registradas no boot (nessa ordem; mesmo nome, a última vale).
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
     * O banco responde? true quando sim, a mensagem de erro quando não, e null quando o
     * projeto não usa banco (system.database.default vazio). Também usado pelo about.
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
            // A conexão embrulha o erro do PDO; a mensagem útil é a dele.
            return ($e->getPrevious() ?? $e)->getMessage();
        }
    }

    /**
     * O pedido traz o token de system.health.token? Sem token configurado, ninguém passa.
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

    // ─── Checagens prontas ────────────────────────────────────────────────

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

    /** Com cache no Redis: grava, lê e apaga uma chave. */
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

    /** A fila responde; o job pronto mais velho espera há quanto tempo? */
    public static function check_queue(): array|bool|string
    {
        $driver = strtolower((string) (config('system.queue.default') ?: 'database'));

        // Sem banco ou sem a tabela, o projeto não usa a fila. Banco fora do ar já
        // aparece na checagem database.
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

    /** Grava e apaga um arquivo em storage/framework. */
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

    /** Espaço livre no disco do storage. */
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

    // ─── Internos ─────────────────────────────────────────────────────────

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
            // Aceita ['database', 'cache'] e ['database' => true, 'disk' => false].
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

            // Aceita os nomes em inglês também.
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

    /** Sessão aberta só para esta requisição (sem cookie): apaga o arquivo e o cookie. */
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
