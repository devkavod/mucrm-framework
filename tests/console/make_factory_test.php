<?php

namespace MUCRM\Tests\console;

use MUCRM\engine\console\make_factory_command;
use MUCRM\engine\eloquent\model;

/**
 * make:factory: arquivo no lugar certo, definição pelo $fillable do model e factory que
 * funciona de verdade.
 */
class make_factory_test extends console_case
{
    public function test_factory_for_a_shared_model_without_fillable(): void
    {
        [$code, $out] = $this->run_command(make_factory_command::class, 'make:factory', 'Customer');

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Factory created: database/factories/customer_factory.php', $out);
        $this->assertStringContainsString('The model MUCRM\\shared\\models\\customer does not exist yet: create it with php mucrm make:model customer', $out);
        $this->assertStringContainsString('Use: customer::factory()->count(10)->create();', $out);

        $file = $this->read('database/factories/customer_factory.php');
        $this->assertStringContainsString('namespace MUCRM\\database\\factories;', $file);
        $this->assertStringContainsString('use MUCRM\\shared\\models\\customer;', $file);
        $this->assertStringContainsString('class customer_factory extends factory', $file);
        $this->assertStringContainsString('protected string $model = customer::class;', $file);
        $this->assertStringContainsString("// 'name'  => \$this->fake->company(),", $file);
        $this->assert_lint('database/factories/customer_factory.php');

        // _factory no nome não dobra; e não sobrescreve.
        [$code] = $this->run_command(make_factory_command::class, 'make:factory', 'customer_factory');
        $this->assertSame(1, $code, 'já existe');
    }

    public function test_definition_comes_from_fillable_with_guessed_values(): void
    {
        [$code, $out] = $this->run_command(make_factory_command::class, 'make:factory', 'invoice', '--model=MUCRM\\Tests\\console\\mf_invoice');

        $this->assertSame(0, $code, $out);
        $this->assertStringNotContainsString('does not exist yet', $out);

        $file = $this->read('database/factories/invoice_factory.php');

        $expected = [
            "'customer_id' => null, // e.g. customer::factory()",
            "'number'      => \$this->fake->word(),",
            "'total'       => \$this->fake->decimal(10, 5000),",
            "'email'       => \$this->fake->email(),",
            "'cnpj'        => \$this->fake->cnpj(),",
            "'phone'       => \$this->fake->phone(),",
            "'issued_at'   => \$this->fake->date_time(),",
            "'active'      => true,",
            "'notes'       => \$this->fake->sentence(),",
            "'city'        => \$this->fake->city(),",
            "'uf'          => \$this->fake->state(),",
            "'name'        => \$this->fake->name(),",
            "'password'    => password_hash('senha-forte-123', PASSWORD_DEFAULT),",
        ];

        foreach ($expected as $line) {
            $this->assertStringContainsString($line, $file);
        }

        $this->assertStringContainsString('use MUCRM\\Tests\\console\\mf_invoice;', $file);
        $this->assertStringContainsString('protected string $model = mf_invoice::class;', $file);
        $this->assert_lint('database/factories/invoice_factory.php');

        // A factory gerada monta o model.
        require_once base_path('database/factories/invoice_factory.php');
        $invoice = \MUCRM\database\factories\invoice_factory::new()->make();

        $this->assertInstanceOf(mf_invoice::class, $invoice);
        $this->assertTrue(\MUCRM\engine\support\validation\brazil::is_cnpj($invoice->cnpj));
        $this->assertMatchesRegularExpression('/^\d+\.\d{2}$/', $invoice->total);
        $this->assertTrue(password_verify('senha-forte-123', $invoice->password));
    }

    public function test_module_factory_goes_to_the_module(): void
    {
        [$code, $out] = $this->run_command(make_factory_command::class, 'make:factory', 'order', '--module=Vendas');

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Factory created: app/modules/vendas/factories/order_factory.php', $out);
        $this->assertStringContainsString('create it with php mucrm make:model order --module=vendas', $out);

        $file = $this->read('app/modules/vendas/factories/order_factory.php');
        $this->assertStringContainsString('namespace MUCRM\\modules\\vendas\\factories;', $file);
        $this->assertStringContainsString('use MUCRM\\modules\\vendas\\models\\order;', $file);
        $this->assert_lint('app/modules/vendas/factories/order_factory.php');
    }

    public function test_usage_and_invalid_names(): void
    {
        [$code, $out] = $this->run_command(make_factory_command::class, 'make:factory');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('php mucrm make:factory customer', $out);

        [$code] = $this->run_command(make_factory_command::class, 'make:factory', '123');
        $this->assertSame(1, $code);

        [$code, $out] = $this->run_command(make_factory_command::class, 'make:factory', 'order', '--seed');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Unknown flag: --seed', $out);
    }

    public function test_guess_by_field_name(): void
    {
        $this->assertSame('$this->fake->email()', make_factory_command::guess('E_MAIL'));
        $this->assertSame('$this->fake->phone()', make_factory_command::guess('telefone_comercial'));
        $this->assertSame('$this->fake->company()', make_factory_command::guess('razao_social'));
        $this->assertSame('$this->fake->number(1, 100)', make_factory_command::guess('quantidade'));
        $this->assertSame('$this->fake->date()', make_factory_command::guess('data_entrega'));
        $this->assertSame('$this->fake->date_time()', make_factory_command::guess('paid_at'));
        $this->assertSame('$this->fake->cep()', make_factory_command::guess('cep'));
        $this->assertSame('$this->fake->word()', make_factory_command::guess('status'));
    }

    private function assert_lint(string $relative): void
    {
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg(base_path($relative)) . ' 2>&1', $lines, $code);

        $this->assertSame(0, $code, implode("\n", $lines));
    }
}

class mf_invoice extends model
{
    protected string $table = 'invoices';

    protected $fillable = ['customer_id', 'number', 'total', 'email', 'cnpj', 'phone', 'issued_at', 'active', 'notes', 'city', 'uf', 'name', 'password'];
}
