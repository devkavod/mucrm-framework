<?php

namespace MUCRM\Tests\telemetry;

use MUCRM\engine\http\http;
use MUCRM\engine\support\request_context;
use MUCRM\engine\telemetry\array_exporter;
use MUCRM\engine\telemetry\tracer;
use MUCRM\engine\testing\http_fake;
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

    public function test_queue_job_span_name(): void
    {
        tracer::set_exporter($this->exporter);
        request_context::start('job-req');

        tracer::measure('queue.job', fn () => null, ['code.function' => 'App\\Job']);

        $jobs = $this->exporter->named('queue.job');
        $this->assertCount(1, $jobs);
        $this->assertSame('App\\Job', $jobs[0]->attributes['code.function'] ?? null);
    }
}
