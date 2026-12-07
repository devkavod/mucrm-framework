<?php

namespace MUCRM\engine\console;

use MUCRM\engine\core\{config, kernel};

/**
 * inertia:install — prepara o projeto para Inertia com Vue ou React.
 *
 *   php mucrm inertia:install vue
 *   php mucrm inertia:install react --theme=default
 *   php mucrm inertia:install vue --force      (sobrescreve arquivos existentes)
 *
 * Cria a root view, o app JavaScript do tema, o middleware do Inertia, o
 * config/inertia.php e o vite.config.js; acrescenta as dependências ao
 * package.json e registra o middleware em bootstrap/app.php.
 *
 * Não inicializa o engine: funciona antes de o banco estar configurado.
 */
final class inertia_install_command
{
    private const STACKS = ['vue' => 'Vue', 'react' => 'React'];

    /** @var array<string, array<string, string>> */
    private const PACKAGES = [
        'shared' => [
            '@tailwindcss/vite' => '^4.3.0',
            'tailwindcss'       => '^4.3.0',
            'vite'              => '^8.0.0',
        ],
        'vue' => [
            '@inertiajs/vue3'    => '^3.11.0',
            '@vitejs/plugin-vue' => '^6.1.0',
            'vue'                => '^3.5.0',
        ],
        'react' => [
            '@inertiajs/react'     => '^3.11.0',
            '@vitejs/plugin-react' => '^6.3.0',
            'react'                => '^19.2.0',
            'react-dom'            => '^19.2.0',
        ],
    ];

    private const MIDDLEWARE = 'MUCRM\\http\\middlewares\\handle_inertia_requests';

    /**
     * @param list<string> $argv Argumentos no formato do CLI: [0 => 'mucrm', 1 => comando, 2.. => argumentos].
     */
    public function handle(array $argv, output $out): int
    {
        try {
            [$stack, $theme, $force] = $this->arguments($argv);
        } catch (\InvalidArgumentException $e) {
            $out->error('ERRO: ' . $e->getMessage());
            $this->usage($out);

            return 1;
        }

        $stack_path = "themes/{$theme}/{$stack}";
        $entry      = $stack_path . ($stack === 'vue' ? '/app.js' : '/app.jsx');
        $tokens     = ['__ENTRY__' => $entry, '__STACK_PATH__' => $stack_path, '__THEME__' => $theme];

        $out->line('Instalando Inertia + ' . self::STACKS[$stack] . " no tema {$theme}...");
        $out->line();

        foreach (['shared', $stack] as $group) {
            foreach ($this->stubs($group) as $relative => $source) {
                $target = str_replace('__theme__', $theme, $relative);
                $this->publish($out, $target, strtr((string) file_get_contents($source), $tokens), $force);
            }
        }

        $this->update_package_json($out, $stack);
        $this->update_gitignore($out);
        $this->register_middleware($out);
        $this->update_home_handler($out);

        $out->line();
        $out->line('Inertia + ' . self::STACKS[$stack] . ' instalado.');
        $out->line();
        $out->line('Próximos passos:');
        $out->line('  npm install');
        $out->line('  npm run dev     desenvolvimento, com recarregamento automático');
        $out->line('  npm run build   produção (gera public/build)');
        $out->line();
        $out->line("Páginas: {$stack_path}/pages. No handler: return inertia('Welcome', [...]);");

        return 0;
    }

    /**
     * @param list<string> $argv
     * @return array{0: string, 1: string, 2: bool}
     */
    private function arguments(array $argv): array
    {
        $stack = null;
        if (config::get('system') === null) {
            config::load(kernel::base_path('config'));
        }

        $theme = trim((string) config::get('system.theme', 'default')) ?: 'default';
        $force = false;

        foreach (array_slice($argv, 2) as $arg) {
            if ($arg === '--force') {
                $force = true;
            } elseif (str_starts_with($arg, '--theme=')) {
                $theme = trim(substr($arg, 8));
            } elseif (str_starts_with($arg, '-')) {
                throw new \InvalidArgumentException("Opção desconhecida: {$arg}");
            } elseif ($stack === null) {
                $stack = strtolower(trim($arg));
            } else {
                throw new \InvalidArgumentException("Argumento inesperado: {$arg}");
            }
        }

        if ($stack === null || !isset(self::STACKS[$stack])) {
            throw new \InvalidArgumentException('Informe a stack: vue ou react.');
        }

        if (!preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/', $theme)) {
            throw new \InvalidArgumentException("Tema inválido: {$theme}");
        }

        return [$stack, $theme, $force];
    }

