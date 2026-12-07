<?php

namespace MUCRM\engine\console;

use MUCRM\engine\database\migrations\migration_creator;

/**
 * make:model — cria um model.
 *
 *   php mucrm make:model user                   → app/shared/models/user.php (tabela users)
 *   php mucrm make:model modules/finance entry  → app/modules/finance/models/entry.php
 *   php mucrm make:model entry --module=finance → o mesmo
 *
 * Opções: -m / --migration também cria a migration da tabela; --table= define o nome
 * da tabela; --prefix= acrescenta um prefixo a ela; --no-uuid gera o model sem has_uuids.
 */
final class make_model_command
{
    /**
     * @param list<string> $argv Argumentos no formato do CLI: [0 => 'mucrm', 1 => comando, 2.. => argumentos].
     * @param output       $out  Saída do comando (terminal ou buffer).
     * @return int Código de saída: 0 em caso de sucesso.
     */
    public function handle(array $argv, output $out): int
    {
        try {
            [$positionals, $flags] = scaffolding::parse_argv($argv);

            if ($positionals === []) {
                $this->usage($out);

                return 1;
            }

            // make:model modules/finance entry  |  make:model user_data
            if (count($positionals) >= 2) {
                $pathArg = $positionals[0];
                $nameArg = $positionals[1];
            } else {
                $pathArg = null;
                $nameArg = $positionals[0];
            }

            $class = scaffolding::snake($nameArg);
            scaffolding::assert_identifier($class, 'Nome do model');

            $useUuid   = array_key_exists('uuid', $flags) ? (bool) $flags['uuid'] : true;
            $withMig   = !empty($flags['migration']);
            $prefix    = isset($flags['prefix']) ? trim((string) $flags['prefix']) : '';
            $tableFlag = isset($flags['table']) ? scaffolding::snake((string) $flags['table']) : '';

            if ($tableFlag !== '') {
                scaffolding::assert_identifier($tableFlag, 'Nome da tabela');
                $table = $tableFlag;
            } else {
                $table = scaffolding::pluralize($class);
            }

            if ($prefix !== '') {
                $prefix = scaffolding::snake($prefix);
                scaffolding::assert_identifier($prefix, 'Prefixo');
                $table = rtrim($prefix, '_') . '_' . $table;
            }

            $module = generator::module($flags['module'] ?? null);

            if ($module !== null && $pathArg !== null) {
                throw new \InvalidArgumentException('Use --module= ou o caminho modules/{modulo}, não os dois.');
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
                // Model de módulo: a migration vai para app/modules/{modulo}/migrations.
                $segments  = $pathArg !== null ? scaffolding::path_segments($pathArg) : [];
                $migModule = $module ?? (($segments[0] ?? '') === 'modules' ? ($segments[1] ?? null) : null);
                $migPath   = $migModule !== null ? generator::migrations_path($migModule) : null;

                // Model e migration: os dois ou nenhum.
                [$migration, $stub] = (new migration_creator())->plan('create_' . $table . '_table', $migPath, $table, true);
                $files[$migration]  = $stub;
            }

            scaffolding::write_files($files);
            $out->line('Model criado: ' . scaffolding::relative($absolute));

            if ($withMig) {
                $out->line('Migration criada: ' . scaffolding::relative($migration));
            }

            return 0;
        } catch (\Throwable $e) {
            return scaffolding::fail($out, $e, $this->usage(...));
        }
    }

    /**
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
            throw new \InvalidArgumentException('Caminho inválido.');
        }

        if (($segments[0] ?? '') === 'modules') {
            if (count($segments) < 2) {
                throw new \InvalidArgumentException('Use: make:model modules/{modulo} {nome}');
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

        // Caminho livre sob app/ (ex.: http/admin)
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
 * Gerado pelo MUCRM Framework.
 * Em caso de dúvidas, acesse: https://mucrm.com.br/docs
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
        $out->error("Uso:");
        $out->error("  php mucrm make:model user_data");
        $out->error("  php mucrm make:model UserData -m");
        $out->error("  php mucrm make:model modules/finance entry -m --prefix=mucrm");
        $out->error("  php mucrm make:model user --table=accounts --no-uuid");
    }
}
