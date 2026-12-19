<?php

namespace MUCRM\Tests\event;

use MUCRM\engine\event\event;
use MUCRM\Tests\console\console_case;

/**
 * event::dispatch(): acha a classe pelo $alias e entrega os dados ao handle().
 *
 * As classes são gravadas na raiz temporária do projeto, como num app de verdade.
 */
class event_test extends console_case
{
    /** @var list<array<int, mixed>> O que os eventos de teste receberam. */
    public static array $received = [];

    protected function setUp(): void
    {
        parent::setUp();

        self::$received = [];
        event::flush();

        // O nome da classe não tem nada a ver com o alias.
        $this->event('app/shared/events', 'ev_send_receipt', "protected string \$alias = 'invoice_paid';", 'string $email, int $total = 0', '[$email, $total]');
    }

    protected function tearDown(): void
    {
        event::flush();
        parent::tearDown();
    }

    public function test_finds_the_class_by_alias_and_passes_the_data_in_order(): void
    {
        event::dispatch('invoice_paid', 'ana@empresa.com.br', 150);
        event::dispatch('invoice_paid', 'bia@empresa.com.br');

        $this->assertSame([['ana@empresa.com.br', 150], ['bia@empresa.com.br', 0]], self::$received);
    }

    public function test_accepts_named_data(): void
    {
        event::dispatch('invoice_paid', total: 90, email: 'ana@empresa.com.br');

        $this->assertSame([['ana@empresa.com.br', 90]], self::$received);
    }

    public function test_module_event(): void
    {
        $this->event('app/modules/finance/events', 'ev_close_month', "protected string \$alias = 'finance.month_closed';", '', "['finance']");

        event::dispatch('finance.month_closed');

        $this->assertSame([['finance']], self::$received);
    }

    public function test_the_class_name_is_not_an_alias(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("\$alias = 'ev_send_receipt'");

        event::dispatch('ev_send_receipt');
    }

    public function test_class_without_alias_does_not_get_in_the_way(): void
    {
        $this->event('app/shared/events', 'ev_no_alias', '', '', '[]');
        $this->put('app/shared/events/ev_base.php', "<?php\nnamespace MUCRM\\shared\\events;\nabstract class ev_base { protected string \$alias = 'invoice_paid'; }\n");
        $this->put('app/shared/events/ev_shared.php', "<?php\nnamespace MUCRM\\shared\\events;\ntrait ev_shared { }\n");

        event::dispatch('invoice_paid', 'ana@empresa.com.br');

        $this->assertCount(1, self::$received);
    }

    public function test_repeated_alias_runs_neither_class(): void
    {
        $this->event('app/modules/finance/events', 'ev_other_receipt', "protected string \$alias = 'invoice_paid';", '', '[]');

        try {
            event::dispatch('invoice_paid', 'ana@empresa.com.br');
            $this->fail('alias repetido deveria parar');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('ev_send_receipt', $e->getMessage());
            $this->assertStringContainsString('ev_other_receipt', $e->getMessage());
        }

        $this->assertSame([], self::$received);
    }

    public function test_exception_reaches_the_caller(): void
    {
        $this->event('app/shared/events', 'ev_failing', "protected string \$alias = 'failing';", '', "throw new \\DomainException('falhou no handle')");

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('falhou no handle');

        event::dispatch('failing');
    }

    public function test_missing_data_is_an_error(): void
    {
        $this->expectException(\ArgumentCountError::class);

        event::dispatch('invoice_paid');
    }

    public function test_class_without_handle_is_an_error(): void
    {
        $this->put('app/shared/events/ev_no_handle.php', "<?php\nnamespace MUCRM\\shared\\events;\nclass ev_no_handle { protected string \$alias = 'no_handle'; }\n");

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('ev_no_handle precisa do método público handle()');

        event::dispatch('no_handle');
    }

    public function test_project_without_events_folder(): void
    {
        unlink(base_path('app/shared/events/ev_send_receipt.php'));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Evento [invoice_paid] não encontrado');

        event::dispatch('invoice_paid');
    }

    /** Grava um evento cujo handle() guarda $value em self::$received. */
    private function event(string $dir, string $class, string $alias, string $parameters, string $value): void
    {
        $namespace = str_replace(['app/', '/'], ['MUCRM/', '\\'], $dir);

        $this->put("{$dir}/{$class}.php", <<<PHP
<?php

namespace {$namespace};

class {$class}
{
    {$alias}

    public function handle({$parameters}): void
    {
        \\MUCRM\\Tests\\event\\event_test::\$received[] = {$value};
    }
}

PHP);
    }
}
