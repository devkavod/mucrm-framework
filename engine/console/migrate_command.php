<?php

namespace MUCRM\engine\console;

use MUCRM\engine\database\migrations\migrator;
use MUCRM\engine\database\migrations\migrator_exception;

/**
 * migrate, migrate:rollback, migrate:reset, migrate:refresh, migrate:fresh e migrate:status.
 *
 * Opções: --path= (pasta das migrations), --step= (rollback), --pretend (mostra o SQL
 * sem executar), --force (obrigatório quando system.environment é production) e --seed
 * (migrate, migrate:refresh e migrate:fresh: roda o database_seeder no fim, como o db:seed).
 *
 * Uma trava em storage/framework/migrate.lock impede duas execuções ao mesmo tempo
 * (CLI e MUCRM Studio usam o mesmo comando); migrate:status não usa a trava.
 */
final class migrate_command
{
    /**
     * @param list<string> $argv Argumentos no formato do CLI: [0 => 'mucrm', 1 => comando, 2.. => argumentos].
     * @param output       $out  Saída do comando (terminal ou buffer).
     * @return int Código de saída: 0 em caso de sucesso.
     */
    public function handle(array $argv, output $out): int
    {
        $action  = application::command_name($argv);
        $options = $this->parse_options($argv);
        $path    = $options['path'] ?? null;

        if (($options['force'] ?? false) !== true && $this->is_production()) {
            $out->error("Ambiente de produção: use --force para continuar.");

            return 1;
        }

        // Uma execução de migrations por vez: o CLI e o MUCRM Studio usam este mesmo
        // comando e, portanto, a mesma trava. migrate:status só lê e não precisa dela.
        $lock = null;

        if ($action !== 'migrate:status') {
            $lock = $this->acquire_lock();

            if ($lock === null) {
                $out->error('Outra execução de migrations está em andamento. Aguarde ela terminar e tente novamente.');

                return 1;
            }
        }

        try {
            $migrator = new migrator($path);

            if (($options['pretend'] ?? false) === true) {
                $migrator->pretend(true);
            }

            try {
                match ($action) {
                    'migrate' => $migrator->run(),
                    'migrate:rollback' => $migrator->rollback((int) ($options['step'] ?? 1)),
                    'migrate:reset' => $migrator->reset(),
                    'migrate:refresh' => $migrator->refresh(),
                    'migrate:fresh' => $migrator->fresh(),
                    'migrate:status' => $this->print_status($migrator, $out),
                    default => throw new migrator_exception("Ação desconhecida: {$action}"),
                };
            } catch (migrator_exception $e) {
                // Mostra o que já foi feito antes da falha (ex.: migrations já revertidas).
                foreach ($migrator->notes() as $note) {
                    $out->line($note);
                }

                $out->error('ERRO: ' . $e->getMessage());

                return 1;
            }

            foreach ($migrator->notes() as $note) {
                $out->line($note);
            }

            // --seed: depois das migrations, roda o database_seeder (como o db:seed).
            if (($options['seed'] ?? false) === true && in_array($action, ['migrate', 'migrate:refresh', 'migrate:fresh'], true)) {
                if (($options['pretend'] ?? false) === true) {
                    $out->line('--seed ignorado com --pretend.');

                    return 0;
                }

                return (new db_seed_command())->seed(db_seed_command::DEFAULT_SEEDER, $out);
            }

            return 0;
        } finally {
            if (is_resource($lock)) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    /**
     * Trava exclusiva (flock) em storage/framework/migrate.lock.
     * O sistema operacional libera a trava se o processo terminar de forma inesperada.
     *
     * @return resource|null null quando outra execução já detém a trava
     */
    private function acquire_lock()
    {
        $handle = @fopen(storage_path('framework/migrate.lock'), 'c');

        if ($handle === false) {
            throw new migrator_exception('Não foi possível criar a trava de migrations em storage/framework/migrate.lock (verifique a permissão de escrita).');
        }

        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return null;
        }

        return $handle;
    }

    private function print_status(migrator $migrator, output $out): void
    {
        $rows = $migrator->status();

        if ($rows === []) {
            $out->line("Nenhuma migration encontrada.");

            return;
        }

        $out->line(str_pad('Migration', 60) . str_pad('Batch', 8) . 'Status');
        $out->line(str_repeat('-', 80));

        foreach ($rows as $row) {
            $out->line(str_pad($row['name'], 60)
                . str_pad((string) ($row['batch'] ?? '-'), 8)
                . $row['status']);
        }
    }

    /**
     * @param list<string> $argv
     * @return array<string, mixed>
     */
    private function parse_options(array $argv): array
    {
        $options = [];

        foreach ($argv as $arg) {
            if ($arg === '--pretend') {
                $options['pretend'] = true;
            } elseif ($arg === '--force') {
                $options['force'] = true;
            } elseif ($arg === '--seed') {
                $options['seed'] = true;
            } elseif (str_starts_with($arg, '--path=')) {
                $options['path'] = substr($arg, 7);
            } elseif (str_starts_with($arg, '--step=')) {
                $options['step'] = max(1, (int) substr($arg, 7));
            }
        }

        return $options;
    }

    private function is_production(): bool
    {
        $env = function_exists('config') ? (string) config('system.environment', 'local') : 'local';

        return strtolower($env) === 'production';
    }
}
