<?php

namespace MUCRM\engine\console;

use MUCRM\engine\core\{config, kernel};
use MUCRM\engine\support\stack;

/**
 * publish:inertia — creates the files to make the pages in Vue or React (with Inertia, which
 * connects them to the PHP handlers) in the active theme.
 *
 *   php mucrm publish:inertia vue
 *   php mucrm publish:inertia react
 *   php mucrm publish:inertia --config     (only config/inertia.php)
 *
 * publish:stack — adds stacks to a theme of an existing project, so the same product can be
 * delivered in PHP, Vue or React.
 *
 *   php mucrm publish:stack --react                          (active theme)
 *   php mucrm publish:stack --vue --react --theme=premium    (creates the theme if needed)
 *   php mucrm publish:stack --react --theme=premium --activate
 *
 * It only adds: vite.config.js and jsconfig.json gain the new stack, and the theme and stack
 * in use stay the same until --activate (or until config/system.php is changed).
 *
 * publish:inertia creates in the active theme (system.theme) the root view, the main JavaScript file, the
 * layout and the Welcome page; at the root, vite.config.js, jsconfig.json, config/inertia.php
 * (props of every page in 'shared') and package.json, if the project does not have those
 * two yet. Then it writes 'stack' => 'vue' (or 'react') in config/system.php.
 *
 * Never overwrites: if any file already exists, nothing is created or changed. It does not install
 * dependencies: it checks package.json and shows what is missing.
 *
 * Works on an existing project and does not start the framework.
 */
final class publish_inertia_command
{
    /**
     * npm packages each stack needs.
     *
     * @var array<string, array<string, string>>
     */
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
     * Runs the command and returns the exit code: 0 when all went well.
     *
     * @param list<string> $argv CLI-style arguments: [0 => 'mucrm', 1 => command, 2.. => arguments].
     */
    public function handle(array $argv, output $out): int
    {
        try {
            if (($argv[1] ?? '') === 'publish:stack') {
                return $this->add_stacks($argv, $out);
            }

            $args = array_slice($argv, 2);

            if ($args === ['--config']) {
                return $this->publish_config($out);
            }

            if (count($args) !== 1 || !in_array(strtolower($args[0]), [stack::VUE, stack::REACT], true)) {
                throw new \InvalidArgumentException('Pass the stack: vue or react (or --config).');
            }

            return $this->publish_stack(strtolower($args[0]), $out);
        } catch (\Throwable $e) {
            return scaffolding::fail($out, $e, ($argv[1] ?? '') === 'publish:stack' ? $this->stack_usage(...) : $this->usage(...));
        }
    }

    /**
     * publish:stack: the files of each stack go into the theme, and the shared ones (root view,
     * vite.config.js, jsconfig.json, package.json) are created or completed.
     *
     * @param list<string> $argv
     */
    private function add_stacks(array $argv, output $out): int
    {
        [, $flags] = scaffolding::parse_argv($argv, [...stack::ALL, 'theme', 'activate'], 0);

        $stacks = array_values(array_filter(stack::ALL, static fn (string $stack): bool => isset($flags[$stack])));


        if ($stacks === []) {
            throw new \InvalidArgumentException('Pass at least one stack: --php, --vue or --react.');
        }

        if (isset($flags['activate']) && count($stacks) !== 1) {
            throw new \InvalidArgumentException('--activate needs a single stack: the site uses one at a time.');
        }

        $theme = $flags['theme'] ?? generator::theme();

        if (!is_string($theme) || !preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/', $theme)) {
            throw new \InvalidArgumentException('Invalid theme name. Example: --theme=premium');
        }

        $files  = [];
        $shared = [];

        foreach ($stacks as $stack) {
            $files += $stack === stack::PHP ? $this->php_theme_files($theme) : $this->theme_files($theme, $stack);
        }

        $javascript = array_values(array_diff($stacks, [stack::PHP]));

        if ($javascript !== []) {
            $shared = $this->shared_files($theme, $javascript);
        }

        scaffolding::write_files($files + $shared);

        $out->line(implode(' + ', array_map(static fn (string $stack): string => $stack === stack::PHP ? 'PHP' : ucfirst($stack), $stacks)) . " added to theme {$theme}:");

        foreach (array_keys($files + $shared) as $path) {
            $out->line('  created  ' . scaffolding::relative($path));
        }

        $missing = false;

        foreach ($javascript as $stack) {
            $this->complete_vite_config($stack, $out);
            $this->complete_jsconfig($theme, $stack, $out);
        }

        if ($javascript !== []) {
            $this->ensure_translator($out);
            $out->line();
        }

        foreach ($javascript as $stack) {
            $missing = $this->missing_dependencies($stack, $out, ucfirst($stack) . ' ') || $missing;
        }

        if ($javascript !== []) {
            $this->gitignore_hint($out);
        }

        $this->finish_stacks($theme, $stacks, isset($flags['activate']), $out);

        $out->line();
        $out->line('Next steps:');

        if ($missing || isset($shared[$this->path('package.json')])) {
            $out->line('  npm install');
        }

        if ($javascript !== []) {
            $out->line('  npm run build   compiles every stack of every theme');
        }

        $out->line('  Vue and React share the handlers: return inertia(\'Welcome\', [...]). PHP uses $this->view(...).');

        return 0;
    }

