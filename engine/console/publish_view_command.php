<?php

namespace MUCRM\engine\console;

use MUCRM\engine\core\kernel;
use MUCRM\engine\support\stack;
use MUCRM\engine\template\view;

/**
 * publish:view — copia uma view para o tema ativo, para personalizar sem mexer na origem.
 *
 *   php mucrm publish:view blog.home         view do módulo blog  → themes/{tema}/modules/blog/home.mucrm.php
 *   php mucrm publish:view blog::posts/Show  página Inertia do módulo (stack vue/react)
 *                                            → themes/{tema}/vue/modules/blog/posts/Show.vue
 *   php mucrm publish:view errors.404        view do framework (errors.*, pagination.default, app...)
 *                                            → themes/{tema}/errors/404.mucrm.php
 *   php mucrm publish:view errors.minimal    só o layout das páginas de erro: muda o visual de todas
 *   php mucrm publish:view errors            todas as páginas de erro (as que o tema já tem ficam)
 *   php mucrm publish:view home             view do tema default → tema ativo (quando são diferentes)
 *
 * O nome é o mesmo usado no handler: $this->view('blog.home') ou inertia('blog::posts/Show').
 * A cópia no tema prevalece sobre a origem. As views .mucrm.php vão para a raiz do tema; só as
 * páginas Vue e React vão para a pasta da stack. Nunca sobrescreve, nem quando a cópia já existe
 * na pasta php/ do tema (projetos 2.3 a 2.5).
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

            // Pasta de views do framework: php mucrm publish:view errors (todas as páginas de erro).
            if (preg_match('/^[A-Za-z0-9_\-]+$/', $name) === 1 && is_dir($this->engine_views($name))) {
                return $this->publish_folder($name, $out);
            }

            [$source, $target, $also] = str_contains($name, '::')
                ? [...$this->inertia_page($name), []]
                : $this->php_view($name);

            // Cópia fiel do original, sem mexer nas quebras de linha.
            scaffolding::write_files([$target => (string) file_get_contents($source)], $also, false);

            $out->line('Copiada: ' . scaffolding::relative($source));
            $out->line('Para:    ' . scaffolding::relative($target));
            $out->line('Edite a cópia: ela prevalece sobre a original.');

            return 0;
        } catch (\Throwable $e) {
            return scaffolding::fail($out, $e, $this->usage(...));
        }
    }

    /**
     * @return array{0: string, 1: string, 2: list<string>} [origem, destino, a mesma cópia na
     *         pasta php/ do tema (2.3 a 2.5), que também impede a cópia]
     */
    private function php_view(string $name): array
    {
        $name = str_replace('/', '.', preg_replace('/\.mucrm\.php$/', '', $name) ?? $name);

        if (!preg_match('/^[A-Za-z0-9_\-]+(\.[A-Za-z0-9_\-]+)*$/', $name)) {
            throw new \InvalidArgumentException("Nome de view inválido: {$name}. Ex.: blog.home ou errors.404.");
        }

        $theme = generator::theme();
        $base  = "themes/{$theme}";
        $parts = explode('.', $name);
        $path  = str_replace('.', '/', $name);

        $target = fn (string $relative): array => [
            kernel::base_path("{$base}/{$relative}.mucrm.php"),
            [kernel::base_path("{$base}/" . view::PHP_FOLDER . "/{$relative}.mucrm.php")],
        ];

        // 1. View de módulo: blog.home → app/modules/blog/views/home.mucrm.php (ou views/php/)
        $module = strtolower($parts[0]);

        if (count($parts) > 1 && is_dir(kernel::base_path("app/modules/{$module}/views"))) {
            $relative = implode('/', array_slice($parts, 1));
            $source   = $this->first_file([
                "app/modules/{$module}/views/{$relative}.mucrm.php",
                "app/modules/{$module}/views/" . view::PHP_FOLDER . "/{$relative}.mucrm.php",
            ]);

            if ($source === null) {
                throw new \InvalidArgumentException("O módulo {$module} não tem a view [{$relative}].");
            }

            return [$source, ...$target("modules/{$module}/{$relative}")];
        }

        // 2. View do framework: errors.404, pagination.default, app, layout-default
        $engine = dirname(__DIR__) . "/interval/views/{$path}.mucrm.php";

        if (is_file($engine)) {
            return [$engine, ...$target($path)];
        }

        // 3. View do tema default, para o tema ativo
        if ($theme !== 'default') {
            $source = $this->first_file([
                "themes/default/{$path}.mucrm.php",
                'themes/default/' . view::PHP_FOLDER . "/{$path}.mucrm.php",
            ]);

            if ($source !== null) {
                return [$source, ...$target($path)];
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
     * Copia todas as views de uma pasta do framework (errors, pagination) para o tema.
     * As que o tema já tem ficam como estão.
     */
    private function publish_folder(string $folder, output $out): int
    {
        $copied = 0;

        foreach (glob($this->engine_views($folder) . '/*.mucrm.php') ?: [] as $source) {
            [, $target, $also] = $this->php_view($folder . '.' . basename($source, '.mucrm.php'));

            if (file_exists($target) || array_filter($also, 'file_exists') !== []) {
                $out->line('Já existe: ' . scaffolding::relative($target) . ' (mantida)');

                continue;
            }

            // Cópia fiel do original, sem mexer nas quebras de linha.
            scaffolding::write_files([$target => (string) file_get_contents($source)], [], false);
            $out->line('Copiada:   ' . scaffolding::relative($target));
            $copied++;
        }

        if ($copied === 0) {
            $out->error("O tema já tem todas as views de {$folder}/.");

            return 1;
        }

        $out->line('Edite as cópias: elas prevalecem sobre as originais.');

        return 0;
    }

    /** Pasta das views internas do framework (errors, pagination...). */
    private function engine_views(string $folder): string
    {
        return dirname(__DIR__) . "/interval/views/{$folder}";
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
        $out->error('  php mucrm publish:view errors             todas as páginas de erro');
    }
}