    /** @return array<string, string> caminho relativo no projeto => arquivo do stub */
    private function stubs(string $group): array
    {
        $root  = dirname(__DIR__, 2) . '/stubs/inertia/' . $group;
        $files = [];

        if (!is_dir($root)) {
            throw new \RuntimeException("Stubs do Inertia não encontrados em {$root}.");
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

    private function publish(output $out, string $relative, string $contents, bool $force): void
    {
        $absolute = $this->path($relative);

        if (is_file($absolute) && !$force) {
            $out->line("  mantido  {$relative} (já existe; use --force para sobrescrever)");

            return;
        }

        $dir = dirname($absolute);

        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException("Não foi possível criar a pasta {$dir}.");
        }

        if (file_put_contents($absolute, $contents) === false) {
            throw new \RuntimeException("Não foi possível gravar {$relative}.");
        }

        $out->line("  criado   {$relative}");
    }

    private function update_package_json(output $out, string $stack): void
    {
        $path    = $this->path('package.json');
        $package = [];
        $exists  = is_file($path);

        if ($exists) {
            $package = json_decode((string) file_get_contents($path), true);

            if (!is_array($package)) {
                throw new \RuntimeException('package.json inválido: corrija o JSON e rode o comando de novo.');
            }
        }

        $package = array_merge(['private' => true, 'type' => 'module'], $package);
        $package['scripts'] = array_merge(['dev' => 'vite', 'build' => 'vite build'], (array) ($package['scripts'] ?? []));

        $dev = (array) ($package['devDependencies'] ?? []);

        foreach (array_merge(self::PACKAGES['shared'], self::PACKAGES[$stack]) as $name => $version) {
            if (!isset($dev[$name]) && !isset($package['dependencies'][$name])) {
                $dev[$name] = $version;
            }
        }

        ksort($dev);
        $package['devDependencies'] = $dev;

        $json = json_encode($package, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        file_put_contents($path, $json . "\n");

        $out->line($exists ? '  atualiz. package.json' : '  criado   package.json');
    }

    private function update_gitignore(output $out): void
    {
        $path    = $this->path('.gitignore');
        $current = is_file($path) ? (string) file_get_contents($path) : '';
        $eol     = str_contains($current, "\r\n") ? "\r\n" : "\n";
        $lines   = preg_split('/\R/', $current) ?: [];
        $missing = array_values(array_diff(['/node_modules', '/public/build', '/public/hot'], array_map('trim', $lines)));

        if ($missing === []) {
            return;
        }

        $block = ($current !== '' && !str_ends_with($current, "\n") ? $eol : '')
            . ($current !== '' ? $eol : '') . '# Frontend (Vite)' . $eol . implode($eol, $missing) . $eol;

        file_put_contents($path, $current . $block);
        $out->line('  atualiz. .gitignore');
    }

    private function register_middleware(output $out): void
    {
        $path   = $this->path('bootstrap/app.php');
        $source = is_file($path) ? (string) file_get_contents($path) : '';

        if (str_contains($source, 'handle_inertia_requests')) {
            return;
        }

        $boot = 'kernel::boot(dirname(__DIR__));';

        if (substr_count($source, $boot) !== 1) {
            $out->line('  ATENÇÃO  registre o middleware em bootstrap/app.php, depois do kernel::boot():');
            $out->line('           kernel::middleware([\\' . self::MIDDLEWARE . '::class]);');

            return;
        }

        $eol      = str_contains($source, "\r\n") ? "\r\n" : "\n";
        $register = $boot . $eol . $eol
            . '// Inertia: props compartilhadas e versão dos assets em toda rota.' . $eol
            . 'kernel::middleware([' . $eol
            . '    \\' . self::MIDDLEWARE . '::class,' . $eol
            . ']);';

        file_put_contents($path, str_replace($boot, $register, $source));
        $out->line('  atualiz. bootstrap/app.php (kernel::middleware)');
    }

    /**
     * No projeto recém-criado, a home passa a renderizar a página Welcome.
     * Um handler já alterado não é tocado.
     */
    private function update_home_handler(output $out): void
    {
        $path   = $this->path('app/http/web/handlers/home_handler.php');
        $source = is_file($path) ? (string) file_get_contents($path) : '';
        $old    = "return \$this->view('home')->title('Bem-vindo ao MUCRM');";

        if (substr_count($source, $old) !== 1) {
            return;
        }

        $eol    = str_contains($source, "\r\n") ? "\r\n" : "\n";
        $indent = '        ';
        $new    = "\$this->title('Bem-vindo ao MUCRM');" . $eol . $eol
            . $indent . "return inertia('Welcome', [" . $eol
            . $indent . "    'framework' => \\Composer\\InstalledVersions::getPrettyVersion('devkavod/mucrm-framework')," . $eol
            . $indent . ']);';

        $source = str_replace($old, $new, $source);
        $source = str_replace(
            'Página inicial: renderiza themes/{tema}/home.mucrm.php dentro de _layouts/app.',
            'Página inicial: a página Welcome do Inertia (themes/{tema}/{vue|react}/pages/Welcome).',
            $source
        );

        file_put_contents($path, $source);
        $out->line('  atualiz. app/http/web/handlers/home_handler.php (inertia Welcome)');
    }

    private function path(string $relative): string
    {
        return kernel::base_path($relative);
    }

    private function usage(output $out): void
    {
        $out->error('Uso:');
        $out->error('  php mucrm inertia:install vue');
        $out->error('  php mucrm inertia:install react [--theme=default] [--force]');
    }
}
