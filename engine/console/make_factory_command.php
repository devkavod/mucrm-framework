<?php

namespace MUCRM\engine\console;

use MUCRM\engine\core\kernel;

/**
 * make:factory — creates a factory: a class that makes records with fake data, for tests and
 * seeders.
 *
 *   php mucrm make:factory customer                  → database/factories/customer_factory.php
 *   php mucrm make:factory order --module=vendas     → app/modules/vendas/factories/order_factory.php
 *   php mucrm make:factory customer --model=MUCRM\\shared\\models\\cliente
 *
 * If the model already exists, the factory already has its $fillable fields and a
 * fake value guessed from each name (cnpj, email, total, *_at...).
 */
final class make_factory_command
{
    /** Fake value guessed from the field name (the first pattern that matches). */
    private const GUESSES = [
        '/^(cnpj)$/'                                  => '$this->fake->cnpj()',
        '/^(cpf)$/'                                   => '$this->fake->cpf()',
        '/e_?mail/'                                   => '$this->fake->email()',
        '/(phone|telefone|celular|whatsapp)/'         => '$this->fake->phone()',
        '/^(cep|zip|zip_code|postal_code)$/'          => '$this->fake->cep()',
        '/^(city|cidade)$/'                           => '$this->fake->city()',
        '/^(state|uf|estado)$/'                       => '$this->fake->state()',
        '/(address|endereco|street|logradouro)/'      => '$this->fake->street_address()',
        '/(company|empresa|razao_social|fantasia)/'   => '$this->fake->company()',
        '/^(first_name|primeiro_nome)$/'              => '$this->fake->first_name()',
        '/^(last_name|sobrenome)$/'                   => '$this->fake->last_name()',
        '/^(name|nome)$/'                             => '$this->fake->name()',
        '/^(password|senha)$/'                        => "password_hash('senha-forte-123', PASSWORD_DEFAULT)",
        '/(total|price|preco|valor|amount|salario|salary)/' => '$this->fake->decimal(10, 5000)',
        '/(quantity|quantidade|qty|stock|estoque)/'   => '$this->fake->number(1, 100)',
        '/^(active|ativo|is_|has_)/'                  => 'true',
        '/(_at|_em)$/'                                => '$this->fake->date_time()',
        '/(date|data)/'                               => '$this->fake->date()',
        '/(uuid)$/'                                   => '$this->fake->uuid()',
        '/_id$/'                                      => 'null',
        '/(description|descricao|notes|observacao|obs)/' => '$this->fake->sentence()',
    ];

    /**
     * Runs the command and returns the exit code: 0 when all went well.
     *
     * @param list<string> $argv CLI-style arguments: [0 => 'mucrm', 1 => command, 2.. => arguments].
     */
    public function handle(array $argv, output $out): int
    {
        try {
            [$positionals, $flags] = scaffolding::parse_argv($argv, ['module', 'model'], 1);

            if ($positionals === []) {
                $this->usage($out);

                return 1;
            }

            $model = (string) preg_replace('/_factory$/', '', scaffolding::snake($positionals[0]));
            scaffolding::assert_identifier($model, 'Model name');

            $module = isset($flags['module']) ? scaffolding::snake((string) $flags['module']) : null;

            if ($module !== null) {
                scaffolding::assert_identifier($module, 'Module name');
            }

            $modelClass = isset($flags['model'])
                ? ltrim(str_replace('/', '\\', (string) $flags['model']), '\\')
                : ($module !== null ? "MUCRM\\modules\\{$module}\\models\\{$model}" : "MUCRM\\shared\\models\\{$model}");

            $class     = $model . '_factory';
            $namespace = $module !== null ? "MUCRM\\modules\\{$module}\\factories" : 'MUCRM\\database\\factories';
            $path      = $module !== null
                ? kernel::base_path("app/modules/{$module}/factories/{$class}.php")
                : kernel::base_path("database/factories/{$class}.php");

            scaffolding::write_file($path, self::stub($namespace, $class, $modelClass));

            $out->line('Factory created: ' . scaffolding::relative($path));

            if (!class_exists($modelClass)) {
                $out->line("The model {$modelClass} does not exist yet: create it with php mucrm make:model {$model}" . ($module !== null ? " --module={$module}" : ''));
            }

            $short = substr($modelClass, (int) strrpos($modelClass, '\\') + 1);
            $out->line("Use: {$short}::factory()->count(10)->create();");

            return 0;
        } catch (\Throwable $e) {
            return scaffolding::fail($out, $e, $this->usage(...));
        }
    }

    /**
     * Writes one line per $fillable field of the model, with the guessed value.
     *
     * @return list<string>
     */
    public static function definition_lines(string $modelClass): array
    {
        $fields = [];

        if (class_exists($modelClass)) {
            $defaults = (new \ReflectionClass($modelClass))->getDefaultProperties();
            $fields   = array_values(array_filter((array) ($defaults['fillable'] ?? []), 'is_string'));
        }

        if ($fields === []) {
            return ["            // 'name'  => \$this->fake->company(),", "            // 'email' => \$this->fake->email(),"];
        }

        $width = max(array_map('strlen', $fields)) + 2;
        $lines = [];

        foreach ($fields as $field) {
            $line = '            ' . str_pad("'{$field}'", $width) . ' => ' . self::guess($field) . ',';

            // A field such as customer_id points to another table: use the factory of that model to
            // create the record.
            if (preg_match('/^(.+)_id$/', strtolower($field), $related)) {
                $line .= " // e.g. {$related[1]}::factory()";
            }

            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * Returns the code of the fake value for the field, guessed from its name (when nothing matches: a word).
     */
    public static function guess(string $field): string
    {
        $field = strtolower($field);

        foreach (self::GUESSES as $pattern => $code) {
            if (preg_match($pattern, $field)) {
                return $code;
            }
        }

        return '$this->fake->word()';
    }

    private static function stub(string $namespace, string $class, string $modelClass): string
    {
        $short       = substr($modelClass, (int) strrpos($modelClass, '\\') + 1);
        $definition  = implode("\n", self::definition_lines($modelClass));

        return <<<PHP
<?php

/**
 * Generated by the MUCRM Framework.
 * Questions: https://mucrm.com.br/docs
 */

namespace {$namespace};

use MUCRM\\engine\\database\\factories\\factory;
use {$modelClass};

/**
 * {$short}::factory()->create();
 * {$short}::factory()->count(10)->create();
 */
class {$class} extends factory
{
    protected string \$model = {$short}::class;

    public function definition(): array
    {
        return [
{$definition}
        ];
    }

    // A variation of the record: {$short}::factory()->inactive()->create()
    // public function inactive(): static
    // {
    //     return \$this->state(['active' => false]);
    // }
}

PHP;
    }

    private function usage(output $out): void
    {
        $out->error('Usage:');
        $out->error('  php mucrm make:factory customer');
        $out->error('  php mucrm make:factory order --module=vendas');
        $out->error('  php mucrm make:factory customer --model=MUCRM\\shared\\models\\cliente');
    }
}
