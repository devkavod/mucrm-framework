<?php

namespace MUCRM\engine\console;

/**
 * make:handler — creates a handler (the class that answers a route) and its view (or page), on the
 * project's stack.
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
 *                                                  store, edit, update, destroy) + one page per screen:
 *                                                  pages/admin/products/Index.vue, Create.vue and Edit.vue
 *
 * The stack comes from config/system.php ('stack'). The _handler suffix is automatic and folders
 * come out in snake_case. If any of the files already exists, nothing is created.
 *
 * These forms also work: make:handler web/user profile and make:handler modules/finance/admin
 * entry.
 */
final class make_handler_command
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
            [$positionals, $flags] = scaffolding::parse_argv($argv, ['module', 'resource'], 2);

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

            $out->line('Handler created: ' . scaffolding::relative($handler['path']));
            $out->line(($stack === 'php' ? 'View created:    ' : 'Page created:   ') . scaffolding::relative($page['path']));

            return 0;
        } catch (\Throwable $e) {
            return scaffolding::fail($out, $e, $this->usage(...));
        }
    }

    /**
     * --resource: creates the handler with index/create/store/edit/update/destroy and one page per
     * screen (Index, Create and Edit), each in its own file. Prints the routes for you to paste in
     * routes/web.php.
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

        $out->line('Handler created: ' . scaffolding::relative($handler['path']));

        foreach ($pages as $page) {
            $out->line(($stack === 'php' ? 'View created:    ' : 'Page created:   ') . scaffolding::relative($page['path']));
        }

        $out->line();
        $out->line("Routes (use {$handler['namespace']}\\{$handler['class']};):");

        foreach (generator::resource_routes($handler) as $route) {
            $out->line('  ' . $route);
        }

        return 0;
    }

    /**
     * Separates the module from the name: modules/blog/admin/entry → ['admin/entry', 'blog'].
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
        $out->error('Usage:');
        $out->error('  php mucrm make:handler Home');
        $out->error('  php mucrm make:handler Admin/Dashboard');
        $out->error('  php mucrm make:handler Home --module=blog');
        $out->error('  php mucrm make:handler Admin/Products --resource   (Index, Create and Edit pages)');
    }
}
