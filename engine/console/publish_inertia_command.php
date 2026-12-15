<?php

namespace MUCRM\engine\console;

use MUCRM\engine\core\{config, kernel};
use MUCRM\engine\support\stack;

/**
 * publish:inertia — publishes the Inertia frontend (Vue or React) on the active theme.
 *
 *   php mucrm publish:inertia vue
 *   php mucrm publish:inertia react
 *   php mucrm publish:inertia --config     (only config/inertia.php)
 *
 * Creates on the active theme (system.theme) the root view, the JavaScript entry with resolvePage, the
 * layout and the Welcome page; at the root, vite.config.js, jsconfig.json, config/inertia.php
 * (props of every page in 'shared') and package.json, if the project does not have those
 * two yet. Then it writes 'stack' => 'vue' (or 'react') in config/system.php.
 *
 * Never overwrites: if any file already exists, nothing is created or changed. It does not install
 * dependencies: it checks package.json and shows what is missing.
 *
 * Works on an existing project and does not boot the engine.
 */
final class publish_inertia_command
{
    /** @var array<string, array<string, string>> */
    private const PACKAGES = [
        'shared' => [
            '@tailwindcss/vite' => '^4.3.0',
            'tailwindcss'       => '^4.3.0',
            'vite'              => '^8.0.0',
        ],
        stack::VUE => [
            '@inertiajs/vue3'    => '^3.11.0',
            '@vitejs/plugin-vue' => '^6.1.0',
            'vue'                => '^3.5.0',
            'vue-sonner'         => '^2.0.0',
        ],
        stack::REACT => [
            '@inertiajs/react'     => '^3.11.0',
            '@vitejs/plugin-react' => '^6.3.0',
            'react'                => '^19.2.0',
            'react-dom'            => '^19.2.0',
            'sonner'               => '^2.0.0',
        ],
    ];

    private const SCRIPTS = ['dev' => 'vite', 'build' => 'vite build'];

    private const GITIGNORE = ['/node_modules', '/public/build', '/public/hot'];

    /**
     * @param list<string> $argv CLI-style arguments: [0 => 'mucrm', 1 => command, 2.. => arguments].
     */
    public function handle(array $argv, output $out): int
    {
        try {
            $args = array_slice($argv, 2);

            if ($args === ['--config']) {
                return $this->publish_config($out);
            }

            if (count($args) !== 1 || !in_array(strtolower($args[0]), [stack::VUE, stack::REACT], true)) {
                throw new \InvalidArgumentException('Pass the stack: vue or react (or --config).');
            }

            return $this->publish_stack(strtolower($args[0]), $out);
        } catch (\Throwable $e) {
            return scaffolding::fail($out, $e, $this->usage(...));
        }
    }

    private function publish_stack(string $stack, output $out): int
    {
        $theme = generator::theme();

        if (!preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/', $theme)) {
            throw new \InvalidArgumentException("Invalid theme in config/system.php: {$theme}");
        }

        $tokens = ['__STACK_PATH__' => "themes/{$theme}/{$stack}", '__THEME__' => $theme];
        $files  = [];

        foreach (['shared', $stack] as $group) {
            foreach ($this->stubs($group) as $relative => $source) {
                $target                         = str_replace('__theme__', $theme, $relative);
                $files[$this->path($target)] = strtr((string) file_get_contents($source), $tokens);
            }
        }

        $package_exists = is_file($this->path('package.json'));

        if (!$package_exists) {
            $files[$this->path('package.json')] = $this->package_json($stack);
        }

        // config/inertia.php: where the props of every page live ('shared'). One that already
        // exists belongs to the project and stays as it is.
        if (!is_file($this->path('config/inertia.php'))) {
            $files[$this->path('config/inertia.php')] = $this->config_stub();
        }

        // The root view counts in both places (themes/{theme}/app and themes/{theme}/php/app).
        scaffolding::write_files($files, [$this->path("themes/{$theme}/php/app.mucrm.php")]);

        $out->line('Inertia + ' . ucfirst($stack) . " published on theme {$theme}:");

        foreach (array_keys($files) as $path) {
            $out->line('  created  ' . scaffolding::relative($path));
        }

        $this->update_system_config($stack, $out);
        $this->ensure_translator($out);

        $out->line();
        $missing = $package_exists ? $this->missing_dependencies($stack, $out) : true;
        $this->gitignore_hint($out);

        $out->line();
        $out->line('Next steps:');

        if ($missing) {
            $out->line('  npm install');
        }

        $out->line('  npm run dev     development, with automatic reload');
        $out->line('  npm run build   production (writes public/build)');
        $out->line();
        $out->line("Pages: themes/{$theme}/{$stack}/pages. In the handler: return inertia('Welcome', [...]);");
        $out->line('New pages: php mucrm make:page Name (or make:handler Name, with the handler).');
        $out->line('Toasts: Toaster + router.on(\'flash\') already come in app.' . ($stack === stack::REACT ? 'jsx' : 'js') . '.');
        $out->line('MUCRM Translator: js_lang + AppLayout (bootFromPage) + t() na Welcome; PHP: lang/, set_locale, locale.switch.');

        return 0;
    }

