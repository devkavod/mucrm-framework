<?php

namespace MUCRM\engine\console;

final class make_data_command
{
    /**
     * @param list<string> $argv
     */
    public function handle(array $argv, output $out): int
    {
        try {
            [$positionals] = scaffolding::parse_argv($argv);

            if ($positionals === []) {
                $this->usage($out);

                return 1;
            }

            $class = scaffolding::ensure_suffix(scaffolding::snake($positionals[0]), 'data');
            scaffolding::assert_identifier($class, 'Nome do data');

            $dir      = base_path('app/http/data');
            $absolute = $dir . DIRECTORY_SEPARATOR . $class . '.php';

            scaffolding::write_file($absolute, $this->stub($class));
            $out->line('Data criado: ' . scaffolding::relative($absolute));

            return 0;
        } catch (\Throwable $e) {
            $out->error('ERRO: ' . $e->getMessage());
            $this->usage($out);

            return 1;
        }
    }

    private function stub(string $class): string
    {
        return <<<PHP
<?php

/**
 * Todos os direitos reservados. Licenciado pela MUCRM.
 * Em caso de dúvidas, acesse: https://mucrm.com.br/docs
 */

namespace MUCRM\\http\\data;

use MUCRM\\engine\\http\\data;

class {$class} extends data
{
    public function to_array(): array
    {
        \$row = \$this->source;

        return [
            // 'id' => \$row->id ?? null,
        ];
    }
}

PHP;
    }

    private function usage(output $out): void
    {
        $out->error("Uso:");
        $out->error("  php mucrm make:data user");
        $out->error("  php mucrm make:data UserData");
    }
}
