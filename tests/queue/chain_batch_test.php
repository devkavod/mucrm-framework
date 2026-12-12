<?php

namespace MUCRM\Tests\queue;

use InvalidArgumentException;
use MUCRM\engine\cache\file_cache;
use MUCRM\engine\core\config;
use MUCRM\engine\queue\batch;
use MUCRM\engine\queue\job;
use MUCRM\engine\queue\queue;
use MUCRM\engine\queue\queue_driver;
use MUCRM\engine\queue\worker;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

/**
 * Cadeia e lote: liberação do próximo job, interrupção em falha, progresso do lote.
 */
class chain_batch_test extends TestCase
{
    private file_cache $store;

    private capturing_queue_driver $driver;

    protected function setUp(): void
    {
        parent::setUp();

        if (!config('system.app_key')) {
            config::set('system.app_key', 'test-key-chain-batch-hmac');
        }

        $this->store = new file_cache('phpunit_queue_batch');
        batch::set_store($this->store);

        $this->driver = new capturing_queue_driver();
        queue::set_driver($this->driver);
    }

    protected function tearDown(): void
    {
        queue::set_driver(null);
        batch::set_store(null);
        parent::tearDown();
    }

    public function test_chain_empty_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);
        queue::chain([]);
    }

    public function test_chain_dispatch_pushes_only_first_with_remainder(): void
    {
        $ok = queue::chain([
            new chain_probe_job(['step' => 'a']),
            new chain_probe_job(['step' => 'b']),
            new chain_probe_job(['step' => 'c']),
        ])->dispatch();

        $this->assertTrue($ok);
        $this->assertCount(1, $this->driver->pushed);

        $first = $this->driver->pushed[0];
        $this->assertSame(chain_probe_job::class, get_class($first));
        $this->assertSame(['step' => 'a'], $first->payload());
        $this->assertSame([
            ['job' => chain_probe_job::class, 'data' => ['step' => 'b']],
            ['job' => chain_probe_job::class, 'data' => ['step' => 'c']],
        ], $first->chain);

        $body = queue::serialize_job($first);
        $this->assertArrayHasKey('chain', $body);
        $this->assertSame($body['mac'], queue::sign_payload($body));
    }

    public function test_success_releases_next_chain_job(): void
    {
        $payload = [
            'job'  => chain_probe_job::class,
            'data' => ['step' => 'a'],
            'chain' => [
                ['job' => chain_probe_job::class, 'data' => ['step' => 'b']],
                ['job' => chain_probe_job::class, 'data' => ['step' => 'c']],
            ],
            'created_at' => time(),
        ];
        $payload['mac'] = queue::sign_payload($payload);

        $worker = new worker(null, $this->driver);
        (new ReflectionMethod(worker::class, 'after_success'))->invoke($worker, $payload);

        $this->assertCount(1, $this->driver->pushed);
        $next = $this->driver->pushed[0];
        $this->assertSame(['step' => 'b'], $next->payload());
        $this->assertSame([
            ['job' => chain_probe_job::class, 'data' => ['step' => 'c']],
        ], $next->chain);
    }

    public function test_final_failure_does_not_release_chain(): void
    {
        $payload = [
            'job'  => chain_probe_job::class,
            'data' => ['step' => 'a'],
            'chain' => [
                ['job' => chain_probe_job::class, 'data' => ['step' => 'b']],
            ],
            'created_at' => time(),
        ];
        $payload['mac'] = queue::sign_payload($payload);

        $row = (object) [
            'id'       => 1,
            'queue'    => 'default',
            'payload'  => json_encode($payload),
            'attempts' => 3,
        ];

        $job = new chain_probe_job(['step' => 'a']);
        $job->tries = 3;

        $worker = new worker(null, $this->driver);
        (new ReflectionMethod(worker::class, 'handle_failure'))->invoke(
            $worker,
            $row,
            new RuntimeException('quebra'),
            $job
        );

        $this->assertCount(1, $this->driver->fails);
        $this->assertCount(0, $this->driver->pushed);
    }

    public function test_batch_tracks_finished_failed_and_closed(): void
    {
        $lote = queue::batch([
            new chain_probe_job(['n' => 1]),
            new chain_probe_job(['n' => 2]),
            new chain_probe_job(['n' => 3]),
        ])->name('import')->dispatch();

        $this->assertSame('import', $lote->name());
        $this->assertSame(3, $lote->total());
        $this->assertSame(3, $lote->pending());
        $this->assertSame(0.0, $lote->progress());
        $this->assertFalse($lote->closed());
        $this->assertCount(3, $this->driver->pushed);

        foreach ($this->driver->pushed as $job) {
            $this->assertSame($lote->id(), $job->batchId);
        }

        batch::record_finished($lote->id());
        batch::record_finished($lote->id());
        batch::record_failed($lote->id());

        $fresh = batch::find($lote->id());
        $this->assertNotNull($fresh);
        $this->assertSame(2, $fresh->finished());
        $this->assertSame(1, $fresh->failed());
        $this->assertSame(0, $fresh->pending());
        $this->assertTrue($fresh->closed());
        $this->assertSame(100.0, $fresh->progress());
    }

    public function test_batch_empty_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);
        queue::batch([]);
    }

    public function test_sign_payload_includes_batch_id(): void
    {
        $base = [
            'job'        => chain_probe_job::class,
            'data'       => [],
            'created_at' => 1,
        ];
        $with = $base + ['batch_id' => 'abc'];

        $this->assertNotSame(queue::sign_payload($base), queue::sign_payload($with));
        $this->assertSame(queue::sign_payload($with), queue::sign_payload($with));
    }
}

/**
 * Job mínimo para cadeia/lote nos testes.
 */
class chain_probe_job extends job
{
    public function handle(): void
    {
    }
}

/**
 * Driver que só registra pushes (e falhas) em memória.
 */
class capturing_queue_driver implements queue_driver
{
    /** @var list<job> */
    public array $pushed = [];

    /** @var list<object> */
    public array $fails = [];

    public function push(job $job, int $delay = 0): bool
    {
        $this->pushed[] = $job;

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
        $this->fails[] = $jobRow;

        return true;
    }
}
