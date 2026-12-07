<?php

namespace MUCRM\engine\support;

/**
 * Tags <script>/<link> das entradas do Vite.
 *
 *   <?= vite() ?>                              // entrada do tema ativo (vue/app.js ou react/app.jsx)
 *   <?= vite('themes/default/vue/extra.js') ?> // outra entrada
 *
 * Com o dev server rodando (npm run dev grava a URL dele em public/hot), aponta
 * para o dev server, com HMR. Sem ele, lê public/build/manifest.json (npm run build).
 * Se o dev server morreu sem apagar o public/hot (processo encerrado à força), o
 * arquivo velho é descartado e as páginas voltam a usar o build.
 * Entradas .jsx/.tsx recebem também o preâmbulo do React Refresh no dev.
 */
final class vite
{
    public const BUILD_DIRECTORY = 'build';

    public const HOT_FILE = 'hot';

    /** @var array<string, array<string, mixed>> Manifests já lidos, por caminho. */
    private static array $manifests = [];

    /** @var array<string, bool> Dev servers já testados nesta requisição, por URL. */
    private static array $alive = [];

    /** Entradas procuradas em cada tema, nesta ordem. */
    public const THEME_ENTRIES = ['vue/app.js', 'vue/app.ts', 'react/app.jsx', 'react/app.tsx', 'react/app.js'];

    /**
     * @param string|list<string>|null $entries Caminhos relativos à raiz do projeto, como no
     *                                          input do vite.config.js. Vazio: a entrada do tema ativo.
     */
    public static function tags(string|array|null $entries = null): string
    {
        $entries = array_values(array_filter(array_map(
            static fn ($entry) => ltrim(str_replace('\\', '/', trim((string) $entry)), '/'),
            (array) $entries
        )));

        if ($entries === []) {
            $entries = [self::theme_entry()];
        }

        $hot = self::hot_url();

        return $hot !== null ? self::dev_tags($hot, $entries) : self::build_tags($entries);
    }

    /**
     * Entrada JavaScript do tema ativo (config system.theme, inclusive na prévia de temas):
     * themes/{tema}/vue/app.js ou themes/{tema}/react/app.jsx. Sem uma, usa a do tema default.
     * Com 'stack' => 'vue' (ou 'react') em config/system.php, só as entradas dessa stack contam.
     *
     * @throws \RuntimeException Se nenhum dos temas tiver entrada.
     */
    public static function theme_entry(): string
    {
        $themes = \MUCRM\engine\template\view::theme_stack();
        $only   = stack::configured();
        $found  = stack::entry_in($themes, $only === stack::PHP ? null : $only);

        if ($found !== null) {
            return $found[1];
        }

        $hint = $only === stack::REACT ? 'react/app.jsx' : 'vue/app.js';

        throw new \RuntimeException(
            'Nenhuma entrada JavaScript no tema [' . $themes[0] . ']: crie themes/' . $themes[0] . '/' . $hint
            . ' ou rode "php mucrm publish:inertia ' . ($only === stack::REACT ? 'react' : 'vue') . '".'
        );
    }

    /** npm run dev está rodando (public/hot existe). */
    public static function is_running_hot(): bool
    {
        return self::hot_url() !== null;
    }

    /**
     * URL do dev server gravada em public/hot.
     *
     * Quando a URL é local (localhost, 127.0.0.1, [::1]) e nada responde na porta, o
     * dev server foi encerrado sem limpar o arquivo: ele é apagado e o retorno é null.
     */
    public static function hot_url(): ?string
    {
        $file = self::public_file(self::HOT_FILE);

        if (!is_file($file)) {
            return null;
        }

        $url = rtrim(trim((string) @file_get_contents($file)), '/');

        if (!preg_match('#^https?://[A-Za-z0-9.\-:\[\]]+$#', $url)) {
            return null;
        }

        if (!self::is_alive($url)) {
            @unlink($file);

            return null;
        }

        return $url;
    }

    /** Hash do manifest de produção (versão dos assets), ou null sem build. */
    public static function manifest_hash(): ?string
    {
        $path = self::manifest_path();

        if (!is_file($path)) {
            return null;
        }

        $hash = md5_file($path);

        return is_string($hash) ? $hash : null;
    }

    public static function manifest_path(): string
    {
        return self::public_file(self::BUILD_DIRECTORY . '/manifest.json');
    }

    /** URL de um arquivo processado pelo Vite (ex.: uma imagem importada pelo app). */
    public static function asset(string $entry): string
    {
        $entry = ltrim(str_replace('\\', '/', $entry), '/');
        $hot   = self::hot_url();

        if ($hot !== null) {
            return $hot . '/' . $entry;
        }

        return self::build_url((string) self::chunk(self::manifest(), $entry)['file']);
    }

    /** Descarta o cache dos manifests (testes, ou depois de um build no mesmo processo). */
    public static function flush(): void
    {
        self::$manifests = [];
        self::$alive     = [];
    }

