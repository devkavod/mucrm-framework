<?php

namespace MUCRM\Tests\console;

use MUCRM\Tests\support\temp_project;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Comandos do app pelo CLI de verdade (php mucrm em outro processo), num projeto
 * temporário: o critério do item 15.
 *
 *   php mucrm clientes:importar clientes.csv --dry-run   roda o comando do app
 *   php mucrm                                            lista o comando
 *   php mucrm cron:run + jobs:work                       roda o agendado (precisa de MUCRM_TEST_MYSQL_DSN)
 */
class app_commands_cli_test extends TestCase
{
    private string $root = '';

    private string $database = '';

    private ?PDO $admin = null;

    protected function setUp(): void
    {
        if (!function_exists('proc_open')) {
            $this->markTestSkipped('proc_open indisponível.');
        }
    }

    protected function tearDown(): void
    {
        if ($this->admin !== null && $this->database !== '') {
            $this->admin->exec('DROP DATABASE IF EXISTS `' . $this->database . '`');
        }

        temp_project::remove($this->root);
    }

    public function test_app_command_runs_from_the_terminal(): void
    {
        $this->project();
        temp_project::write($this->root, 'clientes.csv', "nome;cnpj\nMercado Bom Preço;11.222.333/0001-81\nPadaria Sol;44.555.666/0001-02\n");

        [$code, $out, $err] = temp_project::cli($this->root, ['clientes:importar', 'clientes.csv', '--dry-run']);
        $this->assertSame(0, $code, $out . $err);
        $this->assertSame("Conferido (nada gravado): 2 cliente(s) em clientes.csv\n", $out);

        // Sem --dry-run: grava (aqui, num arquivo) e devolve o código do handle().
        [$code, $out] = temp_project::cli($this->root, ['clientes:importar', 'clientes.csv', '--limite=1']);
        $this->assertSame(0, $code);
        $this->assertSame("Importados: 1 cliente(s)\n", $out);
        $this->assertSame("Mercado Bom Preço\n", file_get_contents($this->root . '/storage/importados.txt'));

        // Arquivo que não existe: código 1 e a mensagem em STDERR.
        [$code, $out, $err] = temp_project::cli($this->root, ['clientes:importar', 'nao-existe.csv']);
        $this->assertSame(1, $code);
        $this->assertSame('', $out);
        $this->assertSame("Arquivo não encontrado: nao-existe.csv\n", $err);

        // Uso errado: código 2, o problema e o uso em STDERR.
        [$code, $out, $err] = temp_project::cli($this->root, ['clientes:importar', 'clientes.csv', '--limit=1']);
        $this->assertSame(2, $code);
        $this->assertStringStartsWith("Opção desconhecida: --limit\n", $err);
        $this->assertStringContainsString('Uso: php mucrm clientes:importar <arquivo> [--dry-run] [--limite=]', $err);

        [$code, $out] = temp_project::cli($this->root, ['clientes:importar', '--help']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('clientes:importar — Importa a planilha de clientes (CSV)', $out);
    }

    public function test_php_mucrm_lists_app_and_module_commands(): void
    {
        $this->project();

        [$code, $out] = temp_project::cli($this->root, []);

        $this->assertSame(0, $code);
        $this->assertStringContainsString("Comandos do app\n", $out);
        $this->assertMatchesRegularExpression('/^  clientes:importar       Importa a planilha de clientes \(CSV\)$/m', $out);
        $this->assertMatchesRegularExpression('/^  financeiro:fechar-mes   Fecha o mês do financeiro$/m', $out);
        $this->assertMatchesRegularExpression('/^  estoque:conferir$/m', $out);
        // O resto da ajuda continua lá.
        $this->assertStringContainsString('make:command {nome}', $out);

        // Comando do framework continua do framework.
        [$code, $out] = temp_project::cli($this->root, ['make:test', 'importacao_clientes']);
        $this->assertSame(0, $code, $out);
        $this->assertFileExists($this->root . '/tests/feature/importacao_clientes_test.php');
    }

    public function test_scheduled_command_runs_through_cron_and_the_worker(): void
    {
        $dsn = (string) getenv('MUCRM_TEST_MYSQL_DSN');

        if ($dsn === '') {
            $this->markTestSkipped('Precisa de MUCRM_TEST_MYSQL_DSN (a fila usa o banco).');
        }

        preg_match('/host=([^;]+)/', $dsn, $host);
        preg_match('/port=(\d+)/', $dsn, $port);

        $this->admin    = new PDO($dsn, getenv('MUCRM_TEST_MYSQL_USER') ?: null, getenv('MUCRM_TEST_MYSQL_PASS') ?: null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->database = 'mucrm_t_cmd_' . bin2hex(random_bytes(4));
        $this->admin->exec('CREATE DATABASE `' . $this->database . '`');

        $this->project($host[1] ?? '127.0.0.1', $port[1] ?? '3306');

        [$code, $out, $err] = temp_project::cli($this->root, ['migrate']);
        $this->assertSame(0, $code, $out . $err);

        // O fim do teste roda o cron de novo e espera o mesmo minuto: perto da virada, espera ela passar.
        if ((int) date('s') > 45) {
            sleep(61 - (int) date('s'));
        }

        // cron:run põe na fila o que bate com o minuto: o fechamento ('* * * * *'), não o anual.
        [$code, $out, $err] = temp_project::cli($this->root, ['cron:run']);
        $this->assertSame(0, $code, $out . $err);

        $db     = $this->db();
        $queued = $db->query('SELECT payload FROM queue_jobs')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertCount(2, $queued, 'fechamento e o que falha');
        $this->assertStringContainsString('financeiro:fechar-mes', implode("\n", $queued));
        $this->assertStringNotContainsString('relatorios:anual', implode("\n", $queued));

        // O worker roda: o que deu certo some da fila, o que falhou vai para as falhas.
        [$code, $out, $err] = temp_project::cli($this->root, ['jobs:work', '--stop-when-empty']);
        $this->assertSame(0, $code, $out . $err);

        $this->assertSame("mes=anterior\n", file_get_contents($this->root . '/storage/fechamento.txt'));
        $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM queue_jobs')->fetchColumn());

        $failed = $db->query('SELECT exception FROM queue_failed_jobs')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertCount(1, $failed);
        $this->assertStringContainsString('estoque:conferir terminou com o código 1: Divergência na loja 3', $failed[0]);

        $log = implode('', array_map('file_get_contents', glob($this->root . '/storage/logs/*.log') ?: []));
        $this->assertStringContainsString('Comando agendado financeiro:fechar-mes terminou.', $log);
        $this->assertStringContainsString('Comando agendado estoque:conferir terminou com o código 1.', $log);

        // De novo no mesmo minuto: a trava não deixa repetir.
        temp_project::cli($this->root, ['cron:run']);
        $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM queue_jobs')->fetchColumn());
    }

    // ------------------------------------------------------------------

    private function project(string $dbHost = '127.0.0.1', string $dbPort = '3306'): void
    {
        $database = $this->database !== '' ? $this->database : 'mucrm_sem_banco';
        $user     = var_export((string) (getenv('MUCRM_TEST_MYSQL_USER') ?: 'root'), true);
        $pass     = var_export((string) (getenv('MUCRM_TEST_MYSQL_PASS') ?: ''), true);

        $this->root = temp_project::create('mucrm_cmd_', [
            'config/system.php' => <<<PHP
<?php

return [
    'theme'       => 'default',
    'stack'       => 'php',
    'url'         => 'http://127.0.0.1',
    'app_key'     => 'chave-do-teste-de-comandos-0123456789',
    'environment' => 'local',
    'debug'       => false,
    'timezone'    => 'America/Sao_Paulo',
    'log'         => ['driver' => 'file', 'level' => 'debug', 'format' => 'line'],
    'cache'       => ['default' => 'file'],
    'queue'       => ['default' => 'database'],
    'database'    => [
        'default' => 'mysql',
        'mysql'   => [
            'connection' => [
                'driver'   => 'mysql',
                'host'     => '{$dbHost}',
                'port'     => '{$dbPort}',
                'database' => '{$database}',
                'username' => {$user},
                'password' => {$pass},
            ],
        ],
    ],
];
PHP,
            'app/console/commands/import_customers_command.php' => <<<'PHP'
<?php

namespace MUCRM\console\commands;

use MUCRM\engine\console\command;

class import_customers_command extends command
{
    protected string $name = 'clientes:importar';

    protected string $description = 'Importa a planilha de clientes (CSV)';

    protected array $arguments = ['arquivo' => 'Caminho do CSV (nome;cnpj)'];

    protected array $options = [
        'dry-run' => 'Só confere a planilha, não grava nada',
        'limite=' => 'Máximo de clientes',
    ];

    public function handle(): int
    {
        $file = base_path($this->argument('arquivo'));

        if (!is_file($file)) {
            $this->error('Arquivo não encontrado: ' . $this->argument('arquivo'));

            return self::FAILURE;
        }

        $rows  = array_slice(file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES), 1);
        $limit = $this->option('limite');
        $rows  = $limit === null ? $rows : array_slice($rows, 0, (int) $limit);

        if ($this->option('dry-run')) {
            $this->line('Conferido (nada gravado): ' . count($rows) . ' cliente(s) em ' . $this->argument('arquivo'));

            return self::SUCCESS;
        }

        $names = array_map(static fn (string $row): string => explode(';', $row)[0], $rows);
        file_put_contents(base_path('storage/importados.txt'), implode("\n", $names) . "\n");
        $this->line('Importados: ' . count($names) . ' cliente(s)');

        return self::SUCCESS;
    }
}
PHP,
            'app/console/commands/stock_check_command.php' => <<<'PHP'
<?php

namespace MUCRM\console\commands;

use MUCRM\engine\console\command;

class stock_check_command extends command
{
    protected string $name = 'estoque:conferir';

    public function schedule(): ?string
    {
        return '* * * * *';
    }

    public function handle(): int
    {
        $this->error('Divergência na loja 3');

        return self::FAILURE;
    }
}
PHP,
            'app/console/commands/yearly_report_command.php' => <<<'PHP'
<?php

namespace MUCRM\console\commands;

use MUCRM\engine\console\command;

class yearly_report_command extends command
{
    protected string $name = 'relatorios:anual';

    public function schedule(): ?string
    {
        return '0 0 1 1 *';
    }

    public function handle(): int
    {
        return self::SUCCESS;
    }
}
PHP,
            'app/modules/finance/commands/close_month_command.php' => <<<'PHP'
<?php

namespace MUCRM\modules\finance\commands;

use MUCRM\engine\console\command;

class close_month_command extends command
{
    protected string $name = 'financeiro:fechar-mes';

    protected string $description = 'Fecha o mês do financeiro';

    protected array $options = ['mes=' => 'Mês (atual ou anterior)'];

    public function schedule(): ?string
    {
        return '* * * * *';
    }

    public function scheduled_arguments(): array
    {
        return ['--mes=anterior'];
    }

    public function handle(): int
    {
        file_put_contents(base_path('storage/fechamento.txt'), 'mes=' . $this->option('mes') . "\n");

        return self::SUCCESS;
    }
}
PHP,
        ] + temp_project::queue_migrations());
    }

    private function db(): PDO
    {
        $dsn = preg_replace('/dbname=[^;]+/', 'dbname=' . $this->database, (string) getenv('MUCRM_TEST_MYSQL_DSN'));

        return new PDO($dsn, getenv('MUCRM_TEST_MYSQL_USER') ?: null, getenv('MUCRM_TEST_MYSQL_PASS') ?: null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }
}