    /** Makes the theme and stack the active ones (--activate), or shows how to do it. */
    private function finish_stacks(string $theme, array $stacks, bool $activate, output $out): void
    {
        $out->line();

        if (!$activate) {
            $out->line('The site still uses the same theme and stack. To switch to the new one:');

            foreach ($stacks as $stack) {
                $out->line("  php mucrm publish:stack --{$stack} --theme={$theme} --activate");
            }

            return;
        }

        // If the theme could not be changed, do not change the stack: the current theme may not have its files.
        if ($this->update_theme($theme, $out)) {
            $this->update_system_config($stacks[0], $out);

            if ($stacks[0] !== stack::PHP) {
                $this->use_welcome_page($stacks[0], $out);
            }
        } else {
            $out->line("  note     config/system.php was not changed: set 'theme' => '{$theme}' and 'stack' => '{$stacks[0]}'");
        }
    }

    /**
     * Returns the theme files of a JavaScript stack.
     *
     * @return array<string, string> absolute path => contents
     */
    private function theme_files(string $theme, string $stack): array
    {
        $files = [];

        foreach ($this->stubs($stack) as $relative => $source) {
            if (str_starts_with($relative, 'themes/')) {
                $files[$this->path(str_replace('__theme__', $theme, $relative))] = strtr((string) file_get_contents($source), ['__STACK_PATH__' => "themes/{$theme}/{$stack}"]);
            }
        }

        return $files;
    }

    /**
     * Returns the first files of a new theme on the php stack: the layout and the home of the
     * default theme. The other views are not copied: a view missing from the theme already comes
     * from default.
     *
     * @return array<string, string>
     */
    private function php_theme_files(string $theme): array
    {
        $files = [];

        foreach (['_layouts/app.mucrm.php', 'home.mucrm.php'] as $view) {
            $source = $this->path("themes/default/{$view}");

            if (is_file($source)) {
                $files[$this->path("themes/{$theme}/{$view}")] = (string) file_get_contents($source);
            }
        }

        if ($files === []) {
            throw new \RuntimeException('themes/default has no _layouts/app.mucrm.php to start the PHP theme from.');
        }

        return $files;
    }

    /**
     * Returns the files that Vue and React both use, only the ones still missing.
     *
     * @param non-empty-list<string> $stacks
     * @return array<string, string>
     */
    private function shared_files(string $theme, array $stacks): array
    {
        $files = [];
        $stack = $stacks[0];

        // The root view may be in themes/{theme}/app or in themes/{theme}/php/app.
        if (!is_file($this->path("themes/{$theme}/php/app.mucrm.php"))) {
            foreach ($this->stubs('shared') as $relative => $source) {
                $files[$this->path(str_replace('__theme__', $theme, $relative))] = (string) file_get_contents($source);
            }
        }

        foreach ($this->stubs($stack) as $relative => $source) {
            $typescript = $relative === 'jsconfig.json' && is_file($this->path('tsconfig.json'));

            if (!str_starts_with($relative, 'themes/') && !$typescript) {
                $files[$this->path($relative)] = strtr((string) file_get_contents($source), ['__STACK_PATH__' => "themes/{$theme}/{$stack}"]);
            }
        }

        $files[$this->path('package.json')]       = $this->package_json($stacks);
        $files[$this->path('config/inertia.php')] = $this->config_stub();

        return array_filter($files, static fn (string $path): bool => !is_file($path), ARRAY_FILTER_USE_KEY);
    }

