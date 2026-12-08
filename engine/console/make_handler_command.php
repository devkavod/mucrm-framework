<?php

namespace MUCRM\engine\console;

/**
 * make:handler — cria um handler e a view (ou página) dele, na stack do projeto.
 *
 *   php mucrm make:handler Home                  → app/http/home_handler.php
 *                                                  + themes/default/home.mucrm.php         (stack php)
 *                                                  + themes/default/vue/pages/Home.vue     (stack vue)
 *                                                  + themes/default/react/pages/Home.jsx   (stack react)
 *   php mucrm make:handler Admin/Dashboard       → app/http/admin/dashboard_handler.php + view admin/dashboard
 *   php mucrm make:handler Home --module=blog    → app/modules/blog/handlers/home_handler.php
 *                                                  + app/modules/blog/views/{stack}/...
 *   php mucrm make:handler Admin/Products --resource
 *                                                → app/http/admin/products_handler.php (index, create,
 *                                                  store, edit, update, destroy) + uma página por tela:
 *                                                  pages/admin/products/Index.vue, Create.vue e Edit.vue
 *
 * A stack vem de config/system.php ('stack'). O sufixo _handler é automático e as pastas
 * saem em snake_case. Se algum dos arquivos já existir, nada é criado.
 *
 * Formas anteriores continuam valendo: make:handler web/user profile e
 * make:handler modules/finance/admin entry.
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
            [$positionals, $flags] = scaffolding::parse_argv($argv);

            if ($positionals === [] || count($positionals) > 2) {
                $this->usage($out);

                return 1;
            }

            [$name, $module] = $this->target(implode('/', $positionals), $flags['module'] ?? null);

            $stack   = generator::stack();
            $handler = generator::handler($name, $module);

            if (!empty($flags['resource'])) {
                return $this->resource($handler, $module, $stack, $out);
            }

            $page = generator::page($handler['page'], $module, $stack);

            scaffolding::write_files([
                $handler['path'] => generator::handler_stub($handler, $page),
                $page['path']    => $page['contents'],
            ], array_filter([$page['legacy'] ?? null]));

            $out->line('Handler criado: ' . scaffolding::relative($handler['path']));
            $out->line(($stack === 'php' ? 'View criada:    ' : 'Página criada:  ') . scaffolding::relative($page['path']));

            return 0;
        } catch (\Throwable $e) {
            return scaffolding::fail($out, $e, $this->usage(...));
        }
    }

    /**
     * --resource: o handler com index/create/store/edit/update/destroy e uma página por
     * tela (Index, Create e Edit), cada uma no seu arquivo. Mostra as rotas para colar.
     *
     * @param array{path: string, namespace: string, class: string, page: string} $handler
     */
    private function resource(array $handler, ?string $module, string $stack, output $out): int
    {
        $pages = [];

        foreach (['index' => 'Index', 'create' => 'Create', 'edit' => 'Edit'] as $action => $component) {
            $pages[$action] = generator::page($handler['page'] . '/' . $component, $module, $stack);
        }

        $files = [$handler['path'] => generator::resource_handler_stub($handler, $pages)];

        foreach ($pages as $page) {
            $files[$page['path']] = $page['contents'];
        }

        scaffolding::write_files($files, array_values(array_filter(array_column($pages, 'legacy'))));

        $out->line('Handler criado: ' . scaffolding::relative($handler['path']));

        foreach ($pages as $page) {
            $out->line(($stack === 'php' ? 'View criada:    ' : 'Página criada:  ') . scaffolding::relative($page['path']));
        }

        $out->line();
        $out->line("Rotas (use {$handler['namespace']}\\{$handler['class']};):");

        foreach (generator::resource_routes($handler) as $route) {
            $out->line('  ' . $route);
        }

        return 0;
    }

    /**
     * modules/blog/admin/entry (forma anterior) → ['admin/entry', 'blog'].
     *
     * @return array{0: string, 1: ?string}
     */
    private function target(string $name, ?string $module): array
    {
        $name  = trim(str_replace('\\', '/', $name), '/');
        $parts = explode('/', $name);

        if ($module === null && count($parts) >= 3 && strtolower($parts[0]) === 'modules') {
            $module = $parts[1];
            $name   = implode('/', array_slice($parts, 2));
        }

        return [$name, generator::module($module)];
    }

    private function usage(output $out): void
    {
        $out->error('Uso:');
        $out->error('  php mucrm make:handler Home');
        $out->error('  php mucrm make:handler Admin/Dashboard');
        $out->error('  php mucrm make:handler Home --module=blog');
        $out->error('  php mucrm make:handler Admin/Products --resource   (páginas Index, Create e Edit)');
    }
}
