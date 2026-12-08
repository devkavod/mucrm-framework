<?php

namespace MUCRM\engine\console;

/**
 * make:module — cria um módulo pronto para abrir no navegador.
 *
 *   php mucrm make:module blog
 *     → app/modules/blog/routes.php                 rota /blog (blog.home)
 *     → app/modules/blog/handlers/home_handler.php
 *     → app/modules/blog/views/home.mucrm.php       (stack vue: views/vue/Home.vue; react: views/react/Home.jsx)
 *     → app/modules/blog/permissions.php            regras do módulo (os nomes ganham o prefixo blog.)
 *
 * As rotas do módulo são carregadas sozinhas (app/modules/{modulo}/routes*.php). Para
 * acrescentar handlers, páginas, models, jobs... ao módulo, use --module= nos outros make:*.
 * Se algum dos arquivos já existir, nada é criado.
 */
final class make_module_command
{
    /**
     * @param list<string> $argv Argumentos no formato do CLI: [0 => 'mucrm', 1 => comando, 2.. => argumentos].
     */
    public function handle(array $argv, output $out): int
    {
        try {
            [$positionals] = scaffolding::parse_argv($argv);

            if (count($positionals) !== 1) {
                $this->usage($out);

                return 1;
            }

            $module  = generator::module($positionals[0]);
            $stack   = generator::stack();
            $handler = generator::handler('Home', $module);
            $page    = generator::page($handler['page'], $module, $stack);
            $routes  = \MUCRM\engine\core\kernel::base_path("app/modules/{$module}/routes.php");
            $url     = '/' . str_replace('_', '-', $module);
            $perms   = \MUCRM\engine\core\kernel::base_path("app/modules/{$module}/permissions.php");

            scaffolding::write_files([
                $routes          => $this->routes_stub($module, $url, $handler),
                $handler['path'] => generator::handler_stub($handler, $page),
                $page['path']    => $page['contents'],
                $perms           => $this->permissions_stub($module),
            ], array_filter([$page['legacy'] ?? null]));

            $out->line("Módulo {$module} criado:");

            foreach ([$routes, $handler['path'], $page['path'], $perms] as $path) {
                $out->line('  criado   ' . scaffolding::relative($path));
            }

            $out->line();
            $out->line("Rota: {$url} (to('{$module}.home'))");
            $out->line("Permissões: os nomes ganham o prefixo {$module}. (ex.: can('{$module}.post.edit'))");
            $out->line("Mais arquivos no módulo: php mucrm make:handler Nome --module={$module}");
            $out->line('  (também make:page, make:model, make:migration, make:job, make:data e make:middleware)');

            return 0;
        } catch (\Throwable $e) {
            return scaffolding::fail($out, $e, $this->usage(...));
        }
    }

    /** @param array{namespace: string, class: string} $handler */
    private function routes_stub(string $module, string $url, array $handler): string
    {
        return <<<PHP
<?php

/**
 * Rotas do módulo {$module}. O framework carrega sozinho os arquivos
 * app/modules/{modulo}/routes*.php: não é preciso registrar nada.
 */

use MUCRM\\engine\\support\\facades\\uri;
use {$handler['namespace']}\\{$handler['class']};

uri::get('{$url}', {$handler['class']}::class)->name('{$module}.home');

PHP;
    }

    private function permissions_stub(string $module): string
    {
        return <<<PHP
<?php

/**
 * Permissões do módulo {$module}. Os nomes ganham o prefixo do módulo sozinhos:
 * 'post.edit' aqui é '{$module}.post.edit' em can(), na rota (->middleware('can:{$module}.post.edit'))
 * e no props.can do Vue/React. O '*' daqui roda antes só das permissões {$module}.*
 *
 * O app/permissions.php vence: para trocar uma regra daqui, escreva lá o nome completo.
 * Veja todas com: php mucrm permission:list
 */

// use MUCRM\\shared\\models\\user;

return [
    // Roda antes das permissões {$module}.*: true libera, false nega, null segue.
    // '*' => fn (user \$user) => \$user->role === 'gerente' ? true : null,

    // 'post.create' => fn (user \$user) => \$user->role === 'editor',
];

PHP;
    }

    private function usage(output $out): void
    {
        $out->error('Uso:');
        $out->error('  php mucrm make:module blog');
    }
}
