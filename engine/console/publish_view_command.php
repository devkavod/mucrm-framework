<?php

namespace MUCRM\engine\console;

use MUCRM\engine\core\kernel;
use MUCRM\engine\support\stack;
use MUCRM\engine\template\view;

/**
 * publish:view — copia uma view para o tema ativo, para personalizar sem mexer na origem.
 *
 *   php mucrm publish:view blog.home         view do módulo blog  → themes/{tema}/php/modules/blog/home.mucrm.php
 *   php mucrm publish:view blog::posts/Show  página Inertia do módulo (stack vue/react)
 *                                            → themes/{tema}/vue/modules/blog/posts/Show.vue
 *   php mucrm publish:view errors.404        view do framework (errors.*, pagination.default, app...)
 *                                            → themes/{tema}/php/errors/404.mucrm.php
 *   php mucrm publish:view home              view do tema default → tema ativo (quando são diferentes)
 *
 * O nome é o mesmo usado no handler: $this->view('blog.home') ou inertia('blog::posts/Show').
 * A cópia no tema prevalece sobre a origem. Em tema sem a pasta php/ (layout anterior à 2.3),
 * a cópia vai para a raiz do tema (themes/{tema}/modules/...). Nunca sobrescreve.
 */
final class publish_view_command
{
    private const PAGE_EXTENSIONS = ['.vue', '.jsx', '.tsx', '.js', '.ts'];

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

            $name = trim($positionals[0]);

            [$source, $target] = str_contains($name, '::')
                ? $this->inertia_page($name)
                : $this->php_view($name);

            scaffolding::write_files([$target => (string) file_get_contents($source)]);

            $out->line('Copiada: ' . scaffolding::relative($source));
            $out->line('Para:    ' . scaffolding::relative($target));
            $out->line('Edite a cópia: ela prevalece sobre a original.');

            return 0;
        } catch (\Throwable $e) {
            return scaffolding::fail($out, $e, $this->usage(...));
        }
    }

    /** @return array{0: string, 1: string} [origem, destino] */
    private function php_view(string $name): array
    {
        $name = str_replace('/', '.', preg_replace('/\.mucrm\.php$/', '', $name) ?? $name);

        if (!preg_match('/^[A-Za-z0-9_\-]+(\.[A-Za-z0-9_\-]+)*$/', $name)) {
            throw new \InvalidArgumentException("Nome de view inválido: {$name}. Ex.: blog.home ou errors.404.");
        }

        $theme = generator::theme();
        $base  = $this->theme_php_dir($theme);
        $parts = explode('.', $name);
        $path  = str_replace('.', '/', $name);

        // 1. View de módulo: blog.home → app/modules/blog/views/(php/)home.mucrm.php
        $module = strtolower($parts[0]);

        if (count($parts) > 1 && is_dir(kernel::base_path("app/modules/{$module}/views"))) {
            $relative = implode('/', array_slice($parts, 1));
            $source   = $this->first_file([
                "app/modules/{$module}/views/" . view::PHP_FOLDER . "/{$relative}.mucrm.php",
                "app/modules/{$module}/views/{$relative}.mucrm.php",
            ]);

            if ($source === null) {
                throw new \InvalidArgumentException("O módulo {$module} não tem a view [{$relative}].");
            }

            return [$source, kernel::base_path("{$base}/modules/{$module}/{$relative}.mucrm.php")];
        }

        // 2. View do framework: errors.404, pagination.default, app, layout-default
        $engine = dirname(__DIR__) . "/interval/views/{$path}.mucrm.php";

        if (is_file($engine)) {
            return [$engine, kernel::base_path("{$base}/{$path}.mucrm.php")];
        }

        // 3. View do tema default, para o tema ativo
        if ($theme !== 'default') {
            $source = $this->first_file([
                'themes/default/' . view::PHP_FOLDER . "/{$path}.mucrm.php",
                "themes/default/{$path}.mucrm.php",
            ]);

            if ($source !== null) {
                return [$source, kernel::base_path("{$base}/{$path}.mucrm.php")];
            }
        }

        throw new \InvalidArgumentException(
            "View [{$name}] não encontrada em um módulo, no framework"
            . ($theme !== 'default' ? ' nem no tema default.' : '.')
        );
    }

    /** @return array{0: string, 1: string} [origem, destino] */
    private function inertia_page(string $name): array
    {
        if (!preg_match('/^([a-z][a-z0-9_]*)::([A-Za-z0-9_\-]+(?:\/[A-Za-z0-9_\-]+)*)$/', $name, $m)) {
            throw new \InvalidArgumentException("Nome de página inválido: {$name}. Ex.: blog::Home ou blog::posts/Show.");
        }

        [, $module, $page] = $m;
        $stack             = generator::stack();

        if ($stack === stack::PHP) {
            throw new \InvalidArgumentException(
                "A stack do projeto é php: use o nome da view (ex.: php mucrm publish:view {$module}.home)."
            );
        }

        foreach (self::PAGE_EXTENSIONS as $extension) {
            $relative = "app/modules/{$module}/views/{$stack}/{$page}{$extension}";

            if (is_file(kernel::base_path($relative))) {
                // A sobrescrita fica no tema da entrada JavaScript, onde o resolvePage procura (./modules/).
                $entry = stack::entry_in(view::theme_stack(), $stack);
                $theme = $entry !== null ? explode('/', $entry[1])[1] : generator::theme();

                return [
                    kernel::base_path($relative),
                    kernel::base_path("themes/{$theme}/{$stack}/modules/{$module}/{$page}{$extension}"),
                ];
            }
        }

        throw new \InvalidArgumentException("O módulo {$module} não tem a página [{$page}] em views/{$stack}/.");
    }

    /**
     * Pasta das views .mucrm.php do tema: php/ ou, num tema que ainda guarda as views na
     * raiz (sem php/), a própria raiz.
     */
    private function theme_php_dir(string $theme): string
    {
        $root = "themes/{$theme}";

        if (is_dir(kernel::base_path($root)) && !is_dir(kernel::base_path("{$root}/" . view::PHP_FOLDER))) {
            return $root;
        }

        return "{$root}/" . view::PHP_FOLDER;
    }

    /** @param list<string> $candidates Caminhos relativos à raiz. */
    private function first_file(array $candidates): ?string
    {
        foreach ($candidates as $relative) {
            if (is_file(kernel::base_path($relative))) {
                return kernel::base_path($relative);
            }
        }

        return null;
    }

    private function usage(output $out): void
    {
        $out->error('Uso:');
        $out->error('  php mucrm publish:view blog.home          view do módulo blog');
        $out->error('  php mucrm publish:view blog::posts/Show   página Vue/React do módulo');
        $out->error('  php mucrm publish:view errors.404         view do framework');
    }
}