    /**
     * O dev server da URL aceita conexões? Só testa endereços locais; em outros hosts
     * (Docker, máquina remota) o PHP pode não alcançar o que o navegador alcança.
     */
    private static function is_alive(string $url): bool
    {
        if (isset(self::$alive[$url])) {
            return self::$alive[$url];
        }

        $parts = parse_url($url);
        $host  = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));

        if (!in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            return self::$alive[$url] = true;
        }

        $port    = (int) ($parts['port'] ?? (($parts['scheme'] ?? 'http') === 'https' ? 443 : 80));
        $targets = $host === 'localhost' ? ['127.0.0.1', '[::1]'] : [$host === '::1' ? '[::1]' : $host];

        foreach ($targets as $target) {
            $socket = @fsockopen('tcp://' . $target, $port, $code, $message, 0.25);

            if ($socket !== false) {
                fclose($socket);

                return self::$alive[$url] = true;
            }
        }

        return self::$alive[$url] = false;
    }

    /** @param list<string> $entries */
    private static function dev_tags(string $hot, array $entries): string
    {
        $tags = [];

        foreach ($entries as $entry) {
            if (preg_match('/\.(jsx|tsx)$/i', $entry)) {
                $tags[] = self::react_refresh($hot);
                break;
            }
        }

        $tags[] = self::script($hot . '/@vite/client');

        foreach ($entries as $entry) {
            $tags[] = self::is_css($entry)
                ? self::stylesheet($hot . '/' . $entry)
                : self::script($hot . '/' . $entry);
        }

        return implode("\n", $tags);
    }

    /** @param list<string> $entries */
    private static function build_tags(array $entries): string
    {
        $manifest = self::manifest();
        $styles   = [];
        $preloads = [];
        $scripts  = [];

        foreach ($entries as $entry) {
            $chunk = self::chunk($manifest, $entry);
            $file  = (string) ($chunk['file'] ?? '');

            foreach (self::css_of($manifest, $entry) as $css) {
                $styles[$css] = self::stylesheet(self::build_url($css));
            }

            if (self::is_css($file)) {
                $styles[$file] = self::stylesheet(self::build_url($file));

                continue;
            }

            foreach (self::imports_of($manifest, $entry) as $import) {
                $preloads[$import] = '<link rel="modulepreload" href="' . self::e(self::build_url($import)) . '">';
            }

            $scripts[$file] = self::script(self::build_url($file));
        }

        return implode("\n", array_merge(array_values($styles), array_values($preloads), array_values($scripts)));
    }

    /**
     * CSS da entrada e dos chunks que ela importa (estáticos).
     *
     * @param array<string, mixed> $manifest
     * @param array<string, bool>  $seen
     * @return list<string>
     */
    private static function css_of(array $manifest, string $key, array &$seen = []): array
    {
        if (isset($seen[$key]) || !isset($manifest[$key]) || !is_array($manifest[$key])) {
            return [];
        }

        $seen[$key] = true;
        $css        = array_values(array_filter((array) ($manifest[$key]['css'] ?? []), 'is_string'));

        foreach ((array) ($manifest[$key]['imports'] ?? []) as $import) {
            $css = array_merge($css, self::css_of($manifest, (string) $import, $seen));
        }

        return array_values(array_unique($css));
    }

    /**
     * Arquivos dos chunks importados (estáticos), para modulepreload.
     *
     * @param array<string, mixed> $manifest
     * @param array<string, bool>  $seen
     * @return list<string>
     */
    private static function imports_of(array $manifest, string $key, array &$seen = []): array
    {
        $files = [];

        foreach ((array) ($manifest[$key]['imports'] ?? []) as $import) {
            $import = (string) $import;

            if (isset($seen[$import]) || !isset($manifest[$import]['file'])) {
                continue;
            }

            $seen[$import] = true;
            $files[]       = (string) $manifest[$import]['file'];
            $files         = array_merge($files, self::imports_of($manifest, $import, $seen));
        }

        return $files;
    }

    /** @return array<string, mixed> */
    private static function manifest(): array
    {
        $path = self::manifest_path();

        if (isset(self::$manifests[$path])) {
            return self::$manifests[$path];
        }

        if (!is_file($path)) {
            throw new \RuntimeException(
                'Manifest do Vite não encontrado em public/' . self::BUILD_DIRECTORY . '/manifest.json. '
                . 'Rode "npm run dev" (desenvolvimento) ou "npm run build" (produção) na raiz do projeto.'
            );
        }

        $manifest = json_decode((string) file_get_contents($path), true);

        if (!is_array($manifest)) {
            throw new \RuntimeException('Manifest do Vite inválido: public/' . self::BUILD_DIRECTORY . '/manifest.json.');
        }

        return self::$manifests[$path] = $manifest;
    }

    /**
     * @param array<string, mixed> $manifest
     * @return array<string, mixed>
     */
    private static function chunk(array $manifest, string $entry): array
    {
        $chunk = $manifest[$entry] ?? null;

        if (!is_array($chunk) || !isset($chunk['file'])) {
            throw new \RuntimeException(
                "A entrada [{$entry}] não está no manifest do Vite. "
                . 'Confira o input do mucrm() no vite.config.js e rode "npm run build" de novo.'
            );
        }

        return $chunk;
    }

    private static function react_refresh(string $hot): string
    {
        $refresh = json_encode($hot . '/@react-refresh', JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return '<script type="module">'
            . 'import RefreshRuntime from ' . $refresh . ';'
            . 'RefreshRuntime.injectIntoGlobalHook(window);'
            . 'window.$RefreshReg$ = () => {};'
            . 'window.$RefreshSig$ = () => (type) => type;'
            . 'window.__vite_plugin_react_preamble_installed__ = true;'
            . '</script>';
    }

    private static function script(string $url): string
    {
        return '<script type="module" src="' . self::e($url) . '"></script>';
    }

    private static function stylesheet(string $url): string
    {
        return '<link rel="stylesheet" href="' . self::e($url) . '">';
    }

    private static function is_css(string $path): bool
    {
        return (bool) preg_match('/\.(css|less|sass|scss|styl|stylus|pcss|postcss)$/i', $path);
    }

    private static function build_url(string $file): string
    {
        return str::src(self::BUILD_DIRECTORY . '/' . ltrim($file, '/'));
    }

    private static function public_file(string $relative): string
    {
        return rtrim(str_replace('\\', '/', \MUCRM\engine\core\kernel::base_path('public')), '/') . '/' . $relative;
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}
