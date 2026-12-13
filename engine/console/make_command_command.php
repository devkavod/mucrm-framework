<?php

namespace MUCRM\engine\console;

/**
 * make:command — cria um comando do app no CLI.
 *
 *   php mucrm make:command import_customers --command=clientes:importar
 *       → app/console/commands/import_customers_command.php   (php mucrm clientes:importar)
 *   php mucrm make:command close_month --module=finance
 *       → app/modules/finance/commands/close_month_command.php (php mucrm finance:close-month)
 *
 * Sem --command, o nome no CLI é app:{nome} (ou {modulo}:{nome}), com '-' no lugar de '_'.
 * O comando aparece no "php mucrm" e pode ser agendado (schedule()).
 */
final class make_command_command
{
    /**
     * @param list<string> $argv Argumentos no formato do CLI: [0 => 'mucrm', 1 => comando, 2.. => argumentos].
     */
    public function handle(array $argv, output $out): int
    {
        try {
            [$positionals, $flags] = scaffolding::parse_argv($argv);

            if ($positionals === []) {
                $this->usage($out);

                return 1;
            }

            $class = scaffolding::ensure_suffix(scaffolding::snake($positionals[0]), 'command');
            scaffolding::assert_identifier($class, 'Nome do comando');

            $module = generator::module($flags['module'] ?? null);
            $name   = (string) ($flags['command'] ?? '');

            if ($name === '') {
                $base = str_replace('_', '-', (string) preg_replace('/_command$/', '', $class));
                $name = ($module !== null ? str_replace('_', '-', $module) : 'app') . ':' . $base;
            }

            if (!preg_match(command_registry::NAME_PATTERN, $name)) {
                throw new \InvalidArgumentException("Nome no CLI inválido: [{$name}]. Use letras minúsculas, números, '-' e ':' (ex.: clientes:importar).");
            }

            if (in_array($name, application::engine_commands(), true)) {
                throw new \InvalidArgumentException("[{$name}] já é um comando do framework: escolha outro nome com --command=.");
            }

            $target = generator::place('commands', $class, $module);

            scaffolding::write_file($target['path'], $this->stub($target['namespace'], $class, $name));

            $out->line('Comando criado: ' . scaffolding::relative($target['path']));
            $out->line("Rode: php mucrm {$name} --help");

            return 0;
        } catch (\Throwable $e) {
            return scaffolding::fail($out, $e, $this->usage(...));
        }
    }

    private function stub(string $namespace, string $class, string $name): string
    {
        return <<<PHP
<?php

/**
 * Gerado pelo MUCRM Framework.
 * Em caso de dúvidas, acesse: https://mucrm.com.br/docs
 */

namespace {$namespace};

use MUCRM\\engine\\console\\command;

class {$class} extends command
{
    protected string \$name = '{$name}';

    protected string \$description = 'Descreva em uma linha o que o comando faz';

    /** Argumentos, na ordem: nome => descrição. '?' no fim do nome: opcional. */
    protected array \$arguments = [
        // 'arquivo' => 'Caminho do arquivo CSV',
    ];

    /** Opções: nome => descrição. '=' no fim do nome: recebe valor (--limite=500). */
    protected array \$options = [
        // 'dry-run' => 'Só confere, não grava nada',
    ];

    /**
     * Cron opcional ('0 2 * * *', '@daily'): o cron:run põe o comando na fila.
     * null = só roda quando chamado.
     */
    public function schedule(): ?string
    {
        return null;
    }

    public function handle(): int
    {
        // \$file = \$this->argument('arquivo');
        // if (\$this->option('dry-run')) { ... }

        \$this->line('Pronto.');

        return self::SUCCESS;
    }
}

PHP;
    }

    private function usage(output $out): void
    {
        $out->error('Uso:');
        $out->error('  php mucrm make:command import_customers --command=clientes:importar');
        $out->error('  php mucrm make:command close_month --module=finance');
    }
}
