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
            $page    = generator::page($handler['page'], $module, $stack);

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
    }
}
