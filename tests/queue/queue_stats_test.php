<?php

namespace MUCRM\Tests\queue;

use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\core\config;
use MUCRM\engine\database\connection;
use MUCRM\engine\queue\database_queue;
use MUCRM\engine\queue\queue;
use MUCRM\engine\queue\redis_queue;
use MUCRM\engine\queue\worker;
use MUCRM\engine\telemetry\metrics;
use MUCRM\shared\jobs\worker_fixture\recorded_job;
use MUCRM\shared\jobs\worker_fixture\worker_probe;
use PDO;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/fixtures/worker_jobs.php';
require_once __DIR__ . '/failed_jobs_test.php';

/**
 * Quantos jobs esperam e há quanto tempo (reports_queue_stats), nos drivers database e
 * redis, e as métricas que o worker grava a cada job.
 */
#[RequiresPhpExtension('redis')]
class queue_stats_test extends TestCase
{
    private PDO $pdo;

    private mixed $savedMetrics = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (!config('system.app_key')) {
            config::set('system.app_key', 'test-key-queue-stats');
        }

        $this->savedMetrics = config::get('system.metrics');

        worker_probe::reset();
        connection::flush();

        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('CREATE TABLE queue_jobs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            queue VARCHAR(100) NOT NULL DEFAULT \'default\',
            signature VARCHAR(255) NULL UNIQUE,
            payload TEXT NOT NULL,
            attempts INTEGER NOT NULL DEFAULT 0,
            reserved_at TEXT NULL,
            available_at TEXT NOT NULL,
            created_at TEXT NOT NULL,
            last_error TEXT NULL
        )');
        $this->pdo->exec('CREATE TABLE queue_failed_jobs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            queue VARCHAR(100) NOT NULL,
            payload TEXT NOT NULL,
            exception TEXT NOT NULL,
            failed_at TEXT NOT NULL
        )');

