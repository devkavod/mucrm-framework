<?php

namespace MUCRM\engine\console;

use MUCRM\engine\database\migrations\migration_creator;

/**
 * make:migration — cria um arquivo de migration em database/migrations.
 *
 *   php mucrm make:migration --create=players          → create_players_table (criação)
 *   php mucrm make:migration add_score_to_users        → alteração (tabela deduzida do nome)
 *   php mucrm make:migration --table=users             → update_users_table (alteração)
 *
 * --module=blog grava em app/modules/blog/migrations (o migrate lê essa pasta sozinho);
 * --path= grava em outra pasta.
 */
final class make_migration_command
{
    /**
     * @param list<string> $argv Argumentos no formato do CLI: [0 => 'mucrm', 1 => comando, 2.. => argumentos].
     * @param output       $out  Saída do comando (terminal ou buffer).
     * @return int Código de saída: 0 em caso de sucesso.
     */
    public function handle(array $argv, output $out): int
    {
        $name   = null;
        $create = null;
        $table  = null;
        $path   = null;
        $module = null;

        foreach (array_slice($argv, 2) as $arg) {
            if (str_starts_with($arg, '--create=')) {
                $create = substr($arg, 9);
            } elseif (str_starts_with($arg, '--table=')) {
                $table = substr($arg, 8);
            } elseif (str_starts_with($arg, '--path=')) {
                $path = substr($arg, 7);
            } elseif (str_starts_with($arg, '--module=')) {
                $module = substr($arg, 9);
            } elseif (!str_starts_with($arg, '--') && $name === null) {
                $name = $arg;
            }
        }

        if (($name === null || trim($name) === '') && is_string($create) && $create !== '') {
            $name = 'create_' . $create . '_table';
        }

        if (($name === null || trim($name) === '') && is_string($table) && $table !== '') {
            $name = 'update_' . $table . '_table';
        }

        if (!is_string($name) || trim($name) === '') {
            $out->error("Uso:");
            $out->error("  php mucrm make:migration --create=players");
            $out->error("  php mucrm make:migration create_players_table");
            $out->error("  php mucrm make:migration add_score_to_users");
            $out->error("  php mucrm make:migration add_score_to_users --table=users");
            $out->error("  php mucrm make:migration --table=users");
            $out->error("  php mucrm make:migration --create=posts --module=blog");

            return 1;
        }

        $isCreate = $create !== null
            || preg_match('/^create[_A-Z]/i', $name) === 1;

        try {
            if ($module !== null) {
                if ($path !== null) {
                    throw new \InvalidArgumentException('Use --module= ou --path=, não os dois.');
                }

                $path = generator::migrations_path((string) generator::module($module));
            }

            [$file, $stub] = (new migration_creator())->plan(
                $name,
                $path,
                $create ?? $table,
                $isCreate && $table === null
            );

            scaffolding::write_files([$file => $stub]);
        } catch (\Throwable $e) {
            return scaffolding::fail($out, $e, static fn () => null);
        }

        $out->line('Migration criada: ' . scaffolding::relative($file));

        return 0;
    }
}
