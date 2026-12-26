<?php

namespace MUCRM\Tests\queue;

use MUCRM\engine\cache\array_cache;
use MUCRM\engine\core\config;
use MUCRM\engine\database\connection;
use MUCRM\engine\queue\batch;
use MUCRM\engine\queue\database_queue;
use MUCRM\engine\queue\failed_jobs;
use MUCRM\engine\queue\job;
use MUCRM\engine\queue\queue;
use MUCRM\engine\queue\redis_queue;
use MUCRM\engine\queue\worker;
use MUCRM\engine\support\request_context;
use MUCRM\engine\support\translator;
use MUCRM\engine\telemetry\tracer;
use MUCRM\shared\jobs\worker_fixture\scripted_job;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__ . '/fixtures/scripted_job.php';

/**
 * O que não pode se perder nem rodar duas vezes: job que derruba o processo, transação
 * esquecida, reserva vencida, cadeia interrompida, lote com o cache fora, dados que não
 * viram JSON. Nos dois drivers: banco (SQLite em memória) e Redis (fake_redis).
 */
#[RequiresPhpExtension('redis')]
class worker_reliability_test extends TestCase
{
    private PDO $pdo;

    private ?fake_redis $redis = null;

    private mixed $queueConfig = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (!config('system.app_key')) {
            config::set('system.app_key', 'test-key-worker-reliability');
        }

        $this->queueConfig = config::get('system.queue');
        scripted_job::reset();
        batch::set_store(new array_cache('queue_batch'));
        connection::flush();

        $this->pdo = new unlocked_sqlite('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('CREATE TABLE queue_jobs (
            id INTEGER PRIMARY KEY AUTOINCREMENT, queue VARCHAR(100) NOT NULL, signature VARCHAR(255) NULL UNIQUE,
            payload TEXT NOT NULL, attempts INTEGER NOT NULL DEFAULT 0, reserved_at TEXT NULL,
            available_at TEXT NOT NULL, created_at TEXT NOT NULL, last_error TEXT NULL
        )');
        $this->pdo->exec('CREATE TABLE queue_failed_jobs (
            id INTEGER PRIMARY KEY AUTOINCREMENT, queue VARCHAR(100) NOT NULL, payload TEXT NOT NULL,
            exception TEXT NOT NULL, failed_at TEXT NOT NULL
        )');
        $this->pdo->exec('CREATE TABLE invoices (id INTEGER PRIMARY KEY, number TEXT)');

        connection::swap_for_test($this->pdo);
    }

    protected function tearDown(): void
    {
        queue::set_driver(null);
        batch::set_store(null);
        connection::flush();
        config::set('system.queue', $this->queueConfig);
        tracer::flush_for_test();
        scripted_job::reset();

        parent::tearDown();
    }

    /** @return array<string, array{string}> */
    public static function stores(): array
    {
        return ['database' => ['database'], 'redis' => ['redis']];
    }

    private function use_store(string $store): void
    {
        $this->redis = $store === 'redis' ? new fake_redis() : null;

        queue::set_driver($this->redis !== null ? new redis_queue('default', $this->redis) : new database_queue());
    }

    private function work(): void
    {
        (new worker(null, queue::driver()))->work(['sleep' => 0, 'stop_when_empty' => true]);
    }

    private function waiting(): int
    {
        return array_sum(array_column(queue::driver()->stats(), 'size'));
    }

    /** Faz de conta que o retry_after passou. */
    private function expire_reservations(): void
    {
        if ($this->redis !== null) {
            foreach ($this->redis->zsets as $key => $members) {
                if (str_ends_with($key, ':reserved_at')) {
                    $this->redis->zsets[$key] = array_map(static fn (): float => 1.0, $members);
                }
            }

            return;
        }

        $this->pdo->exec("UPDATE queue_jobs SET reserved_at = '2020-01-01T00:00:00'");
    }

    // ─── Tentativas ──────────────────────────────────────────────────────────

    #[DataProvider('stores')]
    public function test_job_that_kills_the_process_stops_after_its_tries(string $store): void
    {
        $this->use_store($store);

        $job        = scripted_job::make('estoura-memoria');
        $job->tries = 2;
        queue::push($job);

        // Dois workers pegaram o job e morreram no meio: ninguém chamou release() nem fail().
        for ($i = 0; $i < 2; $i++) {
            $this->assertNotNull(queue::driver()->reserve(null));
            $this->expire_reservations();
        }

        $this->work();

        $this->assertSame([], scripted_job::$ran, 'O job rodou uma terceira vez.');
        $this->assertSame(1, failed_jobs::count());
        $this->assertStringContainsString('já usou as 2 tentativa(s)', failed_jobs::all()[0]['error']);
        $this->assertStringContainsString('já usou as 2 tentativa(s)', scripted_job::$failures[0]);
    }

