<?php

namespace MUCRM\engine\console;

/**
 * make:page — cria a view (ou página) na stack do projeto, sem handler.
 *
 *   php mucrm make:page Home                  → themes/default/home.mucrm.php         (stack php)
 *                                               themes/default/vue/pages/Home.vue     (stack vue)
 *                                               themes/default/react/pages/Home.jsx   (stack react)
 *   php mucrm make:page Admin/UserProfile     → themes/default/admin/user_profile.mucrm.php ou .../pages/admin/UserProfile.vue
 *   php mucrm make:page Home --module=blog    → app/modules/blog/views/{stack}/...
 *
 * A stack vem de config/system.php ('stack'); o comando nunca pergunta. Com app.ts /
 * app.tsx no tema, a página nasce em TypeScript. Se o arquivo já existir, nada é criado.
 *
 * Não inicializa o engine: só lê config/system.php e grava o arquivo.
 */
final class make_page_command
{
    /**
     * @param list<string> $argv Argumentos no formato do CLI: [0 => 'mucrm', 1 => comando, 2.. => argumentos].
     */
    public function handle(array $argv, output $out): int
    {
        try {
            [$positionals, $flags] = scaffolding::parse_argv($argv);

            if (count($positionals) !== 1) {
                $this->usage($out);

                return 1;
            }

            $stack  = generator::stack();
            $module = generator::module($flags['module'] ?? null);
            $page   = generator::page($positionals[0], $module, $stack);

            scaffolding::write_files([$page['path'] => $page['contents']], array_filter([$page['legacy'] ?? null]));

            if ($stack === 'php') {
                $out->line('View criada: ' . scaffolding::relative($page['path']));
                $out->line("No handler: return \$this->view('{$page['name']}', [...]);");
            } else {
                $out->line('Página criada: ' . scaffolding::relative($page['path']));
                $out->line("No handler: return inertia('{$page['name']}', [...]);");
            }

            return 0;
        } catch (\Throwable $e) {
            return scaffolding::fail($out, $e, $this->usage(...));
        }
    }

    private function usage(output $out): void
    {
        $out->error('Uso:');
        $out->error('  php mucrm make:page Home');
        $out->error('  php mucrm make:page Admin/UserProfile');
        $out->error('  php mucrm make:page Home --module=blog');
    }
}
