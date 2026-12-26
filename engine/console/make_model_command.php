<?php

namespace MUCRM\engine\console;

use MUCRM\engine\database\migrations\migration_creator;

/**
 * make:model — creates a model (the class that reads and writes a table).
 *
 *   php mucrm make:model user                   → app/shared/models/user.php (table users)
 *   php mucrm make:model modules/finance entry  → app/modules/finance/models/entry.php
 *   php mucrm make:model entry --module=finance → the same
 *
 * Options: -m / --migration also creates the table migration; --table= sets the table
 * name; --prefix= adds a prefix to it. The id is a number that counts up by itself; --uuid
 * uses a uuid in the model and in the migration.
 */
final class make_model_command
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
        try {
            [$positionals, $flags] = scaffolding::parse_argv($argv, ['module', 'migration', 'prefix', 'table', 'uuid'], 2);

            if ($positionals === []) {
                $this->usage($out);

                return 1;
            }

            // Accepts: make:model modules/finance entry  |  make:model user_data
            if (count($positionals) >= 2) {
                $pathArg = $positionals[0];
                $nameArg = $positionals[1];
            } else {
                $pathArg = null;
                $nameArg = $positionals[0];
            }

            $class = scaffolding::snake($nameArg);
            scaffolding::assert_identifier($class, 'Model name');

            $useUuid   = !empty($flags['uuid']);
            $withMig   = !empty($flags['migration']);
            $prefix    = isset($flags['prefix']) ? trim((string) $flags['prefix']) : '';
            $tableFlag = isset($flags['table']) ? scaffolding::snake((string) $flags['table']) : '';

            if ($tableFlag !== '') {
                scaffolding::assert_identifier($tableFlag, 'Table name');
                $table = $tableFlag;
            } else {
                $table = scaffolding::pluralize($class);
            }

            if ($prefix !== '') {
                $prefix = scaffolding::snake($prefix);
                scaffolding::assert_identifier($prefix, 'Prefix');
                $table = rtrim($prefix, '_') . '_' . $table;
            }

            $module = generator::module($flags['module'] ?? null);

            if ($module !== null && $pathArg !== null) {
                throw new \InvalidArgumentException('Use --module= or the modules/{module} path, not both.');
            }

            if ($module !== null) {
                $target                 = generator::place('models', $class, $module);
                [$absolute, $namespace] = [$target['path'], $target['namespace']];
            } else {
                [$absolute, $namespace] = $this->resolve_target($pathArg, $class);
            }
            $contents = $this->stub($namespace, $class, $table, $useUuid);

            $files = [$absolute => $contents];

            if ($withMig) {
                // Model of a module: the migration goes to app/modules/{module}/migrations.
                $segments  = $pathArg !== null ? scaffolding::path_segments($pathArg) : [];
                $migModule = $module ?? (($segments[0] ?? '') === 'modules' ? ($segments[1] ?? null) : null);
                $migPath   = $migModule !== null ? generator::migrations_path($migModule) : null;

                // Create the model and the migration, or none of them.
                [$migration, $stub] = (new migration_creator())->plan('create_' . $table . '_table', $migPath, $table, true, $useUuid);
                $files[$migration]  = $stub;
            }

            scaffolding::write_files($files);
            $out->line('Model created: ' . scaffolding::relative($absolute));

            if ($withMig) {
                $out->line('Migration created: ' . scaffolding::relative($migration));
            }

            return 0;
        } catch (\Throwable $e) {
            return scaffolding::fail($out, $e, $this->usage(...));
        }
    }

    /**
     * Decides the file and the namespace of the model.
     *
     * @return array{0: string, 1: string} [absolutePath, namespace]
     */
    private function resolve_target(?string $pathArg, string $class): array
    {
        if ($pathArg === null || trim($pathArg) === '') {
            $dir = base_path('app/shared/models');

            return [
                $dir . DIRECTORY_SEPARATOR . $class . '.php',
                'MUCRM\\shared\\models',
            ];
        }

        $segments = scaffolding::path_segments($pathArg);

        if ($segments === []) {
            throw new \InvalidArgumentException('Invalid path.');
        }

        if (($segments[0] ?? '') === 'modules') {
            if (count($segments) < 2) {
                throw new \InvalidArgumentException('Use: make:model modules/{module} {name}');
            }

            $module   = $segments[1];
            $extra    = array_slice($segments, 2);
            $relative = array_merge([$module, 'models'], $extra);
            $dir      = base_path('app/modules/' . implode('/', $relative));
            $nsParts  = array_merge(['MUCRM', 'modules', $module, 'models'], $extra);

            return [
                $dir . DIRECTORY_SEPARATOR . $class . '.php',
                implode('\\', $nsParts),
            ];
        }

        // Another folder inside app/ (e.g. http/admin)
        $dir     = base_path('app/' . implode('/', $segments) . '/models');
        $nsParts = array_merge(['MUCRM'], $segments, ['models']);

        return [
            $dir . DIRECTORY_SEPARATOR . $class . '.php',
            implode('\\', $nsParts),
        ];
    }

    private function stub(string $namespace, string $class, string $table, bool $useUuid): string
    {
        $useLine = $useUuid
            ? "use MUCRM\\engine\\eloquent\\concerns\\has_uuids;\n"
            : '';
        $trait   = $useUuid ? "\n    use has_uuids;\n" : "\n";

        return <<<PHP
<?php

/**
 * Generated by the MUCRM Framework.
 * Questions: https://mucrm.com.br/docs
 */

namespace {$namespace};

use MUCRM\\engine\\database\\schema;
{$useLine}
class {$class} extends schema
{{$trait}
    protected string \$table = '{$table}';

    protected string \$primaryKey = 'id';

    protected \$fillable = [
        //
    ];

    protected \$casts = [
        //
    ];
}

PHP;
    }

    private function usage(output $out): void
    {
        $out->error("Usage:");
        $out->error("  php mucrm make:model user_data");
        $out->error("  php mucrm make:model UserData -m");
        $out->error("  php mucrm make:model modules/finance entry -m --prefix=mucrm");
        $out->error("  php mucrm make:model user --table=accounts");
    }
}
