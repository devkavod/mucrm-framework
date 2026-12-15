<?php

namespace MUCRM\engine\support;

/**
 * <script>/<link> tags for the Vite entries.
 *
 *   <?= vite() ?>                              // entry of the active theme (vue/app.js or react/app.jsx)
 *   <?= vite('themes/default/vue/extra.js') ?> // another entry
 *
 * With the dev server running (npm run dev writes its URL to public/hot), it points
 * at the dev server, with HMR. Without it, it reads public/build/manifest.json (npm run build).
 * If the dev server died without deleting public/hot (the process was killed), the
 * stale file is discarded and pages go back to the build.
 * .jsx/.tsx entries also get the React Refresh preamble in dev.
 */
final class vite
{
    public const BUILD_DIRECTORY = 'build';

    public const HOT_FILE = 'hot';

    /** @var array<string, array<string, mixed>> Manifests already read, by path. */
    private static array $manifests = [];

    /** @var array<string, bool> Dev servers already tested on this request, by URL. */
    private static array $alive = [];

    /** Entries searched in each theme, in this order. */
    public const THEME_ENTRIES = ['vue/app.js', 'vue/app.ts', 'react/app.jsx', 'react/app.tsx', 'react/app.js'];

    /**
     * @param string|list<string>|null $entries Paths relative to the project root, as in the
     *                                          vite.config.js input. Empty: the active theme's entry.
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
     * JavaScript entry of the active theme (config system.theme, including theme previews):
     * themes/{theme}/vue/app.js or themes/{theme}/react/app.jsx. Without one, it uses the default theme's.
     * With 'stack' => 'vue' (or 'react') in config/system.php, only that stack's entries count.
     *
     * @throws \RuntimeException When none of the themes has an entry.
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

    /** npm run dev is running (public/hot exists). */
    public static function is_running_hot(): bool
    {
        return self::hot_url() !== null;
    }

    /**
     * Dev server URL written in public/hot.
     *
     * When the URL is local (localhost, 127.0.0.1, [::1]) and nothing answers on the port, the
     * dev server was stopped without clearing the file: it is deleted and the return is null.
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

    /** Hash of the production manifest (asset version), or null with no build. */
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

    /** URL of a file processed by Vite (for example an image imported by the app). */
    public static function asset(string $entry): string
    {
        $entry = ltrim(str_replace('\\', '/', $entry), '/');
        $hot   = self::hot_url();

        if ($hot !== null) {
            return $hot . '/' . $entry;
        }

        return self::build_url((string) self::chunk(self::manifest(), $entry)['file']);
    }

    /** Drops the manifest cache (tests, or after a build in the same process). */
    public static function flush(): void
    {
        self::$manifests = [];
        self::$alive     = [];
    }

    /**
     * Does the dev server at this URL accept connections? Only local addresses are tested; on other hosts
     * (Docker, a remote machine) PHP may not reach what the browser can reach.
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
     * CSS of the entry and of the chunks it imports (static).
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
     * Files of the imported chunks (static), for modulepreload.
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