    /** Adds the stack's plugin to vite.config.js, next to mucrm(). */
    private function complete_vite_config(string $stack, output $out): void
    {
        $path = $this->path('vite.config.js');

        if (!is_file($path)) {
            $out->line("  note     in your Vite config, add @vitejs/plugin-{$stack}");

            return;
        }

        $source = (string) file_get_contents($path);

        if (str_contains($source, "@vitejs/plugin-{$stack}")) {
            return;
        }

        $eol     = str_contains($source, "\r\n") ? "\r\n" : "\n";
        $updated = preg_replace("/^import .* from ['\"]vite['\"];?[ \\t]*\\r?\\n/m", "\$0import {$stack} from '@vitejs/plugin-{$stack}'{$eol}", $source, 1, $imports);
        $updated = preg_replace('/^([ \t]*)mucrm\([^()]*\),[^\r\n]*\r?\n/m', "\$0\$1{$stack}(),{$eol}", (string) $updated, 1, $plugins);

        if ($imports !== 1 || $plugins !== 1 || file_put_contents($path, (string) $updated) === false) {
            $out->line("  note     vite.config.js: import {$stack} from '@vitejs/plugin-{$stack}' and add {$stack}() to plugins");

            return;
        }

        $out->line("  updated  vite.config.js ({$stack}())");
    }

