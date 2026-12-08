<?php

namespace MUCRM\engine\console;

use MUCRM\engine\core\{config, kernel};
use MUCRM\engine\support\stack;

/**
 * publish:inertia — publica o frontend Inertia (Vue ou React) no tema ativo.
 *
 *   php mucrm publish:inertia vue
 *   php mucrm publish:inertia react
 *   php mucrm publish:inertia --config     (só o config/inertia.php)
 *
 * Cria no tema ativo (system.theme) a root view, a entrada JavaScript com o resolvePage, o
 * layout e a página Welcome; na raiz, vite.config.js, jsconfig.json, config/inertia.php
 * (props de toda página em 'shared') e o package.json, se o projeto ainda não tiver esses
 * dois. Depois grava 'stack' => 'vue' (ou 'react') no config/system.php.
 *
 * Nunca sobrescreve: se algum arquivo já existir, nada é criado nem alterado. Não instala
 * dependências: confere o package.json e mostra o que falta.
 *
 * Funciona em projeto existente e não inicializa o engine.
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
        ],
        stack::REACT => [
            '@inertiajs/react'     => '^3.11.0',
            '@vitejs/plugin-react' => '^6.3.0',
            'react'                => '^19.2.0',
            'react-dom'            => '^19.2.0',
        ],
    ];

    private const SCRIPTS = ['dev' => 'vite', 'build' => 'vite build'];

    private const GITIGNORE = ['/node_modules', '/public/build', '/public/hot'];

    /**
     * @param list<string> $argv Argumentos no formato do CLI: [0 => 'mucrm', 1 => comando, 2.. => argumentos].
     */
    public function handle(array $argv, output $out): int
    {
        try {
            $args = array_slice($argv, 2);

            if ($args === ['--config']) {
                return $this->publish_config($out);
            }

            if (count($args) !== 1 || !in_array(strtolower($args[0]), [stack::VUE, stack::REACT], true)) {
                throw new \InvalidArgumentException('Informe a stack: vue ou react (ou --config).');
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
            throw new \InvalidArgumentException("Tema inválido em config/system.php: {$theme}");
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

        // config/inertia.php: onde ficam as props de toda página ('shared'). Um que já
        // exista é do projeto e fica como está.
        if (!is_file($this->path('config/inertia.php'))) {
            $files[$this->path('config/inertia.php')] = $this->config_stub();
        }

        // A root view vale nos dois lugares (themes/{tema}/app e themes/{tema}/php/app).
        scaffolding::write_files($files, [$this->path("themes/{$theme}/php/app.mucrm.php")]);

        $out->line('Inertia + ' . ucfirst($stack) . " publicado no tema {$theme}:");

        foreach (array_keys($files) as $path) {
            $out->line('  criado   ' . scaffolding::relative($path));
        }

        $this->update_system_config($stack, $out);

        $out->line();
        $missing = $package_exists ? $this->missing_dependencies($stack, $out) : true;
        $this->gitignore_hint($out);

        $out->line();
        $out->line('Próximos passos:');

        if ($missing) {
            $out->line('  npm install');
        }

        $out->line('  npm run dev     desenvolvimento, com recarregamento automático');
        $out->line('  npm run build   produção (gera public/build)');
        $out->line();
        $out->line("Páginas: themes/{$theme}/{$stack}/pages. No handler: return inertia('Welcome', [...]);");
        $out->line('Novas páginas: php mucrm make:page Nome (ou make:handler Nome, com o handler).');

        return 0;
    }

    private function publish_config(output $out): int
    {
        $target = $this->path('config/inertia.php');

        scaffolding::write_files([$target => $this->config_stub()]);

        $out->line('  criado   ' . scaffolding::relative($target));

        return 0;
    }

    private function config_stub(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/stubs/inertia/config/inertia.php');
    }

    /**
     * Grava 'stack' => '{stack}' no config/system.php: troca o valor, se a chave existe, ou
     * acrescenta a linha logo depois de 'theme'. Sem um dos dois, só orienta.
     *
     * A stack fica escrita no config (não no .env): é escolhida ao criar o projeto e vale
     * igual em todo servidor.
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
                static fn (array $m): string => $m[0] . $m[1] . '// Stack das views: php, vue ou react.' . $eol . $m[1] . $line . $eol,
                $source,
                1,
                $count
            );
        }

        if ($count === 0 || !is_string($updated)) {
            $out->line("  atenção  config/system.php: acrescente {$line}");

            return;
        }

        if ($updated !== $source) {
            file_put_contents($path, $updated);
            $out->line("  atualiz. config/system.php ({$line})");
        }

        config::set('system.stack', $stack);
    }

    /** Mostra as dependências e scripts que faltam no package.json. @return bool Falta alguma dependência. */
    private function missing_dependencies(string $stack, output $out): bool
    {
        $package = json_decode((string) file_get_contents($this->path('package.json')), true);

        if (!is_array($package)) {
            $out->line('package.json inválido: corrija o JSON e confira as dependências do Inertia.');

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
            $out->line('Dependências: o package.json já tem tudo.');

            return false;
        }

        if ($missing !== []) {
            $out->line('Dependências: faltam no package.json. Instale com:');
            $out->line('  npm install -D ' . implode(' ', $missing));
        }

        if ($scripts !== []) {
            $out->line('Scripts: acrescente ao package.json:');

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
            $out->line('.gitignore: acrescente ' . implode(', ', $missing));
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

    private function path(string $relative): string
    {
        return kernel::base_path($relative);
    }

    private function usage(output $out): void
    {
        $out->error('Uso:');
        $out->error('  php mucrm publish:inertia vue');
        $out->error('  php mucrm publish:inertia react');
        $out->error('  php mucrm publish:inertia --config   config/inertia.php com os valores padrão (opcional)');
    }
}