        connection::swap_for_test($this->pdo);
        cache_manager::use_array_stores(true);
        metrics::reset();
    }

    protected function tearDown(): void
    {
        metrics::reset();
        metrics::enable(null);
        config::set('system.metrics', $this->savedMetrics);
        cache_manager::use_array_stores(false);
        queue::set_driver(null);
        connection::flush();
        worker_probe::reset();

        parent::tearDown();
    }

    private function insert_job(string $queue, int $availableAgo, ?int $reservedAgo = null): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO queue_jobs (queue, payload, attempts, reserved_at, available_at, created_at) VALUES (?, ?, 0, ?, ?, ?)');
        $stmt->execute([
            $queue,
            '{}',
            $reservedAgo !== null ? date('Y-m-d\TH:i:s', time() - $reservedAgo) : null,
            date('Y-m-d\TH:i:s', time() - $availableAgo),
            date('Y-m-d\TH:i:s'),
        ]);
    }

    // ─── database ────────────────────────────────────────────────────────────

    public function test_database_empty_queue_has_no_stats(): void
    {
        $this->assertSame([], (new database_queue())->stats());
    }

    public function test_database_counts_ready_delayed_reserved_and_oldest_wait(): void
    {
        $this->insert_job('default', 600);        // pronto há 10 minutos
        $this->insert_job('default', 30);         // pronto há 30 s
        $this->insert_job('default', -3600);      // agendado para daqui 1 h
        $this->insert_job('default', 900, 20);    // um worker está processando
        $this->insert_job('default', 1200, 300);  // reserva vencida: o worker morreu, volta a contar
        $this->insert_job('faturas', -60);        // só agendado

        $stats = (new database_queue())->stats();

        $this->assertSame(['default', 'faturas'], array_keys($stats));

        $this->assertSame(3, $stats['default']['size']);
        $this->assertSame(1, $stats['default']['delayed']);
        $this->assertSame(1, $stats['default']['reserved']);
        $this->assertEqualsWithDelta(1200, $stats['default']['oldest_age_seconds'], 2);

        $this->assertSame(['size' => 0, 'delayed' => 1, 'reserved' => 0, 'oldest_age_seconds' => 0], $stats['faturas']);
    }

    public function test_database_stats_follow_the_worker(): void
    {
        queue::set_driver(new database_queue());

        $job        = new recorded_job(['name' => 'nota-fiscal-1']);
        $job->queue = 'faturas';
        $this->assertTrue(queue::driver()->push($job));
        $this->pdo->exec("UPDATE queue_jobs SET available_at = '" . date('Y-m-d\TH:i:s', time() - 400) . "'");

        $this->assertSame(1, queue::driver()->stats()['faturas']['size']);
        $this->assertGreaterThanOrEqual(400, queue::driver()->stats()['faturas']['oldest_age_seconds']);

        // O worker pegou o job (o reserve com FOR UPDATE roda no teste ao vivo).
        $this->pdo->exec("UPDATE queue_jobs SET reserved_at = '" . date('Y-m-d\TH:i:s') . "'");
        $this->assertSame(['size' => 0, 'delayed' => 0, 'reserved' => 1, 'oldest_age_seconds' => 0], queue::driver()->stats()['faturas']);

        queue::driver()->delete((object) ['id' => $this->pdo->query('SELECT id FROM queue_jobs')->fetchColumn()]);
        $this->assertSame([], queue::driver()->stats());
    }

    // ─── redis ───────────────────────────────────────────────────────────────

    private function redis_row(string $queue, int $availableAt): string
    {
        return (string) json_encode([
            'id'           => bin2hex(random_bytes(4)),
            'queue'        => $queue,
            'payload'      => '{}',
            'attempts'     => 0,
            'available_at' => $availableAt,
        ]);
    }

    public function test_redis_empty_has_no_stats(): void
    {
        $this->assertSame([], (new redis_queue('default', new fake_redis()))->stats());
    }

    public function test_redis_counts_ready_overdue_delayed_reserved_and_oldest_wait(): void
    {
        $redis = new fake_redis();
        $now   = time();

        $redis->rPush('mucrm:queue:default', $this->redis_row('default', $now - 120), $this->redis_row('default', $now - 5));
        // Agendado que já venceu (sem worker, ninguém moveu para a lista): é o mais velho.
        $redis->zAdd('mucrm:queue:default:delayed', (float) ($now - 700), $this->redis_row('default', $now - 700));
        $redis->zAdd('mucrm:queue:default:delayed', (float) ($now + 3600), $this->redis_row('default', $now + 3600));
        $redis->hSet('mucrm:queue:default:reserved', 'abc', $this->redis_row('default', $now - 50));

        // Só agendado, em outra fila.
        $redis->zAdd('mucrm:queue:faturas:delayed', (float) ($now + 60), $this->redis_row('faturas', $now + 60));

        // Nada disso é fila: falhos e marcas de job único.
        $redis->rPush('mucrm:queue:failed', '{"id":"x"}');
        $redis->hSet('mucrm:queue:unique:abc', 'x', '1');

        $stats = (new redis_queue('default', $redis))->stats();

        $this->assertSame(['default', 'faturas'], array_keys($stats));
        $this->assertSame(3, $stats['default']['size']);
        $this->assertSame(1, $stats['default']['delayed']);
        $this->assertSame(1, $stats['default']['reserved']);
        $this->assertEqualsWithDelta(700, $stats['default']['oldest_age_seconds'], 2);
        $this->assertSame(['size' => 0, 'delayed' => 1, 'reserved' => 0, 'oldest_age_seconds' => 0], $stats['faturas']);
    }

    public function test_redis_stats_after_push_and_worker(): void
    {
        $redis = new fake_redis();
        queue::set_driver(new redis_queue('default', $redis));

        queue::driver()->push(new recorded_job(['name' => 'boleto-1']));
        queue::driver()->push(new recorded_job(['name' => 'boleto-2']), 3600);

        $stats = queue::driver()->stats();
        $this->assertSame(1, $stats['default']['size']);
        $this->assertSame(1, $stats['default']['delayed']);

        (new worker(null, queue::driver()))->run();

        $stats = queue::driver()->stats();
        $this->assertSame(['boleto-1'], worker_probe::$finished);
        $this->assertSame(0, $stats['default']['size']);
        $this->assertSame(1, $stats['default']['delayed']);
        $this->assertSame(0, $stats['default']['reserved']);
    }

    // ─── métricas do worker ──────────────────────────────────────────────────

    public function test_worker_records_processed_and_failed_jobs(): void
    {
        config::set('system.metrics', ['enabled' => true]);
        queue::set_driver(new redis_queue('default', new fake_redis()));

        $ok        = new recorded_job(['name' => 'nota-1']);
        $ok->queue = 'faturas';
        $bad        = new recorded_job(['name' => 'nota-2', 'fail' => true]);
        $bad->queue = 'faturas';

        queue::driver()->push($ok);
        queue::driver()->push($bad);

        (new worker('faturas', queue::driver()))->run();

        $text = metrics::render();
        $job  = recorded_job::class;
        $esc  = str_replace('\\', '\\\\', $job);

        $this->assertStringContainsString("mucrm_queue_jobs_total{job=\"{$esc}\",queue=\"faturas\",status=\"ok\"} 1\n", $text);
        $this->assertStringContainsString("mucrm_queue_jobs_total{job=\"{$esc}\",queue=\"faturas\",status=\"error\"} 1\n", $text);
        $this->assertStringContainsString("mucrm_queue_job_duration_ms_count{job=\"{$esc}\",queue=\"faturas\"} 2\n", $text);
    }

    public function test_tampered_job_class_does_not_become_a_label(): void
    {
        config::set('system.metrics', ['enabled' => true]);
        $redis = new fake_redis();
        queue::set_driver(new redis_queue('default', $redis));

        $redis->rPush('mucrm:queue:default', (string) json_encode([
            'id'           => 'adulterado',
            'queue'        => 'default',
            'payload'      => json_encode(['job' => 'MUCRM\\shared\\jobs\\inventado_' . bin2hex(random_bytes(3)), 'data' => [], 'mac' => 'x']),
            'attempts'     => 0,
            'available_at' => time(),
        ]));

        (new worker(null, queue::driver()))->run();

        $this->assertStringContainsString(
            "mucrm_queue_jobs_total{job=\"invalido\",queue=\"default\",status=\"error\"} 1\n",
            metrics::render()
        );
        $this->assertStringNotContainsString('inventado_', metrics::render());
    }

    public function test_worker_without_metrics_writes_nothing(): void
    {
        config::set('system.metrics', ['enabled' => false]);
        queue::set_driver(new redis_queue('default', new fake_redis()));
        queue::driver()->push(new recorded_job(['name' => 'nota-3']));

        (new worker(null, queue::driver()))->run();

        $this->assertSame(['nota-3'], worker_probe::$finished);
        $this->assertSame([], metrics::snapshot()['counters']);
    }
}
