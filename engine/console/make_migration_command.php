<?php

namespace MUCRM\engine\console;

use MUCRM\engine\database\migrations\migration_creator;

/**
 * make:migration — creates a migration (a file that creates or changes a table) in
 * database/migrations.
 *
 *   php mucrm make:migration --create=customers        → create_customers_table (creates the table)
 *   php mucrm make:migration add_score_to_users        → changes the table users (guessed from the name)
 *   php mucrm make:migration --table=users             → update_users_table (changes the table)
 *
 * --module=blog writes to app/modules/blog/migrations (migrate reads that folder on its own);
 * --path= writes to another folder.
 */
final class make_migration_command
{
    /**
     * Runs the command.
     *
     * @param list<string> $argv CLI-style arguments: [0 => 'mucrm', 1 => command, 2.. => arguments].
     * @param output       $out  Command output (terminal or buffer).
     * @return int Exit code: 0 on success.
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
            } elseif (!str_starts_with($arg, '-') && $name === null) {
                $name = $arg;
            } else {
                $out->error("Unknown option: {$arg}");
                $this->usage($out);

                return 1;
            }
        }

        if (($name === null || trim($name) === '') && is_string($create) && $create !== '') {
            $name = 'create_' . $create . '_table';
        }

        if (($name === null || trim($name) === '') && is_string($table) && $table !== '') {
            $name = 'update_' . $table . '_table';
        }

        if (!is_string($name) || trim($name) === '') {
            $this->usage($out);

            return 1;
        }

        $isCreate = $create !== null
            || preg_match('/^create[_A-Z]/i', $name) === 1;

        try {
            if ($path !== null && preg_match('#(^|[/\\\\])\.\.([/\\\\]|$)#', $path)) {
                throw new \InvalidArgumentException('Invalid --path: it cannot leave the project (..).');
            }

            if ($module !== null) {
                if ($path !== null) {
                    throw new \InvalidArgumentException('Use --module= or --path=, not both.');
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

        $out->line('Migration created: ' . scaffolding::relative($file));

        return 0;
    }

    private function usage(output $out): void
    {
        $out->error("Usage:");
        $out->error("  php mucrm make:migration --create=customers");
        $out->error("  php mucrm make:migration create_customers_table");
        $out->error("  php mucrm make:migration add_score_to_users");
        $out->error("  php mucrm make:migration add_score_to_users --table=users");
        $out->error("  php mucrm make:migration --table=users");
        $out->error("  php mucrm make:migration --create=posts --module=blog");
    }
}