    /**
     * Ensures lang/, the set_locale middleware and locale_handler (does not overwrite).
     * Points at bootstrap/app.php and routes/web.php if they are still missing.
     */
    private function ensure_translator(output $out): void
    {
        $langDir = $this->path('lang');
        $localeDirs = is_dir($langDir)
            ? array_filter(
                scandir($langDir) ?: [],
                static fn (string $entry): bool => $entry !== '.' && $entry !== '..'
                    && is_dir($langDir . DIRECTORY_SEPARATOR . $entry)
            )
            : [];
        $hasLocaleDir = $localeDirs !== [];

        if (!$hasLocaleDir) {
            $out->line();
            $out->line('MUCRM Translator: publishing language stubs...');
            (new lang_publish_command())->handle(['mucrm', 'lang:publish'], $out);
        }

        $translatorFiles = [
            $this->path('app/http/middlewares/set_locale.php')           => 'stubs/translator/set_locale.php',
            $this->path('app/http/web/handlers/locale_handler.php')      => 'stubs/translator/locale_handler.php',
        ];

        $root = dirname(__DIR__, 2);
        $created = [];

        foreach ($translatorFiles as $target => $relative) {
            if (is_file($target)) {
                continue;
            }

            $source = $root . '/' . $relative;

            if (!is_file($source)) {
                continue;
            }

            $dir = dirname($target);

            if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
                continue;
            }

            if (@copy($source, $target)) {
                $created[] = scaffolding::relative($target);
            }
        }

        if ($created !== []) {
            $out->line();
            $out->line('MUCRM Translator: PHP files created:');

            foreach ($created as $path) {
                $out->line('  created  ' . $path);
            }
        }

        $bootstrap = is_file($this->path('bootstrap/app.php'))
            ? (string) file_get_contents($this->path('bootstrap/app.php'))
            : '';

        if ($bootstrap !== '' && !str_contains($bootstrap, 'set_locale')) {
            $out->line('  note     bootstrap/app.php: register kernel::middleware([set_locale::class]);');
        }

        $routes = is_file($this->path('routes/web.php'))
            ? (string) file_get_contents($this->path('routes/web.php'))
            : '';

