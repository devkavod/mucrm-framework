<?php

namespace MUCRM\Tests\console;

use MUCRM\engine\cache\array_cache;
use MUCRM\engine\console\application;
use MUCRM\engine\console\command_registry;
use MUCRM\engine\console\make_command_command;
use MUCRM\engine\console\make_event_command;
use MUCRM\engine\console\make_mail_command;
use MUCRM\engine\console\make_notification_command;
use MUCRM\engine\console\make_test_command;
use MUCRM\engine\console\output;
use MUCRM\engine\console\run_command_job;
use MUCRM\engine\core\config;
use MUCRM\engine\event\event;
use MUCRM\engine\queue\scheduler;
use MUCRM\engine\queue\scheduler_lock;
use MUCRM\engine\queue\worker;
use MUCRM\engine\testing\queue_fake;

/**
 * Item 15: comandos do app no CLI (descoberta, argumentos, opções, ajuda, agendamento)
 * e os geradores make:command, make:mail, make:notification e make:test.
 *
 * Cada teste grava as próprias classes (nomes diferentes: uma classe PHP só pode ser
 * declarada uma vez por processo) na raiz temporária do projeto.
 */
class app_commands_test extends console_case
{
    protected function setUp(): void
    {
        parent::setUp();
        command_registry::flush();
    }

