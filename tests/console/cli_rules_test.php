<?php

namespace MUCRM\Tests\console;

use MUCRM\engine\console\{application, output};
use MUCRM\Tests\support\temp_project;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Regras do php mucrm que valem para todos os comandos do framework: a ajuda não executa
 * nada, opção errada para tudo, comando que não existe é erro e a trava de produção.
 * O CLI roda em outro processo, num projeto temporário sem banco no ar.
 */
class cli_rules_test extends TestCase
{
    private string $root = '';

    protected function tearDown(): void
    {
        temp_project::remove($this->root);
    }

    private function project(string $environment = 'local', string $driver = 'mysql'): void
    {
        $this->root = temp_project::create('mucrm_rules_', [
            'config/system.php' => <<<PHP
<?php

return [
    'theme'       => 'default',
    'stack'       => 'php',
    'app_key'     => 'chave-do-teste-das-regras-0123456789',
    'environment' => '{$environment}',
    'debug'       => false,
    'timezone'    => 'America/Sao_Paulo',
    'log'         => ['driver' => 'file', 'level' => 'debug', 'format' => 'line'],
    'cache'       => ['default' => 'file'],
    'queue'       => ['default' => 'database'],
    'database'    => [
        'default' => '{$driver}',
        'mysql'   => [
            'connection' => [
                'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => '1',
                'database' => 'nao_existe', 'username' => 'app', 'password' => 'segredo-do-banco',
            ],
        ],
    ],
];
PHP,
        ]);
    }

    /** @return array{0: int, 1: string} */
    private function run_in_process(string ...$args): array
    {
        $out  = output::buffer();
        $code = (new application())->run(['mucrm', ...$args], $out);

        return [$code, implode("\n", array_column($out->lines(), 'text'))];
    }

    public function test_help_of_every_framework_command_runs_nothing(): void
    {
        foreach (application::engine_commands() as $command) {
            foreach (['--help', '-h'] as $flag) {
                [$code, $text] = $this->run_in_process($command, $flag);

                $this->assertSame(0, $code, $command);
                $this->assertStringStartsWith('Usage: php mucrm {command}', $text);
                $this->assertStringContainsString("  {$command}", $text);
            }
        }
    }

    public function test_help_shows_only_the_command_asked(): void
    {
        [, $text] = $this->run_in_process('migrate:fresh', '--force', '--help');
        $this->assertSame("Usage: php mucrm {command}\n\n  migrate:fresh [--path=dir] [--seed] [--pretend] [--force]", $text);

        // A linha de continuação do jobs:work vem junto.
        [, $text] = $this->run_in_process('jobs:work', '--help');
        $this->assertStringContainsString('long-running worker', $text);
        $this->assertStringNotContainsString('jobs:failed', $text);

        [, $text] = $this->run_in_process('make:handler', '-h');
        $this->assertStringContainsString('--resource', $text);
    }

    public function test_migrate_fresh_help_does_not_reach_the_database(): void
    {
        $this->project();

        [$code, $out, $err] = temp_project::cli($this->root, ['migrate:fresh', '--help']);

        $this->assertSame(0, $code, $out . $err);
        $this->assertSame('', $err);
        $this->assertFileDoesNotExist($this->root . '/storage/framework/migrate.lock');
    }

    public function test_unknown_command_is_an_error(): void
    {
        $this->project();

        [$code, $out, $err] = temp_project::cli($this->root, ['migrat']);
        $this->assertSame(1, $code);
        $this->assertSame('', $out);
        $this->assertStringStartsWith("Unknown command: migrat\n", str_replace("\r\n", "\n", $err));

        foreach ([[], ['help'], ['--help'], ['-h']] as $args) {
            [$code, $out] = temp_project::cli($this->root, $args);
            $this->assertSame(0, $code);
            $this->assertStringContainsString('MUCRM CLI', $out);
        }
    }

    /** @return array<string, array{0: list<string>}> */
    public static function wrong_options(): array
    {
        $cases = [
            ['migrate', '--pretned'], ['migrate', '--step=2'], ['migrate', '--path=nao/existe'],
            ['migrate:fresh', '--sed'], ['migrate:fresh', 'agora'], ['migrate:rollback', '--step=abc'], ['migrate:rollback', '--step=0'],
            ['migrate:rollback', '--seed'], ['migrate:status', '--all'], ['db:seed', '--clas=x'],
            ['jobs:failed', '--limit=abc'], ['jobs:retry', '1', '--queue=x'], ['jobs:forget', '--all'],
            ['jobs:flush', '--odler=7d'], ['jobs:flush', '--older='], ['jobs:run', '--quue=email'], ['jobs:work', '--quue=email'],
            ['cron:run', '--force'], ['cache:compile', '--force'], ['docker', '--publish'],
            ['publish:cors', '--force'], ['publish:roles', '--force'], ['make:auth', '--vue'],
            ['make:migration', 'criar_x', '--tabel=x'], ['make:migration', 'criar_x', '--path=../fora'],
            ['make:job', 'a', 'b'], ['make:job', 'a', '--unit'], ['make:job', '-x'], ['make:seeder', 'x', '--alias=1'], ['make:module', 'loja', '--table=x'],
            ['make:model', 'x', '--resource'], ['make:page', 'Home', '--uuid'], ['publish:view', 'errors', '--module=x'],
        ];

        $named = [];

        foreach ($cases as $case) {
            $named[implode(' ', $case)] = [$case];
        }

        return $named;
    }

