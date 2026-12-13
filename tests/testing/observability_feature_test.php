<?php

namespace MUCRM\Tests\testing;

use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\core\config;
use MUCRM\engine\database\connection;
use MUCRM\engine\eloquent\container as eloquent_container;
use MUCRM\engine\queue\queue;
use MUCRM\engine\queue\redis_queue;
use MUCRM\engine\telemetry\array_exporter;
use MUCRM\engine\telemetry\metrics;
use MUCRM\engine\telemetry\tracer;
use MUCRM\engine\testing\test_case;
use MUCRM\Tests\queue\fake_redis;
use MUCRM\Tests\support\fake_pdo;
use MUCRM\Tests\support\temp_project;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Métricas, /up e traceparent numa requisição de verdade (kernel inteiro): o Prometheus
 * lê /metrics e vê a latência por rota e a fila atrasada; o /up responde com as
 * checagens do projeto; o trace continua o de quem chamou.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[RequiresPhpExtension('redis')]
class observability_feature_test extends test_case
{
    private const TOKEN = 'token-do-prometheus-0123456789';

    private static string $root = '';

    private fake_pdo $pdo;

    public static function setUpBeforeClass(): void
    {
        self::$root = temp_project::create('mucrm_obsfeat_', self::project_files());

        temp_project::write(self::$root, 'bootstrap/app.php', <<<'PHP'
<?php

use MUCRM\engine\core\kernel;

kernel::boot(dirname(__DIR__));

return kernel::class;
PHP);

        require_once dirname(__DIR__) . '/queue/failed_jobs_test.php';
    }

    public static function tearDownAfterClass(): void
    {
        temp_project::remove(self::$root);
    }

    protected function project_path(): string
    {
        return self::$root;
    }

    protected function setUp(): void
    {
        parent::setUp();

        cache_manager::use_array_stores(true);
        metrics::reset();

        $this->pdo = new fake_pdo('mysql');
        $this->pdo->exec('CREATE TABLE pedidos (id INTEGER PRIMARY KEY, cliente TEXT, total REAL)');
        $this->pdo->exec("INSERT INTO pedidos (id, cliente, total) VALUES (15, 'Padaria Central', 320.5), (16, 'Mercado Bom Preço', 89.9)");

        eloquent_container::set('db', connection::swap_for_test($this->pdo));

        // Fila no Redis falso: o /metrics e o /up leem dela.
        queue::set_driver(new redis_queue('default', new fake_redis()));
    }

    private function scrape(): string
    {
        return $this->get('/metrics', ['Authorization' => 'Bearer ' . self::TOKEN])
            ->assert_ok()
            ->assert_header('Content-Type', 'text/plain; version=0.0.4; charset=utf-8')
            ->body;
    }

    public function test_prometheus_sees_latency_per_route(): void
    {
        $this->get_json('/pedidos/15')->assert_ok()->assert_json(['cliente' => 'Padaria Central']);
        $this->get_json('/pedidos/16')->assert_ok();
        $this->get('/clientes')->assert_ok();
        $this->get('/nao-existe')->assert_not_found();
        $this->get('/erro')->assert_status(500);
        $this->post_json('/pedidos', ['cliente' => 'Loja Azul'])->assert_created();

        $text = $this->scrape();

        // Uma série por rota declarada, não por id.
        $this->assertStringContainsString("mucrm_http_requests_total{method=\"GET\",route=\"/pedidos/{id}\",status=\"200\"} 2\n", $text);
        $this->assertStringContainsString("mucrm_http_request_duration_ms_count{method=\"GET\",route=\"/pedidos/{id}\"} 2\n", $text);
        $this->assertStringContainsString("mucrm_http_request_duration_ms_bucket{method=\"GET\",route=\"/pedidos/{id}\",le=\"+Inf\"} 2\n", $text);
        $this->assertStringContainsString("mucrm_http_requests_total{method=\"GET\",route=\"/clientes\",status=\"200\"} 1\n", $text);
        $this->assertStringContainsString("mucrm_http_requests_total{method=\"GET\",route=\"nenhuma\",status=\"404\"} 1\n", $text);
        $this->assertStringContainsString("mucrm_http_requests_total{method=\"GET\",route=\"/erro\",status=\"500\"} 1\n", $text);
        $this->assertStringContainsString("mucrm_http_requests_total{method=\"POST\",route=\"/pedidos\",status=\"201\"} 1\n", $text);
        $this->assertStringNotContainsString('/pedidos/15', $text);

        // O banco também: as consultas das rotas de pedido.
        $this->assertStringContainsString("mucrm_db_queries_total{operation=\"select\",status=\"ok\"} 2\n", $text);
        $this->assertStringContainsString("mucrm_db_queries_total{operation=\"insert\",status=\"ok\"} 1\n", $text);
        $this->assertStringContainsString('# TYPE mucrm_db_query_duration_ms histogram', $text);

        // A própria leitura entra na próxima.
        $this->assertStringContainsString("mucrm_http_requests_total{method=\"GET\",route=\"/metrics\",status=\"200\"} 1\n", $this->scrape());
    }