    protected function tearDown(): void
    {
        queue_fake::clear();
        command_registry::flush();
        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // Rodar um comando do app
    // ------------------------------------------------------------------

    public function test_app_command_runs_with_arguments_and_options(): void
    {
        $this->command('import_customers_command', 'clientes:importar', <<<'PHP'
    protected string $description = 'Importa a planilha de clientes (CSV)';

    protected array $arguments = ['arquivo' => 'Caminho do CSV', 'unidade?' => 'Filial'];

    protected array $options = ['dry-run' => 'Só confere', 'limite=' => 'Máximo de linhas'];

    public function handle(): int
    {
        $this->line('arquivo=' . $this->argument('arquivo'));
        $this->line('unidade=' . var_export($this->argument('unidade'), true));
        $this->line('dry=' . var_export($this->option('dry-run'), true));
        $this->line('limite=' . var_export($this->option('limite'), true));

        return $this->option('dry-run') ? self::SUCCESS : 7;
    }
PHP);

        [$code, $out] = $this->cli('clientes:importar', 'clientes.csv', '--dry-run', '--limite=500');
        $this->assertSame(0, $code, $out);
        $this->assertSame("arquivo=clientes.csv\nunidade=NULL\ndry=true\nlimite='500'", $out);

        // O código do handle() volta como código de saída.
        [$code, $out] = $this->cli('clientes:importar', 'clientes.csv', 'curitiba');
        $this->assertSame(7, $code);
        $this->assertStringContainsString("unidade='curitiba'", $out);
        $this->assertStringContainsString('dry=false', $out);
        $this->assertStringContainsString('limite=NULL', $out);

        // Depois de "--", tudo é argumento; valor de opção pode ter "=".
        [, $out] = $this->cli('clientes:importar', '--limite=a=b', '--', '--planilha.csv');
        $this->assertStringContainsString('arquivo=--planilha.csv', $out);
        $this->assertStringContainsString("limite='a=b'", $out);

        $application = new application();
        $this->assertTrue($application->has('clientes:importar'));
        $this->assertTrue($application->is_app_command('clientes:importar'));
        $this->assertTrue($application->requires_boot('clientes:importar'));
        $this->assertContains('clientes:importar', $application->commands());
        $this->assertFalse($application->is_app_command('migrate'));
    }

    public function test_wrong_usage_shows_the_problem_and_the_usage(): void
    {
        $this->command('invoice_send_command', 'faturas:enviar', <<<'PHP'
    protected string $description = 'Envia as faturas do mês';

    protected array $arguments = ['mes' => 'Mês (2026-11)'];

    protected array $options = ['dry-run' => 'Só lista', 'cliente=' => 'Só um cliente'];

    public function handle(): int
    {
        $this->line('rodou');

        return self::SUCCESS;
    }
PHP);

        $cases = [
            [[], 'Missing argument <mes>.'],
            [['2026-11', '--nao-existe'], 'Unknown option: --nao-existe'],
            [['2026-11', '--dry-run=sim'], 'The option --dry-run does not take a value.'],
            [['2026-11', '--cliente'], 'The option --cliente takes a value: --cliente=...'],
            [['2026-11', 'extra', 'mais'], 'Unexpected argument: extra mais'],
        ];

        foreach ($cases as [$args, $message]) {
            [$code, $out, $errors] = $this->cli_streams('faturas:enviar', ...$args);

            $this->assertSame(2, $code, $message);
            $this->assertSame($message, $errors[0] ?? null);
            $this->assertContains('Usage: php mucrm faturas:enviar <mes> [--dry-run] [--cliente=]', $errors);
            $this->assertStringNotContainsString('rodou', $out);
        }
    }

    public function test_help_of_a_command(): void
    {
        $this->command('payroll_close_command', 'folha:fechar', <<<'PHP'
    protected string $description = 'Fecha a folha de pagamento';

    protected array $arguments = ['competencia' => 'Mês da folha', 'empresa?' => 'CNPJ da filial'];

    protected array $options = ['simular' => 'Não grava', 'banco=' => 'Banco do arquivo de remessa'];

    public function handle(): int
    {
        $this->line('não deveria rodar');

        return self::SUCCESS;
    }
PHP);

        [$code, $out] = $this->cli('folha:fechar', '--help');

        $this->assertSame(0, $code);
        $this->assertStringNotContainsString('não deveria rodar', $out);
        $this->assertStringContainsString('folha:fechar — Fecha a folha de pagamento', $out);
        $this->assertStringContainsString('Usage: php mucrm folha:fechar <competencia> [<empresa>] [--simular] [--banco=]', $out);
        $this->assertMatchesRegularExpression('/^  competencia  Mês da folha$/m', $out);
        $this->assertMatchesRegularExpression('/^  empresa      CNPJ da filial$/m', $out);
        $this->assertMatchesRegularExpression('/^  --banco=   Banco do arquivo de remessa$/m', $out);
        $this->assertMatchesRegularExpression('/^  --simular  Não grava$/m', $out);
        $this->assertStringContainsString('--help', $out);

        $this->assertSame(0, $this->cli('folha:fechar', '-h')[0]);
    }

    public function test_php_mucrm_lists_the_app_commands_and_the_problems(): void
    {
        $this->command('stock_count_command', 'estoque:contar', "    protected string \$description = 'Conta o estoque das lojas';\n\n    public function handle(): int { return self::SUCCESS; }");
        $this->command('stock_report_command', 'estoque:relatorio', "    protected string \$description = 'Relatório do estoque';\n\n    public function handle(): int { return self::SUCCESS; }");
        // Nome do framework, repetido, inválido e vazio: avisos, sem derrubar o CLI.
        $this->command('fake_migrate_command', 'migrate', "    public function handle(): int { return 99; }");
        $this->command('stock_count_again_command', 'estoque:contar', "    public function handle(): int { return 98; }");
        $this->command('bad_name_command', 'Estoque Contar', "    public function handle(): int { return 97; }");
        $this->command('no_name_command', '', "    public function handle(): int { return 96; }");
        $this->command('optional_first_command', 'estoque:ajustar', "    protected array \$arguments = ['loja?' => 'Loja', 'produto' => 'Produto'];\n\n    public function handle(): int { return 95; }");
        $this->put('app/console/commands/wrong_class_command.php', "<?php\n\nnamespace MUCRM\\console\\commands;\n\nclass other_name_command {}\n");
        $this->put('app/console/commands/plain_helper.php', "<?php\n\nnamespace MUCRM\\console\\commands;\n\nclass plain_helper {}\n");
        $this->put('app/console/commands/base_stock_command.php', "<?php\n\nnamespace MUCRM\\console\\commands;\n\nabstract class base_stock_command extends \\MUCRM\\engine\\console\\command {}\n");

        [$code, $out] = $this->cli();
        $this->assertSame(0, $code);

        $this->assertStringContainsString("App commands\n", $out);
        // estoque:contar repetido: vale o primeiro arquivo (stock_count_again, sem descrição).
        $this->assertMatchesRegularExpression('/^  estoque:contar$/m', $out);
        $this->assertMatchesRegularExpression('/^  estoque:relatorio   Relatório do estoque$/m', $out);
        $this->assertStringNotContainsString('Conta o estoque das lojas', $out);
        $this->assertStringContainsString('! app/console/commands/fake_migrate_command.php: [migrate] is already a framework command (ignored)', $out);
        $this->assertStringContainsString('! app/console/commands/stock_count_command.php: [estoque:contar] is repeated (keeping the one in app/console/commands/stock_count_again_command.php)', $out);
        $this->assertStringContainsString('! app/console/commands/bad_name_command.php: invalid name [Estoque Contar]', $out);
        $this->assertStringContainsString('! app/console/commands/no_name_command.php: missing $name', $out);
        $this->assertStringContainsString('! app/console/commands/optional_first_command.php: required argument <produto> comes after optional <loja>', $out);
        $this->assertStringContainsString('! app/console/commands/wrong_class_command.php: class MUCRM\\console\\commands\\wrong_class_command was not found in the file', $out);
        $this->assertStringNotContainsString('plain_helper', $out);
        $this->assertStringNotContainsString('base_stock', $out);

        // O app não troca um comando do framework, e o repetido roda o primeiro (por arquivo).
        $application = new application();
        $this->assertSame(98, $application->run(['mucrm', 'estoque:contar'], output::buffer()));
        $this->assertFalse($application->has('Estoque Contar'));
        $this->assertFalse($application->has('estoque:ajustar'));
        $this->assertSame([], array_intersect(['migrate'], array_keys($application->app_commands()['commands'])));
    }

    public function test_module_commands_are_found(): void
    {
        $this->put('app/modules/finance/commands/close_month_command.php', <<<'PHP'
<?php

namespace MUCRM\modules\finance\commands;

use MUCRM\engine\console\command;

class close_month_command extends command
{
    protected string $name = 'financeiro:fechar-mes';

    protected string $description = 'Fecha o mês do financeiro';

    public function handle(): int
    {
        $this->line('mês fechado');

        return self::SUCCESS;
    }
}
PHP);

        [$code, $out] = $this->cli('financeiro:fechar-mes');
        $this->assertSame(0, $code);
        $this->assertSame('mês fechado', $out);
        $this->assertStringContainsString('financeiro:fechar-mes   Fecha o mês do financeiro', $this->cli()[1]);
    }

    public function test_exception_call_and_table(): void
    {
        $this->command('orders_sync_command', 'pedidos:sincronizar', <<<'PHP'
    protected array $options = ['quebrar' => 'Falha de propósito'];

    public function handle(): int
    {
        if ($this->option('quebrar')) {
            throw new \RuntimeException('ERP fora do ar');
        }

        $this->table(['Pedido', 'Cliente', 'Total'], [
            ['1001', 'Mercado Bom Preço', '1.250,00'],
            ['1002', 'Padaria Sol', '89,90'],
        ]);

        return $this->call('pedidos:conferir', ['1001']);
    }
PHP);
        $this->command('orders_check_command', 'pedidos:conferir', <<<'PHP'
    protected array $arguments = ['pedido' => 'Número'];

    public function handle(): int
    {
        $this->line('conferido ' . $this->argument('pedido'));

        return 3;
    }
PHP);

        [$code, $out, $errors] = $this->cli_streams('pedidos:sincronizar', '--quebrar');
        $this->assertSame(1, $code);
        $this->assertSame(['ERROR pedidos:sincronizar: ERP fora do ar'], $errors);

        [$code, $out] = $this->cli('pedidos:sincronizar');
        $this->assertSame(3, $code, 'call() devolve o código do outro comando');
        $this->assertSame(implode("\n", [
            'Pedido  Cliente            Total',
            '------  -----------------  --------',
            '1001    Mercado Bom Preço  1.250,00',
            '1002    Padaria Sol        89,90',
            'conferido 1001',
        ]), $out);
    }

    public function test_reading_an_undeclared_argument_or_option_is_an_error(): void
    {
        $this->command('typo_command', 'erro:digitacao', <<<'PHP'
    protected array $arguments = ['arquivo' => 'Arquivo'];

    public function handle(): int
    {
        return $this->argument('arquivoo') === null ? 0 : 1;
    }
PHP);
        $this->command('typo_option_command', 'erro:opcao', <<<'PHP'
    public function handle(): int
    {
        return $this->option('forcar') ? 0 : 1;
    }
PHP);

        [$code, , $errors] = $this->cli_streams('erro:digitacao', 'a.csv');
        $this->assertSame(1, $code);
        $this->assertSame(['ERROR erro:digitacao: Argument [arquivoo] is not declared in $arguments.'], $errors);

        [, , $errors] = $this->cli_streams('erro:opcao');
        $this->assertSame(['ERROR erro:opcao: Option [--forcar] is not declared in $options.'], $errors);
    }

    // ------------------------------------------------------------------
    // Agendamento
    // ------------------------------------------------------------------

    public function test_scheduled_command_goes_to_the_queue_with_its_arguments(): void
    {
        $this->command('nightly_report_command', 'relatorios:vendas', <<<'PHP'
    protected array $arguments = ['periodo' => 'Período'];

    protected array $options = ['email=' => 'Para quem mandar'];

    public function schedule(): ?string
    {
        return '* * * * *';
    }

    public function scheduled_arguments(): array
    {
        return ['ontem', '--email=diretoria@empresa.com.br'];
    }

    public function handle(): int
    {
        return self::SUCCESS;
    }
PHP);
        $this->command('manual_only_command', 'relatorios:manual', "    public function handle(): int { return self::SUCCESS; }");
        $this->command('later_command', 'relatorios:anual', "    public function schedule(): ?string { return '0 0 1 1 *'; }\n\n    public function handle(): int { return self::SUCCESS; }");

        queue_fake::fake();
        $scheduler = new scheduler(new scheduler_lock(new array_cache('teste_agenda')));
        $scheduler->run();

        $pushed = array_values(array_filter(queue_fake::pushed(), static fn (array $entry): bool => $entry['job'] instanceof run_command_job));
        $this->assertCount(1, $pushed, 'só o que bate com o minuto');
        $this->assertSame(['command' => 'relatorios:vendas', 'arguments' => ['ontem', '--email=diretoria@empresa.com.br']], $pushed[0]['job']->payload());

        // Outro cron:run no mesmo minuto: a trava não deixa repetir.
        $scheduler->run();
        $this->assertCount(1, array_filter(queue_fake::pushed(), static fn (array $entry): bool => $entry['job'] instanceof run_command_job));
    }

    public function test_run_command_job_runs_only_app_commands_and_fails_with_the_error(): void
    {
        $this->command('reprocess_invoices_command', 'notas:reprocessar', <<<'PHP'
    protected array $options = ['falhar' => 'Falha de propósito'];

    public function handle(): int
    {
        $this->line('notas reprocessadas: 12');

        if ($this->option('falhar')) {
            $this->error('SEFAZ não respondeu');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
PHP);

        (new run_command_job(['command' => 'notas:reprocessar', 'arguments' => []]))->handle();
        $this->addToAssertionCount(1);

        try {
            (new run_command_job(['command' => 'notas:reprocessar', 'arguments' => ['--falhar']]))->handle();
            $this->fail('Código diferente de 0 tinha que falhar o job.');
        } catch (\RuntimeException $e) {
            $this->assertSame('notas:reprocessar exited with code 1: SEFAZ não respondeu', $e->getMessage());
        }

        // Comando do framework ou que não existe: nunca roda pela fila.
        foreach (['migrate:fresh', 'nao:existe'] as $name) {
            try {
                (new run_command_job(['command' => $name]))->handle();
                $this->fail("{$name} não podia rodar pela fila.");
            } catch (\RuntimeException $e) {
                $this->assertSame("App command not found: [{$name}].", $e->getMessage());
            }
        }

        $this->assertSame(1, (new run_command_job())->tries);
        $engineJobs = (new \ReflectionClassConstant(worker::class, 'ENGINE_JOBS'))->getValue();
        $this->assertContains(run_command_job::class, $engineJobs, 'o worker aceita o job');
    }

    // ------------------------------------------------------------------
    // Geradores
    // ------------------------------------------------------------------

    public function test_make_command_creates_a_runnable_command(): void
    {
        [$code, $out] = $this->run_command(make_command_command::class, 'make:command', 'ImportSuppliers', '--command=fornecedores:importar');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('app/console/commands/import_suppliers_command.php', str_replace('\\', '/', $out));
        $this->assertStringContainsString('Run: php mucrm fornecedores:importar --help', $out);

        $file = 'app/console/commands/import_suppliers_command.php';
        $this->assert_php_lint($file);
        $source = $this->read($file);
        $this->assertStringContainsString("protected string \$name = 'fornecedores:importar';", $source);
        $this->assertStringContainsString('class import_suppliers_command extends command', $source);
        $this->assertStringContainsString('public function schedule(): ?string', $source);

        // Já aparece e roda.
        [$code, $out] = $this->cli('fornecedores:importar');
        $this->assertSame(0, $code);
        $this->assertSame('Done.', $out);

        // De novo: não sobrescreve.
        $this->assertSame(1, $this->run_command(make_command_command::class, 'make:command', 'import_suppliers')[0]);
    }

    public function test_make_command_default_names_and_checks(): void
    {
        $this->assertSame(0, $this->run_command(make_command_command::class, 'make:command', 'close_month')[0]);
        $this->assertStringContainsString("protected string \$name = 'app:close-month';", $this->read('app/console/commands/close_month_command.php'));

        $this->assertSame(0, $this->run_command(make_command_command::class, 'make:command', 'send_slips', '--module=billing_br')[0]);
        $module = $this->read('app/modules/billing_br/commands/send_slips_command.php');
        $this->assertStringContainsString('namespace MUCRM\\modules\\billing_br\\commands;', $module);
        $this->assertStringContainsString("protected string \$name = 'billing-br:send-slips';", $module);

        [$code, $out] = $this->run_command(make_command_command::class, 'make:command', 'x', '--command=Clientes Importar');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Invalid CLI name', $out);

        [$code, $out] = $this->run_command(make_command_command::class, 'make:command', 'y', '--command=migrate');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('[migrate] is already a framework command', $out);
        $this->assertFileDoesNotExist(base_path('app/console/commands/y_command.php'));

        $this->assertSame(1, $this->run_command(make_command_command::class, 'make:command')[0]);
    }

    public function test_make_mail(): void
    {
        config::set('system.theme', 'default');

        [$code, $out] = $this->run_command(make_mail_command::class, 'make:mail', 'InvoicePaid');
        $this->assertSame(0, $code, $out);

        $class = $this->read('app/shared/mailers/invoice_paid_mail.php');
        $this->assertStringContainsString('namespace MUCRM\\shared\\mailers;', $class);
        $this->assertStringContainsString('class invoice_paid_mail extends mail', $class);
        $this->assertStringContainsString("return 'emails.invoice_paid';", $class);
        $this->assertStringContainsString("return 'Invoice paid';", $class);
        $this->assert_php_lint('app/shared/mailers/invoice_paid_mail.php');
        $this->assert_php_lint('themes/default/emails/invoice_paid.mucrm.php');

        // A classe gerada funciona: monta a mensagem com a view do tema.
        require_once base_path('app/shared/mailers/invoice_paid_mail.php');
        $mail = new \MUCRM\shared\mailers\invoice_paid_mail(['name' => 'Mercado Bom Preço']);
        $this->assertStringContainsString('Hello, Mercado Bom Preço.', $mail->render());

        [$code] = $this->run_command(make_mail_command::class, 'make:mail', 'contract_signed', '--module=legal');
        $this->assertSame(0, $code);
        $this->assertStringContainsString("return 'legal.emails.contract_signed';", $this->read('app/modules/legal/mailers/contract_signed_mail.php'));
        $this->assert_php_lint('app/modules/legal/views/emails/contract_signed.mucrm.php');
    }

    public function test_make_notification_creates_the_mail_or_reuses_it(): void
    {
        config::set('system.theme', 'default');

        [$code, $out] = $this->run_command(make_notification_command::class, 'make:notification', 'order_shipped');
        $this->assertSame(0, $code, $out);

        $notification = $this->read('app/shared/notifications/order_shipped_notification.php');
        $this->assertStringContainsString('class order_shipped_notification extends notification', $notification);
        $this->assertStringContainsString('use MUCRM\\shared\\mailers\\order_shipped_mail;', $notification);
        $this->assertStringContainsString('public bool $queue = true;', $notification);
        $this->assert_php_lint('app/shared/notifications/order_shipped_notification.php');
        $this->assert_php_lint('app/shared/mailers/order_shipped_mail.php');
        $this->read('themes/default/emails/order_shipped.mucrm.php');

        // O e-mail já existe: só a notificação é criada.
        $this->put('app/shared/mailers/payment_late_mail.php', "<?php // do projeto\n");
        [$code, $out] = $this->run_command(make_notification_command::class, 'make:notification', 'payment_late');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Uses the email that already exists: app/shared/mailers/payment_late_mail.php', str_replace('\\', '/', $out));
        $this->assertSame("<?php // do projeto\n", $this->read('app/shared/mailers/payment_late_mail.php'));
        $this->assertFileDoesNotExist(base_path('themes/default/emails/payment_late.mucrm.php'));

        [$code] = $this->run_command(make_notification_command::class, 'make:notification', 'contract_due', '--module=legal_docs');
        $this->assertSame(0, $code);
        $this->assertStringContainsString('use MUCRM\\modules\\legal_docs\\mailers\\contract_due_mail;', $this->read('app/modules/legal_docs/notifications/contract_due_notification.php'));
    }

    public function test_make_event(): void
    {
        [$code, $out] = $this->run_command(make_event_command::class, 'make:event', 'StockLow');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString("Fire it with: event::dispatch('stock_low');", $out);

        $class = $this->read('app/shared/events/stock_low.php');
        $this->assertStringContainsString('namespace MUCRM\\shared\\events;', $class);
        $this->assertStringContainsString('class stock_low', $class);
        $this->assertStringContainsString("protected string \$alias = 'stock_low';", $class);
        $this->assert_php_lint('app/shared/events/stock_low.php');
        $this->assertSame(1, $this->run_command(make_event_command::class, 'make:event', 'stock_low')[0], 'não sobrescreve');

        // Nome da classe de um jeito, alias de outro.
        [$code, $out] = $this->run_command(make_event_command::class, 'make:event', 'warn_the_buyer', '--alias=stock.empty');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString("protected string \$alias = 'stock.empty';", $this->read('app/shared/events/warn_the_buyer.php'));

        // No módulo, o alias já sai com o nome do módulo.
        [$code, $out] = $this->run_command(make_event_command::class, 'make:event', 'contract_signed', '--module=legal');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString("protected string \$alias = 'legal.contract_signed';", $this->read('app/modules/legal/events/contract_signed.php'));
        $this->assertStringContainsString('namespace MUCRM\\modules\\legal\\events;', $this->read('app/modules/legal/events/contract_signed.php'));
        $this->assert_php_lint('app/modules/legal/events/contract_signed.php');

        // O que o comando cria, o event::dispatch() encontra (sem erro = rodou).
        event::flush();
        event::dispatch('stock_low');
        event::dispatch('stock.empty');
        event::dispatch('legal.contract_signed');
        event::flush();

        $this->assertSame(1, $this->run_command(make_event_command::class, 'make:event')[0]);
        $this->assertSame(1, $this->run_command(make_event_command::class, 'make:event', 'bad_alias', "--alias=a'b")[0]);
        $this->assertSame(1, $this->run_command(make_event_command::class, 'make:event', 'bad_alias', '--alias=')[0]);
        $this->assertFileDoesNotExist(base_path('app/shared/events/bad_alias.php'));
    }

    public function test_make_test(): void
    {
        [$code, $out] = $this->run_command(make_test_command::class, 'make:test', 'CustomerImport');
        $this->assertSame(0, $code, $out);
        $feature = $this->read('tests/feature/customer_import_test.php');
        $this->assertStringContainsString('namespace MUCRM\\tests\\feature;', $feature);
        // Feature: chama as rotas pelo kernel (testing\test_case).
        $this->assertStringContainsString('use MUCRM\\engine\\testing\\test_case;', $feature);
        $this->assertStringContainsString('class customer_import_test extends test_case', $feature);
        $this->assertStringContainsString("\$this->get('/')->assert_ok();", $feature);
        $this->assert_php_lint('tests/feature/customer_import_test.php');

        // Unit: PHPUnit puro, sem subir o app.
        $this->assertSame(0, $this->run_command(make_test_command::class, 'make:test', 'cnpj_format', '--unit')[0]);
        $unit = $this->read('tests/unit/cnpj_format_test.php');
        $this->assertStringContainsString('namespace MUCRM\\tests\\unit;', $unit);
        $this->assertStringContainsString('class cnpj_format_test extends TestCase', $unit);
        $this->assert_php_lint('tests/unit/cnpj_format_test.php');

        $this->assertSame(1, $this->run_command(make_test_command::class, 'make:test', 'customer_import')[0], 'não sobrescreve');
    }

    public function test_generators_do_not_need_the_engine_booted(): void
    {
        $application = new application();

        foreach (['make:command', 'make:mail', 'make:notification', 'make:event', 'make:test', 'make:factory'] as $name) {
            $this->assertTrue($application->has($name), $name);
            $this->assertFalse($application->requires_boot($name), $name);
        }

        [, $out] = $this->cli();
        $this->assertStringContainsString('make:command {name} [--command=group:action] [--module=]', $out);
        $this->assertStringContainsString('make:auth                                           login, register, logout, forgot password', $out);
    }

    // ------------------------------------------------------------------

    /** Grava um comando do app em app/console/commands/{$class}.php. */
    private function command(string $class, string $name, string $body): void
    {
        $nameLine = $name === '' ? '' : "    protected string \$name = '{$name}';\n\n";

        $this->put("app/console/commands/{$class}.php", <<<PHP
<?php

namespace MUCRM\\console\\commands;

use MUCRM\\engine\\console\\command;

class {$class} extends command
{
{$nameLine}{$body}
}

PHP);
    }

    /** @return array{0: int, 1: string} */
    private function cli(string ...$args): array
    {
        [$code, $out] = $this->cli_streams(...$args);

        return [$code, $out];
    }

    /** @return array{0: int, 1: string, 2: list<string>} código, saída normal, linhas de erro */
    private function cli_streams(string ...$args): array
    {
        command_registry::flush();

        $out  = output::buffer();
        $code = (new application())->run(['mucrm', ...$args], $out);

        $normal = array_column(array_filter($out->lines(), static fn (array $line): bool => $line['stream'] === output::OUT), 'text');
        $errors = array_values(array_column(array_filter($out->lines(), static fn (array $line): bool => $line['stream'] === output::ERR), 'text'));

        return [$code, implode("\n", $normal), $errors];
    }

    private function assert_php_lint(string $relative): void
    {
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg(base_path($relative)) . ' 2>&1', $lines, $code);

        $this->assertSame(0, $code, $relative . ': ' . implode("\n", $lines));
    }
}
