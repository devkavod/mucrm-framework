<?php

namespace MUCRM\Tests\telemetry;

use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\core\config;
use MUCRM\engine\queue\job;
use MUCRM\engine\queue\queue;
use MUCRM\engine\queue\queue_driver;
use MUCRM\engine\queue\reports_queue_stats;
use MUCRM\engine\telemetry\metrics;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * metrics: contadores, histogramas e valores atuais, guardados no store e mostrados no
 * formato texto do Prometheus.
 */
class metrics_test extends TestCase
{
    /** @var array<string, mixed> */
    private array $saved = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['system.metrics', 'system.queue.default'] as $key) {
            $this->saved[$key] = config::get($key);
        }

        config::set('system.metrics', ['enabled' => true, 'token' => 'segredo-do-prometheus']);
        cache_manager::use_array_stores(true);
        metrics::enable(null);
        metrics::reset();
        queue::set_driver(new metrics_stats_driver([]));
    }

    protected function tearDown(): void
    {
        metrics::reset();
        metrics::enable(null);
        queue::set_driver(null);
        cache_manager::use_array_stores(false);

        foreach ($this->saved as $key => $value) {
            config::set($key, $value);
        }

        parent::tearDown();
    }

    public function test_disabled_measures_nothing(): void
    {
        config::set('system.metrics.enabled', false);

        metrics::increment('pedidos_criados_total');
        metrics::timing('erp_resposta_ms', 120);
        metrics::gauge('carrinhos_abertos', 3);

        $this->assertTrue(metrics::flush());
        $this->assertSame('', metrics::render());
        $this->assertFalse(metrics::intercept('GET', '/metrics'));
    }

    public function test_enabled_reads_env_style_strings(): void
    {
        config::set('system.metrics.enabled', 'true');
        $this->assertTrue(metrics::enabled());

        config::set('system.metrics.enabled', '0');
        $this->assertFalse(metrics::enabled());

        metrics::enable(true);
        $this->assertTrue(metrics::enabled());
    }

    public function test_counter_sums_by_labels_and_renders_in_prometheus_format(): void
    {
        metrics::increment('pedidos_criados_total', ['canal' => 'site']);
        metrics::increment('pedidos_criados_total', ['canal' => 'site']);
        metrics::increment('pedidos_criados_total', ['canal' => 'loja']);
        metrics::increment('faturas_emitidas_total', [], 2.5);
        metrics::flush();

        $this->assertSame(
            "# TYPE mucrm_faturas_emitidas_total counter\n"
            . "mucrm_faturas_emitidas_total 2.5\n"
            . "# TYPE mucrm_pedidos_criados_total counter\n"
            . "mucrm_pedidos_criados_total{canal=\"loja\"} 1\n"
            . "mucrm_pedidos_criados_total{canal=\"site\"} 2\n",
            metrics::render()
        );
    }

    public function test_label_order_does_not_create_another_series(): void
    {
        metrics::increment('pedidos_total', ['canal' => 'site', 'uf' => 'SP']);
        metrics::increment('pedidos_total', ['uf' => 'SP', 'canal' => 'site']);
        metrics::flush();

        $this->assertStringContainsString("mucrm_pedidos_total{canal=\"site\",uf=\"SP\"} 2\n", metrics::render());
        $this->assertCount(1, metrics::snapshot()['counters']);
    }

    public function test_histogram_buckets_are_cumulative_with_inf_sum_and_count(): void
    {
        config::set('system.metrics.buckets', [100, 10, 50]);

        metrics::timing('erp_resposta_ms', 5, ['operacao' => 'estoque']);
        metrics::timing('erp_resposta_ms', 40, ['operacao' => 'estoque']);
        metrics::timing('erp_resposta_ms', 70.5, ['operacao' => 'estoque']);
        metrics::timing('erp_resposta_ms', 900, ['operacao' => 'estoque']);
        metrics::flush();

        $this->assertSame(
            "# TYPE mucrm_erp_resposta_ms histogram\n"
            . "mucrm_erp_resposta_ms_bucket{operacao=\"estoque\",le=\"10\"} 1\n"
            . "mucrm_erp_resposta_ms_bucket{operacao=\"estoque\",le=\"50\"} 2\n"
            . "mucrm_erp_resposta_ms_bucket{operacao=\"estoque\",le=\"100\"} 3\n"
            . "mucrm_erp_resposta_ms_bucket{operacao=\"estoque\",le=\"+Inf\"} 4\n"
            . "mucrm_erp_resposta_ms_sum{operacao=\"estoque\"} 1015.5\n"
            . "mucrm_erp_resposta_ms_count{operacao=\"estoque\"} 4\n",
            metrics::render()
        );
    }

    public function test_default_buckets(): void
    {
        metrics::timing('consulta_ms', 3);
        metrics::flush();

        $text = metrics::render();

        foreach (metrics::BUCKETS as $limit) {
            $this->assertStringContainsString("mucrm_consulta_ms_bucket{le=\"{$limit}\"} 1\n", $text);
        }
    }

    public function test_gauge_keeps_the_last_value(): void
    {
        metrics::gauge('carrinhos_abertos', 10);
        metrics::flush();
        metrics::gauge('carrinhos_abertos', 7);
        metrics::flush();

        $this->assertSame("# TYPE mucrm_carrinhos_abertos gauge\nmucrm_carrinhos_abertos 7\n", metrics::render());
    }

    public function test_two_requests_add_up_in_the_store(): void
    {
        metrics::increment('pedidos_total');
        metrics::timing('pedido_ms', 20);
        $this->assertTrue(metrics::flush());

        // A segunda requisição (outro processo) só tem o próprio buffer.
        metrics::increment('pedidos_total', [], 3);
        metrics::timing('pedido_ms', 2000);
        $this->assertTrue(metrics::flush());

        $data = metrics::snapshot();

        $this->assertSame(4.0, (float) $data['counters']['pedidos_total']['value']);
        $this->assertSame(2, $data['histograms']['pedido_ms']['count']);
        $this->assertEqualsWithDelta(2020.0, $data['histograms']['pedido_ms']['sum'], 0.001);
        $this->assertSame(1, $data['histograms']['pedido_ms']['buckets']['25']);
        $this->assertSame(2, $data['histograms']['pedido_ms']['buckets']['2500']);
    }

    public function test_flush_without_the_lock_keeps_the_buffer_for_later(): void
    {
        $store = cache_manager::store('metrics');
        $this->assertTrue($store->add_seconds('metrics:lock', 1, 30));

        metrics::increment('pedidos_total');
        $this->assertFalse(metrics::flush());
        $this->assertSame([], metrics::snapshot()['counters']);

        $store->forget('metrics:lock');
        metrics::increment('pedidos_total');
        $this->assertTrue(metrics::flush());

        $this->assertSame(2.0, (float) metrics::snapshot()['counters']['pedidos_total']['value']);
    }

    public function test_flush_releases_the_lock(): void
    {
        metrics::increment('pedidos_total');
        metrics::flush();

        $this->assertTrue(cache_manager::store('metrics')->add_seconds('metrics:lock', 1, 5));
    }

    public function test_label_values_are_escaped(): void
    {
        metrics::increment('erros_total', ['mensagem' => "Cliente \"VIP\"\nlinha\\2", 'ativo' => true, 'vazio' => null]);
        metrics::flush();

        $this->assertStringContainsString(
            'mucrm_erros_total{ativo="true",mensagem="Cliente \"VIP\"\nlinha\\\\2",vazio=""} 1',
            metrics::render()
        );
    }

    /** @return array<string, array{string}> */
    public static function bad_metric_names(): array
    {
        return [
            'espaço'       => ['pedidos total'],
            'começa com 1' => ['1pedidos'],
            'hífen'        => ['pedidos-total'],
            'vazio'        => [''],
            'chave'        => ['pedidos{a="b"}'],
        ];
    }

    #[DataProvider('bad_metric_names')]
    public function test_invalid_metric_name_is_refused(string $name): void
    {
        $this->expectException(\InvalidArgumentException::class);
        metrics::increment($name);
    }

    /** @return array<string, array{array<int|string, mixed>}> */
    public static function bad_labels(): array
    {
        return [
            'reservado'    => [['__name__' => 'x']],
            'hífen'        => [['canal-venda' => 'x']],
            'numérico'     => [['x']],
            'começa com 1' => [['1canal' => 'x']],
        ];
    }

    #[DataProvider('bad_labels')]
    public function test_invalid_label_is_refused(array $labels): void
    {
        $this->expectException(\InvalidArgumentException::class);
        metrics::timing('pedido_ms', 1, $labels);
    }

    public function test_prefix_comes_from_config(): void
    {
        config::set('system.metrics.prefix', 'loja_');
        metrics::increment('pedidos_total');
        metrics::flush();

        $this->assertSame("# TYPE loja_pedidos_total counter\nloja_pedidos_total 1\n", metrics::render());

        config::set('system.metrics.prefix', '');
        $this->assertStringStartsWith('# TYPE pedidos_total counter', metrics::render());
    }

    public function test_measure_returns_and_records_even_when_it_throws(): void
    {
        $this->assertSame(42, metrics::measure('calculo_frete_ms', fn () => 42, ['transportadora' => 'correios']));

        try {
            metrics::measure('calculo_frete_ms', function (): void {
                throw new \RuntimeException('CEP inválido');
            }, ['transportadora' => 'correios']);
            $this->fail('A exceção deveria passar.');
        } catch (\RuntimeException $e) {
            $this->assertSame('CEP inválido', $e->getMessage());
        }

        metrics::flush();
        $this->assertSame(2, metrics::snapshot()['histograms']['calculo_frete_ms{transportadora="correios"}']['count']);
    }

    public function test_reset_clears_store_and_buffer(): void
    {
        metrics::increment('pedidos_total');
        metrics::flush();
        metrics::increment('pedidos_total');

        metrics::reset();
        metrics::flush();

        $this->assertSame('', metrics::render());
    }

    public function test_render_adds_queue_size_and_delay_read_now(): void
    {
        queue::set_driver(new metrics_stats_driver([
            'default'  => ['size' => 4, 'delayed' => 1, 'reserved' => 0, 'oldest_age_seconds' => 900],
            'faturas'  => ['size' => 0, 'delayed' => 0, 'reserved' => 2, 'oldest_age_seconds' => 0],
        ]));

        $text = metrics::render();

        $this->assertStringContainsString(
            "# TYPE mucrm_queue_oldest_job_age_seconds gauge\n"
            . "mucrm_queue_oldest_job_age_seconds{queue=\"default\"} 900\n"
            . "mucrm_queue_oldest_job_age_seconds{queue=\"faturas\"} 0\n"
            . "# TYPE mucrm_queue_size gauge\n"
            . "mucrm_queue_size{queue=\"default\"} 4\n"
            . "mucrm_queue_size{queue=\"faturas\"} 0\n",
            $text
        );

        // Lido na hora: nada disso foi gravado no store.
        $this->assertSame([], metrics::snapshot()['gauges']);
    }

    public function test_queue_that_fails_does_not_break_the_scrape(): void
    {
        queue::set_driver(new metrics_stats_driver(null));
        metrics::increment('pedidos_total');
        metrics::flush();

        $this->assertSame("# TYPE mucrm_pedidos_total counter\nmucrm_pedidos_total 1\n", metrics::render());
    }

    public function test_token_is_required_and_compared(): void
    {
        $this->assertTrue(metrics::authorized(['HTTP_AUTHORIZATION' => 'Bearer segredo-do-prometheus'], []));
        $this->assertTrue(metrics::authorized(['REDIRECT_HTTP_AUTHORIZATION' => 'bearer segredo-do-prometheus'], []));
        $this->assertTrue(metrics::authorized([], ['token' => 'segredo-do-prometheus']));
        $this->assertFalse(metrics::authorized(['HTTP_AUTHORIZATION' => 'Bearer outro'], []));
        $this->assertFalse(metrics::authorized(['HTTP_AUTHORIZATION' => 'Basic segredo-do-prometheus'], []));
        $this->assertFalse(metrics::authorized([], ['token' => ['segredo-do-prometheus']]));
        $this->assertFalse(metrics::authorized([], []));

        // Sem token configurado, ninguém passa (nem com token vazio).
        config::set('system.metrics.token', '');
        $this->assertFalse(metrics::authorized(['HTTP_AUTHORIZATION' => 'Bearer '], ['token' => '']));
    }

    public function test_intercept_only_answers_get_and_head_on_metrics_without_project_route(): void
    {
        $this->assertFalse(metrics::intercept('POST', '/metrics'));
        $this->assertFalse(metrics::intercept('GET', '/metrics/extra'));
        $this->assertFalse(metrics::intercept('GET', '/metrics', ['GET' => ['^/metrics$' => ['uri' => '/metrics']]]));
    }
}

/**
 * Driver de fila que só sabe dizer as estatísticas (null: o Redis caiu).
 */
final class metrics_stats_driver implements queue_driver, reports_queue_stats
{
    public function __construct(private ?array $stats)
    {
    }

    public function stats(): array
    {
        if ($this->stats === null) {
            throw new \RuntimeException('Conexão recusada');
        }

        return $this->stats;
    }

    public function push(job $job, int $delay = 0): bool
    {
        return true;
    }

    public function reserve(?string $queueName): ?object
    {
        return null;
    }

    public function delete(object $jobRow): void
    {
    }

    public function release(object $jobRow, int $delaySeconds, string $error): void
    {
    }

    public function fail(object $jobRow, string $error): bool
    {
        return true;
    }
}
