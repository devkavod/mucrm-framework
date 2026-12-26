<?php

namespace MUCRM\Tests\telemetry;

use MUCRM\engine\http\http;
use MUCRM\engine\support\request_context;
use MUCRM\engine\telemetry\array_exporter;
use MUCRM\engine\telemetry\tracer;
use MUCRM\engine\testing\http_fake;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Spans: sem exportador não faz nada; com array_exporter monta a árvore.
 */
class tracer_test extends TestCase
{
    private array_exporter $exporter;

    protected function setUp(): void
    {
        parent::setUp();
        tracer::flush_for_test();
        http_fake::clear();
        $this->exporter = new array_exporter();
    }

    protected function tearDown(): void
    {
        tracer::flush_for_test();
        http_fake::clear();
        request_context::end();
        parent::tearDown();
    }

    public function test_without_exporter_hooks_are_noop(): void
    {
        $span = tracer::start('http.request');
        $this->assertNull($span);
        $this->assertFalse(tracer::enabled());

        $value = tracer::measure('db.query', fn (): int => 7);
        $this->assertSame(7, $value);
    }

    public function test_nested_spans_share_trace_and_parent(): void
    {
        tracer::set_exporter($this->exporter);
        request_context::start('req-trace-1');

        $root = tracer::start('http.request');
        $this->assertNotNull($root);

        tracer::measure('db.query', fn () => true, ['db.statement' => 'SELECT 1']);
        tracer::measure('http.client', fn () => true, ['http.url' => 'https://x.test']);

        tracer::end($root);

        $names = array_map(fn ($s) => $s->name, $this->exporter->spans);
        $this->assertSame(['db.query', 'http.client', 'http.request'], $names);

        $db = $this->exporter->named('db.query')[0];
        $this->assertSame($root->traceId, $db->traceId);
        $this->assertSame($root->spanId, $db->parentSpanId);
        $this->assertGreaterThan(0, $root->duration_ms());
    }

    public function test_pending_request_opens_http_client_span_and_propagates_traceparent(): void
    {
        tracer::set_exporter($this->exporter);
        request_context::start('req-http-span');

        $root = tracer::start('http.request');
        http_fake::fake(['*' => ['body' => '{}', 'status' => 200]]);

        http::get('https://api.exemplo.com/ping');

        tracer::end($root);

        $this->assertNotEmpty($this->exporter->named('http.client'));
        $recorded = http_fake::recorded()[0];
        $this->assertArrayHasKey('traceparent', array_change_key_case($recorded['headers'], CASE_LOWER));
    }

    public function test_exporter_that_makes_requests_does_not_measure_itself(): void
    {
        request_context::start('req-loop');
        http_fake::fake(['*' => ['body' => '{}', 'status' => 200]]);

        $exporter = new class () implements \MUCRM\engine\telemetry\span_exporter {
            public int $calls = 0;

            public function export(array $spans): void
            {
                $this->calls++;
                http::post('https://spans.exemplo.com', ['name' => $spans[0]->name]);

                throw new \RuntimeException('coletor fora do ar');
            }
        };
        tracer::set_exporter($exporter);

        $this->assertSame(7, tracer::measure('db.query', static fn (): int => 7), 'o erro do coletor não chega na página');
        $this->assertSame(1, $exporter->calls);
    }

    public function test_address_is_kept_without_the_query_and_the_password(): void
    {
        tracer::set_exporter($this->exporter);
        http_fake::fake(['*' => ['body' => '{}', 'status' => 200]]);

        http::get('https://ana:segredo@api.exemplo.com/pedidos?token=abc');

        $this->assertSame('https://api.exemplo.com/pedidos', $this->exporter->named('http.client')[0]->attributes['http.url']);
        $this->assertSame('/reset', tracer::without_query('/reset?token=abc'));
        $this->assertSame('/perfil/@ana', tracer::without_query('/perfil/@ana'));
    }

    public function test_queue_job_span_name(): void
    {
        tracer::set_exporter($this->exporter);
        request_context::start('job-req');

        tracer::measure('queue.job', fn () => null, ['code.function' => 'App\\Job']);

        $jobs = $this->exporter->named('queue.job');
        $this->assertCount(1, $jobs);
        $this->assertSame('App\\Job', $jobs[0]->attributes['code.function'] ?? null);
    }

