<?php

namespace MUCRM\Tests\http;

use MUCRM\engine\cache\file_cache;
use MUCRM\engine\http\idempotency;
use MUCRM\engine\http\middleware\idempotency as idempotency_middleware;
use PHPUnit\Framework\TestCase;

/**
 * Idempotência HTTP: fingerprint, pending e replay.
 */
class idempotency_test extends TestCase
{
    private file_cache $store;

    protected function setUp(): void
    {
        parent::setUp();
        idempotency::flush_for_test();
        $this->store = new file_cache('phpunit_idempotency');
        idempotency::set_store($this->store);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/api/orders';
        unset($_SERVER['HTTP_IDEMPOTENCY_KEY']);
    }

    protected function tearDown(): void
    {
        idempotency::flush_for_test();
        parent::tearDown();
    }

    public function test_fingerprint_changes_with_body(): void
    {
        $a = idempotency::fingerprint('POST', '/api/orders', '{"a":1}');
        $b = idempotency::fingerprint('POST', '/api/orders', '{"a":2}');

        $this->assertNotSame($a, $b);
    }

    public function test_begin_stores_pending_and_blocks_second(): void
    {
        $fp  = idempotency::fingerprint('POST', '/api/orders', '{}');
        $key = 'key-' . uniqid('', true);
        $this->store->forget(idempotency::cache_key($key));

        $this->assertTrue(idempotency::begin($key, $fp));
        $this->assertFalse($this->store->add_seconds(
            idempotency::cache_key($key),
            ['status' => 'pending'],
            60
        ));

        $stored = idempotency::get($key);
        $this->assertSame('pending', $stored['status'] ?? null);
    }

    public function test_middleware_passes_without_key(): void
    {
        $mw = new idempotency_middleware();

        $this->assertTrue($mw->handle());
    }

    public function test_middleware_passes_on_get(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['HTTP_IDEMPOTENCY_KEY'] = 'k';

        $mw = new idempotency_middleware();

        $this->assertTrue($mw->handle());
    }

    public function test_completed_record_can_be_read_for_replay(): void
    {
        $fp = idempotency::fingerprint('POST', '/api/orders', '{}');
        $this->store->set_seconds(idempotency::cache_key('done-1'), [
            'status'      => 'completed',
            'fingerprint' => $fp,
            'code'        => 201,
            'body'        => '{"ok":true}',
            'headers'     => ['Content-Type' => 'application/json'],
        ], 60);

        $record = idempotency::get('done-1');

        $this->assertSame('completed', $record['status']);
        $this->assertSame(201, $record['code']);
        $this->assertSame('{"ok":true}', $record['body']);
    }
}
