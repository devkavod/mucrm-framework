<?php

namespace MUCRM\engine\console;

/**
 * make:seeder — cria um seeder em database/seeders (ou no módulo, com --module=).
 *
 *   php mucrm make:seeder brand            → database/seeders/brand_seeder.php
 *   php mucrm make:seeder database_seeder  → o seeder principal, que o db:seed roda
 *   php mucrm make:seeder post --module=blog → app/modules/blog/seeders/post_seeder.php
 *
 * O nome é convertido para snake_case e recebe o sufixo _seeder.
 */
final class make_seeder_command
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

            $class = scaffolding::ensure_suffix(scaffolding::snake($positionals[0]), 'seeder');
            scaffolding::assert_identifier($class, 'Nome do seeder');

            $module   = generator::module($flags['module'] ?? null);
            $target   = generator::place('seeders', $class, $module);
            $absolute = $target['path'];

            // O db:seed acha os do projeto pelo nome curto; os de módulo, pela classe completa
            // (entre aspas: sem elas, o bash come as barras).
            $run = $module === null ? $class : '"' . $target['namespace'] . '\\' . $class . '"';

            $contents = $class === db_seed_command::DEFAULT_SEEDER && $module === null
                ? $this->main_stub($target['namespace'])
                : $this->stub($target['namespace'], $class, $run);

            scaffolding::write_file($absolute, $contents);
            $out->line('Seeder criado: ' . scaffolding::relative($absolute));
            $out->line("Rode com: php mucrm db:seed --class={$run}");

            return 0;
        } catch (\Throwable $e) {
            return scaffolding::fail($out, $e, $this->usage(...));
        }
    }

    private function stub(string $namespace, string $class, string $run): string
    {
        return <<<PHP
<?php

/**
 * Gerado pelo MUCRM Framework.
 * Em caso de dúvidas, acesse: https://mucrm.com.br/docs
 */

namespace {$namespace};

use MUCRM\\engine\\database\\seeders\\seeder;

/**
 * Rode com: php mucrm db:seed --class={$run}
 * ou chame no database_seeder: \$this->call(\\{$namespace}\\{$class}::class);
 */
class {$class} extends seeder
{
    public function run(): void
    {
        // Exemplo:
        // brand::create(['name' => 'Apple', 'slug' => 'apple']);
    }
}

PHP;
    }

    private function main_stub(string $namespace): string
    {
        return <<<PHP
<?php

/**
 * Gerado pelo MUCRM Framework.
 * Em caso de dúvidas, acesse: https://mucrm.com.br/docs
 */

namespace {$namespace};

use MUCRM\\engine\\database\\seeders\\seeder;

/**
 * Seeder principal: o php mucrm db:seed roda este, e ele chama os outros, na ordem.
 * Para recriar as tabelas e popular de novo: php mucrm migrate:refresh --seed
 */
class database_seeder extends seeder
{
    public function run(): void
    {
        \$this->call([
            // brand_seeder::class,
        ]);
    }
}

PHP;
    }

    private function usage(output $out): void
    {
        $out->error('Uso:');
        $out->error('  php mucrm make:seeder brand               → database/seeders/brand_seeder.php');
        $out->error('  php mucrm make:seeder post --module=blog  → app/modules/blog/seeders/post_seeder.php');
    }
}
