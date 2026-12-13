<?php

namespace MUCRM\Tests\telemetry;

use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\core\config;
use MUCRM\engine\foundation\health;
use MUCRM\engine\queue\database_queue;
use MUCRM\engine\queue\queue;
use MUCRM\engine\queue\worker;
use MUCRM\engine\schema\blueprint;
use MUCRM\engine\schema\schema;
use MUCRM\engine\telemetry\metrics;
use MUCRM\shared\jobs\worker_fixture\recorded_job;
use MUCRM\shared\jobs\worker_fixture\worker_probe;
use MUCRM\Tests\support\live_database;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/queue/fixtures/worker_jobs.php';

/**
 * Fila no banco de verdade (MySQL e SQL Server): as estatísticas que o /up e o /metrics
 * leem (datas das colunas date_time de cada banco), a checagem queue com a tabela real,
 * o worker reservando com FOR UPDATE e as métricas de banco e de job.
 * Cada teste cria um banco mucrm_t_obs_* e apaga no fim.
 */
class observability_live_test extends TestCase
{
    use live_database;

    /** @var array<string, mixed> */
    private array $saved = [];

    protected function setUp(): void
    {
        foreach (['system.metrics', 'system.health', 'system.queue.default', 'system.app_key'] as $key) {
            $this->saved[$key] = config::get($key);
        }

        if (!config('system.app_key')) {
            config::set('system.app_key', 'test-key-observability-live');
        }

        config::set('system.queue.default', 'database');
        config::set('system.health', ['checks' => ['database', 'queue']]);
        config::set('system.metrics', ['enabled' => true]);

        cache_manager::use_array_stores(true);
        metrics::reset();
        worker_probe::reset();
        queue::set_driver(null);
    }

    protected function tearDown(): void
    {
        metrics::reset();
        queue::set_driver(null);
        cache_manager::use_array_stores(false);
        worker_probe::reset();
        $this->live_drop();

        foreach ($this->saved as $key => $value) {
            config::set($key, $value);
        }
    }

    private function create_queue_tables(): void
    {
        // As mesmas colunas das migrations da fila do skeleton.
        schema::create('queue_jobs', function (blueprint $table) {
            $table->id();
            $table->string('queue', 100)->default('default');
            $table->string('signature')->nullable()->unique();
            $table->long_text('payload');
            $table->integer('attempts')->default(0);
            $table->date_time('reserved_at')->nullable();
            $table->date_time('available_at');
            $table->date_time('created_at')->use_current();
            $table->long_text('last_error')->nullable();
            $table->index(['reserved_at', 'available_at']);
        });

        schema::create('queue_failed_jobs', function (blueprint $table) {
            $table->id();
            $table->string('queue', 100);
            $table->long_text('payload');
            $table->long_text('exception');
            $table->date_time('failed_at');
        });
    }

    private function push(string $name, string $queue, int $availableAgo): void
    {
        $job        = new recorded_job(['name' => $name]);
        $job->queue = $queue;

        $this->assertTrue((new database_queue())->push($job));

        $stmt = $this->pdo->prepare('UPDATE queue_jobs SET available_at = ? WHERE id = (SELECT MAX(id) FROM (SELECT id FROM queue_jobs) AS t)');
        $stmt->execute([date('Y-m-d\TH:i:s', time() - $availableAgo)]);
    }

    #[DataProvider('live_drivers')]
    public function test_queue_stats_health_and_worker_metrics(string $driver): void
    {
        $this->live_connect($driver, 'obs');

        // Sem a tabela da fila, a checagem não aparece.
        $this->assertSame([200, ['status' => 'ok', 'database' => 'ok']], health::response());

        $this->create_queue_tables();

        $this->assertSame([200, ['status' => 'ok', 'database' => 'ok', 'queue' => 'ok']], health::response());

        $this->push('nota-fiscal-1', 'faturas', 900);
        $this->push('nota-fiscal-2', 'faturas', 10);
        $this->push('boleto-futuro', 'faturas', -3600);
        $this->push('email-boas-vindas', 'default', 5);

        $stats = (new database_queue())->stats();

        $this->assertSame(['default', 'faturas'], array_keys($stats));
        $this->assertSame(2, $stats['faturas']['size']);
        $this->assertSame(1, $stats['faturas']['delayed']);
        $this->assertSame(0, $stats['faturas']['reserved']);
        $this->assertEqualsWithDelta(900, $stats['faturas']['oldest_age_seconds'], 3);
        $this->assertSame(1, $stats['default']['size']);

        // Fila atrasada: o /up avisa sem derrubar; o Prometheus vê o atraso.
        [$code, $body] = health::response(true);

        $this->assertSame(200, $code);
        $this->assertSame('degraded', $body['status']);
        $this->assertSame('alerta', $body['queue']);
        $this->assertSame(3, $body['checks']['queue']['size']);

        $this->assertMatchesRegularExpression('/mucrm_queue_oldest_job_age_seconds\{queue="faturas"\} 9\d\d\n/', metrics::render());
        $this->assertStringContainsString("mucrm_queue_size{queue=\"faturas\"} 2\n", metrics::render());

        // O worker reserva no banco de verdade e grava as métricas de cada job.
        (new worker('faturas', new database_queue()))->run();

        $this->assertSame(['nota-fiscal-1', 'nota-fiscal-2'], worker_probe::$finished);

        $stats = (new database_queue())->stats();
        $this->assertSame(['size' => 0, 'delayed' => 1, 'reserved' => 0, 'oldest_age_seconds' => 0], $stats['faturas']);
        $this->assertSame('ok', health::response()[1]['queue']);

        $text = metrics::render();
        $job  = str_replace('\\', '\\\\', recorded_job::class);

        $this->assertStringContainsString("mucrm_queue_jobs_total{job=\"{$job}\",queue=\"faturas\",status=\"ok\"} 2\n", $text);
        $this->assertStringContainsString("mucrm_queue_job_duration_ms_count{job=\"{$job}\",queue=\"faturas\"} 2\n", $text);

        // As consultas do worker passaram pelas métricas de banco.
        $this->assertMatchesRegularExpression('/mucrm_db_queries_total\{operation="select",status="ok"\} [1-9]\d*\n/', $text);
        $this->assertMatchesRegularExpression('/mucrm_db_queries_total\{operation="delete",status="ok"\} 2\n/', $text);
    }

    #[DataProvider('live_drivers')]
    public function test_failed_query_is_counted_as_error(string $driver): void
    {
        $this->live_connect($driver, 'obs');

        try {
            $this->pdo_proxy()->prepare('SELECT * FROM tabela_que_nao_existe')->execute();
            $this->fail('A consulta deveria falhar.');
        } catch (\PDOException) {
            $this->addToAssertionCount(1);
        }

        metrics::flush();

        $this->assertStringContainsString("mucrm_db_queries_total{operation=\"select\",status=\"error\"} 1\n", metrics::render());
    }

    private function pdo_proxy(): object
    {
        return \MUCRM\engine\database\connection::get_instance();
    }
}
