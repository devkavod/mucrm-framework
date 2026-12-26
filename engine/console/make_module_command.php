<?php

namespace MUCRM\engine\console;

/**
 * make:module — creates a module ready to open in the browser.
 *
 *   php mucrm make:module blog
 *     → app/modules/blog/routes.php                 route /blog (blog.home)
 *     → app/modules/blog/handlers/home_handler.php
 *     → app/modules/blog/views/home.mucrm.php       (stack vue: views/vue/Home.vue; react: views/react/Home.jsx)
 *     → app/modules/blog/permissions.php            module rules (the names get the blog. prefix)
 *
 * Module routes are loaded on their own (app/modules/{module}/routes*.php). To
 * add handlers, pages, models, jobs... to the module, use --module= on the other make:* commands.
 * If any of the files already exists, nothing is created.
 */
final class make_module_command
{
    /**
     * Runs the command and returns the exit code: 0 when all went well.
     *
     * @param list<string> $argv CLI-style arguments: [0 => 'mucrm', 1 => command, 2.. => arguments].
     */
    public function handle(array $argv, output $out): int
    {
        try {
            [$positionals] = scaffolding::parse_argv($argv, [], 1);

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

            $out->line("Module {$module} created:");

            foreach ([$routes, $handler['path'], $page['path'], $perms] as $path) {
                $out->line('  created  ' . scaffolding::relative($path));
            }

            $out->line();
            $out->line("Route: {$url} (to('{$module}.home'))");
            $out->line("Permissions: names get the {$module}. prefix (e.g. can('{$module}.post.edit'))");
            $out->line("More files in the module: php mucrm make:handler Name --module={$module}");
            $out->line('  (also make:page, make:model, make:migration, make:job, make:data and make:middleware)');

            return 0;
        } catch (\Throwable $e) {
            return scaffolding::fail($out, $e, $this->usage(...));
        }
    }

    /**
     * Contents of routes.php.
     *
     * @param array{namespace: string, class: string} $handler
     */
    private function routes_stub(string $module, string $url, array $handler): string
    {
        return <<<PHP
<?php

/**
 * Routes for the {$module} module. The framework loads
 * app/modules/{module}/routes*.php on its own: nothing to register.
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
 * Permissions for the {$module} module. Names get the module prefix on their own:
 * 'post.edit' here is '{$module}.post.edit' in can(), on the route (->middleware('can:{$module}.post.edit'))
 * and in the Vue/React props.can. The '*' rule runs first, and only for the {$module}.* permissions.
 *
 * app/permissions.php wins: to replace a rule from here, write the full name there.
 * See them all with: php mucrm permission:list
 */

// use MUCRM\\shared\\models\\user;

return [
    // Runs before the {$module}.* permissions: true allows, false denies, null continues.
    // '*' => fn (user \$user) => \$user->role === 'manager' ? true : null,

    // 'post.create' => fn (user \$user) => \$user->role === 'editor',
];

PHP;
    }

    private function usage(output $out): void
    {
        $out->error('Usage:');
        $out->error('  php mucrm make:module blog');
    }
}
