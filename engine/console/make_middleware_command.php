<?php

namespace MUCRM\engine\console;

/**
 * make:middleware — cria um middleware em app/http/middlewares (ou no módulo, com --module=).
 *
 *   php mucrm make:middleware ensure_active
 *   php mucrm make:middleware ensure_active --alias=active
 *   php mucrm make:middleware ensure_author --module=blog  → app/modules/blog/middlewares/
 *
 * --alias define o nome usado nas rotas (padrão: o próprio nome da classe).
 */
final class make_middleware_command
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

            $class = scaffolding::snake($positionals[0]);
            scaffolding::assert_identifier($class, 'Nome do middleware');

            $alias = isset($flags['alias'])
                ? trim((string) $flags['alias'])
                : $class;

            if ($alias === '') {
                throw new \InvalidArgumentException('Alias inválido.');
            }

            $target   = generator::place('middlewares', $class, generator::module($flags['module'] ?? null));
            $absolute = $target['path'];

            scaffolding::write_file($absolute, $this->stub($target['namespace'], $class, $alias));
            $out->line('Middleware criado: ' . scaffolding::relative($absolute));
            $out->line("Alias: {$alias}");

            return 0;
        } catch (\Throwable $e) {
            return scaffolding::fail($out, $e, $this->usage(...));
        }
    }

    private function stub(string $namespace, string $class, string $alias): string
    {
        $aliasExport = var_export($alias, true);

        return <<<PHP
<?php

/**
 * Gerado pelo MUCRM Framework.
 * Em caso de dúvidas, acesse: https://mucrm.com.br/docs
 */

namespace {$namespace};

use MUCRM\\engine\\http\\middleware\\middleware;
use MUCRM\\engine\\support\\auth\\auth;

/**
 * Middleware gerado via CLI.
 *
 * Uso nas rotas: middleware => [{$aliasExport}]
 * ou: middleware => [\\{$namespace}\\{$class}::class]
 */
class {$class} extends middleware
{
    protected string \$alias = {$aliasExport};

    public function handle(): bool
    {
        // Exemplo: exige usuário logado (ajuste conforme a necessidade)
        if (!auth::check('user')) {
            res()->to('/');

            return false;
        }

        return true;
    }
}

PHP;
    }

    private function usage(output $out): void
    {
        $out->error("Uso:");
        $out->error("  php mucrm make:middleware ensure_active");
        $out->error("  php mucrm make:middleware EnsureActive --alias=auth:active");
        $out->error("  php mucrm make:middleware ensure_author --module=blog");
    }
}
