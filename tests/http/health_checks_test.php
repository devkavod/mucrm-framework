<?php

namespace MUCRM\Tests\http;

use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\core\config;
use MUCRM\engine\database\connection;
use MUCRM\engine\foundation\health;
use MUCRM\engine\queue\queue;
use MUCRM\engine\queue\redis_queue;
use MUCRM\engine\support\redis_connection;
use MUCRM\Tests\queue\fake_redis;
use MUCRM\Tests\support\fake_pdo;
use MUCRM\Tests\telemetry\metrics_stats_driver;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/queue/failed_jobs_test.php';
require_once dirname(__DIR__) . '/telemetry/metrics_test.php';

/**
 * GET /up com checagens: as prontas (banco, cache, fila, storage, disco), as do projeto,
 * o status geral (ok, degraded, down) e o detalhe protegido por token.
 */
#[RequiresPhpExtension('redis')]
class health_checks_test extends TestCase
{
    /** @var array<string, mixed> */
    private array $saved = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['system.database.default', 'system.health', 'system.cache.default', 'system.queue.default', 'system.redis'] as $key) {
            $this->saved[$key] = config::get($key);
        }

        config::set('system.database.default', '');
        config::set('system.health', null);
        config::set('system.cache.default', 'file');
        config::set('system.queue.default', 'database');

        health::forget_registered();
        cache_manager::use_array_stores(true);
    }

    protected function tearDown(): void
    {
        health::forget_registered();
        queue::set_driver(null);
        cache_manager::use_array_stores(false);
        redis_connection::flush_for_test();
        connection::flush();

        foreach ($this->saved as $key => $value) {
            config::set($key, $value);
        }

        parent::tearDown();
    }

    private function use_database(): void
    {
        config::set('system.database.default', 'mysql');
        connection::swap_for_test(new fake_pdo('mysql'));
    }

    // ─── Compatível com o /up de antes ───────────────────────────────────────

    public function test_database_up_keeps_the_old_body(): void
    {
        $this->use_database();

        $this->assertSame([200, ['status' => 'ok', 'database' => 'ok']], health::response());
    }

    public function test_database_down_is_503_with_the_old_body(): void
    {
        config::set('system.database.default', 'mysql');
        config::set('system.database.mysql', ['connection' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => '1', 'database' => 'x', 'username' => 'x', 'password' => '']]);
        connection::flush();

        [$code, $body] = health::response();

        $this->assertSame(503, $code);
        $this->assertSame('down', $body['status']);
        $this->assertSame('falhou', $body['database']);
    }

    // ─── Escolha das checagens ───────────────────────────────────────────────

    public function test_configured_list_and_map(): void
    {
        config::set('system.health.checks', ['storage']);
        $this->assertSame(['storage'], array_keys(health::checks()));

        config::set('system.health.checks', ['storage' => true, 'disk' => false, 'database' => true]);
        $this->assertSame(['storage', 'database'], array_keys(health::checks()));

        config::set('system.health.checks', []);
        $this->assertSame([200, ['status' => 'ok']], health::response());
    }

    public function test_unknown_built_in_check_is_refused(): void
    {
        config::set('system.health.checks', ['database', 'elasticsearch']);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('elasticsearch');
        health::checks();
    }

    public function test_registered_check_with_same_name_replaces_built_in(): void
    {
        config::set('system.health.checks', ['database']);
        health::register('database', fn () => 'banco do ERP fora');

        [$code, $body] = health::response();

        $this->assertSame(503, $code);
        $this->assertSame(['status' => 'down', 'database' => 'falhou'], $body);
    }

    public function test_invalid_registered_names_are_refused(): void
    {
        foreach (['status', 'checks', 'Erp', 'erp-externo', '1erp', ''] as $name) {
            try {
                health::register($name, fn () => true);
                $this->fail("O nome [{$name}] deveria ser recusado.");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // ─── Resultado de cada checagem e o status geral ─────────────────────────

    public function test_results_are_normalized(): void
    {
        config::set('system.health.checks', []);

        health::register('a_true', fn () => true);
        health::register('b_null', fn () => null);
        health::register('c_false', fn () => false, critical: false);
        health::register('d_texto', fn () => 'ERP respondeu 500', critical: false);
        health::register('e_warning', fn () => ['status' => 'warning', 'message' => 'lento', 'ms_erp' => 1800]);
        health::register('f_ingles', fn () => ['status' => 'fail'], critical: false);
        health::register('g_estranho', fn () => 42, critical: false);
        health::register('h_ignorado', fn () => ['status' => 'skipped']);
        health::register('i_excecao', function (): bool {
            throw new \RuntimeException('Tempo esgotado no ERP');
        }, critical: false);

        $results = health::run();

        $this->assertSame(
            ['a_true' => 'ok', 'b_null' => 'ok', 'c_false' => 'falhou', 'd_texto' => 'falhou', 'e_warning' => 'alerta', 'f_ingles' => 'falhou', 'g_estranho' => 'falhou', 'i_excecao' => 'falhou'],
            array_map(static fn (array $r): string => $r['status'], $results)
        );

        $this->assertSame('ERP respondeu 500', $results['d_texto']['message']);
        $this->assertSame('Tempo esgotado no ERP', $results['i_excecao']['message']);
        $this->assertSame(1800, $results['e_warning']['ms_erp']);
        $this->assertTrue($results['e_warning']['critical']);
        $this->assertFalse($results['c_false']['critical']);
        $this->assertIsFloat($results['a_true']['ms']);

        // Só não críticas falharam e um alerta: continua 200, mas degradado.
        $this->assertSame(200, health::response()[0]);
        $this->assertSame('degraded', health::response()[1]['status']);
    }

    public function test_critical_failure_is_503_and_non_critical_is_degraded(): void
    {
        config::set('system.health.checks', []);

        health::register('nfe', fn () => false, critical: false);
        $this->assertSame([200, ['status' => 'degraded', 'nfe' => 'falhou']], health::response());

        health::register('pagamentos', fn () => 'gateway fora');
        $this->assertSame([503, ['status' => 'down', 'nfe' => 'falhou', 'pagamentos' => 'falhou']], health::response());
    }

    public function test_detail_shows_message_time_and_numbers(): void
    {
        config::set('system.health.checks', ['disk']);
        config::set('system.health.disk_min_free_mb', 1);
        health::register('erp', fn () => ['status' => 'ok', 'versao' => '4.2']);

        [$code, $body] = health::response(true);

        $this->assertSame(200, $code);
        $this->assertSame(['status', 'disk', 'erp', 'checks'], array_keys($body));
        $this->assertSame('4.2', $body['checks']['erp']['versao']);
        $this->assertArrayHasKey('ms', $body['checks']['erp']);
        $this->assertGreaterThan(1, $body['checks']['disk']['free_mb']);

        // Sem detalhe, nada além do status.
        $this->assertArrayNotHasKey('checks', health::response()[1]);
    }

    // ─── Checagens prontas ───────────────────────────────────────────────────

    public function test_disk_below_minimum_is_only_an_alert(): void
    {
        config::set('system.health.checks', ['disk']);
        config::set('system.health.disk_min_free_mb', PHP_INT_MAX >> 21);

        [$code, $body] = health::response(true);

        $this->assertSame(200, $code);
        $this->assertSame('degraded', $body['status']);
        $this->assertSame('alerta', $body['disk']);
        $this->assertStringContainsString('MB livres', $body['checks']['disk']['message']);
    }

    public function test_storage_writes_and_removes_a_file(): void
    {
        config::set('system.health.checks', ['storage']);

        [$code, $body] = health::response(true);

        $this->assertSame(200, $code);
        $this->assertSame('ok', $body['storage']);
        $this->assertSame([], glob($body['checks']['storage']['path'] . '/health_*.tmp'));
    }

    public function test_cache_check_only_with_redis(): void
    {
        config::set('system.health.checks', ['cache']);

        $this->assertSame([200, ['status' => 'ok']], health::response());

        // Redis no cache (store em memória no teste): grava e lê.
        config::set('system.cache.default', 'redis');
        $this->assertSame([200, ['status' => 'ok', 'cache' => 'ok']], health::response());
    }

    public function test_redis_down_makes_up_503(): void
    {
        config::set('system.health.checks', ['cache', 'queue']);
        config::set('system.cache.default', 'redis');
        config::set('system.queue.default', 'redis');
        config::set('system.redis', ['default' => ['host' => '127.0.0.1', 'port' => 1, 'timeout' => 0.5]]);
        cache_manager::use_array_stores(false);
        redis_connection::flush_for_test();
        queue::set_driver(null);

        [$code, $body] = health::response(true);

        $this->assertSame(503, $code);
        $this->assertSame('down', $body['status']);
        $this->assertSame('falhou', $body['cache']);
        $this->assertSame('falhou', $body['queue']);
    }

    public function test_queue_check_reports_delay(): void
    {
        config::set('system.health.checks', ['queue']);
        config::set('system.queue.default', 'redis');

        $redis = new fake_redis();
        queue::set_driver(new redis_queue('default', $redis));

        $this->assertSame([200, ['status' => 'ok', 'queue' => 'ok']], health::response());

        $redis->rPush('mucrm:queue:faturas', (string) json_encode(['id' => 'a', 'queue' => 'faturas', 'payload' => '{}', 'available_at' => time() - 900]));

        [$code, $body] = health::response(true);

        $this->assertSame(200, $code);
        $this->assertSame('degraded', $body['status']);
        $this->assertSame('alerta', $body['queue']);
        $this->assertSame(1, $body['checks']['queue']['size']);
        $this->assertGreaterThanOrEqual(900, $body['checks']['queue']['oldest_age_seconds']);
        $this->assertStringContainsString('limite 300s', $body['checks']['queue']['message']);

        // Limite maior (ou 0, desligado): volta a ok.
        config::set('system.health.queue_max_delay_seconds', 3600);
        $this->assertSame('ok', health::response()[1]['queue']);

        config::set('system.health.queue_max_delay_seconds', 0);
        $this->assertSame('ok', health::response()[1]['queue']);
    }

    public function test_queue_check_without_database_or_stats_is_skipped(): void
    {
        config::set('system.health.checks', ['queue']);

        // Fila no banco, sem banco configurado: não aparece.
        $this->assertSame([200, ['status' => 'ok']], health::response());

        // Driver que não sabe dar estatísticas: também não aparece.
        config::set('system.queue.default', 'sqs');
        queue::set_driver(new class implements \MUCRM\engine\queue\queue_driver {
            public function push(\MUCRM\engine\queue\job $job, int $delay = 0): bool { return true; }
            public function reserve(?string $queueName): ?object { return null; }
            public function delete(object $jobRow): void {}
            public function release(object $jobRow, int $delaySeconds, string $error): void {}
            public function fail(object $jobRow, string $error): bool { return true; }
        });
        $this->assertSame([200, ['status' => 'ok']], health::response());

        // Driver que dá estatísticas mas caiu: falha.
        queue::set_driver(new metrics_stats_driver(null));
        $this->assertSame([503, ['status' => 'down', 'queue' => 'falhou']], health::response());
    }

    // ─── Token do detalhe ────────────────────────────────────────────────────

    public function test_detail_token(): void
    {
        $this->assertFalse(health::authorized(['HTTP_AUTHORIZATION' => 'Bearer qualquer'], []));

        config::set('system.health.token', 'token-do-monitor');

        $this->assertTrue(health::authorized(['HTTP_AUTHORIZATION' => 'Bearer token-do-monitor'], []));
        $this->assertTrue(health::authorized(['HTTP_X_HEALTH_TOKEN' => 'token-do-monitor'], []));
        $this->assertTrue(health::authorized([], ['token' => 'token-do-monitor']));
        $this->assertFalse(health::authorized(['HTTP_X_HEALTH_TOKEN' => 'outro'], []));
        $this->assertFalse(health::authorized([], []));
    }
}