    #[DataProvider('stores')]
    public function test_settings_changed_on_the_instance_reach_the_worker(string $store): void
    {
        $this->use_store($store);

        $seen = [];
        $job  = scripted_job::make('importar', static function (scripted_job $job) use (&$seen): void {
            $seen[] = [$job->tries, $job->timeout, $job->backoff, $job->queue];

            throw new RuntimeException('de novo');
        });
        $job->tries   = 3;
        $job->timeout = 45;
        $job->backoff = [0, 0];
        $job->queue   = 'importacoes';

        queue::push($job);
        $this->work();

        $this->assertSame(array_fill(0, 3, [3, 45, [0, 0], 'importacoes']), $seen);
        $this->assertSame(1, failed_jobs::count());
    }

    public function test_settings_are_signed_without_changing_the_signature_3_49_checks(): void
    {
        $job          = scripted_job::make('importar');
        $job->timeout = 45;
        $body         = queue::serialize_job($job);

        $this->assertTrue(queue::verify_payload($body, $body['mac']));
        $this->assertSame(self::mac_3_49($body), $body['mac'], 'um worker 3.49 recusaria o job');

        $changed                       = $body;
        $changed['options']['timeout'] = 0;
        $this->assertFalse(queue::verify_payload($changed, $changed['mac']));

        $unsigned = $body;
        unset($unsigned['extra_mac']);
        $this->assertFalse(queue::verify_payload($unsigned, $unsigned['mac']));
    }

    // ─── Jobs já na fila antes da atualização ────────────────────────────────

    /** A assinatura exatamente como a 3.49.1 calculava. */
    private static function mac_3_49(array $body): string
    {
        $signed = ['job' => $body['job'], 'data' => $body['data'], 'created_at' => $body['created_at']];

        foreach (['request_id', 'chain', 'batch_id'] as $key) {
            if (array_key_exists($key, $body)) {
                $signed[$key] = $body[$key];
            }
        }

        return hash_hmac('sha256', json_encode($signed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), (string) config('system.app_key'));
    }

    #[DataProvider('stores')]
    public function test_job_queued_by_3_49_still_runs(string $store): void
    {
        $this->use_store($store);

        $body = ['job' => scripted_job::class, 'data' => ['name' => 'antigo'], 'tries' => 1, 'created_at' => time(), 'request_id' => 'req-1',
            'chain' => [['job' => scripted_job::class, 'data' => ['name' => 'antigo-2']]]];
        $body['mac'] = self::mac_3_49($body);
        $payload     = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($this->redis !== null) {
            // Fila com nome próprio e sem o conjunto mucrm:queues, que ainda não existia.
            $this->redis->rPush('mucrm:queue:faturas', json_encode(['id' => 'abc', 'queue' => 'faturas', 'payload' => $payload, 'signature' => null, 'attempts' => 0, 'available_at' => time()]));
        } else {
            $this->pdo->prepare("INSERT INTO queue_jobs (queue, payload, attempts, available_at, created_at) VALUES ('faturas', ?, 0, ?, ?)")
                ->execute([$payload, date('Y-m-d\TH:i:s'), date('Y-m-d\TH:i:s')]);
        }

        $this->work();

        $this->assertSame(['antigo', 'antigo-2'], scripted_job::$ran);
        $this->assertSame(0, failed_jobs::count());
    }

    // ─── Transação esquecida ─────────────────────────────────────────────────

    #[DataProvider('stores')]
    public function test_transaction_left_open_is_rolled_back_and_the_job_fails(string $store): void
    {
        $this->use_store($store);

        queue::push(scripted_job::make('sem-commit', static function (): void {
            $db = connection::get_instance();
            $db->beginTransaction();
            $db->exec("INSERT INTO invoices (number) VALUES ('NF-1')");
        }));
        queue::push(scripted_job::make('seguinte', static function (): void {
            connection::get_instance()->exec("INSERT INTO invoices (number) VALUES ('NF-2')");
        }));

        $this->work();

        $this->assertFalse($this->pdo->inTransaction());
        $this->assertSame(['NF-2'], $this->pdo->query('SELECT number FROM invoices')->fetchAll(PDO::FETCH_COLUMN));
        $this->assertSame(['sem-commit', 'seguinte'], scripted_job::$ran);
        $this->assertSame(1, failed_jobs::count());
        $this->assertStringContainsString('transação aberta', failed_jobs::all()[0]['error']);
        $this->assertSame(0, $this->waiting());
    }