    // ─── traceparent recebido ────────────────────────────────────────────────

    private const TRACE  = '4bf92f3577b34da6a3ce929d0e0e4736';
    private const PARENT = '00f067aa0ba902b7';

    public function test_incoming_traceparent_continues_the_trace(): void
    {
        tracer::set_exporter($this->exporter);
        request_context::start('req-continua');

        $this->assertTrue(tracer::continue_from('00-' . self::TRACE . '-' . self::PARENT . '-01'));

        $root = tracer::start('http.request');
        tracer::measure('db.query', fn () => true);

        // Quem esta requisição chamar recebe o mesmo trace.
        $this->assertSame('00-' . self::TRACE . '-' . $root->spanId . '-01', tracer::traceparent());

        tracer::end($root);

        $this->assertSame(self::TRACE, $root->traceId);
        $this->assertSame(self::PARENT, $root->parentSpanId);
        $this->assertSame(self::TRACE, $this->exporter->named('db.query')[0]->traceId);
        $this->assertSame($root->spanId, $this->exporter->named('db.query')[0]->parentSpanId);
    }

    public function test_uppercase_and_future_version_are_accepted(): void
    {
        $this->assertSame([self::TRACE, self::PARENT], tracer::parse_traceparent('00-' . strtoupper(self::TRACE) . '-' . strtoupper(self::PARENT) . '-01'));
        $this->assertSame([self::TRACE, self::PARENT], tracer::parse_traceparent(' 00-' . self::TRACE . '-' . self::PARENT . '-00 '));
        // Versão futura pode trazer campos a mais depois das flags.
        $this->assertSame([self::TRACE, self::PARENT], tracer::parse_traceparent('01-' . self::TRACE . '-' . self::PARENT . '-01-extra'));
    }

    /** @return array<string, array{string}> */
    public static function invalid_traceparents(): array
    {
        $trace  = self::TRACE;
        $parent = self::PARENT;

        return [
            'vazio'               => [''],
            'lixo'                => ['qualquer-coisa'],
            'versão ff'           => ["ff-{$trace}-{$parent}-01"],
            'trace zerado'        => ['00-' . str_repeat('0', 32) . "-{$parent}-01"],
            'span zerado'         => ["00-{$trace}-" . str_repeat('0', 16) . '-01'],
            'trace curto'         => ['00-' . substr($trace, 1) . "-{$parent}-01"],
            'span longo'          => ["00-{$trace}-{$parent}0-01"],
            'não hexadecimal'     => ['00-' . str_repeat('z', 32) . "-{$parent}-01"],
            'v00 com campo extra' => ["00-{$trace}-{$parent}-01-extra"],
            'sem flags'           => ["00-{$trace}-{$parent}"],
        ];
    }

    #[DataProvider('invalid_traceparents')]
    public function test_invalid_traceparent_starts_a_new_trace(string $header): void
    {
        tracer::set_exporter($this->exporter);
        request_context::start('req-invalido');

        $this->assertNull(tracer::parse_traceparent($header));
        $this->assertFalse(tracer::continue_from($header));

        $root = tracer::start('http.request');
        tracer::end($root);

        $this->assertNotSame(self::TRACE, $root->traceId);
        $this->assertNull($root->parentSpanId);
    }

    public function test_forget_remote_ends_the_continuation(): void
    {
        tracer::set_exporter($this->exporter);
        tracer::continue_from('00-' . self::TRACE . '-' . self::PARENT . '-01');
        tracer::forget_remote();

        $root = tracer::start('http.request');
        tracer::end($root);

        $this->assertNotSame(self::TRACE, $root->traceId);
        $this->assertNull($root->parentSpanId);

        // null também esquece.
        tracer::continue_from('00-' . self::TRACE . '-' . self::PARENT . '-01');
        $this->assertFalse(tracer::continue_from(null));
    }

    public function test_without_exporter_continuing_costs_nothing(): void
    {
        $this->assertTrue(tracer::continue_from('00-' . self::TRACE . '-' . self::PARENT . '-01'));
        $this->assertNull(tracer::start('http.request'));
        $this->assertNull(tracer::traceparent());
    }
}