    /** Tells the editor, in jsconfig.json, that @/ also points to the new folder. The build does not use it. */
    private function complete_jsconfig(string $theme, string $stack, output $out): void
    {
        $path   = $this->path('jsconfig.json');
        $source = is_file($path) ? (string) file_get_contents($path) : '';
        $config = json_decode($source, true);
        $folder = "themes/{$theme}/{$stack}/*";

        // A file with comments is not valid JSON. Leave it alone: writing it again would erase them.
        if (!is_array($config)) {
            return;
        }

        $folders = (array) ($config['compilerOptions']['paths']['@/*'] ?? []);
        $jsx     = $stack !== stack::REACT || isset($config['compilerOptions']['jsx']);

        if (in_array($folder, $folders, true) && $jsx) {
            return;
        }

        $config['compilerOptions']['paths']['@/*'] = array_values(array_unique([...$folders, $folder]));

        if (!$jsx) {
            $config['compilerOptions']['jsx'] = 'react-jsx';
        }

        file_put_contents($path, json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        $out->line("  updated  jsconfig.json (@/ in {$folder})");
    }

    /**
     * Makes this theme the active one, writing where the project keeps it: in .env when config/system.php
     * has 'theme' => env('APP_THEME', ...), or in the config itself.
     *
     * @return bool false when the 'theme' line was not found.
     */
    private function update_theme(string $theme, output $out): bool
    {
        if (generator::theme() === $theme) {
            return true;
        }

        $path   = $this->path('config/system.php');
        $source = is_file($path) ? (string) file_get_contents($path) : '';
        $key    = "/^([ \\t]*(['\"])theme\\2\\s*=>\\s*)";

        if (preg_match($key . "env\\(\\s*['\"]([A-Z0-9_]+)['\"]/m", $source, $match) === 1) {
            return $this->write_env($match[3], $theme, $out);
        }

        $updated = preg_replace($key . "(['\"])[A-Za-z0-9_-]*\\3/m", "\$1'{$theme}'", $source, 1, $count);

        if ($count !== 1 || !is_string($updated) || file_put_contents($path, $updated) === false) {
            return false;
        }

        $out->line("  updated  config/system.php ('theme' => '{$theme}',)");

        return true;
    }

    /** Changes the variable in .env, or adds it at the end. */
    private function write_env(string $name, string $value, output $out): bool
    {
        $path = $this->path('.env');

        if (!is_file($path)) {
            return false;
        }

        $source  = (string) file_get_contents($path);
        $eol     = str_contains($source, "\r\n") ? "\r\n" : "\n";
        $updated = preg_replace("/^{$name}=[^\\r\\n]*/m", "{$name}={$value}", $source, 1, $count);

        if ($count === 0) {
            $updated = ($source === '' ? '' : rtrim($source, "\r\n") . $eol) . "{$name}={$value}{$eol}";
        }

        if (!is_string($updated) || file_put_contents($path, $updated) === false) {
            return false;
        }

        $out->line("  updated  .env ({$name}={$value})");

        return true;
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
            $files[$this->path('package.json')] = $this->package_json([$stack]);
        }

        // config/inertia.php has the props that every page receives ('shared'). If the project
        // already has it, it stays as it is.
        if (!is_file($this->path('config/inertia.php'))) {
            $files[$this->path('config/inertia.php')] = $this->config_stub();
        }

        // The root view may be in themes/{theme}/app or in themes/{theme}/php/app.
        scaffolding::write_files($files, [$this->path("themes/{$theme}/php/app.mucrm.php")]);

        $out->line('Inertia + ' . ucfirst($stack) . " published on theme {$theme}:");

        foreach (array_keys($files) as $path) {
            $out->line('  created  ' . scaffolding::relative($path));
        }

        $this->update_system_config($stack, $out);
        $this->use_welcome_page($stack, $out);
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
     * Makes the home page show the Inertia Welcome page. It changes only the line that comes with
     * a new project: a home handler you already changed stays as it is.
     */
    private function use_welcome_page(string $stack, output $out): void
    {
        $path   = $this->path('app/http/web/handlers/home_handler.php');
        $source = is_file($path) ? (string) file_get_contents($path) : '';

        // The original line of a new project, with or without the translation function.
        $pattern = "/return \\\$this->view\\('home'\\)->title\\((__\\('app\\.welcome'\\)|'Bem-vindo ao MUCRM')\\);/";

        if (preg_match_all($pattern, $source, $match) !== 1) {
            return;
        }

        $eol = str_contains($source, "\r\n") ? "\r\n" : "\n";
        $new = implode($eol, [
            "\$this->title({$match[1][0]});",
            '',
            "        return inertia('Welcome', [",
            "            'framework' => \\Composer\\InstalledVersions::getPrettyVersion('devkavod/mucrm-framework'),",
            '        ]);',
        ]);

        $source = str_replace($match[0][0], $new, $source);
        $source = str_replace(
            'renderiza themes/{tema}/home.mucrm.php dentro de _layouts/app.',
            "a página Welcome do Inertia (themes/{tema}/{$stack}/pages/Welcome).",
            $source
        );

        if (file_put_contents($path, $source) === false) {
            $out->line("  note     home_handler.php: return inertia('Welcome', [...])");

            return;
        }

        $out->line('  updated  app/http/web/handlers/home_handler.php (the home shows the Welcome page)');
    }

    /**
     * Creates what the translations need, if missing: lang/, the set_locale middleware and locale_handler.
     * Tells what to add to bootstrap/app.php and routes/web.php when it is not there yet.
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
     * Writes 'stack' => '{stack}' in config/system.php: changes the value if it is there, or
     * adds the line right after 'theme'. Without 'theme' too, it only says what to write.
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

    /**
     * Shows the packages and scripts missing from package.json.
     *
     * @param string $label Text before the message: publish:stack says which stack it is about.
     * @return bool Whether a package is missing.
     */
    private function missing_dependencies(string $stack, output $out, string $label = ''): bool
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
            $out->line($label . 'Dependencies: package.json already has everything.');

            return false;
        }

        if ($missing !== []) {
            $out->line($label . 'Dependencies: missing from package.json. Install with:');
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

    /**
     * Builds the package.json of the project.
     *
     * @param list<string> $stacks
     */
    private function package_json(array $stacks): string
    {
        $dev = array_merge(self::PACKAGES['shared'], ...array_map(static fn (string $stack): array => self::PACKAGES[$stack], $stacks));
        ksort($dev);

        $package = [
            'private'         => true,
            'type'            => 'module',
            'scripts'         => self::SCRIPTS,
            'devDependencies' => $dev,
        ];

        return json_encode($package, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    }

    /**
     * Lists the files of a group in the framework's stubs/ folder.
     *
     * @return array<string, string> relative path in the project => stub file
     */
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

    private function stack_usage(output $out): void
    {
        $out->error('Usage:');
        $out->error('  php mucrm publish:stack --vue');
        $out->error('  php mucrm publish:stack --vue --react --theme=premium');
        $out->error('  php mucrm publish:stack --react --theme=premium --activate');
    }

    private function usage(output $out): void
    {
        $out->error('Usage:');
        $out->error('  php mucrm publish:inertia vue');
        $out->error('  php mucrm publish:inertia react');
        $out->error('  php mucrm publish:inertia --config   config/inertia.php with the defaults (optional)');
    }
}