    public function test_prometheus_sees_a_delayed_queue(): void
    {
        $redis = new fake_redis();
        queue::set_driver(new redis_queue('default', $redis));

        $redis->rPush('mucrm:queue:faturas', (string) json_encode(['id' => 'a', 'queue' => 'faturas', 'payload' => '{}', 'available_at' => time() - 1800]));
        $redis->rPush('mucrm:queue:faturas', (string) json_encode(['id' => 'b', 'queue' => 'faturas', 'payload' => '{}', 'available_at' => time() - 60]));

        $text = $this->scrape();

        $this->assertStringContainsString("mucrm_queue_size{queue=\"faturas\"} 2\n", $text);
        $this->assertMatchesRegularExpression('/mucrm_queue_oldest_job_age_seconds\{queue="faturas"\} 18\d\d\n/', $text);
    }

    public function test_metrics_needs_the_token(): void
    {
        $this->get('/metrics')->assert_status(401)->assert_header('WWW-Authenticate', 'Bearer');
        $this->get('/metrics', ['Authorization' => 'Bearer errado'])->assert_status(401);
        $this->assertStringNotContainsString('mucrm_', $this->get('/metrics')->body);

        $this->get('/metrics?token=' . self::TOKEN)->assert_ok();
    }

    public function test_metrics_off_is_a_normal_404_and_measures_nothing(): void
    {
        config::set('system.metrics.enabled', false);

        $this->get('/metrics', ['Authorization' => 'Bearer ' . self::TOKEN])->assert_not_found();
        $this->get_json('/pedidos/15')->assert_ok();

        $this->assertSame([], metrics::snapshot()['counters']);
    }

    public function test_up_runs_project_checks(): void
    {
        $this->get_json('/up')->assert_ok()->assert_exact_json([
            'status'    => 'ok',
            'database'  => 'ok',
            'storage'   => 'ok',
            'queue'     => 'ok',
            'erp'       => 'ok',
            'pagamentos' => 'ok',
        ]);

        // ERP fora (não crítico): continua 200, degradado.
        file_put_contents(self::$root . '/storage/erp_fora', '1');

        try {
            $this->get_json('/up')->assert_ok()->assert_json(['status' => 'degraded', 'erp' => 'falhou']);

            // Gateway de pagamento fora (crítico): 503, o balanceador tira o servidor.
            file_put_contents(self::$root . '/storage/pagamentos_fora', '1');
            $this->get_json('/up')->assert_status(503)->assert_json(['status' => 'down', 'pagamentos' => 'falhou']);
        } finally {
            @unlink(self::$root . '/storage/erp_fora');
            @unlink(self::$root . '/storage/pagamentos_fora');
        }
    }

    public function test_up_detail_needs_the_health_token(): void
    {
        $this->get_json('/up?detail=1')->assert_status(401)->assert_json(['status' => 'unauthorized']);
        $this->get_json('/up?detail=1', ['X-Health-Token' => 'errado'])->assert_status(401);

        $response = $this->get_json('/up?detail=1', ['X-Health-Token' => 'token-do-monitor'])->assert_ok();

        $this->assertSame('ok', $response->json('checks.queue.status'));
        $this->assertSame(0, $response->json('checks.queue.size'));
        $this->assertSame('4.2', $response->json('checks.erp.versao'));
        $this->assertIsNumeric($response->json('checks.database.ms'));

        // /up não deixa sessão nem fica em cache.
        $response->assert_header('Cache-Control', 'no-store');
    }