    #[DataProvider('stores')]
    public function test_exception_inside_a_transaction_does_not_undo_the_failure_record(string $store): void
    {
        $this->use_store($store);

        queue::push(scripted_job::make('quebra-no-meio', static function (): void {
            connection::get_instance()->beginTransaction();
            connection::get_instance()->exec("INSERT INTO invoices (number) VALUES ('NF-1')");

            throw new RuntimeException('quebrou');
        }));

        $this->work();

        $this->assertFalse($this->pdo->inTransaction());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM invoices')->fetchColumn());
        $this->assertSame(1, failed_jobs::count());
        $this->assertStringContainsString('quebrou', failed_jobs::all()[0]['error']);
    }

    // ─── Um job não enxerga o anterior ───────────────────────────────────────

    #[DataProvider('stores')]
    public function test_each_job_reads_from_the_replica_until_it_writes(string $store): void
    {
        $replica = new PDO('sqlite::memory:');
        $replica->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $replica->exec('CREATE TABLE invoices (id INTEGER PRIMARY KEY, number TEXT)');
        $replica->exec("INSERT INTO invoices VALUES (1, 'replica')");
        $this->pdo->exec("INSERT INTO invoices VALUES (1, 'primary')");
        connection::swap_for_test($this->pdo, [$replica]);
        $this->use_store($store);

        $seen = [];
        $read = static function () use (&$seen): void {
            $seen[] = connection::get_instance()->select('SELECT number FROM invoices WHERE id = 1')[0]->number;
        };

        queue::push(scripted_job::make('write', static function () use ($read): void {
            $read();
            connection::get_instance()->statement("INSERT INTO invoices VALUES (2, 'x')");
            $read();
        }));
        queue::push(scripted_job::make('read', $read));
        $this->work();

        $this->assertSame(['replica', 'primary', 'replica'], $seen, implode("\n", scripted_job::$failures));
    }

    public function test_each_job_starts_clean(): void
    {
        $this->use_store('database');

        $before = translator::get_locale();
        $seen   = [];

        queue::push(scripted_job::make('em-ingles', static function (): void {
            translator::set_locale('en');
            request_context::set('customer', 15);
        }));
        queue::push(scripted_job::make('depois', static function () use (&$seen): void {
            $seen = [translator::get_locale(), request_context::get('customer')];
        }));

        $this->work();

        $this->assertSame([(string) (config('system.locale') ?: 'pt_BR'), null], $seen);
        $this->assertSame($before, translator::get_locale());
    }

    public function test_job_continues_the_trace_of_the_request(): void
    {
        $this->use_store('database');
        tracer::set_exporter(new \MUCRM\engine\telemetry\array_exporter());

        $request = tracer::start('GET /faturas');
        $trace   = explode('-', (string) tracer::traceparent())[1];
        $inside  = [];
        $record  = static function () use (&$inside): void {
            $inside[] = explode('-', (string) tracer::traceparent())[1];
        };

        queue::push(scripted_job::make('emitir-nota', $record));
        tracer::end($request);
        queue::push(scripted_job::make('sem-requisicao', $record));

        $this->work();

        $this->assertSame(0, failed_jobs::count());
        $this->assertSame($trace, $inside[0]);
        $this->assertNotSame($trace, $inside[1], 'o job seguinte herdou o trace do anterior');
    }

    // ─── Reserva ─────────────────────────────────────────────────────────────

    #[DataProvider('stores')]
    public function test_long_job_is_not_taken_by_another_worker(string $store): void
    {
        $this->use_store($store);
        config::set('system.queue.retry_after', 1);

        $other = 'não rodou';
        $job   = scripted_job::make('fechar-mes', static function () use (&$other): void {
            // Mais que o retry_after: sem a reserva maior, o outro worker levaria o job.
            sleep(3);
            $other = queue::driver()->reserve(null);
        });
        $job->timeout = 600;

        queue::push($job);
        $this->work();

        $this->assertNull($other);
        $this->assertSame(['fechar-mes'], scripted_job::$ran);
        $this->assertSame(0, $this->waiting());
    }

    #[DataProvider('stores')]
    public function test_worker_that_lost_the_reservation_does_not_touch_the_job(string $store): void
    {
        $this->use_store($store);
        queue::push(scripted_job::make('nota'));

        $late = queue::driver()->reserve(null);
        $this->expire_reservations();
        $current = queue::driver()->reserve(null);

        $this->assertSame((string) $late->id, (string) $current->id);

        queue::driver()->delete($late);
        queue::driver()->release($late, 0, 'tarde demais');
        $this->assertFalse(queue::driver()->fail($late, 'tarde demais'));

        $this->assertSame(1, array_sum(array_column(queue::driver()->stats(), 'reserved')), 'o job do outro worker sumiu');
        $this->assertSame(0, failed_jobs::count());

        queue::driver()->delete($current);
        $this->assertSame(0, array_sum(array_column(queue::driver()->stats(), 'reserved')));
        $this->assertSame(0, $this->waiting());
    }