    /** @param list<string> $args */
    #[DataProvider('wrong_options')]
    public function test_wrong_option_stops_the_command(array $args): void
    {
        $before = $this->files();

        [$code, $text] = $this->run_in_process(...$args);

        $this->assertSame(1, $code, $text);
        // Parou na leitura das opções, não num erro de banco mais adiante.
        $this->assertStringNotContainsString('banco de dados', $text);
        $this->assertStringNotContainsString("ERROR {$args[0]}:", $text);
        $this->assertSame($before, $this->files());
    }

    /** @return list<string> */
    private function files(): array
    {
        $files = array_merge(glob(base_path('{app,app/*,database,database/*,config,themes}/*'), GLOB_BRACE) ?: []);
        sort($files);

        return $files;
    }

    public function test_connection_error_shows_the_reason_in_the_terminal(): void
    {
        $this->project();

        foreach ([['migrate'], ['migrate:status'], ['jobs:failed']] as $args) {
            [$code, , $err] = temp_project::cli($this->root, $args);

            $this->assertSame(1, $code);
            $this->assertStringContainsString('Erro ao conectar ao banco de dados (SQLSTATE', $err);
            $this->assertStringNotContainsString('segredo-do-banco', $err);
        }
    }

    public function test_migrate_creates_the_storage_folder_of_its_lock(): void
    {
        $this->project();
        temp_project::remove($this->root . '/storage');

        [, , $err] = temp_project::cli($this->root, ['migrate']);

        $this->assertStringNotContainsString('migration lock', $err);
        $this->assertDirectoryExists($this->root . '/storage/framework');
    }

    public function test_connection_reason_never_goes_to_the_web(): void
    {
        $error = new \RuntimeException('Erro ao conectar ao banco de dados', 500, new \PDOException('SQLSTATE[HY000] [1045] user@10.0.0.5'));

        $this->assertStringContainsString('10.0.0.5', application::error_message($error, 'cli'));
        $this->assertSame('Erro ao conectar ao banco de dados', application::error_message($error, 'apache2handler'));
        $this->assertSame('Erro ao conectar ao banco de dados', application::error_message($error, 'cli-server'));

        // Só a causa de banco aparece.
        $other = new \RuntimeException('Falhou', 0, new \LogicException('detalhe'));
        $this->assertSame('Falhou', application::error_message($other, 'cli'));
    }

    public function test_commands_without_boot_name_migrations_in_the_project_time_zone(): void
    {
        $this->project();
        $now = new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo'));

        // make:migration sobe o motor; publish:* e make:auth não. O nome tem de sair no mesmo fuso.
        foreach ([['make:migration', '--create=clientes'], ['publish:roles'], ['make:auth']] as $args) {
            [$code, $out, $err] = temp_project::cli($this->root, $args);
            $this->assertSame(0, $code, $out . $err);
        }

        $files = glob($this->root . '/database/migrations/*.php') ?: [];
        $this->assertCount(5, $files);

        foreach ($files as $file) {
            $stamp = \DateTimeImmutable::createFromFormat('Y_m_d_His', substr(basename($file), 0, 17), $now->getTimezone());
            $this->assertEqualsWithDelta($now->getTimestamp(), $stamp->getTimestamp(), 60, basename($file));
        }
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function environments(): array
    {
        return [
            'local' => ['local', false], 'testing' => ['testing', false], 'development' => ['development', false], 'dev' => ['dev', false],
            'production' => ['production', true], 'prod' => ['prod', true], 'staging' => ['staging', true], 'vazio' => ['', true],
        ];
    }

    #[DataProvider('environments')]
    public function test_production_asks_for_force(string $environment, bool $asks): void
    {
        // Sem driver de banco, o comando que passa da trava falha na hora (não espera conexão).
        $this->project($environment, 'nenhum');

        foreach ([['migrate'], ['migrate:fresh'], ['db:seed']] as $args) {
            [$code, , $err] = temp_project::cli($this->root, $args);
            $this->assertSame(1, $code, 'sem banco o comando falha de qualquer jeito');
            $this->assertSame($asks, str_contains($err, 'Production environment: use --force'), $args[0] . ': ' . $err);
        }

        // Só leem: não pedem --force.
        foreach ([['migrate:status'], ['migrate', '--pretend'], ['migrate:fresh', '--pretend']] as $args) {
            [, , $err] = temp_project::cli($this->root, $args);
            $this->assertStringNotContainsString('--force', $err, implode(' ', $args));
        }
    }
}
