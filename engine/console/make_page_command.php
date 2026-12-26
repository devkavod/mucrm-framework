<?php

namespace MUCRM\engine\console;

/**
 * make:page — creates the view (or page) for the project's stack, without a handler.
 *
 *   php mucrm make:page Home                  → themes/default/home.mucrm.php         (php stack)
 *                                               themes/default/vue/pages/Home.vue     (vue stack)
 *                                               themes/default/react/pages/Home.jsx   (react stack)
 *   php mucrm make:page Admin/UserProfile     → themes/default/admin/user_profile.mucrm.php or .../pages/admin/UserProfile.vue
 *   php mucrm make:page Home --module=blog    → app/modules/blog/views/{stack}/...
 *
 * The stack comes from config/system.php ('stack'); the command never asks. With app.ts /
 * app.tsx in the theme, the page is created in TypeScript. If the file already exists, nothing is created.
 *
 * It does not start the framework: it only reads config/system.php and writes the file.
 */
final class make_page_command
{
    /**
     * Runs the command and returns the exit code: 0 when all went well.
     *
     * @param list<string> $argv CLI-style arguments: [0 => 'mucrm', 1 => command, 2.. => arguments].
     */
    public function handle(array $argv, output $out): int
    {
        try {
            [$positionals, $flags] = scaffolding::parse_argv($argv, ['module'], 1);

            if (count($positionals) !== 1) {
                $this->usage($out);

                return 1;
            }

            $stack  = generator::stack();
            $module = generator::module($flags['module'] ?? null);
            $page   = generator::page($positionals[0], $module, $stack);

            scaffolding::write_files([$page['path'] => $page['contents']], array_filter([$page['legacy'] ?? null]));

            if ($stack === 'php') {
                $out->line('View created: ' . scaffolding::relative($page['path']));
                $out->line("In the handler: return \$this->view('{$page['name']}', [...]);");
            } else {
                $out->line('Page created: ' . scaffolding::relative($page['path']));
                $out->line("In the handler: return inertia('{$page['name']}', [...]);");
            }

            return 0;
        } catch (\Throwable $e) {
            return scaffolding::fail($out, $e, $this->usage(...));
        }
    }

    private function usage(output $out): void
    {
        $out->error('Usage:');
        $out->error('  php mucrm make:page Home');
        $out->error('  php mucrm make:page Admin/UserProfile');
        $out->error('  php mucrm make:page Home --module=blog');
    }
}
