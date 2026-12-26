<?php

namespace MUCRM\Tests\event;

use MUCRM\engine\core\config;
use MUCRM\engine\database\connection;
use MUCRM\engine\eloquent\container;
use MUCRM\engine\eloquent\model;
use MUCRM\engine\event\event;
use MUCRM\engine\event\run_listener_job;
use MUCRM\engine\queue\queue;
use MUCRM\engine\queue\redis_queue;
use MUCRM\engine\queue\worker;
use MUCRM\engine\testing\event_fake;
use MUCRM\Tests\console\console_case;
use MUCRM\Tests\queue\fake_redis;
use MUCRM\Tests\queue\unlocked_sqlite;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

/**
 * Listeners de event::dispatch(): ordem, fila, espera do commit, e o event_fake.
 */
class listener_test extends console_case
{
    /** @var list<array{string, array<int|string, mixed>}> [listener, dados] na ordem em que rodaram. */
    public static array $received = [];

    protected function setUp(): void
    {
        parent::setUp();

        self::$received = [];
        event::flush();
        connection::flush();
        connection::swap_for_test($pdo = new unlocked_sqlite('sqlite::memory:'));
        $pdo->exec('CREATE TABLE listener_customers (id INTEGER PRIMARY KEY, name TEXT)');
        $pdo->exec("INSERT INTO listener_customers VALUES (7, 'Ana')");
        container::set('db', connection::get_instance());

        if (!config('system.app_key')) {
            config::set('system.app_key', 'test-key-listeners');
        }
    }

    protected function tearDown(): void
    {
        event_fake::clear();
        event::flush();
        queue::set_driver(null);
        container::set('db', null);
        connection::flush();
        parent::tearDown();
    }

    /** Grava um listener que guarda o que recebeu em self::$received. */
    private function listener(string $class, string $properties, string $dir = 'app/shared/listeners', string $extra = ''): void
    {
        $namespace = str_replace(['app/', '/'], ['MUCRM/', '\\'], $dir);

        $this->put("{$dir}/{$class}.php", <<<PHP
<?php

namespace {$namespace};

class {$class}
{
    {$properties}

    public function handle(mixed ...\$data): void
    {
        \\MUCRM\\Tests\\event\\listener_test::\$received[] = ['{$class}', \$data];
        {$extra}
    }
}

PHP);
    }

    /** @return list<string> */
    private function ran(): array
    {
        return array_column(self::$received, 0);
    }

    public function test_event_class_first_then_listeners_by_priority_and_name(): void
    {
        $this->listener('lt_event', "protected string \$alias = 'invoice_paid';", 'app/shared/events');
        $this->listener('lt_b_plain', "protected string \$listens = 'invoice_paid';");
        $this->listener('lt_a_plain', "protected string|array \$listens = ['invoice_refunded', 'invoice_paid'];");
        $this->listener('lt_c_urgent', "protected string \$listens = 'invoice_paid'; protected int \$priority = 10;", 'app/modules/finance/listeners');
        $this->listener('lt_d_late', "protected string \$listens = 'invoice_paid'; protected int \$priority = -5;");
        $this->listener('lt_e_other', "protected string \$listens = 'order_shipped';");

        event::dispatch('invoice_paid', 7, total: 90);

        $this->assertSame(['lt_event', 'lt_c_urgent', 'lt_a_plain', 'lt_b_plain', 'lt_d_late'], $this->ran());
        $this->assertSame([0 => 7, 'total' => 90], self::$received[0][1]);
        $this->assertSame([0 => 7, 'total' => 90], self::$received[4][1]);
    }

    public function test_listeners_do_not_need_an_event_class(): void
    {
        $this->listener('lt_only', "protected string \$listens = 'stock_low';");

        event::dispatch('stock_low');
        $this->assertSame(['lt_only'], $this->ran());

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Evento [stock_lo] não encontrado');
        event::dispatch('stock_lo');
    }

    public function test_exception_in_a_listener_reaches_the_caller(): void
    {
        $this->listener('lt_x_fails', "protected string \$listens = 'month_closed'; protected int \$priority = 1;", extra: "throw new \\DomainException('sem saldo');");
        $this->listener('lt_x_after', "protected string \$listens = 'month_closed';");

        try {
            event::dispatch('month_closed');
            $this->fail('a exceção se perdeu');
        } catch (\DomainException $e) {
            $this->assertSame('sem saldo', $e->getMessage());
        }

        $this->assertSame(['lt_x_fails'], $this->ran());
    }

