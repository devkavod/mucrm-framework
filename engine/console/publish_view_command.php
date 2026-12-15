<?php

namespace MUCRM\engine\console;

use MUCRM\engine\core\kernel;
use MUCRM\engine\support\stack;
use MUCRM\engine\template\view;

/**
 * publish:view — copies a view into the active theme, so you can customize it without touching the source.
 *
 *   php mucrm publish:view blog.home         a blog module view  → themes/{theme}/modules/blog/home.mucrm.php
 *   php mucrm publish:view blog::posts/Show  an Inertia page of the module (vue/react stack)
 *                                            → themes/{theme}/vue/modules/blog/posts/Show.vue
 *   php mucrm publish:view errors.404        a framework view (errors.*, pagination.default, app...)
 *                                            → themes/{theme}/errors/404.mucrm.php
 *   php mucrm publish:view errors.minimal    only the error-page layout: changes the look of all of them
 *   php mucrm publish:view errors            every error page (the ones the theme already has stay)
 *   php mucrm publish:view home             a default-theme view → the active theme (when they differ)
 *
 * The name is the same one used in the handler: $this->view('blog.home') or inertia('blog::posts/Show').
 * The copy in the theme wins over the source. .mucrm.php views go to the theme root; only
 * Vue and React pages go into the stack folder. It never overwrites, even when the copy already exists
 * in the theme's php/ folder (projects 2.3 through 2.5).
 */
final class publish_view_command
{
    private const PAGE_EXTENSIONS = ['.vue', '.jsx', '.tsx', '.js', '.ts'];

    /**
     * @param list<string> $argv CLI-style arguments: [0 => 'mucrm', 1 => command, 2.. => arguments].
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

            // A framework view folder: php mucrm publish:view errors (every error page).
            if (preg_match('/^[A-Za-z0-9_\-]+$/', $name) === 1 && is_dir($this->engine_views($name))) {
                return $this->publish_folder($name, $out);
            }

            [$source, $target, $also] = str_contains($name, '::')
                ? [...$this->inertia_page($name), []]
                : $this->php_view($name);

            // A faithful copy of the original, without touching line breaks.
            scaffolding::write_files([$target => (string) file_get_contents($source)], $also, false);

            $out->line('Copied:  ' . scaffolding::relative($source));
            $out->line('To:      ' . scaffolding::relative($target));
            $out->line('Edit the copy: it wins over the original.');

            return 0;
        } catch (\Throwable $e) {
            return scaffolding::fail($out, $e, $this->usage(...));
        }
    }

    /**
     * @return array{0: string, 1: string, 2: list<string>} [source, destination, the same copy in
     *         the theme's php/ folder (2.3 through 2.5), which also blocks the copy]
     */
    private function php_view(string $name): array
    {
        $name = str_replace('/', '.', preg_replace('/\.mucrm\.php$/', '', $name) ?? $name);

        if (!preg_match('/^[A-Za-z0-9_\-]+(\.[A-Za-z0-9_\-]+)*$/', $name)) {
            throw new \InvalidArgumentException("Invalid view name: {$name}. E.g. blog.home or errors.404.");
        }

        $theme = generator::theme();
        $base  = "themes/{$theme}";
        $parts = explode('.', $name);
        $path  = str_replace('.', '/', $name);

        $target = fn (string $relative): array => [
            kernel::base_path("{$base}/{$relative}.mucrm.php"),
            [kernel::base_path("{$base}/" . view::PHP_FOLDER . "/{$relative}.mucrm.php")],
        ];

        // 1. Module view: blog.home → app/modules/blog/views/home.mucrm.php (or views/php/)
        $module = strtolower($parts[0]);

        if (count($parts) > 1 && is_dir(kernel::base_path("app/modules/{$module}/views"))) {
            $relative = implode('/', array_slice($parts, 1));
            $source   = $this->first_file([
                "app/modules/{$module}/views/{$relative}.mucrm.php",
                "app/modules/{$module}/views/" . view::PHP_FOLDER . "/{$relative}.mucrm.php",
            ]);

            if ($source === null) {
                throw new \InvalidArgumentException("The {$module} module does not have the view [{$relative}].");
            }

            return [$source, ...$target("modules/{$module}/{$relative}")];
        }

        // 2. Framework view: errors.404, pagination.default, app, layout-default
        $engine = dirname(__DIR__) . "/interval/views/{$path}.mucrm.php";

        if (is_file($engine)) {
            return [$engine, ...$target($path)];
        }

        // 3. Default-theme view, copied into the active theme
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
            "View [{$name}] not found in a module, in the framework"
            . ($theme !== 'default' ? ' or in the default theme.' : '.')
        );
    }

    /** @return array{0: string, 1: string} [source, destination] */
    private function inertia_page(string $name): array
    {
        if (!preg_match('/^([a-z][a-z0-9_]*)::([A-Za-z0-9_\-]+(?:\/[A-Za-z0-9_\-]+)*)$/', $name, $m)) {
            throw new \InvalidArgumentException("Invalid page name: {$name}. E.g. blog::Home or blog::posts/Show.");
        }

        [, $module, $page] = $m;
        $stack             = generator::stack();

        if ($stack === stack::PHP) {
            throw new \InvalidArgumentException(
                "The project stack is php: use the view name (e.g. php mucrm publish:view {$module}.home)."
            );
        }

        foreach (self::PAGE_EXTENSIONS as $extension) {
            $relative = "app/modules/{$module}/views/{$stack}/{$page}{$extension}";

            if (is_file(kernel::base_path($relative))) {
                // The override lives in the JavaScript entry's theme, where resolvePage looks (./modules/).
                $entry = stack::entry_in(view::theme_stack(), $stack);
                $theme = $entry !== null ? explode('/', $entry[1])[1] : generator::theme();

                return [
                    kernel::base_path($relative),
                    kernel::base_path("themes/{$theme}/{$stack}/modules/{$module}/{$page}{$extension}"),
                ];
            }
        }

        throw new \InvalidArgumentException("The {$module} module does not have the page [{$page}] in views/{$stack}/.");
    }

    /**
     * Copies every view from a framework folder (errors, pagination) into the theme.
     * The ones the theme already has stay as they are.
     */
    private function publish_folder(string $folder, output $out): int
    {
        $copied = 0;

        foreach (glob($this->engine_views($folder) . '/*.mucrm.php') ?: [] as $source) {
            [, $target, $also] = $this->php_view($folder . '.' . basename($source, '.mucrm.php'));

            if (file_exists($target) || array_filter($also, 'file_exists') !== []) {
                $out->line('Already exists: ' . scaffolding::relative($target) . ' (kept)');

                continue;
            }

            // A faithful copy of the original, without touching line breaks.
            scaffolding::write_files([$target => (string) file_get_contents($source)], [], false);
            $out->line('Copied:    ' . scaffolding::relative($target));
            $copied++;
        }

        if ($copied === 0) {
            $out->error("The theme already has every view in {$folder}/.");

            return 1;
        }

        $out->line('Edit the copies: they win over the originals.');

        return 0;
    }

    /** Folder of the framework's internal views (errors, pagination...). */
    private function engine_views(string $folder): string
    {
        return dirname(__DIR__) . "/interval/views/{$folder}";
    }

    /** @param list<string> $candidates Paths relative to the root. */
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
        $out->error('Usage:');
        $out->error('  php mucrm publish:view blog.home          a blog module view');
        $out->error('  php mucrm publish:view blog::posts/Show   a Vue/React page of the module');
        $out->error('  php mucrm publish:view errors.404         a framework view');
        $out->error('  php mucrm publish:view errors             every error page');
    }
}