    // ─── Dados do job ────────────────────────────────────────────────────────

    #[DataProvider('stores')]
    public function test_data_that_is_not_utf8_is_an_error_when_queueing(string $store): void
    {
        $this->use_store($store);

        $job         = new scripted_job(['name' => 'anexo', 'content' => "\xFF\xD8\xFF"]);
        $job->unique = true;

        try {
            queue::push($job);
            $this->fail('entrou na fila com dados que não viram JSON');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString(scripted_job::class, $e->getMessage());
        }

        $this->assertSame([], queue::driver()->stats());

        if ($this->redis !== null) {
            $this->assertSame([], $this->redis->strings, 'a marca de job único ficou para trás');
        }
    }

    #[DataProvider('stores')]
    public function test_objects_in_the_data_keep_the_signature_valid(string $store): void
    {
        $this->use_store($store);

        $received = null;

        scripted_job::$scripts['com-objeto'] = static function (scripted_job $job) use (&$received): void {
            $received = $job->payload();
        };

        queue::push(new scripted_job(['name' => 'com-objeto', 'customer' => (object) ['id' => 7, 'tags' => (object) []], 'rate' => 5.0]));
        $this->work();

        $this->assertSame(0, failed_jobs::count());
        $this->assertSame(['id' => 7, 'tags' => []], $received['customer']);
    }

    #[DataProvider('stores')]
    public function test_long_error_is_not_cut_in_the_middle_of_a_character(string $store): void
    {
        $this->use_store($store);

        // Cada 'ã' tem 2 bytes; com um 'x' a mais ou a menos, um dos cortes cai no meio.
        queue::push(scripted_job::make('erro-longo-1', static fn () => throw new RuntimeException(str_repeat('ã', 5000))));
        queue::push(scripted_job::make('erro-longo-2', static fn () => throw new RuntimeException('x' . str_repeat('ã', 5000))));
        $this->work();

        $this->assertSame(2, failed_jobs::count());

        foreach (failed_jobs::all() as $failed) {
            $this->assertTrue(mb_check_encoding($failed['exception'], 'UTF-8'));
        }
    }

    public function test_push_error_is_not_taken_for_a_repeated_job(): void
    {
        $this->use_store('database');
        $this->pdo->exec('DROP TABLE queue_jobs');

        $this->expectException(\PDOException::class);

        queue::push(scripted_job::make('nota'));
    }

    // ─── Cadeia ──────────────────────────────────────────────────────────────

    public function test_chain_whose_next_job_cannot_be_queued_is_resumed_by_retry(): void
    {
        $this->use_store('database');
        $this->pdo->exec("CREATE TRIGGER refuse_second BEFORE INSERT ON queue_jobs WHEN NEW.payload LIKE '%\"name\":\"segundo\"%' AND NEW.payload NOT LIKE '%\"name\":\"primeiro\"%' BEGIN SELECT RAISE(ABORT, 'disco cheio'); END");

        queue::chain([scripted_job::make('primeiro'), scripted_job::make('segundo'), scripted_job::make('terceiro')])->dispatch();
        $this->work();

        $this->assertSame(['primeiro'], scripted_job::$ran, 'o job que já tinha terminado rodou de novo');
        $this->assertSame(1, failed_jobs::count());

        $this->pdo->exec('DROP TRIGGER refuse_second');
        $this->assertSame(1, failed_jobs::retry_all());
        $this->work();

        $this->assertSame(['primeiro', 'segundo', 'terceiro'], scripted_job::$ran);
        $this->assertSame(0, failed_jobs::count());
    }

    #[DataProvider('stores')]
    public function test_chain_keeps_the_queue_and_settings_of_each_job(string $store): void
    {
        $this->use_store($store);

        $seen   = [];
        $second = scripted_job::make('segundo', static function (scripted_job $job) use (&$seen): void {
            $seen = [$job->queue, $job->tries];
        });
        $second->queue = 'relatorios';
        $second->tries = 7;

        queue::chain([scripted_job::make('primeiro'), $second])->dispatch();
        $this->work();

        $this->assertSame(['relatorios', 7], $seen);
    }

    // ─── Lote ────────────────────────────────────────────────────────────────