    public function test_after_commit_waits_and_a_rollback_drops_it(): void
    {
        $this->listener('lt_commit', "protected string \$listens = 'order_created'; protected bool \$after_commit = true;");
        $this->listener('lt_now', "protected string \$listens = 'order_created';");

        $db = connection::get_instance();
        $db->beginTransaction();
        event::dispatch('order_created', 1);
        $this->assertSame(['lt_now'], $this->ran());
        $db->commit();
        $this->assertSame(['lt_now', 'lt_commit'], $this->ran());

        self::$received = [];
        $db->beginTransaction();
        event::dispatch('order_created', 2);
        $db->rollBack();
        $this->assertSame(['lt_now'], $this->ran());
    }

    #[RequiresPhpExtension('redis')]
    public function test_queued_listener_runs_on_the_worker_with_the_model_reloaded(): void
    {
        $this->listener('lt_queued', "protected string \$listens = 'customer_updated'; protected bool \$queue = true; protected string \$on_queue = 'crm';");

        queue::set_driver(new redis_queue('default', new fake_redis()));

        // Um array com a cara do que a fila usa para os models continua sendo um array.
        $trap = ['model' => listener_customer::class, 'id' => 7, 'nested' => ['array' => [1, null, 2.5]]];
        event::dispatch('customer_updated', listener_customer::find(7), note: 'mudou de endereço', trap: $trap);

        $this->assertSame([], self::$received);
        $this->assertSame(1, queue::driver()->stats()['crm']['size']);

        connection::get_instance()->exec("UPDATE listener_customers SET name = 'Ana Maria' WHERE id = 7");
        (new worker(null, queue::driver()))->run();

        $this->assertSame(['lt_queued'], $this->ran());
        $data = self::$received[0][1];
        $this->assertInstanceOf(listener_customer::class, $data[0]);
        $this->assertSame('Ana Maria', $data[0]->name);
        $this->assertSame('mudou de endereço', $data['note']);
        $this->assertSame($trap, $data['trap']);
    }

    #[RequiresPhpExtension('redis')]
    public function test_queued_listener_refuses_an_object_that_is_not_a_model(): void
    {
        $this->listener('lt_strict', "protected string \$listens = 'file_sent'; protected bool \$queue = true;");
        queue::set_driver(new redis_queue('default', new fake_redis()));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('não recebe ArrayObject');

        event::dispatch('file_sent', new \ArrayObject());
    }

    public function test_worker_runs_only_listener_classes(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Listener [ArrayObject] não encontrado');

        (new run_listener_job(['listener' => \ArrayObject::class, 'data' => ['array' => []]]))->handle();
    }

    public function test_event_fake_records_and_runs_nothing(): void
    {
        $this->listener('lt_faked', "protected string \$listens = 'invoice_paid';");

        event_fake::fake();
        event::dispatch('invoice_paid', 7, total: 90);

        $this->assertSame([], self::$received);
        event_fake::assert_dispatched('invoice_paid', static fn (int $id, int $total): bool => $id === 7 && $total === 90);
        event_fake::assert_dispatched_count('invoice_paid', 1);
        event_fake::assert_not_dispatched('invoice_refunded');

        try {
            event_fake::assert_dispatched('invoice_paid', static fn (int $id, int $total): bool => $id === 8);
            $failed = false;
        } catch (\RuntimeException) {
            $failed = true;
        }
        $this->assertTrue($failed);

        event_fake::clear();
        event::dispatch('invoice_paid');
        $this->assertSame(['lt_faked'], $this->ran());
    }

    public function test_make_listener(): void
    {
        [$code, $out] = $this->run_command(\MUCRM\engine\console\make_listener_command::class, 'make:listener', 'UpdateBalance', '--event=finance.invoice_paid', '--module=finance', '--queue');

        $this->assertSame(0, $code, $out);
        $source = $this->read('app/modules/finance/listeners/update_balance.php');
        $this->assertStringContainsString('namespace MUCRM\modules\finance\listeners;', $source);
        $this->assertStringContainsString("protected string|array \$listens = 'finance.invoice_paid';", $source);
        $this->assertStringContainsString('protected bool $queue = true;', $source);

        [$code] = $this->run_command(\MUCRM\engine\console\make_listener_command::class, 'make:listener', 'update_balance');
        $this->assertSame(1, $code, 'sem --event');

        [$code] = $this->run_command(\MUCRM\engine\console\make_listener_command::class, 'make:listener', 'send_receipt', '--event=invoice_paid');
        $this->assertSame(0, $code);
        $this->assertStringNotContainsString('$queue', $this->read('app/shared/listeners/send_receipt.php'));

        event::flush();
        event::dispatch('invoice_paid');
    }
}

class listener_customer extends model
{
    protected string $table = 'listener_customers';
}