    public function test_up_shows_the_delayed_queue_as_alert(): void
    {
        $redis = new fake_redis();
        queue::set_driver(new redis_queue('default', $redis));
        $redis->rPush('mucrm:queue:default', (string) json_encode(['id' => 'a', 'queue' => 'default', 'payload' => '{}', 'available_at' => time() - 1000]));

        $this->get_json('/up')->assert_ok()->assert_json(['status' => 'degraded', 'queue' => 'alerta']);
    }

    public function test_incoming_traceparent_is_continued(): void
    {
        $exporter = new array_exporter();
        tracer::set_exporter($exporter);

        $this->get_json('/pedidos/15', ['traceparent' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01'])->assert_ok();

        $root = $exporter->named('http.request')[0];

        $this->assertSame('4bf92f3577b34da6a3ce929d0e0e4736', $root->traceId);
        $this->assertSame('00f067aa0ba902b7', $root->parentSpanId);
        $this->assertSame(200, $root->attributes['http.status_code']);
        $this->assertSame('4bf92f3577b34da6a3ce929d0e0e4736', $exporter->named('db.query')[0]->traceId);

        // A requisição seguinte, sem cabeçalho, começa outro trace.
        $this->get_json('/pedidos/16')->assert_ok();
        $next = $exporter->named('http.request')[1];

        $this->assertNotSame('4bf92f3577b34da6a3ce929d0e0e4736', $next->traceId);
        $this->assertNull($next->parentSpanId);
    }

    public function test_error_marks_the_root_span(): void
    {
        $exporter = new array_exporter();
        tracer::set_exporter($exporter);

        $this->get('/erro')->assert_status(500);

        $root = $exporter->named('http.request')[0];
        $this->assertTrue($root->error);
        $this->assertSame(500, $root->attributes['http.status_code']);
    }

    private static function project_files(): array
    {
        return [
            'config/system.php' => <<<'PHP'
<?php

return [
    'theme'       => 'default',
    'stack'       => 'php',
    'url'         => 'http://localhost',
    'app_key'     => 'chave-do-teste-de-observabilidade-0123456789',
    'environment' => 'local',
    'debug'       => false,
    'timezone'    => 'America/Sao_Paulo',
    'log'         => ['driver' => 'file', 'level' => 'debug', 'format' => 'line'],
    'cache'       => ['default' => 'file'],
    'queue'       => ['default' => 'redis'],
    'database'    => ['default' => 'mysql', 'mysql' => ['connection' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => '3306', 'database' => 'nao_usado', 'username' => 'root', 'password' => '']]],
    'health'      => [
        'checks' => ['database', 'storage', 'queue'],
        'token'  => 'token-do-monitor',
    ],
    'metrics'     => [
        'enabled' => true,
        'token'   => 'token-do-prometheus-0123456789',
    ],
];
PHP,
            'app/health.php' => <<<'PHP'
<?php

return [
    'erp'        => [
        'check'    => fn () => is_file(storage_path('erp_fora')) ? 'ERP não respondeu' : ['status' => 'ok', 'versao' => '4.2'],
        'critical' => false,
    ],
    'pagamentos' => fn () => !is_file(storage_path('pagamentos_fora')),
];
PHP,
            'routes/web.php' => <<<'PHP'
<?php

use MUCRM\engine\database\connection;
use MUCRM\engine\support\facades\uri;

uri::get('/pedidos/{id}', function (string $id) {
    $stmt = connection::get_instance()->prepare('SELECT cliente, total FROM pedidos WHERE id = ?');
    $stmt->execute([(int) $id]);

    json($stmt->fetch(\PDO::FETCH_ASSOC));
});

uri::post('/pedidos', function () {
    $stmt = connection::get_instance()->prepare('INSERT INTO pedidos (cliente, total) VALUES (?, 0)');
    $stmt->execute([(string) request('cliente')]);

    json(['ok' => true], 201);
});

uri::get('/clientes', fn () => 'Lista de clientes')->name('clientes.index');
uri::get('/erro', function () {
    throw new \RuntimeException('Falha ao calcular o frete');
});
PHP,
            'themes/default/views/errors/404.mucrm.php' => 'não encontrada',
            'themes/default/views/errors/500.mucrm.php' => 'erro',
        ];
    }
}