    #[DataProvider('stores')]
    public function test_job_does_not_run_again_when_the_batch_store_is_down(string $store): void
    {
        $this->use_store($store);

        queue::batch([scripted_job::make('nota-1'), scripted_job::make('nota-2')])->dispatch();
        batch::set_store(new broken_store());

        $this->work();

        $this->assertSame(['nota-1', 'nota-2'], scripted_job::$ran);
        $this->assertSame(0, failed_jobs::count());
        $this->assertSame(0, $this->waiting());
    }

    #[DataProvider('stores')]
    public function test_batch_callbacks_after_success(string $store): void
    {
        $this->use_store($store);

        $then        = scripted_job::make('publicar');
        $then->tries = 4;

        queue::batch([scripted_job::make('nota-1'), scripted_job::make('nota-2')])
            ->then($then)
            ->catch(scripted_job::make('avisar-erro'))
            ->finally(scripted_job::make('limpar'))
            ->dispatch();

        $this->work();

        $this->assertSame(['nota-1', 'nota-2', 'publicar', 'limpar'], scripted_job::$ran);
    }

    #[DataProvider('stores')]
    public function test_batch_callbacks_after_failure_and_retry(string $store): void
    {
        $this->use_store($store);

        $broken = true;
        $fails  = static function () use (&$broken): void {
            if ($broken) {
                throw new RuntimeException('sem conexão');
            }
        };

        $batch = queue::batch([scripted_job::make('nota-1', $fails), scripted_job::make('nota-2', $fails), scripted_job::make('nota-3')])
            ->then(scripted_job::make('publicar'))
            ->catch(scripted_job::make('avisar-erro'))
            ->finally(scripted_job::make('limpar'))
            ->dispatch();

        $this->work();

        // O catch entra uma vez só, mesmo com duas falhas.
        $this->assertSame(['nota-1', 'nota-2', 'nota-3', 'avisar-erro', 'limpar'], scripted_job::$ran);
        $this->assertSame([0, 1, 2], [$batch->refresh()->pending(), $batch->finished(), $batch->failed()]);

        $broken            = false;
        scripted_job::$ran = [];
        failed_jobs::retry_all();
        $this->assertSame([2, 1, 0], [$batch->refresh()->pending(), $batch->finished(), $batch->failed()]);

        $this->work();

        $ran = scripted_job::$ran;
        sort($ran);
        $this->assertSame(['nota-1', 'nota-2', 'publicar'], $ran);
        $this->assertSame([0, 3, 0], [$batch->refresh()->pending(), $batch->finished(), $batch->failed()]);
        $this->assertTrue($batch->closed());
    }

    #[DataProvider('stores')]
    public function test_batch_closes_when_a_unique_job_was_already_queued(string $store): void
    {
        $this->use_store($store);

        $unique = static function (): job {
            $job         = scripted_job::make('fechamento');
            $job->unique = true;

            return $job;
        };

        queue::push($unique());
        $batch = queue::batch([$unique(), scripted_job::make('nota')])->dispatch();
        $this->assertSame(1, $batch->total());

        $this->work();

        $this->assertTrue($batch->refresh()->closed());
        $this->assertSame(100.0, $batch->progress());
    }

    // ─── Redis ───────────────────────────────────────────────────────────────

    public function test_redis_job_left_halfway_by_a_dead_worker_returns_to_the_queue(): void
    {
        $this->use_store('redis');
        queue::push(scripted_job::make('nota'));

        // O worker tirou o job da fila e morreu antes de reservar.
        $raw = $this->redis->lPop('mucrm:queue:default');
        $this->redis->rPush('mucrm:queue:default:taking', $raw);

        $this->work();
        $this->assertSame([], scripted_job::$ran, 'ainda pode ser de um worker vivo');

        // Um minuto depois, em outro processo.
        foreach ($this->redis->strings as $key => $value) {
            if (str_starts_with($key, 'mucrm:queue_taking:')) {
                $this->redis->strings[$key] = (string) (time() - 60);
            }
        }

        queue::set_driver(new redis_queue('default', $this->redis));
        $this->work();

        $this->assertSame(['nota'], scripted_job::$ran);
        $this->assertSame([], $this->redis->lists['mucrm:queue:default:taking'] ?? []);
    }
}

/** Cache fora do ar. */
class broken_store extends \MUCRM\engine\cache\file_cache
{
    public function get($key)
    {
        throw new RuntimeException('cache fora do ar');
    }

    public function add_seconds(string $key, $value, int $seconds = 1): bool
    {
        throw new RuntimeException('cache fora do ar');
    }
}
