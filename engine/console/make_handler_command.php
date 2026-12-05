<?php

namespace MUCRM\engine\console;

/**
 * make:handler — cria um handler (controller).
 *
 *   php mucrm make:handler user                         → app/http/user_handler.php
 *   php mucrm make:handler web/user profile             → app/http/web/user/profile_handler.php
 *   php mucrm make:handler modules/finance/admin entry  → app/modules/finance/handlers/admin/entry_handler.php
 *
 * O nome é convertido para snake_case e recebe o sufixo _handler; o namespace
 * acompanha a pasta de destino.
 */
final class make_handler_command
{
    /**
     * @param list<string> $argv Argumentos no formato do CLI: [0 => 'mucrm', 1 => comando, 2.. => argumentos].
     * @param output       $out  Saída do comando (terminal ou buffer).
     * @return int Código de saída: 0 em caso de sucesso.
     */
    public function handle(array $argv, output $out): int
    {
        try {
            [$positionals] = scaffolding::parse_argv($argv);

            if ($positionals === []) {
                $this->usage($out);

                return 1;
            }

            if (count($positionals) >= 2) {
                $pathArg = $positionals[0];
                $nameArg = $positionals[1];
            } else {
                $pathArg = null;
                $nameArg = $positionals[0];
            }

            $class = scaffolding::ensure_suffix(scaffolding::snake($nameArg), 'handler');
            scaffolding::assert_identifier($class, 'Nome do handler');

            [$absolute, $namespace] = $this->resolve_target($pathArg, $class);
            scaffolding::write_file($absolute, $this->stub($namespace, $class));

            $out->line('Handler criado: ' . scaffolding::relative($absolute));

            return 0;
        } catch (\Throwable $e) {
            $out->error('ERRO: ' . $e->getMessage());
            $this->usage($out);

            return 1;
        }
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function resolve_target(?string $pathArg, string $class): array
    {
        if ($pathArg === null || trim($pathArg) === '') {
            $dir = base_path('app/http');

            return [
                $dir . DIRECTORY_SEPARATOR . $class . '.php',
                'MUCRM\\http',
            ];
        }

        $segments = scaffolding::path_segments($pathArg);

        if ($segments === []) {
            throw new \InvalidArgumentException('Caminho inválido.');
        }

        // modules/finance/admin → app/modules/finance/handlers/admin
        if (($segments[0] ?? '') === 'modules') {
            if (count($segments) < 2) {
                throw new \InvalidArgumentException('Use: make:handler modules/{modulo}/... {nome}');
            }

            $module = $segments[1];
            $rest   = array_slice($segments, 2);
            $parts  = array_merge([$module, 'handlers'], $rest);
            $dir    = base_path('app/modules/' . implode('/', $parts));
            $ns     = array_merge(['MUCRM', 'modules', $module, 'handlers'], $rest);

            return [
                $dir . DIRECTORY_SEPARATOR . $class . '.php',
                implode('\\', $ns),
            ];
        }

        // web/user → app/http/web/user
        $dir = base_path('app/http/' . implode('/', $segments));
        $ns  = array_merge(['MUCRM', 'http'], $segments);

        return [
            $dir . DIRECTORY_SEPARATOR . $class . '.php',
            implode('\\', $ns),
        ];
    }

    private function stub(string $namespace, string $class): string
    {
        $isAdmin = str_contains($namespace, '\\admin') || str_contains($namespace, 'panels');
        $layout  = $isAdmin ? 'panels.admin._layouts.app' : '_layouts.app';

        return <<<PHP
<?php

/**
 * Gerado pelo MUCRM Framework.
 * Em caso de dúvidas, acesse: https://mucrm.com.br/docs
 */

namespace {$namespace};

use MUCRM\\engine\\support\\{request, responder};
use MUCRM\\http\\handler;

class {$class} extends handler
{
    protected string \$layout = '{$layout}';

    public function __invoke(request \$req, responder \$res)
    {
        return \$this->view('home', [])->title('Título');
    }
}

PHP;
    }

    private function usage(output $out): void
    {
        $out->error("Uso:");
        $out->error("  php mucrm make:handler user_handler");
        $out->error("  php mucrm make:handler web/user home_handler");
        $out->error("  php mucrm make:handler modules/finance/admin finance_handler");
    }
}