        if ($routes !== '' && !str_contains($routes, 'locale.switch') && !str_contains($routes, 'locale_handler')) {
            $out->line('  note     routes/web.php: add');
            $out->line("    uri::get('/locale/{locale:string}', [locale_handler::class, 'switch'])->name('locale.switch');");
        }
    }

    private function publish_config(output $out): int
    {
        $target = $this->path('config/inertia.php');

        scaffolding::write_files([$target => $this->config_stub()]);

        $out->line('  created  ' . scaffolding::relative($target));

        return 0;
    }

    private function config_stub(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/stubs/inertia/config/inertia.php');
    }

    /**
     * Writes 'stack' => '{stack}' in config/system.php: replaces the value if the key exists, or
     * adds the line right after 'theme'. Without either, it only points the way.
     *
     * The stack is written in config (not in .env): it is chosen when the project is created and
     * applies the same way on every server.
     */
    private function update_system_config(string $stack, output $out): void
    {
        $path   = $this->path('config/system.php');
        $source = is_file($path) ? (string) file_get_contents($path) : '';
        $eol    = str_contains($source, "\r\n") ? "\r\n" : "\n";
        $line   = "'stack' => '{$stack}',";

        $updated = preg_replace("/(['\"])stack\\1(\\s*=>\\s*)(['\"])[a-z]*\\3/", "'stack'\$2'{$stack}'", $source, 1, $count);

        if ($count === 0) {
            $updated = preg_replace_callback(
                "/^([ \\t]*)(['\"])theme\\2\\s*=>[^\\r\\n]*,[ \\t]*\\r?\\n/m",
                static fn (array $m): string => $m[0] . $m[1] . '// View stack: php, vue or react.' . $eol . $m[1] . $line . $eol,
                $source,
                1,
                $count
            );
        }

        if ($count === 0 || !is_string($updated)) {
            $out->line("  note     config/system.php: add {$line}");

            return;
        }

        if ($updated !== $source) {
            file_put_contents($path, $updated);
            $out->line("  updated  config/system.php ({$line})");
        }

        config::set('system.stack', $stack);
    }

    /** Shows the dependencies and scripts missing from package.json. @return bool Whether a dependency is missing. */
    private function missing_dependencies(string $stack, output $out): bool
    {
        $package = json_decode((string) file_get_contents($this->path('package.json')), true);

        if (!is_array($package)) {
            $out->line('Invalid package.json: fix the JSON and check the Inertia dependencies.');

            return true;
        }

        $present = array_merge((array) ($package['dependencies'] ?? []), (array) ($package['devDependencies'] ?? []));
        $missing = [];

        foreach (array_merge(self::PACKAGES['shared'], self::PACKAGES[$stack]) as $name => $version) {
            if (!isset($present[$name])) {
                $missing[] = $name . '@' . $version;
            }
        }

        $scripts = array_diff_key(self::SCRIPTS, (array) ($package['scripts'] ?? []));

        if ($missing === [] && $scripts === []) {
            $out->line('Dependencies: package.json already has everything.');

            return false;
        }

        if ($missing !== []) {
            $out->line('Dependencies: missing from package.json. Install with:');
            $out->line('  npm install -D ' . implode(' ', $missing));
        }

        if ($scripts !== []) {
            $out->line('Scripts: add them to package.json:');

            foreach ($scripts as $name => $command) {
                $out->line("  \"{$name}\": \"{$command}\"");
            }
        }

        return $missing !== [];
    }

    private function gitignore_hint(output $out): void
    {
        $path    = $this->path('.gitignore');
        $lines   = is_file($path) ? preg_split('/\R/', (string) file_get_contents($path)) ?: [] : [];
        $lines   = array_map(static fn (string $line): string => rtrim(trim($line), '/'), $lines);
        $missing = array_values(array_diff(self::GITIGNORE, $lines));

        if ($missing !== []) {
            $out->line('.gitignore: add ' . implode(', ', $missing));
        }
    }

    private function package_json(string $stack): string
    {
        $dev = array_merge(self::PACKAGES['shared'], self::PACKAGES[$stack]);
        ksort($dev);

        $package = [
            'private'         => true,
            'type'            => 'module',
            'scripts'         => self::SCRIPTS,
            'devDependencies' => $dev,
        ];

        return json_encode($package, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    }

    /** @return array<string, string> relative path in the project => stub file */
    private function stubs(string $group): array
    {
        $root  = dirname(__DIR__, 2) . '/stubs/inertia/' . $group;
        $files = [];

        if (!is_dir($root)) {
            throw new \RuntimeException("Inertia stubs not found in {$root}.");
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            $relative         = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            $files[$relative] = $file->getPathname();
        }

        ksort($files);

        return $files;
    }

    private function path(string $relative): string
    {
        return kernel::base_path($relative);
    }

    private function usage(output $out): void
    {
        $out->error('Usage:');
        $out->error('  php mucrm publish:inertia vue');
        $out->error('  php mucrm publish:inertia react');
        $out->error('  php mucrm publish:inertia --config   config/inertia.php with the defaults (optional)');
    }
}
