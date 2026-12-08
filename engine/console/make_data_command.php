<?php

namespace MUCRM\engine\console;

/**
 * make:data — cria uma classe data (formata a saída e valida a entrada) em app/http/data
 * (ou no módulo, com --module=).
 *
 *   php mucrm make:data user                → app/http/data/user_data.php
 *   php mucrm make:data UserData            → app/http/data/user_data.php
 *   php mucrm make:data post --module=blog  → app/modules/blog/data/post_data.php
 *
 * O nome é convertido para snake_case e recebe o sufixo _data.
 */
final class make_data_command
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

            $class = scaffolding::ensure_suffix(scaffolding::snake($positionals[0]), 'data');
            scaffolding::assert_identifier($class, 'Nome do data');

            $target   = generator::place('data', $class, generator::module($flags['module'] ?? null));
            $absolute = $target['path'];

            scaffolding::write_file($absolute, $this->stub($target['namespace'], $class));
            $out->line('Data criado: ' . scaffolding::relative($absolute));

            return 0;
        } catch (\Throwable $e) {
            return scaffolding::fail($out, $e, $this->usage(...));
        }
    }

    private function stub(string $namespace, string $class): string
    {
        return <<<PHP
<?php

/**
 * Gerado pelo MUCRM Framework.
 * Em caso de dúvidas, acesse: https://mucrm.com.br/docs
 */

namespace {$namespace};

use MUCRM\\engine\\http\\data;

class {$class} extends data
{
    /**
     * Saída: como o item vai para a página ou para a API.
     *   {$class}::make(\$model)->to_array()   {$class}::collection(\$models)
     */
    public function to_array(): array
    {
        \$row = \$this->source;

        return [
            // 'id' => \$row->id ?? null,
        ];
    }

    /**
     * Entrada: regras do formulário. No handler:
     *   \$data = {$class}::validate();          // criar
     *   \$data = {$class}::validate(\$model);    // editar (\$this->id = id do model)
     */
    public function rules(): array
    {
        return [
            // 'name' => 'required|max:120',
        ];
    }

    /**
     * Quem pode enviar. false responde 403. Ex.: return can('post.create');
     */
    public function authorize(): bool
    {
        return true;
    }
}

PHP;
    }

    private function usage(output $out): void
    {
        $out->error("Uso:");
        $out->error("  php mucrm make:data user");
        $out->error("  php mucrm make:data UserData");
        $out->error("  php mucrm make:data post --module=blog");
    }
}
